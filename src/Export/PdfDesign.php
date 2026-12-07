<?php
/**
 * Diseño configurable del PDF de inscripción.
 *
 * @package ToolsBoxRegistros
 */

declare(strict_types=1);
namespace Codwelt\ToolsBoxRegistros\Export;

use Codwelt\ToolsBoxRegistros\Services\Photo;
if ( ! defined( 'ABSPATH' ) ) {
	exit; }
/** Valida los ajustes de diseño y prepara colores y logo para el PDF. */
final class PdfDesign {
	public const TEMPLATES = array( 'receipt', 'enrollment' );
	/** Tamaños del título; 0 es automático. */
	public const TITLE_SIZES = array( 0, 10, 12, 14, 16, 18, 20, 22, 24, 26, 28, 32, 36, 40 );
	/** Orden de bloques del formato por secciones. */
	public const BLOCK_ORDER = array( 'fields', 'office', 'intro', 'logistics', 'conditions', 'terms', 'consent', 'closing', 'signatures' );
	/**
	 * Valores por defecto, compatibles con formularios anteriores.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'template'           => 'receipt',
			'page_format'        => 'letter',
			'page_size'          => 'letter',
			'page_height'        => 792,
			'background_fit'     => 'page',
			'block_order'        => array( 'fields', 'logistics', 'conditions', 'intro', 'terms', 'office', 'consent', 'closing', 'signatures' ),
			'page_numbers'       => true,
			'intro_title'        => __( 'Información', 'toolsbox-registros' ),
			'top_margin'         => 58,
			'bottom_margin'      => 16,
			'field_padding'      => 22,
			'text_alignment'     => 'left',
			'title_alignment'    => 'left',
			'page_background'    => 'none',
			'page_background_id' => 0,
			'primary_color'      => '#123b5c',
			'accent_color'       => '#b3121f',
			'logo_id'            => 0,
			'title'              => '',
			'title_font_id'      => 0,
			'fallback_font_id'   => 0,
			'body_font_id'       => 0,
			'section_font_id'    => 0,
			'title_size'         => 0,
			'title_color'        => '',
			'title_bold'         => true,
			'title_uppercase'    => true,
			'header_field'       => '',
			'header_map'         => '',
			'header_font_id'     => 0,
			'header_size'        => 0,
			'header_color'       => '#ffffff',
			'header_alignment'   => 'left',
			'header_top'         => 40,
			'header_margin'      => 40,
			'header_uppercase'   => true,
			'header_bold'        => false,
			'header_all_pages'   => false,
			'subtitle'           => '',
			'show_form_title'    => true,
			'subtitle_font_id'   => 0,
			'subtitle_size'      => 0,
			'subtitle_color'     => '',
			'subtitle_bold'      => false,
			'subtitle_uppercase' => true,
			'highlight_color'    => '',
			'intro'              => '',
			'terms'              => '',
			'office_fields'      => '',
			'signatures'         => __( "Nombre(s) y apellidos del estudiante\nNombre(s) y apellidos del acudiente", 'toolsbox-registros' ),
			'footer'             => '',
			'closing_text'       => '',
			'office_style'       => 'box',
			'office_title'       => __( 'Espacio de uso exclusivo de la institución', 'toolsbox-registros' ),
			'office_label_size'  => 0,
			'signature_style'    => 'box',
			'show_options'       => true,
			'photo_box'          => true,
			'watermark'          => false,
			'style'              => PdfStyle::defaults(),
		);
	}
	/**
	 * Normaliza el diseño guardado sin aceptar tipos inesperados.
	 *
	 * @param mixed $raw Diseño recibido.
	 * @return array<string,mixed>
	 * @throws \InvalidArgumentException Si el diseño no es válido.
	 */
	public static function normalize( mixed $raw ): array {
		if ( ! is_array( $raw ) ) {
			throw new \InvalidArgumentException( esc_html__( 'El diseño del PDF no es válido.', 'toolsbox-registros' ) );
		}
		$result = array();
		foreach ( self::defaults() as $name => $default ) {
			$value = $raw[ $name ] ?? $default;
			if ( 'style' === $name ) {
				$result[ $name ] = PdfStyle::normalize( $value );
				continue;
			}
			if ( 'block_order' === $name ) {
				if ( ! is_array( $value ) || array_values( $value ) !== $value || array_diff( $value, self::BLOCK_ORDER ) || count( array_unique( $value ) ) !== count( $value ) ) {
					throw new \InvalidArgumentException( esc_html__( 'El orden de las partes del PDF no es válido.', 'toolsbox-registros' ) );
				}
				$default_order   = $default;
				$result[ $name ] = array_values( array_merge( $value, array_diff( $default_order, $value ) ) );
				continue;
			}
			if ( is_bool( $default ) ) {
				if ( ! is_bool( $value ) ) {
					throw new \InvalidArgumentException( esc_html__( 'Las opciones del diseño del PDF deben ser booleanas.', 'toolsbox-registros' ) );
				}
			} elseif ( is_int( $default ) ) {
				if ( ! is_int( $value ) || $value < 0 ) {
					throw new \InvalidArgumentException( esc_html__( 'Un tamaño, una posición o una fuente del PDF no es válido.', 'toolsbox-registros' ) );
				}
				if ( 'page_height' === $name && ( $value < 792 || $value > 2000 ) ) {
					throw new \InvalidArgumentException( esc_html__( 'El alto personalizado de la página debe estar entre 792 y 2000 pt.', 'toolsbox-registros' ) );
				}
				if ( in_array( $name, array( 'title_size', 'header_size', 'subtitle_size' ), true ) && ! in_array( $value, self::TITLE_SIZES, true ) ) {
					throw new \InvalidArgumentException( esc_html__( 'El tamaño del título del PDF no es válido.', 'toolsbox-registros' ) );
				}
				if ( ( 'header_top' === $name && $value > 400 ) || ( 'header_margin' === $name && $value > 200 ) ) {
					throw new \InvalidArgumentException( esc_html__( 'La posición del nombre del curso en el encabezado no es válida.', 'toolsbox-registros' ) );
				}
			} elseif ( in_array( $name, array( 'title_color', 'subtitle_color', 'highlight_color' ), true ) ) {
				// Vacío: el título usa el color principal (blanco sobre la banda de color).
				if ( ! is_string( $value ) || ( '' !== $value && 7 !== strlen( (string) sanitize_hex_color( $value ) ) ) ) {
					throw new \InvalidArgumentException( esc_html__( 'El color del texto del PDF no es válido.', 'toolsbox-registros' ) );
				}
				$value = '' === $value ? '' : strtolower( (string) sanitize_hex_color( $value ) );
			} else {
				if ( ! is_string( $value ) ) {
					throw new \InvalidArgumentException( esc_html__( 'Los textos del diseño del PDF deben ser cadenas.', 'toolsbox-registros' ) );
				}
				$value = str_ends_with( $name, '_color' ) ? (string) sanitize_hex_color( $value ) : sanitize_textarea_field( $value );
				if ( ( str_ends_with( $name, '_color' ) && 7 !== strlen( $value ) ) || ( 'template' === $name && ! in_array( $value, self::TEMPLATES, true ) ) || ( 'page_format' === $name && ! in_array( $value, array( 'letter', 'japanese' ), true ) ) || ( 'page_size' === $name && ! in_array( $value, array( 'letter', 'legal', 'oficio', 'a4', 'custom' ), true ) ) || ( 'background_fit' === $name && ! in_array( $value, array( 'page', 'top' ), true ) ) || ( 'page_background' === $name && ! in_array( $value, array( 'none', 'codwelt', 'custom' ), true ) ) || ( 'text_alignment' === $name && ! in_array( $value, array( 'left', 'center', 'right' ), true ) ) || ( 'title_alignment' === $name && ! in_array( $value, array( 'left', 'center', 'right' ), true ) ) || ( 'header_alignment' === $name && ! in_array( $value, array( 'left', 'center', 'right' ), true ) ) || ( 'office_style' === $name && ! in_array( $value, array( 'box', 'lines' ), true ) ) || ( 'signature_style' === $name && ! in_array( $value, array( 'box', 'lines' ), true ) ) || ( 'header_field' === $name && ! preg_match( '/^[A-Za-z0-9_-]{0,64}$/', $value ) ) ) {
					throw new \InvalidArgumentException( esc_html__( 'La plantilla o un color del PDF no es válido.', 'toolsbox-registros' ) );
				}
			}
			$result[ $name ] = $value;
		}
		if ( 'custom' === $result['page_background'] && 0 === $result['page_background_id'] ) {
			throw new \InvalidArgumentException( esc_html__( 'Selecciona una imagen para el membrete personalizado.', 'toolsbox-registros' ) );
		}
		return $result;
	}
	/**
	 * Devuelve las dimensiones físicas de la página.
	 *
	 * @param array<string,mixed> $design Diseño normalizado.
	 * @return array{0:float,1:float}
	 */
	public static function page_dimensions( array $design ): array {
		$dimensions = array(
			'letter' => array( 612.0, 792.0 ),
			'legal'  => array( 612.0, 1008.0 ),
			'oficio' => array( 612.0, 936.0 ),
			'a4'     => array( 595.28, 841.89 ),
		);
		if ( 'custom' === ( $design['page_size'] ?? 'letter' ) ) {
			return array( 612.0, (float) $design['page_height'] );
		}
		return $dimensions[ $design['page_size'] ?? 'letter' ] ?? $dimensions['letter'];
	}
	/**
	 * Convierte #rrggbb al formato RGB interno del PDF.
	 *
	 * @param string $hex Color validado.
	 * @return string
	 */
	public static function rgb( string $hex ): string {
		return implode( ' ', array_map( static fn ( string $pair ): string => sprintf( '%.3F', hexdec( $pair ) / 255 ), str_split( substr( $hex, 1, 6 ), 2 ) ) );
	}
	/**
	 * Mezcla un color con blanco para fondos suaves.
	 *
	 * @param string $hex Color validado.
	 * @param float  $amount Proporción del color original.
	 * @return string
	 */
	public static function tint( string $hex, float $amount ): string {
		return implode( ' ', array_map( static fn ( string $pair ): string => sprintf( '%.3F', 1 - ( 1 - hexdec( $pair ) / 255 ) * $amount ), str_split( substr( $hex, 1, 6 ), 2 ) ) );
	}
	/**
	 * Convierte una imagen de la biblioteca de medios a JPEG embebible.
	 *
	 * @param int $id Adjunto.
	 * @return string JPEG o cadena vacía si no es una imagen utilizable.
	 */
	public static function logo( int $id ): string {
		$path = $id > 0 && wp_attachment_is_image( $id ) ? get_attached_file( $id ) : false;
		if ( ! is_string( $path ) || ! is_readable( $path ) || filesize( $path ) > Photo::MAX_BYTES ) {
			return ''; }
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Archivo local de la biblioteca de medios.
		$bytes = (string) file_get_contents( $path );
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Un adjunto dañado se omite.
		$info = @getimagesizefromstring( $bytes );
		if ( false === $info ) {
			return ''; }
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Imagen propia del sitio, nunca código ejecutable.
		$normalized = Photo::normalize( 'data:' . $info['mime'] . ';base64,' . base64_encode( $bytes ) );
		return is_wp_error( $normalized ) ? '' : Photo::jpeg( $normalized );
	}
	/**
	 * Carga la fuente del título desde la biblioteca de medios.
	 *
	 * @param int $id Adjunto con un archivo .ttf.
	 * @return array<string,mixed>|null Fuente analizada, o null para usar la incluida.
	 */
	public static function font( int $id ): ?array {
		$path = $id > 0 ? get_attached_file( $id ) : false;
		if ( ! is_string( $path ) || ! is_readable( $path ) || filesize( $path ) > TrueTypeFont::MAX_BYTES ) {
			return null;
		}
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Archivo local de la biblioteca de medios.
			return TrueTypeFont::parse( (string) file_get_contents( $path ) );
		} catch ( \InvalidArgumentException $exception ) {
			return null;
		}
	}

	/**
	 * Calcula dónde termina el membrete superior de un fondo de página.
	 *
	 * Busca, en el 40 % superior de la imagen, la última fila con trazos
	 * oscuros o saturados antes de un espacio en blanco; los tonos claros de una
	 * marca de agua no cuentan.
	 *
	 * @param string $jpeg        Fondo en JPEG.
	 * @param float  $page_height Alto de la página en puntos.
	 * @return float Borde inferior del membrete, en puntos desde arriba; 0 si no hay.
	 */
	public static function letterhead_bottom( string $jpeg, float $page_height ): float {
		if ( '' === $jpeg || ! function_exists( 'imagecreatefromstring' ) ) {
			return 0.0;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Un fondo dañado se ignora.
		$source = @imagecreatefromstring( $jpeg );
		if ( false === $source ) {
			return 0.0;
		}
		$image = imagescale( $source, 120 );
		imagedestroy( $source );
		if ( false === $image ) {
			return 0.0;
		}
		$width  = imagesx( $image );
		$height = imagesy( $image );
		$limit  = (int) floor( $height * 0.4 );
		$gap    = max( 2, (int) ceil( $height * 0.04 ) );
		$last   = -1;
		for ( $y = 0; $y < $limit; $y++ ) {
			$ink = false;
			for ( $x = 0; $x < $width && ! $ink; $x++ ) {
				$rgb = imagecolorat( $image, $x, $y );
				$ink = min( ( $rgb >> 16 ) & 255, ( $rgb >> 8 ) & 255, $rgb & 255 ) < 170;
			}
			if ( $ink ) {
				$last = $y;
			} elseif ( $last >= 0 && $y - $last >= $gap ) {
				break;
			}
		}
		imagedestroy( $image );
		return $last < 0 ? 0.0 : ( $last + 1 ) / $height * $page_height;
	}
	/**
	 * Obtiene el fondo de página incluido en el plugin.
	 *
	 * @param string $background Identificador del fondo.
	 * @param int    $attachment_id Adjunto de la biblioteca de medios.
	 * @return string JPEG o cadena vacía.
	 */
	public static function background( string $background, int $attachment_id = 0 ): string {
		if ( 'custom' === $background ) {
			$path = $attachment_id > 0 && wp_attachment_is_image( $attachment_id ) ? get_attached_file( $attachment_id ) : false;
			if ( ! is_string( $path ) || ! is_readable( $path ) || filesize( $path ) > 12582912 ) {
				return '';
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Archivo local de la biblioteca de medios.
			$bytes = (string) file_get_contents( $path );
			$info  = @getimagesizefromstring( $bytes );
			if ( false === $info || ! in_array( $info['mime'], array( 'image/jpeg', 'image/png', 'image/webp' ), true ) || $info[0] > 6000 || $info[1] > 6000 || $info[0] * $info[1] > 36000000 ) {
				return '';
			}
			if ( 'image/jpeg' === $info['mime'] ) {
				return $bytes;
			}
			if ( ! function_exists( 'imagecreatefromstring' ) || ! function_exists( 'imagejpeg' ) ) {
				return '';
			}
			$source = @imagecreatefromstring( $bytes );
			if ( false === $source ) {
				return '';
			}
			$target = imagecreatetruecolor( $info[0], $info[1] );
			imagefill( $target, 0, 0, imagecolorallocate( $target, 255, 255, 255 ) );
			imagecopy( $target, $source, 0, 0, 0, 0, $info[0], $info[1] );
			ob_start();
			$encoded = imagejpeg( $target, null, 88 );
			$jpeg    = (string) ob_get_clean();
			imagedestroy( $source );
			imagedestroy( $target );
			return $encoded && '' !== $jpeg ? $jpeg : '';
		}
		if ( 'codwelt' !== $background ) {
			return '';
		}
		$path = TBREG_PATH . 'assets/pdf/codwelt-membrete.jpg';
		if ( ! is_readable( $path ) ) {
			return '';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Recurso estático del plugin, ruta fija.
		$bytes = (string) file_get_contents( $path );
		return false === getimagesizefromstring( $bytes ) ? '' : $bytes;
	}
}
