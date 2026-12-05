<?php
/**
 * Convierte el HTML del editor en líneas simples para el PDF.
 *
 * @package ToolsBoxRegistros
 */

declare(strict_types=1);
namespace Codwelt\ToolsBoxRegistros\Export;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/** Conserva párrafos, títulos, listas y líneas en negrita del contenido del editor. */
final class PdfRichText {
	/**
	 * Separa el contenido en líneas con formato.
	 *
	 * Los títulos (h1–h6) y los párrafos completamente en negrita se marcan como
	 * negrita; los elementos de lista llevan viñeta o número. También acepta
	 * texto plano, donde «## Título» y «**línea**» se marcan como negrita.
	 *
	 * @param string $html Contenido HTML o texto plano.
	 * @return array<int,array{text:string,bold:bool,bullet:string}>
	 */
	public static function lines( string $html ): array {
		$html = str_replace( array( "\r\n", "\r" ), "\n", $html );
		if ( '' === trim( wp_strip_all_tags( $html ) ) ) {
			return array();
		}
		// Sin etiquetas de bloque, cada salto de línea es una línea (texto plano o autop pendiente).
		if ( ! preg_match( '/<(p|div|h[1-6]|li|br|ul|ol|table|tr|blockquote)\b/i', $html ) ) {
			$html = implode( '', array_map( static fn ( string $line ): string => '<p>' . $line . '</p>', explode( "\n", $html ) ) );
		}
		$html  = preg_replace( '/<br\s*\/?>/i', "\n", $html );
		$html  = preg_replace_callback(
			'/<ol\b[^>]*>(.*?)<\/ol>/is',
			static function ( array $ordered ): string {
				$number = 0;
				return (string) preg_replace_callback(
					'/<li\b[^>]*>/i',
					static function () use ( &$number ): string {
						++$number;
						return '<li data-n="' . $number . '">';
					},
					$ordered[1]
				);
			},
			(string) $html
		);
		$lines = array();
		preg_match_all( '/<(h[1-6]|p|li|td|th)\b([^>]*)>(.*?)<\/\1>|([^<]+)|<[^>]*>/is', (string) $html, $blocks, PREG_SET_ORDER );
		foreach ( $blocks as $block ) {
			$tag   = strtolower( $block[1] ?? '' );
			$inner = '' !== $tag ? $block[3] : ( $block[4] ?? '' );
			if ( '' === trim( $inner ) ) {
				continue;
			}
			$bullet = '';
			if ( 'li' === $tag ) {
				$bullet = preg_match( '/data-n="(\d+)"/', $block[2], $number ) ? $number[1] . '.' : '•';
			}
			$whole_bold = (bool) preg_match( '/^\s*<(strong|b)\b[^>]*>.*<\/\1>\s*$/is', $inner );
			foreach ( explode( "\n", $inner ) as $index => $part ) {
				$text = trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $part ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
				$text = trim( str_replace( "\u{00a0}", ' ', $text ) );
				if ( '' === $text ) {
					continue;
				}
				$bold = ( str_starts_with( $tag, 'h' ) && 2 === strlen( $tag ) ) || $whole_bold;
				if ( str_starts_with( $text, '## ' ) ) {
					$text = trim( substr( $text, 3 ) );
					$bold = true;
				} elseif ( strlen( $text ) > 4 && str_starts_with( $text, '**' ) && str_ends_with( $text, '**' ) ) {
					$text = trim( substr( $text, 2, -2 ) );
					$bold = true;
				}
				if ( 'li' !== $tag && preg_match( '/^[-•*]\s+(.+)$/u', $text, $item ) ) {
					$text    = $item[1];
					$lines[] = array(
						'text'   => $text,
						'bold'   => $bold,
						'bullet' => '•',
					);
					continue;
				}
				$lines[] = array(
					'text'   => $text,
					'bold'   => $bold,
					'bullet' => 0 === $index ? $bullet : ( '' !== $bullet ? ' ' : '' ),
				);
			}
		}
		return $lines;
	}
	/**
	 * Huella del texto, sin formato ni espacios, para detectar contenidos repetidos.
	 *
	 * @param array<int,array{text:string,bold:bool,bullet:string}> $lines Líneas.
	 * @return string
	 */
	public static function signature( array $lines ): string {
		return md5( (string) preg_replace( '/\W+/u', '', mb_strtolower( implode( ' ', array_column( $lines, 'text' ) ) ) ) );
	}
}
