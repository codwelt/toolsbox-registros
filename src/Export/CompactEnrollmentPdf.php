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
	private const PAGE_WIDTH   = 612.0;
	private const PAGE_HEIGHT  = 792.0;
	private const LEFT         = 24.0;
	private const WIDTH        = 564.0;
	private const SUB_BAND_GAP = 6.0;
	private const SIZE_TITLE   = 14.0;
	private const SIZE_SMALL   = 7.0;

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
	/** Estilos gráficos validados.
	 *
	 * @var array<string,mixed>
	 */
	private array $style;
	/** Colores del documento, ya convertidos al formato del PDF.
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
	/**
	 * Borde inferior del membrete del fondo, en puntos.
	 *
	 * @var float
	 */
	private float $letterhead = 0.0;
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
	/** Posición del contenido de la página donde empieza la tarjeta activa.
	 *
	 * @var int
	 */
	private int $card_mark = 0;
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
	/**
	 * Recurso de la fuente del título.
	 *
	 * @var string
	 */
	private string $title_font = 'F1';
	/**
	 * Nombre de la opción elegida en el encabezado.
	 *
	 * @var PdfHeaderLabel|null
	 */
	private ?PdfHeaderLabel $header_label = null;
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
		$this->style           = PdfStyle::normalize( $this->design['style'] ?? array() );
		$this->top_margin      = (int) ( $this->design['top_margin'] ?? 58 );
		$this->bottom_margin   = (int) ( $this->design['bottom_margin'] ?? 16 );
		$this->field_padding   = (int) ( $this->design['field_padding'] ?? 22 );
		$this->text_alignment  = (string) ( $this->design['text_alignment'] ?? 'left' );
		$this->title_alignment = (string) ( $this->design['title_alignment'] ?? 'left' );
		$this->colors          = $this->resolve_colors();
		$this->logo            = PdfDesign::logo( $this->design['logo_id'] );
		$title_font            = PdfDesign::font( (int) ( $this->design['title_font_id'] ?? 0 ) );
		$this->title_font      = null === $title_font ? 'F1' : $this->pdf->add_font( $title_font );
		$this->header_label    = new PdfHeaderLabel( $this->pdf, $form, $this->design, $values, $this->title_font );
		$this->background      = PdfDesign::background( $this->design['page_background'], $this->design['page_background_id'] );
		$this->letterhead      = PdfDesign::letterhead_bottom( $this->background, self::PAGE_HEIGHT );
		$this->new_page( true );
		$this->header( $form, $entry );
		$this->render_fields( $form, $values );
		$this->render_information( $form );
		$this->render_office();
		$this->render_consent( $form, $values );
		$this->render_signatures();
		$this->close_card();
		return $this->pdf->bytes();
	}

	/**
	 * Convierte los colores configurados, resolviendo los que heredan del diseño.
	 *
	 * Un color vacío hereda del color de títulos de sección o del principal;
	 * los rellenos vacíos significan «sin relleno».
	 *
	 * @return array<string,string>
	 */
	private function resolve_colors(): array {
		$style  = $this->style;
		$rgb    = static fn ( string $hex ): string => '' === $hex ? '' : PdfDesign::rgb( $hex );
		$pick   = static fn ( string ...$hex ): string => PdfDesign::rgb( (string) current( array_filter( $hex ) ) );
		$accent = (string) $this->design['accent_color'];
		$main   = (string) $this->design['primary_color'];
		return array(
			'primary'         => PdfDesign::rgb( $main ),
			'section_bg'      => $pick( $style['section_title_background'], $accent ),
			'section_text'    => PdfDesign::rgb( $style['section_title_color'] ),
			'card_border'     => $pick( $style['card_border_color'], $accent ),
			'card_fill'       => $rgb( $style['card_background'] ),
			'group_bg'        => $pick( $style['group_title_background'], $accent ),
			'group_text'      => PdfDesign::rgb( $style['group_title_color'] ),
			'label'           => PdfDesign::rgb( $style['label_color'] ),
			'value'           => PdfDesign::rgb( $style['value_color'] ),
			'line'            => PdfDesign::rgb( $style['input_line_color'] ),
			'input_fill'      => $rgb( $style['input_background'] ),
			'checkbox_border' => PdfDesign::rgb( $style['checkbox_border_color'] ),
			'checkbox_fill'   => $rgb( $style['checkbox_background'] ),
			'checkbox_mark'   => $pick( $style['checkbox_mark_color'], $main ),
			'radio_border'    => $pick( $style['radio_border_color'], $style['checkbox_border_color'] ),
			'radio_mark'      => $pick( $style['radio_mark_color'], $style['checkbox_mark_color'], $main ),
			'option_text'     => PdfDesign::rgb( $style['option_text_color'] ),
			'stripe'          => PdfDesign::rgb( $style['stripe_color'] ),
			'text'            => PdfDesign::rgb( $style['text_color'] ),
			'muted'           => PdfDesign::rgb( $style['muted_color'] ),
			'photo_border'    => PdfDesign::rgb( $style['photo_border_color'] ),
		);
	}

	/**
	 * Lee un estilo numérico.
	 *
	 * @param string $name Nombre del estilo.
	 * @return float
	 */
	private function num( string $name ): float {
		return (float) $this->style[ $name ];
	}

	/** Altura de la banda de título de sección. */
	private function band_height(): float {
		return max( 14.0, $this->num( 'section_title_size' ) + 5.5 );
	}

	/** Altura de la banda de título de un grupo de opciones. */
	private function sub_band_height(): float {
		return $this->band_height() - 1;
	}

	/**
	 * Distancia desde el borde superior de una banda hasta la línea base del texto.
	 *
	 * @param float $height Altura de la banda.
	 * @return float
	 */
	private function band_baseline( float $height ): float {
		return $height / 2 + 2.5 * $this->num( 'section_title_size' ) / 8.5;
	}

	/**
	 * Aplica la capitalización configurada.
	 *
	 * @param string $text  Texto.
	 * @param string $style Estilo booleano que activa las mayúsculas.
	 * @return string
	 */
	private function caps( string $text, string $style ): string {
		return $this->style[ $style ] ? mb_strtoupper( $text ) : $text;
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
			$this->aligned_text( $this->title_case( (string) $this->design['title'] ), self::LEFT, self::WIDTH, 26, 10, '' !== $this->design['title_color'] ? PdfDesign::rgb( $this->design['title_color'] ) : '1 1 1', (bool) $this->design['title_bold'], true, null, $this->title_font );
		}
		$this->y = max( 52, $this->top_margin );
		if ( ! $first && 'none' === $this->design['page_background'] ) {
			$this->y = max( 36, $this->top_margin - 48 );
		} elseif ( ! $first && $this->letterhead > 0 ) {
			// En las páginas siguientes no hay cabecera: el contenido empieza bajo el membrete.
			$this->y = max( $this->y, $this->letterhead + 10 + ( 'tab' === $this->style['section_header'] ? $this->band_height() / 2 : 0 ) );
		}
		if ( ! $first ) {
			$this->header_label?->draw( self::PAGE_WIDTH, false );
		}
	}

	/** Dibuja el pie y el número de página. */
	private function footer(): void {
		$base   = self::PAGE_HEIGHT - max( 8, $this->bottom_margin / 2 );
		$footer = trim( (string) $this->design['footer'] );
		if ( '' !== $footer ) {
			$this->aligned_text( $footer, self::LEFT, self::WIDTH - 70, $base, self::SIZE_SMALL, $this->colors['muted'] );
		}
		$page_label = __( 'Página', 'toolsbox-registros' ) . ' ' . $this->page;
		$this->aligned_text( $page_label, self::LEFT + self::WIDTH - 58, 58, $base, self::SIZE_SMALL, $this->colors['muted'], false, false, 'right' );
	}

	/**
	 * Dibuja la cabecera y el marcador de fecha.
	 *
	 * @param Form                $form  Formulario.
	 * @param array<string,mixed> $entry Metadatos de la inscripción.
	 */
	private function header( Form $form, array $entry ): void {
		$text_size = $this->num( 'text_size' );
		$title     = '' !== trim( (string) $this->design['title'] ) ? (string) $this->design['title'] : __( 'Formato de inscripción y matrícula', 'toolsbox-registros' );
		$subtitle  = '' !== trim( (string) $this->design['subtitle'] ) ? explode( "\n", (string) $this->design['subtitle'] )[0] : (string) $form->get( 'title' );
		$available = self::WIDTH;
		if ( 'none' !== $this->design['page_background'] || '' !== $this->logo ) {
			$available -= 110;
		}
		if ( '' !== $this->logo ) {
			$this->pdf->photo( $this->logo, self::LEFT + self::WIDTH - 96, 52, 84, 84 );
		}
		$font       = $this->title_font;
		$size       = $this->design['title_size'] > 0 ? (float) $this->design['title_size'] : self::SIZE_TITLE;
		$bold       = (bool) $this->design['title_bold'];
		$sub_size   = $this->num( 'section_title_size' );
		$band_mode  = 'none' === $this->design['page_background'];
		$title_rgb  = '' !== $this->design['title_color'] ? PdfDesign::rgb( $this->design['title_color'] ) : ( $band_mode ? '1 1 1' : $this->colors['primary'] );
		$sub_rgb    = $band_mode ? '1 1 1' : $this->colors['primary'];
		$title_line = $this->title_case( $title );
		// Un título que no cabe en una línea se reduce en lugar de cortarse.
		while ( $size > 10 && $this->pdf->width( $title_line, $size, $font ) > $available ) {
			$size -= 0.5;
		}
		$gap        = max( 17.0, $size * 0.3 + 13 );
		$date_floor = 78.0;
		if ( $band_mode ) {
			$title_y = max( 22.0, 8 + $size * 0.85 );
			$band    = max( 48.0, $title_y + $gap + 9 );
			$this->pdf->rectangle( 0, 0, self::PAGE_WIDTH, $band, $this->colors['primary'] );
			$date_floor = $band + 16;
		} else {
			$title_y = max( 30 + $size, $this->top_margin - 31 - $gap );
		}
		$this->aligned_text( $title_line, self::LEFT, $available, $title_y, $size, $title_rgb, $bold, true, null, $font );
		$this->aligned_text( mb_strtoupper( $subtitle ), self::LEFT, $available, $title_y + $gap, $sub_size, $sub_rgb, false, true, null, $font );
		$date_floor = max( $date_floor, $title_y + $gap + 16 );
		$date       = 0 === (int) ( $entry['id'] ?? 0 ) ? __( 'DD / MM / AAAA', 'toolsbox-registros' ) : get_date_from_gmt( (string) $entry['created_at'], 'd/m/Y' );
		$date_y     = $band_mode ? max( 64.0, $date_floor ) : max( $date_floor, $this->top_margin - 12 );
		$date_width = $this->pdf->width( __( 'Fecha', 'toolsbox-registros' ), $text_size ) + 98;
		$date_x     = 'center' === $this->title_alignment ? self::LEFT + ( $available - $date_width ) / 2 : ( 'right' === $this->title_alignment ? self::LEFT + $available - $date_width : self::LEFT );
		if ( 'box' === $this->style['date_style'] ) {
			$this->pdf->rounded_box( $date_x - 6, $date_y - $text_size - 4, $date_width + 12, $text_size + 10, min( 6, $this->num( 'card_radius' ) ), $this->colors['card_fill'], $this->colors['card_border'], max( 0.5, $this->num( 'card_border_width' ) ) );
		}
		$this->pdf->text( __( 'Fecha', 'toolsbox-registros' ), $date_x, $date_y, $text_size, $this->colors['text'], true );
		$marker_x = $date_x + $this->pdf->width( __( 'Fecha', 'toolsbox-registros' ), $text_size ) + 8;
		$this->pdf->text( $date, $marker_x, $date_y, $text_size, $this->colors['muted'] );
		if ( 'line' === $this->style['date_style'] ) {
			$this->pdf->rectangle( $marker_x, $date_y + 3, 90, $this->num( 'input_line_width' ), $this->colors['line'] );
		}
		$this->y    = max( $this->y, $date_y + 20, $this->top_margin );
		$form_title = trim( (string) $form->get( 'title' ) );
		$duplicate  = '' !== $form_title && ( mb_strtolower( $form_title ) === mb_strtolower( trim( $title ) ) || false !== mb_stripos( (string) $this->design['subtitle'], $form_title ) );
		if ( ! $duplicate ) {
			$this->aligned_text( mb_strtoupper( $form_title ), $this->inner_left(), $this->inner_width(), $this->y, $text_size, $this->colors['text'], true, true );
			$this->y += 15;
		}
		$this->header_label?->draw( self::PAGE_WIDTH, true );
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
				// Los campos anteriores al primer encabezado también se imprimen, en una caja propia.
				if ( '' !== $title || array() !== $current ) {
					$this->render_heading_group( '' !== $title ? $title : __( 'Datos de la inscripción', 'toolsbox-registros' ), $current, $values );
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
		$this->render_choice_fields( array_values( $choices ), $values, array() !== $inputs );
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
	 * Dibuja una fila de campos de texto con el estilo configurado.
	 *
	 * @param array<int,array{0:Field,1:float}> $row     Celdas de la fila.
	 * @param array<string,mixed>               $values  Valores guardados.
	 * @param bool                              $advance Avanza al siguiente renglón.
	 */
	private function input_row( array $row, array $values, bool $advance = true ): void {
		$this->ensure( $this->field_padding );
		$total      = $this->inner_width();
		$x          = $this->inner_left();
		$label_size = $this->num( 'label_size' );
		$text_size  = $this->num( 'text_size' );
		$line_width = $this->num( 'input_line_width' );
		$bold       = (bool) $this->style['label_bold'];
		$mode       = (string) $this->style['input_style'];
		$bottom     = $this->y;
		foreach ( $row as $item ) {
			$field = $item[0];
			$share = $item[1];
			$width = $total * $share - ( count( $row ) > 1 ? 8 : 0 );
			$label = $this->caps( (string) $field->get( 'label' ), 'label_uppercase' );
			$value = $values[ $field->key() ] ?? '';
			$text  = '';
			if ( '' !== (string) $value ) {
				$text = ( new FieldTypeRegistry() )->get( $field->get( 'type' ) )->toExport( $value, $field );
			}
			if ( 'inline' === $mode ) {
				$label = $this->fit( $label, $width * 0.6, $label_size );
				$start = $x + $this->pdf->width( $label, $label_size ) + 5;
				$this->pdf->text( $label, $x, $this->y, $label_size, $this->colors['label'], $bold );
				$this->aligned_text( (string) $text, $start + 2, $x + $width - $start - 4, $this->y - 1, $text_size, $this->colors['value'] );
				$this->pdf->rectangle( $start, $this->y + 2, max( 0, $x + $width - $start ), $line_width, $this->colors['line'] );
			} else {
				$label_lines = array_slice( $this->pdf->wrap( $label, $width, $label_size ), 0, 2 );
				$step        = $label_size + 1.5;
				foreach ( $label_lines as $index => $line ) {
					$this->aligned_text( $line, $x, $width, $this->y + $index * $step, $label_size, $this->colors['label'], $bold );
				}
				$value_y = $this->y + count( $label_lines ) * $step - 1;
				if ( 'box' === $mode ) {
					$this->pdf->rounded_box( $x, $value_y - $text_size + 1, $width, $text_size + 7, $this->num( 'input_radius' ), $this->colors['input_fill'], $this->colors['line'], $line_width );
					$this->aligned_text( (string) $text, $x + 4, $width - 8, $value_y + 3, $text_size, $this->colors['value'] );
					$bottom = max( $bottom, $value_y + 8 );
				} else {
					$this->aligned_text( (string) $text, $x + 2, $width - 4, $value_y, $text_size, $this->colors['value'] );
					$this->pdf->rectangle( $x, $value_y + 3, $width, $line_width, $this->colors['line'] );
				}
			}
			$x += $total * $share;
		}
		if ( 'box' === $mode ) {
			// El recuadro ocupa más alto que una línea: la separación se cuenta desde su borde inferior.
			$this->y = $advance ? max( $this->y + $this->field_padding, $bottom + $label_size + 6 ) : $bottom;
		} elseif ( $advance ) {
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
		$x = $this->inner_left() + $this->base_inner_width() - 74;
		$this->pdf->rounded_outline( $x, $this->y, 64, 76, $this->num( 'photo_radius' ), $this->colors['photo_border'], 0.8 );
		if ( '' !== $photo ) {
			$this->pdf->photo( $photo, $x + 3, $this->y + 3, 58, 70 );
		} else {
			$this->aligned_text( __( 'Foto', 'toolsbox-registros' ), $x, 64, $this->y + 41, $this->num( 'text_size' ), $this->colors['muted'], false, false, 'center' );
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
	 * @param array<int,Field>    $fields  Campos de opciones.
	 * @param array<string,mixed> $values  Valores guardados.
	 * @param bool                $preceded Hay contenido antes en la caja: el primer grupo también se separa.
	 */
	private function render_choice_fields( array $fields, array $values, bool $preceded = false ): void {
		$groups = array();
		$group  = array();
		$used   = 0.0;
		foreach ( $fields as $field ) {
			$share = $this->share( $field );
			if ( array() !== $group && ( $share >= 1 || $used + $share > 1.001 ) ) {
				$groups[] = $group;
				$group    = array();
				$used     = 0.0;
			}
			$group[] = array( $field, $share );
			$used   += $share;
			if ( $share >= 1 ) {
				$groups[] = $group;
				$group    = array();
				$used     = 0.0;
			}
		}
		if ( array() !== $group ) {
			$groups[] = $group;
		}
		foreach ( $groups as $index => $item ) {
			$this->choice_group( $item, $values, $index > 0 || $preceded ? $this->num( 'group_spacing' ) : 0.0 );
		}
	}

	/**
	 * Dibuja un grupo de opciones en columnas.
	 *
	 * @param array<int,array{0:Field,1:float}> $group   Grupo de campos.
	 * @param array<string,mixed>               $values  Valores guardados.
	 * @param float                             $spacing Espacio antes del grupo.
	 */
	private function choice_group( array $group, array $values, float $spacing = 0.0 ): void {
		$total  = $this->inner_width();
		$height = 0.0;
		foreach ( $group as $item ) {
			$height = max( $height, $this->choice_height( $item[0], $total * $item[1] - 8 ) );
		}
		$before = $this->y;
		$this->ensure( $height + $spacing );
		if ( $this->y >= $before ) {
			// En una página nueva el grupo empieza arriba, sin el espacio extra.
			$this->y += $spacing;
		}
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
		return $this->sub_band_height() + self::SUB_BAND_GAP + $this->num( 'group_title_gap' ) + 7 + max( 0, $rows - 1 ) * $this->num( 'option_row_height' ) + 2 + $this->option_tail();
	}

	/**
	 * Calcula columnas según el texto real de las opciones.
	 *
	 * @param array<int,array<string,mixed>> $options Opciones.
	 * @param float                          $width   Ancho disponible.
	 * @return int Número de columnas.
	 */
	private function option_columns_count( array $options, float $width ): int {
		$longest = $this->longest_option( $options );
		return max( 1, min( 4, (int) floor( $width / max( 1, $longest + $this->num( 'checkbox_size' ) + 15 ) ) ) );
	}

	/**
	 * Ancho de la opción más larga de un campo.
	 *
	 * @param array<int,array<string,mixed>> $options Opciones.
	 * @return float
	 */
	private function longest_option( array $options ): float {
		$longest = 0.0;
		foreach ( $options as $option ) {
			$longest = max( $longest, $this->pdf->width( (string) $option['label'], $this->num( 'option_size' ) ) );
		}
		return $longest;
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
		$title_size = $this->num( 'section_title_size' );
		$band       = $this->sub_band_height();
		$title      = $this->caps( (string) $field->get( 'label' ), 'section_title_uppercase' );
		$bar_width  = 'full' === $this->style['group_title_width'] ? $width : min( $width, $this->pdf->width( $title, $title_size ) + 16 );
		if ( $this->num( 'group_title_radius' ) > 0 ) {
			$this->pdf->rounded_box( $x, $this->y, $bar_width, $band, $this->num( 'group_title_radius' ), $this->colors['group_bg'], '' );
		} else {
			$this->pdf->rectangle( $x, $this->y, $bar_width, $band, $this->colors['group_bg'] );
		}
		$align = 'inherit' === $this->style['group_title_alignment'] ? null : (string) $this->style['group_title_alignment'];
		$this->aligned_text( $title, $x + 5, $bar_width - 10, $this->y + $this->band_baseline( $band + 1 ), $title_size, $this->colors['group_text'], true, true, $align );
		$this->y   += $band + self::SUB_BAND_GAP + $this->num( 'group_title_gap' ) + 7;
		$options    = $field->get( 'options' );
		$selected   = is_array( $values[ $field->key() ] ?? null ) ? array_map( 'strval', $values[ $field->key() ] ) : array( (string) ( $values[ $field->key() ] ?? '' ) );
		$columns    = $this->option_columns_count( $options, $width );
		$cell_width = $width / $columns;
		$row_height = $this->num( 'option_row_height' );
		$size       = $this->num( 'checkbox_size' );
		$font       = $this->num( 'option_size' );
		$after      = 'after' === $this->style['checkbox_position'];
		$round      = 'circle' === $this->style['radio_shape'] && in_array( $field->get( 'type' ), array( 'radio', 'select' ), true );
		$label_room = min( $cell_width - $size - 6, $this->longest_option( $options ) + 8 );
		foreach ( array_chunk( $options, $columns ) as $row_index => $row ) {
			$this->ensure( $row_height );
			if ( $this->style['options_striped'] && 0 === $row_index % 2 ) {
				$this->pdf->rectangle( $x - 3, $this->y - $row_height + 4.5, $width + 6, $row_height, $this->colors['stripe'] );
			}
			foreach ( $row as $index => $option ) {
				$cell_x  = $x + $index * $cell_width;
				$checked = in_array( (string) $option['value'], $selected, true );
				if ( $after ) {
					// Las casillas de una columna quedan alineadas tras la opción más larga.
					$this->aligned_text( (string) $option['label'], $cell_x, $label_room - 2, $this->y, $font, $this->colors['option_text'] );
					$this->checkbox( $cell_x + $label_room, $this->y, $checked, $round );
				} else {
					$this->checkbox( $cell_x, $this->y, $checked, $round );
					$this->aligned_text( (string) $option['label'], $cell_x + $size + 4, $cell_width - $size - 4, $this->y, $font, $this->colors['option_text'] );
				}
			}
			$this->y += $row_height;
		}
		$this->y -= $row_height - 2 - $this->option_tail();
	}

	/** Aire extra bajo la última fila de opciones cuando las filas son más altas que las de serie. */
	private function option_tail(): float {
		return max( 0, $this->num( 'option_row_height' ) - 15 );
	}

	/**
	 * Dibuja una casilla (o un radio redondo) alineada con una línea base.
	 *
	 * @param float $x        Posición horizontal.
	 * @param float $baseline Línea base del texto.
	 * @param bool  $checked  Indica si está marcada.
	 * @param bool  $round    Dibuja un círculo, para campos de una sola opción.
	 */
	private function checkbox( float $x, float $baseline, bool $checked, bool $round = false ): void {
		$size   = $this->num( 'checkbox_size' );
		$top    = $baseline - $size / 2 - 2.5;
		$line   = $this->num( 'checkbox_border_width' );
		$radius = $round ? $size / 2 : $this->num( 'checkbox_radius' );
		$border = $round ? $this->colors['radio_border'] : $this->colors['checkbox_border'];
		if ( 0.0 === $radius && '' === $this->colors['checkbox_fill'] ) {
			$this->pdf->outline( $x, $top, $size, $size, $border, $line );
		} else {
			$this->pdf->rounded_box( $x, $top, $size, $size, $radius, $this->colors['checkbox_fill'], $border, $line );
		}
		if ( ! $checked ) {
			return;
		}
		$mark  = $round ? $this->colors['radio_mark'] : $this->colors['checkbox_mark'];
		$inner = max( 2, $size - 4 );
		if ( $radius > 0 ) {
			$this->pdf->rounded_box( $x + 2, $top + 2, $inner, $inner, $round ? $inner / 2 : max( 0, $radius - 1 ), $mark, '' );
		} else {
			$this->pdf->rectangle( $x + 2, $top + 2, $inner, $inner, $mark );
		}
	}

	/**
	 * Renderiza la información para la matrícula, la introducción y las condiciones.
	 *
	 * Los textos de «Información para la matrícula» se guardan en los ajustes del
	 * formulario; la introducción y las condiciones, en el diseño del PDF. En las
	 * condiciones, «## Título» abre una caja nueva.
	 *
	 * @param Form $form Formulario.
	 */
	private function render_information( Form $form ): void {
		$settings = $form->settings();
		$sections = array(
			array( __( 'Aspectos logísticos del aprendizaje', 'toolsbox-registros' ), PdfRichText::lines( (string) ( $settings['learning_logistics_html'] ?? '' ) ) ),
			array( __( 'Condiciones de la matrícula', 'toolsbox-registros' ), PdfRichText::lines( (string) ( $settings['enrollment_conditions_html'] ?? '' ) ) ),
			array( __( 'Información', 'toolsbox-registros' ), PdfRichText::lines( (string) ( $this->design['intro'] ?? '' ) ) ),
		);
		$title    = __( 'Condiciones', 'toolsbox-registros' );
		$lines    = array();
		foreach ( explode( "\n", str_replace( "\r", '', (string) ( $this->design['terms'] ?? '' ) ) ) as $line ) {
			if ( str_starts_with( ltrim( $line ), '## ' ) ) {
				$sections[] = array( $title, PdfRichText::lines( implode( "\n", $lines ) ) );
				$title      = trim( substr( ltrim( $line ), 3 ) );
				$lines      = array();
				continue;
			}
			$lines[] = $line;
		}
		$sections[] = array( $title, PdfRichText::lines( implode( "\n", $lines ) ) );
		$printed    = array();
		foreach ( $sections as list( $heading, $content ) ) {
			// Un mismo texto copiado en varios ajustes se imprime una sola vez.
			$signature = PdfRichText::signature( $content );
			if ( array() !== $content && ! isset( $printed[ $signature ] ) ) {
				$printed[ $signature ] = true;
				$this->render_text_card( $heading, $content );
			}
		}
	}

	/**
	 * Caja de texto con párrafos, negritas y viñetas.
	 *
	 * @param string                                                $title Título de la caja.
	 * @param array<int,array{text:string,bold:bool,bullet:string}> $lines Líneas con formato.
	 */
	private function render_text_card( string $title, array $lines ): void {
		$size    = $this->num( 'text_size' );
		$leading = $size + 2.5;
		$indent  = $size * 1.6;
		$this->card_start( $title, 24 );
		foreach ( $lines as $index => $line ) {
			if ( $line['bold'] && $index > 0 && '' === $line['bullet'] ) {
				$this->y += 3;
			}
			$offset = '' !== $line['bullet'] ? $indent : 0.0;
			foreach ( $this->pdf->wrap( $line['text'], $this->inner_width() - $offset, $size ) as $number => $wrapped ) {
				$this->ensure( $leading );
				if ( 0 === $number && '' !== trim( $line['bullet'] ) ) {
					$this->pdf->text( $line['bullet'], $this->inner_left() + 2, $this->y, $size, $this->colors['text'] );
				}
				$this->aligned_text( $wrapped, $this->inner_left() + $offset, $this->inner_width() - $offset, $this->y, $size, $this->colors['text'], $line['bold'] );
				$this->y += $leading;
			}
		}
		$this->card_end();
	}

	/** Renderiza las líneas para diligenciar por la institución. */
	private function render_office(): void {
		$labels = array_values( array_filter( array_map( 'trim', explode( "\n", str_replace( "\r", '', (string) ( $this->design['office_fields'] ?? '' ) ) ) ) ) );
		if ( array() === $labels ) {
			return;
		}
		$size  = $this->num( 'label_size' );
		$label = min( $this->inner_width() * 0.45, max( array_map( fn ( string $text ): float => $this->pdf->width( $text, $size ), $labels ) ) + 8 );
		$this->card_start( __( 'Espacio de uso exclusivo de la institución', 'toolsbox-registros' ), 24 );
		foreach ( $labels as $text ) {
			$this->ensure( 20 );
			$this->aligned_text( $this->fit( $text, $label - 6, $size ), $this->inner_left(), $label, $this->y + 4, $size, $this->colors['label'] );
			$this->pdf->rectangle( $this->inner_left() + $label, $this->y + 6, $this->inner_width() - $label, $this->num( 'input_line_width' ), $this->colors['line'] );
			$this->y += 20;
		}
		$this->card_end();
	}

	/**
	 * Renderiza el consentimiento.
	 *
	 * @param Form                $form   Formulario.
	 * @param array<string,mixed> $values Valores guardados.
	 */
	private function render_consent( Form $form, array $values ): void {
		$size    = $this->num( 'text_size' );
		$leading = $size + 2.5;
		$box     = $this->num( 'checkbox_size' );
		foreach ( $form->fields() as $field ) {
			if ( 'consent' !== $field->get( 'type' ) || $field->get( 'archived' ) ) {
				continue;
			}
			$this->card_start( __( 'Validación', 'toolsbox-registros' ), 30 );
			$this->ensure( 18 );
			$checked = '1' === (string) ( $values[ $field->key() ] ?? '' );
			$this->checkbox( $this->inner_left(), $this->y, $checked );
			foreach ( $this->pdf->wrap( (string) $field->get( 'label' ), $this->inner_width() - $box - 5, $size ) as $line ) {
				$this->aligned_text( $line, $this->inner_left() + $box + 4, $this->inner_width() - $box - 4, $this->y, $size, $this->colors['text'] );
				$this->y += $leading;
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
			$this->pdf->rectangle( $x + 6, $this->y + 19, $width - 12, 0.7, $this->colors['text'] );
			$this->aligned_text( $label, $x + 6, $width - 12, $this->y + 31, $this->num( 'text_size' ), $this->colors['text'], false, false, 'center' );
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

	/** Alto que ocupa la cabecera de sección dentro de la tarjeta. */
	private function header_height(): float {
		return match ( $this->style['section_header'] ) {
			'tab'   => $this->band_height() / 2,
			'none'  => $this->num( 'card_padding_y' ) + $this->num( 'section_title_size' ) + 2,
			default => $this->band_height(),
		};
	}

	/**
	 * Abre una tarjeta garantizando que su primera fila quepa.
	 *
	 * @param string $title       Título de la tarjeta.
	 * @param float  $min_content Altura mínima del contenido.
	 */
	private function card_start( string $title, float $min_content ): void {
		$this->close_card();
		$pad_y = $this->num( 'card_padding_y' );
		$this->ensure( $this->header_height() + $pad_y + $min_content + $pad_y );
		$this->card_top   = $this->y;
		$this->card_title = $title;
		$this->card_mark  = $this->pdf->mark();
		$this->section_title( $this->card_top, $title );
		$this->y           += $this->header_height() + $pad_y + $this->num( 'label_size' );
		$this->photo_bottom = 0;
	}

	/**
	 * Dibuja el título de una sección según el estilo configurado.
	 *
	 * @param float  $top   Borde superior de la tarjeta.
	 * @param string $title Título.
	 */
	private function section_title( float $top, string $title ): void {
		$size  = $this->num( 'section_title_size' );
		$band  = $this->band_height();
		$title = $this->caps( $title, 'section_title_uppercase' );
		switch ( $this->style['section_header'] ) {
			case 'tab':
				// Pestaña que monta sobre el borde superior de la tarjeta.
				$text  = $this->fit( $title, self::WIDTH - 40, $size );
				$width = $this->pdf->width( $text, $size ) + 28;
				$x     = 'left' === $this->title_alignment ? self::LEFT + 14 : ( 'right' === $this->title_alignment ? self::LEFT + self::WIDTH - 14 - $width : self::LEFT + ( self::WIDTH - $width ) / 2 );
				$this->pdf->rounded_box( $x, $top - $band / 2, $width, $band, $this->num( 'section_title_radius' ), $this->colors['section_bg'], '' );
				$this->pdf->text( $text, $x + 14, $top - $band / 2 + $this->band_baseline( $band ), $size, $this->colors['section_text'], true );
				break;
			case 'none':
				$this->aligned_text( $title, $this->inner_left(), $this->inner_width(), $top + $this->num( 'card_padding_y' ) + $size, $size, $this->colors['section_bg'], true, true );
				break;
			default:
				$this->pdf->rounded_rectangle_top( self::LEFT, $top, self::WIDTH, $band, $this->num( 'card_radius' ), $this->colors['section_bg'] );
				$this->aligned_text( $title, $this->inner_left(), $this->inner_width(), $top + $this->band_baseline( $band ), $size, $this->colors['section_text'], true, true );
		}
	}

	/** Cierra la tarjeta actual y reserva su separación. */
	private function card_end(): void {
		if ( $this->card_top < 0 ) {
			return;
		}
		$this->y = max( $this->y, $this->photo_bottom ) + $this->num( 'card_padding_y' );
		$height  = max( 24, $this->y - $this->card_top );
		$radius  = $this->num( 'card_radius' );
		if ( '' !== $this->colors['card_fill'] ) {
			// El relleno se inserta debajo del contenido ya dibujado de la tarjeta.
			$fill = $this->colors['card_fill'];
			$top  = $this->card_top;
			$this->pdf->insert_at(
				$this->card_mark,
				static function ( PdfDocument $pdf ) use ( $top, $height, $radius, $fill ): void {
					$pdf->rounded_box( self::LEFT, $top, self::WIDTH, $height, $radius, $fill, '' );
				}
			);
		}
		if ( $this->num( 'card_border_width' ) > 0 ) {
			$this->pdf->rounded_outline( self::LEFT, $this->card_top, self::WIDTH, $height, $radius, $this->colors['card_border'], $this->num( 'card_border_width' ) );
		}
		$this->section_title( $this->card_top, $this->card_title );
		$this->card_top     = -1;
		$this->card_title   = '';
		$this->photo_bottom = 0;
		$this->y           += $this->num( 'card_gap' ) + ( 'tab' === $this->style['section_header'] ? $this->band_height() / 2 : 0 );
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
		$title = $this->card_top >= 0 ? $this->card_title : '';
		$this->close_card();
		$this->new_page();
		if ( '' === $title ) {
			return;
		}
		// La tarjeta que no cupo continúa con su borde y su título en la página nueva.
		$suffix           = __( ' (continuación)', 'toolsbox-registros' );
		$title            = str_ends_with( $title, $suffix ) ? $title : $title . $suffix;
		$this->card_top   = $this->y;
		$this->card_title = $title;
		$this->card_mark  = $this->pdf->mark();
		$this->section_title( $this->card_top, $title );
		$this->y += $this->header_height() + $this->num( 'card_padding_y' ) + $this->num( 'label_size' );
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
		return self::LEFT + $this->num( 'card_padding_x' );
	}

	/** Devuelve el ancho útil, descontando la foto cuando corresponde. */
	private function inner_width(): float {
		$width = $this->base_inner_width();
		return $this->y < $this->photo_bottom ? $width - 86 : $width;
	}

	/** Devuelve el ancho útil base de una tarjeta. */
	private function base_inner_width(): float {
		return self::WIDTH - 2 * $this->num( 'card_padding_x' );
	}

	/**
	 * Ajusta un texto a una sola línea.
	 *
	 * @param string $text  Texto.
	 * @param float  $width Ancho disponible.
	 * @param float  $size  Tamaño de fuente.
	 * @param string $font  Recurso de fuente.
	 * @return string Línea ajustada.
	 */
	private function fit( string $text, float $width, float $size, string $font = 'F1' ): string {
		return $this->pdf->wrap( $text, $width, $size, $font )[0] ?? '';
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
	 * @param string      $font      Recurso de fuente.
	 */
	private function aligned_text( string $text, float $x, float $width, float $y, float $size, string $color, bool $bold = false, bool $title = false, ?string $alignment = null, string $font = 'F1' ): void {
		$line       = $this->fit( $text, $width, $size, $font );
		$alignment  = $alignment ?? ( $title ? $this->title_alignment : $this->text_alignment );
		$text_width = $this->pdf->width( $line, $size, $font );
		$offset     = 'center' === $alignment ? ( $width - $text_width ) / 2 : ( 'right' === $alignment ? $width - $text_width : 0 );
		$this->pdf->text( $line, $x + max( 0, $offset ), $y, $size, $color, $bold, $font );
	}

	/**
	 * Aplica las mayúsculas configuradas para el título del documento.
	 *
	 * @param string $text Texto.
	 * @return string
	 */
	private function title_case( string $text ): string {
		return $this->design['title_uppercase'] ? mb_strtoupper( $text ) : $text;
	}
}
