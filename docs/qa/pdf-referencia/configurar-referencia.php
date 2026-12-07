<?php
/**
 * Configura una copia de QA del formulario de idiomas y genera la referencia.
 *
 * Uso, desde este directorio:
 *   php configurar-referencia.php [serif.ttf] [cjk.ttf]
 *
 * El formulario y los adjuntos temporales quedan en borrador y se eliminan
 * los archivos de fuentes al terminar. El formulario 5 nunca se guarda.
 *
 * @package ToolsBoxRegistros
 */

declare(strict_types=1);

// CLI de QA: necesita variables de arranque, filesystem local y herramientas externas.
// phpcs:disable

$script_dir = __DIR__;
$plugin_dir = dirname( $script_dir, 3 );
$wordpress  = getenv( 'TBREG_WP_LOAD' );

if ( false === $wordpress || '' === $wordpress ) {
	$probe = $plugin_dir;
	for ( $i = 0; $i < 8 && '' !== $probe; $i++ ) {
		$candidate = $probe . '/wp-load.php';
		if ( is_readable( $candidate ) ) {
			$wordpress = $candidate;
			break;
		}
		$parent = dirname( $probe );
		if ( $parent === $probe ) {
			break;
		}
		$probe = $parent;
	}
}

if ( ! is_string( $wordpress ) || ! is_readable( $wordpress ) ) {
	fwrite( STDERR, "No se encontró wp-load.php. Usa TBREG_WP_LOAD=/ruta/wp-load.php.\n" );
	exit( 1 );
}

require_once $wordpress;

use Codwelt\ToolsBoxRegistros\Domain\Form;
use Codwelt\ToolsBoxRegistros\Export\CompactEnrollmentPdf;
use Codwelt\ToolsBoxRegistros\Export\PdfDesign;
use Codwelt\ToolsBoxRegistros\Export\PdfStyle;
use Codwelt\ToolsBoxRegistros\Export\TrueTypeFont;
use Codwelt\ToolsBoxRegistros\Repository\FormRepository;

if ( ! defined( 'TBREG_VERSION' ) ) {
	fwrite( STDERR, "El plugin ToolsBox Registros no está cargado.\n" );
	exit( 1 );
}

$serif = $argv[1] ?? '/System/Library/Fonts/Supplemental/Georgia.ttf';
$cjk   = $argv[2] ?? '/System/Library/Fonts/Supplemental/Arial Unicode.ttf';

foreach ( array(
	'serif' => $serif,
	'CJK'   => $cjk,
) as $label => $path ) {
	if ( ! is_readable( $path ) ) {
		fwrite( STDERR, "La fuente {$label} no es legible: {$path}\n" );
		exit( 1 );
	}
	try {
		$parsed_font = TrueTypeFont::parse( (string) file_get_contents( $path ) );
		if ( 'CJK' === $label && array_diff( array( 0x65e5, 0x672c, 0x8a9e ), array_keys( $parsed_font['chars'] ) ) ) {
			throw new InvalidArgumentException( 'La fuente CJK no contiene los glifos de 日本語.' );
		}
	} catch ( InvalidArgumentException $exception ) {
		fwrite( STDERR, "La fuente {$label} no es un TrueType admitido: {$exception->getMessage()}\n" );
		exit( 1 );
	}
}

/**
 * Crea una definición de campo pequeña y siempre válida para Field::fromArray.
 *
 * @param string               $key      Clave.
 * @param string               $type     Tipo.
 * @param string               $label    Etiqueta.
 * @param array<int,array>     $options  Opciones.
 * @param array<string,mixed>  $changes  Cambios opcionales.
 * @return array<string,mixed>
 */
$field = static function ( string $key, string $type, string $label, array $options = array(), array $changes = array() ): array {
	$base = array(
		'key'         => $key,
		'type'        => $type,
		'label'       => $label,
		'placeholder' => '',
		'help'        => '',
		'css_class'   => '',
		'required'    => false,
		'archived'    => false,
		'width'       => 'full',
		'query_param' => '',
		'role'        => null,
		'options'     => $options,
		'default'     => '',
		'validation'  => array(),
	);
	if ( 'checkbox' === $type ) {
		$base['default'] = array();
	}
	if ( 'consent' === $type ) {
		$base['default'] = '';
	}
	return array_merge( $base, $changes );
};

$option = static fn ( string $value, string $label ): array => array(
	'value' => $value,
	'label' => $label,
);

$font_ids = array();
$failed   = false;
$form     = null;

try {
	$forms   = new FormRepository();
	$matches = array_filter(
		$forms->all(
			array(
				'search'   => 'QA referencia cliente',
				'per_page' => 200,
			)
		),
		static fn ( Form $candidate ): bool => 'QA referencia cliente' === $candidate->get( 'title' )
	);
	$form    = reset( $matches );

	if ( false === $form ) {
		$copy = $forms->duplicate( 5 );
		if ( is_wp_error( $copy ) ) {
			throw new RuntimeException( 'No se pudo duplicar el formulario 5: ' . $copy->get_error_message() );
		}
		$form = $copy;
	}

	if ( ! $form instanceof Form ) {
		throw new RuntimeException( 'No se encontró la copia QA.' );
	}
	$fields  = array(
		$field(
			'f_course',
			'select',
			'Curso',
			array( $option( 'japones', 'Japonés' ), $option( 'mandarin', 'Mandarín' ), $option( 'coreano', 'Coreano' ) ),
			array(
				'required' => true,
				'width'    => 'half',
				'pdf'      => array( 'hidden' => true ),
			)
		),
		$field( 'h_personal', 'heading', 'Datos personales', array(), array( 'pdf' => array( 'hide_title' => true ) ) ),
		$field(
			'f_name',
			'text',
			'Nombres y apellidos',
			array(),
			array(
				'required' => true,
				'role'     => 'name',
				'pdf'      => array( 'label_bold' => 'yes' ),
			)
		),
		$field(
			'f_birth',
			'date',
			'Fecha de nacimiento',
			array(),
			array(
				'required' => true,
				'width'    => 'half',
			)
		),
		$field( 'f_age', 'number', 'Edad', array(), array( 'width' => 'half' ) ),
		$field(
			'f_document',
			'document',
			'Documento (CC, TI o pasaporte)',
			array(),
			array(
				'required' => true,
				'role'     => 'document',
			)
		),
		$field( 'f_institution', 'text', 'Empresa, colegio o universidad' ),
		$field( 'f_home_phone', 'tel', 'Teléfono de casa u oficina', array(), array( 'width' => 'half' ) ),
		$field(
			'f_guardian',
			'text',
			'Nombre del padre, madre o acudiente',
			array(),
			array(
				'width' => 'half',
				'help'  => 'Si el estudiante es menor de edad, indique quién lo acompaña en el proceso.',
				'pdf'   => array( 'help' => true ),
			)
		),
		$field( 'f_mobile', 'tel', 'Celular del estudiante', array(), array( 'required' => true ) ),
		$field(
			'f_email',
			'email',
			'Correo electrónico',
			array(),
			array(
				'required' => true,
				'role'     => 'email',
			)
		),
		$field( 'h_level', 'heading', 'Nivel al que se inscribe' ),
		$field(
			'f_level',
			'select',
			'Básico',
			array( $option( 'basico', 'Básico 1' ), $option( 'intermedio', 'Intermedio 1' ), $option( 'avanzado', 'Avanzado 1' ) ),
			array(
				'required' => true,
				'width'    => 'half',
				'pdf'      => array(
					'columns'      => 2,
					'column_order' => 'columns',
					'striped'      => 'no',
				),
			)
		),
		$field(
			'f_special',
			'select',
			'Programas especiales',
			array( $option( 'turista', 'Turista' ), $option( 'negocios', 'Negocios' ) ),
			array(
				'width' => 'half',
				'pdf'   => array(
					'columns'      => 2,
					'column_order' => 'columns',
					'striped'      => 'no',
				),
			)
		),
		$field( 'h_schedule', 'heading', 'Horario de clases' ),
		$field(
			'f_schedule',
			'checkbox',
			'Horario disponible',
			array(
				$option( 'lunes_miercoles_1', 'Lunes y miércoles | 7:00 A.M. a 9:00 A.M.' ),
				$option( 'lunes_miercoles_2', 'Lunes y miércoles | 9:00 A.M. a 11:00 A.M.' ),
				$option( 'lunes_miercoles_3', 'Lunes y miércoles | 4:00 P.M. a 6:00 P.M.' ),
				$option( 'lunes_miercoles_4', 'Lunes y miércoles | 6:00 P.M. a 8:00 P.M.' ),
				$option( 'lunes_jueves_intensivo', 'Lunes a jueves // Intensivo | 7:00 A.M. a 9:00 A.M.' ),
				$option( 'sabados', 'Sábados | 8:00 A.M. a 11:00 A.M.' ),
			),
			array(
				'pdf' => array(
					'other_line' => true,
					'striped'    => 'yes',
				),
			)
		),
		$field( 'f_consent', 'consent', 'Autorizo el tratamiento de mis datos personales y fotografía para gestionar mi inscripción.', array(), array( 'pdf' => array( 'hidden' => true ) ) ),
	);

	$settings                               = $form->settings();
	// Parte del diseño real del formulario 5 (membrete, logo y colores) sin modificarlo.
	$source                                 = $forms->find( 5 );
	$source_pdf                             = $source instanceof Form ? (array) ( $source->settings()['pdf'] ?? array() ) : array();
	$design                                 = array_merge( PdfDesign::defaults(), $source_pdf );
	// Texto largo real de las condiciones del instituto, guardado en el formulario 5 local.
	$conditions                             = trim( (string) ( $source_pdf['intro'] ?? '' ) );
	$design['template']                     = 'enrollment';
	$design['page_format']                  = 'japanese';
	$design['page_size']                    = 'custom';
	$design['page_height']                  = 1550;
	$design['background_fit']               = 'top';
	$design['page_numbers']                 = false;
	$design['title']                        = 'Formato de inscripción y matrícula';
	$design['title_font_id']                = 0;
	$design['fallback_font_id']             = 0;
	$design['body_font_id']                 = 0;
	$design['section_font_id']              = 0;
	$design['header_field']                 = 'f_course';
	$design['header_map']                   = 'Japonés = Japonés 日本語';
	$design['header_alignment']             = 'center';
	$design['header_color']                 = '#ffffff';
	$design['header_all_pages']             = true;
	// {curso} ya incluye «日本語» por la equivalencia del encabezado: aquí se usa la etiqueta simple.
	$design['subtitle']                     = 'Programa de idioma {field:f_course} [[日本語]]';
	$design['show_form_title']              = false;
	// Como la referencia: título y subtítulo a la izquierda, en negro; 日本語 en rojo; curso en negrita.
	$design['title_alignment']              = 'left';
	$design['title_color']                  = '#1a1a1a';
	$design['subtitle_size']                = 14;
	$design['subtitle_bold']                = true;
	$design['subtitle_color']               = '#1a1a1a';
	$design['highlight_color']              = '#d0021b';
	$design['header_bold']                  = true;
	$design['intro_title']                  = '';
	$design['office_style']                 = 'lines';
	$design['office_title']                 = 'Espacio de uso exclusivo del Instituto';
	$design['office_fields']                = "Profesor titular de grupo\nFecha de inicio de clases\nPuntaje examen clasificatorio";
	$design['signature_style']              = 'lines';
	$design['signatures']                   = "Nombre(s) y apellidos del estudiante\nNombre(s) y apellidos del acudiente";
	$design['terms']                        = '';
	$design['block_order']                  = array( 'fields', 'office', 'intro', 'logistics', 'conditions', 'terms', 'closing', 'signatures' );
	$design['intro']                        = "Favor entregar este comunicado firmado por el estudiante o por uno de los padres de familia (menores de 18 años).\n\nESTIMADOS ESTUDIANTES:\nEs un gusto darles la bienvenida a nuestro programa de idioma japonés. A continuación encontrarán los aspectos logísticos y las condiciones de la matrícula.";
	$design['closing_text']                 = 'Si estás de acuerdo con todo lo expuesto anteriormente, por favor firmar y enviar este formulario junto con el soporte de pago del módulo a cursar al WhatsApp de la escuela.';
	$design['style']                        = array_merge(
		PdfStyle::defaults(),
		array(
			'info_alignment'          => 'justify',
			'info_text_size'          => 7,
			'info_line_height'        => 0,
			'info_paragraph_gap'      => 2,
			'input_label_position'    => 'inline',
			'card_border_color'       => '#000000',
			'card_border_width'       => 0.7,
			'section_title_alignment' => 'center',
			'group_title_alignment'   => 'center',
			'group_title_width'       => 'fit',
			'label_uppercase'         => false,
		)
	);
	$settings['pdf_enabled']                = true;
	$settings['learning_logistics_html']    = '<p><strong>Aspectos logísticos del aprendizaje</strong></p><p>Los cursos se desarrollan con asistencia puntual y participación activa. <u>Después de este plazo</u>, la institución podrá reasignar el cupo según la disponibilidad.</p><p><strong>Intensidad:</strong> consulte el horario publicado antes de confirmar la matrícula.</p>';
	$settings['enrollment_conditions_html'] = '' !== $conditions ? $conditions : '<p>La inscripción queda sujeta a la confirmación del cupo. <u>La matrícula no se considera confirmada hasta recibir la comunicación de la institución.</u></p>';
	$settings['pdf']                        = PdfDesign::normalize( $design );
	$qa                                     = Form::fromArray(
		array_merge(
			$form->toArray(),
			array(
				'title'    => 'QA referencia cliente',
				'status'   => 'draft',
				'fields'   => $fields,
				'settings' => $settings,
			)
		)
	);
	$saved                                  = $forms->save( $qa );
	if ( is_wp_error( $saved ) ) {
		throw new RuntimeException( 'No se pudo guardar la copia QA: ' . $saved->get_error_message() );
	}
	$form = $saved;

	$upload = wp_upload_dir();
	if ( ! empty( $upload['error'] ) || ! wp_mkdir_p( $upload['basedir'] . '/tbreg-qa' ) ) {
		throw new RuntimeException( 'No se pudo preparar el directorio temporal de fuentes.' );
	}
	// Fuentes de ejecuciones anteriores del script: se reemplazan por las nuevas.
	foreach ( get_children( array( 'post_parent' => $form->id(), 'post_type' => 'attachment' ) ) as $old ) {
		if ( str_starts_with( (string) $old->post_title, 'TBREG QA ' ) ) {
			wp_delete_attachment( (int) $old->ID, true );
		}
	}
	foreach ( array(
		'serif' => $serif,
		'cjk'   => $cjk,
	) as $name => $source ) {
		$target = $upload['basedir'] . '/tbreg-qa/' . wp_unique_filename( $upload['basedir'] . '/tbreg-qa', $name . '-' . basename( $source ) );
		if ( ! copy( $source, $target ) ) {
			throw new RuntimeException( 'No se pudo copiar la fuente temporal.' );
		}
		$attachment = wp_insert_attachment(
			array(
				'post_mime_type' => 'font/ttf',
				'post_title'     => 'TBREG QA ' . $name . ' ' . TBREG_VERSION,
				'post_status'    => 'inherit',
				'post_parent'    => $form->id(),
			),
			$target,
			$form->id()
		);
		if ( ! $attachment || is_wp_error( $attachment ) ) {
			throw new RuntimeException( 'No se pudo crear el adjunto temporal.' );
		}
		update_attached_file( (int) $attachment, $target );
		$font_ids[ $name ] = array(
			'id'   => (int) $attachment,
			'path' => $target,
		);
	}

	$design                     = $form->settings()['pdf'];
	$design['title_font_id']    = $font_ids['serif']['id'];
	$design['fallback_font_id'] = $font_ids['cjk']['id'];
	$design['body_font_id']     = 0; // La referencia usa una sans en el cuerpo: DejaVu.
	$design['section_font_id']  = $font_ids['serif']['id'];
	$design['header_font_id']   = $font_ids['serif']['id'];
	$design['subtitle_font_id'] = $font_ids['serif']['id'];
	$design['style']            = PdfStyle::normalize( $design['style'] );
	$settings                   = $form->settings();
	$settings['pdf']            = PdfDesign::normalize( $design );
	$form                       = $forms->save(
		Form::fromArray(
			array_merge(
				$form->toArray(),
				array(
					'settings' => $settings,
					'status'   => 'draft',
				)
			)
		)
	);
	if ( is_wp_error( $form ) ) {
		throw new RuntimeException( 'No se pudieron guardar las fuentes del diseño: ' . $form->get_error_message() );
	}

	$values    = array(
		'f_course'      => 'japones',
		'f_name'        => 'Ana Muñoz',
		'f_birth'       => '1990-05-15',
		'f_age'         => '36',
		'f_document'    => '000123456789',
		'f_institution' => 'Colegio de idiomas',
		'f_home_phone'  => '601 555 0101',
		'f_guardian'    => 'María Muñoz',
		'f_mobile'      => '+57 300 123 4567',
		'f_email'       => 'qa@example.test',
		'f_level'       => 'basico',
		'f_schedule'    => array( 'lunes_jueves_intensivo' ),
		'f_consent'     => '1',
	);
	$entry     = array(
		'id'         => 1,
		'status'     => 'confirmed',
		'created_at' => gmdate( 'Y-m-d H:i:s' ),
	);
	$pdf_bytes = ( new CompactEnrollmentPdf() )->build( $form, $entry, $values );
	$pdf_path  = $script_dir . '/resultado-' . TBREG_VERSION . '.pdf';
	$png_path  = $script_dir . '/resultado-' . TBREG_VERSION . '.png';
	if ( false === file_put_contents( $pdf_path, $pdf_bytes ) ) {
		throw new RuntimeException( 'No se pudo escribir el PDF de resultado.' );
	}
	$magick = trim( (string) shell_exec( 'command -v magick 2>/dev/null' ) );
	if ( '' !== $magick ) {
		$command   = escapeshellarg( $magick ) . ' -density 110 ' . escapeshellarg( $pdf_path ) . ' -append ' . escapeshellarg( $png_path );
		$exit_code = 0;
		exec( $command, $output, $exit_code );
		if ( 0 !== $exit_code ) {
			fwrite( STDERR, "Aviso: magick no pudo generar {$png_path}.\n" );
		}
	} else {
		fwrite( STDERR, "Aviso: magick no está instalado; no se generó el PNG.\n" );
	}

	$pages   = 0;
	$size    = 'desconocido';
	$pdfinfo = trim( (string) shell_exec( 'command -v pdfinfo 2>/dev/null' ) );
	if ( '' !== $pdfinfo ) {
		$info = array();
		exec( escapeshellarg( $pdfinfo ) . ' ' . escapeshellarg( $pdf_path ), $info );
		foreach ( $info as $line ) {
			if ( preg_match( '/^Pages:\s+(\d+)/', $line, $match ) ) {
				$pages = (int) $match[1];
			}
			if ( preg_match( '/^Page size:\s+(.+)$/', $line, $match ) ) {
				$size = trim( $match[1] );
			}
		}
	}
	echo "Formulario QA: {$form->id()} (borrador)\n";
	echo "PDF: {$pdf_path}\nPNG: {$png_path}\n";
	echo "Páginas: {$pages}\nTamaño de página: {$size}\n";
	$pdffonts = trim( (string) shell_exec( 'command -v pdffonts 2>/dev/null' ) );
	if ( '' !== $pdffonts ) {
		echo "Fuentes incrustadas:\n";
		passthru( escapeshellarg( $pdffonts ) . ' ' . escapeshellarg( $pdf_path ) );
	} else {
		echo "Fuentes incrustadas: pdffonts no está instalado.\n";
	}
} catch ( Throwable $exception ) {
	fwrite( STDERR, "ERROR: {$exception->getMessage()}\n" );
	$exit_code = 1;
	$failed    = true;
} finally {
	// Las fuentes quedan guardadas en el formulario: solo se borran si el script falló.
	foreach ( $failed ? $font_ids : array() as $font ) {
		if ( isset( $font['id'] ) ) {
			wp_delete_attachment( (int) $font['id'], true );
		}
		if ( isset( $font['path'] ) && is_string( $font['path'] ) && is_file( $font['path'] ) ) {
			wp_delete_file( $font['path'] );
		}
	}
}

if ( isset( $exit_code ) && 0 !== $exit_code ) {
	exit( $exit_code );
}
