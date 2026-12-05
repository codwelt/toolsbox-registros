<?php
/**
 * Lector mínimo de fuentes TrueType para incrustarlas en el PDF.
 *
 * @package ToolsBoxRegistros
 */

declare(strict_types=1);
namespace Codwelt\ToolsBoxRegistros\Export;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Extrae nombre, métricas y el mapa carácter → glifo de un archivo .ttf.
 *
 * Solo acepta contornos TrueType (tabla glyf), que el PDF incrusta como
 * CIDFontType2, y rechaza las fuentes cuya licencia prohíbe incrustarlas.
 */
final class TrueTypeFont {
	/** Tamaño máximo aceptado del archivo de fuente. */
	public const MAX_BYTES = 26214400;

	/**
	 * Analiza el archivo y devuelve lo que necesita PdfDocument.
	 *
	 * @param string $bytes Contenido del archivo .ttf.
	 * @return array{name:string,bytes:string,bbox:array<int,int>,ascent:int,descent:int,cap_height:int,italic_angle:float,flags:int,chars:array<int,array{0:int,1:int}>}
	 * @throws \InvalidArgumentException Si no es una fuente TrueType utilizable.
	 */
	public static function parse( string $bytes ): array {
		if ( strlen( $bytes ) < 12 || strlen( $bytes ) > self::MAX_BYTES ) {
			throw new \InvalidArgumentException( esc_html__( 'El archivo de fuente está vacío o es demasiado grande (máximo 25 MB).', 'toolsbox-registros' ) );
		}
		$version = substr( $bytes, 0, 4 );
		if ( 'OTTO' === $version ) {
			throw new \InvalidArgumentException( esc_html__( 'Esta fuente OpenType usa contornos CFF y no se puede incrustar. Usa la versión .ttf de la fuente.', 'toolsbox-registros' ) );
		}
		if ( "\x00\x01\x00\x00" !== $version && 'true' !== $version ) {
			throw new \InvalidArgumentException( esc_html__( 'El archivo no es una fuente TrueType (.ttf).', 'toolsbox-registros' ) );
		}
		$tables = array();
		$count  = self::u16( $bytes, 4 );
		for ( $index = 0; $index < $count; $index++ ) {
			$record = 12 + 16 * $index;
			$offset = self::u32( $bytes, $record + 8 );
			$length = self::u32( $bytes, $record + 12 );
			if ( $offset + $length > strlen( $bytes ) ) {
				throw new \InvalidArgumentException( esc_html__( 'El archivo de fuente está dañado.', 'toolsbox-registros' ) );
			}
			$tables[ substr( $bytes, $record, 4 ) ] = array( $offset, $length );
		}
		foreach ( array( 'head', 'hhea', 'maxp', 'hmtx', 'cmap', 'glyf', 'loca' ) as $required ) {
			if ( ! isset( $tables[ $required ] ) ) {
				throw new \InvalidArgumentException( esc_html__( 'A la fuente le faltan datos necesarios para el PDF. Usa una fuente .ttf completa.', 'toolsbox-registros' ) );
			}
		}
		if ( isset( $tables['OS/2'] ) ) {
			$type = self::u16( $bytes, $tables['OS/2'][0] + 8 );
			// Bit 1: licencia restringida; bit 9: solo mapas de bits.
			if ( ( $type & 0x0002 ) || ( $type & 0x0200 ) ) {
				throw new \InvalidArgumentException( esc_html__( 'La licencia de esta fuente no permite incrustarla en documentos.', 'toolsbox-registros' ) );
			}
		}
		$head  = $tables['head'][0];
		$units = self::u16( $bytes, $head + 18 );
		if ( $units < 16 ) {
			throw new \InvalidArgumentException( esc_html__( 'El archivo de fuente está dañado.', 'toolsbox-registros' ) );
		}
		$scale   = static fn ( int $value ): int => (int) round( $value * 1000 / $units );
		$bbox    = array_map( $scale, array( self::i16( $bytes, $head + 36 ), self::i16( $bytes, $head + 38 ), self::i16( $bytes, $head + 40 ), self::i16( $bytes, $head + 42 ) ) );
		$hhea    = $tables['hhea'][0];
		$ascent  = $scale( self::i16( $bytes, $hhea + 4 ) );
		$descent = $scale( self::i16( $bytes, $hhea + 6 ) );
		$metrics = self::u16( $bytes, $hhea + 34 );
		$glyphs  = self::u16( $bytes, $tables['maxp'][0] + 4 );
		if ( 0 === $metrics || $tables['hmtx'][1] < 4 * $metrics ) {
			throw new \InvalidArgumentException( esc_html__( 'El archivo de fuente está dañado.', 'toolsbox-registros' ) );
		}
		$advances = array();
		for ( $gid = 0; $gid < $metrics; $gid++ ) {
			$advances[ $gid ] = $scale( self::u16( $bytes, $tables['hmtx'][0] + 4 * $gid ) );
		}
		$last       = $advances[ $metrics - 1 ];
		$cap_height = (int) round( $ascent * 0.7 );
		if ( isset( $tables['OS/2'] ) && $tables['OS/2'][1] >= 90 && self::u16( $bytes, $tables['OS/2'][0] ) >= 2 ) {
			$cap_height = $scale( self::i16( $bytes, $tables['OS/2'][0] + 88 ) );
		}
		$italic = 0.0;
		$fixed  = false;
		if ( isset( $tables['post'] ) && $tables['post'][1] >= 16 ) {
			$italic = self::i16( $bytes, $tables['post'][0] + 4 ) + self::u16( $bytes, $tables['post'][0] + 6 ) / 65536;
			$fixed  = 0 !== self::u32( $bytes, $tables['post'][0] + 12 );
		}
		$chars = array();
		foreach ( self::cmap( $bytes, $tables['cmap'][0], $tables['cmap'][1] ) as $codepoint => $gid ) {
			if ( $gid > 0 && $gid < $glyphs ) {
				$chars[ $codepoint ] = array( $gid, $advances[ $gid ] ?? $last );
			}
		}
		if ( ! isset( $chars[ ord( 'A' ) ] ) ) {
			throw new \InvalidArgumentException( esc_html__( 'La fuente no incluye letras latinas y no se puede usar en el PDF.', 'toolsbox-registros' ) );
		}
		return array(
			'name'         => self::name( $bytes, $tables['name'] ?? null ),
			'bytes'        => $bytes,
			'bbox'         => $bbox,
			'ascent'       => $ascent,
			'descent'      => $descent,
			'cap_height'   => $cap_height,
			'italic_angle' => round( $italic, 2 ),
			'flags'        => 32 | ( $fixed ? 1 : 0 ) | ( 0.0 !== $italic ? 64 : 0 ),
			'chars'        => $chars,
		);
	}

	/**
	 * Reduce la fuente a los glifos usados, conservando sus números.
	 *
	 * Los glifos no usados quedan vacíos en glyf/loca y se omiten las tablas que
	 * el PDF no necesita (nombres, OpenType, kerning...). Así una fuente china,
	 * japonesa o coreana de varios MB ocupa unos pocos KB en cada PDF.
	 *
	 * @param string         $bytes  Fuente TrueType completa.
	 * @param array<int,int> $glyphs Glifos usados.
	 * @return string Fuente reducida; la original si no se puede reducir.
	 */
	public static function subset( string $bytes, array $glyphs ): string {
		$tables = array();
		$count  = self::u16( $bytes, 4 );
		for ( $index = 0; $index < $count; $index++ ) {
			$record                                 = 12 + 16 * $index;
			$tables[ substr( $bytes, $record, 4 ) ] = array( self::u32( $bytes, $record + 8 ), self::u32( $bytes, $record + 12 ) );
		}
		foreach ( array( 'head', 'loca', 'glyf', 'maxp', 'hhea', 'hmtx' ) as $required ) {
			if ( ! isset( $tables[ $required ] ) ) {
				return $bytes;
			}
		}
		$total = self::u16( $bytes, $tables['maxp'][0] + 4 );
		$long  = 1 === self::i16( $bytes, $tables['head'][0] + 50 );
		$loca  = $tables['loca'][0];
		$glyf  = $tables['glyf'][0];
		$range = static function ( int $gid ) use ( $bytes, $long, $loca ): array {
			$start = $long ? self::u32( $bytes, $loca + 4 * $gid ) : 2 * self::u16( $bytes, $loca + 2 * $gid );
			$end   = $long ? self::u32( $bytes, $loca + 4 * $gid + 4 ) : 2 * self::u16( $bytes, $loca + 2 * $gid + 2 );
			return array( $start, max( 0, $end - $start ) );
		};
		// Los glifos compuestos (p. ej. letras con tilde) necesitan sus componentes.
		$keep    = array( 0 => true );
		$pending = array_values( array_filter( $glyphs, static fn ( int $gid ): bool => $gid > 0 && $gid < $total ) );
		while ( array() !== $pending ) {
			$gid = array_pop( $pending );
			if ( isset( $keep[ $gid ] ) ) {
				continue;
			}
			$keep[ $gid ]           = true;
			list( $start, $length ) = $range( $gid );
			if ( $length < 10 || self::i16( $bytes, $glyf + $start ) >= 0 ) {
				continue;
			}
			$offset = $glyf + $start + 10;
			do {
				$flags     = self::u16( $bytes, $offset );
				$component = self::u16( $bytes, $offset + 2 );
				if ( $component < $total && ! isset( $keep[ $component ] ) ) {
					$pending[] = $component;
				}
				$offset += 4 + ( $flags & 0x0001 ? 4 : 2 ) + ( $flags & 0x0008 ? 2 : ( $flags & 0x0040 ? 4 : ( $flags & 0x0080 ? 8 : 0 ) ) );
			} while ( ( $flags & 0x0020 ) && $offset < $glyf + $start + $length );
		}
		$new_glyf = '';
		$new_loca = '';
		for ( $gid = 0; $gid < $total; $gid++ ) {
			$new_loca .= pack( 'N', strlen( $new_glyf ) );
			if ( isset( $keep[ $gid ] ) ) {
				list( $start, $length ) = $range( $gid );
				$new_glyf              .= substr( $bytes, $glyf + $start, $length );
				$new_glyf              .= str_repeat( "\0", ( 4 - strlen( $new_glyf ) % 4 ) % 4 );
			}
		}
		$new_loca .= pack( 'N', strlen( $new_glyf ) );
		$head      = substr( $bytes, $tables['head'][0], $tables['head'][1] );
		$head      = substr_replace( $head, "\0\0\0\0", 8, 4 );
		$head      = substr_replace( $head, pack( 'n', 1 ), 50, 2 );
		$output    = array(
			'head' => $head,
			'hhea' => substr( $bytes, $tables['hhea'][0], $tables['hhea'][1] ),
			'maxp' => substr( $bytes, $tables['maxp'][0], $tables['maxp'][1] ),
			'hmtx' => substr( $bytes, $tables['hmtx'][0], $tables['hmtx'][1] ),
			'loca' => $new_loca,
			'glyf' => $new_glyf,
		);
		foreach ( array( 'cvt ', 'fpgm', 'prep' ) as $hinting ) {
			if ( isset( $tables[ $hinting ] ) ) {
				$output[ $hinting ] = substr( $bytes, $tables[ $hinting ][0], $tables[ $hinting ][1] );
			}
		}
		ksort( $output, SORT_STRING );
		$number    = count( $output );
		$power     = 2 ** (int) floor( log( $number, 2 ) );
		$font      = pack( 'Nnnnn', 0x00010000, $number, 16 * $power, (int) log( $power, 2 ), 16 * $number - 16 * $power );
		$offset    = 12 + 16 * $number;
		$data      = '';
		$directory = '';
		$head_at   = 0;
		foreach ( $output as $tag => $table ) {
			$padded = $table . str_repeat( "\0", ( 4 - strlen( $table ) % 4 ) % 4 );
			if ( 'head' === $tag ) {
				$head_at = $offset + strlen( $data );
			}
			$directory .= $tag . pack( 'NNN', self::checksum( $padded ), $offset + strlen( $data ), strlen( $table ) );
			$data      .= $padded;
		}
		$font .= $directory . $data;
		// Ajuste global de la suma de comprobación en head.
		return substr_replace( $font, pack( 'N', ( 0xB1B0AFBA - self::checksum( $font ) ) & 0xFFFFFFFF ), $head_at + 8, 4 );
	}

	/**
	 * Suma de comprobación TrueType de un bloque alineado a 4 bytes.
	 *
	 * @param string $data Datos.
	 * @return int
	 */
	private static function checksum( string $data ): int {
		$sum = 0;
		foreach ( unpack( 'N*', $data . str_repeat( "\0", ( 4 - strlen( $data ) % 4 ) % 4 ) ) as $word ) {
			$sum = ( $sum + $word ) & 0xFFFFFFFF;
		}
		return $sum;
	}

	/**
	 * Mapa carácter → glifo, desde la mejor subtabla Unicode disponible.
	 *
	 * @param string $bytes Archivo.
	 * @param int    $start Inicio de la tabla cmap.
	 * @param int    $length Longitud de la tabla.
	 * @return array<int,int>
	 * @throws \InvalidArgumentException Si no hay una subtabla Unicode.
	 */
	private static function cmap( string $bytes, int $start, int $length ): array {
		$best  = null;
		$rank  = 0;
		$count = self::u16( $bytes, $start + 2 );
		for ( $index = 0; $index < $count; $index++ ) {
			$record   = $start + 4 + 8 * $index;
			$platform = self::u16( $bytes, $record );
			$encoding = self::u16( $bytes, $record + 2 );
			$offset   = $start + self::u32( $bytes, $record + 4 );
			if ( $offset + 4 > $start + $length ) {
				continue;
			}
			$format = self::u16( $bytes, $offset );
			$score  = 0;
			if ( 12 === $format && ( ( 3 === $platform && 10 === $encoding ) || 0 === $platform ) ) {
				$score = 3;
			} elseif ( 4 === $format && ( ( 3 === $platform && in_array( $encoding, array( 0, 1 ), true ) ) || 0 === $platform ) ) {
				$score = 3 === $platform && 0 === $encoding ? 1 : 2;
			}
			if ( $score > $rank ) {
				$rank = $score;
				$best = array( $offset, $format, 3 === $platform && 0 === $encoding );
			}
		}
		if ( null === $best ) {
			throw new \InvalidArgumentException( esc_html__( 'La fuente no tiene un mapa de caracteres Unicode.', 'toolsbox-registros' ) );
		}
		list( $offset, $format, $symbol ) = $best;
		$map                              = array();
		if ( 12 === $format ) {
			$groups = min( self::u32( $bytes, $offset + 12 ), 100000 );
			for ( $group = 0; $group < $groups; $group++ ) {
				$record = $offset + 16 + 12 * $group;
				$first  = self::u32( $bytes, $record );
				$end    = min( self::u32( $bytes, $record + 4 ), 0x10FFFF, $first + 70000 );
				$glyph  = self::u32( $bytes, $record + 8 );
				for ( $code = $first; $code <= $end; $code++ ) {
					$map[ $code ] = $glyph + $code - $first;
				}
			}
			return $map;
		}
		$segments = intdiv( self::u16( $bytes, $offset + 6 ), 2 );
		$ends     = $offset + 14;
		$starts   = $ends + 2 * $segments + 2;
		$deltas   = $starts + 2 * $segments;
		$ranges   = $deltas + 2 * $segments;
		for ( $segment = 0; $segment < $segments; $segment++ ) {
			$end   = self::u16( $bytes, $ends + 2 * $segment );
			$first = self::u16( $bytes, $starts + 2 * $segment );
			$delta = self::i16( $bytes, $deltas + 2 * $segment );
			$range = self::u16( $bytes, $ranges + 2 * $segment );
			for ( $code = $first; $code <= $end && 0xFFFF !== $code; $code++ ) {
				if ( 0 === $range ) {
					$glyph = ( $code + $delta ) & 0xFFFF;
				} else {
					$position = $ranges + 2 * $segment + $range + 2 * ( $code - $first );
					$glyph    = $position + 2 <= strlen( $bytes ) ? self::u16( $bytes, $position ) : 0;
					$glyph    = 0 === $glyph ? 0 : ( $glyph + $delta ) & 0xFFFF;
				}
				// Las fuentes de símbolos de Windows ubican sus letras en U+F0xx.
				$map[ $symbol && $code >= 0xF000 && $code <= 0xF0FF ? $code - 0xF000 : $code ] = $glyph;
			}
		}
		return $map;
	}

	/**
	 * Nombre PostScript de la fuente, limitado a caracteres seguros para el PDF.
	 *
	 * @param string                  $bytes Archivo.
	 * @param array{0:int,1:int}|null $table Tabla name.
	 * @return string
	 */
	private static function name( string $bytes, ?array $table ): string {
		$found = '';
		if ( null !== $table ) {
			$start   = $table[0];
			$count   = self::u16( $bytes, $start + 2 );
			$storage = $start + self::u16( $bytes, $start + 4 );
			for ( $index = 0; $index < $count && '' === $found; $index++ ) {
				$record = $start + 6 + 12 * $index;
				if ( 6 !== self::u16( $bytes, $record + 6 ) ) {
					continue;
				}
				$raw   = substr( $bytes, $storage + self::u16( $bytes, $record + 10 ), self::u16( $bytes, $record + 8 ) );
				$found = 3 === self::u16( $bytes, $record ) || 0 === self::u16( $bytes, $record ) ? (string) mb_convert_encoding( $raw, 'UTF-8', 'UTF-16BE' ) : $raw;
			}
		}
		$found = substr( (string) preg_replace( '/[^A-Za-z0-9-]/', '', $found ), 0, 60 );
		return '' === $found ? 'CustomFont' : $found;
	}

	/**
	 * Entero sin signo de 16 bits.
	 *
	 * @param string $bytes Datos.
	 * @param int    $offset Posición.
	 * @return int
	 */
	private static function u16( string $bytes, int $offset ): int {
		return $offset + 2 <= strlen( $bytes ) ? ( ord( $bytes[ $offset ] ) << 8 ) | ord( $bytes[ $offset + 1 ] ) : 0;
	}

	/**
	 * Entero con signo de 16 bits.
	 *
	 * @param string $bytes Datos.
	 * @param int    $offset Posición.
	 * @return int
	 */
	private static function i16( string $bytes, int $offset ): int {
		$value = self::u16( $bytes, $offset );
		return $value >= 0x8000 ? $value - 0x10000 : $value;
	}

	/**
	 * Entero sin signo de 32 bits.
	 *
	 * @param string $bytes Datos.
	 * @param int    $offset Posición.
	 * @return int
	 */
	private static function u32( string $bytes, int $offset ): int {
		return ( self::u16( $bytes, $offset ) << 16 ) | self::u16( $bytes, $offset + 2 );
	}
}
