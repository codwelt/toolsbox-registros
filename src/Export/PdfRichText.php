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
	 * Convierte el HTML en líneas con tramos de formato.
	 *
	 * @param string $html Contenido HTML.
	 * @return array<int,array{runs:array<int,array{text:string,bold:bool,italic:bool,underline:bool,color:string}>,bullet:string,hard_break:bool,paragraph_end:bool}>
	 */
	public static function rich_lines( string $html ): array {
		if ( '' === trim( wp_strip_all_tags( $html ) ) ) {
			return array();
		}
		if ( ! preg_match( '/<[^>]+>/', $html ) ) {
			return array_map(
				static fn ( array $line ): array => array(
					'runs'          => array(
						array(
							'text'      => $line['text'],
							'bold'      => $line['bold'],
							'italic'    => false,
							'underline' => false,
							'color'     => '',
						),
					),
					'bullet'        => $line['bullet'],
					'hard_break'    => true,
					'paragraph_end' => true,
					'level'         => '' !== $line['bullet'] ? 1 : 0,
				),
				self::lines( $html )
			);
		}
		if ( ! class_exists( 'DOMDocument' ) ) {
			return array();
		}
		// El editor de WordPress guarda sin <p> (los añade wpautop al mostrar): se aplica
		// igual aquí para que una negrita suelta no deje el bloque sin texto.
		if ( ! preg_match( '/<(p|div|ul|ol|li|h[1-6]|blockquote|table)\b/i', $html ) && function_exists( 'wpautop' ) ) {
			$html = wpautop( $html );
		}
		$document = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$loaded   = $document->loadHTML( '<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( ! $loaded || ! $document->documentElement ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			return array();
		}
		$root  = $document->documentElement; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$lines = array();
		self::collect_blocks(
			$root,
			$lines,
			array(
				'bold'      => false,
				'italic'    => false,
				'underline' => false,
				'color'     => '',
			),
			''
		);
		return array_values( array_filter( $lines, static fn ( array $line ): bool => array() !== $line['runs'] ) );
	}

	/**
	 * Recorre bloques, conservando listas, párrafos y saltos explícitos.
	 *
	 * @param \DOMNode            $node   Nodo.
	 * @param array<int,array>    $lines  Líneas.
	 * @param array<string,mixed> $style  Estilo heredado.
	 * @param string              $bullet Viñeta.
	 * @param int                 $level  Nivel de lista (0 = párrafo normal).
	 * @return void
	 */
	private static function collect_blocks( \DOMNode $node, array &$lines, array $style, string $bullet, int $level = 0 ): void {
		$inline = array( '#text', 'a', 'b', 'strong', 'i', 'em', 'u', 'span', 'br', 'small', 'sup', 'sub', 'code', 'mark', 'font', 's', 'del', 'ins', 'abbr' );
		$loose  = array();
		// Texto e inline sueltos entre bloques forman su propio párrafo.
		$flush = static function () use ( &$loose, &$lines, $node, $style, $bullet, $level ): void {
			$text = '';
			foreach ( $loose as $item ) {
				$text .= (string) $item->textContent; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			}
			if ( '' !== trim( $text ) && $node->ownerDocument instanceof \DOMDocument ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				$paragraph = $node->ownerDocument->createElement( 'p' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				foreach ( $loose as $item ) {
					$paragraph->appendChild( $item->cloneNode( true ) );
				}
				self::collect_block( $paragraph, $lines, $style, $bullet, $level );
			}
			$loose = array();
		};
		foreach ( $node->childNodes as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$name = strtolower( $child->nodeName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			if ( in_array( $name, $inline, true ) ) {
				$loose[] = $child;
				continue;
			}
			$flush();
			if ( in_array( $name, array( 'ul', 'ol' ), true ) ) {
				self::collect_list( $child, $lines, $style, $level + 1 );
			} elseif ( in_array( $name, array( 'p', 'div', 'li', 'td', 'th', 'blockquote', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ), true ) ) {
				self::collect_block( $child, $lines, $style, $bullet, $level );
			} else {
				self::collect_blocks( $child, $lines, $style, $bullet, $level );
			}
		}
		$flush();
	}

	/**
	 * Recorre los elementos de una lista con su marcador y su nivel.
	 *
	 * @param \DOMNode            $items_node Elemento ul u ol.
	 * @param array<int,array>    $lines Líneas.
	 * @param array<string,mixed> $style Estilo heredado.
	 * @param int                 $level Nivel de la lista (1 = primera).
	 * @return void
	 */
	private static function collect_list( \DOMNode $items_node, array &$lines, array $style, int $level ): void {
		$ordered = 'ol' === strtolower( $items_node->nodeName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$type    = $ordered && $items_node instanceof \DOMElement ? (string) $items_node->getAttribute( 'type' ) : '';
		$number  = 0;
		foreach ( $items_node->childNodes as $item ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			if ( 'li' !== strtolower( $item->nodeName ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				continue;
			}
			++$number;
			self::collect_block( $item, $lines, $style, $ordered ? self::marker( $type, $number ) : '•', $level );
		}
	}

	/**
	 * Marcador de una lista numerada según su tipo (1, a, A, i, I).
	 *
	 * @param string $type   Atributo type del ol.
	 * @param int    $number Posición, desde 1.
	 * @return string
	 */
	public static function marker( string $type, int $number ): string {
		if ( 'a' === $type || 'A' === $type ) {
			$letters = '';
			for ( $n = $number; $n > 0; $n = intdiv( $n - 1, 26 ) ) {
				$letters = chr( 97 + ( $n - 1 ) % 26 ) . $letters;
			}
			return ( 'A' === $type ? strtoupper( $letters ) : $letters ) . '.';
		}
		if ( 'i' === $type || 'I' === $type ) {
			$roman  = '';
			$values = array(
				'm'  => 1000,
				'cm' => 900,
				'd'  => 500,
				'cd' => 400,
				'c'  => 100,
				'xc' => 90,
				'l'  => 50,
				'xl' => 40,
				'x'  => 10,
				'ix' => 9,
				'v'  => 5,
				'iv' => 4,
				'i'  => 1,
			);
			$rest   = $number;
			foreach ( $values as $symbol => $value ) {
				while ( $rest >= $value ) {
					$roman .= $symbol;
					$rest  -= $value;
				}
			}
			return ( 'I' === $type ? strtoupper( $roman ) : $roman ) . '.';
		}
		return $number . '.';
	}

	/**
	 * Extrae los tramos de un bloque y los divide en líneas por `<br>`.
	 *
	 * @param \DOMNode            $block  Bloque.
	 * @param array<int,array>    $lines  Líneas.
	 * @param array<string,mixed> $style  Estilo heredado.
	 * @param string              $bullet Viñeta.
	 * @param int                 $level  Nivel de lista (0 = párrafo normal).
	 * @return void
	 */
	private static function collect_block( \DOMNode $block, array &$lines, array $style, string $bullet, int $level = 0 ): void {
		$name        = strtolower( $block->nodeName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$block_style = $style;
		if ( str_starts_with( $name, 'h' ) ) {
			$block_style['bold'] = true;
		}
		$current = array();
		self::collect_runs( $block, $current, $block_style );
		$parts = array(
			array(
				'runs'       => array(),
				'hard_break' => false,
			),
		);
		foreach ( $current as $run ) {
			if ( ! empty( $run['_break'] ) ) {
				$parts[ count( $parts ) - 1 ]['hard_break'] = true;
				$parts[]                                    = array(
					'runs'       => array(),
					'hard_break' => false,
				);
				continue;
			}
			$parts[ count( $parts ) - 1 ]['runs'][] = $run;
		}
		$parts = array_values( array_filter( $parts, static fn ( array $part ): bool => array() !== $part['runs'] ) );
		foreach ( $parts as $index => $part ) {
			$part['runs'][0]['text']       = ltrim( (string) $part['runs'][0]['text'] );
			$last                          = count( $part['runs'] ) - 1;
			$part['runs'][ $last ]['text'] = rtrim( (string) $part['runs'][ $last ]['text'] );
			$part['runs']                  = array_values( array_filter( $part['runs'], static fn ( array $run ): bool => '' !== $run['text'] ) );
			if ( array() !== $part['runs'] ) {
				$lines[] = array(
					'runs'          => $part['runs'],
					'bullet'        => 0 === $index ? $bullet : '',
					'hard_break'    => (bool) $part['hard_break'],
					'paragraph_end' => count( $parts ) - 1 === $index,
					'level'         => $level,
				);
			}
		}
		// Solo las sublistas: el texto del bloque (también el de sus <p>) ya se recogió arriba.
		foreach ( $block->childNodes as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			if ( in_array( strtolower( $child->nodeName ), array( 'ul', 'ol' ), true ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				self::collect_list( $child, $lines, $style, $level + 1 );
			}
		}
	}

	/**
	 * Recoge texto y estilo inline de un bloque.
	 *
	 * @param \DOMNode            $node  Nodo.
	 * @param array<int,array>    $runs  Tramos.
	 * @param array<string,mixed> $style Estilo heredado.
	 * @return void
	 */
	private static function collect_runs( \DOMNode $node, array &$runs, array $style ): void {
		foreach ( $node->childNodes as $child ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$name = strtolower( $child->nodeName ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			if ( '#text' === $name ) {
				$text = preg_replace( '/\s+/u', ' ', (string) $child->nodeValue ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
				if ( '' !== trim( (string) $text ) || array() !== $runs ) {
					$runs[] = array(
						'text'      => (string) $text,
						'bold'      => $style['bold'],
						'italic'    => $style['italic'],
						'underline' => $style['underline'],
						'color'     => $style['color'],
					);
				}
				continue;
			}
			if ( 'br' === $name ) {
				$runs[] = array( '_break' => true );
				continue;
			}
			if ( in_array( $name, array( 'ul', 'ol' ), true ) ) {
				continue;
			}
			$next              = $style;
			$next['bold']      = $style['bold'] || in_array( $name, array( 'b', 'strong' ), true );
			$next['italic']    = $style['italic'] || in_array( $name, array( 'i', 'em' ), true );
			$next['underline'] = $style['underline'] || 'a' === $name || 'u' === $name;
			if ( 'span' === $name && $child instanceof \DOMElement ) {
				$css               = strtolower( (string) $child->getAttribute( 'style' ) );
				$next['bold']      = $next['bold'] || (bool) preg_match( '/font-weight\s*:\s*(bold|[7-9]00)/', $css );
				$next['italic']    = $next['italic'] || (bool) preg_match( '/font-style\s*:\s*italic/', $css );
				$next['underline'] = $next['underline'] || (bool) preg_match( '/text-decoration\s*:\s*underline/', $css );
				if ( preg_match( '/(?<![\w-])color\s*:\s*(#[0-9a-f]{6})/', $css, $match ) ) {
					$next['color'] = strtolower( $match[1] );
				} elseif ( preg_match( '/(?<![\w-])color\s*:\s*rgb\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)\s*\)/', $css, $match ) ) {
					$next['color'] = sprintf( '#%02x%02x%02x', min( 255, (int) $match[1] ), min( 255, (int) $match[2] ), min( 255, (int) $match[3] ) );
				}
			}
			self::collect_runs( $child, $runs, $next );
			// Un bloque dentro de otro (p. ej. <p> dentro de <li>) empieza y termina renglón.
			if ( in_array( $name, array( 'p', 'div', 'blockquote', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6' ), true ) ) {
				$runs[] = array( '_break' => true );
			}
		}
	}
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
		// En HTML los saltos y tabulaciones del código fuente no son cortes de
		// línea. Conservamos únicamente los que produce un <br>.
		$is_html = (bool) preg_match( '/<[^>]+>/', $html );
		if ( $is_html ) {
			$html = preg_replace( '/<br\s*\/?>/i', "\x1E", $html );
			$html = (string) preg_replace( '/\s+/u', ' ', (string) $html );
			$html = str_replace( "\x1E", "\n", $html );
		} else {
			$html = preg_replace( '/<br\s*\/?>/i', "\n", $html );
		}
		$html           = preg_replace_callback(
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
		$lines          = array();
		$pending_bullet = '';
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
				if ( 'li' !== $tag && preg_match( '/^[-•*▪·o]\s*$/u', $text, $marker ) ) {
					$pending_bullet = $marker[0];
					continue;
				}
				if ( 'li' !== $tag && preg_match( '/^[-•*▪·o]\s+(.+)$/u', $text, $item ) ) {
					$text    = $item[1];
					$lines[] = array(
						'text'   => $text,
						'bold'   => $bold,
						'bullet' => '•',
					);
					continue;
				}
				if ( '' !== $pending_bullet ) {
					$bullet         = '•';
					$pending_bullet = '';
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
		$text = array();
		foreach ( $lines as $line ) {
			if ( isset( $line['text'] ) ) {
				$text[] = (string) $line['text'];
				continue;
			}
			foreach ( $line['runs'] ?? array() as $run ) {
				$text[] = (string) ( $run['text'] ?? '' );
			}
		}
		return md5( (string) preg_replace( '/\W+/u', '', mb_strtolower( implode( ' ', $text ) ) ) );
	}
}
