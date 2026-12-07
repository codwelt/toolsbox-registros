<?php
/**
 * Esquema inmutable de un campo.
 *
 * @package ToolsBoxRegistros
 */

declare(strict_types=1);

namespace Codwelt\ToolsBoxRegistros\Domain;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Valida y normaliza la definición de un campo.
 */
final class Field {
	public const TYPES = array( 'text', 'email', 'tel', 'number', 'textarea', 'select', 'radio', 'checkbox', 'date', 'time', 'url', 'document', 'consent', 'heading', 'hidden', 'photo' );

	/**
	 * Definición normalizada.
	 *
	 * @var array<string,mixed>
	 */
	private array $data;

	/**
	 * Inicializa los datos de la instancia.
	 *
	 * @param array<string,mixed> $data Definición validada.
	 */
	private function __construct( array $data ) {
		$this->data = $data;
	}

	/**
	 * Construye la entidad y valida los datos recibidos.
	 *
	 * @param array<string,mixed> $data Definición recibida.
	 * @return self
	 * @throws \InvalidArgumentException Si el esquema no es válido.
	 */
	public static function fromArray( array $data ): self {
		$key         = $data['key'] ?? '';
		$type        = $data['type'] ?? '';
		$pdf_present = array_key_exists( 'pdf', $data );
		if ( ! is_string( $key ) || ! preg_match( '/^[a-z0-9_]{3,64}$/D', $key ) ) {
			throw new \InvalidArgumentException( __( 'El identificador del campo no es válido.', 'toolsbox-registros' ) );
		}
		if ( ! is_string( $type ) || ! preg_match( '/^[a-z][a-z0-9_]{0,31}$/D', $type ) ) {
			throw new \InvalidArgumentException( __( 'El tipo de campo no es válido.', 'toolsbox-registros' ) );
		}
		$custom = in_array( $type, self::TYPES, true ) ? null : ( new FieldTypeRegistry() )->get( $type );
		if ( null === $custom ) {
			if ( ! in_array( $type, array( 'text', 'tel', 'document', 'textarea', 'email', 'url', 'number' ), true ) ) {
				$data['placeholder'] = '';
			}
			$roles = array(
				'text'     => array( 'name', 'document' ),
				'textarea' => array( 'name' ),
				'email'    => array( 'email' ),
				'document' => array( 'document' ),
			);
			if ( ! in_array( $data['role'] ?? null, $roles[ $type ] ?? array(), true ) ) {
				$data['role'] = null;
			}
			if ( in_array( $type, array( 'heading', 'hidden' ), true ) ) {
				$data['required'] = false;
			}
			if ( 'photo' === $type ) {
				$data['default'] = ''; }
			if ( 'consent' === $type ) {
				$data['required'] = true;
				$data['default']  = '';
			}
			if ( 'heading' === $type ) {
				$data['default'] = '';
				$data['width']   = 'full';
			}
			if ( 'hidden' !== $type ) {
				$data['query_param'] = '';
			}
			if ( isset( $data['validation'] ) && is_array( $data['validation'] ) ) {
				foreach ( array( 'min', 'max', 'minlength', 'maxlength', 'pattern' ) as $limit ) {
					$allowed = str_contains( $limit, 'length' ) ? in_array( $type, array( 'text', 'tel', 'document', 'textarea', 'email', 'url' ), true ) : ( 'pattern' === $limit ? in_array( $type, array( 'text', 'tel', 'document' ), true ) : in_array( $type, array( 'number', 'date', 'time' ), true ) );
					if ( ! $allowed ) {
						$data['validation'][ $limit ] = null;
					}
				}
			}
		}

		$result = array(
			'key'  => $key,
			'type' => $type,
		);
		foreach ( array( 'label', 'placeholder', 'help', 'css_class' ) as $name ) {
			$value = $data[ $name ] ?? '';
			if ( ! is_string( $value ) ) {
				throw new \InvalidArgumentException( __( 'Los textos del campo deben ser cadenas.', 'toolsbox-registros' ) );
			}
			$result[ $name ] = 'help' === $name ? sanitize_textarea_field( $value ) : sanitize_text_field( $value );
		}
		if ( '' === $result['label'] ) {
			throw new \InvalidArgumentException( __( 'Todos los campos necesitan una etiqueta.', 'toolsbox-registros' ) );
		}
		$result['css_class'] = implode( ' ', array_filter( array_map( 'sanitize_html_class', preg_split( '/\s+/', $result['css_class'] ) ) ) );
		foreach ( array( 'required', 'archived' ) as $name ) {
			$value = $data[ $name ] ?? false;
			if ( ! is_bool( $value ) ) {
				throw new \InvalidArgumentException( __( 'Las opciones de obligatorio y archivado deben ser booleanas.', 'toolsbox-registros' ) );
			}
			$result[ $name ] = $value;
		}
		$result['width'] = $data['width'] ?? 'full';
		$query_param     = $data['query_param'] ?? '';
		if ( ! is_string( $query_param ) || ( '' !== $query_param && ( 'hidden' !== $type || ! preg_match( '/^[a-zA-Z0-9_-]{1,64}$/D', $query_param ) ) ) ) {
			throw new \InvalidArgumentException( __( 'El parámetro de URL del campo oculto no es válido.', 'toolsbox-registros' ) );
		}
		$result['query_param'] = $query_param;
		$result['role']        = $data['role'] ?? null;
		if ( ! in_array( $result['width'], array( 'full', 'half', 'third' ), true ) || ! in_array( $result['role'], array( null, 'email', 'document', 'name' ), true ) ) {
			throw new \InvalidArgumentException( __( 'El ancho o el rol del campo no es válido.', 'toolsbox-registros' ) );
		}
		$options = $data['options'] ?? array();
		if ( ! is_array( $options ) || array_values( $options ) !== $options ) {
			throw new \InvalidArgumentException( __( 'Las opciones deben ser una lista.', 'toolsbox-registros' ) );
		}
		$choice = null !== $custom ? $custom->supportsOptions() : in_array( $type, array( 'select', 'radio', 'checkbox' ), true );
		if ( ( $choice && array() === $options ) || ( ! $choice && array() !== $options ) ) {
			throw new \InvalidArgumentException( __( 'Los campos de selección necesitan opciones; los demás tipos no las admiten.', 'toolsbox-registros' ) );
		}
		$result['options'] = array();
		$seen              = array();
		foreach ( $options as $option ) {
			if ( ! is_array( $option ) || ! isset( $option['value'], $option['label'] ) || ! is_string( $option['value'] ) || ! is_string( $option['label'] ) ) {
				throw new \InvalidArgumentException( __( 'Cada opción necesita un valor y una etiqueta de texto.', 'toolsbox-registros' ) );
			}
			$value = sanitize_text_field( $option['value'] );
			$label = sanitize_text_field( $option['label'] );
			if ( '' === $value || '' === $label || in_array( $value, $seen, true ) ) {
				throw new \InvalidArgumentException( __( 'Las opciones no pueden estar vacías ni repetir valores.', 'toolsbox-registros' ) );
			}
			$when = $option['when'] ?? array();
			if ( ! is_array( $when ) || count( $when ) > 8 ) {
				throw new \InvalidArgumentException( __( 'Las condiciones de la opción no son válidas.', 'toolsbox-registros' ) );
			}
			foreach ( $when as $parent => $allowed ) {
				if ( ! is_string( $parent ) || ! preg_match( '/^[a-z0-9_]{3,64}$/D', $parent ) || ! is_array( $allowed ) || array_values( $allowed ) !== $allowed || array() === $allowed || count( $allowed ) > 500 ) {
					throw new \InvalidArgumentException( __( 'Cada condición necesita un campo y una lista de opciones.', 'toolsbox-registros' ) );
				}
				foreach ( $allowed as $item ) {
					if ( ! is_string( $item ) || '' === $item || sanitize_text_field( $item ) !== $item ) {
						throw new \InvalidArgumentException( __( 'El valor de una condición no es válido.', 'toolsbox-registros' ) );
					}
				}
				$when[ $parent ] = array_values( array_unique( $allowed ) );
			}
			$seen[]              = $value;
			$result['options'][] = array(
				'value' => $value,
				'label' => $label,
			);
			if ( array() !== $when ) {
				$result['options'][ count( $result['options'] ) - 1 ]['when'] = $when; }
		}

		$default = $data['default'] ?? '';
		if ( ! is_scalar( $default ) && ! ( 'checkbox' === $type && is_array( $default ) && array_values( $default ) === $default ) ) {
			throw new \InvalidArgumentException( __( 'El valor predeterminado no es válido.', 'toolsbox-registros' ) );
		}
		foreach ( is_array( $default ) ? $default : array( $default ) as $value ) {
			if ( ! is_scalar( $value ) || ( $choice && '' !== (string) $value && ! in_array( (string) $value, $seen, true ) ) ) {
				throw new \InvalidArgumentException( __( 'El valor predeterminado debe pertenecer a las opciones del campo.', 'toolsbox-registros' ) );
			}
		}
		$result['default'] = is_array( $default ) ? array_map( 'sanitize_text_field', $default ) : sanitize_text_field( (string) $default );
		$validation        = $data['validation'] ?? array();
		if ( ! is_array( $validation ) ) {
			throw new \InvalidArgumentException( __( 'La validación del campo debe ser un objeto.', 'toolsbox-registros' ) );
		}
		$result['validation'] = array();
		foreach ( array( 'min', 'max', 'minlength', 'maxlength' ) as $name ) {
			$value = $validation[ $name ] ?? null;
			if ( in_array( $type, array( 'date', 'time' ), true ) && in_array( $name, array( 'min', 'max' ), true ) && null !== $value ) {
				$format = 'date' === $type ? 'Y-m-d' : ( is_string( $value ) && 8 === strlen( $value ) ? 'H:i:s' : 'H:i' );
				$date   = is_string( $value ) ? \DateTimeImmutable::createFromFormat( '!' . $format, $value ) : false;
				if ( false === $date || $date->format( $format ) !== $value ) {
					throw new \InvalidArgumentException( __( 'Los límites de fecha u hora no son válidos.', 'toolsbox-registros' ) );
				}
				$result['validation'][ $name ] = 'time' === $type && 5 === strlen( $value ) ? $value . ':00' : $value;
				continue;
			}
			if ( null !== $value && ( ! is_int( $value ) && ! is_float( $value ) ) ) {
				throw new \InvalidArgumentException( __( 'Los límites de validación deben ser números.', 'toolsbox-registros' ) );
			}
			if ( null !== $value && ( ! is_finite( (float) $value ) || ( str_contains( $name, 'length' ) && ( ! is_int( $value ) || $value < 0 ) ) ) ) {
				throw new \InvalidArgumentException( __( 'Los límites de longitud deben ser enteros no negativos.', 'toolsbox-registros' ) );
			}
			$result['validation'][ $name ] = $value;
		}
		foreach ( array( array( 'min', 'max' ), array( 'minlength', 'maxlength' ) ) as $pair ) {
			if ( null !== $result['validation'][ $pair[0] ] && null !== $result['validation'][ $pair[1] ] && $result['validation'][ $pair[0] ] > $result['validation'][ $pair[1] ] ) {
				throw new \InvalidArgumentException( __( 'El mínimo no puede superar el máximo.', 'toolsbox-registros' ) );
			}
		}
		$pattern = $validation['pattern'] ?? null;
		if ( null !== $pattern && ( ! is_string( $pattern ) || strlen( $pattern ) > 500 ) ) {
			throw new \InvalidArgumentException( __( 'El patrón de validación no es válido.', 'toolsbox-registros' ) );
		}
		$result['validation']['pattern'] = $pattern;
		if ( $pdf_present ) {
			$pdf = $data['pdf'];
			if ( ! is_array( $pdf ) ) {
				throw new \InvalidArgumentException( __( 'Los ajustes del campo para el PDF deben ser un objeto.', 'toolsbox-registros' ) );
			}
			$allowed_widths = array( 'inherit', 'full', 'half', 'third', 'two_thirds' );
			$pdf_defaults   = array(
				'hidden'       => false,
				'width'        => 'inherit',
				'help'         => false,
				'label_bold'   => 'inherit',
				'columns'      => 0,
				'column_order' => 'rows',
				'striped'      => 'inherit',
				'other_line'   => false,
				'hide_title'   => false,
			);
			foreach ( $pdf_defaults as $name => $default_value ) {
				$value = $pdf[ $name ] ?? $default_value;
				if ( in_array( $name, array( 'hidden', 'help', 'other_line', 'hide_title' ), true ) && ! is_bool( $value ) ) {
					throw new \InvalidArgumentException( __( 'Las opciones booleanas del PDF del campo no son válidas.', 'toolsbox-registros' ) );
				}
				if ( 'width' === $name && ( ! is_string( $value ) || ! in_array( $value, $allowed_widths, true ) ) ) {
					throw new \InvalidArgumentException( __( 'El ancho del campo en el PDF no es válido.', 'toolsbox-registros' ) );
				}
				if ( 'label_bold' === $name && ( ! is_string( $value ) || ! in_array( $value, array( 'inherit', 'yes', 'no' ), true ) ) ) {
					throw new \InvalidArgumentException( __( 'La negrita de la etiqueta en el PDF no es válida.', 'toolsbox-registros' ) );
				}
				if ( 'columns' === $name && ( ! is_int( $value ) || $value < 0 || $value > 4 ) ) {
					throw new \InvalidArgumentException( __( 'El número de columnas del campo en el PDF no es válido.', 'toolsbox-registros' ) );
				}
				if ( 'column_order' === $name && ( ! is_string( $value ) || ! in_array( $value, array( 'rows', 'columns' ), true ) ) ) {
					throw new \InvalidArgumentException( __( 'El orden de las opciones en el PDF no es válido.', 'toolsbox-registros' ) );
				}
				if ( 'striped' === $name && ( ! is_string( $value ) || ! in_array( $value, array( 'inherit', 'yes', 'no' ), true ) ) ) {
					throw new \InvalidArgumentException( __( 'Las filas alternadas del campo en el PDF no son válidas.', 'toolsbox-registros' ) );
				}
				$pdf[ $name ] = $value;
			}
			if ( 'heading' !== $type && $pdf['hide_title'] ) {
				throw new \InvalidArgumentException( __( 'Solo los títulos de sección pueden ocultarse en el PDF.', 'toolsbox-registros' ) );
			}
			if ( ! $choice && ( 0 !== $pdf['columns'] || 'rows' !== $pdf['column_order'] || 'inherit' !== $pdf['striped'] || $pdf['other_line'] ) ) {
				throw new \InvalidArgumentException( __( 'Las opciones de columnas y filas solo aplican a campos con opciones.', 'toolsbox-registros' ) );
			}
			if ( ! $choice && $pdf['other_line'] ) {
				throw new \InvalidArgumentException( __( 'La línea «Otro» solo aplica a campos con opciones.', 'toolsbox-registros' ) );
			}
			$result['pdf'] = $pdf;
		}
		return new self( $result );
	}

	/**
	 * Devuelve una copia del esquema normalizado.
	 *
	 * @return array<string,mixed>
	 */
	public function toArray(): array {
		return $this->data;
	}

	/**
	 * Consulta un atributo del esquema.
	 *
	 * @param string $name Atributo del campo.
	 * @return mixed
	 */
	public function get( string $name ): mixed {
		return $this->data[ $name ] ?? null;
	}

	/**
	 * Devuelve el identificador inmutable.
	 *
	 * @return string
	 */
	public function key(): string {
		return $this->data['key'];
	}

	/**
	 * Indica si el campo activo almacena valores.
	 *
	 * @return bool
	 */
	public function storesValue(): bool {
		if ( $this->data['archived'] ) {
			return false;
		}
		return in_array( $this->data['type'], self::TYPES, true ) ? 'heading' !== $this->data['type'] : ( new FieldTypeRegistry() )->get( $this->data['type'] )->storesValue();
	}
}
