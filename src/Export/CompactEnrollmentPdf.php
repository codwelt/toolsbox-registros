<?php
/**
 * Formato carta amplio de inscripción y matrícula.
 *
 * @package ToolsBoxRegistros
 */

declare(strict_types=1);

namespace Codwelt\ToolsBoxRegistros\Export;

use Codwelt\ToolsBoxRegistros\Domain\Field;
use Codwelt\ToolsBoxRegistros\Domain\FieldTypeRegistry;
use Codwelt\ToolsBoxRegistros\Domain\Form;
use Codwelt\ToolsBoxRegistros\Services\Photo;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Renderiza la plantilla carta amplia sin alterar el esquema del formulario. */
final class CompactEnrollmentPdf {
	private const PAGE_WIDTH      = 612.0;
	private const PAGE_HEIGHT     = 792.0;
	private const LEFT            = 24.0;
	private const WIDTH           = 564.0;
	private const CARD_PAD_X      = 10.0;
	private const CARD_PAD_Y      = 8.0;
	private const BAND_HEIGHT     = 14.0;
	private const SUB_BAND_HEIGHT = 13.0;
	private const SUB_BAND_GAP    = 6.0;
	private const CARD_GAP        = 10.0;
	private const CHECKBOX        = 9.0;
	private const SIZE_TITLE      = 14.0;
	private const SIZE_SECTION    = 8.5;
	private const SIZE_LABEL      = 7.5;
	private const SIZE_TEXT       = 8.5;
	private const SIZE_SMALL      = 7.0;
	private const TEXT            = '0.10 0.10 0.10';
	private const MUTED           = '0.38 0.38 0.38';
	private const RULE            = '0.42 0.42 0.42';

	/** Documento PDF en construcción.
	 *
	 * @var PdfDocument
	 */
	private PdfDocument $pdf;
	/** Configuración del diseño.
	 *
	 * @var array<string,mixed>
	 */
	private array $design;
	/** Colores del documento.
	 *
	 * @var array<string,string>
	 */
	private array $colors;
	/** Imagen del logo.
	 *
	 * @var string
	 */
	private string $logo = '';
	/** Imagen de fondo.
	 *
	 * @var string
	 */
	private string $background = '';
	/** Cursor vertical.
	 *
	 * @var float
	 */
	private float $y = 0;
	/** Inicio de la tarjeta activa.
	 *
	 * @var float
	 */
	private float $card_top = -1;
	/** Fin del área reservada para la foto.
	 *
	 * @var float
	 */
	private float $photo_bottom = 0;
	/** Página actual.
	 *
	 * @var int
	 */
	private int $page = 0;
	/** Margen superior configurado.
	 *
	 * @var int
	 */
	private int $top_margin = 58;
	/** Margen inferior configurado.
	 *
	 * @var int
	 */
	private int $bottom_margin = 16;
	/** Separación entre filas.
	 *
	 * @var int
	 */
	private int $field_padding = 22;
	/** Alineación del texto.
	 *
	 * @var string
	 */
	private string $text_alignment = 'left';
	/** Alineación de títulos.
	 *
	 * @var string
	 */
	private string $title_alignment = 'left';
	/** Título de la tarjeta activa.
	 *
	 * @var string
	 */
	private string $card_title = '';

	/**
	 * Genera el PDF de inscripción.
	 *
	 * @param Form                $form   Esquema sin modificar.
	 * @param array<string,mixed> $entry  Metadatos de la inscripción.
	 * @param array<string,mixed> $values Valores guardados.
	 * @return string PDF generado.
	 */
	public function build( Form $form, array $entry, array $values ): string {
		$this->pdf             = new PdfDocument( self::PAGE_WIDTH, self::PAGE_HEIGHT );
		$this->design          = $form->settings()['pdf'];
		$this->top_margin      = (int) ( $this->design['top_margin'] ?? 58 );
		$this->bottom_margin   = (int) ( $this->design['bottom_margin'] ?? 16 );
		$this->field_padding   = (int) ( $this->design['field_padding'] ?? 22 );
		$this->text_alignment  = (string) ( $this->design['text_alignment'] ?? 'left' );
		$this->title_alignment = (string) ( $this->design['title_alignment'] ?? 'left' );
		$this->colors          = array(
			'primary' => PdfDesign::rgb( $this->design['primary_color'] ),
			'accent'  => PdfDesign::rgb( $this->design['accent_color'] ),
		);
		$this->logo            = PdfDesign::logo( $this->design['logo_id'] );
		$this->background      = PdfDesign::background( $this->design['page_background'], $this->design['page_background_id'] );
		$this->new_page( true );
		$this->header( $form, $entry );
		$this->render_fields( $form, $values );
		$this->render_information();
		$this->render_consent( $form, $values );
		$this->render_signatures();
		$this->close_card();
		return $this->pdf->bytes();
	}

	/**
	 * Crea una página y prepara sus márgenes y recursos.
	 *
	 * @param bool $first Indica si es la primera página.
	 */
	private function new_page( bool $first = false ): void {
		$this->close_card();
		$this->pdf->page();
		++$this->page;
		$this->photo_bottom = 0;
		if ( '' !== $this->background ) {
			$this->pdf->background( $this->background );
		}
		if ( '' !== $this->logo && $this->design['watermark'] ) {
			$this->pdf->photo( $this->logo, 126, 216, 360, 360, 0.07 );
		}
		$this->footer();
		if ( ! $first && 'none' === $this->design['page_background'] ) {
			$this->pdf->rectangle( 0, 0, self::PAGE_WIDTH, 44, $this->colors['primary'] );
			$this->aligned_text( mb_strtoupper( (string) $this->design['title'] ), self::LEFT, self::WIDTH, 26, 10, '1 1 1', true, true );
		}
		$this->y = max( 52, $this->top_margin );
		if ( ! $first && 'none' === $this->design['page_background'] ) {
			$this->y = max( 36, $this->top_margin - 48 );
		}
	}

	/** Dibuja el pie y el número de página. */
	private function footer(): void {
		$base   = self::PAGE_HEIGHT - max( 8, $this->bottom_margin / 2 );
		$footer = trim( (string) $this->design['footer'] );
		if ( '' !== $footer ) {
			$this->aligned_text( $footer, self::LEFT, self::WIDTH - 70, $base, self::SIZE_SMALL, self::MUTED );
		}
		$page_label = __( 'Página', 'toolsbox-registros' ) . ' ' . $this->page;
		$this->aligned_text( $page_label, self::LEFT + self::WIDTH - 58, 58, $base, self::SIZE_SMALL, self::MUTED, false, false, 'right' );
	}

	/**
	 * Dibuja la cabecera y el marcador de fecha.
	 *
	 * @param Form                $form  Formulario.
	 * @param array<string,mixed> $entry Metadatos de la inscripción.
	 */
	private function header( Form $form, array $entry ): void {
		$title     = '' !== trim( (string) $this->design['title'] ) ? (string) $this->design['title'] : __( 'Formato de inscripción y matrícula', 'toolsbox-registros' );
		$subtitle  = '' !== trim( (string) $this->design['subtitle'] ) ? explode( "\n", (string) $this->design['subtitle'] )[0] : (string) $form->get( 'title' );
		$available = self::WIDTH;
		if ( 'none' !== $this->design['page_background'] || '' !== $this->logo ) {
			$available -= 110;
		}
		if ( '' !== $this->logo ) {
			$this->pdf->photo( $this->logo, self::LEFT + self::WIDTH - 96, 52, 84, 84 );
		}
		if ( 'none' === $this->design['page_background'] ) {
			$this->pdf->rectangle( 0, 0, self::PAGE_WIDTH, 48, $this->colors['primary'] );
			$this->aligned_text( mb_strtoupper( $title ), self::LEFT, $available, 22, self::SIZE_TITLE, '1 1 1', true, true );
			$this->aligned_text( mb_strtoupper( $subtitle ), self::LEFT, $available, 39, self::SIZE_SECTION, '1 1 1', false, true );
		} else {
			$title_y = max( 44, $this->top_margin - 48 );
			$this->aligned_text( mb_strtoupper( $title ), self::LEFT, $available, $title_y, self::SIZE_TITLE, $this->colors['primary'], true, true );
			$this->aligned_text( mb_strtoupper( $subtitle ), self::LEFT, $available, $title_y + 17, self::SIZE_SECTION, $this->colors['primary'], false, true );
		}
		$date       = 0 === (int) ( $entry['id'] ?? 0 ) ? __( 'DD / MM / AAAA', 'toolsbox-registros' ) : get_date_from_gmt( (string) $entry['created_at'], 'd/m/Y' );
		$date_y     = 'none' === $this->design['page_background'] ? 64 : max( 78, $this->top_margin - 12 );
		$date_width = $this->pdf->width( __( 'Fecha', 'toolsbox-registros' ), self::SIZE_TEXT ) + 98;
		$date_x     = 'center' === $this->title_alignment ? self::LEFT + ( $available - $date_width ) / 2 : ( 'right' === $this->title_alignment ? self::LEFT + $available - $date_width : self::LEFT );
		$this->pdf->text( __( 'Fecha', 'toolsbox-registros' ), $date_x, $date_y, self::SIZE_TEXT, self::TEXT, true );
		$marker_x = $date_x + $this->pdf->width( __( 'Fecha', 'toolsbox-registros' ), self::SIZE_TEXT ) + 8;
		$this->pdf->text( $date, $marker_x, $date_y, self::SIZE_TEXT, self::MUTED );
		$this->pdf->rectangle( $marker_x, $date_y + 3, 90, 0.65, self::RULE );
		$this->y    = max( $this->y, $date_y + 20, $this->top_margin );
		$form_title = trim( (string) $form->get( 'title' ) );
		$duplicate  = '' !== $form_title && ( mb_strtolower( $form_title ) === mb_strtolower( trim( $title ) ) || false !== mb_stripos( (string) $this->design['subtitle'], $form_title ) );
		if ( ! $duplicate ) {
			$this->aligned_text( mb_strtoupper( $form_title ), self::inner_left(), self::inner_width(), $this->y, self::SIZE_TEXT, self::TEXT, true, true );
			$this->y += 15;
		}
	}

	/**
	 * Renderiza campos, opciones y tarjetas principales.
	 *
	 * @param Form                $form   Formulario.
	 * @param array<string,mixed> $values Valores guardados.
	 */
	private function render_fields( Form $form, array $values ): void {
		$inputs   = array();
		$choices  = array();
		$headings = array();
		$photo    = '';
		foreach ( $form->fields() as $field ) {
			$type = (string) $field->get( 'type' );
			if ( $field->get( 'archived' ) || in_array( $type, array( 'hidden', 'consent' ), true ) ) {
				continue;
			}
			if ( 'photo' === $type ) {
				$photo = Photo::jpeg( (string) ( $values[ $field->key() ] ?? '' ) );
			} elseif ( 'heading' === $type ) {
				$headings[] = $field;
			} elseif ( $this->design['show_options'] && array() !== $field->get( 'options' ) ) {
				$choices[] = $field;
			} else {
				$inputs[] = $field;
			}
		}
		$this->card_start( __( 'Información personal', 'toolsbox-registros' ), 100 );
		$this->render_photo( $photo );
		$this->render_input_rows( $inputs, $values );
		$this->card_end();
		if ( array() !== $headings ) {
			$this->render_heading_groups( $form, $values );
			return;
		}
		$this->render_choice_card( __( 'Programa, nivel y modalidad', 'toolsbox-registros' ), array_slice( $choices, 0, 4 ), $values );
		$this->render_choice_card( __( 'Horario de clases', 'toolsbox-registros' ), array_slice( $choices, 4 ), $values );
	}

	/**
	 * Renderiza grupos delimitados por campos heading.
	 *
	 * @param Form                $form   Formulario.
	 * @param array<string,mixed> $values Valores guardados.
	 */
	private function render_heading_groups( Form $form, array $values ): void {
		$current = array();
		$title   = '';
		foreach ( $form->fields() as $field ) {
			if ( $field->get( 'archived' ) || in_array( $field->get( 'type' ), array( 'hidden', 'photo', 'consent' ), true ) ) {
				continue;
			}
			if ( 'heading' === $field->get( 'type' ) ) {
				if ( '' !== $title ) {
					$this->render_heading_group( $title, $current, $values );
				}
				$title   = (string) $field->get( 'label' );
				$current = array();
				continue;
			}
			$current[] = $field;
		}
		if ( '' !== $title ) {
			$this->render_heading_group( $title, $current, $values );
		}
	}

	/**
	 * Renderiza un grupo de campos.
	 *
	 * @param string              $title  Título del grupo.
	 * @param array<int,Field>    $fields Campos del grupo.
	 * @param array<string,mixed> $values Valores guardados.
	 */
	private function render_heading_group( string $title, array $fields, array $values ): void {
		$inputs  = array_filter( $fields, static fn ( Field $field ): bool => array() === $field->get( 'options' ) );
		$choices = array_filter( $fields, static fn ( Field $field ): bool => array() !== $field->get( 'options' ) );
		$this->card_start( $title, 40 );
		$this->render_input_rows( array_values( $inputs ), $values );
		$this->render_choice_fields( array_values( $choices ), $values );
		$this->card_end();
	}

	/**
	 * Agrupa campos de texto por su ancho configurado.
	 *
	 * @param array<int,Field>    $fields Campos de texto.
	 * @param array<string,mixed> $values Valores guardados.
	 */
	private function render_input_rows( array $fields, array $values ): void {
		$rows = array();
		$row  = array();
		$used = 0.0;
		foreach ( $fields as $field ) {
			$share = $this->share( $field );
			if ( array() !== $row && ( 1.0 === $share || $used + $share > 1.001 ) ) {
				$rows[] = $row;
				$row    = array();
				$used   = 0.0;
			}
			$row[] = array( $field, $share );
			$used += $share;
			if ( 1.0 === $share ) {
				$rows[] = $row;
				$row    = array();
				$used   = 0.0;
			}
		}
		if ( array() !== $row ) {
			$rows[] = $row;
		}
		foreach ( $rows as $index => $input_row ) {
			$this->input_row( $input_row, $values, $index < count( $rows ) - 1 );
		}
	}

	/**
	 * Dibuja una fila de campos de texto.
	 *
	 * @param array<int,array{0:Field,1:float}> $row     Celdas de la fila.
	 * @param array<string,mixed>               $values  Valores guardados.
	 * @param bool                              $advance Avanza al siguiente renglón.
	 */
	private function input_row( array $row, array $values, bool $advance = true ): void {
		$this->ensure( $this->field_padding );
		$total = $this->inner_width();
		$x     = $this->inner_left();
		foreach ( $row as $item ) {
			$field       = $item[0];
			$share       = $item[1];
			$width       = $total * $share - ( count( $row ) > 1 ? 8 : 0 );
			$label       = mb_strtoupper( (string) $field->get( 'label' ) );
			$label_lines = array_slice( $this->pdf->wrap( $label, $width, self::SIZE_LABEL ), 0, 2 );
			$label_y     = $this->y;
			foreach ( $label_lines as $index => $line ) {
				$this->aligned_text( $line, $x, $width, $label_y + $index * 9, self::SIZE_LABEL, self::TEXT, true );
			}
			$value = $values[ $field->key() ] ?? '';
			$text  = '';
			if ( '' !== (string) $value ) {
				$text = ( new FieldTypeRegistry() )->get( $field->get( 'type' ) )->toExport( $value, $field );
			}
			$value_y = $label_y + count( $label_lines ) * 9 - 1;
			$this->aligned_text( (string) $text, $x + 2, $width - 4, $value_y, self::SIZE_TEXT, self::TEXT );
			$this->pdf->rectangle( $x, $value_y + 3, $width, 0.65, self::RULE );
			$x += $total * $share;
		}
		if ( $advance ) {
			$this->y += $this->field_padding;
		}
	}

	/**
	 * Dibuja el recuadro de fotografía.
	 *
	 * @param string $photo JPEG de la fotografía.
	 */
	private function render_photo( string $photo ): void {
		if ( ! $this->design['photo_box'] && '' === $photo ) {
			return;
		}
		$x = self::inner_left() + $this->base_inner_width() - 74;
		$this->pdf->rounded_outline( $x, $this->y, 64, 76, 5, self::RULE, 0.8 );
		if ( '' !== $photo ) {
			$this->pdf->photo( $photo, $x + 3, $this->y + 3, 58, 70 );
		} else {
			$this->aligned_text( __( 'Foto', 'toolsbox-registros' ), $x, 64, $this->y + 41, self::SIZE_TEXT, self::MUTED, false, false, 'center' );
		}
		$this->photo_bottom = $this->y + 86;
	}

	/**
	 * Renderiza una tarjeta de opciones.
	 *
	 * @param string              $title  Título de la tarjeta.
	 * @param array<int,Field>    $fields Campos de opciones.
	 * @param array<string,mixed> $values Valores guardados.
	 */
	private function render_choice_card( string $title, array $fields, array $values ): void {
		if ( array() === $fields ) {
			return;
		}
		$this->card_start( $title, 40 );
		$this->render_choice_fields( $fields, $values );
		$this->card_end();
	}

	/**
	 * Agrupa los campos de opciones por ancho.
	 *
	 * @param array<int,Field>    $fields Campos de opciones.
	 * @param array<string,mixed> $values Valores guardados.
	 */
	private function render_choice_fields( array $fields, array $values ): void {
		$group = array();
		$used  = 0.0;
		foreach ( $fields as $field ) {
			$share = $this->share( $field );
			if ( array() !== $group && ( $share >= 1 || $used + $share > 1.001 ) ) {
				$this->choice_group( $group, $values );
				$group = array();
				$used  = 0.0;
			}
			$group[] = array( $field, $share );
			$used   += $share;
			if ( $share >= 1 ) {
				$this->choice_group( $group, $values );
				$group = array();
				$used  = 0.0;
			}
		}
		if ( array() !== $group ) {
			$this->choice_group( $group, $values );
		}
	}

	/**
	 * Dibuja un grupo de opciones en columnas.
	 *
	 * @param array<int,array{0:Field,1:float}> $group  Grupo de campos.
	 * @param array<string,mixed>               $values Valores guardados.
	 */
	private function choice_group( array $group, array $values ): void {
		$total  = $this->inner_width();
		$height = 0.0;
		foreach ( $group as $item ) {
			$height = max( $height, $this->choice_height( $item[0], $total * $item[1] - 8 ) );
		}
		$this->ensure( $height );
		$start  = $this->y;
		$x      = $this->inner_left();
		$bottom = $start;
		foreach ( $group as $item ) {
			$this->y = $start;
			$this->choice_field( $item[0], $values, $x, $total * $item[1] - 8 );
			$bottom = max( $bottom, $this->y );
			$x     += $total * $item[1];
		}
		$this->y = $bottom;
	}

	/**
	 * Mide la altura de un campo de opciones.
	 *
	 * @param Field $field Campo de opciones.
	 * @param float $width Ancho disponible.
	 * @return float Altura calculada.
	 */
	private function choice_height( Field $field, float $width ): float {
		$options = $field->get( 'options' );
		$columns = $this->option_columns_count( $options, $width );
		$rows    = (int) ceil( count( $options ) / $columns );
		return self::SUB_BAND_HEIGHT + self::SUB_BAND_GAP + 7 + max( 0, $rows - 1 ) * 15 + 2;
	}

	/**
	 * Calcula columnas según el texto real de las opciones.
	 *
	 * @param array<int,array<string,mixed>> $options Opciones.
	 * @param float                          $width   Ancho disponible.
	 * @return int Número de columnas.
	 */
	private function option_columns_count( array $options, float $width ): int {
		$count   = count( $options );
		$longest = 0.0;
		foreach ( $options as $option ) {
			$longest = max( $longest, $this->pdf->width( (string) $option['label'], self::SIZE_TEXT ) );
		}
		return max( 1, min( 4, (int) floor( $width / max( 1, $longest + 24 ) ) ) );
	}

	/**
	 * Dibuja un campo de opciones.
	 *
	 * @param Field               $field  Campo.
	 * @param array<string,mixed> $values Valores guardados.
	 * @param float               $x      Posición horizontal.
	 * @param float               $width  Ancho disponible.
	 */
	private function choice_field( Field $field, array $values, float $x, float $width ): void {
		$title     = mb_strtoupper( (string) $field->get( 'label' ) );
		$bar_width = min( $width, $this->pdf->width( $title, self::SIZE_SECTION ) + 16 );
		$this->pdf->rectangle( $x, $this->y, $bar_width, self::SUB_BAND_HEIGHT, $this->colors['accent'] );
		$this->aligned_text( $title, $x + 5, $bar_width - 10, $this->y + 9.5, self::SIZE_SECTION, '1 1 1', true, true );
		$this->y   += self::SUB_BAND_HEIGHT + self::SUB_BAND_GAP + 7;
		$options    = $field->get( 'options' );
		$selected   = is_array( $values[ $field->key() ] ?? null ) ? array_map( 'strval', $values[ $field->key() ] ) : array( (string) ( $values[ $field->key() ] ?? '' ) );
		$columns    = $this->option_columns_count( $options, $width );
		$cell_width = $width / $columns;
		foreach ( array_chunk( $options, $columns ) as $row ) {
			$this->ensure( 15 );
			foreach ( $row as $index => $option ) {
				$cell_x  = $x + $index * $cell_width;
				$checked = in_array( (string) $option['value'], $selected, true );
				$this->checkbox( $cell_x, $this->y, $checked );
				$this->aligned_text( (string) $option['label'], $cell_x + 13, $cell_width - 13, $this->y, self::SIZE_TEXT, self::TEXT );
			}
			$this->y += 15;
		}
		$this->y -= 13;
	}

	/**
	 * Dibuja una casilla alineada con una línea base.
	 *
	 * @param float $x        Posición horizontal.
	 * @param float $baseline Línea base del texto.
	 * @param bool  $checked  Indica si está marcada.
	 */
	private function checkbox( float $x, float $baseline, bool $checked ): void {
		$this->pdf->outline( $x, $baseline - 7, self::CHECKBOX, self::CHECKBOX, self::TEXT, 0.75 );
		if ( $checked ) {
			$this->pdf->rectangle( $x + 2, $baseline - 5, 5, 5, $this->colors['primary'] );
		}
	}

	/** Renderiza los textos logísticos y las condiciones configuradas. */
	private function render_information(): void {
		$sections = array(
			__( 'Aspectos logísticos del aprendizaje', 'toolsbox-registros' ) => (string) ( $this->design['learning_logistics_html'] ?? $this->design['intro'] ),
			__( 'Condiciones de la matrícula', 'toolsbox-registros' ) => (string) ( $this->design['enrollment_conditions_html'] ?? $this->design['terms'] ),
		);
		foreach ( $sections as $title => $html ) {
			$lines = $this->plain_lines( $html );
			if ( array() === $lines ) {
				continue;
			}
			$this->card_start( $title, 24 );
			foreach ( $lines as $line ) {
				foreach ( $this->pdf->wrap( $line, $this->inner_width(), self::SIZE_TEXT ) as $wrapped ) {
					$this->ensure( 11 );
					$this->aligned_text( $wrapped, $this->inner_left(), $this->inner_width(), $this->y, self::SIZE_TEXT, self::TEXT );
					$this->y += 11;
				}
			}
			$this->card_end();
		}
	}

	/**
	 * Renderiza el consentimiento.
	 *
	 * @param Form                $form   Formulario.
	 * @param array<string,mixed> $values Valores guardados.
	 */
	private function render_consent( Form $form, array $values ): void {
		foreach ( $form->fields() as $field ) {
			if ( 'consent' !== $field->get( 'type' ) || $field->get( 'archived' ) ) {
				continue;
			}
			$this->card_start( __( 'Validación', 'toolsbox-registros' ), 30 );
			$this->ensure( 18 );
			$checked = '1' === (string) ( $values[ $field->key() ] ?? '' );
			$this->checkbox( $this->inner_left(), $this->y, $checked );
			foreach ( $this->pdf->wrap( (string) $field->get( 'label' ), $this->inner_width() - 14, self::SIZE_TEXT ) as $line ) {
				$this->aligned_text( $line, $this->inner_left() + 13, $this->inner_width() - 13, $this->y, self::SIZE_TEXT, self::TEXT );
				$this->y += 11;
			}
			$this->card_end();
		}
	}

	/** Renderiza las líneas de firma. */
	private function render_signatures(): void {
		$labels = array_values( array_filter( array_map( 'trim', explode( "\n", str_replace( "\r", '', (string) $this->design['signatures'] ) ) ) ) );
		if ( array() === $labels ) {
			return;
		}
		$this->card_start( __( 'Firmas', 'toolsbox-registros' ), 34 );
		$width = $this->inner_width() / min( 2, count( $labels ) );
		foreach ( array_slice( $labels, 0, 2 ) as $index => $label ) {
			$x = $this->inner_left() + $index * $width;
			$this->pdf->rectangle( $x + 6, $this->y + 19, $width - 12, 0.7, self::TEXT );
			$this->aligned_text( $label, $x + 6, $width - 12, $this->y + 31, self::SIZE_TEXT, self::TEXT, false, false, 'center' );
		}
		$this->y += 35;
		$this->card_end();
	}

	/**
	 * Convierte HTML en líneas de texto plano.
	 *
	 * @param string $html Contenido HTML.
	 * @return array<string> Líneas limpias.
	 */
	private function plain_lines( string $html ): array {
		$text = trim( wp_strip_all_tags( $html, true ) );
		if ( '' === $text ) {
			return array();
		}
		$lines = preg_split( '/\R+/', $text );
		return array_values( array_filter( array_map( static fn ( string $line ): string => trim( preg_replace( '/\s+/', ' ', $line ) ), $lines ) ) );
	}

	/**
	 * Abre una tarjeta garantizando que su primera fila quepa.
	 *
	 * @param string $title       Título de la tarjeta.
	 * @param float  $min_content Altura mínima del contenido.
	 */
	private function card_start( string $title, float $min_content ): void {
		$this->close_card();
		$this->ensure( self::BAND_HEIGHT + self::CARD_PAD_Y + $min_content + self::CARD_PAD_Y );
		$this->card_top   = $this->y;
		$this->card_title = $title;
		$this->pdf->rounded_rectangle_top( self::LEFT, $this->y, self::WIDTH, self::BAND_HEIGHT, 5, $this->colors['accent'] );
		$this->aligned_text( mb_strtoupper( $title ), $this->inner_left(), $this->inner_width(), $this->y + 9.5, self::SIZE_SECTION, '1 1 1', true, true );
		$this->y           += self::BAND_HEIGHT + self::CARD_PAD_Y + self::SIZE_LABEL;
		$this->photo_bottom = 0;
	}

	/** Cierra la tarjeta actual y reserva su separación. */
	private function card_end(): void {
		if ( $this->card_top < 0 ) {
			return;
		}
		$this->y = max( $this->y, $this->photo_bottom ) + self::CARD_PAD_Y;
		$this->pdf->rounded_outline( self::LEFT, $this->card_top, self::WIDTH, max( 24, $this->y - $this->card_top ), 5, $this->colors['accent'], 0.7 );
		$this->pdf->rounded_rectangle_top( self::LEFT, $this->card_top, self::WIDTH, self::BAND_HEIGHT, 5, $this->colors['accent'] );
		$this->aligned_text( mb_strtoupper( $this->card_title ), $this->inner_left(), $this->inner_width(), $this->card_top + 9.5, self::SIZE_SECTION, '1 1 1', true, true );
		$this->card_top     = -1;
		$this->card_title   = '';
		$this->photo_bottom = 0;
		$this->y           += self::CARD_GAP;
	}

	/** Cierra una tarjeta si existe. */
	private function close_card(): void {
		$this->card_end();
	}

	/**
	 * Salta de página si no queda espacio suficiente.
	 *
	 * @param float $height Altura necesaria.
	 */
	private function ensure( float $height ): void {
		if ( $this->y + $height <= self::PAGE_HEIGHT - $this->bottom_margin ) {
			return;
		}
		$this->close_card();
		$this->new_page();
	}

	/**
	 * Devuelve la proporción horizontal configurada para un campo.
	 *
	 * @param Field $field Campo.
	 * @return float Proporción del ancho.
	 */
	private function share( Field $field ): float {
		return array(
			'half'  => 0.5,
			'third' => 1 / 3,
		)[ $field->get( 'width' ) ] ?? 1.0;
	}

	/** Devuelve el inicio del contenido dentro de una tarjeta. */
	private function inner_left(): float {
		return self::LEFT + self::CARD_PAD_X;
	}

	/** Devuelve el ancho útil, descontando la foto cuando corresponde. */
	private function inner_width(): float {
		$width = $this->base_inner_width();
		return $this->y < $this->photo_bottom ? $width - 86 : $width;
	}

	/** Devuelve el ancho útil base de una tarjeta. */
	private function base_inner_width(): float {
		return self::WIDTH - 2 * self::CARD_PAD_X;
	}

	/**
	 * Ajusta un texto a una sola línea.
	 *
	 * @param string $text  Texto.
	 * @param float  $width Ancho disponible.
	 * @param float  $size  Tamaño de fuente.
	 * @return string Línea ajustada.
	 */
	private function fit( string $text, float $width, float $size ): string {
		return $this->pdf->wrap( $text, $width, $size )[0] ?? '';
	}

	/**
	 * Dibuja texto con alineación configurable.
	 *
	 * @param string      $text      Texto.
	 * @param float       $x         Posición horizontal.
	 * @param float       $width     Ancho disponible.
	 * @param float       $y         Posición vertical.
	 * @param float       $size      Tamaño de fuente.
	 * @param string      $color     Color PDF.
	 * @param bool        $bold      Negrita.
	 * @param bool        $title     Usa alineación de títulos.
	 * @param string|null $alignment Alineación explícita.
	 */
	private function aligned_text( string $text, float $x, float $width, float $y, float $size, string $color, bool $bold = false, bool $title = false, ?string $alignment = null ): void {
		$line       = $this->fit( $text, $width, $size );
		$alignment  = $alignment ?? ( $title ? $this->title_alignment : $this->text_alignment );
		$text_width = $this->pdf->width( $line, $size );
		$offset     = 'center' === $alignment ? ( $width - $text_width ) / 2 : ( 'right' === $alignment ? $width - $text_width : 0 );
		$this->pdf->text( $line, $x + max( 0, $offset ), $y, $size, $color, $bold );
	}
}
