<?php
/**
 * Estilos gráficos del formato carta amplio.
 *
 * @package ToolsBoxRegistros
 */

declare(strict_types=1);

namespace Codwelt\ToolsBoxRegistros\Export;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Define, valida y describe los estilos configurables del PDF compacto.
 *
 * Cada estilo es de tipo color (#rrggbb o vacío para heredar / sin relleno),
 * número con rango, booleano o lista cerrada de opciones. Los valores por
 * defecto reproducen el diseño anterior para no alterar formularios guardados.
 */
final class PdfStyle {
	/**
	 * Esquema de los estilos: tipo, valor por defecto y restricciones.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function schema(): array {
		return array(
			// Secciones (tarjetas).
			'section_header'           => array(
				'type'    => 'choice',
				'default' => 'band',
				'choices' => array( 'band', 'tab', 'none' ),
			),
			'section_title_background' => array(
				'type'    => 'color',
				'default' => '',
			),
			'section_title_color'      => array(
				'type'     => 'color',
				'default'  => '#ffffff',
				'required' => true,
			),
			'section_title_size'       => array(
				'type'    => 'number',
				'default' => 8.5,
				'min'     => 6,
				'max'     => 16,
			),
			'section_title_uppercase'  => array(
				'type'    => 'bool',
				'default' => true,
			),
			'section_title_alignment'  => array(
				'type'    => 'choice',
				'default' => 'inherit',
				'choices' => array( 'inherit', 'left', 'center', 'right' ),
			),
			'section_title_radius'     => array(
				'type'    => 'number',
				'default' => 5,
				'min'     => 0,
				'max'     => 20,
			),
			'card_border_color'        => array(
				'type'    => 'color',
				'default' => '',
			),
			'card_border_width'        => array(
				'type'    => 'number',
				'default' => 0.7,
				'min'     => 0,
				'max'     => 4,
			),
			'card_radius'              => array(
				'type'    => 'number',
				'default' => 5,
				'min'     => 0,
				'max'     => 30,
			),
			'card_background'          => array(
				'type'    => 'color',
				'default' => '',
			),
			'card_padding_x'           => array(
				'type'    => 'number',
				'default' => 10,
				'min'     => 0,
				'max'     => 40,
			),
			'card_padding_y'           => array(
				'type'    => 'number',
				'default' => 8,
				'min'     => 0,
				'max'     => 40,
			),
			'card_gap'                 => array(
				'type'    => 'number',
				'default' => 10,
				'min'     => 0,
				'max'     => 40,
			),
			// Títulos de los grupos de opciones.
			'group_title_background'   => array(
				'type'    => 'color',
				'default' => '',
			),
			'group_title_color'        => array(
				'type'     => 'color',
				'default'  => '#ffffff',
				'required' => true,
			),
			'group_title_width'        => array(
				'type'    => 'choice',
				'default' => 'fit',
				'choices' => array( 'fit', 'full' ),
			),
			'group_title_radius'       => array(
				'type'    => 'number',
				'default' => 0,
				'min'     => 0,
				'max'     => 10,
			),
			'group_title_alignment'    => array(
				'type'    => 'choice',
				'default' => 'inherit',
				'choices' => array( 'inherit', 'left', 'center', 'right' ),
			),
			'group_title_gap'          => array(
				'type'    => 'number',
				'default' => 0,
				'min'     => 0,
				'max'     => 30,
			),
			'group_spacing'            => array(
				'type'    => 'number',
				'default' => 0,
				'min'     => 0,
				'max'     => 40,
			),
			// Campos de texto.
			'input_style'              => array(
				'type'    => 'choice',
				'default' => 'underline',
				'choices' => array( 'underline', 'inline', 'box' ),
			),
			'input_label_position'     => array(
				'type'    => 'choice',
				'default' => 'above',
				'choices' => array( 'above', 'inline' ),
			),
			'label_color'              => array(
				'type'     => 'color',
				'default'  => '#1a1a1a',
				'required' => true,
			),
			'label_size'               => array(
				'type'    => 'number',
				'default' => 7.5,
				'min'     => 5,
				'max'     => 14,
			),
			'label_uppercase'          => array(
				'type'    => 'bool',
				'default' => true,
			),
			'label_bold'               => array(
				'type'    => 'bool',
				'default' => true,
			),
			'value_color'              => array(
				'type'     => 'color',
				'default'  => '#1a1a1a',
				'required' => true,
			),
			'input_line_color'         => array(
				'type'     => 'color',
				'default'  => '#6b6b6b',
				'required' => true,
			),
			'input_line_width'         => array(
				'type'    => 'number',
				'default' => 0.65,
				'min'     => 0.1,
				'max'     => 3,
			),
			'input_background'         => array(
				'type'    => 'color',
				'default' => '',
			),
			'input_radius'             => array(
				'type'    => 'number',
				'default' => 0,
				'min'     => 0,
				'max'     => 12,
			),
			// Casillas y opciones.
			'checkbox_size'            => array(
				'type'    => 'number',
				'default' => 9,
				'min'     => 6,
				'max'     => 16,
			),
			'checkbox_border_color'    => array(
				'type'     => 'color',
				'default'  => '#1a1a1a',
				'required' => true,
			),
			'checkbox_border_width'    => array(
				'type'    => 'number',
				'default' => 0.75,
				'min'     => 0.1,
				'max'     => 3,
			),
			'checkbox_radius'          => array(
				'type'    => 'number',
				'default' => 0,
				'min'     => 0,
				'max'     => 8,
			),
			'checkbox_background'      => array(
				'type'    => 'color',
				'default' => '',
			),
			'checkbox_mark_color'      => array(
				'type'    => 'color',
				'default' => '',
			),
			'checkbox_position'        => array(
				'type'    => 'choice',
				'default' => 'before',
				'choices' => array( 'before', 'after' ),
			),
			'radio_shape'              => array(
				'type'    => 'choice',
				'default' => 'square',
				'choices' => array( 'square', 'circle' ),
			),
			'radio_border_color'       => array(
				'type'    => 'color',
				'default' => '',
			),
			'radio_mark_color'         => array(
				'type'    => 'color',
				'default' => '',
			),
			'option_text_color'        => array(
				'type'     => 'color',
				'default'  => '#1a1a1a',
				'required' => true,
			),
			'option_size'              => array(
				'type'    => 'number',
				'default' => 8.5,
				'min'     => 6,
				'max'     => 14,
			),
			'option_row_height'        => array(
				'type'    => 'number',
				'default' => 15,
				'min'     => 10,
				'max'     => 30,
			),
			'options_striped'          => array(
				'type'    => 'bool',
				'default' => false,
			),
			'stripe_color'             => array(
				'type'     => 'color',
				'default'  => '#ececec',
				'required' => true,
			),
			// Texto general, fecha y foto.
			'text_color'               => array(
				'type'     => 'color',
				'default'  => '#1a1a1a',
				'required' => true,
			),
			'text_size'                => array(
				'type'    => 'number',
				'default' => 8.5,
				'min'     => 6,
				'max'     => 14,
			),
			'muted_color'              => array(
				'type'     => 'color',
				'default'  => '#616161',
				'required' => true,
			),
			'date_style'               => array(
				'type'    => 'choice',
				'default' => 'line',
				'choices' => array( 'line', 'box' ),
			),
			'photo_border_color'       => array(
				'type'     => 'color',
				'default'  => '#6b6b6b',
				'required' => true,
			),
			'photo_radius'             => array(
				'type'    => 'number',
				'default' => 5,
				'min'     => 0,
				'max'     => 20,
			),
			'info_alignment'           => array(
				'type'    => 'choice',
				'default' => 'inherit',
				'choices' => array( 'inherit', 'left', 'justify', 'center' ),
			),
			'info_text_size'           => array(
				'type'    => 'number',
				'default' => 0,
				'min'     => 0,
				'max'     => 14,
			),
			'info_line_height'         => array(
				'type'    => 'number',
				// 0 = automático (tamaño + 2,5 pt, como antes); de 1,0 a 2,0 = proporción del tamaño.
				'default' => 0,
				'min'     => 0,
				'max'     => 2.0,
			),
			'info_paragraph_gap'       => array(
				'type'    => 'number',
				'default' => 0,
				'min'     => 0,
				'max'     => 20,
			),
			'text_card_border_color'   => array(
				'type'    => 'color',
				'default' => '',
			),
			'text_card_border_width'   => array(
				'type'    => 'number',
				'default' => 0,
				'min'     => 0,
				'max'     => 4,
			),
		);
	}

	/**
	 * Estilos por defecto, idénticos al diseño anterior a esta configuración.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array_map( static fn ( array $spec ): mixed => 'number' === $spec['type'] ? (float) $spec['default'] : $spec['default'], self::schema() );
	}

	/**
	 * Preajuste de formato institucional: pestañas centradas, campos en línea,
	 * casillas a la derecha del texto y filas alternadas.
	 *
	 * @return array<string,mixed>
	 */
	public static function institutional(): array {
		return self::normalize( self::institutional_values() );
	}

	/**
	 * Estilos de partida que el editor ofrece como tarjetas.
	 *
	 * @return array<string,array{label:string,description:string,values:array<string,mixed>}>
	 */
	public static function presets(): array {
		$rounded = array(
			'card_radius'          => 10,
			'section_title_radius' => 4,
			'photo_radius'         => 10,
			'checkbox_radius'      => 1.5,
		);
		$square  = array(
			'card_radius'          => 0,
			'section_title_radius' => 0,
			'photo_radius'         => 0,
			'checkbox_radius'      => 0,
			'input_radius'         => 0,
			'group_title_radius'   => 0,
		);
		return array(
			'classic'       => array(
				'label'       => __( 'Clásico', 'toolsbox-registros' ),
				'description' => __( 'Banda de color en cada sección y línea bajo cada dato.', 'toolsbox-registros' ),
				'values'      => self::defaults(),
			),
			'institutional' => array(
				'label'       => __( 'Institucional', 'toolsbox-registros' ),
				'description' => __( 'Títulos en pestaña, esquinas redondeadas, casillas al final y filas alternadas.', 'toolsbox-registros' ),
				'values'      => self::institutional(),
			),
			'minimal'       => array(
				'label'       => __( 'Minimalista', 'toolsbox-registros' ),
				'description' => __( 'Sin bandas de color, bordes grises finos y esquinas rectas.', 'toolsbox-registros' ),
				'values'      => self::normalize(
					array_merge(
						self::defaults(),
						$square,
						array(
							'section_header'     => 'none',
							'card_border_color'  => '#bdbdbd',
							'card_border_width'  => 0.7,
							'input_line_color'   => '#9e9e9e',
							'label_color'        => '#555555',
							'photo_border_color' => '#bdbdbd',
						)
					)
				),
			),
			'modern'        => array(
				'label'       => __( 'Moderno', 'toolsbox-registros' ),
				'description' => __( 'Cajas con fondo suave sin borde, datos en recuadro y radios circulares.', 'toolsbox-registros' ),
				'values'      => self::normalize(
					array_merge(
						self::defaults(),
						$rounded,
						array(
							'section_header'        => 'band',
							'card_border_width'     => 0,
							'card_background'       => '#f3f5f8',
							'card_padding_x'        => 14,
							'card_padding_y'        => 12,
							'card_gap'              => 16,
							'group_title_width'     => 'full',
							'group_title_radius'    => 3,
							'input_style'           => 'box',
							'input_background'      => '#ffffff',
							'input_line_color'      => '#c3c9d2',
							'input_line_width'      => 0.6,
							'input_radius'          => 3,
							'label_bold'            => true,
							'label_uppercase'       => false,
							'label_color'           => '#4a5160',
							'checkbox_border_color' => '#8a94a3',
							'checkbox_background'   => '#ffffff',
							'radio_shape'           => 'circle',
							'option_row_height'     => 19,
						)
					)
				),
			),
		);
	}

	/**
	 * Valores sin normalizar del preajuste institucional.
	 *
	 * @return array<string,mixed>
	 */
	private static function institutional_values(): array {
		return array_merge(
			self::defaults(),
			array(
				'section_header'           => 'tab',
				'section_title_background' => '',
				'section_title_size'       => 8.5,
				'section_title_radius'     => 4,
				'card_border_color'        => '#8c8c8c',
				'card_border_width'        => 1.2,
				'card_radius'              => 10,
				'card_background'          => '',
				'card_padding_x'           => 10,
				'card_padding_y'           => 10,
				'card_gap'                 => 12,
				'group_title_background'   => '',
				'group_title_width'        => 'full',
				'group_title_radius'       => 0,
				'group_title_alignment'    => 'left',
				'input_style'              => 'inline',
				'input_label_position'     => 'inline',
				'label_color'              => '#333333',
				'label_size'               => 7.5,
				'label_uppercase'          => true,
				'label_bold'               => false,
				'input_line_color'         => '#333333',
				'input_line_width'         => 0.75,
				'checkbox_size'            => 11,
				'checkbox_border_color'    => '#333333',
				'checkbox_border_width'    => 0.9,
				'checkbox_radius'          => 1.5,
				'checkbox_background'      => '#ffffff',
				'checkbox_position'        => 'after',
				'radio_shape'              => 'square',
				'option_text_color'        => '#333333',
				'option_size'              => 8,
				'option_row_height'        => 17,
				'options_striped'          => true,
				'stripe_color'             => '#e6e6e6',
				'text_color'               => '#262626',
				'date_style'               => 'box',
				'photo_border_color'       => '#8c8c8c',
				'photo_radius'             => 10,
			)
		);
	}

	/**
	 * Valida los estilos guardados. Acepta números en texto y '0'/'1' para los
	 * booleanos, porque llegan así desde el formulario del administrador.
	 *
	 * @param mixed $raw Estilos recibidos.
	 * @return array<string,mixed>
	 * @throws \InvalidArgumentException Si un valor no cumple su esquema.
	 */
	public static function normalize( mixed $raw ): array {
		if ( null === $raw ) {
			$raw = array();
		}
		if ( ! is_array( $raw ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Los estilos del PDF no son válidos.', 'toolsbox-registros' ) );
		}
		$result = array();
		foreach ( self::schema() as $name => $spec ) {
			$value = $raw[ $name ] ?? $spec['default'];
			switch ( $spec['type'] ) {
				case 'bool':
					if ( ! in_array( $value, array( true, false, '1', '0', 1, 0 ), true ) ) {
						throw new \InvalidArgumentException( esc_html__( 'Una opción de estilo del PDF no es válida.', 'toolsbox-registros' ) );
					}
					$value = true === $value || '1' === $value || 1 === $value;
					break;
				case 'number':
					if ( ! is_int( $value ) && ! is_float( $value ) && ! ( is_string( $value ) && is_numeric( trim( $value ) ) ) ) {
						throw new \InvalidArgumentException( esc_html__( 'Los tamaños y espacios del estilo del PDF deben ser números.', 'toolsbox-registros' ) );
					}
					$value = round( (float) $value, 2 );
					if ( $value < $spec['min'] || $value > $spec['max'] ) {
						throw new \InvalidArgumentException(
							esc_html(
								sprintf(
									/* translators: 1: Mínimo permitido. 2: Máximo permitido. */
									__( 'Un tamaño del estilo del PDF está fuera del rango permitido (%1$s a %2$s).', 'toolsbox-registros' ),
									(string) $spec['min'],
									(string) $spec['max']
								)
							)
						);
					}
					break;
				case 'choice':
					if ( ! is_string( $value ) || ! in_array( $value, $spec['choices'], true ) ) {
						throw new \InvalidArgumentException( esc_html__( 'Una opción de estilo del PDF no es válida.', 'toolsbox-registros' ) );
					}
					break;
				default:
					if ( ! is_string( $value ) ) {
						throw new \InvalidArgumentException( esc_html__( 'Los colores del estilo del PDF no son válidos.', 'toolsbox-registros' ) );
					}
					$value = trim( $value );
					if ( '' === $value && empty( $spec['required'] ) ) {
						break;
					}
					$value = (string) sanitize_hex_color( $value );
					if ( 7 !== strlen( $value ) ) {
						throw new \InvalidArgumentException( esc_html__( 'Los colores del estilo del PDF no son válidos.', 'toolsbox-registros' ) );
					}
			}
			$result[ $name ] = $value;
		}
		return $result;
	}
}
