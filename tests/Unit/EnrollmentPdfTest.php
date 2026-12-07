<?php
/**
 * Pruebas del diseño configurable y del formato de inscripción y matrícula.
 *
 * @package ToolsBoxRegistros
 */

declare(strict_types=1);

namespace Codwelt\ToolsBoxRegistros\Tests\Unit;

use Codwelt\ToolsBoxRegistros\Domain\Form;
use Codwelt\ToolsBoxRegistros\Export\PdfDesign;
use Codwelt\ToolsBoxRegistros\Export\PdfDocument;
use Codwelt\ToolsBoxRegistros\Export\PdfHeaderLabel;
use Codwelt\ToolsBoxRegistros\Export\PdfRichText;
use Codwelt\ToolsBoxRegistros\Export\PdfStyle;
use Codwelt\ToolsBoxRegistros\Export\RegistrationPdf;
use Codwelt\ToolsBoxRegistros\Export\TrueTypeFont;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class EnrollmentPdfTest extends TestCase {
	private function form( array $pdf ): Form {
		$data                    = tbreg_test_form_data();
		$data['fields'][]        = array( 'key' => 'f_head', 'type' => 'heading', 'label' => 'Horario de clases' );
		$data['fields'][]        = array( 'key' => 'f_ok', 'type' => 'consent', 'label' => 'Acepto las condiciones' );
		$data['settings']['pdf'] = $pdf;
		return Form::fromArray( $data );
	}

	public function test_forms_without_design_keep_the_receipt_and_its_colors(): void {
		$form = Form::fromArray( tbreg_test_form_data() );
		$this->assertSame( PdfDesign::defaults(), $form->settings()['pdf'] );
		$this->assertSame( '0.071 0.231 0.361', PdfDesign::rgb( '#123b5c' ) );
		$this->assertSame( '1.000 1.000 1.000', PdfDesign::tint( '#123b5c', 0 ) );
		$pdf = ( new RegistrationPdf() )->build( $form, array( 'id' => 5, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array( 'f_name' => 'Ana' ) );
		$this->assertStringStartsWith( '%PDF-1.4', $pdf );
	}

	public function test_rejects_invalid_design(): void {
		foreach ( array( array( 'template' => 'otro' ), array( 'primary_color' => 'rojo' ), array( 'show_options' => '1' ), array( 'logo_id' => -1 ), array( 'terms' => array() ) ) as $pdf ) {
			try {
				$this->form( $pdf );
				$this->fail( 'Se aceptó un diseño inválido: ' . wp_json_encode( $pdf ) );
			} catch ( \InvalidArgumentException $exception ) {
				$this->assertNotSame( '', $exception->getMessage() );
			}
		}
		$this->assertSame( '#AABBCC', $this->form( array( 'accent_color' => '#AABBCC' ) )->settings()['pdf']['accent_color'] );
	}

	public function test_phase_b_page_design_normalizes_sizes_order_and_background_fit(): void {
		$defaults = PdfDesign::defaults();
		$this->assertSame( array( 612.0, 792.0 ), PdfDesign::page_dimensions( $defaults ) );
		$this->assertSame( array( 'fields', 'logistics', 'conditions', 'intro', 'terms', 'office', 'consent', 'closing', 'signatures' ), $defaults['block_order'] );
		$custom = PdfDesign::normalize( array( 'page_size' => 'custom', 'page_height' => 1550, 'background_fit' => 'top', 'block_order' => array( 'fields' ) ) );
		$this->assertSame( array( 612.0, 1550.0 ), PdfDesign::page_dimensions( $custom ) );
		$this->assertSame( 'top', $custom['background_fit'] );
		$this->assertCount( 9, $custom['block_order'] );
		$form = $this->form( array( 'template' => 'enrollment', 'page_format' => 'japanese', 'page_size' => 'custom', 'page_height' => 1550 ) );
		$pdf  = ( new RegistrationPdf() )->build( $form, array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array() );
		$this->assertStringContainsString( '/MediaBox [0 0 612.00 1550.00]', $pdf );
		$this->expectException( \InvalidArgumentException::class );
		PdfDesign::normalize( array( 'page_size' => 'custom', 'page_height' => 700 ) );
	}

	public function test_fields_without_pdf_keep_their_schema_and_compact_content_stable(): void {
		$data = tbreg_test_form_data();
		$form = Form::fromArray( $data );
		$this->assertArrayNotHasKey( 'pdf', $form->fields()[0]->toArray() );
		$entry = array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' );
		$before = ( new RegistrationPdf() )->build( $form, $entry, array() );
		$after  = ( new RegistrationPdf() )->build( Form::fromArray( $form->toArray() ), $entry, array() );
		$this->assertSame( $this->all_content( $before ), $this->all_content( $after ) );
	}

	public function test_field_pdf_settings_are_strict_and_canonical(): void {
		$data = tbreg_test_form_data()['fields'][0];
		$field = \Codwelt\ToolsBoxRegistros\Domain\Field::fromArray( $data + array( 'pdf' => array( 'hidden' => true, 'width' => 'two_thirds', 'label_bold' => 'yes' ) ) );
		$this->assertSame( 'two_thirds', $field->get( 'pdf' )['width'] );
		$this->assertFalse( array_key_exists( 'pdf', \Codwelt\ToolsBoxRegistros\Domain\Field::fromArray( $data )->toArray() ) );
		$this->expectException( \InvalidArgumentException::class );
		\Codwelt\ToolsBoxRegistros\Domain\Field::fromArray( $data + array( 'pdf' => array( 'width' => 'quarter' ) ) );
	}

	public function test_enrollment_draws_configured_colors_sections_and_marks_choices(): void {
		$form   = $this->form(
			array(
				'template'      => 'enrollment',
				'primary_color' => '#336699',
				'accent_color'  => '#cc0000',
				'logo_id'       => 999999999,
				'terms'         => "## Condiciones\n**Importante**\nTexto",
				'office_fields' => "Profesor\nPuntaje",
				'footer'        => 'Pie',
			)
		);
		$entry  = array( 'id' => 7, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' );
		$filled = gzuncompress( $this->content( ( new RegistrationPdf() )->build( $form, $entry, array( 'f_city' => 'bogota', 'f_choices' => array( 'b' ), 'f_ok' => '1' ) ) ) );
		$this->assertStringContainsString( '0.200 0.400 0.600 rg', $filled );
		$this->assertStringContainsString( '0.800 0.000 0.000 rg', $filled );
		$this->assertStringContainsString( '2 Tr', $filled );
		$this->assertStringContainsString( ' re S Q', $filled );
		$marks = substr_count( $filled, "q 0.800 0.000 0.000 rg" );
		$blank = ( new RegistrationPdf() )->build( $form, array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array( 'f_city' => 'bogota' ) );
		$empty = gzuncompress( $this->content( $blank ) );
		$this->assertSame( 3, $marks - substr_count( $empty, "q 0.800 0.000 0.000 rg" ), 'Ciudad, intereses y autorización marcados; el formato en blanco ignora valores.' );
		$this->assertStringNotContainsString( '/Subtype /Image', $blank, 'Un logo inexistente se omite sin error.' );
	}

	public function test_japanese_compact_blank_form_fits_one_letter_page(): void {
		$data = tbreg_test_form_data();
		$data['settings']['pdf'] = array(
			'template' => 'enrollment',
			'page_format' => 'japanese',
			'page_background' => 'none',
			'top_margin' => 120,
			'bottom_margin' => 16,
			'field_padding' => 22,
			'title_alignment' => 'center',
		);
		$form = Form::fromArray( $data );
		$pdf  = ( new RegistrationPdf() )->build( $form, array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array() );
		preg_match_all( '~\/Type /Page(?:\s|/)~', $pdf, $matches );
		$this->assertCount( 1, $matches[0] );
	}

	public function test_long_terms_paginate_inside_boxes(): void {
		$form = $this->form(
			array(
				'template' => 'enrollment',
				'terms'    => "## Condiciones\n" . str_repeat( "Una condición larga que ocupa espacio en la página del formato impreso.\n", 120 ),
			)
		);
		$pdf  = ( new RegistrationPdf() )->build( $form, array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array() );
		$this->assertMatchesRegularExpression( '~/Count [3-9]\b~', $pdf );
	}

	public function test_grid_groups_rows_and_marks_the_selected_cell(): void {
		$document = new PdfDocument();
		$document->page();
		$reflection = new \ReflectionClass( 'Codwelt\\ToolsBoxRegistros\\Export\\EnrollmentPdf' );
		$object     = $reflection->newInstanceWithoutConstructor();
		$property   = $reflection->getProperty( 'pdf' );
		$property->setAccessible( true );
		$property->setValue( $object, $document );
		$method = $reflection->getMethod( 'grid_rows' );
		$method->setAccessible( true );
		$rows = $method->invoke( $object, array( array( 'value' => 'lun', 'label' => 'Lunes y miércoles | 6:00 p. m. a 8:00 p. m.' ), array( 'value' => 'sab', 'label' => 'Sábados | 8:00 a. m. a 11:00 a. m.' ) ), array( 'sab' ), 500 );
		$this->assertCount( 2, $rows );
		$this->assertNull( $rows[0]['cells'][0]['checked'] );
		$this->assertFalse( $rows[0]['cells'][1]['checked'] );
		$this->assertTrue( $rows[1]['cells'][1]['checked'] );
	}

	public function test_watermark_has_extgstate_only_when_an_image_is_drawn_with_opacity(): void {
		$image = (string) file_get_contents( TBREG_PATH . 'docs/qa/idiomas/inscripcion-pdf-listo.jpg' );
		$pdf   = new PdfDocument();
		$pdf->page();
		$pdf->photo( $image, 100, 100, 100, 100, 0.07 );
		$watermarked = $pdf->bytes();
		$this->assertStringContainsString( '/ExtGState', $watermarked );
		$pages = ( new \ReflectionClass( PdfDocument::class ) )->getProperty( 'pages' );
		$pages->setAccessible( true );
		$this->assertStringContainsString( ' gs ', $pages->getValue( $pdf )[0] );
		$pdf = new PdfDocument();
		$pdf->page();
		$plain = $pdf->bytes();
		$this->assertStringNotContainsString( '/ExtGState', $plain );
		$this->assertStringNotContainsString( ' gs ', $pages->getValue( $pdf )[0] );
	}

	public function test_repeated_images_are_embedded_once(): void {
		$image = (string) file_get_contents( TBREG_PATH . 'docs/qa/idiomas/inscripcion-pdf-listo.jpg' );
		$pdf   = new PdfDocument();
		$pdf->page();
		$pdf->photo( $image, 40, 40, 100, 100 );
		$pdf->photo( $image, 180, 40, 100, 100 );
		$this->assertSame( 1, substr_count( $pdf->bytes(), '/Subtype /Image' ) );
	}

	public function test_photo_cover_fills_the_frame_and_clips_the_overflow(): void {
		$canvas = imagecreatetruecolor( 200, 100 );
		ob_start();
		imagejpeg( $canvas );
		$image = (string) ob_get_clean();
		$pdf   = new PdfDocument();
		$pdf->page();
		$pdf->photo_cover( $image, 100, 100, 60, 70, 6 );
		$pages = ( new \ReflectionClass( PdfDocument::class ) )->getProperty( 'pages' );
		$pages->setAccessible( true );
		$stream = $pages->getValue( $pdf )[0];
		$this->assertMatchesRegularExpression( '~ c W n ~', $stream );
		$this->assertMatchesRegularExpression( '~W n (\d+\.\d+) 0 0 (\d+\.\d+) (\d+\.\d+) [\d.]+ cm /Im0 Do~', $stream );
		preg_match( '~W n (\d+\.\d+) 0 0 (\d+\.\d+) (\d+\.\d+) [\d.]+ cm~', $stream, $match );
		$this->assertSame( '140.00', $match[1] );
		$this->assertSame( '70.00', $match[2] );
		$this->assertSame( '60.00', $match[3] );
	}

	public function test_styles_default_to_previous_design_and_accept_form_strings(): void {
		$form = Form::fromArray( tbreg_test_form_data() );
		$this->assertSame( PdfStyle::defaults(), $form->settings()['pdf']['style'] );
		$style = PdfStyle::normalize(
			array(
				'card_radius'     => '12.5',
				'options_striped' => '1',
				'label_bold'      => '0',
				'card_background' => '',
				'stripe_color'    => '#ABCDEF',
				'section_header'  => 'tab',
			)
		);
		$this->assertSame( 12.5, $style['card_radius'] );
		$this->assertTrue( $style['options_striped'] );
		$this->assertFalse( $style['label_bold'] );
		$this->assertSame( '', $style['card_background'] );
		$this->assertSame( 'tab', $style['section_header'] );
		$this->assertSame( 'above', PdfStyle::defaults()['input_label_position'] );
		$this->assertSame( 'inline', PdfStyle::normalize( array( 'input_label_position' => 'inline' ) )['input_label_position'] );
		$this->assertSame( PdfStyle::institutional(), PdfStyle::normalize( PdfStyle::institutional() ) );
	}

	public function test_style_presets_are_valid_and_distinct(): void {
		$presets = PdfStyle::presets();
		$this->assertSame( array( 'classic', 'institutional', 'minimal', 'modern' ), array_keys( $presets ) );
		$this->assertSame( PdfStyle::defaults(), $presets['classic']['values'] );
		$this->assertSame( PdfStyle::institutional(), $presets['institutional']['values'] );
		foreach ( $presets as $preset ) {
			$this->assertNotSame( '', $preset['label'] );
			$this->assertSame( $preset['values'], PdfStyle::normalize( $preset['values'] ) );
		}
		$this->assertSame( 'none', $presets['minimal']['values']['section_header'] );
		$this->assertSame( 'box', $presets['modern']['values']['input_style'] );
		$this->assertCount( 4, array_unique( array_map( static fn ( array $preset ): string => md5( (string) wp_json_encode( $preset['values'] ) ), $presets ) ) );
	}

	public function test_rejects_invalid_styles(): void {
		foreach ( array( array( 'card_radius' => 99 ), array( 'card_radius' => 'mucho' ), array( 'section_header' => 'otro' ), array( 'input_label_position' => 'sideways' ), array( 'stripe_color' => '' ), array( 'card_border_color' => 'rojo' ), array( 'options_striped' => 'si' ) ) as $style ) {
			try {
				PdfStyle::normalize( $style );
				$this->fail( 'Se aceptó un estilo inválido: ' . wp_json_encode( $style ) );
			} catch ( \InvalidArgumentException $exception ) {
				$this->assertNotSame( '', $exception->getMessage() );
			}
		}
		$this->expectException( \InvalidArgumentException::class );
		PdfStyle::normalize( 'tab' );
	}

	public function test_compact_styles_change_the_drawing(): void {
		$pdf   = array(
			'template'        => 'enrollment',
			'page_format'     => 'japanese',
			'page_background' => 'none',
		);
		$entry = array( 'id' => 3, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' );
		$build = static function ( array $design ) use ( $entry ): string {
			$data                    = tbreg_test_form_data();
			$data['settings']['pdf'] = $design;
			return ( new RegistrationPdf() )->build( Form::fromArray( $data ), $entry, array( 'f_city' => 'bogota' ) );
		};
		$plain = $this->all_content( $build( $pdf ) );
		$style = array_merge(
			PdfStyle::institutional(),
			array(
				'card_background' => '#fafafa',
				'radio_shape'     => 'circle',
				'radio_mark_color' => '#00ff00',
				'stripe_color'    => '#0000ff',
			)
		);
		$styled = $this->all_content( $build( $pdf + array( 'style' => $style ) ) );
		$this->assertStringNotContainsString( '0.000 0.000 1.000 rg', $plain );
		$this->assertStringContainsString( '0.000 0.000 1.000 rg', $styled, 'Filas alternadas con el color configurado.' );
		$this->assertStringContainsString( 'q 0.000 1.000 0.000 rg', $styled, 'El radio elegido usa la marca de radio.' );
		$this->assertMatchesRegularExpression( '~q 0\.980 0\.980 0\.980 rg [^\n]* f Q~', $styled, 'Las cajas llevan el relleno configurado.' );
		$this->assertLessThan( strpos( $styled, 'q 0.702 0.071 0.122 rg' ), strpos( $styled, 'q 0.980 0.980 0.980 rg' ), 'El relleno de la caja queda debajo de su título.' );
	}

	public function test_rounded_box_draws_fill_and_stroke_or_nothing(): void {
		$pdf   = new PdfDocument();
		$pdf->page();
		$pages = ( new \ReflectionClass( PdfDocument::class ) )->getProperty( 'pages' );
		$pages->setAccessible( true );
		$pdf->rounded_box( 10, 10, 20, 20, 10, '1 0 0', '0 0 1', 1 );
		$pdf->rounded_box( 10, 10, 20, 20, 0, '', '', 1 );
		$mark = $pdf->mark();
		$pdf->rectangle( 0, 0, 5, 5, '0 1 0' );
		$pdf->insert_at( $mark, static fn ( PdfDocument $document ) => $document->rectangle( 0, 0, 5, 5, '0 0 0' ) );
		$content = $pages->getValue( $pdf )[0];
		$this->assertSame( 1, substr_count( $content, ' B Q' ), 'Relleno y borde a la vez; sin colores no se dibuja nada.' );
		$this->assertLessThan( strpos( $content, 'q 0 1 0 rg' ), strpos( $content, 'q 0 0 0 rg' ) );
	}

	public function test_rich_text_keeps_paragraphs_headings_and_lists(): void {
		$lines = PdfRichText::lines( '<h3>Horario</h3><p>Clases el <strong>lunes</strong>&nbsp;8.</p><ul><li>Cuaderno</li></ul><ol><li>Uno</li><li>Dos<br>sigue</li></ol><p><strong>Importante</strong></p><div>En div</div>' );
		$this->assertSame(
			array(
				array( 'text' => 'Horario', 'bold' => true, 'bullet' => '' ),
				array( 'text' => 'Clases el lunes 8.', 'bold' => false, 'bullet' => '' ),
				array( 'text' => 'Cuaderno', 'bold' => false, 'bullet' => '•' ),
				array( 'text' => 'Uno', 'bold' => false, 'bullet' => '1.' ),
				array( 'text' => 'Dos', 'bold' => false, 'bullet' => '2.' ),
				array( 'text' => 'sigue', 'bold' => false, 'bullet' => ' ' ),
				array( 'text' => 'Importante', 'bold' => true, 'bullet' => '' ),
				array( 'text' => 'En div', 'bold' => false, 'bullet' => '' ),
			),
			$lines
		);
		$this->assertSame( array(), PdfRichText::lines( '<p>&nbsp;</p>' ) );
		$this->assertSame( array( 'Título', 'línea' ), array_column( PdfRichText::lines( "## Título\n- línea" ), 'text' ) );
		$this->assertSame( PdfRichText::signature( PdfRichText::lines( '<p>Hola  mundo</p>' ) ), PdfRichText::signature( PdfRichText::lines( 'hola mundo' ) ) );
	}

	public function test_rich_text_ignores_html_source_whitespace_and_joins_standalone_bullets(): void {
		$lines = PdfRichText::lines( "<p>Después\n de\t este\n plazo</p><p>•</p><p>Primera opción</p><p>• Segunda opción</p>" );
		$this->assertSame( array( 'Después de este plazo', 'Primera opción', 'Segunda opción' ), array_column( $lines, 'text' ) );
		$this->assertSame( array( '', '•', '•' ), array_column( $lines, 'bullet' ) );
	}

	public function test_rich_text_keeps_inline_runs_and_pdf_draws_italic_and_underlined_text(): void {
		$rich = PdfRichText::rich_lines( '<p>Después de este <strong>plazo</strong>, el <em>enlace</em> <a href="#">oficial</a> sigue.</p>' );
		$this->assertCount( 1, $rich );
		$this->assertContains( true, array_column( $rich[0]['runs'], 'bold' ) );
		$this->assertContains( true, array_column( $rich[0]['runs'], 'italic' ) );
		$this->assertContains( true, array_column( $rich[0]['runs'], 'underline' ) );
		$pdf = new PdfDocument();
		$pdf->page();
		$pdf->styled_text( 'inclinada', 20, 40, 10, '0 0 0', false, true, true );
		$content = $this->all_content( $pdf->bytes() );
		$this->assertStringContainsString( '1 0 0.21 1', $content );
		$this->assertMatchesRegularExpression( '~ RG [\d.]+ w [\d.]+ [\d.]+ m [\d.]+ [\d.]+ l S Q~', $content );
	}

	public function test_rich_information_justification_positions_words_and_leaves_last_line_left(): void {
		$data = tbreg_test_form_data();
		$data['settings']['learning_logistics_html'] = '<p>Después de este <strong>plazo</strong> debe presentar el enlace oficial antes de continuar con el proceso de matrícula y registro.</p>';
		$data['settings']['pdf'] = array(
			'template' => 'enrollment',
			'page_format' => 'japanese',
			'style' => array( 'info_alignment' => 'justify' ),
		);
		$content = $this->all_content( ( new RegistrationPdf() )->build( Form::fromArray( $data ), array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array() ) );
		preg_match_all( '~1 0 0 1 ([\d.]+) [\d.]+ Tm~', $content, $matches );
		$this->assertGreaterThan( 4, count( array_unique( $matches[1] ) ), 'Las palabras se dibujan con posiciones independientes.' );
	}

	public function test_lines_styles_draw_dotted_lines_without_cards_and_keep_label_space(): void {
		$data                    = tbreg_test_form_data();
		$data['settings']['pdf'] = array(
			'template'       => 'enrollment',
			'page_format'    => 'japanese',
			'office_fields'  => "Profesor titular de grupo\nFecha de inicio de clases",
			'office_style'   => 'lines',
			'office_title'   => 'Espacio institucional',
			'signatures'     => "Firma del estudiante\nFirma del acudiente",
			'signature_style' => 'lines',
		);
		$entry   = array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' );
		$lines   = $this->all_content( ( new RegistrationPdf() )->build( Form::fromArray( $data ), $entry, array() ) );
		$data['settings']['pdf']['office_style']    = 'box';
		$data['settings']['pdf']['signature_style'] = 'box';
		$boxes = $this->all_content( ( new RegistrationPdf() )->build( Form::fromArray( $data ), $entry, array() ) );
		$this->assertStringContainsString( ' d ', $lines, 'Las líneas usan el operador de punteado.' );
		$this->assertStringNotContainsString( ' d ', $boxes, 'El modo caja no introduce punteado.' );
		// Un único punteado: el separador bajo la leyenda; los renglones para escribir son continuos.
		$this->assertSame( 1, preg_match_all( '~\] 0 d ~', $lines ) );
		// Las líneas de respuesta (después del separador punteado) empiezan a la derecha de la etiqueta más larga.
		$after = substr( $lines, (int) strpos( $lines, '] 0 d ' ) );
		preg_match_all( '~ rg ([\d.]+) [\d.]+ ([\d.]+) (0\.[5-9]\d*) re f~', $after, $rules );
		$this->assertGreaterThanOrEqual( 2, count( $rules[1] ) );
		$label = ( new PdfDocument() )->width( 'Profesor titular de grupo', 10.5 );
		foreach ( array_slice( $rules[1], 0, 2 ) as $x ) {
			$this->assertGreaterThan( 24 + $label, (float) $x );
		}
		// Sin pestañas de título para la institución ni para las firmas.
		$tab = '0.702 0.071 0.122 rg';
		$this->assertSame( substr_count( $boxes, $tab ) - 2, substr_count( $lines, $tab ) );
		// Un consentimiento oculto en el PDF no imprime la caja «Validación».
		$data['fields'][] = array( 'key' => 'f_ok', 'type' => 'consent', 'label' => 'Acepto' );
		$shown            = substr_count( $this->all_content( ( new RegistrationPdf() )->build( Form::fromArray( $data ), $entry, array() ) ), $tab );
		$data['fields'][ count( $data['fields'] ) - 1 ]['pdf'] = array( 'hidden' => true );
		$this->assertSame( $shown - 1, substr_count( $this->all_content( ( new RegistrationPdf() )->build( Form::fromArray( $data ), $entry, array() ) ), $tab ) );
	}

	public function test_justified_rows_end_exactly_at_the_right_edge_without_losing_words(): void {
		$words                                       = 60;
		$data                                        = tbreg_test_form_data();
		$data['settings']['learning_logistics_html'] = '<p><strong>Inicio</strong> ' . trim( str_repeat( 'palabra ', $words ) ) . '</p>';
		$data['settings']['pdf']                     = array(
			'template'    => 'enrollment',
			'page_format' => 'japanese',
			'signatures'  => '',
			'style'       => array(
				'info_alignment' => 'justify',
				'info_text_size' => 7,
			),
		);
		$content = $this->all_content( ( new RegistrationPdf() )->build( Form::fromArray( $data ), array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array() ) );
		preg_match_all( '~/F1 7\.00 Tf [^\n]*?1 0 0 1 ([\d.]+) ([\d.]+) Tm <([0-9A-F]+)> Tj~', $content, $ops, PREG_SET_ORDER );
		$rows = array();
		foreach ( $ops as $op ) {
			if ( (float) $op[2] > 30 ) { // Fuera del número de página.
				$rows[ $op[2] ][] = $op;
			}
		}
		$measure = new PdfDocument();
		$word    = $measure->width( 'palabra', 7 );
		$rights  = array();
		$drawn   = 0;
		foreach ( $rows as $row ) {
			$last = end( $row );
			if ( count( $row ) > 1 ) {
				// Renglón justificado: una operación por palabra; la última toca el borde derecho.
				$rights[] = (float) $last[1] + $word;
				$drawn   += count( $row );
			}
		}
		$this->assertGreaterThan( 1, count( $rights ) );
		$this->assertLessThan( 0.05, max( $rights ) - min( $rights ), 'Todos los renglones justificados terminan en el mismo borde.' );
		$this->assertLessThanOrEqual( 612 - 24 + 0.01, max( $rights ), 'El renglón no se sale de la caja.' );
		// Ninguna palabra se parte: cada operación es una palabra completa (7 glifos) salvo «Inicio».
		foreach ( $rows as $row ) {
			if ( count( $row ) > 1 ) {
				foreach ( $row as $op ) {
					$this->assertContains( strlen( $op[3] ) / 4, array( 6, 7 ) );
				}
			}
		}
		$this->assertLessThanOrEqual( $words + 1, $drawn );
	}

	public function test_rich_text_handles_loose_html_nested_lists_and_ignores_background_colors(): void {
		// Como lo guarda el editor de WordPress: sin <p>, con negrita suelta.
		$loose = PdfRichText::rich_lines( "Uno <b>dos</b>\ntres\n\nCuatro" );
		$this->assertSame( array( 'Uno dos', 'tres', 'Cuatro' ), array_map( static fn ( array $line ): string => implode( '', array_column( $line['runs'], 'text' ) ), $loose ) );
		$this->assertTrue( $loose[0]['runs'][1]['bold'] );
		$mixed = PdfRichText::rich_lines( 'Suelto <b>x</b><p>Par</p>cola' );
		$this->assertCount( 3, $mixed );
		$list = PdfRichText::rich_lines( '<ul><li><p>A</p><p>B</p><ol type="a"><li>c</li><li>d</li></ol></li></ul>' );
		$this->assertSame( array( 'A', 'B', 'c', 'd' ), array_map( static fn ( array $line ): string => $line['runs'][0]['text'], $list ), 'El texto del <p> dentro de <li> no se repite.' );
		$this->assertSame( array( '•', '', 'a.', 'b.' ), array_column( $list, 'bullet' ) );
		$this->assertSame( array( 1, 1, 2, 2 ), array_column( $list, 'level' ) );
		$this->assertSame( 'iv.', PdfRichText::marker( 'i', 4 ) );
		$this->assertSame( 'AB.', PdfRichText::marker( 'A', 28 ) );
		$this->assertSame( '', PdfRichText::rich_lines( '<p><span style="background-color:#ffffff">fondo</span></p>' )[0]['runs'][0]['color'] );
		$this->assertSame( '#1d4ed8', PdfRichText::rich_lines( '<p><span style="color: #1D4ED8">azul</span></p>' )[0]['runs'][0]['color'] );
	}

	public function test_underline_is_drawn_below_the_baseline(): void {
		$pdf = new PdfDocument();
		$pdf->page();
		$pdf->styled_text( 'subrayado', 20, 100, 10, '0 0 0', false, false, true );
		preg_match( '~ m [\d.]+ ([\d.]+) l S Q~', $this->all_content( $pdf->bytes() ), $line );
		$this->assertLessThan( 792 - 100, (float) $line[1], 'La línea queda por debajo de la base del texto.' );
	}

	public function test_both_formats_print_enrollment_information_and_office_lines(): void {
		$entry = array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' );
		foreach ( array( 'japanese', 'letter' ) as $format ) {
			$count = function ( array $settings, array $pdf ) use ( $format, $entry ): int {
				$data             = tbreg_test_form_data();
				$data['settings'] = array_merge( $data['settings'] ?? array(), $settings );
				$data['settings']['pdf'] = array_merge( array( 'template' => 'enrollment', 'page_format' => $format, 'signatures' => '' ), $pdf );
				return substr_count( $this->all_content( ( new RegistrationPdf() )->build( Form::fromArray( $data ), $entry, array() ) ), ' Tj ' );
			};
			$base = $count( array(), array() );
			$info = $count(
				array(
					'learning_logistics_html'    => '<p>Logística uno</p><p>Logística dos</p>',
					'enrollment_conditions_html' => '<ul><li>Condición</li></ul>',
				),
				array()
			);
			// Dos párrafos + una línea con viñeta (viñeta y texto) + dos títulos de caja.
			$this->assertGreaterThanOrEqual( $base + 6, $info, $format );
			if ( 'japanese' === $format ) {
				// Título de la caja una sola vez + dos renglones.
				$this->assertSame( $base + 3, $count( array(), array( 'office_fields' => "Recibo\nValor" ) ), $format );
				// Sin subtítulo, el nombre del formulario ya es el subtítulo y no se repite debajo de la fecha.
				$this->assertSame( $count( array(), array( 'subtitle' => '' ) ) + 1, $count( array(), array( 'subtitle' => 'Otra cosa' ) ), $format );
				// Un texto repetido en la introducción y las condiciones del PDF se imprime una vez.
				$this->assertSame( $count( array(), array( 'intro' => 'Igual' ) ), $count( array(), array( 'intro' => 'Igual', 'terms' => 'Igual' ) ) );
			}
		}
	}

	public function test_long_compact_cards_continue_on_the_next_page_below_the_letterhead(): void {
		$image = imagecreatetruecolor( 612, 792 );
		imagefill( $image, 0, 0, imagecolorallocate( $image, 255, 255, 255 ) );
		imagefilledrectangle( $image, 0, 0, 611, 119, imagecolorallocate( $image, 200, 20, 30 ) );
		imagefilledrectangle( $image, 100, 300, 500, 500, imagecolorallocate( $image, 250, 225, 225 ) );
		ob_start();
		imagejpeg( $image, null, 95 );
		$jpeg = (string) ob_get_clean();
		imagedestroy( $image );
		$this->assertEqualsWithDelta( 120.0, PdfDesign::letterhead_bottom( $jpeg, 792 ), 8.0 );
		$this->assertSame( 0.0, PdfDesign::letterhead_bottom( '', 792 ) );
		$data             = tbreg_test_form_data();
		$data['settings']['enrollment_conditions_html'] = str_repeat( '<p>Una condición larga que ocupa espacio en la página del formato impreso.</p>', 140 );
		$data['settings']['pdf'] = array( 'template' => 'enrollment', 'page_format' => 'japanese' );
		$pdf = ( new RegistrationPdf() )->build( Form::fromArray( $data ), array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array() );
		preg_match( '~/Count (\d+)~', $pdf, $pages );
		$this->assertGreaterThanOrEqual( 3, (int) $pages[1] );
		// Cada página vuelve a dibujar la banda de título de la caja que continúa.
		$this->assertGreaterThanOrEqual( (int) $pages[1], substr_count( $this->all_content( $pdf ), '0.702 0.071 0.122 rg' ) - substr_count( $this->all_content( $this->blank_compact() ), '0.702 0.071 0.122 rg' ) );
	}

	public function test_compact_grid_rows_make_room_for_subtitles_and_other_line_and_hidden_fields_are_skipped(): void {
		$render = function ( array $grid_pdf, array $name_pdf = array() ): string {
			$data           = tbreg_test_form_data();
			$data['fields'] = array(
				array( 'key' => 'f_name', 'type' => 'text', 'label' => 'Nombre', 'role' => 'name' ) + ( $name_pdf ? array( 'pdf' => $name_pdf ) : array() ),
				array(
					'key'     => 'f_slot',
					'type'    => 'checkbox',
					'label'   => 'Horario',
					'options' => array(
						array( 'value' => 'a', 'label' => 'Lunes a jueves // Intensivo | 8:00 a 12:00' ),
						array( 'value' => 'b', 'label' => 'Sábados | 8:00 a 12:00' ),
					),
				) + ( $grid_pdf ? array( 'pdf' => $grid_pdf ) : array() ),
			);
			$data['settings']['pdf'] = array( 'template' => 'enrollment', 'page_format' => 'japanese', 'signatures' => '' );
			return $this->all_content( ( new RegistrationPdf() )->build( Form::fromArray( $data ), array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array() ) );
		};
		$base = $render( array() );
		preg_match_all( '~/F\d+ ([\d.]+) Tf .*?1 0 0 1 ([\d.]+) ([\d.]+) Tm~', $base, $ops, PREG_SET_ORDER );
		$style    = PdfStyle::defaults();
		$sub_size = number_format( max( 5.0, (float) $style['option_size'] - 1.5 ), 2, '.', '' );
		$subtitle = null;
		$next     = null;
		// El subtítulo es el texto de ese tamaño seguido de otro en la misma x (la fila siguiente);
		// así se descarta el número de página, que usa el mismo tamaño.
		foreach ( $ops as $index => $op ) {
			if ( $sub_size !== $op[1] ) {
				continue;
			}
			foreach ( array_slice( $ops, $index + 1 ) as $later ) {
				if ( $later[2] === $op[2] ) {
					$subtitle = $op;
					$next     = $later;
					break 2;
				}
			}
		}
		$this->assertNotNull( $subtitle, 'El subtítulo «Intensivo» de la fila se imprime.' );
		$this->assertNotNull( $next, 'La fila siguiente empieza en la misma columna.' );
		// La parte alta de la etiqueta siguiente queda por debajo del subtítulo (y del PDF crece hacia arriba).
		$this->assertGreaterThan( (float) $next[3] + (float) $next[1] * 0.75, (float) $subtitle[3] - 1.5 );
		// «Otro» añade un texto; ocultar un campo lo quita del PDF.
		$this->assertSame( substr_count( $base, ' Tj ' ) + 1, substr_count( $render( array( 'other_line' => true ) ), ' Tj ' ) );
		$this->assertLessThan( substr_count( $base, ' Tj ' ), substr_count( $render( array(), array( 'hidden' => true ) ), ' Tj ' ) );
	}

	public function test_long_subtitle_wraps_inside_the_page_and_spaces_between_highlights_are_kept(): void {
		$count = function ( string $subtitle ): int {
			$data                    = tbreg_test_form_data();
			$data['settings']['pdf'] = array( 'template' => 'enrollment', 'page_format' => 'japanese', 'signatures' => '', 'subtitle' => $subtitle );
			return substr_count( $this->all_content( ( new RegistrationPdf() )->build( Form::fromArray( $data ), array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array() ) ), ' Tj ' );
		};
		// Un renglón mucho más ancho que la página se parte en varios en lugar de salirse.
		$this->assertGreaterThan( $count( 'Corto' ) + 1, $count( str_repeat( 'Programa de idioma japonés ', 12 ) ) );
		// El espacio entre dos resaltados se dibuja (y ocupa su ancho).
		$this->assertSame( $count( '[[A]][[B]]' ) + 1, $count( '[[A]] [[B]]' ) );
	}

	public function test_compact_prints_fields_placed_before_the_first_heading(): void {
		$count = function ( array $fields ): int {
			$data                    = tbreg_test_form_data();
			$data['fields']          = $fields;
			$data['settings']['pdf'] = array( 'template' => 'enrollment', 'page_format' => 'japanese', 'signatures' => '' );
			$entry                   = array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' );
			return substr_count( $this->all_content( ( new RegistrationPdf() )->build( Form::fromArray( $data ), $entry, array() ) ), ' Tj ' );
		};
		$text    = array( 'key' => 'f_before', 'type' => 'text', 'label' => 'Antes' );
		$choice  = array( 'key' => 'f_pick', 'type' => 'radio', 'label' => 'Curso', 'options' => array( array( 'value' => 'a', 'label' => 'A' ), array( 'value' => 'b', 'label' => 'B' ) ) );
		$heading = array( 'key' => 'f_head', 'type' => 'heading', 'label' => 'Sección' );
		$after   = array( 'key' => 'f_after', 'type' => 'text', 'label' => 'Después' );
		// Título de caja «Información personal», etiqueta del texto, título del grupo y dos opciones.
		$this->assertGreaterThanOrEqual( $count( array( $heading, $after ) ) + 5, $count( array( $text, $choice, $heading, $after ) ) );
		// Los campos bajo un título se imprimen una sola vez (antes también salían en «Información personal»).
		$other = array( 'key' => 'f_other', 'type' => 'text', 'label' => 'Otro dato' );
		$this->assertSame( $count( array( $heading ) ) + 2, $count( array( $heading, $after, $other ) ) );
	}

	public function test_group_spacing_separates_option_titles_from_their_options_and_from_each_other(): void {
		$positions = function ( float $gap, float $spacing ): array {
			$data                    = tbreg_test_form_data();
			$options                 = array( array( 'value' => 'a', 'label' => 'A' ), array( 'value' => 'b', 'label' => 'B' ) );
			$data['fields']          = array(
				array( 'key' => 'f_head', 'type' => 'heading', 'label' => 'Programa' ),
				array( 'key' => 'f_one', 'type' => 'radio', 'label' => 'Curso', 'options' => $options ),
				array( 'key' => 'f_two', 'type' => 'radio', 'label' => 'Nivel', 'options' => $options ),
			);
			$data['settings']['pdf'] = array(
				'template'    => 'enrollment',
				'page_format' => 'japanese',
				'signatures'  => '',
				'style'       => array(
					'group_title_gap' => $gap,
					'group_spacing'   => $spacing,
				),
			);
			$pdf = ( new RegistrationPdf() )->build( Form::fromArray( $data ), array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array() );
			preg_match_all( '~ ([\d.]+) Tm <~', $this->all_content( $pdf ), $matches );
			return array_map( 'floatval', $matches[1] );
		};
		$plain  = $positions( 0, 0 );
		$spaced = $positions( 5, 7 );
		$this->assertCount( count( $plain ), $spaced );
		$shifts = array_values( array_unique( array_map( static fn ( float $a, float $b ): string => sprintf( '%.0F', $a - $b ), $plain, $spaced ) ) );
		sort( $shifts );
		// Opciones del primer grupo bajan 5; el título del segundo, 5 + 7; sus opciones, 5 + 7 + 5.
		$this->assertSame( array( '0', '5', '12', '17' ), $shifts );
	}

	public function test_truetype_reader_matches_bundled_metrics_and_rejects_unusable_fonts(): void {
		$bytes   = (string) file_get_contents( TBREG_PATH . 'assets/fonts/DejaVuSans.ttf' );
		$font    = TrueTypeFont::parse( $bytes );
		$metrics = json_decode( (string) file_get_contents( TBREG_PATH . 'assets/fonts/DejaVuSans-metrics.json' ), true );
		$this->assertSame( 'DejaVuSans', $font['name'] );
		$this->assertSame( $metrics['bbox'], $font['bbox'] );
		$this->assertSame( $metrics['ascent'], $font['ascent'] );
		$this->assertCount( count( $metrics['chars'] ), $font['chars'] );
		foreach ( array( 'A', 'ñ', 'É', '€' ) as $char ) {
			$this->assertSame( $metrics['chars'][ mb_ord( $char ) ][0], $font['chars'][ mb_ord( $char ) ][0] );
			$this->assertEqualsWithDelta( $metrics['chars'][ mb_ord( $char ) ][1], $font['chars'][ mb_ord( $char ) ][1], 1 );
		}
		$restricted = $bytes;
		$count      = unpack( 'n', substr( $bytes, 4, 2 ) )[1];
		for ( $index = 0; $index < $count; $index++ ) {
			if ( 'OS/2' === substr( $bytes, 12 + 16 * $index, 4 ) ) {
				$offset                    = unpack( 'N', substr( $bytes, 12 + 16 * $index + 8, 4 ) )[1];
				$restricted[ $offset + 9 ] = "\x02";
			}
		}
		foreach ( array( 'OTTO' . substr( $bytes, 4 ), 'no es una fuente', $restricted ) as $invalid ) {
			try {
				TrueTypeFont::parse( $invalid );
				$this->fail( 'Se aceptó una fuente que no se puede incrustar.' );
			} catch ( \InvalidArgumentException $exception ) {
				$this->assertNotSame( '', $exception->getMessage() );
			}
		}
	}

	public function test_custom_font_is_embedded_and_missing_characters_fall_back_to_the_bundled_font(): void {
		$font = TrueTypeFont::parse( (string) file_get_contents( TBREG_PATH . 'assets/fonts/DejaVuSans.ttf' ) );
		unset( $font['chars'][ mb_ord( 'Ñ' ) ] );
		$font['name'] = 'MiFuente';
		$pdf          = new PdfDocument();
		$pdf->page();
		$name = $pdf->add_font( $font );
		$this->assertSame( 'F2', $name );
		$pdf->text( 'AÑO', 20, 40, 18, '0 0 0', false, $name );
		$bytes   = $pdf->bytes();
		$content = $this->all_content( $bytes );
		$this->assertSame( array( 'F2', 'F1', 'F2' ), array_map( static fn ( array $match ): string => $match[1], array_slice( preg_match_all( '~BT /(F\d) 18\.00 Tf~', $content, $matches, PREG_SET_ORDER ) ? $matches : array(), 0 ) ) );
		$this->assertMatchesRegularExpression( '~/BaseFont /[A-Z]{6}\+MiFuente~', $bytes );
		// Solo se incrustan los glifos usados: mucho menos que la fuente completa.
		preg_match_all( '~/Length1 (\d+)~', $bytes, $lengths );
		$this->assertLessThan( 60000, min( array_map( 'intval', $lengths[1] ) ) );
		$this->assertGreaterThan( 600000, max( array_map( 'intval', $lengths[1] ) ) );
		$this->assertMatchesRegularExpression( '~/Font << /F1 \d+ 0 R /F2 \d+ 0 R >>~', $bytes );
		// Una fuente registrada pero sin texto no se incrusta.
		$unused = new PdfDocument();
		$unused->page();
		$unused->add_font( $font );
		$unused->text( 'Hola', 20, 40 );
		$this->assertStringNotContainsString( 'MiFuente', $unused->bytes() );
	}

	public function test_body_font_resource_is_used_for_measurement_wrapping_and_drawing(): void {
		$font = TrueTypeFont::parse( (string) file_get_contents( TBREG_PATH . 'assets/fonts/DejaVuSans.ttf' ) );
		$pdf  = new PdfDocument();
		$pdf->page();
		$body = $pdf->add_font( $font, 'F1' );
		$wrapped = $pdf->wrap( 'Una línea larga', 45, 10, $body );
		$this->assertGreaterThan( 1, count( $wrapped ) );
		$this->assertSame( 'Una línea larga', trim( (string) preg_replace( '/\s+/u', ' ', implode( ' ', $wrapped ) ) ) );
		$pdf->text( 'Etiqueta', 20, 40, 10, '0 0 0', false, $body );
		$content = $this->all_content( $pdf->bytes() );
		$this->assertStringContainsString( 'BT /' . $body . ' 10.00 Tf', $content );
	}

	public function test_body_and_section_fonts_default_to_the_bundled_font_even_with_a_title_font(): void {
		// Un id de adjunto ficticio que apunta a una copia de DejaVu, sin tocar la base de datos.
		$fake   = 987654;
		$filter = static fn ( $file, int $id ) => $fake === $id ? TBREG_PATH . 'assets/fonts/DejaVuSans.ttf' : $file;
		add_filter( 'get_attached_file', $filter, 10, 2 );
		try {
			$build = function ( array $pdf ): string {
				$data                    = tbreg_test_form_data();
				$data['settings']['pdf'] = array_merge(
					array(
						'template'    => 'enrollment',
						'page_format' => 'japanese',
						'signatures'  => '',
					),
					$pdf
				);
				return $this->all_content( ( new RegistrationPdf() )->build( Form::fromArray( $data ), array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array() ) );
			};
			$plain = $build( array() );
			$title = $build( array( 'title_font_id' => $fake ) );
			// Con solo fuente de título, cambian el título y el subtítulo (que la hereda); el resto sigue en F1.
			$this->assertSame( substr_count( $plain, 'BT /F1 ' ) - 2, substr_count( $title, 'BT /F1 ' ) );
			// Con fuente de cuerpo, el texto del cuerpo usa su recurso; la misma fuente en título y secciones se incrusta una vez.
			$body = $build(
				array(
					'title_font_id'   => $fake,
					'section_font_id' => $fake,
					'body_font_id'    => $fake,
				)
			);
			$this->assertLessThan( 5, substr_count( $body, 'BT /F1 ' ), 'Casi todo el texto pasa a la fuente propia.' );
			$this->assertSame( array( 'F2' ), array_values( array_unique( preg_match_all( '~BT /(F[2-9]) ~', $body, $used ) ? $used[1] : array() ) ) );
		} finally {
			remove_filter( 'get_attached_file', $filter, 10 );
		}
	}

	public function test_inline_input_labels_start_the_response_line_after_the_label_in_the_same_row(): void {
		$data                    = tbreg_test_form_data();
		$data['fields']          = array(
			array( 'key' => 'f_name', 'type' => 'text', 'label' => 'Nombre completo', 'role' => 'name' ),
			array( 'key' => 'f_age', 'type' => 'text', 'label' => 'Edad', 'width' => 'half' ),
			array( 'key' => 'f_city2', 'type' => 'text', 'label' => 'Ciudad', 'width' => 'half' ),
		);
		$data['settings']['pdf'] = array(
			'template'        => 'enrollment',
			'page_format'     => 'japanese',
			'style'           => array( 'input_label_position' => 'inline', 'input_style' => 'underline' ),
		);
		$content = $this->all_content( ( new RegistrationPdf() )->build( Form::fromArray( $data ), array( 'id' => 8, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array( 'f_name' => 'Ana', 'f_age' => '36', 'f_city2' => 'Bogotá' ) ) );
		preg_match_all( '~q [0-9.]+ [0-9.]+ [0-9.]+ rg (\d+\.\d+) ([^ ]+) (\d+\.\d+) 0\.65 re f Q~', $content, $lines, PREG_SET_ORDER );
		$this->assertNotEmpty( $lines, 'La posición inline dibuja líneas de respuesta.' );
		$this->assertGreaterThan( 34.0, (float) $lines[0][1], 'La línea no empieza en el borde de la celda: empieza después de la etiqueta.' );
		$this->assertGreaterThan( 0.0, (float) $lines[0][3], 'La línea conserva ancho después de la etiqueta.' );
	}

	public function test_fallback_font_is_validated_and_used_for_missing_cjk_characters(): void {
		if ( ! is_readable( '/System/Library/Fonts/Supplemental/Arial Unicode.ttf' ) ) {
			$this->markTestSkipped( 'Necesita Arial Unicode (macOS) como fuente CJK de prueba.' );
		}
		$primary  = 987653;
		$fallback = 987652;
		$filter   = static function ( $file, int $id ) use ( $primary, $fallback ) {
			if ( $primary === $id ) {
				return TBREG_PATH . 'assets/fonts/DejaVuSans.ttf';
			}
			if ( $fallback === $id ) {
				return '/System/Library/Fonts/Supplemental/Arial Unicode.ttf';
			}
			return $file;
		};
		add_filter( 'get_attached_file', $filter, 10, 2 );
		try {
			$this->assertSame( $fallback, PdfDesign::normalize( array( 'fallback_font_id' => $fallback ) )['fallback_font_id'] );
			$data                    = tbreg_test_form_data();
			$data['settings']['pdf'] = array(
				'template'         => 'enrollment',
				'page_format'      => 'japanese',
				'title'            => 'Japonés 日本語',
				'title_font_id'    => $primary,
				'fallback_font_id' => $fallback,
			);
			$content = $this->all_content( ( new RegistrationPdf() )->build( Form::fromArray( $data ), array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array() ) );
			$this->assertMatchesRegularExpression( '~BT /F2 [0-9]+\.00 Tf~', $content, 'Los kanji pasan a la fuente de respaldo.' );
			// Solo los kanji: el resto del texto sigue en la incluida (F1) o en la del título (F3).
			$this->assertLessThanOrEqual( 2, substr_count( $content, 'BT /F2 ' ), 'La fuente de respaldo no sustituye a DejaVu.' );
			$this->assertGreaterThan( 10, substr_count( $content, 'BT /F1 ' ) );
		} finally {
			remove_filter( 'get_attached_file', $filter, 10 );
		}
	}

	public function test_title_appearance_settings_are_validated(): void {
		$design = PdfDesign::normalize( array( 'title_size' => 24, 'title_color' => '#AABBCC', 'title_bold' => false, 'title_uppercase' => false ) );
		$this->assertSame( 24, $design['title_size'] );
		$this->assertSame( '#aabbcc', $design['title_color'] );
		$this->assertSame( '', PdfDesign::normalize( array() )['title_color'] );
		$this->assertTrue( PdfDesign::normalize( array() )['title_uppercase'] );
		foreach ( array( array( 'title_size' => 13 ), array( 'title_size' => '20' ), array( 'title_color' => 'rojo' ), array( 'title_bold' => '1' ), array( 'title_font_id' => -1 ) ) as $invalid ) {
			try {
				PdfDesign::normalize( $invalid );
				$this->fail( 'Se aceptó un ajuste de título inválido: ' . wp_json_encode( $invalid ) );
			} catch ( \InvalidArgumentException $exception ) {
				$this->assertNotSame( '', $exception->getMessage() );
			}
		}
		// Tamaño y mayúsculas cambian el texto dibujado en ambos formatos.
		foreach ( array( 'japanese', 'letter' ) as $format ) {
			$data                    = tbreg_test_form_data();
			$data['settings']['pdf'] = array(
				'template'        => 'enrollment',
				'page_format'     => $format,
				'title'           => 'Mi Título',
				'title_size'      => 28,
				'title_uppercase' => false,
			);
			$content                 = $this->all_content( ( new RegistrationPdf() )->build( Form::fromArray( $data ), array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array() ) );
			$this->assertStringContainsString( 'BT /F1 28.00 Tf', $content, $format );
		}
	}

	public function test_phase_d_header_variables_highlights_and_subtitle_lines_are_drawn(): void {
		$data                    = tbreg_test_form_data();
		$data['settings']['pdf'] = array(
			'template'        => 'enrollment',
			'page_format'     => 'japanese',
			'header_field'    => 'f_city',
			'title'           => 'Ficha {curso} [[{field:f_city}]]',
			'subtitle'        => "Primera línea\nSegunda línea",
			'highlight_color' => '#00aa00',
		);
		$form    = Form::fromArray( $data );
		$design  = $form->settings()['pdf'];
		$this->assertSame( 'Bogotá', PdfHeaderLabel::resolve_field( $form, 'f_city', array( 'f_city' => 'bogota' ) ) );
		$content = $this->all_content( ( new RegistrationPdf() )->build( $form, array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array( 'f_city' => 'bogota' ) ) );
		$this->assertStringContainsString( '0.000 0.667 0.000 rg', $content );
		$this->assertGreaterThanOrEqual( 2, substr_count( $content, ' Tj ' ), 'Las dos líneas del subtítulo y el resto del encabezado se dibujan.' );
		$data['settings']['pdf']['show_form_title'] = false;
		$without_form_title = $this->all_content( ( new RegistrationPdf() )->build( Form::fromArray( $data ), array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array( 'f_city' => 'bogota' ) ) );
		$this->assertNotSame( $content, $without_form_title, 'La línea opcional del nombre del formulario cambia el dibujo.' );
		$this->assertStringNotContainsString( '[[', $this->all_content( ( new RegistrationPdf() )->build( $form, array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array() ) ) );
		$this->assertSame( '', $design['subtitle_color'] );
	}

	public function test_sample_pdf_prints_the_test_option_in_the_header_only(): void {
		foreach ( array( 'japanese', 'letter' ) as $format ) {
			$data                    = tbreg_test_form_data();
			$data['settings']['pdf'] = array( 'template' => 'enrollment', 'page_format' => $format, 'header_field' => 'f_city' );
			$form   = Form::fromArray( $data );
			$entry  = array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' );
			$blank  = $this->all_content( ( new RegistrationPdf() )->build( $form, $entry, array() ) );
			$sample = $this->all_content( ( new RegistrationPdf() )->build( $form, $entry + array( 'sample_header' => array( 'f_city' => 'bogota' ) ), array() ) );
			$this->assertSame( substr_count( $blank, ' Tj' ) + 1, substr_count( $sample, ' Tj' ), $format );
		}
	}

	public function test_hiding_form_name_also_removes_it_as_default_subtitle(): void {
		foreach ( array( 'japanese', 'letter' ) as $format ) {
			$count = function ( bool $show ) use ( $format ): int {
				$data                    = tbreg_test_form_data();
				$data['settings']['pdf'] = array( 'template' => 'enrollment', 'page_format' => $format, 'show_form_title' => $show );
				return substr_count( $this->all_content( ( new RegistrationPdf() )->build( Form::fromArray( $data ), array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array() ) ), ' Tj' );
			};
			$this->assertLessThan( $count( true ), $count( false ), $format );
		}
	}

	public function test_phase_d_section_alignment_changes_drawn_positions_and_inherit_is_default(): void {
		$data = tbreg_test_form_data();
		$build = function ( array $style ) use ( $data ): string {
			$copy                    = $data;
			$copy['settings']['pdf'] = array( 'template' => 'enrollment', 'page_format' => 'japanese', 'style' => array_merge( array( 'section_header' => 'tab' ), $style ) );
			return $this->all_content( ( new RegistrationPdf() )->build( Form::fromArray( $copy ), array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array() ) );
		};
		$inherit = $build( array() );
		$left    = $build( array( 'section_title_alignment' => 'left' ) );
		$center  = $build( array( 'section_title_alignment' => 'center' ) );
		$this->assertSame( $inherit, $left );
		$this->assertNotSame( $left, $center );
		$this->assertSame( 'inherit', PdfStyle::defaults()['section_title_alignment'] );
	}

	public function test_header_label_prints_the_chosen_option_with_its_mapping_position_and_size(): void {
		$options = array( array( 'value' => 'ja', 'label' => 'Japonés' ), array( 'value' => 'ko', 'label' => 'Coreano' ), array( 'value' => 'zh', 'label' => 'Mandarín' ) );
		$data    = tbreg_test_form_data();
		$data['fields'] = array(
			array( 'key' => 'f_course', 'type' => 'radio', 'label' => 'Curso', 'options' => $options ),
			array( 'key' => 'f_days', 'type' => 'checkbox', 'label' => 'Días', 'options' => array( array( 'value' => 'l', 'label' => 'Lunes' ), array( 'value' => 's', 'label' => 'Sábado' ) ) ),
		);
		$design = PdfDesign::normalize(
			array(
				'template'     => 'enrollment',
				'header_field' => 'f_course',
				'header_map'   => "japonés = Japonés 日本語\nzh=Chino 中文\nmal formada",
			)
		);
		$form   = Form::fromArray( $data );
		$this->assertSame( 'Japonés 日本語', PdfHeaderLabel::resolve( $form, $design, array( 'f_course' => 'ja' ) ) );
		$this->assertSame( 'Chino 中文', PdfHeaderLabel::resolve( $form, $design, array( 'f_course' => 'zh' ) ) );
		$this->assertSame( 'Coreano', PdfHeaderLabel::resolve( $form, $design, array( 'f_course' => 'ko' ) ) );
		$this->assertSame( '', PdfHeaderLabel::resolve( $form, $design, array() ) );
		$this->assertSame( '', PdfHeaderLabel::resolve( $form, array( 'header_field' => 'f_missing' ) + $design, array( 'f_missing' => 'x' ) ) );
		$this->assertSame( 'Lunes · Sábado', PdfHeaderLabel::resolve( $form, array( 'header_field' => 'f_days' ) + $design, array( 'f_days' => array( 'l', 's' ) ) ) );
		foreach ( array( 'japanese', 'letter' ) as $format ) {
			$build = function ( array $extra, array $values ) use ( $data, $format ): string {
				$data['settings']['pdf'] = array_merge(
					array(
						'template'      => 'enrollment',
						'page_format'   => $format,
						'header_field'  => 'f_course',
						'header_size'   => 32,
						'header_top'    => 70,
						'header_margin' => 50,
					),
					$extra
				);
				return $this->all_content( ( new RegistrationPdf() )->build( Form::fromArray( $data ), array( 'id' => 9, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), $values ) );
			};
			$content = $build( array(), array( 'f_course' => 'ko' ) );
			$this->assertMatchesRegularExpression( '~BT /F\d 32\.00 Tf 1\.000 1\.000 1\.000 rg 0 Tr 1 0 0 1 50\.00 722\.00 Tm~', $content, $format );
			$this->assertStringNotContainsString( '32.00 Tf', $build( array(), array() ), $format );
			$right = $build( array( 'header_alignment' => 'right', 'header_color' => '#000000' ), array( 'f_course' => 'ko' ) );
			$this->assertMatchesRegularExpression( '~BT /F\d 32\.00 Tf 0\.000 0\.000 0\.000 rg 0 Tr 1 0 0 1 (\d+\.\d+) 722\.00 Tm~', $right, $format );
		}
		foreach ( array( array( 'header_top' => 401 ), array( 'header_margin' => 201 ), array( 'header_alignment' => 'justify' ), array( 'header_field' => 'f bad' ), array( 'header_size' => 15 ) ) as $invalid ) {
			try {
				PdfDesign::normalize( $invalid );
				$this->fail( 'Se aceptó un ajuste de encabezado inválido: ' . wp_json_encode( $invalid ) );
			} catch ( \InvalidArgumentException $exception ) {
				$this->assertNotSame( '', $exception->getMessage() );
			}
		}
	}

	public function test_watermark_must_be_boolean(): void {
		$this->expectException( \InvalidArgumentException::class );
		PdfDesign::normalize( array( 'watermark' => '1' ) );
	}

	/**
	 * Todos los streams comprimidos que se pueden descomprimir, en orden.
	 */
	private function blank_compact(): string {
		$data                    = tbreg_test_form_data();
		$data['settings']['pdf'] = array( 'template' => 'enrollment', 'page_format' => 'japanese' );
		return ( new RegistrationPdf() )->build( Form::fromArray( $data ), array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array() );
	}

	private function all_content( string $pdf ): string {
		preg_match_all( "~<< /Length (\d+) /Filter /FlateDecode>>\nstream\n~", $pdf, $matches, PREG_OFFSET_CAPTURE );
		$content = '';
		foreach ( $matches[0] as $index => $match ) {
			$content .= (string) @gzuncompress( substr( $pdf, $match[1] + strlen( $match[0] ), (int) $matches[1][ $index ][0] ) );
		}
		return $content;
	}

	/**
	 * Primer stream de contenido de página comprimido.
	 */
	private function content( string $pdf ): string {
		preg_match_all( "~<< /Length (\d+) /Filter /FlateDecode>>\nstream\n~", $pdf, $matches, PREG_OFFSET_CAPTURE );
		$match = $matches[0][0];
		return substr( $pdf, $match[1] + strlen( $match[0] ), (int) $matches[1][0][0] );
	}
}
