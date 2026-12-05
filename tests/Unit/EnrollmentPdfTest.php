<?php
/**
 * Pruebas del diseño configurable y del formato de inscripción y matrícula.
 *
 * @package ToolsBoxRegistros
 */

declare(strict_types=1);

namespace Codwelt\ToolsBoxRegistros\Tests\Unit;

use Codwelt\ToolsBoxRegistros\Domain\Form;
use Codwelt\ToolsBoxRegistros\Export\PdfDesign;
use Codwelt\ToolsBoxRegistros\Export\PdfDocument;
use Codwelt\ToolsBoxRegistros\Export\PdfHeaderLabel;
use Codwelt\ToolsBoxRegistros\Export\PdfRichText;
use Codwelt\ToolsBoxRegistros\Export\PdfStyle;
use Codwelt\ToolsBoxRegistros\Export\RegistrationPdf;
use Codwelt\ToolsBoxRegistros\Export\TrueTypeFont;
use PHPUnit\Framework\TestCase;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class EnrollmentPdfTest extends TestCase {
	private function form( array $pdf ): Form {
		$data                    = tbreg_test_form_data();
		$data['fields'][]        = array( 'key' => 'f_head', 'type' => 'heading', 'label' => 'Horario de clases' );
		$data['fields'][]        = array( 'key' => 'f_ok', 'type' => 'consent', 'label' => 'Acepto las condiciones' );
		$data['settings']['pdf'] = $pdf;
		return Form::fromArray( $data );
	}

	public function test_forms_without_design_keep_the_receipt_and_its_colors(): void {
		$form = Form::fromArray( tbreg_test_form_data() );
		$this->assertSame( PdfDesign::defaults(), $form->settings()['pdf'] );
		$this->assertSame( '0.071 0.231 0.361', PdfDesign::rgb( '#123b5c' ) );
		$this->assertSame( '1.000 1.000 1.000', PdfDesign::tint( '#123b5c', 0 ) );
		$pdf = ( new RegistrationPdf() )->build( $form, array( 'id' => 5, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array( 'f_name' => 'Ana' ) );
		$this->assertStringStartsWith( '%PDF-1.4', $pdf );
	}

	public function test_rejects_invalid_design(): void {
		foreach ( array( array( 'template' => 'otro' ), array( 'primary_color' => 'rojo' ), array( 'show_options' => '1' ), array( 'logo_id' => -1 ), array( 'terms' => array() ) ) as $pdf ) {
			try {
				$this->form( $pdf );
				$this->fail( 'Se aceptó un diseño inválido: ' . wp_json_encode( $pdf ) );
			} catch ( \InvalidArgumentException $exception ) {
				$this->assertNotSame( '', $exception->getMessage() );
			}
		}
		$this->assertSame( '#AABBCC', $this->form( array( 'accent_color' => '#AABBCC' ) )->settings()['pdf']['accent_color'] );
	}

	public function test_enrollment_draws_configured_colors_sections_and_marks_choices(): void {
		$form   = $this->form(
			array(
				'template'      => 'enrollment',
				'primary_color' => '#336699',
				'accent_color'  => '#cc0000',
				'logo_id'       => 999999999,
				'terms'         => "## Condiciones\n**Importante**\nTexto",
				'office_fields' => "Profesor\nPuntaje",
				'footer'        => 'Pie',
			)
		);
		$entry  = array( 'id' => 7, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' );
		$filled = gzuncompress( $this->content( ( new RegistrationPdf() )->build( $form, $entry, array( 'f_city' => 'bogota', 'f_choices' => array( 'b' ), 'f_ok' => '1' ) ) ) );
		$this->assertStringContainsString( '0.200 0.400 0.600 rg', $filled );
		$this->assertStringContainsString( '0.800 0.000 0.000 rg', $filled );
		$this->assertStringContainsString( '2 Tr', $filled );
		$this->assertStringContainsString( ' re S Q', $filled );
		$marks = substr_count( $filled, "q 0.800 0.000 0.000 rg" );
		$blank = ( new RegistrationPdf() )->build( $form, array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array( 'f_city' => 'bogota' ) );
		$empty = gzuncompress( $this->content( $blank ) );
		$this->assertSame( 3, $marks - substr_count( $empty, "q 0.800 0.000 0.000 rg" ), 'Ciudad, intereses y autorización marcados; el formato en blanco ignora valores.' );
		$this->assertStringNotContainsString( '/Subtype /Image', $blank, 'Un logo inexistente se omite sin error.' );
	}

	public function test_japanese_compact_blank_form_fits_one_letter_page(): void {
		$data = tbreg_test_form_data();
		$data['settings']['pdf'] = array(
			'template' => 'enrollment',
			'page_format' => 'japanese',
			'page_background' => 'none',
			'top_margin' => 120,
			'bottom_margin' => 16,
			'field_padding' => 22,
			'title_alignment' => 'center',
		);
		$form = Form::fromArray( $data );
		$pdf  = ( new RegistrationPdf() )->build( $form, array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array() );
		preg_match_all( '~\/Type /Page(?:\s|/)~', $pdf, $matches );
		$this->assertCount( 1, $matches[0] );
	}

	public function test_long_terms_paginate_inside_boxes(): void {
		$form = $this->form(
			array(
				'template' => 'enrollment',
				'terms'    => "## Condiciones\n" . str_repeat( "Una condición larga que ocupa espacio en la página del formato impreso.\n", 120 ),
			)
		);
		$pdf  = ( new RegistrationPdf() )->build( $form, array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array() );
		$this->assertMatchesRegularExpression( '~/Count [3-9]\b~', $pdf );
	}

	public function test_grid_groups_rows_and_marks_the_selected_cell(): void {
		$document = new PdfDocument();
		$document->page();
		$reflection = new \ReflectionClass( 'Codwelt\\ToolsBoxRegistros\\Export\\EnrollmentPdf' );
		$object     = $reflection->newInstanceWithoutConstructor();
		$property   = $reflection->getProperty( 'pdf' );
		$property->setAccessible( true );
		$property->setValue( $object, $document );
		$method = $reflection->getMethod( 'grid_rows' );
		$method->setAccessible( true );
		$rows = $method->invoke( $object, array( array( 'value' => 'lun', 'label' => 'Lunes y miércoles | 6:00 p. m. a 8:00 p. m.' ), array( 'value' => 'sab', 'label' => 'Sábados | 8:00 a. m. a 11:00 a. m.' ) ), array( 'sab' ), 500 );
		$this->assertCount( 2, $rows );
		$this->assertNull( $rows[0]['cells'][0]['checked'] );
		$this->assertFalse( $rows[0]['cells'][1]['checked'] );
		$this->assertTrue( $rows[1]['cells'][1]['checked'] );
	}

	public function test_watermark_has_extgstate_only_when_an_image_is_drawn_with_opacity(): void {
		$image = (string) file_get_contents( TBREG_PATH . 'docs/qa/idiomas/inscripcion-pdf-listo.jpg' );
		$pdf   = new PdfDocument();
		$pdf->page();
		$pdf->photo( $image, 100, 100, 100, 100, 0.07 );
		$watermarked = $pdf->bytes();
		$this->assertStringContainsString( '/ExtGState', $watermarked );
		$pages = ( new \ReflectionClass( PdfDocument::class ) )->getProperty( 'pages' );
		$pages->setAccessible( true );
		$this->assertStringContainsString( ' gs ', $pages->getValue( $pdf )[0] );
		$pdf = new PdfDocument();
		$pdf->page();
		$plain = $pdf->bytes();
		$this->assertStringNotContainsString( '/ExtGState', $plain );
		$this->assertStringNotContainsString( ' gs ', $pages->getValue( $pdf )[0] );
	}

	public function test_repeated_images_are_embedded_once(): void {
		$image = (string) file_get_contents( TBREG_PATH . 'docs/qa/idiomas/inscripcion-pdf-listo.jpg' );
		$pdf   = new PdfDocument();
		$pdf->page();
		$pdf->photo( $image, 40, 40, 100, 100 );
		$pdf->photo( $image, 180, 40, 100, 100 );
		$this->assertSame( 1, substr_count( $pdf->bytes(), '/Subtype /Image' ) );
	}

	public function test_styles_default_to_previous_design_and_accept_form_strings(): void {
		$form = Form::fromArray( tbreg_test_form_data() );
		$this->assertSame( PdfStyle::defaults(), $form->settings()['pdf']['style'] );
		$style = PdfStyle::normalize(
			array(
				'card_radius'     => '12.5',
				'options_striped' => '1',
				'label_bold'      => '0',
				'card_background' => '',
				'stripe_color'    => '#ABCDEF',
				'section_header'  => 'tab',
			)
		);
		$this->assertSame( 12.5, $style['card_radius'] );
		$this->assertTrue( $style['options_striped'] );
		$this->assertFalse( $style['label_bold'] );
		$this->assertSame( '', $style['card_background'] );
		$this->assertSame( 'tab', $style['section_header'] );
		$this->assertSame( PdfStyle::institutional(), PdfStyle::normalize( PdfStyle::institutional() ) );
	}

	public function test_style_presets_are_valid_and_distinct(): void {
		$presets = PdfStyle::presets();
		$this->assertSame( array( 'classic', 'institutional', 'minimal', 'modern' ), array_keys( $presets ) );
		$this->assertSame( PdfStyle::defaults(), $presets['classic']['values'] );
		$this->assertSame( PdfStyle::institutional(), $presets['institutional']['values'] );
		foreach ( $presets as $preset ) {
			$this->assertNotSame( '', $preset['label'] );
			$this->assertSame( $preset['values'], PdfStyle::normalize( $preset['values'] ) );
		}
		$this->assertSame( 'none', $presets['minimal']['values']['section_header'] );
		$this->assertSame( 'box', $presets['modern']['values']['input_style'] );
		$this->assertCount( 4, array_unique( array_map( static fn ( array $preset ): string => md5( (string) wp_json_encode( $preset['values'] ) ), $presets ) ) );
	}

	public function test_rejects_invalid_styles(): void {
		foreach ( array( array( 'card_radius' => 99 ), array( 'card_radius' => 'mucho' ), array( 'section_header' => 'otro' ), array( 'stripe_color' => '' ), array( 'card_border_color' => 'rojo' ), array( 'options_striped' => 'si' ) ) as $style ) {
			try {
				PdfStyle::normalize( $style );
				$this->fail( 'Se aceptó un estilo inválido: ' . wp_json_encode( $style ) );
			} catch ( \InvalidArgumentException $exception ) {
				$this->assertNotSame( '', $exception->getMessage() );
			}
		}
		$this->expectException( \InvalidArgumentException::class );
		PdfStyle::normalize( 'tab' );
	}

	public function test_compact_styles_change_the_drawing(): void {
		$pdf   = array(
			'template'        => 'enrollment',
			'page_format'     => 'japanese',
			'page_background' => 'none',
		);
		$entry = array( 'id' => 3, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' );
		$build = static function ( array $design ) use ( $entry ): string {
			$data                    = tbreg_test_form_data();
			$data['settings']['pdf'] = $design;
			return ( new RegistrationPdf() )->build( Form::fromArray( $data ), $entry, array( 'f_city' => 'bogota' ) );
		};
		$plain = $this->all_content( $build( $pdf ) );
		$style = array_merge(
			PdfStyle::institutional(),
			array(
				'card_background' => '#fafafa',
				'radio_shape'     => 'circle',
				'radio_mark_color' => '#00ff00',
				'stripe_color'    => '#0000ff',
			)
		);
		$styled = $this->all_content( $build( $pdf + array( 'style' => $style ) ) );
		$this->assertStringNotContainsString( '0.000 0.000 1.000 rg', $plain );
		$this->assertStringContainsString( '0.000 0.000 1.000 rg', $styled, 'Filas alternadas con el color configurado.' );
		$this->assertStringContainsString( 'q 0.000 1.000 0.000 rg', $styled, 'El radio elegido usa la marca de radio.' );
		$this->assertMatchesRegularExpression( '~q 0\.980 0\.980 0\.980 rg [^\n]* f Q~', $styled, 'Las cajas llevan el relleno configurado.' );
		$this->assertLessThan( strpos( $styled, 'q 0.702 0.071 0.122 rg' ), strpos( $styled, 'q 0.980 0.980 0.980 rg' ), 'El relleno de la caja queda debajo de su título.' );
	}

	public function test_rounded_box_draws_fill_and_stroke_or_nothing(): void {
		$pdf   = new PdfDocument();
		$pdf->page();
		$pages = ( new \ReflectionClass( PdfDocument::class ) )->getProperty( 'pages' );
		$pages->setAccessible( true );
		$pdf->rounded_box( 10, 10, 20, 20, 10, '1 0 0', '0 0 1', 1 );
		$pdf->rounded_box( 10, 10, 20, 20, 0, '', '', 1 );
		$mark = $pdf->mark();
		$pdf->rectangle( 0, 0, 5, 5, '0 1 0' );
		$pdf->insert_at( $mark, static fn ( PdfDocument $document ) => $document->rectangle( 0, 0, 5, 5, '0 0 0' ) );
		$content = $pages->getValue( $pdf )[0];
		$this->assertSame( 1, substr_count( $content, ' B Q' ), 'Relleno y borde a la vez; sin colores no se dibuja nada.' );
		$this->assertLessThan( strpos( $content, 'q 0 1 0 rg' ), strpos( $content, 'q 0 0 0 rg' ) );
	}

	public function test_rich_text_keeps_paragraphs_headings_and_lists(): void {
		$lines = PdfRichText::lines( '<h3>Horario</h3><p>Clases el <strong>lunes</strong>&nbsp;8.</p><ul><li>Cuaderno</li></ul><ol><li>Uno</li><li>Dos<br>sigue</li></ol><p><strong>Importante</strong></p><div>En div</div>' );
		$this->assertSame(
			array(
				array( 'text' => 'Horario', 'bold' => true, 'bullet' => '' ),
				array( 'text' => 'Clases el lunes 8.', 'bold' => false, 'bullet' => '' ),
				array( 'text' => 'Cuaderno', 'bold' => false, 'bullet' => '•' ),
				array( 'text' => 'Uno', 'bold' => false, 'bullet' => '1.' ),
				array( 'text' => 'Dos', 'bold' => false, 'bullet' => '2.' ),
				array( 'text' => 'sigue', 'bold' => false, 'bullet' => ' ' ),
				array( 'text' => 'Importante', 'bold' => true, 'bullet' => '' ),
				array( 'text' => 'En div', 'bold' => false, 'bullet' => '' ),
			),
			$lines
		);
		$this->assertSame( array(), PdfRichText::lines( '<p>&nbsp;</p>' ) );
		$this->assertSame( array( 'Título', 'línea' ), array_column( PdfRichText::lines( "## Título\n- línea" ), 'text' ) );
		$this->assertSame( PdfRichText::signature( PdfRichText::lines( '<p>Hola  mundo</p>' ) ), PdfRichText::signature( PdfRichText::lines( 'hola mundo' ) ) );
	}

	public function test_both_formats_print_enrollment_information_and_office_lines(): void {
		$entry = array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' );
		foreach ( array( 'japanese', 'letter' ) as $format ) {
			$count = function ( array $settings, array $pdf ) use ( $format, $entry ): int {
				$data             = tbreg_test_form_data();
				$data['settings'] = array_merge( $data['settings'] ?? array(), $settings );
				$data['settings']['pdf'] = array_merge( array( 'template' => 'enrollment', 'page_format' => $format, 'signatures' => '' ), $pdf );
				return substr_count( $this->all_content( ( new RegistrationPdf() )->build( Form::fromArray( $data ), $entry, array() ) ), ' Tj ' );
			};
			$base = $count( array(), array() );
			$info = $count(
				array(
					'learning_logistics_html'    => '<p>Logística uno</p><p>Logística dos</p>',
					'enrollment_conditions_html' => '<ul><li>Condición</li></ul>',
				),
				array()
			);
			// Dos párrafos + una línea con viñeta (viñeta y texto) + dos títulos de caja.
			$this->assertGreaterThanOrEqual( $base + 6, $info, $format );
			if ( 'japanese' === $format ) {
				$this->assertSame( $base + 4, $count( array(), array( 'office_fields' => "Recibo\nValor" ) ), $format );
				// Un texto repetido en la introducción y las condiciones del PDF se imprime una vez.
				$this->assertSame( $count( array(), array( 'intro' => 'Igual' ) ), $count( array(), array( 'intro' => 'Igual', 'terms' => 'Igual' ) ) );
			}
		}
	}

	public function test_long_compact_cards_continue_on_the_next_page_below_the_letterhead(): void {
		$image = imagecreatetruecolor( 612, 792 );
		imagefill( $image, 0, 0, imagecolorallocate( $image, 255, 255, 255 ) );
		imagefilledrectangle( $image, 0, 0, 611, 119, imagecolorallocate( $image, 200, 20, 30 ) );
		imagefilledrectangle( $image, 100, 300, 500, 500, imagecolorallocate( $image, 250, 225, 225 ) );
		ob_start();
		imagejpeg( $image, null, 95 );
		$jpeg = (string) ob_get_clean();
		imagedestroy( $image );
		$this->assertEqualsWithDelta( 120.0, PdfDesign::letterhead_bottom( $jpeg, 792 ), 8.0 );
		$this->assertSame( 0.0, PdfDesign::letterhead_bottom( '', 792 ) );
		$data             = tbreg_test_form_data();
		$data['settings']['enrollment_conditions_html'] = str_repeat( '<p>Una condición larga que ocupa espacio en la página del formato impreso.</p>', 140 );
		$data['settings']['pdf'] = array( 'template' => 'enrollment', 'page_format' => 'japanese' );
		$pdf = ( new RegistrationPdf() )->build( Form::fromArray( $data ), array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array() );
		preg_match( '~/Count (\d+)~', $pdf, $pages );
		$this->assertGreaterThanOrEqual( 3, (int) $pages[1] );
		// Cada página vuelve a dibujar la banda de título de la caja que continúa.
		$this->assertGreaterThanOrEqual( (int) $pages[1], substr_count( $this->all_content( $pdf ), '0.702 0.071 0.122 rg' ) - substr_count( $this->all_content( $this->blank_compact() ), '0.702 0.071 0.122 rg' ) );
	}

	public function test_compact_prints_fields_placed_before_the_first_heading(): void {
		$count = function ( array $fields ): int {
			$data                    = tbreg_test_form_data();
			$data['fields']          = $fields;
			$data['settings']['pdf'] = array( 'template' => 'enrollment', 'page_format' => 'japanese', 'signatures' => '' );
			$entry                   = array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' );
			return substr_count( $this->all_content( ( new RegistrationPdf() )->build( Form::fromArray( $data ), $entry, array() ) ), ' Tj ' );
		};
		$text    = array( 'key' => 'f_before', 'type' => 'text', 'label' => 'Antes' );
		$choice  = array( 'key' => 'f_pick', 'type' => 'radio', 'label' => 'Curso', 'options' => array( array( 'value' => 'a', 'label' => 'A' ), array( 'value' => 'b', 'label' => 'B' ) ) );
		$heading = array( 'key' => 'f_head', 'type' => 'heading', 'label' => 'Sección' );
		$after   = array( 'key' => 'f_after', 'type' => 'text', 'label' => 'Después' );
		// Título de caja «Datos de la inscripción», etiqueta del texto, título del grupo y dos opciones.
		$this->assertGreaterThanOrEqual( $count( array( $heading, $after ) ) + 5, $count( array( $text, $choice, $heading, $after ) ) );
	}

	public function test_group_spacing_separates_option_titles_from_their_options_and_from_each_other(): void {
		$positions = function ( float $gap, float $spacing ): array {
			$data                    = tbreg_test_form_data();
			$options                 = array( array( 'value' => 'a', 'label' => 'A' ), array( 'value' => 'b', 'label' => 'B' ) );
			$data['fields']          = array(
				array( 'key' => 'f_head', 'type' => 'heading', 'label' => 'Programa' ),
				array( 'key' => 'f_one', 'type' => 'radio', 'label' => 'Curso', 'options' => $options ),
				array( 'key' => 'f_two', 'type' => 'radio', 'label' => 'Nivel', 'options' => $options ),
			);
			$data['settings']['pdf'] = array(
				'template'    => 'enrollment',
				'page_format' => 'japanese',
				'signatures'  => '',
				'style'       => array(
					'group_title_gap' => $gap,
					'group_spacing'   => $spacing,
				),
			);
			$pdf = ( new RegistrationPdf() )->build( Form::fromArray( $data ), array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array() );
			preg_match_all( '~ ([\d.]+) Tm <~', $this->all_content( $pdf ), $matches );
			return array_map( 'floatval', $matches[1] );
		};
		$plain  = $positions( 0, 0 );
		$spaced = $positions( 5, 7 );
		$this->assertCount( count( $plain ), $spaced );
		$shifts = array_values( array_unique( array_map( static fn ( float $a, float $b ): string => sprintf( '%.0F', $a - $b ), $plain, $spaced ) ) );
		sort( $shifts );
		// Opciones del primer grupo bajan 5; el título del segundo, 5 + 7; sus opciones, 5 + 7 + 5.
		$this->assertSame( array( '0', '5', '12', '17' ), $shifts );
	}

	public function test_truetype_reader_matches_bundled_metrics_and_rejects_unusable_fonts(): void {
		$bytes   = (string) file_get_contents( TBREG_PATH . 'assets/fonts/DejaVuSans.ttf' );
		$font    = TrueTypeFont::parse( $bytes );
		$metrics = json_decode( (string) file_get_contents( TBREG_PATH . 'assets/fonts/DejaVuSans-metrics.json' ), true );
		$this->assertSame( 'DejaVuSans', $font['name'] );
		$this->assertSame( $metrics['bbox'], $font['bbox'] );
		$this->assertSame( $metrics['ascent'], $font['ascent'] );
		$this->assertCount( count( $metrics['chars'] ), $font['chars'] );
		foreach ( array( 'A', 'ñ', 'É', '€' ) as $char ) {
			$this->assertSame( $metrics['chars'][ mb_ord( $char ) ][0], $font['chars'][ mb_ord( $char ) ][0] );
			$this->assertEqualsWithDelta( $metrics['chars'][ mb_ord( $char ) ][1], $font['chars'][ mb_ord( $char ) ][1], 1 );
		}
		$restricted = $bytes;
		$count      = unpack( 'n', substr( $bytes, 4, 2 ) )[1];
		for ( $index = 0; $index < $count; $index++ ) {
			if ( 'OS/2' === substr( $bytes, 12 + 16 * $index, 4 ) ) {
				$offset                    = unpack( 'N', substr( $bytes, 12 + 16 * $index + 8, 4 ) )[1];
				$restricted[ $offset + 9 ] = "\x02";
			}
		}
		foreach ( array( 'OTTO' . substr( $bytes, 4 ), 'no es una fuente', $restricted ) as $invalid ) {
			try {
				TrueTypeFont::parse( $invalid );
				$this->fail( 'Se aceptó una fuente que no se puede incrustar.' );
			} catch ( \InvalidArgumentException $exception ) {
				$this->assertNotSame( '', $exception->getMessage() );
			}
		}
	}

	public function test_custom_font_is_embedded_and_missing_characters_fall_back_to_the_bundled_font(): void {
		$font = TrueTypeFont::parse( (string) file_get_contents( TBREG_PATH . 'assets/fonts/DejaVuSans.ttf' ) );
		unset( $font['chars'][ mb_ord( 'Ñ' ) ] );
		$font['name'] = 'MiFuente';
		$pdf          = new PdfDocument();
		$pdf->page();
		$name = $pdf->add_font( $font );
		$this->assertSame( 'F2', $name );
		$pdf->text( 'AÑO', 20, 40, 18, '0 0 0', false, $name );
		$bytes   = $pdf->bytes();
		$content = $this->all_content( $bytes );
		$this->assertSame( array( 'F2', 'F1', 'F2' ), array_map( static fn ( array $match ): string => $match[1], array_slice( preg_match_all( '~BT /(F\d) 18\.00 Tf~', $content, $matches, PREG_SET_ORDER ) ? $matches : array(), 0 ) ) );
		$this->assertMatchesRegularExpression( '~/BaseFont /[A-Z]{6}\+MiFuente~', $bytes );
		// Solo se incrustan los glifos usados: mucho menos que la fuente completa.
		preg_match_all( '~/Length1 (\d+)~', $bytes, $lengths );
		$this->assertLessThan( 60000, min( array_map( 'intval', $lengths[1] ) ) );
		$this->assertGreaterThan( 600000, max( array_map( 'intval', $lengths[1] ) ) );
		$this->assertMatchesRegularExpression( '~/Font << /F1 \d+ 0 R /F2 \d+ 0 R >>~', $bytes );
		// Una fuente registrada pero sin texto no se incrusta.
		$unused = new PdfDocument();
		$unused->page();
		$unused->add_font( $font );
		$unused->text( 'Hola', 20, 40 );
		$this->assertStringNotContainsString( 'MiFuente', $unused->bytes() );
	}

	public function test_title_appearance_settings_are_validated(): void {
		$design = PdfDesign::normalize( array( 'title_size' => 24, 'title_color' => '#AABBCC', 'title_bold' => false, 'title_uppercase' => false ) );
		$this->assertSame( 24, $design['title_size'] );
		$this->assertSame( '#aabbcc', $design['title_color'] );
		$this->assertSame( '', PdfDesign::normalize( array() )['title_color'] );
		$this->assertTrue( PdfDesign::normalize( array() )['title_uppercase'] );
		foreach ( array( array( 'title_size' => 13 ), array( 'title_size' => '20' ), array( 'title_color' => 'rojo' ), array( 'title_bold' => '1' ), array( 'title_font_id' => -1 ) ) as $invalid ) {
			try {
				PdfDesign::normalize( $invalid );
				$this->fail( 'Se aceptó un ajuste de título inválido: ' . wp_json_encode( $invalid ) );
			} catch ( \InvalidArgumentException $exception ) {
				$this->assertNotSame( '', $exception->getMessage() );
			}
		}
		// Tamaño y mayúsculas cambian el texto dibujado en ambos formatos.
		foreach ( array( 'japanese', 'letter' ) as $format ) {
			$data                    = tbreg_test_form_data();
			$data['settings']['pdf'] = array(
				'template'        => 'enrollment',
				'page_format'     => $format,
				'title'           => 'Mi Título',
				'title_size'      => 28,
				'title_uppercase' => false,
			);
			$content                 = $this->all_content( ( new RegistrationPdf() )->build( Form::fromArray( $data ), array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array() ) );
			$this->assertStringContainsString( 'BT /F1 28.00 Tf', $content, $format );
		}
	}

	public function test_header_label_prints_the_chosen_option_with_its_mapping_position_and_size(): void {
		$options = array( array( 'value' => 'ja', 'label' => 'Japonés' ), array( 'value' => 'ko', 'label' => 'Coreano' ), array( 'value' => 'zh', 'label' => 'Mandarín' ) );
		$data    = tbreg_test_form_data();
		$data['fields'] = array(
			array( 'key' => 'f_course', 'type' => 'radio', 'label' => 'Curso', 'options' => $options ),
			array( 'key' => 'f_days', 'type' => 'checkbox', 'label' => 'Días', 'options' => array( array( 'value' => 'l', 'label' => 'Lunes' ), array( 'value' => 's', 'label' => 'Sábado' ) ) ),
		);
		$design = PdfDesign::normalize(
			array(
				'template'     => 'enrollment',
				'header_field' => 'f_course',
				'header_map'   => "japonés = Japonés 日本語\nzh=Chino 中文\nmal formada",
			)
		);
		$form   = Form::fromArray( $data );
		$this->assertSame( 'Japonés 日本語', PdfHeaderLabel::resolve( $form, $design, array( 'f_course' => 'ja' ) ) );
		$this->assertSame( 'Chino 中文', PdfHeaderLabel::resolve( $form, $design, array( 'f_course' => 'zh' ) ) );
		$this->assertSame( 'Coreano', PdfHeaderLabel::resolve( $form, $design, array( 'f_course' => 'ko' ) ) );
		$this->assertSame( '', PdfHeaderLabel::resolve( $form, $design, array() ) );
		$this->assertSame( '', PdfHeaderLabel::resolve( $form, array( 'header_field' => 'f_missing' ) + $design, array( 'f_missing' => 'x' ) ) );
		$this->assertSame( 'Lunes · Sábado', PdfHeaderLabel::resolve( $form, array( 'header_field' => 'f_days' ) + $design, array( 'f_days' => array( 'l', 's' ) ) ) );
		foreach ( array( 'japanese', 'letter' ) as $format ) {
			$build = function ( array $extra, array $values ) use ( $data, $format ): string {
				$data['settings']['pdf'] = array_merge(
					array(
						'template'      => 'enrollment',
						'page_format'   => $format,
						'header_field'  => 'f_course',
						'header_size'   => 32,
						'header_top'    => 70,
						'header_margin' => 50,
					),
					$extra
				);
				return $this->all_content( ( new RegistrationPdf() )->build( Form::fromArray( $data ), array( 'id' => 9, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), $values ) );
			};
			$content = $build( array(), array( 'f_course' => 'ko' ) );
			$this->assertMatchesRegularExpression( '~BT /F\d 32\.00 Tf 1\.000 1\.000 1\.000 rg 0 Tr 1 0 0 1 50\.00 722\.00 Tm~', $content, $format );
			$this->assertStringNotContainsString( '32.00 Tf', $build( array(), array() ), $format );
			$right = $build( array( 'header_alignment' => 'right', 'header_color' => '#000000' ), array( 'f_course' => 'ko' ) );
			$this->assertMatchesRegularExpression( '~BT /F\d 32\.00 Tf 0\.000 0\.000 0\.000 rg 0 Tr 1 0 0 1 (\d+\.\d+) 722\.00 Tm~', $right, $format );
		}
		foreach ( array( array( 'header_top' => 401 ), array( 'header_margin' => 201 ), array( 'header_alignment' => 'justify' ), array( 'header_field' => 'f bad' ), array( 'header_size' => 15 ) ) as $invalid ) {
			try {
				PdfDesign::normalize( $invalid );
				$this->fail( 'Se aceptó un ajuste de encabezado inválido: ' . wp_json_encode( $invalid ) );
			} catch ( \InvalidArgumentException $exception ) {
				$this->assertNotSame( '', $exception->getMessage() );
			}
		}
	}

	public function test_watermark_must_be_boolean(): void {
		$this->expectException( \InvalidArgumentException::class );
		PdfDesign::normalize( array( 'watermark' => '1' ) );
	}

	/**
	 * Todos los streams comprimidos que se pueden descomprimir, en orden.
	 */
	private function blank_compact(): string {
		$data                    = tbreg_test_form_data();
		$data['settings']['pdf'] = array( 'template' => 'enrollment', 'page_format' => 'japanese' );
		return ( new RegistrationPdf() )->build( Form::fromArray( $data ), array( 'id' => 0, 'created_at' => '2026-10-21 10:00:00', 'status' => 'confirmed' ), array() );
	}

	private function all_content( string $pdf ): string {
		preg_match_all( "~<< /Length (\d+) /Filter /FlateDecode>>\nstream\n~", $pdf, $matches, PREG_OFFSET_CAPTURE );
		$content = '';
		foreach ( $matches[0] as $index => $match ) {
			$content .= (string) @gzuncompress( substr( $pdf, $match[1] + strlen( $match[0] ), (int) $matches[1][ $index ][0] ) );
		}
		return $content;
	}

	/**
	 * Primer stream de contenido de página comprimido.
	 */
	private function content( string $pdf ): string {
		preg_match_all( "~<< /Length (\d+) /Filter /FlateDecode>>\nstream\n~", $pdf, $matches, PREG_OFFSET_CAPTURE );
		$match = $matches[0][0];
		return substr( $pdf, $match[1] + strlen( $match[0] ), (int) $matches[1][0][0] );
	}
}
