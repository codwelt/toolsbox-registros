<?php
/**
 * Nombre de la opción elegida (p. ej. el curso) impreso en el encabezado del PDF.
 *
 * @package ToolsBoxRegistros
 */

declare(strict_types=1);
namespace Codwelt\ToolsBoxRegistros\Export;

use Codwelt\ToolsBoxRegistros\Domain\Form;
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Resuelve el texto de la opción elegida y lo dibuja con su fuente, tamaño,
 * color, alineación y posición configurados.
 */
final class PdfHeaderLabel {
	/** Tamaño cuando se deja en automático. */
	public const DEFAULT_SIZE = 24;

	/**
	 * Texto que se imprime; vacío si no hay nada que mostrar.
	 *
	 * @var string
	 */
	private string $text = '';

	/**
	 * Recurso de fuente en el documento.
	 *
	 * @var string
	 */
	private string $font = 'F1';

	/**
	 * Prepara el texto y registra la fuente en el documento.
	 *
	 * @param PdfDocument         $pdf        Documento.
	 * @param Form                $form       Formulario.
	 * @param array<string,mixed> $design     Diseño normalizado.
	 * @param array<string,mixed> $values     Respuestas de la inscripción.
	 * @param string              $title_font Fuente del título, usada para los caracteres que falten.
	 */
	public function __construct( private PdfDocument $pdf, Form $form, private array $design, array $values, string $title_font = 'F1' ) {
		$this->text = self::resolve( $form, $design, $values );
		if ( '' === $this->text ) {
			return;
		}
		$font       = PdfDesign::font( (int) ( $design['header_font_id'] ?? 0 ) );
		$this->font = null === $font ? $title_font : $pdf->add_font( $font, $title_font );
	}

	/**
	 * Respuestas que ve el encabezado: las de la inscripción y, en el PDF de
	 * ejemplo, la opción de prueba (que no marca nada en el cuerpo).
	 *
	 * @param array<string,mixed> $entry  Metadatos; `sample_header` trae la opción de prueba.
	 * @param array<string,mixed> $values Respuestas.
	 * @return array<string,mixed>
	 */
	public static function values( array $entry, array $values ): array {
		$sample = $entry['sample_header'] ?? array();
		return is_array( $sample ) ? array_merge( $values, $sample ) : $values;
	}

	/**
	 * Texto de la opción elegida, con el texto alternativo configurado si existe.
	 *
	 * @param Form                $form   Formulario.
	 * @param array<string,mixed> $design Diseño.
	 * @param array<string,mixed> $values Respuestas.
	 * @return string
	 */
	public static function resolve( Form $form, array $design, array $values ): string {
		$key = (string) ( $design['header_field'] ?? '' );
		return self::resolve_field( $form, $key, $values, (string) ( $design['header_map'] ?? '' ) );
	}

	/**
	 * Resuelve la respuesta de un campo usando sus etiquetas de opción.
	 *
	 * @param Form                $form   Formulario.
	 * @param string              $key    Clave del campo.
	 * @param array<string,mixed> $values Respuestas.
	 * @param string              $map     Equivalencias.
	 * @return string
	 */
	public static function resolve_field( Form $form, string $key, array $values, string $map = '' ): string {
		if ( '' === $key || ! isset( $values[ $key ] ) ) {
			return '';
		}
		$field = null;
		foreach ( $form->fields() as $candidate ) {
			if ( $candidate->key() === $key ) {
				$field = $candidate;
				break;
			}
		}
		if ( null === $field ) {
			return '';
		}
		$chosen  = array_map( 'strval', is_array( $values[ $key ] ) ? $values[ $key ] : array( $values[ $key ] ) );
		$options = (array) $field->get( 'options' );
		$labels  = array();
		foreach ( $chosen as $value ) {
			if ( '' === trim( $value ) ) {
				continue;
			}
			$label = $value;
			foreach ( $options as $option ) {
				if ( (string) ( $option['value'] ?? '' ) === $value ) {
					$label = (string) ( $option['label'] ?? $value );
					break;
				}
			}
			$labels[] = self::mapped( $label, $value, $map );
		}
		return trim( implode( ' · ', $labels ) );
	}

	/**
	 * Busca «Opción = Texto en el PDF» por etiqueta o valor, sin distinguir mayúsculas.
	 *
	 * @param string $label Etiqueta de la opción.
	 * @param string $value Valor guardado.
	 * @param string $map   Una equivalencia por línea.
	 * @return string
	 */
	public static function mapped( string $label, string $value, string $map ): string {
		$lines = preg_split( '/\R/u', $map );
		foreach ( false === $lines ? array() : $lines as $line ) {
			$parts = explode( '=', $line, 2 );
			if ( 2 !== count( $parts ) ) {
				continue;
			}
			$from = mb_strtolower( trim( $parts[0] ) );
			if ( '' !== $from && ( mb_strtolower( trim( $label ) ) === $from || mb_strtolower( trim( $value ) ) === $from ) && '' !== trim( $parts[1] ) ) {
				return trim( $parts[1] );
			}
		}
		return $label;
	}

	/**
	 * Dibuja el texto en la página actual.
	 *
	 * @param float $page_width Ancho de la página.
	 * @param bool  $first      Primera página.
	 * @return void
	 */
	public function draw( float $page_width, bool $first ): void {
		if ( '' === $this->text || ( ! $first && ! $this->design['header_all_pages'] ) ) {
			return;
		}
		$text   = $this->design['header_uppercase'] ? mb_strtoupper( $this->text ) : $this->text;
		$size   = $this->design['header_size'] > 0 ? (float) $this->design['header_size'] : (float) self::DEFAULT_SIZE;
		$margin = (float) $this->design['header_margin'];
		$width  = max( 40.0, $page_width - 2 * $margin );
		while ( $size > 8 && $this->pdf->width( $text, $size, $this->font ) > $width ) {
			$size -= 0.5;
		}
		$text_width = $this->pdf->width( $text, $size, $this->font );
		$alignment  = (string) $this->design['header_alignment'];
		$x          = 'center' === $alignment ? ( $page_width - $text_width ) / 2 : ( 'right' === $alignment ? $page_width - $margin - $text_width : $margin );
		$this->pdf->text( $text, $x, (float) $this->design['header_top'], $size, PdfDesign::rgb( (string) $this->design['header_color'] ), (bool) $this->design['header_bold'], $this->font );
	}
}
