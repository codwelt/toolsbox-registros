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
	 * Mapa de carácter a CID.
	 *
	 * @var array<string,int>
	 */
	private array $characters = array();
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
	 * @return float
	 */
	public function width( string $text, float $size ): float {
		$width = 0;
		foreach ( mb_str_split( $text ) as $char ) {
			$width += $this->metrics['chars'][ mb_ord( $char ) ][1] ?? 600;
		} return $width * $size / 1000;
	}
	/**
	 * Divide líneas por anchura, conservando contenido y saltos explícitos.
	 *
	 * @param string $text Texto.
	 * @param float  $width Ancho en puntos.
	 * @param float  $size Tamaño de fuente.
	 * @return array<string>
	 */
	public function wrap( string $text, float $width, float $size = 10 ): array {
		$lines = array();
		foreach ( explode( "\n", str_replace( array( "\r\n", "\r" ), "\n", SpreadsheetText::clean( $text ) ) ) as $paragraph ) {
			$line       = '';
			$last_space = -1;
			foreach ( mb_str_split( $paragraph ) as $char ) {
				if ( '' !== $line && $this->width( $line . $char, $size ) > $width ) {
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
	 * @param bool   $bold Simula negrita con trazo, pues solo se incluye una fuente.
	 * @return void
	 * @throws \RuntimeException Si se supera el espacio de códigos CID del PDF.
	 */
	public function text( string $text, float $x, float $y, float $size = 10, string $color = '0.12 0.17 0.23', bool $bold = false ): void {
		$hex = '';
		foreach ( mb_str_split( SpreadsheetText::clean( $text ) ) as $char ) {
			if ( ! isset( $this->characters[ $char ] ) ) {
				if ( count( $this->characters ) >= 65534 ) {
					throw new \RuntimeException( 'tbreg_pdf_characters' ); }
				$this->characters[ $char ] = count( $this->characters ) + 1; }
			$hex .= sprintf( '%04X', $this->characters[ $char ] );
		}
		$mode                        = $bold ? sprintf( '%s RG 2 Tr %.2F w ', $color, $size * 0.04 ) : '0 Tr ';
		$this->pages[ $this->page ] .= sprintf( "BT /F1 %.2F Tf %s rg %s1 0 0 1 %.2F %.2F Tm <%s> Tj ET\n", $size, $color, $mode, $x, $this->page_height - $y, $hex );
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
		$radius                      = min( $radius, $width / 2, $height / 2 );
		$k                           = 0.5522848;
		$bottom                      = $this->page_height - $y - $height;
		$top                         = $this->page_height - $y;
		$right                       = $x + $width;
		$path                        = sprintf(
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
		$this->pages[ $this->page ] .= 'q ' . $color . ' RG ' . sprintf( '%.2F w ', $line ) . $path . " S Q\n";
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
	 * Empaqueta objetos, streams y tabla xref sin dependencias.
	 *
	 * @return string
	 */
	public function bytes(): string {
		$objects = array(
			1 => '<< /Type /Catalog /Pages 2 0 R >>',
			2 => '',
		);
		$add     = static function ( string $body ) use ( &$objects ): int {
			$id             = count( $objects ) + 1;
			$objects[ $id ] = $body;
			return $id;
		};
		$stream  = static function ( string $bytes, string $extra = '' ): string {
			return '<< /Length ' . strlen( $bytes ) . ' ' . $extra . ">>\nstream\n" . $bytes . "\nendstream";
		};
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Fuente redistribuible incluida, ruta fija.
		$font_bytes = (string) file_get_contents( TBREG_PATH . 'assets/fonts/DejaVuSans.ttf' );
		$font_file  = $add( $stream( gzcompress( $font_bytes ), '/Filter /FlateDecode /Length1 ' . strlen( $font_bytes ) ) );
		$descriptor = $add( '<< /Type /FontDescriptor /FontName /DejaVuSans /Flags 32 /FontBBox [' . implode( ' ', $this->metrics['bbox'] ) . '] /ItalicAngle 0 /Ascent ' . $this->metrics['ascent'] . ' /Descent ' . $this->metrics['descent'] . ' /CapHeight 729 /StemV 80 /FontFile2 ' . $font_file . ' 0 R >>' );
		$glyph_map  = pack( 'n', 0 );
		$widths     = array();
		$maps       = array();
		foreach ( $this->characters as $char => $cid ) {
			$metric     = $this->metrics['chars'][ mb_ord( (string) $char ) ] ?? array( 0, 600 );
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
		$descendant  = $add( '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /DejaVuSans /CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> /FontDescriptor ' . $descriptor . ' 0 R /DW 600 /W [1 [' . implode( ' ', $widths ) . ']] /CIDToGIDMap ' . $glyph_object . ' 0 R >>' );
		$font        = $add( '<< /Type /Font /Subtype /Type0 /BaseFont /DejaVuSans /Encoding /Identity-H /DescendantFonts [' . $descendant . ' 0 R] /ToUnicode ' . $cmap_object . ' 0 R >>' );
		$kids        = array();
		$states      = '';
		foreach ( $this->alphas as $alpha => $number ) {
			$states .= ' /GS' . $number . ' << /Type /ExtGState /ca ' . $alpha . ' /CA ' . $alpha . ' >>'; }
		$embedded = array();
		foreach ( $this->pages as $index => $content ) {
			$resources = '/Font << /F1 ' . $font . ' 0 R >>' . ( '' !== $states ? ' /ExtGState <<' . $states . ' >>' : '' );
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
}
