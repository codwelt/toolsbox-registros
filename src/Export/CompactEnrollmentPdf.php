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
	private const LEFT         = 24.0;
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
	 * Recurso de la fuente del cuerpo.
	 *
	 * @var string
	 */
	private string $body_font = 'F1';
	/**
	 * Recurso de la fuente de secciones y grupos.
	 *
	 * @var string
	 */
	private string $section_font = 'F1';
	/**
	 * Recurso de la fuente del subtítulo.
	 *
	 * @var string
	 */
	private string $subtitle_font = 'F1';
	/**
	 * Nombre de la opción elegida en el encabezado.
	 *
	 * @var PdfHeaderLabel|null
	 */
	private ?PdfHeaderLabel $header_label = null;
	/**
	 * Respuestas disponibles para las variables del encabezado.
	 *
	 * @var array<string,mixed>
	 */
	private array $values_for_header = array();
	/** Título de la tarjeta activa.
	 *
	 * @var string
	 */
	private string $card_title = '';
	/**
	 * Ancho físico de la página.
	 *
	 * @var float
	 */
	private float $page_width = 612.0;
	/**
	 * Alto físico de la página.
	 *
	 * @var float
	 */
	private float $page_height = 792.0;
	/**
	 * Ancho útil entre márgenes laterales.
	 *
	 * @var float
	 */
	private float $content_width = 564.0;
	/**
	 * Firmas de textos informativos ya impresas.
	 *
	 * @var array<string,bool>
	 */
	private array $printed_information = array();
	/**
	 * Indica que la tarjeta actual es una caja de texto informativo.
	 *
	 * @var bool
	 */
	private bool $text_card_active = false;

	/**
	 * Genera el PDF de inscripción.
	 *
	 * @param Form                $form   Esquema sin modificar.
	 * @param array<string,mixed> $entry  Metadatos de la inscripción.
	 * @param array<string,mixed> $values Valores guardados.
	 * @return string PDF generado.
	 */
	public function build( Form $form, array $entry, array $values ): string {
		$this->design                                 = $form->settings()['pdf'];
		list( $this->page_width, $this->page_height ) = PdfDesign::page_dimensions( $this->design );
		$this->content_width                          = $this->page_width - 2 * self::LEFT;
		$this->pdf                                    = new PdfDocument( $this->page_width, $this->page_height );
		$this->style                                  = PdfStyle::normalize( $this->design['style'] ?? array() );
		$this->top_margin                             = (int) ( $this->design['top_margin'] ?? 58 );
		$this->bottom_margin                          = (int) ( $this->design['bottom_margin'] ?? 16 );
		$this->field_padding                          = (int) ( $this->design['field_padding'] ?? 22 );
		$this->text_alignment                         = (string) ( $this->design['text_alignment'] ?? 'left' );
		$this->title_alignment                        = (string) ( $this->design['title_alignment'] ?? 'left' );
		$this->colors                                 = $this->resolve_colors();
		$this->logo                                   = PdfDesign::logo( $this->design['logo_id'] );
		$fallback_font                                = PdfDesign::font( (int) ( $this->design['fallback_font_id'] ?? 0 ) );
		$fallback_resource                            = null === $fallback_font ? 'F1' : $this->pdf->add_font( $fallback_font );
		$this->pdf->set_default_fallback( $fallback_resource );
		$title_font       = PdfDesign::font( (int) ( $this->design['title_font_id'] ?? 0 ) );
		$this->title_font = null === $title_font ? 'F1' : $this->pdf->add_font( $title_font, $fallback_resource );
		// Sin fuente propia, cuerpo y secciones usan la incluida (como antes de 0.4.25),
		// aunque el título tenga otra; la del título solo sirve de respaldo por carácter.
		$body_font                 = PdfDesign::font( (int) ( $this->design['body_font_id'] ?? 0 ) );
		$this->body_font           = null === $body_font ? 'F1' : $this->pdf->add_font( $body_font, $this->title_font );
		$section_font              = PdfDesign::font( (int) ( $this->design['section_font_id'] ?? 0 ) );
		$this->section_font        = null === $section_font ? 'F1' : $this->pdf->add_font( $section_font, $this->title_font );
		$subtitle_font             = PdfDesign::font( (int) ( $this->design['subtitle_font_id'] ?? 0 ) );
		$this->subtitle_font       = null === $subtitle_font ? $this->title_font : $this->pdf->add_font( $subtitle_font, $this->title_font );
		$this->values_for_header   = PdfHeaderLabel::values( $entry, $values );
		$this->header_label        = new PdfHeaderLabel( $this->pdf, $form, $this->design, $this->values_for_header, $this->title_font );
		$this->background          = PdfDesign::background( $this->design['page_background'], $this->design['page_background_id'] );
		$this->letterhead          = PdfDesign::letterhead_bottom( $this->background, $this->page_height );
		$this->printed_information = array();
		$this->new_page( true );
		$this->header( $form, $entry );
		foreach ( $this->design['block_order'] as $block ) {
			switch ( $block ) {
				case 'fields':
					$this->render_fields( $form, $values );
					break;
				case 'logistics':
				case 'conditions':
				case 'intro':
				case 'terms':
					$this->render_information( $form, array( $block ) );
					break;
				case 'office':
					$this->render_office();
					break;
				case 'consent':
					$this->render_consent( $form, $values );
					break;
				case 'signatures':
					$this->render_signatures();
					break;
				case 'closing':
					$this->render_closing();
					break;
			}
		}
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
			'primary'          => PdfDesign::rgb( $main ),
			'section_bg'       => $pick( $style['section_title_background'], $accent ),
			'section_text'     => PdfDesign::rgb( $style['section_title_color'] ),
			'card_border'      => $pick( $style['card_border_color'], $accent ),
			'card_fill'        => $rgb( $style['card_background'] ),
			'group_bg'         => $pick( $style['group_title_background'], $accent ),
			'group_text'       => PdfDesign::rgb( $style['group_title_color'] ),
			'label'            => PdfDesign::rgb( $style['label_color'] ),
			'value'            => PdfDesign::rgb( $style['value_color'] ),
			'line'             => PdfDesign::rgb( $style['input_line_color'] ),
			'input_fill'       => $rgb( $style['input_background'] ),
			'checkbox_border'  => PdfDesign::rgb( $style['checkbox_border_color'] ),
			'checkbox_fill'    => $rgb( $style['checkbox_background'] ),
			'checkbox_mark'    => $pick( $style['checkbox_mark_color'], $main ),
			'radio_border'     => $pick( $style['radio_border_color'], $style['checkbox_border_color'] ),
			'radio_mark'       => $pick( $style['radio_mark_color'], $style['checkbox_mark_color'], $main ),
			'option_text'      => PdfDesign::rgb( $style['option_text_color'] ),
			'stripe'           => PdfDesign::rgb( $style['stripe_color'] ),
			'text'             => PdfDesign::rgb( $style['text_color'] ),
			'muted'            => PdfDesign::rgb( $style['muted_color'] ),
			'photo_border'     => PdfDesign::rgb( $style['photo_border_color'] ),
			'text_card_border' => $pick( $style['text_card_border_color'], $style['card_border_color'], $accent ),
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
			if ( 'top' === $this->design['background_fit'] ) {
				$this->pdf->background_top( $this->background );
			} else {
				$this->pdf->background( $this->background );
			}
		}
		if ( '' !== $this->logo && $this->design['watermark'] ) {
			$this->pdf->photo( $this->logo, ( $this->page_width - 360 ) / 2, ( $this->page_height - 360 ) / 2, 360, 360, 0.07 );
		}
		$this->footer();
		if ( ! $first && 'none' === $this->design['page_background'] ) {
			$this->pdf->rectangle( 0, 0, $this->page_width, 44, $this->colors['primary'] );
			$this->aligned_text( $this->title_case( (string) $this->design['title'] ), self::LEFT, $this->content_width, 26, 10, '' !== $this->design['title_color'] ? PdfDesign::rgb( $this->design['title_color'] ) : '1 1 1', (bool) $this->design['title_bold'], true, null, $this->title_font );
		}
		$this->y = max( 52, $this->top_margin );
		if ( ! $first && 'none' === $this->design['page_background'] ) {
			$this->y = max( 36, $this->top_margin - 48 );
		} elseif ( ! $first && $this->letterhead > 0 ) {
			// En las páginas siguientes no hay cabecera: el contenido empieza bajo el membrete.
			$this->y = max( $this->y, $this->letterhead + 10 + ( 'tab' === $this->style['section_header'] ? $this->band_height() / 2 : 0 ) );
		}
		if ( ! $first ) {
			$this->header_label?->draw( $this->page_width, false );
		}
	}

	/** Dibuja el pie y el número de página. */
	private function footer(): void {
		$base   = $this->page_height - max( 8, $this->bottom_margin / 2 );
		$footer = trim( (string) $this->design['footer'] );
		if ( '' !== $footer ) {
			$this->aligned_text( $footer, self::LEFT, $this->content_width - 70, $base, self::SIZE_SMALL, $this->colors['muted'] );
		}
		$page_label = __( 'Página', 'toolsbox-registros' ) . ' ' . $this->page;
		if ( $this->design['page_numbers'] ) {
			$this->aligned_text( $page_label, self::LEFT + $this->content_width - 58, 58, $base, self::SIZE_SMALL, $this->colors['muted'], false, false, 'right' );
		}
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
		$title     = $this->resolve_header_variables( $title, $form, $this->values_for_header );
		$show_name = (bool) ( $this->design['show_form_title'] ?? true );
		$subtitle  = '' !== trim( (string) $this->design['subtitle'] ) ? (string) $this->design['subtitle'] : ( $show_name ? (string) $form->get( 'title' ) : '' );
		$subtitle  = $this->resolve_header_variables( $subtitle, $form, $this->values_for_header );
		$available = $this->content_width;
		if ( 'none' !== $this->design['page_background'] || '' !== $this->logo ) {
			$available -= 110;
		}
		if ( '' !== $this->logo ) {
			$this->pdf->photo( $this->logo, self::LEFT + $this->content_width - 96, 52, 84, 84 );
		}
		$font          = $this->title_font;
		$size          = $this->design['title_size'] > 0 ? (float) $this->design['title_size'] : self::SIZE_TITLE;
		$bold          = (bool) $this->design['title_bold'];
		$sub_size      = (int) ( $this->design['subtitle_size'] ?? 0 ) > 0 ? (float) $this->design['subtitle_size'] : $this->num( 'section_title_size' );
		$band_mode     = 'none' === $this->design['page_background'];
		$title_rgb     = '' !== $this->design['title_color'] ? PdfDesign::rgb( $this->design['title_color'] ) : ( $band_mode ? '1 1 1' : $this->colors['primary'] );
		$sub_rgb       = $band_mode ? '1 1 1' : $this->colors['primary'];
		$title_line    = $this->title_case( $title );
		$title_line    = $this->clean_header_text( $title_line );
		$title_measure = (string) preg_replace( '/\[\[(.*?)\]\]/us', '$1', $title_line );
		// Un título que no cabe en una línea se reduce en lugar de cortarse.
		while ( $size > 10 && $this->pdf->width( $title_measure, $size, $font ) > $available ) {
			$size -= 0.5;
		}
		$gap        = max( 17.0, $size * 0.3 + 13 );
		$date_floor = 78.0;
		if ( $band_mode ) {
			$title_y = max( 22.0, 8 + $size * 0.85 );
			$band    = max( 48.0, $title_y + $gap + 9 );
			$this->pdf->rectangle( 0, 0, $this->page_width, $band, $this->colors['primary'] );
			$date_floor = $band + 16;
		} else {
			$title_y = max( 30 + $size, $this->top_margin - 31 - $gap );
		}
		$this->draw_header_text( $title_line, self::LEFT, $available, $title_y, $size, $title_rgb, $bold, $font );
		$subtitle_lines = preg_split( '/\R/u', $subtitle );
		$subtitle_lines = false === $subtitle_lines ? array( $subtitle ) : $subtitle_lines;
		$subtitle_lines = array_values( array_filter( array_map( array( $this, 'clean_header_text' ), $subtitle_lines ), static fn ( string $line ): bool => '' !== $line ) );
		$subtitle_font  = $this->subtitle_font;
		$subtitle_color = '' !== (string) $this->design['subtitle_color'] ? PdfDesign::rgb( (string) $this->design['subtitle_color'] ) : $sub_rgb;
		$subtitle_bold  = (bool) ( $this->design['subtitle_bold'] ?? false );
		$subtitle_upper = (bool) ( $this->design['subtitle_uppercase'] ?? true );
		$subtitle_y     = $title_y + $gap;
		$printed        = 0;
		foreach ( $subtitle_lines as $line ) {
			$line                       = $subtitle_upper ? mb_strtoupper( $line ) : $line;
			list( $line_size, $pieces ) = $this->fit_header_line( $line, $sub_size, $available, $subtitle_font );
			foreach ( $pieces as $piece ) {
				$this->draw_header_text( $piece, self::LEFT, $available, $subtitle_y, $line_size, $subtitle_color, $subtitle_bold, $subtitle_font );
				$subtitle_y += $line_size + 2;
				++$printed;
			}
		}
		$subtitle_extra = $printed > 1 ? $subtitle_y - ( $title_y + $gap ) - ( $sub_size + 2 ) : 0.0;
		$date_floor     = max( $date_floor, $title_y + $gap + $subtitle_extra + 16 );
		$date           = 0 === (int) ( $entry['id'] ?? 0 ) ? __( 'DD / MM / AAAA', 'toolsbox-registros' ) : get_date_from_gmt( (string) $entry['created_at'], 'd/m/Y' );
		$date_y         = $band_mode ? max( 64.0, $date_floor ) : max( $date_floor, $this->top_margin - 12 );
		$date_width     = $this->pdf->width( __( 'Fecha', 'toolsbox-registros' ), $text_size, $this->body_font ) + 98;
		$date_x         = 'center' === $this->title_alignment ? self::LEFT + ( $available - $date_width ) / 2 : ( 'right' === $this->title_alignment ? self::LEFT + $available - $date_width : self::LEFT );
		if ( 'box' === $this->style['date_style'] ) {
			$this->pdf->rounded_box( $date_x - 6, $date_y - $text_size - 4, $date_width + 12, $text_size + 10, min( 6, $this->num( 'card_radius' ) ), $this->colors['card_fill'], $this->colors['card_border'], max( 0.5, $this->num( 'card_border_width' ) ) );
		}
		$this->pdf->text( __( 'Fecha', 'toolsbox-registros' ), $date_x, $date_y, $text_size, $this->colors['text'], true, $this->body_font );
		$marker_x = $date_x + $this->pdf->width( __( 'Fecha', 'toolsbox-registros' ), $text_size, $this->body_font ) + 8;
		$this->pdf->text( $date, $marker_x, $date_y, $text_size, $this->colors['muted'], false, $this->body_font );
		if ( 'line' === $this->style['date_style'] ) {
			$this->pdf->rectangle( $marker_x, $date_y + 3, 90, $this->num( 'input_line_width' ), $this->colors['line'] );
		}
		$this->y           = max( $this->y, $date_y + 20, $this->top_margin );
		$form_title        = trim( (string) $form->get( 'title' ) );
		$resolved_subtitle = $subtitle;
		$duplicate         = '' !== $form_title && ( mb_strtolower( $form_title ) === mb_strtolower( trim( $title ) ) || false !== mb_stripos( $resolved_subtitle, $form_title ) );
		if ( (bool) ( $this->design['show_form_title'] ?? true ) && ! $duplicate ) {
			$this->aligned_text( mb_strtoupper( $form_title ), $this->inner_left(), $this->inner_width(), $this->y, $text_size, $this->colors['text'], true, true );
			$this->y += 15;
		}
		$this->header_label?->draw( $this->page_width, true );
	}

	/**
	 * Sustituye las variables del título sin duplicar la lógica de equivalencias.
	 *
	 * @param string              $text   Texto con variables.
	 * @param Form                $form   Formulario.
	 * @param array<string,mixed> $values Respuestas.
	 * @return string
	 */
	private function resolve_header_variables( string $text, Form $form, array $values ): string {
		$text = preg_replace_callback(
			'/\{curso\}|\{field:([A-Za-z0-9_-]{1,64})\}/iu',
			function ( array $capture ) use ( $form, $values ): string {
				if ( 0 === strcasecmp( $capture[0], '{curso}' ) ) {
					return PdfHeaderLabel::resolve( $form, $this->design, $values );
				}
				return PdfHeaderLabel::resolve_field( $form, (string) ( $capture[1] ?? '' ), $values );
			},
			$text
		);
		return is_string( $text ) ? $text : '';
	}

	/**
	 * Limpia variables vacías sin eliminar saltos de línea intencionados.
	 *
	 * @param string $text Texto.
	 * @return string
	 */
	private function clean_header_text( string $text ): string {
		$text = preg_replace( '/\[\[\s*\]\]/u', '', $text );
		$text = is_string( $text ) ? preg_replace( '/[ \t]+/u', ' ', $text ) : '';
		return trim( (string) $text );
	}

	/**
	 * Ajusta una línea del encabezado al ancho: primero la reduce hasta el 80 %
	 * de su tamaño y, si aún no cabe, la parte en renglones sin romper los
	 * resaltados «[[ ]]».
	 *
	 * @param string $line  Línea con posibles resaltados.
	 * @param float  $size  Tamaño configurado.
	 * @param float  $width Ancho disponible.
	 * @param string $font  Fuente.
	 * @return array{0:float,1:array<int,string>} Tamaño final y renglones.
	 */
	private function fit_header_line( string $line, float $size, float $width, string $font ): array {
		$plain = static fn ( string $text ): string => (string) preg_replace( '/\[\[(.*?)\]\]/us', '$1', $text );
		$min   = max( 6.0, $size * 0.8 );
		while ( $size > $min && $this->pdf->width( $plain( $line ), $size, $font ) > $width ) {
			$size = max( $min, $size - 0.5 );
		}
		if ( $this->pdf->width( $plain( $line ), $size, $font ) <= $width ) {
			return array( $size, array( $line ) );
		}
		$pieces = array();
		$open   = false;
		foreach ( $this->pdf->wrap( $line, $width, $size, $font ) as $piece ) {
			$piece = ( $open ? '[[' : '' ) . $piece;
			$open  = substr_count( $piece, '[[' ) > substr_count( $piece, ']]' );
			// Un resaltado partido se cierra al final del renglón y se reabre en el siguiente.
			$pieces[] = $open ? $piece . ']]' : $piece;
		}
		return array( $size, $pieces );
	}

	/**
	 * Dibuja texto con resaltados midiendo cada fragmento con la fuente real.
	 *
	 * @param string $text  Texto.
	 * @param float  $x     Inicio horizontal.
	 * @param float  $width Ancho disponible.
	 * @param float  $y     Línea base.
	 * @param float  $size  Tamaño.
	 * @param string $color Color normal.
	 * @param bool   $bold  Negrita.
	 * @param string $font  Fuente.
	 * @return void
	 */
	private function draw_header_text( string $text, float $x, float $width, float $y, float $size, string $color, bool $bold, string $font ): void {
		$text      = trim( $text );
		$parts     = preg_split( '/(\[\[.*?\]\])/us', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$parts     = false === $parts ? array( $text ) : $parts;
		$highlight = '' !== (string) ( $this->design['highlight_color'] ?? '' ) ? PdfDesign::rgb( (string) $this->design['highlight_color'] ) : $color;
		$items     = array();
		$total     = 0.0;
		foreach ( $parts as $part ) {
			$is_highlight = str_starts_with( $part, '[[' ) && str_ends_with( $part, ']]' );
			$value        = $is_highlight ? substr( $part, 2, -2 ) : $part;
			$value        = (string) $value;
			// Un espacio entre dos resaltados también ocupa su lugar.
			if ( '' === $value ) {
				continue;
			}
			$part_width = $this->pdf->width( $value, $size, $font );
			$items[]    = array( $value, $is_highlight ? $highlight : $color, $part_width );
			$total     += $part_width;
		}
		if ( array() === $items ) {
			return;
		}
		$alignment = $this->title_alignment;
		$cursor    = 'center' === $alignment ? $x + ( $width - $total ) / 2 : ( 'right' === $alignment ? $x + $width - $total : $x );
		foreach ( $items as $item ) {
			$this->pdf->text( $item[0], $cursor, $y, $size, $item[1], $bold, $font );
			$cursor += $item[2];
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
			if ( $field->get( 'archived' ) || $this->pdf_field( $field, 'hidden', false ) || in_array( $type, array( 'hidden', 'consent' ), true ) ) {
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
		if ( array() !== $headings ) {
			// Con títulos, cada campo va solo bajo su título (antes se repetían todos en
			// «Información personal»); la foto va en la primera caja.
			$this->render_heading_groups( $form, $values, $photo );
			return;
		}
		$this->card_start( __( 'Información personal', 'toolsbox-registros' ), 100 );
		$this->render_photo( $photo );
		$this->render_input_rows( $inputs, $values );
		$this->card_end();
		$this->render_choice_card( __( 'Programa, nivel y modalidad', 'toolsbox-registros' ), array_slice( $choices, 0, 4 ), $values );
		$this->render_choice_card( __( 'Horario de clases', 'toolsbox-registros' ), array_slice( $choices, 4 ), $values );
	}

	/**
	 * Renderiza grupos delimitados por campos heading.
	 *
	 * @param Form                $form   Formulario.
	 * @param array<string,mixed> $values Valores guardados.
	 * @param string              $photo  Foto en JPEG para la primera caja.
	 */
	private function render_heading_groups( Form $form, array $values, string $photo = '' ): void {
		$current    = array();
		$title      = '';
		$hide_title = false;
		$first      = true;
		foreach ( $form->fields() as $field ) {
			if ( $field->get( 'archived' ) || $this->pdf_field( $field, 'hidden', false ) || in_array( $field->get( 'type' ), array( 'hidden', 'photo', 'consent' ), true ) ) {
				continue;
			}
			if ( 'heading' === $field->get( 'type' ) ) {
				// Los campos anteriores al primer encabezado también se imprimen, en una caja propia.
				if ( '' !== $title || array() !== $current ) {
					$this->render_heading_group( '' !== $title ? $title : __( 'Información personal', 'toolsbox-registros' ), $current, $values, $hide_title, $first ? $photo : null );
					$first = false;
				}
				$title      = (string) $field->get( 'label' );
				$hide_title = $this->pdf_field( $field, 'hide_title', false );
				$current    = array();
				continue;
			}
			$current[] = $field;
		}
		if ( '' !== $title ) {
			$this->render_heading_group( $title, $current, $values, $hide_title, $first ? $photo : null );
		}
	}

	/**
	 * Renderiza un grupo de campos.
	 *
	 * @param string              $title  Título del grupo.
	 * @param array<int,Field>    $fields Campos del grupo.
	 * @param array<string,mixed> $values     Valores guardados.
	 * @param bool                $hide_title Oculta la pestaña del grupo.
	 * @param string|null         $photo      Foto (o '' para el recuadro vacío) si es la primera caja.
	 */
	private function render_heading_group( string $title, array $fields, array $values, bool $hide_title = false, ?string $photo = null ): void {
		$inputs  = array_filter( $fields, static fn ( Field $field ): bool => array() === $field->get( 'options' ) );
		$choices = array_filter( $fields, static fn ( Field $field ): bool => array() !== $field->get( 'options' ) );
		$this->card_start( $hide_title ? '' : $title, null === $photo ? 40 : 100 );
		if ( null !== $photo ) {
			$this->render_photo( $photo );
		}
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
		$mode       = (string) $this->style['input_style'];
		$inline     = 'inline' === (string) ( $this->style['input_label_position'] ?? 'above' ) || ( 'inline' === $mode && 'above' === (string) ( $this->style['input_label_position'] ?? 'above' ) );
		$bottom     = $this->y;
		foreach ( $row as $item ) {
			$field = $item[0];
			$share = $item[1];
			$pdf   = is_array( $field->get( 'pdf' ) ) ? $field->get( 'pdf' ) : array();
			$bold  = 'yes' === ( $pdf['label_bold'] ?? 'inherit' ) || ( 'inherit' === ( $pdf['label_bold'] ?? 'inherit' ) && (bool) $this->style['label_bold'] );
			$width = $total * $share - ( count( $row ) > 1 ? 8 : 0 );
			$label = $this->caps( (string) $field->get( 'label' ), 'label_uppercase' );
			$value = $values[ $field->key() ] ?? '';
			$text  = '';
			if ( '' !== (string) $value ) {
				$text = ( new FieldTypeRegistry() )->get( $field->get( 'type' ) )->toExport( $value, $field );
			}
			if ( $inline ) {
				$label       = $this->fit( $label, $width * 0.6, $label_size );
				$label_width = $this->pdf->width( $label, $label_size, $this->body_font );
				$start       = $x + $label_width + 5;
				$this->pdf->text( $label, $x, $this->y, $label_size, $this->colors['label'], $bold, $this->body_font );
				$this->aligned_text( (string) $text, $start + 2, $x + $width - $start - 4, $this->y, $text_size, $this->colors['value'] );
				$this->pdf->rectangle( $start, $this->y + 2, max( 0, $x + $width - $start ), $line_width, $this->colors['line'] );
				$bottom = max( $bottom, $this->y + max( $label_size, $text_size ) + 4 );
				if ( $this->pdf_field( $field, 'help', false ) && '' !== trim( (string) $field->get( 'help' ) ) ) {
					$help_lines = $this->pdf->wrap( (string) $field->get( 'help' ), $width, 6, $this->body_font );
					foreach ( $help_lines as $help_index => $help_line ) {
						$this->aligned_text( $help_line, $x, $width, $this->y + max( $label_size, $text_size ) + 3 + $help_index * 7, 6, $this->colors['muted'] );
					}
					$bottom = max( $bottom, $this->y + max( $label_size, $text_size ) + 4 + count( $help_lines ) * 7 );
				}
			} else {
				$label_lines = array_slice( $this->pdf->wrap( $label, $width, $label_size, $this->body_font ), 0, 2 );
				$step        = $label_size + 1.5;
				foreach ( $label_lines as $index => $line ) {
					$this->aligned_text( $line, $x, $width, $this->y + $index * $step, $label_size, $this->colors['label'], $bold );
				}
				$help_lines = $this->pdf_field( $field, 'help', false ) && '' !== trim( (string) $field->get( 'help' ) ) ? $this->pdf->wrap( (string) $field->get( 'help' ), $width, 6, $this->body_font ) : array();
				foreach ( $help_lines as $help_index => $help_line ) {
					$this->aligned_text( $help_line, $x, $width, $this->y + count( $label_lines ) * $step + $help_index * 7, 6, $this->colors['muted'] );
				}
				$value_y = $this->y + count( $label_lines ) * $step + count( $help_lines ) * 7 - 1;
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
		if ( $inline ) {
			$inline_height = min( max( 12.0, (float) $this->field_padding - 4 ), max( $label_size, $text_size ) + 10 );
			$this->y       = $advance ? max( $this->y + $inline_height, $bottom + 2 ) : $bottom;
		} elseif ( 'box' === $mode ) {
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
			$this->pdf->photo_cover( $photo, $x + 3, $this->y + 3, 58, 70, max( 0.0, $this->num( 'photo_radius' ) - 3 ) );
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
		if ( $this->is_grid_field( $field ) ) {
			$rows      = $this->grid_rows( $options );
			$subtitles = count( array_filter( array_column( $rows, 'subtitle' ) ) );
			return $this->sub_band_height() + self::SUB_BAND_GAP + $this->num( 'group_title_gap' ) + 7 + count( $rows ) * $this->num( 'option_row_height' ) + $subtitles * ( $this->grid_subtitle_size( $this->num( 'option_size' ) ) + 2 ) + ( $this->pdf_field( $field, 'other_line', false ) ? $this->num( 'option_row_height' ) : 0 );
		}
		$columns = $this->option_columns_count( $field, $options, $width );
		$rows    = (int) ceil( count( $options ) / $columns );
		return $this->sub_band_height() + self::SUB_BAND_GAP + $this->num( 'group_title_gap' ) + 7 + max( 0, $rows - 1 ) * $this->num( 'option_row_height' ) + 2 + $this->option_tail() + ( $this->pdf_field( $field, 'other_line', false ) ? $this->num( 'option_row_height' ) : 0 );
	}

	/**
	 * Indica si el campo está configurado como cuadrícula de filas y opciones.
	 *
	 * @param Field $field Campo de opciones.
	 * @return bool
	 */
	private function is_grid_field( Field $field ): bool {
		// Como en el formato clásico, basta con escribir las opciones como «Fila | Opción».
		if ( array() === $field->get( 'options' ) ) {
			return false;
		}
		foreach ( $field->get( 'options' ) as $option ) {
			if ( 2 !== count( explode( '|', (string) $option['label'], 2 ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Agrupa las opciones de una cuadrícula por su etiqueta de fila.
	 *
	 * @param array<int,array<string,mixed>> $options Opciones.
	 * @return array<int,array{label:string,subtitle:string,options:array<int,array{value:string,label:string}>}>
	 */
	private function grid_rows( array $options ): array {
		$rows = array();
		foreach ( $options as $option ) {
			$parts    = explode( '|', (string) $option['label'], 2 );
			$row      = trim( $parts[0] );
			$label    = trim( $parts[1] );
			$subtitle = '';
			if ( str_contains( $row, '//' ) ) {
				list( $row, $subtitle ) = array_map( 'trim', explode( '//', $row, 2 ) );
			}
			$rows[ $row ]['label']     = $row;
			$rows[ $row ]['subtitle']  = $subtitle;
			$rows[ $row ]['options'][] = array(
				'value' => (string) $option['value'],
				'label' => $label,
			);
		}
		return array_values( $rows );
	}

	/**
	 * Calcula columnas según el texto real de las opciones.
	 *
	 * @param Field                          $field   Campo de opciones.
	 * @param array<int,array<string,mixed>> $options Opciones.
	 * @param float                          $width   Ancho disponible.
	 * @return int Número de columnas.
	 */
	private function option_columns_count( Field $field, array $options, float $width ): int {
		$requested = (int) $this->pdf_field( $field, 'columns', 0 );
		if ( $requested > 0 ) {
			return min( $requested, max( 1, count( $options ) ) );
		}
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
			$longest = max( $longest, $this->pdf->width( (string) $option['label'], $this->num( 'option_size' ), $this->body_font ) );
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
		$bar_width  = 'full' === $this->style['group_title_width'] ? $width : min( $width, $this->pdf->width( $title, $title_size, $this->section_font ) + 16 );
		if ( $this->num( 'group_title_radius' ) > 0 ) {
			$this->pdf->rounded_box( $x, $this->y, $bar_width, $band, $this->num( 'group_title_radius' ), $this->colors['group_bg'], '' );
		} else {
			$this->pdf->rectangle( $x, $this->y, $bar_width, $band, $this->colors['group_bg'] );
		}
		$align = 'inherit' === $this->style['group_title_alignment'] ? null : (string) $this->style['group_title_alignment'];
		$this->aligned_text( $title, $x + 5, $bar_width - 10, $this->y + $this->band_baseline( $band + 1 ), $title_size, $this->colors['group_text'], true, true, $align, $this->section_font );
		$this->y += $band + self::SUB_BAND_GAP + $this->num( 'group_title_gap' ) + 7;
		$options  = $field->get( 'options' );
		$selected = is_array( $values[ $field->key() ] ?? null ) ? array_map( 'strval', $values[ $field->key() ] ) : array( (string) ( $values[ $field->key() ] ?? '' ) );
		if ( $this->is_grid_field( $field ) ) {
			$this->render_grid_field( $field, $selected, $x, $width );
			return;
		}
		$columns    = $this->option_columns_count( $field, $options, $width );
		$cell_width = $width / $columns;
		$row_height = $this->num( 'option_row_height' );
		$size       = $this->num( 'checkbox_size' );
		$font       = $this->num( 'option_size' );
		$after      = 'after' === $this->style['checkbox_position'];
		$round      = 'circle' === $this->style['radio_shape'] && in_array( $field->get( 'type' ), array( 'radio', 'select' ), true );
		$label_room = min( $cell_width - $size - 6, $this->longest_option( $options ) + 8 );
		foreach ( $this->option_rows( $options, $columns, (string) $this->pdf_field( $field, 'column_order', 'rows' ) ) as $row_index => $row ) {
			$this->ensure( $row_height );
			$striped = 'yes' === $this->pdf_field( $field, 'striped', 'inherit' ) || ( 'inherit' === $this->pdf_field( $field, 'striped', 'inherit' ) && $this->style['options_striped'] );
			if ( $striped && 0 === $row_index % 2 ) {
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
		if ( $this->pdf_field( $field, 'other_line', false ) ) {
			// Fila propia después de la última opción: texto, casilla y línea para escribir.
			$this->ensure( $row_height );
			$other = __( 'Otro', 'toolsbox-registros' );
			$this->pdf->text( $other, $x, $this->y, $font, $this->colors['option_text'], false, $this->body_font );
			$box_x = $x + $this->pdf->width( $other, $font, $this->body_font ) + 4;
			$this->checkbox( $box_x, $this->y, false, $round );
			$line_x = $box_x + $size + 6;
			$this->pdf->rectangle( $line_x, $this->y + 3, max( 20, $x + $width - $line_x ), $this->num( 'input_line_width' ), $this->colors['line'] );
			$this->y += $row_height;
		}
		$this->y -= $row_height - 2 - $this->option_tail();
	}

	/**
	 * Distribuye opciones por filas o por columnas.
	 *
	 * @param array<int,array<string,mixed>> $options Opciones.
	 * @param int                            $columns Número de columnas.
	 * @param string                         $order   Orden de reparto.
	 * @return array<int,array<int,array<string,mixed>>>
	 */
	private function option_rows( array $options, int $columns, string $order ): array {
		if ( 'rows' === $order ) {
			return array_chunk( $options, $columns );
		}
		$rows   = (int) ceil( count( $options ) / $columns );
		$result = array_fill( 0, $rows, array() );
		foreach ( $options as $index => $option ) {
			$result[ $index % $rows ][ (int) floor( $index / $rows ) ] = $option;
		}
		return array_map( 'array_values', $result );
	}

	/**
	 * Dibuja una cuadrícula con columnas de opciones compartidas entre filas.
	 *
	 * @param Field         $field    Campo de opciones.
	 * @param array<string> $selected Valores elegidos.
	 * @param float         $x        Posición horizontal.
	 * @param float         $width    Ancho disponible.
	 * @return void
	 */
	private function render_grid_field( Field $field, array $selected, float $x, float $width ): void {
		$rows          = $this->grid_rows( $field->get( 'options' ) );
		$label_size    = $this->num( 'label_size' );
		$font          = $this->num( 'option_size' );
		$check         = $this->num( 'checkbox_size' );
		$label_width   = 0.0;
		$column_widths = array();
		foreach ( $rows as $row ) {
			$label_width = max( $label_width, $this->pdf->width( mb_strtoupper( $row['label'] ), $label_size, $this->body_font ) );
			foreach ( $row['options'] as $index => $option ) {
				$column_widths[ $index ] = max( $column_widths[ $index ] ?? 0, $this->pdf->width( $option['label'], $font, $this->body_font ) + $check + 10 );
			}
		}
		$available = max( 40, $width - $label_width - 12 );
		while ( $font > $this->num( 'option_size' ) - 2 && $label_width + array_sum( $column_widths ) > $width ) {
			$font         -= 0.5;
			$column_widths = array();
			foreach ( $rows as $row ) {
				foreach ( $row['options'] as $index => $option ) {
					$column_widths[ $index ] = max( $column_widths[ $index ] ?? 0, $this->pdf->width( $option['label'], $font, $this->body_font ) + $check + 10 );
				}
			}
		}
		if ( array_sum( $column_widths ) > $available ) {
			$column_widths = array_fill( 0, count( $column_widths ), $available / max( 1, count( $column_widths ) ) );
		}
		$striped = 'yes' === $this->pdf_field( $field, 'striped', 'inherit' ) || ( 'inherit' === $this->pdf_field( $field, 'striped', 'inherit' ) && $this->style['options_striped'] );
		foreach ( $rows as $row_index => $row ) {
			$max_lines = 1;
			foreach ( $row['options'] as $index => $option ) {
				$max_lines = max( $max_lines, count( $this->pdf->wrap( $option['label'], max( 20, $column_widths[ $index ] - $check - 8 ), $font, $this->body_font ) ) );
			}
			// La primera línea ocupa la fila normal; las líneas extra de las opciones y el
			// subtítulo de la fila van debajo de la línea base y amplían la fila hacia abajo.
			$first         = $this->num( 'option_row_height' );
			$subtitle_size = $this->grid_subtitle_size( $font );
			$below         = max( ( $max_lines - 1 ) * ( $font + 2 ), '' !== $row['subtitle'] ? $subtitle_size + 2 : 0 );
			$row_height    = $first + $below;
			$this->ensure( $row_height );
			if ( $striped && 0 === $row_index % 2 ) {
				$this->pdf->rectangle( $x - 3, $this->y - $first + 4.5, $width + 6, $row_height, $this->colors['stripe'] );
			}
			$row_label = mb_strtoupper( $row['label'] );
			$this->pdf->text( $row_label, $x, $this->y, $label_size, $this->colors['label'], true, $this->body_font );
			if ( '' !== $row['subtitle'] ) {
				$this->pdf->text( $row['subtitle'], $x, $this->y + $subtitle_size + 2, $subtitle_size, $this->colors['section_bg'], false, $this->body_font );
			}
			$option_x = $x + $label_width + 12;
			foreach ( $row['options'] as $index => $option ) {
				$option_width = $column_widths[ $index ];
				$lines        = $this->pdf->wrap( $option['label'], max( 20, $option_width - $check - 8 ), $font, $this->body_font );
				foreach ( $lines as $line_index => $line ) {
					$this->aligned_text( $line, $option_x, max( 20, $option_width - $check - 8 ), $this->y + $line_index * ( $font + 2 ), $font, $this->colors['option_text'], false, false, null, $this->body_font );
				}
				$this->checkbox( $option_x + min( $option_width - $check, $this->pdf->width( $lines[0] ?? '', $font, $this->body_font ) + 4 ), $this->y, in_array( (string) $option['value'], $selected, true ), false );
				$option_x += $option_width;
			}
			$this->y += $row_height;
		}
		if ( $this->pdf_field( $field, 'other_line', false ) ) {
			$this->ensure( $this->num( 'option_row_height' ) );
			// Igual que las opciones: texto, casilla y una línea para escribir.
			$other   = __( 'Otro', 'toolsbox-registros' );
			$other_x = $x + $label_width + 12;
			$this->pdf->text( $other, $other_x, $this->y, $font, $this->colors['option_text'], false, $this->body_font );
			$box_x = $other_x + $this->pdf->width( $other, $font, $this->body_font ) + 4;
			$this->checkbox( $box_x, $this->y, false );
			$line_x = $box_x + $check + 6;
			$this->pdf->rectangle( $line_x, $this->y + 3, max( 20, $x + $width - $line_x ), $this->num( 'input_line_width' ), $this->colors['line'] );
			$this->y += $this->num( 'option_row_height' );
		}
	}

	/**
	 * Tamaño del subtítulo de una fila de la cuadrícula («Fila // Subtítulo»).
	 *
	 * @param float $font Tamaño de las opciones.
	 * @return float
	 */
	private function grid_subtitle_size( float $font ): float {
		return max( 5.0, $font - 1.5 );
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
	 * @param Form          $form Formulario.
	 * @param array<string> $only Bloques que se deben imprimir.
	 */
	private function render_information( Form $form, array $only = array() ): void {
		$settings = $form->settings();
		$sections = array(
			'logistics'  => array( __( 'Aspectos logísticos del aprendizaje', 'toolsbox-registros' ), PdfRichText::rich_lines( (string) ( $settings['learning_logistics_html'] ?? '' ) ) ),
			'conditions' => array( __( 'Condiciones de la matrícula', 'toolsbox-registros' ), PdfRichText::rich_lines( (string) ( $settings['enrollment_conditions_html'] ?? '' ) ) ),
			'intro'      => array( (string) $this->design['intro_title'], PdfRichText::rich_lines( (string) ( $this->design['intro'] ?? '' ) ) ),
		);
		$title    = __( 'Condiciones', 'toolsbox-registros' );
		$lines    = array();
		foreach ( explode( "\n", str_replace( "\r", '', (string) ( $this->design['terms'] ?? '' ) ) ) as $line ) {
			if ( str_starts_with( ltrim( $line ), '## ' ) ) {
				$sections[] = array( 'terms', $title, PdfRichText::rich_lines( implode( "\n", $lines ) ) );
				$title      = trim( substr( ltrim( $line ), 3 ) );
				$lines      = array();
				continue;
			}
			$lines[] = $line;
		}
		$sections[] = array( 'terms', $title, PdfRichText::rich_lines( implode( "\n", $lines ) ) );
		foreach ( $sections as $key => $section ) {
			if ( 3 === count( $section ) ) {
				list( $section_key, $heading, $content ) = $section;
			} else {
				$section_key               = $key;
				list( $heading, $content ) = $section;
			}
			if ( array() !== $only && ! in_array( $section_key, $only, true ) ) {
				continue;
			}
			// Un mismo texto copiado en varios ajustes se imprime una sola vez.
			$signature = PdfRichText::signature( $content );
			if ( array() !== $content && ! isset( $this->printed_information[ $signature ] ) ) {
				$this->printed_information[ $signature ] = true;
				$this->render_text_card( $heading, $content );
			}
		}
	}

	/**
	 * Caja de texto con párrafos, negritas y viñetas.
	 *
	 * @param string                         $title Título de la caja.
	 * @param array<int,array<string,mixed>> $lines Líneas con tramos.
	 */
	private function render_text_card( string $title, array $lines ): void {
		$size                   = $this->num( 'info_text_size' ) > 0 ? $this->num( 'info_text_size' ) : $this->num( 'text_size' );
		$ratio                  = $this->num( 'info_line_height' );
		$leading                = $ratio >= 1 ? $size * $ratio : $size + 2.5;
		$indent                 = $size * 1.6;
		$alignment              = $this->info_alignment();
		$this->text_card_active = true;
		$this->card_start( $title, 24 );
		foreach ( $lines as $line ) {
			// Sangría colgante por nivel de lista: el marcador va en la sangría y el texto alineado.
			$level   = max( (int) ( $line['level'] ?? 0 ), '' !== trim( (string) $line['bullet'] ) ? 1 : 0 );
			$offset  = $level * $indent;
			$wrapped = $this->wrap_rich_line( $line, $this->inner_width() - $offset, $size );
			foreach ( $wrapped as $number => $piece ) {
				$this->ensure( $leading );
				if ( 0 === $number && '' !== trim( (string) $line['bullet'] ) ) {
					$this->pdf->text( $line['bullet'], $this->inner_left() + $offset - $indent + 2, $this->y, $size, $this->colors['text'], false, $this->body_font );
				}
				$justify = 'justify' === $alignment && ! $piece['last'];
				$plain   = 1 === count( $piece['runs'] ) && ! $piece['runs'][0]['bold'] && ! $piece['runs'][0]['italic'] && ! $piece['runs'][0]['underline'] && '' === $piece['runs'][0]['color'];
				if ( $plain && ! $justify ) {
					// Mismo trazado que antes para el texto sin formato.
					$plain_alignment = 'inherit' === $this->style['info_alignment'] ? null : ( 'justify' === $alignment ? 'left' : $alignment );
					$this->aligned_text( $piece['runs'][0]['text'], $this->inner_left() + $offset, $this->inner_width() - $offset, $this->y, $size, $this->colors['text'], false, false, $plain_alignment );
				} else {
					$this->draw_rich_line( $piece['runs'], $this->inner_left() + $offset, $this->inner_width() - $offset, $this->y, $size, $justify, 'justify' === $alignment ? 'left' : $alignment );
				}
				$this->y += $leading;
			}
			$this->y += $this->num( 'info_paragraph_gap' );
		}
		$this->card_end();
		$this->text_card_active = false;
	}

	/**
	 * Divide una línea con formato en renglones por palabras completas, sin perder
	 * el formato de cada tramo. Solo una palabra más ancha que el renglón se corta.
	 *
	 * @param array<string,mixed> $line  Línea.
	 * @param float               $width Ancho.
	 * @param float               $size  Tamaño.
	 * @return array<int,array{runs:array<int,array>,last:bool}>
	 */
	private function wrap_rich_line( array $line, float $width, float $size ): array {
		$runs = $line['runs'];
		if ( 1 === count( $runs ) && ! $runs[0]['bold'] && ! $runs[0]['italic'] && ! $runs[0]['underline'] && '' === $runs[0]['color'] ) {
			// Texto sin formato: mismo corte que en versiones anteriores, para no mover ningún PDF existente.
			$plain = $this->pdf->wrap( (string) $runs[0]['text'], $width, $size, $this->body_font );
			$count = count( $plain );
			$out   = array();
			foreach ( $plain as $index => $text ) {
				$out[] = array(
					'runs' => array( array( 'text' => $text ) + $runs[0] ),
					'last' => $count - 1 === $index,
				);
			}
			return $out;
		}
		// Unidades: palabras (que pueden mezclar tramos, p. ej. <b>DUR</b>ACIÓN) y espacios.
		$units = array();
		foreach ( $line['runs'] as $run ) {
			$tokens = preg_split( '/(\s+)/u', (string) $run['text'], -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
			foreach ( false === $tokens ? array() : $tokens as $token ) {
				$space   = (bool) preg_match( '/^\s+$/u', $token );
				$token   = $space ? ' ' : $token;
				$segment = array( 'text' => $token ) + $run;
				$last    = count( $units ) - 1;
				if ( ! $space && $last >= 0 && ! $units[ $last ]['space'] ) {
					$units[ $last ]['segments'][] = $segment;
					$units[ $last ]['width']     += $this->pdf->width( $token, $size, $this->body_font );
					continue;
				}
				$units[] = array(
					'space'    => $space,
					'segments' => array( $segment ),
					'width'    => $this->pdf->width( $token, $size, $this->body_font ),
				);
			}
		}
		$rows    = array( array() );
		$used    = 0.0;
		$pending = null;
		foreach ( $units as $unit ) {
			if ( $unit['space'] ) {
				$pending = array() === end( $rows ) ? null : $unit;
				continue;
			}
			$gap = null === $pending ? 0.0 : $pending['width'];
			if ( array() !== end( $rows ) && $used + $gap + $unit['width'] > $width ) {
				$rows[]  = array();
				$used    = 0.0;
				$pending = null;
				$gap     = 0.0;
			}
			if ( null !== $pending ) {
				$rows[ count( $rows ) - 1 ] = array_merge( end( $rows ), $pending['segments'] );
			}
			$pending = null;
			if ( $unit['width'] > $width ) {
				// Palabra imposible de acomodar: se corta por caracteres.
				foreach ( $unit['segments'] as $segment ) {
					foreach ( mb_str_split( $segment['text'] ) as $char ) {
						$char_width = $this->pdf->width( $char, $size, $this->body_font );
						if ( $used > 0 && $used + $char_width > $width ) {
							$rows[] = array();
							$used   = 0.0;
						}
						$rows[ count( $rows ) - 1 ][] = array( 'text' => $char ) + $segment;
						$used                        += $char_width;
					}
				}
				continue;
			}
			$rows[ count( $rows ) - 1 ] = array_merge( end( $rows ), $unit['segments'] );
			$used                      += $gap + $unit['width'];
		}
		$rows  = array_values( array_filter( $rows ) );
		$count = count( $rows );
		$out   = array();
		foreach ( $rows as $index => $segments ) {
			$runs = array();
			foreach ( $segments as $segment ) {
				$previous = count( $runs ) - 1;
				if ( $previous >= 0 && $this->same_style( $runs[ $previous ], $segment ) ) {
					$runs[ $previous ]['text'] .= $segment['text'];
				} else {
					$runs[] = $segment;
				}
			}
			$out[] = array(
				'runs' => $runs,
				'last' => $count - 1 === $index,
			);
		}
		return $out;
	}

	/**
	 * Indica si dos tramos comparten formato.
	 *
	 * @param array<string,mixed> $a Tramo.
	 * @param array<string,mixed> $b Tramo.
	 * @return bool
	 */
	private function same_style( array $a, array $b ): bool {
		foreach ( array( 'bold', 'italic', 'underline', 'color' ) as $key ) {
			if ( ( $a[ $key ] ?? null ) !== ( $b[ $key ] ?? null ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Dibuja los tramos de un renglón. Al justificar, el espacio sobrante se
	 * reparte entre los espacios para que el renglón mida exactamente el ancho.
	 *
	 * @param array<int,array> $runs      Tramos.
	 * @param float            $x         Inicio.
	 * @param float            $width     Ancho.
	 * @param float            $y         Línea base.
	 * @param float            $size      Tamaño.
	 * @param bool             $justify   Justificar.
	 * @param string           $alignment left, center o right cuando no se justifica.
	 * @return void
	 */
	private function draw_rich_line( array $runs, float $x, float $width, float $y, float $size, bool $justify, string $alignment = 'left' ): void {
		$tokens = array();
		foreach ( $runs as $run ) {
			$parts = preg_split( '/(\s+)/u', (string) $run['text'], -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY );
			foreach ( false === $parts ? array() : $parts as $token ) {
				$tokens[] = array( $token, $run, (bool) preg_match( '/^\s+$/u', $token ) );
			}
		}
		while ( array() !== $tokens && $tokens[0][2] ) {
			array_shift( $tokens );
		}
		while ( array() !== $tokens && end( $tokens )[2] ) {
			array_pop( $tokens );
		}
		if ( array() === $tokens ) {
			return;
		}
		$total = 0.0;
		$gaps  = 0;
		foreach ( $tokens as $token ) {
			$total += $this->pdf->width( $token[0], $size, $this->body_font );
			$gaps  += $token[2] ? 1 : 0;
		}
		$extra  = $justify && $gaps > 0 ? max( 0.0, ( $width - $total ) / $gaps ) : 0.0;
		$cursor = $x;
		if ( ! $justify && 'center' === $alignment ) {
			$cursor += max( 0.0, ( $width - $total ) / 2 );
		} elseif ( ! $justify && 'right' === $alignment ) {
			$cursor += max( 0.0, $width - $total );
		}
		foreach ( $tokens as $index => $token ) {
			$color = '' !== $token[1]['color'] ? PdfDesign::rgb( $token[1]['color'] ) : $this->colors['text'];
			if ( $token[2] ) {
				$advance = $this->pdf->width( $token[0], $size, $this->body_font ) + $extra;
				// Un subrayado continúa por el espacio cuando también lo está la palabra siguiente.
				if ( $token[1]['underline'] && ! empty( $tokens[ $index + 1 ][1]['underline'] ) ) {
					$thick = max( 0.35, $size * 0.045 );
					$this->pdf->rectangle( $cursor, $y + max( 1.0, $size * 0.12 ) - $thick / 2, $advance, $thick, $color );
				}
				$cursor += $advance;
				continue;
			}
			$this->pdf->styled_text( $token[0], $cursor, $y, $size, $color, $token[1]['bold'], $token[1]['italic'], $token[1]['underline'], $this->body_font );
			$cursor += $this->pdf->width( $token[0], $size, $this->body_font );
		}
	}

	/** Alineación efectiva del texto informativo. */
	private function info_alignment(): string {
		return 'inherit' === $this->style['info_alignment'] ? $this->text_alignment : $this->style['info_alignment'];
	}

	/** Dibuja el texto de cierre sin caja, centrado antes de las firmas. */
	private function render_closing(): void {
		$lines = PdfRichText::rich_lines( (string) ( $this->design['closing_text'] ?? '' ) );
		if ( array() === $lines ) {
			return;
		}
		$size = $this->num( 'info_text_size' ) > 0 ? $this->num( 'info_text_size' ) : $this->num( 'text_size' );
		$this->ensure( $size + 8 );
		foreach ( $lines as $line ) {
			foreach ( $this->wrap_rich_line( $line, $this->inner_width(), $size ) as $piece ) {
				$this->draw_rich_line( $piece['runs'], $this->inner_left(), $this->inner_width(), $this->y, $size, false, 'center' );
				$this->y += $size + 2;
			}
		}
		// Aire antes de la caja siguiente, cuya pestaña sobresale por encima del borde.
		$this->y += $this->num( 'info_paragraph_gap' ) + 6 + ( 'tab' === $this->style['section_header'] ? $this->band_height() / 2 : 0 );
	}

	/** Renderiza las líneas para diligenciar por la institución. */
	private function render_office(): void {
		$labels = array_values( array_filter( array_map( 'trim', explode( "\n", str_replace( "\r", '', (string) ( $this->design['office_fields'] ?? '' ) ) ) ) ) );
		if ( array() === $labels ) {
			return;
		}
		if ( 'lines' === (string) ( $this->design['office_style'] ?? 'box' ) ) {
			$this->render_office_lines( $labels );
			return;
		}
		$size  = $this->num( 'label_size' );
		$label = min( $this->inner_width() * 0.45, max( array_map( fn ( string $text ): float => $this->pdf->width( $text, $size, $this->body_font ), $labels ) ) + 8 );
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
	 * Renderiza el espacio institucional sin caja ni pestaña.
	 *
	 * @param array<int,string> $labels Etiquetas.
	 * @return void
	 */
	private function render_office_lines( array $labels ): void {
		$size        = (int) ( $this->design['office_label_size'] ?? 0 ) > 0 ? (float) $this->design['office_label_size'] : $this->num( 'text_size' ) + 2;
		$title_size  = max( 6.0, $this->num( 'text_size' ) - 1 );
		$label_max   = max( array_map( fn ( string $text ): float => $this->pdf->width( $text, $size, $this->body_font ), $labels ) );
		$label_width = min( $this->inner_width() - 20, $label_max + 8 );
		$this->ensure( $title_size + 16 + count( $labels ) * 22 );
		$caption = trim( (string) ( $this->design['office_title'] ?? '' ) );
		if ( '' !== $caption ) {
			$this->aligned_text( $caption, $this->inner_left(), $this->inner_width(), $this->y + $title_size, $title_size, $this->colors['muted'], false, false, 'center' );
			$this->y += $title_size + 9;
		}
		// Solo el separador es punteado; los renglones para escribir son líneas continuas.
		$this->pdf->dotted_line( $this->inner_left(), $this->y, $this->inner_width(), $this->colors['muted'] );
		$this->y += 10;
		foreach ( $labels as $label ) {
			$this->ensure( 22 );
			$this->aligned_text( $this->fit( $label, max( 1, $label_width - 8 ), $size ), $this->inner_left(), $label_width, $this->y + 4, $size, $this->colors['label'] );
			$line_x = $this->inner_left() + $label_width + 8;
			$this->pdf->rectangle( $line_x, $this->y + 6, max( 0, $this->inner_width() - $label_width - 8 ), max( 0.5, $this->num( 'input_line_width' ) ), $this->colors['line'] );
			$this->y += 22;
		}
		$this->y += $this->num( 'card_gap' ) + ( 'tab' === $this->style['section_header'] ? $this->band_height() / 2 : 0 );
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
			if ( 'consent' !== $field->get( 'type' ) || $field->get( 'archived' ) || $this->pdf_field( $field, 'hidden', false ) ) {
				continue;
			}
			$this->card_start( __( 'Validación', 'toolsbox-registros' ), 30 );
			$this->ensure( 18 );
			$checked = '1' === (string) ( $values[ $field->key() ] ?? '' );
			$this->checkbox( $this->inner_left(), $this->y, $checked );
			foreach ( $this->pdf->wrap( (string) $field->get( 'label' ), $this->inner_width() - $box - 5, $size, $this->body_font ) as $line ) {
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
		if ( 'lines' === (string) ( $this->design['signature_style'] ?? 'box' ) ) {
			$this->render_signature_lines( $labels );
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
	 * Renderiza las firmas sin caja ni título.
	 *
	 * @param array<int,string> $labels Etiquetas.
	 * @return void
	 */
	private function render_signature_lines( array $labels ): void {
		$size  = $this->num( 'text_size' );
		$count = min( 2, count( $labels ) );
		$width = $this->inner_width() / $count;
		$this->ensure( 44 );
		// Líneas continuas cortas: la primera pegada al margen izquierdo y la última al derecho.
		$line = min( $width - 12, max( 140.0, $this->inner_width() * 0.36 ) );
		foreach ( array_slice( $labels, 0, 2 ) as $index => $label ) {
			$x = 1 === $count ? $this->inner_left() + ( $this->inner_width() - $line ) / 2 : ( 0 === $index ? $this->inner_left() : $this->inner_left() + $this->inner_width() - $line );
			$this->pdf->rectangle( $x, $this->y + 18, $line, 0.7, $this->colors['text'] );
			$this->aligned_text( $this->fit( $label, $line, $size ), $x, $line, $this->y + 30, $size, $this->colors['text'], false, false, 'center' );
		}
		$this->y += 42 + $this->num( 'card_gap' ) + ( 'tab' === $this->style['section_header'] ? $this->band_height() / 2 : 0 );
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
		$pad_y       = $this->num( 'card_padding_y' );
		$has_title   = '' !== trim( $title );
		$header_size = $has_title ? $this->header_height() : $pad_y + 2;
		$this->ensure( $header_size + $pad_y + $min_content + $pad_y );
		$this->card_top   = $this->y;
		$this->card_title = $title;
		$this->card_mark  = $this->pdf->mark();
		if ( $has_title ) {
			$this->section_title( $this->card_top, $title );
		}
		$this->y           += $header_size + $pad_y + $this->num( 'label_size' );
		$this->photo_bottom = 0;
	}

	/**
	 * Dibuja el título de una sección según el estilo configurado.
	 *
	 * @param float  $top   Borde superior de la tarjeta.
	 * @param string $title Título.
	 */
	private function section_title( float $top, string $title ): void {
		$size      = $this->num( 'section_title_size' );
		$band      = $this->band_height();
		$title     = $this->caps( $title, 'section_title_uppercase' );
		$alignment = 'inherit' === (string) ( $this->style['section_title_alignment'] ?? 'inherit' ) ? $this->title_alignment : (string) $this->style['section_title_alignment'];
		switch ( $this->style['section_header'] ) {
			case 'tab':
				// Pestaña que monta sobre el borde superior de la tarjeta.
				$text  = $this->fit( $title, $this->content_width - 40, $size, $this->section_font );
				$width = $this->pdf->width( $text, $size, $this->section_font ) + 28;
				$x     = 'left' === $alignment ? self::LEFT + 14 : ( 'right' === $alignment ? self::LEFT + $this->content_width - 14 - $width : self::LEFT + ( $this->content_width - $width ) / 2 );
				$this->pdf->rounded_box( $x, $top - $band / 2, $width, $band, $this->num( 'section_title_radius' ), $this->colors['section_bg'], '' );
				$this->pdf->text( $text, $x + 14, $top - $band / 2 + $this->band_baseline( $band ), $size, $this->colors['section_text'], true, $this->section_font );
				break;
			case 'none':
				$this->aligned_text( $title, $this->inner_left(), $this->inner_width(), $top + $this->num( 'card_padding_y' ) + $size, $size, $this->colors['section_bg'], true, true, $alignment, $this->section_font );
				break;
			default:
				$this->pdf->rounded_rectangle_top( self::LEFT, $top, $this->content_width, $band, $this->num( 'card_radius' ), $this->colors['section_bg'] );
				$this->aligned_text( $title, $this->inner_left(), $this->inner_width(), $top + $this->band_baseline( $band ), $size, $this->colors['section_text'], true, true, $alignment, $this->section_font );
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
		$fill    = $this->colors['card_fill'];
		$border  = $this->text_card_active && $this->num( 'text_card_border_width' ) > 0 ? $this->num( 'text_card_border_width' ) : $this->num( 'card_border_width' );
		if ( '' !== $fill || $border > 0 ) {
			// Relleno y borde van debajo del contenido ya dibujado, así el título
			// de la tarjeta (pestaña o banda) queda encima sin volver a dibujarlo.
			$top        = $this->card_top;
			$color      = $this->text_card_active ? $this->colors['text_card_border'] : $this->colors['card_border'];
			$card_width = $this->content_width;
			$this->pdf->insert_at(
				$this->card_mark,
				static function ( PdfDocument $pdf ) use ( $top, $height, $radius, $fill, $border, $color, $card_width ): void {
					if ( '' !== $fill ) {
						$pdf->rounded_box( self::LEFT, $top, $card_width, $height, $radius, $fill, '' );
					}
					if ( $border > 0 ) {
						$pdf->rounded_outline( self::LEFT, $top, $card_width, $height, $radius, $color, $border );
					}
				}
			);
		}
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
		if ( $this->y + $height <= $this->page_height - $this->bottom_margin ) {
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
		$pdf_width = $this->pdf_field( $field, 'width', 'inherit' );
		$width     = 'inherit' === $pdf_width ? (string) $field->get( 'width' ) : $pdf_width;
		return array(
			'half'       => 0.5,
			'third'      => 1 / 3,
			'two_thirds' => 2 / 3,
		)[ $width ] ?? 1.0;
	}

	/**
	 * Devuelve un ajuste opcional del campo para el PDF sin mutar el esquema.
	 *
	 * @param Field  $field   Campo.
	 * @param string $key     Clave del ajuste.
	 * @param mixed  $fallback Valor predeterminado.
	 * @return mixed
	 */
	private function pdf_field( Field $field, string $key, mixed $fallback ): mixed {
		$pdf = $field->get( 'pdf' );
		return is_array( $pdf ) && array_key_exists( $key, $pdf ) ? $pdf[ $key ] : $fallback;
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
		return $this->content_width - 2 * $this->num( 'card_padding_x' );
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
	private function fit( string $text, float $width, float $size, ?string $font = null ): string {
		$font = $font ?? $this->body_font;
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
	private function aligned_text( string $text, float $x, float $width, float $y, float $size, string $color, bool $bold = false, bool $title = false, ?string $alignment = null, ?string $font = null ): void {
		$font       = $font ?? $this->body_font;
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
