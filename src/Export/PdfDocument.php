<?php
/**
 * PDF nativo con texto Unicode y fuente TrueType incluida.
 *
 * @package ToolsBoxRegistros
 */

declare(strict_types=1);
namespace Codwelt\ToolsBoxRegistros\Export;

if ( ! defined( 'ABSPATH' ) ) {
	exit; }
/** Compone páginas carta sin HTML, JavaScript ni recursos remotos. */
final class PdfDocument {
	/**
	 * Métricas Unicode.
	 *
	 * @var array<string,mixed>
	 */
	private array $metrics;
	/**
	 * Código PDF por página.
	 *
	 * @var array<string>
	 */
	private array $pages = array();
	/**
	 * Imágenes JPEG por página, en orden de inserción.
	 *
	 * @var array<int,array<string>>
	 */
	private array $photos = array();
	/**
	 * Mapa de carácter a CID, por fuente.
	 *
	 * @var array<string,array<string,int>>
	 */
	private array $characters = array( 'F1' => array() );
	/**
	 * Fuentes adicionales (TrueTypeFont::parse()), por nombre de recurso.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $fonts = array();
	/**
	 * Recurso usado después de una fuente propia y antes de la fuente incluida.
	 *
	 * @var string
	 */
	private string $default_fallback = '';
	/**
	 * Opacidades usadas, con su índice de ExtGState.
	 *
	 * @var array<string,int>
	 */
	private array $alphas = array();
	/**
	 * Página actual.
	 *
	 * @var int
	 */
	private int $page = -1;
	/** Ancho de la página en puntos.
	 *
	 * @var float
	 */
	private float $page_width;
	/** Alto de la página en puntos.
	 *
	 * @var float
	 */
	private float $page_height;
	/**
	 * Carga únicamente recursos propios, de rutas fijas.
	 *
	 * @param float $page_width Ancho de página.
	 * @param float $page_height Alto de página.
	 */
	public function __construct( float $page_width = 612, float $page_height = 792 ) {
		$this->page_width  = $page_width;
		$this->page_height = $page_height;
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Recurso estático del plugin, no entrada del usuario.
		$this->metrics = json_decode( (string) file_get_contents( TBREG_PATH . 'assets/fonts/DejaVuSans-metrics.json' ), true, 512, JSON_THROW_ON_ERROR );
	}
	/**
	 * Agrega una página carta.
	 *
	 * @return void
	 */
	public function page(): void {
		$this->pages[] = '';
		++$this->page; }
	/**
	 * Mide texto con las métricas reales de la fuente incluida.
	 *
	 * @param string $text Texto.
	 * @param float  $size Puntos.
	 * @param string $font Recurso de fuente.
	 * @return float
	 */
	public function width( string $text, float $size, string $font = 'F1' ): float {
		$width = 0;
		foreach ( mb_str_split( $text ) as $char ) {
			$use    = $this->font_for( $char, $font );
			$width += ( 'F1' === $use ? $this->metrics : $this->fonts[ $use ] )['chars'][ mb_ord( $char ) ][1] ?? 600;
		} return $width * $size / 1000;
	}

	/**
	 * Registra una fuente TrueType adicional.
	 *
	 * @param array<string,mixed> $font     Resultado de TrueTypeFont::parse().
	 * @param string              $fallback Fuente para los caracteres que esta no tenga.
	 * @return string Nombre del recurso para text() y width().
	 */
	public function add_font( array $font, string $fallback = 'F1' ): string {
		$fallback = isset( $this->fonts[ $fallback ] ) ? $fallback : 'F1';
		// La misma fuente con el mismo respaldo (p. ej. título y secciones) se incrusta una sola vez.
		foreach ( $this->fonts as $existing => $known ) {
			if ( ( $known['bytes'] ?? null ) === ( $font['bytes'] ?? '' ) && ( ( $known['fallback'] ?? '' ) === $fallback || $existing === $fallback ) ) {
				return (string) $existing;
			}
		}
		$name                      = 'F' . ( count( $this->fonts ) + 2 );
		$font['fallback']          = $fallback;
		$font['subset']            = true;
		$this->fonts[ $name ]      = $font;
		$this->characters[ $name ] = array();
		return $name;
	}

	/**
	 * Define la fuente global para caracteres que falten en F1.
	 *
	 * @param string $font Recurso registrado o F1 para desactivar.
	 * @return void
	 */
	public function set_default_fallback( string $font ): void {
		$this->default_fallback = isset( $this->fonts[ $font ] ) ? $font : '';
	}

	/**
	 * Primera fuente de la cadena que tiene el carácter; F1 (incluida) al final.
	 *
	 * @param string $char Carácter.
	 * @param string $font Fuente pedida.
	 * @return string
	 */
	private function font_for( string $char, string $font ): string {
		$code = mb_ord( $char );
		$seen = array();
		for ( $hops = 0; $hops < 8; $hops++ ) {
			if ( isset( $seen[ $font ] ) ) {
				return 'F1';
			}
			$seen[ $font ] = true;
			if ( 'F1' === $font ) {
				// La incluida primero: la fuente de respaldo solo cubre lo que DejaVu no tiene.
				if ( isset( $this->metrics['chars'][ $code ] ) ) {
					return 'F1';
				}
				if ( '' !== $this->default_fallback && ! isset( $seen[ $this->default_fallback ] ) ) {
					$font = $this->default_fallback;
					continue;
				}
				return 'F1';
			}
			if ( ! isset( $this->fonts[ $font ] ) ) {
				return 'F1';
			}
			if ( isset( $this->fonts[ $font ]['chars'][ $code ] ) ) {
				return $font;
			}
			$font = (string) $this->fonts[ $font ]['fallback'];
		}
		return 'F1';
	}
	/**
	 * Divide líneas por anchura, conservando contenido y saltos explícitos.
	 *
	 * @param string $text Texto.
	 * @param float  $width Ancho en puntos.
	 * @param float  $size Tamaño de fuente.
	 * @param string $font Recurso de fuente.
	 * @return array<string>
	 */
	public function wrap( string $text, float $width, float $size = 10, string $font = 'F1' ): array {
		$lines = array();
		foreach ( explode( "\n", str_replace( array( "\r\n", "\r" ), "\n", SpreadsheetText::clean( $text ) ) ) as $paragraph ) {
			$line       = '';
			$last_space = -1;
			foreach ( mb_str_split( $paragraph ) as $char ) {
				if ( '' !== $line && $this->width( $line . $char, $size, $font ) > $width ) {
					if ( $last_space > 0 ) {
						$lines[] = mb_substr( $line, 0, $last_space );
						$line    = mb_substr( $line, $last_space + 1 );
					} else {
						$lines[] = $line;
						$line    = ''; }
					$position   = mb_strrpos( $line, ' ' );
					$last_space = false === $position ? -1 : $position;
				}
				$line .= $char;
				if ( ' ' === $char ) {
					$last_space = mb_strlen( $line ) - 1; }
			}
			$lines[] = $line;
		}
		return $lines;
	}
	/**
	 * Dibuja texto con CID y mapa ToUnicode; no interpola comandos PDF.
	 *
	 * @param string $text Texto.
	 * @param float  $x Posición horizontal.
	 * @param float  $y Distancia desde arriba.
	 * @param float  $size Tamaño.
	 * @param string $color Color interno RGB.
	 * @param bool   $bold Simula negrita con trazo.
	 * @param string $font Recurso de fuente: F1 es la incluida; add_font() da otros.
	 * @return void
	 * @throws \RuntimeException Si se supera el espacio de códigos CID del PDF.
	 */
	public function text( string $text, float $x, float $y, float $size = 10, string $color = '0.12 0.17 0.23', bool $bold = false, string $font = 'F1' ): void {
		$font = isset( $this->fonts[ $font ] ) ? $font : 'F1';
		// Cada carácter usa la primera fuente de la cadena que lo tiene; al final, la incluida.
		$runs = array();
		foreach ( mb_str_split( SpreadsheetText::clean( $text ) ) as $char ) {
			$use = $this->font_for( $char, $font );
			if ( array() !== $runs && end( $runs )[0] === $use ) {
				$runs[ count( $runs ) - 1 ][1] .= $char;
			} else {
				$runs[] = array( $use, $char );
			}
		}
		$mode = $bold ? sprintf( '%s RG 2 Tr %.2F w ', $color, $size * 0.04 ) : '0 Tr ';
		foreach ( $runs as list( $use, $run ) ) {
			$hex = '';
			foreach ( mb_str_split( $run ) as $char ) {
				if ( ! isset( $this->characters[ $use ][ $char ] ) ) {
					if ( count( $this->characters[ $use ] ) >= 65534 ) {
						throw new \RuntimeException( 'tbreg_pdf_characters' ); }
					$this->characters[ $use ][ $char ] = count( $this->characters[ $use ] ) + 1; }
				$hex .= sprintf( '%04X', $this->characters[ $use ][ $char ] );
			}
			$this->pages[ $this->page ] .= sprintf( "BT /%s %.2F Tf %s rg %s1 0 0 1 %.2F %.2F Tm <%s> Tj ET\n", $use, $size, $color, $mode, $x, $this->page_height - $y, $hex );
			$x                          += $this->width( $run, $size, $use );
		}
	}

	/**
	 * Dibuja un tramo con cursiva y/o subrayado, conservando el respaldo CID.
	 *
	 * @param string $text      Texto.
	 * @param float  $x         Posición horizontal.
	 * @param float  $y         Línea base desde arriba.
	 * @param float  $size      Tamaño.
	 * @param string $color     Color.
	 * @param bool   $bold      Negrita.
	 * @param bool   $italic    Cursiva simulada.
	 * @param bool   $underline Subrayado.
	 * @param string $font      Fuente.
	 * @return void
	 */
	public function styled_text( string $text, float $x, float $y, float $size, string $color, bool $bold = false, bool $italic = false, bool $underline = false, string $font = 'F1' ): void {
		if ( ! $italic && ! $underline ) {
			$this->text( $text, $x, $y, $size, $color, $bold, $font );
			return;
		}
		$font = isset( $this->fonts[ $font ] ) ? $font : 'F1';
		$runs = array();
		foreach ( mb_str_split( SpreadsheetText::clean( $text ) ) as $char ) {
			$use = $this->font_for( $char, $font );
			if ( array() !== $runs && end( $runs )[0] === $use ) {
				$runs[ count( $runs ) - 1 ][1] .= $char;
			} else {
				$runs[] = array( $use, $char );
			}
		}
		$cursor = $x;
		foreach ( $runs as list( $use, $run ) ) {
			$hex = '';
			foreach ( mb_str_split( $run ) as $char ) {
				if ( ! isset( $this->characters[ $use ][ $char ] ) ) {
					$this->characters[ $use ][ $char ] = count( $this->characters[ $use ] ) + 1;
				}
				$hex .= sprintf( '%04X', $this->characters[ $use ][ $char ] );
			}
			$mode                        = $bold ? sprintf( '%s RG 2 Tr %.2F w ', $color, $size * 0.04 ) : '0 Tr ';
			$matrix                      = $italic ? '1 0 0.21 1' : '1 0 0 1';
			$this->pages[ $this->page ] .= sprintf( "BT /%s %.2F Tf %s rg %s%s %.2F %.2F Tm <%s> Tj ET\n", $use, $size, $color, $mode, $matrix, $cursor, $this->page_height - $y, $hex );
			$cursor                     += $this->width( $run, $size, $use );
		}
		if ( $underline ) {
			// Debajo de la línea base (en el PDF la y crece hacia arriba).
			$base                        = $this->page_height - $y - max( 1.0, $size * 0.12 );
			$this->pages[ $this->page ] .= sprintf( "q %s RG %.2F w %.2F %.2F m %.2F %.2F l S Q\n", $color, max( 0.35, $size * 0.045 ), $x, $base, $cursor, $base );
		}
	}
	/**
	 * Dibuja el contorno de un rectángulo.
	 *
	 * @param float  $x Izquierda.
	 * @param float  $y Arriba.
	 * @param float  $width Ancho.
	 * @param float  $height Alto.
	 * @param string $color RGB interno.
	 * @param float  $line Grosor del trazo.
	 * @return void
	 */
	public function outline( float $x, float $y, float $width, float $height, string $color, float $line = 0.75 ): void {
		$this->pages[ $this->page ] .= sprintf( "q %s RG %.2F w %.2F %.2F %.2F %.2F re S Q\n", $color, $line, $x, $this->page_height - $y - $height, $width, $height ); }

	/**
	 * Dibuja una línea discontinua y restaura el estado gráfico del documento.
	 *
	 * @param float  $x     Inicio.
	 * @param float  $y     Línea base desde arriba.
	 * @param float  $width Ancho.
	 * @param string $color Color.
	 * @param float  $line  Grosor.
	 * @param float  $dot   Longitud del punto.
	 * @param float  $gap   Separación.
	 * @return void
	 */
	public function dotted_line( float $x, float $y, float $width, string $color, float $line = 0.6, float $dot = 1.2, float $gap = 2.4 ): void {
		$this->pages[ $this->page ] .= sprintf( "q %s RG %.2F w [%.2F %.2F] 0 d %.2F %.2F m %.2F %.2F l S Q\n", $color, $line, $dot, $gap, $x, $this->page_height - $y, $x + $width, $this->page_height - $y );
	}
	/**
	 * Dibuja un contorno redondeado.
	 *
	 * @param float  $x Izquierda.
	 * @param float  $y Arriba.
	 * @param float  $width Ancho.
	 * @param float  $height Alto.
	 * @param float  $radius Radio.
	 * @param string $color Color RGB interno.
	 * @param float  $line Grosor.
	 * @return void
	 */
	public function rounded_outline( float $x, float $y, float $width, float $height, float $radius, string $color, float $line = 0.75 ): void {
		$path                        = $this->rounded_path( $x, $y, $width, $height, $radius );
		$this->pages[ $this->page ] .= 'q ' . $color . ' RG ' . sprintf( '%.2F w ', $line ) . $path . " S Q\n";
	}
	/**
	 * Trazado de un rectángulo redondeado (sin pintar), en coordenadas del PDF.
	 *
	 * @param float $x      Izquierda.
	 * @param float $y      Arriba.
	 * @param float $width  Ancho.
	 * @param float $height Alto.
	 * @param float $radius Radio.
	 * @return string
	 */
	private function rounded_path( float $x, float $y, float $width, float $height, float $radius ): string {
		$radius = min( $radius, $width / 2, $height / 2 );
		$k      = 0.5522848;
		$bottom = $this->page_height - $y - $height;
		$top    = $this->page_height - $y;
		$right  = $x + $width;
		$path   = sprintf(
			'%.2F %.2F m %.2F %.2F l %.2F %.2F %.2F %.2F %.2F %.2F c %.2F %.2F l %.2F %.2F %.2F %.2F %.2F %.2F c %.2F %.2F l %.2F %.2F %.2F %.2F %.2F %.2F c %.2F %.2F l %.2F %.2F %.2F %.2F %.2F %.2F c',
			$x + $radius,
			$bottom,
			$right - $radius,
			$bottom,
			$right - $radius + $k * $radius,
			$bottom,
			$right,
			$bottom + $radius - $k * $radius,
			$right,
			$bottom + $radius,
			$right,
			$top - $radius,
			$right,
			$top - $radius + $k * $radius,
			$right - $radius + $k * $radius,
			$top,
			$right - $radius,
			$top,
			$x + $radius,
			$top,
			$x + $radius - $k * $radius,
			$top,
			$x,
			$top - $radius + $k * $radius,
			$x,
			$top - $radius,
			$x,
			$bottom + $radius,
			$x,
			$bottom + $radius - $k * $radius,
			$x + $radius - $k * $radius,
			$bottom,
			$x + $radius,
			$bottom
		);
		return $path;
	}
	/**
	 * Dibuja una foto que llena por completo el recuadro: se escala para cubrirlo,
	 * se centra y se recorta el sobrante con las esquinas redondeadas del marco.
	 *
	 * @param string $jpeg   JPEG.
	 * @param float  $x      Izquierda.
	 * @param float  $y      Arriba.
	 * @param float  $width  Ancho del recuadro.
	 * @param float  $height Alto del recuadro.
	 * @param float  $radius Radio de las esquinas.
	 * @return void
	 */
	public function photo_cover( string $jpeg, float $x, float $y, float $width, float $height, float $radius = 0.0 ): void {
		$info = getimagesizefromstring( $jpeg );
		if ( false === $info || $info[0] < 1 || $info[1] < 1 ) {
			return;
		}
		$scale                         = max( $width / $info[0], $height / $info[1] );
		$draw_w                        = $info[0] * $scale;
		$draw_h                        = $info[1] * $scale;
		$left                          = $x + ( $width - $draw_w ) / 2;
		$top                           = $y + ( $height - $draw_h ) / 2;
		$clip                          = $radius > 0 ? $this->rounded_path( $x, $y, $width, $height, $radius ) : sprintf( '%.2F %.2F %.2F %.2F re', $x, $this->page_height - $y - $height, $width, $height );
		$this->photos[ $this->page ][] = $jpeg;
		$this->pages[ $this->page ]   .= sprintf( "q %s W n %.2F 0 0 %.2F %.2F %.2F cm /Im%d Do Q\n", $clip, $draw_w, $draw_h, $left, $this->page_height - $top - $draw_h, count( $this->photos[ $this->page ] ) - 1 );
	}
	/**
	 * Posición actual del contenido de la página, para insertar capas inferiores.
	 *
	 * @return int
	 */
	public function mark(): int {
		return strlen( $this->pages[ $this->page ] );
	}
	/**
	 * Dibuja en una posición anterior de la página actual, debajo de lo que se
	 * dibujó después de esa marca.
	 *
	 * @param int      $mark Resultado de mark() en la misma página.
	 * @param callable $draw Recibe el documento y dibuja la capa.
	 * @return void
	 */
	public function insert_at( int $mark, callable $draw ): void {
		$content                    = $this->pages[ $this->page ];
		$this->pages[ $this->page ] = substr( $content, 0, $mark );
		$draw( $this );
		$this->pages[ $this->page ] .= substr( $content, $mark );
	}
	/**
	 * Dibuja una caja redondeada con relleno y borde opcionales.
	 *
	 * Un radio igual a la mitad del lado produce un círculo.
	 *
	 * @param float  $x Izquierda.
	 * @param float  $y Arriba.
	 * @param float  $width Ancho.
	 * @param float  $height Alto.
	 * @param float  $radius Radio de las esquinas.
	 * @param string $fill Color RGB interno del relleno; vacío para no rellenar.
	 * @param string $stroke Color RGB interno del borde; vacío para no trazar.
	 * @param float  $line Grosor del borde.
	 * @return void
	 */
	public function rounded_box( float $x, float $y, float $width, float $height, float $radius, string $fill, string $stroke, float $line = 0.75 ): void {
		if ( ( '' === $fill && ( '' === $stroke || $line <= 0 ) ) || $width <= 0 || $height <= 0 ) {
			return;
		}
		$radius                      = max( 0, min( $radius, $width / 2, $height / 2 ) );
		$k                           = 0.5522848 * $radius;
		$bottom                      = $this->page_height - $y - $height;
		$top                         = $this->page_height - $y;
		$right                       = $x + $width;
		$path                        = sprintf(
			'%.2F %.2F m %.2F %.2F l %.2F %.2F %.2F %.2F %.2F %.2F c %.2F %.2F l %.2F %.2F %.2F %.2F %.2F %.2F c %.2F %.2F l %.2F %.2F %.2F %.2F %.2F %.2F c %.2F %.2F l %.2F %.2F %.2F %.2F %.2F %.2F c h',
			$x + $radius,
			$bottom,
			$right - $radius,
			$bottom,
			$right - $radius + $k,
			$bottom,
			$right,
			$bottom + $radius - $k,
			$right,
			$bottom + $radius,
			$right,
			$top - $radius,
			$right,
			$top - $radius + $k,
			$right - $radius + $k,
			$top,
			$right - $radius,
			$top,
			$x + $radius,
			$top,
			$x + $radius - $k,
			$top,
			$x,
			$top - $radius + $k,
			$x,
			$top - $radius,
			$x,
			$bottom + $radius,
			$x,
			$bottom + $radius - $k,
			$x + $radius - $k,
			$bottom,
			$x + $radius,
			$bottom
		);
		$draw                        = '' !== $stroke && $line > 0;
		$state                       = ( '' !== $fill ? $fill . ' rg ' : '' ) . ( $draw ? $stroke . ' RG ' . sprintf( '%.2F w ', $line ) : '' );
		$op                          = '' !== $fill ? ( $draw ? 'B' : 'f' ) : 'S';
		$this->pages[ $this->page ] .= 'q ' . $state . $path . ' ' . $op . " Q\n";
	}
	/**
	 * Dibuja un rectángulo relleno con las esquinas superiores redondeadas.
	 *
	 * @param float  $x Izquierda.
	 * @param float  $y Arriba.
	 * @param float  $width Ancho.
	 * @param float  $height Alto.
	 * @param float  $radius Radio superior.
	 * @param string $color RGB interno.
	 * @return void
	 */
	public function rounded_rectangle_top( float $x, float $y, float $width, float $height, float $radius, string $color ): void {
		$radius                      = min( $radius, $width / 2, $height );
		$k                           = 0.5522848;
		$bottom                      = $this->page_height - $y - $height;
		$top                         = $this->page_height - $y;
		$right                       = $x + $width;
		$path                        = sprintf(
			'%.2F %.2F m %.2F %.2F l %.2F %.2F l %.2F %.2F %.2F %.2F %.2F %.2F c %.2F %.2F l %.2F %.2F %.2F %.2F %.2F %.2F c %.2F %.2F l',
			$x,
			$bottom,
			$right,
			$bottom,
			$right,
			$top - $radius,
			$right,
			$top - $radius + $k * $radius,
			$right - $radius + $k * $radius,
			$top,
			$right - $radius,
			$top,
			$right - $radius,
			$top,
			$x + $radius,
			$top,
			$x + $radius - $k * $radius,
			$top,
			$x,
			$top - $radius + $k * $radius,
			$x,
			$top - $radius,
			$x,
			$top - $radius
		);
		$this->pages[ $this->page ] .= 'q ' . $color . ' rg ' . $path . " h f Q\n";
	}
	/**
	 * Dibuja una regla o un fondo.
	 *
	 * @param float  $x Izquierda.
	 * @param float  $y Arriba.
	 * @param float  $width Ancho.
	 * @param float  $height Alto.
	 * @param string $color RGB interno.
	 * @return void
	 */
	public function rectangle( float $x, float $y, float $width, float $height, string $color ): void {
		$this->pages[ $this->page ] .= sprintf( "q %s rg %.2F %.2F %.2F %.2F re f Q\n", $color, $x, $this->page_height - $y - $height, $width, $height ); }
	/**
	 * Inserta una imagen previamente saneada, sin archivos externos.
	 *
	 * @param string $jpeg JPEG propio.
	 * @param float  $x Izquierda.
	 * @param float  $y Arriba.
	 * @param float  $width Ancho máximo.
	 * @param float  $height Alto máximo.
	 * @param float  $opacity Opacidad entre 0 y 1, para marcas de agua.
	 * @return void
	 */
	public function photo( string $jpeg, float $x, float $y, float $width, float $height, float $opacity = 1.0 ): void {
		$info                          = getimagesizefromstring( $jpeg );
		$scale                         = min( $width / $info[0], $height / $info[1] );
		$width                         = $info[0] * $scale;
		$height                        = $info[1] * $scale;
		$state                         = '';
		$this->photos[ $this->page ][] = $jpeg;
		if ( $opacity < 1 ) {
			$alpha = sprintf( '%.2F', max( 0, $opacity ) );
			if ( ! isset( $this->alphas[ $alpha ] ) ) {
				$this->alphas[ $alpha ] = count( $this->alphas ); }
			$state = '/GS' . $this->alphas[ $alpha ] . ' gs ';
		}
		$this->pages[ $this->page ] .= sprintf( "q %s%.2F 0 0 %.2F %.2F %.2F cm /Im%d Do Q\n", $state, $width, $height, $x, $this->page_height - $y - $height, count( $this->photos[ $this->page ] ) - 1 );
	}
	/**
	 * Inserta una imagen a página completa, conservando el fondo como primera capa.
	 *
	 * @param string $jpeg JPEG previamente validado.
	 * @return void
	 */
	public function background( string $jpeg ): void {
		if ( '' === $jpeg ) {
			return;
		}
		$this->photos[ $this->page ][] = $jpeg;
		$this->pages[ $this->page ]   .= sprintf( "q %.2F 0 0 %.2F 0 0 cm /Im%d Do Q\n", $this->page_width, $this->page_height, count( $this->photos[ $this->page ] ) - 1 );
	}
	/**
	 * Inserta una imagen a todo el ancho, pegada al borde superior y sin deformarla.
	 *
	 * @param string $jpeg JPEG previamente validado.
	 * @return void
	 */
	public function background_top( string $jpeg ): void {
		if ( '' === $jpeg ) {
			return;
		}
		$this->photo( $jpeg, 0, 0, $this->page_width, $this->page_height );
	}
	/**
	 * Empaqueta objetos, streams y tabla xref sin dependencias.
	 *
	 * @return string
	 */
	public function bytes(): string {
		$objects    = array(
			1 => '<< /Type /Catalog /Pages 2 0 R >>',
			2 => '',
		);
		$add        = static function ( string $body ) use ( &$objects ): int {
			$id             = count( $objects ) + 1;
			$objects[ $id ] = $body;
			return $id;
		};
		$stream     = static function ( string $bytes, string $extra = '' ): string {
			return '<< /Length ' . strlen( $bytes ) . ' ' . $extra . ">>\nstream\n" . $bytes . "\nendstream";
		};
		$fonts      = array(
			'F1' => $this->metrics + array(
				'name'         => 'DejaVuSans',
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Fuente redistribuible incluida, ruta fija.
				'bytes'        => (string) file_get_contents( TBREG_PATH . 'assets/fonts/DejaVuSans.ttf' ),
				'cap_height'   => 729,
				'italic_angle' => 0,
				'flags'        => 32,
			),
		) + $this->fonts;
		$fonts_list = '';
		foreach ( $fonts as $resource => $font ) {
			if ( 'F1' !== $resource && array() === $this->characters[ $resource ] ) {
				continue;
			}
			$fonts_list .= ' /' . $resource . ' ' . $this->embed_font( $font, $this->characters[ $resource ], $add, $stream ) . ' 0 R';
		}
		$kids   = array();
		$states = '';
		foreach ( $this->alphas as $alpha => $number ) {
			$states .= ' /GS' . $number . ' << /Type /ExtGState /ca ' . $alpha . ' /CA ' . $alpha . ' >>'; }
		$embedded = array();
		foreach ( $this->pages as $index => $content ) {
			$resources = '/Font <<' . $fonts_list . ' >>' . ( '' !== $states ? ' /ExtGState <<' . $states . ' >>' : '' );
			if ( isset( $this->photos[ $index ] ) ) {
				$images = '';
				foreach ( $this->photos[ $index ] as $number => $jpeg ) {
					$hash = md5( $jpeg );
					if ( ! isset( $embedded[ $hash ] ) ) {
						$info              = getimagesizefromstring( $jpeg );
						$embedded[ $hash ] = $add( $stream( $jpeg, '/Type /XObject /Subtype /Image /Width ' . $info[0] . ' /Height ' . $info[1] . ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode' ) );
					}
					$images .= ' /Im' . $number . ' ' . $embedded[ $hash ] . ' 0 R';
				}
				$resources .= ' /XObject <<' . $images . ' >>';
			}
			$content_id = $add( $stream( gzcompress( $content ), '/Filter /FlateDecode' ) );
			$page_id    = $add( sprintf( '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << %s >> /Contents %d 0 R >>', $this->page_width, $this->page_height, $resources, $content_id ) );
			$kids[]     = $page_id . ' 0 R';
		}
		$objects[2] = '<< /Type /Pages /Count ' . count( $kids ) . ' /Kids [' . implode( ' ', $kids ) . '] >>';
		$pdf        = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
		$offsets    = array( 0 );
		foreach ( $objects as $id => $object ) {
			$offsets[ $id ] = strlen( $pdf );
			$pdf           .= $id . " 0 obj\n" . $object . "\nendobj\n"; }
		$xref  = strlen( $pdf );
		$count = count( $objects ) + 1;
		$pdf  .= "xref\n0 " . $count . "\n0000000000 65535 f \n";
		foreach ( array_slice( $offsets, 1 ) as $offset ) {
			$pdf .= sprintf( "%010d 00000 n \n", $offset ); }
		return $pdf . 'trailer << /Size ' . $count . " /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
	}

	/**
	 * Incrusta una fuente TrueType completa como CIDFontType2 con su mapa ToUnicode.
	 *
	 * @param array<string,mixed> $font       Métricas, nombre y bytes de la fuente.
	 * @param array<string,int>   $characters Carácter → CID usados con esta fuente.
	 * @param callable            $add        Agrega un objeto y devuelve su número.
	 * @param callable            $stream     Construye un stream.
	 * @return int Objeto de la fuente Type0.
	 */
	private function embed_font( array $font, array $characters, callable $add, callable $stream ): int {
		$name  = (string) $font['name'];
		$bytes = (string) $font['bytes'];
		if ( ! empty( $font['subset'] ) ) {
			$glyphs = array();
			foreach ( array_keys( $characters ) as $char ) {
				$glyphs[] = (int) ( $font['chars'][ mb_ord( (string) $char ) ][0] ?? 0 );
			}
			$bytes = TrueTypeFont::subset( $bytes, $glyphs );
			// Prefijo de subconjunto exigido por el estándar PDF: seis mayúsculas.
			$name = substr( strtoupper( preg_replace( '/[^a-z]/', '', md5( $name . implode( ',', $glyphs ) ) ) . 'TBREGX' ), 0, 6 ) . '+' . $name;
		}
		$font_file  = $add( $stream( gzcompress( $bytes ), '/Filter /FlateDecode /Length1 ' . strlen( $bytes ) ) );
		$descriptor = $add( sprintf( '<< /Type /FontDescriptor /FontName /%s /Flags %d /FontBBox [%s] /ItalicAngle %s /Ascent %d /Descent %d /CapHeight %d /StemV 80 /FontFile2 %d 0 R >>', $name, (int) $font['flags'], implode( ' ', array_map( 'intval', $font['bbox'] ) ), (string) (float) $font['italic_angle'], (int) $font['ascent'], (int) $font['descent'], (int) $font['cap_height'], $font_file ) );
		$glyph_map  = pack( 'n', 0 );
		$widths     = array();
		$maps       = array();
		foreach ( $characters as $char => $cid ) {
			$metric     = $font['chars'][ mb_ord( (string) $char ) ] ?? array( 0, 600 );
			$glyph_map .= pack( 'n', $metric[0] );
			$widths[]   = $metric[1];
			$maps[]     = sprintf( '<%04X> <%s>', $cid, strtoupper( bin2hex( mb_convert_encoding( (string) $char, 'UTF-16BE', 'UTF-8' ) ) ) );
		}
		$glyph_object = $add( $stream( $glyph_map ) );
		$cmap         = "/CIDInit /ProcSet findresource begin\n12 dict begin\nbegincmap\n/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n/CMapName /ToolsBoxUnicode def\n/CMapType 2 def\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n";
		foreach ( array_chunk( $maps, 100 ) as $chunk ) {
			$cmap .= count( $chunk ) . " beginbfchar\n" . implode( "\n", $chunk ) . "\nendbfchar\n"; }
		$cmap       .= "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend";
		$cmap_object = $add( $stream( $cmap ) );
		$descendant  = $add( '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /' . $name . ' /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /FontDescriptor ' . $descriptor . ' 0 R /DW 600 /W [1 [' . implode( ' ', $widths ) . ']] /CIDToGIDMap ' . $glyph_object . ' 0 R >>' );
		return $add( '<< /Type /Font /Subtype /Type0 /BaseFont /' . $name . ' /Encoding /Identity-H /DescendantFonts [' . $descendant . ' 0 R] /ToUnicode ' . $cmap_object . ' 0 R >>' );
	}
}
