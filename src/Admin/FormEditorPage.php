<?php
/**
 * Constructor de formularios y guardado autenticado.
 *
 * @package ToolsBoxRegistros
 */

declare(strict_types=1);

namespace Codwelt\ToolsBoxRegistros\Admin;

use Codwelt\ToolsBoxRegistros\Domain\Form;
use Codwelt\ToolsBoxRegistros\Repository\EntryRepository;
use Codwelt\ToolsBoxRegistros\Repository\FormRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Valida las peticiones y renderiza el editor sin paso de compilación.
 */
final class FormEditorPage {
	/**
	 * Repositorio de formularios.
	 *
	 * @var FormRepository
	 */
	private FormRepository $forms;

	/**
	 * Repositorio para el total de inscripciones del encabezado.
	 *
	 * @var EntryRepository
	 */
	private EntryRepository $entries;

	/**
	 * Inicializa el repositorio del editor.
	 *
	 * @param FormRepository|null  $forms Repositorio opcional para pruebas.
	 * @param EntryRepository|null $entries Inscripciones opcionales para pruebas.
	 */
	public function __construct( ?FormRepository $forms = null, ?EntryRepository $entries = null ) {
		$this->forms   = $forms ?? new FormRepository();
		$this->entries = $entries ?? new EntryRepository();
	}

	/**
	 * Valida autorización, nonce y esquema antes de persistir el formulario.
	 *
	 * @param array<string,mixed> $input Entrada ya deslasheada.
	 * @return Form|\WP_Error
	 */
	public function save( array $input ): Form|\WP_Error {
		if ( ! current_user_can( 'tbreg_manage_forms' ) ) {
			return new \WP_Error( 'tbreg_forbidden', __( 'No tienes permiso para administrar formularios.', 'toolsbox-registros' ) );
		}
		if ( ! isset( $input['tbreg_nonce'] ) || ! is_string( $input['tbreg_nonce'] ) || ! wp_verify_nonce( $input['tbreg_nonce'], 'tbreg_save_form' ) ) {
			return new \WP_Error( 'tbreg_invalid_nonce', __( 'La sesión del formulario ha caducado. Recarga la página e inténtalo de nuevo.', 'toolsbox-registros' ) );
		}
		try {
			foreach ( array( 'tbreg_id', 'tbreg_title', 'tbreg_slug', 'tbreg_description', 'tbreg_status', 'tbreg_fields', 'tbreg_revision' ) as $name ) {
				if ( isset( $input[ $name ] ) && ! is_string( $input[ $name ] ) ) {
					return new \WP_Error( 'tbreg_invalid_data', __( 'El formulario contiene un valor no permitido.', 'toolsbox-registros' ) );
				}
			}
			$id = filter_var( $input['tbreg_id'] ?? '0', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
			if ( false === $id || ( $id > 0 && ! preg_match( '/^[a-f0-9]{64}$/D', $input['tbreg_revision'] ?? '' ) ) ) {
				return new \WP_Error( 'tbreg_invalid_data', __( 'El identificador o la revisión del formulario no es válido. Recarga la página.', 'toolsbox-registros' ) );
			}
			$json = $input['tbreg_fields'] ?? '[]';
			if ( strlen( $json ) > 1048576 ) {
				return new \WP_Error( 'tbreg_too_large', __( 'La definición del formulario es demasiado grande.', 'toolsbox-registros' ) );
			}
			$fields = json_decode( $json, true, 64, JSON_THROW_ON_ERROR );
			if ( ! str_starts_with( ltrim( $json ), '[' ) || ! is_array( $fields ) || array_values( $fields ) !== $fields ) {
				return new \WP_Error( 'tbreg_invalid_data', __( 'Los campos deben ser una lista ordenada.', 'toolsbox-registros' ) );
			}
			$condition_remaps = array();
			// Solo las opciones recién creadas y no editadas generan su valor desde la etiqueta.
			foreach ( $fields as &$field ) {
				if ( ! is_array( $field ) ) {
					return new \WP_Error( 'tbreg_invalid_data', __( 'La definición de un campo no es válida.', 'toolsbox-registros' ) );
				}
				$remap = array();
				if ( isset( $field['options'] ) && is_array( $field['options'] ) ) {
					foreach ( $field['options'] as &$option ) {
						if ( is_array( $option ) && true === ( $option['auto'] ?? false ) && isset( $option['label'], $option['value'] ) && is_string( $option['label'] ) && is_string( $option['value'] ) ) {
							$generated                 = sanitize_title( $option['label'] );
							$remap[ $option['value'] ] = $generated;
							$option['value']           = $generated;
						}
					}
					unset( $option );
				}
				if ( ! empty( $remap ) && isset( $field['key'] ) && is_string( $field['key'] ) ) {
					$condition_remaps[ $field['key'] ] = $remap; }
				$default = $field['default'] ?? '';
				if ( is_scalar( $default ) && isset( $remap[ (string) $default ] ) ) {
					$field['default'] = $remap[ (string) $default ];
				} elseif ( is_array( $default ) ) {
					$field['default'] = array_map( static fn ( mixed $value ): mixed => is_scalar( $value ) ? ( $remap[ (string) $value ] ?? $value ) : $value, $default );
				}
				if ( 'consent' === ( $field['type'] ?? '' ) ) {
					$field['required'] = true;
				}
			}
			unset( $field );
			foreach ( $fields as &$field ) {
				foreach ( $field['options'] ?? array() as $index => $option ) {
					foreach ( $option['when'] ?? array() as $parent => $allowed ) {
						if ( isset( $condition_remaps[ $parent ] ) && is_array( $allowed ) ) {
							$field['options'][ $index ]['when'][ $parent ] = array_map( static fn ( mixed $value ): mixed => is_string( $value ) ? ( $condition_remaps[ $parent ][ $value ] ?? $value ) : $value, $allowed ); }
					}
				}
			}
			unset( $field );
			$form = Form::fromArray(
				array(
					'id'          => $id,
					'title'       => $input['tbreg_title'] ?? '',
					'slug'        => $input['tbreg_slug'] ?? '',
					'description' => $input['tbreg_description'] ?? '',
					'status'      => $input['tbreg_status'] ?? 'draft',
					'fields'      => $fields,
					'settings'    => $this->settings_input( $input['tbreg_settings'] ?? array(), $input['tbreg_after_submit'] ?? null, $input['tbreg_pdf_kind'] ?? null ),
				)
			);
			return $this->forms->save( $form, $id > 0 ? $input['tbreg_revision'] : null );
		} catch ( \JsonException $exception ) {
			return new \WP_Error( 'tbreg_invalid_json', __( 'El esquema JSON está mal formado. El formulario anterior se ha conservado.', 'toolsbox-registros' ) );
		} catch ( \InvalidArgumentException $exception ) {
			return new \WP_Error( 'tbreg_invalid_data', $exception->getMessage() );
		} catch ( \RuntimeException $exception ) {
			return new \WP_Error( 'tbreg_db_error', __( 'No se pudo guardar el formulario. Inténtalo de nuevo.', 'toolsbox-registros' ) );
		}
	}

	/**
	 * Convierte exclusivamente controles HTML conocidos a los tipos del esquema.
	 *
	 * @param mixed $raw Ajustes recibidos.
	 * @param mixed $mode Acción de interfaz, sin persistir en el esquema.
	 * @param mixed $pdf_kind Tipo de PDF elegido: receipt, classic o sections.
	 * @return array<string,mixed>
	 * @throws \InvalidArgumentException Si un control contiene datos inválidos.
	 */
	private function settings_input( mixed $raw, mixed $mode = null, mixed $pdf_kind = null ): array {
		if ( ! is_array( $raw ) ) {
			throw new \InvalidArgumentException( esc_html__( 'La configuración no es válida.', 'toolsbox-registros' ) );
		}
		if ( null !== $mode ) {
			if ( ! in_array( $mode, array( 'message', 'redirect' ), true ) ) {
				throw new \InvalidArgumentException( esc_html__( 'La acción después de inscribirse no es válida.', 'toolsbox-registros' ) );
			}
			if ( 'message' === $mode ) {
				$raw['redirect_url'] = '';
			} elseif ( ! is_string( $raw['redirect_url'] ?? null ) || '' === esc_url_raw( trim( $raw['redirect_url'] ) ) ) {
				throw new \InvalidArgumentException( esc_html__( 'Escribe la URL de la página de redirección.', 'toolsbox-registros' ) );
			}
		}
		foreach ( array( 'event', 'notify_admin', 'confirm_attendee' ) as $name ) {
			if ( isset( $raw[ $name ] ) && ! is_array( $raw[ $name ] ) ) {
				throw new \InvalidArgumentException( esc_html__( 'La configuración del evento o las notificaciones no es válida.', 'toolsbox-registros' ) );
			}
		}
		foreach ( array( 'waitlist', 'require_login', 'pdf_enabled', 'information_public' ) as $name ) {
			$value = $raw[ $name ] ?? '0';
			if ( ! in_array( $value, array( '0', '1', false, true ), true ) ) {
				throw new \InvalidArgumentException( esc_html__( 'Una opción de configuración no es válida.', 'toolsbox-registros' ) );
			}
			$raw[ $name ] = '1' === $value || true === $value;
		}
		if ( isset( $raw['pdf'] ) ) {
			if ( ! is_array( $raw['pdf'] ) ) {
				throw new \InvalidArgumentException( esc_html__( 'El diseño del PDF no es válido.', 'toolsbox-registros' ) );
			}
			// El tipo de PDF elegido en el editor fija la plantilla y el formato de página.
			if ( null !== $pdf_kind ) {
				$kinds = array(
					'receipt'  => array( 'receipt', 'letter' ),
					'classic'  => array( 'enrollment', 'letter' ),
					'sections' => array( 'enrollment', 'japanese' ),
				);
				if ( ! is_string( $pdf_kind ) || ! isset( $kinds[ $pdf_kind ] ) ) {
					throw new \InvalidArgumentException( esc_html__( 'El tipo de PDF no es válido.', 'toolsbox-registros' ) );
				}
				list( $raw['pdf']['template'], $raw['pdf']['page_format'] ) = $kinds[ $pdf_kind ];
			}
			$pdf_defaults = \Codwelt\ToolsBoxRegistros\Export\PdfDesign::defaults();
			foreach ( array( 'show_options', 'photo_box', 'watermark', 'show_form_title', 'title_bold', 'title_uppercase', 'header_uppercase', 'header_bold', 'header_all_pages', 'subtitle_bold', 'subtitle_uppercase', 'page_numbers' ) as $name ) {
				$value = $raw['pdf'][ $name ] ?? '0';
				if ( ! in_array( $value, array( '0', '1', false, true ), true ) ) {
					throw new \InvalidArgumentException( esc_html__( 'Una opción del diseño del PDF no es válida.', 'toolsbox-registros' ) );
				}
				$raw['pdf'][ $name ] = '1' === $value || true === $value;
			}
			$page_size = $raw['pdf']['page_size'] ?? $pdf_defaults['page_size'];
			if ( ! is_string( $page_size ) || ! in_array( $page_size, array( 'letter', 'legal', 'oficio', 'a4', 'custom' ), true ) ) {
				throw new \InvalidArgumentException( esc_html__( 'El tamaño de página del PDF no es válido.', 'toolsbox-registros' ) );
			}
			$raw['pdf']['page_size'] = $page_size;
			$background_fit          = $raw['pdf']['background_fit'] ?? $pdf_defaults['background_fit'];
			if ( ! is_string( $background_fit ) || ! in_array( $background_fit, array( 'page', 'top' ), true ) ) {
				throw new \InvalidArgumentException( esc_html__( 'El ajuste del fondo del PDF no es válido.', 'toolsbox-registros' ) );
			}
			$raw['pdf']['background_fit'] = $background_fit;
			$page_order                   = $raw['pdf']['block_order'] ?? $pdf_defaults['block_order'];
			if ( ! is_array( $page_order ) ) {
				throw new \InvalidArgumentException( esc_html__( 'El orden de las partes del PDF no es válido.', 'toolsbox-registros' ) );
			}
			foreach ( $page_order as $block ) {
				if ( ! is_string( $block ) || ! in_array( sanitize_key( $block ), \Codwelt\ToolsBoxRegistros\Export\PdfDesign::BLOCK_ORDER, true ) ) {
					throw new \InvalidArgumentException( esc_html__( 'El orden de las partes del PDF no es válido.', 'toolsbox-registros' ) );
				}
			}
			$raw['pdf']['block_order'] = array_values( array_map( 'sanitize_key', $page_order ) );
			$logo                      = filter_var( $raw['pdf']['logo_id'] ?? '0', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
			if ( false === $logo ) {
				throw new \InvalidArgumentException( esc_html__( 'El logo del PDF no es válido.', 'toolsbox-registros' ) );
			}
			$raw['pdf']['logo_id'] = $logo;
			$background_id         = filter_var( $raw['pdf']['page_background_id'] ?? '0', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
			if ( false === $background_id ) {
				throw new \InvalidArgumentException( esc_html__( 'La imagen del membrete no es válida.', 'toolsbox-registros' ) );
			}
			$raw['pdf']['page_background_id'] = $background_id;
			foreach ( array( 'title_font_id', 'fallback_font_id', 'body_font_id', 'section_font_id', 'subtitle_font_id', 'header_font_id' ) as $name ) {
				$font_id = filter_var( $raw['pdf'][ $name ] ?? '0', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
				if ( false === $font_id ) {
					throw new \InvalidArgumentException( esc_html__( 'La fuente elegida para el PDF no es válida.', 'toolsbox-registros' ) );
				}
				if ( $font_id > 0 ) {
					$path = get_attached_file( $font_id );
					if ( ! is_string( $path ) || ! is_readable( $path ) ) {
						throw new \InvalidArgumentException( esc_html__( 'No se encontró el archivo de una fuente del PDF. Elígela de nuevo.', 'toolsbox-registros' ) );
					}
					// Explica al administrador por qué no sirve: licencia, formato CFF, tamaño o sin letras latinas.
					// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Archivo local de la biblioteca de medios.
					\Codwelt\ToolsBoxRegistros\Export\TrueTypeFont::parse( (string) file_get_contents( $path ) );
				}
				$raw['pdf'][ $name ] = $font_id;
			}
			foreach ( array( 'title_size', 'subtitle_size', 'header_size', 'header_top', 'header_margin', 'page_height', 'office_label_size' ) as $name ) {
				$number = filter_var( $raw['pdf'][ $name ] ?? (string) $pdf_defaults[ $name ], FILTER_VALIDATE_INT );
				if ( false === $number ) {
					throw new \InvalidArgumentException( esc_html__( 'Un tamaño o una posición del PDF no es válido.', 'toolsbox-registros' ) );
				}
				$raw['pdf'][ $name ] = $number;
			}
			if ( $raw['pdf']['page_height'] < 792 || $raw['pdf']['page_height'] > 2000 ) {
				throw new \InvalidArgumentException( esc_html__( 'El alto personalizado de la página debe estar entre 792 y 2000 pt.', 'toolsbox-registros' ) );
			}
			$raw['pdf']['title_color']     = $raw['pdf']['title_color'] ?? '';
			$raw['pdf']['subtitle_color']  = $raw['pdf']['subtitle_color'] ?? '';
			$raw['pdf']['highlight_color'] = $raw['pdf']['highlight_color'] ?? '';
			foreach ( array(
				'top_margin'    => 0,
				'bottom_margin' => 0,
				'field_padding' => 8,
			) as $name => $minimum ) {
				$value = filter_var( $raw['pdf'][ $name ] ?? $pdf_defaults[ $name ], FILTER_VALIDATE_INT );
				if ( false === $value || $value < $minimum || ( 'field_padding' === $name && $value > 60 ) || ( 'top_margin' === $name && $value > 200 ) || ( 'bottom_margin' === $name && $value > 200 ) ) {
					throw new \InvalidArgumentException( esc_html__( 'Los espacios del PDF deben ser enteros dentro de un rango válido.', 'toolsbox-registros' ) );
				}
				$raw['pdf'][ $name ] = $value;
			}
			if ( isset( $raw['pdf']['style'] ) ) {
				if ( ! is_array( $raw['pdf']['style'] ) ) {
					throw new \InvalidArgumentException( esc_html__( 'Los estilos del PDF no son válidos.', 'toolsbox-registros' ) );
				}
				// Un interruptor desmarcado no se envía: se guarda como falso. PdfStyle valida el resto.
				foreach ( \Codwelt\ToolsBoxRegistros\Export\PdfStyle::schema() as $name => $spec ) {
					if ( 'bool' === $spec['type'] ) {
						$value = $raw['pdf']['style'][ $name ] ?? '0';
						if ( ! in_array( $value, array( '0', '1', false, true ), true ) ) {
							throw new \InvalidArgumentException( esc_html__( 'Una opción de estilo del PDF no es válida.', 'toolsbox-registros' ) );
						}
						$raw['pdf']['style'][ $name ] = '1' === $value || true === $value;
					} elseif ( 'color' === $spec['type'] && empty( $spec['required'] ) && ! isset( $raw['pdf']['style'][ $name ] ) ) {
						$raw['pdf']['style'][ $name ] = '';
					}
				}
			}
		}
		$capacity = filter_var(
			$raw['capacity'] ?? '0',
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => 0,
					'max_range' => 4294967295,
				),
			)
		);
		if ( false === $capacity ) {
			throw new \InvalidArgumentException( esc_html__( 'El cupo debe ser un entero no negativo.', 'toolsbox-registros' ) );
		}
		$raw['capacity'] = $capacity;
		foreach ( array( 'notify_admin', 'confirm_attendee' ) as $name ) {
			$value = $raw[ $name ]['enabled'] ?? '0';
			if ( ! in_array( $value, array( '0', '1', false, true ), true ) ) {
				throw new \InvalidArgumentException( esc_html__( 'La notificación no es válida.', 'toolsbox-registros' ) );
			}
			$raw[ $name ]['enabled'] = '1' === $value || true === $value;
		}
		foreach ( array( 'starts_at', 'ends_at' ) as $name ) {
			$value = $raw['event'][ $name ] ?? '';
			if ( ! is_string( $value ) ) {
				throw new \InvalidArgumentException( esc_html__( 'La fecha del evento no es válida.', 'toolsbox-registros' ) );
			}
			if ( '' !== $value ) {
				$value = str_replace( 'T', ' ', $value );
				$value = 16 === strlen( $value ) ? $value . ':00' : $value;
				$date  = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, wp_timezone() );
				if ( false === $date || $date->format( 'Y-m-d H:i:s' ) !== $value ) {
					throw new \InvalidArgumentException( esc_html__( 'La fecha del evento no es válida.', 'toolsbox-registros' ) );
				}
			}
			$raw['event'][ $name ] = $value;
		}
		if ( '' !== $raw['event']['starts_at'] && '' !== $raw['event']['ends_at'] && $raw['event']['starts_at'] > $raw['event']['ends_at'] ) {
			throw new \InvalidArgumentException( esc_html__( 'El fin del evento no puede preceder al inicio.', 'toolsbox-registros' ) );
		}
		$recipients = $raw['notify_admin']['to'] ?? '';
		if ( ! is_string( $recipients ) ) {
			throw new \InvalidArgumentException( esc_html__( 'Los destinatarios no son válidos.', 'toolsbox-registros' ) );
		}
		if ( '' !== trim( $recipients ) ) {
			foreach ( explode( ',', $recipients ) as $recipient ) {
				if ( ! is_email( trim( $recipient ) ) ) {
					throw new \InvalidArgumentException( esc_html__( 'Revisa los correos de los destinatarios.', 'toolsbox-registros' ) );
				}
			}
		}
		return $raw;
	}

	/**
	 * Atiende el POST autenticado y redirige a una pantalla propia.
	 *
	 * @return void
	 */
	public function handle_save(): void {
		Menu::require_access( 'tbreg_manage_forms' );
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'El guardado requiere una petición POST.', 'toolsbox-registros' ), '', array( 'response' => 405 ) );
		}
		check_admin_referer( 'tbreg_save_form', 'tbreg_nonce' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- save() valida estructura, tipos y cadenas antes de persistir.
		$input  = wp_unslash( $_POST );
		$result = $this->save( $input );
		$id     = is_wp_error( $result ) ? ( isset( $input['tbreg_id'] ) && is_string( $input['tbreg_id'] ) ? absint( $input['tbreg_id'] ) : 0 ) : $result->id();
		$token  = Notices::put( is_wp_error( $result ) ? $result->get_error_message() : __( 'Formulario guardado.', 'toolsbox-registros' ), is_wp_error( $result ) );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'         => 'toolsbox-registros-edit',
					'id'           => $id,
					'tbreg_notice' => $token,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Guarda sin recargar la página: responde JSON con el estado nuevo del editor.
	 *
	 * @return void
	 */
	public function handle_save_ajax(): void {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- save() verifica el nonce y valida estructura, tipos y cadenas.
		$response = $this->ajax_response( wp_unslash( $_POST ) );
		if ( $response['success'] ) {
			wp_send_json_success( $response['data'] );
		}
		wp_send_json_error( $response['data'], $response['status'] );
	}

	/**
	 * Resultado del guardado en segundo plano.
	 *
	 * @param array<string,mixed> $input Petición sin slashes.
	 * @return array{success:bool,status:int,data:array<string,mixed>}
	 */
	public function ajax_response( array $input ): array {
		if ( ! current_user_can( 'tbreg_manage_forms' ) ) {
			return array(
				'success' => false,
				'status'  => 403,
				'data'    => array( 'message' => __( 'No tienes permiso para administrar formularios.', 'toolsbox-registros' ) ),
			);
		}
		$result = $this->save( $input );
		if ( is_wp_error( $result ) ) {
			return array(
				'success' => false,
				'status'  => 'tbreg_invalid_nonce' === $result->get_error_code() ? 403 : 400,
				'data'    => array( 'message' => $result->get_error_message() ),
			);
		}
		$data = $result->toArray();
		return array(
			'success' => true,
			'status'  => 200,
			'data'    => array(
				'message'     => __( 'Formulario guardado.', 'toolsbox-registros' ),
				'id'          => $result->id(),
				'revision'    => $result->revision(),
				'status'      => $data['status'],
				'statusLabel' => FormsListTable::form_statuses()[ $data['status'] ] ?? $data['status'],
				'slug'        => $data['slug'],
				'fields'      => $data['fields'],
				'used'        => $this->forms->usedFieldKeys( $result->id() ),
				'editUrl'     => add_query_arg(
					array(
						'page' => 'toolsbox-registros-edit',
						'id'   => $result->id(),
					),
					admin_url( 'admin.php' )
				),
			),
		);
	}

	/**
	 * Obtiene el estado autorizado para render y assets del editor.
	 *
	 * @return array<string,mixed>
	 */
	public function context(): array {
		Menu::require_access( 'tbreg_manage_forms' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Selector de lectura; ninguna escritura.
		$id   = isset( $_GET['id'] ) && is_scalar( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		$form = $id > 0 ? $this->forms->find( $id ) : null;
		if ( $id > 0 && null === $form ) {
			wp_die( esc_html__( 'El formulario no existe.', 'toolsbox-registros' ), '', array( 'response' => 404 ) );
		}
		$data = null !== $form ? $form->toArray() : Form::fromArray( array( 'title' => __( 'Nuevo formulario', 'toolsbox-registros' ) ) )->toArray();
		if ( null === $form ) {
			$data['title'] = '';
		}
		return array(
			'data'     => $data,
			'revision' => null !== $form ? $form->revision() : '',
			'used'     => $id > 0 ? $this->forms->usedFieldKeys( $id ) : array(),
		);
	}

	/**
	 * Renderiza las pestañas y los controles de configuración.
	 *
	 * @return void
	 */
	public function render(): void {
		$context  = $this->context();
		$data     = $context['data'];
		$settings = $data['settings'];
		$links    = array();
		foreach ( array( 'entries', 'export' ) as $page ) {
			$links[ $page ] = add_query_arg(
				array(
					'page'    => 'toolsbox-registros-' . $page,
					'form_id' => $data['id'],
				),
				admin_url( 'admin.php' )
			);
		}
		?>
		<div class="wrap tbreg-admin tbreg-form-editor">
			<div class="tbreg-editor-heading">
				<h1><?php echo esc_html( $data['id'] > 0 ? __( 'Editar formulario', 'toolsbox-registros' ) : __( 'Crear formulario', 'toolsbox-registros' ) ); ?></h1>
				<span id="tbreg-form-status" class="tbreg-status-badge" data-status="<?php echo esc_attr( $data['status'] ); ?>"><?php echo esc_html( FormsListTable::form_statuses()[ $data['status'] ] ); ?></span>
				<?php if ( $data['id'] > 0 ) : ?>
					<nav class="tbreg-editor-links" aria-label="<?php esc_attr_e( 'Inscripciones del formulario', 'toolsbox-registros' ); ?>">
						<?php if ( current_user_can( 'tbreg_view_entries' ) ) : ?>
							<a href="<?php echo esc_url( $links['entries'] ); ?>"><?php echo esc_html( sprintf( /* translators: %s: Total de inscripciones del formulario. */ __( 'Ver inscripciones (%s)', 'toolsbox-registros' ), number_format_i18n( $this->entries->count( array( 'form_id' => $data['id'] ) ) ) ) ); ?></a>
						<?php endif; ?>
						<?php if ( current_user_can( 'tbreg_export_entries' ) ) : ?>
							<a href="<?php echo esc_url( $links['export'] ); ?>"><?php esc_html_e( 'Exportar', 'toolsbox-registros' ); ?></a>
						<?php endif; ?>
					</nav>
				<?php endif; ?>
			</div>
			<hr class="wp-header-end">
			<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=toolsbox-registros' ) ); ?>">&larr; <?php esc_html_e( 'Volver a formularios', 'toolsbox-registros' ); ?></a></p>
			<?php Notices::render(); ?>
			<noscript><div class="notice notice-warning"><p><?php esc_html_e( 'Activa JavaScript para agregar y ordenar campos. Puedes editar los datos y la configuración del formulario existente.', 'toolsbox-registros' ); ?></p></div></noscript>
			<div id="tbreg-builder-error" class="notice notice-error" role="alert" hidden><p></p></div>
			<form id="tbreg-editor" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
				<input type="hidden" name="action" value="tbreg_save_form">
				<input type="hidden" name="tbreg_id" value="<?php echo esc_attr( (string) $data['id'] ); ?>">
				<input type="hidden" name="tbreg_revision" value="<?php echo esc_attr( $context['revision'] ); ?>">
				<input type="hidden" id="tbreg-fields-json" name="tbreg_fields" value="<?php echo esc_attr( (string) wp_json_encode( $data['fields'] ) ); ?>">
				<?php wp_nonce_field( 'tbreg_save_form', 'tbreg_nonce' ); ?>
				<div class="tbreg-editor-layout">
				<?php $this->publish_panel( $data, $links['entries'] ); ?>
				<div class="tbreg-editor-main">
				<label class="tbreg-title-label" for="tbreg-title"><?php esc_html_e( 'Nombre del formulario', 'toolsbox-registros' ); ?></label>
				<input id="tbreg-title" name="tbreg_title" type="text" class="large-text tbreg-title" maxlength="200" value="<?php echo esc_attr( $data['title'] ); ?>" required>
				<div class="tbreg-embed-info">
					<?php if ( $data['id'] > 0 ) : ?>
						<div class="tbreg-shortcode-row">
							<label for="tbreg-shortcode"><?php esc_html_e( 'Shortcode', 'toolsbox-registros' ); ?></label>
							<input type="text" id="tbreg-shortcode" class="tbreg-shortcode" readonly value="<?php echo esc_attr( '[toolsbox_registro id="' . $data['id'] . '"]' ); ?>">
							<button type="button" class="button" data-tbreg-copy-target="tbreg-shortcode" aria-describedby="tbreg-copy-status"><?php esc_html_e( 'Copiar', 'toolsbox-registros' ); ?></button>
							<span id="tbreg-copy-status" role="status" aria-live="polite" aria-atomic="true"></span>
						</div>
					<?php else : ?>
						<p><?php esc_html_e( 'Guarda el formulario para obtener su shortcode.', 'toolsbox-registros' ); ?></p>
					<?php endif; ?>
					<details class="tbreg-slug-editor">
						<summary><?php esc_html_e( 'Slug:', 'toolsbox-registros' ); ?> <span id="tbreg-slug-summary"><?php echo esc_html( '' !== $data['slug'] ? $data['slug'] : __( 'Se genera al guardar', 'toolsbox-registros' ) ); ?></span> <span class="tbreg-slug-edit-label"><?php esc_html_e( 'Editar', 'toolsbox-registros' ); ?></span></summary>
						<label for="tbreg-slug"><?php esc_html_e( 'Slug', 'toolsbox-registros' ); ?></label>
						<input id="tbreg-slug" type="text" name="tbreg_slug" class="regular-text" value="<?php echo esc_attr( $data['slug'] ); ?>" aria-describedby="tbreg-slug-help">
						<p id="tbreg-slug-help" class="description"><?php esc_html_e( 'Se guarda con el formulario. Déjalo vacío para generarlo a partir del nombre.', 'toolsbox-registros' ); ?></p>
					</details>
					<p class="description"><?php esc_html_e( 'También puedes usar el bloque «ToolsBox Registros» o el widget de Elementor «ToolsBox — Formulario de inscripción». Publica el formulario para recibir inscripciones.', 'toolsbox-registros' ); ?></p>
				</div>
				<div class="tbreg-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Editor del formulario', 'toolsbox-registros' ); ?>">
					<?php
					foreach ( array(
						'fields'        => __( '1. Campos', 'toolsbox-registros' ),
						'settings'      => __( '2. Inscripción', 'toolsbox-registros' ),
						'pdf'           => __( '3. Comprobante PDF', 'toolsbox-registros' ),
						'notifications' => __( '4. Correos', 'toolsbox-registros' ),
					) as $key => $label ) :
						?>
						<button type="button" role="tab" id="tbreg-tab-<?php echo esc_attr( $key ); ?>" aria-controls="tbreg-panel-<?php echo esc_attr( $key ); ?>" aria-selected="<?php echo 'fields' === $key ? 'true' : 'false'; ?>" tabindex="<?php echo 'fields' === $key ? '0' : '-1'; ?>" data-tab="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?><span class="tbreg-tab-issues" hidden></span></button>
					<?php endforeach; ?>
				</div>
				<section id="tbreg-panel-fields" role="tabpanel" aria-labelledby="tbreg-tab-fields" class="tbreg-panel">
					<div class="tbreg-canvas">
						<div class="tbreg-canvas-toolbar">
							<h2><?php esc_html_e( 'Campos', 'toolsbox-registros' ); ?> (<span id="tbreg-fields-count">0</span>)</h2>
							<details class="tbreg-templates" data-tbreg-ui>
							<summary><?php esc_html_e( 'Plantillas', 'toolsbox-registros' ); ?></summary>
							<label class="screen-reader-text" for="tbreg-template"><?php esc_html_e( 'Elegir plantilla', 'toolsbox-registros' ); ?></label>
							<select id="tbreg-template">
							<?php
							foreach ( Templates::all() as $name => $template ) :
								?>
								<option value="<?php echo esc_attr( $name ); ?>"><?php echo esc_html( $template['label'] ); ?></option><?php endforeach; ?></select>
							<button type="button" class="button" id="tbreg-apply-template"><?php esc_html_e( 'Usar plantilla', 'toolsbox-registros' ); ?></button>
							</details>
							<button type="button" class="button" id="tbreg-expand-all" aria-controls="tbreg-fields"><?php esc_html_e( 'Expandir todo', 'toolsbox-registros' ); ?></button>
						</div>
						<p id="tbreg-field-status" role="status" aria-live="polite" aria-atomic="true"></p>
							<p class="description"><?php esc_html_e( 'Arrastra el asa de un campo para ordenarlo o usa las flechas para moverlo con el teclado.', 'toolsbox-registros' ); ?></p>
							<div id="tbreg-fields-empty" class="tbreg-empty">
								<h3><?php esc_html_e( 'Empieza con una plantilla', 'toolsbox-registros' ); ?></h3>
								<div class="tbreg-template-cards">
								<?php foreach ( Templates::all() as $name => $template ) : ?>
									<button type="button" class="button" data-tbreg-template="<?php echo esc_attr( $name ); ?>"><?php echo esc_html( $template['label'] ); ?></button>
								<?php endforeach; ?>
								</div>
								<p><?php esc_html_e( 'O agrega tu primer campo con el botón de abajo.', 'toolsbox-registros' ); ?></p>
							</div>
							<ul id="tbreg-fields" aria-label="<?php esc_attr_e( 'Campos activos', 'toolsbox-registros' ); ?>"></ul>
							<div id="tbreg-inserter-end">
								<button type="button" class="button" id="tbreg-add-field" aria-controls="tbreg-inserter" aria-expanded="false"><?php esc_html_e( '+ Agregar campo', 'toolsbox-registros' ); ?></button>
								<?php $this->inserter(); ?>
							</div>
							<section id="tbreg-archived" hidden><h2><?php esc_html_e( 'Campos archivados', 'toolsbox-registros' ); ?></h2><p class="description"><?php esc_html_e( 'Sus valores anteriores se conservan para las inscripciones y la exportación.', 'toolsbox-registros' ); ?></p><ul></ul></section>
					</div>
				</section>
				<?php
				$this->settings_panel( $data );
				$this->pdf_panel( $data );
				$this->notifications_panel( $settings );
				?>
				</div>
				</div>
				<div class="tbreg-mobile-savebar"><button type="submit" class="button button-primary" data-tbreg-save><?php esc_html_e( 'Guardar formulario', 'toolsbox-registros' ); ?></button><span data-tbreg-save-status aria-hidden="true"></span></div>
			</form>
		</div>
		<?php
	}

	/**
	 * Agrupa los ajustes existentes sin cambiar el esquema guardado.
	 *
	 * @param array<string,mixed> $data Formulario.
	 * @return void
	 */
	private function settings_panel( array $data ): void {
		$settings = $data['settings'];
		?>
		<section id="tbreg-panel-settings" role="tabpanel" aria-labelledby="tbreg-tab-settings" class="tbreg-panel" hidden>
			<p class="tbreg-panel-intro"><?php esc_html_e( 'Datos de la actividad, cupos y fechas, lo que se muestra al terminar y los textos de matrícula. Todo es opcional: los valores por defecto funcionan.', 'toolsbox-registros' ); ?></p>
			<nav class="tbreg-section-index" aria-label="<?php esc_attr_e( 'Secciones de la inscripción', 'toolsbox-registros' ); ?>">
				<a href="#tbreg-event-title"><?php esc_html_e( 'Evento', 'toolsbox-registros' ); ?></a>
				<a href="#tbreg-learning-content-title"><?php esc_html_e( 'Textos de matrícula', 'toolsbox-registros' ); ?></a>
				<a href="#tbreg-registration-title"><?php esc_html_e( 'Cupos y fechas', 'toolsbox-registros' ); ?></a>
				<a href="#tbreg-after-title"><?php esc_html_e( 'Al terminar', 'toolsbox-registros' ); ?></a>
				<a href="#tbreg-privacy-title"><?php esc_html_e( 'Privacidad', 'toolsbox-registros' ); ?></a>
			</nav>
			<section class="tbreg-settings-card postbox" aria-labelledby="tbreg-event-title">
				<h2 id="tbreg-event-title"><?php esc_html_e( 'Información del evento', 'toolsbox-registros' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Describe la actividad a la que se inscribirán las personas.', 'toolsbox-registros' ); ?></p>
				<div class="tbreg-settings-grid">
				<?php
				$this->control( 'tbreg_description', __( 'Descripción', 'toolsbox-registros' ), $data['description'], 'textarea' );
				$this->control( 'tbreg_settings[event][name]', __( 'Nombre del evento', 'toolsbox-registros' ), $settings['event']['name'] );
				$this->control( 'tbreg_settings[event][location]', __( 'Lugar o enlace del evento', 'toolsbox-registros' ), $settings['event']['location'] );
				$this->select_control(
					'tbreg_settings[event][modality]',
					__( 'Modalidad', 'toolsbox-registros' ),
					$settings['event']['modality'],
					array(
						'presencial' => __( 'Presencial', 'toolsbox-registros' ),
						'virtual'    => __( 'Virtual', 'toolsbox-registros' ),
						'hibrido'    => __( 'Híbrido', 'toolsbox-registros' ),
					)
				);
				$this->control( 'tbreg_settings[event][starts_at]', __( 'Inicio del evento', 'toolsbox-registros' ), $settings['event']['starts_at'], 'datetime-local' );
				$this->control( 'tbreg_settings[event][ends_at]', __( 'Fin del evento', 'toolsbox-registros' ), $settings['event']['ends_at'], 'datetime-local' );
				?>
				</div>
			</section>
			<section class="tbreg-settings-card postbox" aria-labelledby="tbreg-learning-content-title">
				<h2 id="tbreg-learning-content-title"><?php esc_html_e( 'Información para la matrícula', 'toolsbox-registros' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Textos que la persona debe leer: se imprimen en el PDF y, si lo eliges, también se muestran en el formulario antes de los campos. Escríbelos aquí una sola vez.', 'toolsbox-registros' ); ?></p>
				<?php
				$this->checkbox_control( 'tbreg_settings[information_public]', __( 'Mostrar también en el formulario público (si lo desactivas, solo salen en el PDF)', 'toolsbox-registros' ), (bool) ( $settings['information_public'] ?? true ) );
				$this->html_control(
					'tbreg_settings[learning_logistics_html]',
					__( 'Aspectos logísticos del aprendizaje', 'toolsbox-registros' ),
					$settings['learning_logistics_html'],
					'tbreg-learning-logistics'
				);
				$this->html_control(
					'tbreg_settings[enrollment_conditions_html]',
					__( 'Condiciones de la matrícula', 'toolsbox-registros' ),
					$settings['enrollment_conditions_html'],
					'tbreg-enrollment-conditions'
				);
				?>
			</section>
			<section id="tbreg-registration-settings" class="tbreg-settings-card postbox" aria-labelledby="tbreg-registration-title">
				<h2 id="tbreg-registration-title"><?php esc_html_e( 'Cupos y fechas', 'toolsbox-registros' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Define cuándo se reciben inscripciones y cómo se controlan los cupos.', 'toolsbox-registros' ); ?></p>
				<div class="tbreg-settings-grid">
					<div>
					<?php $this->control( 'tbreg_settings[capacity]', __( 'Cupo máximo', 'toolsbox-registros' ), (string) $settings['capacity'], 'number', 'tbreg-capacity' ); ?>
					<p id="tbreg-capacity-help" class="description"><?php esc_html_e( '0 = ilimitado.', 'toolsbox-registros' ); ?></p>
					</div>
					<div id="tbreg-waitlist-options" data-tbreg-dependent="waitlist">
					<?php $this->checkbox_control( 'tbreg_settings[waitlist]', __( 'Permitir lista de espera cuando se complete el cupo', 'toolsbox-registros' ), $settings['waitlist'] ); ?>
					</div>
					<?php
					$this->control( 'tbreg_settings[opens_at]', __( 'Apertura de inscripciones', 'toolsbox-registros' ), $settings['opens_at'], 'datetime-local', 'tbreg-opens-at' );
					$this->control( 'tbreg_settings[closes_at]', __( 'Cierre de inscripciones', 'toolsbox-registros' ), $settings['closes_at'], 'datetime-local' );
					$this->select_control( 'tbreg_settings[default_status]', __( 'Estado inicial', 'toolsbox-registros' ), $settings['default_status'], FormsListTable::entry_statuses() );
					?>
					<div>
					<?php
					$this->select_control(
						'tbreg_settings[prevent_duplicates]',
						__( 'Control de duplicados', 'toolsbox-registros' ),
						$settings['prevent_duplicates'],
						array(
							'none'     => __( 'Sin control', 'toolsbox-registros' ),
							'email'    => __( 'Por correo principal', 'toolsbox-registros' ),
							'document' => __( 'Por documento principal', 'toolsbox-registros' ),
						)
					);
					?>
					<p id="tbreg-duplicate-email-warning" class="tbreg-warning" role="status" hidden><?php esc_html_e( 'Para controlar duplicados por correo, asigna el rol Correo principal a un campo activo en Campos → Avanzado.', 'toolsbox-registros' ); ?></p>
					</div>
					<?php $this->checkbox_control( 'tbreg_settings[require_login]', __( 'Requerir inicio de sesión para inscribirse', 'toolsbox-registros' ), $settings['require_login'] ); ?>
				</div>
				<p class="description"><?php echo esc_html( sprintf( /* translators: %s: Zona horaria del sitio. */ __( 'Las fechas de este formulario se configuran en la zona horaria del sitio: %s.', 'toolsbox-registros' ), wp_timezone_string() ) ); ?>
				<?php if ( in_array( wp_timezone_string(), array( 'UTC', '+00:00', 'Etc/UTC', 'GMT', 'Etc/GMT' ), true ) && current_user_can( 'manage_options' ) ) : ?>
					<a href="<?php echo esc_url( admin_url( 'options-general.php#timezone_string' ) ); ?>"><?php esc_html_e( 'Configurar zona horaria', 'toolsbox-registros' ); ?></a>
				<?php endif; ?></p>
			</section>
			<section class="tbreg-settings-card postbox" aria-labelledby="tbreg-after-title">
				<h2 id="tbreg-after-title"><?php esc_html_e( 'Después de inscribirse', 'toolsbox-registros' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Elige qué verá la persona al completar su inscripción.', 'toolsbox-registros' ); ?></p>
				<fieldset class="tbreg-after-mode"><legend class="screen-reader-text"><?php esc_html_e( 'Acción después de inscribirse', 'toolsbox-registros' ); ?></legend>
					<label><input type="radio" name="tbreg_after_submit" value="message" aria-controls="tbreg-success-options" <?php checked( '' === $settings['redirect_url'] ); ?>> <?php esc_html_e( 'Mostrar mensaje', 'toolsbox-registros' ); ?></label>
					<label><input type="radio" name="tbreg_after_submit" value="redirect" aria-controls="tbreg-redirect-options" <?php checked( '' !== $settings['redirect_url'] ); ?>> <?php esc_html_e( 'Redirigir a una página', 'toolsbox-registros' ); ?></label>
				</fieldset>
				<div id="tbreg-success-options" data-tbreg-dependent="message"><?php $this->control( 'tbreg_settings[success_message]', __( 'Mensaje de éxito', 'toolsbox-registros' ), $settings['success_message'], 'textarea' ); ?></div>
				<div id="tbreg-redirect-options" data-tbreg-dependent="redirect"><?php $this->control( 'tbreg_settings[redirect_url]', __( 'Redirección después de inscribirse', 'toolsbox-registros' ), $settings['redirect_url'], 'url' ); ?></div>
				<p id="tbreg-redirect-help" class="description" <?php echo '' === $settings['redirect_url'] ? 'hidden' : ''; ?>><?php echo esc_html( sprintf( /* translators: %s: Dirección de redirección que se eliminará al guardar. */ __( 'Si guardas con «Mostrar mensaje», se quitará la redirección a %s.', 'toolsbox-registros' ), $settings['redirect_url'] ) ); ?></p>
				<?php $this->control( 'tbreg_settings[submit_label]', __( 'Texto del botón de envío', 'toolsbox-registros' ), $settings['submit_label'] ); ?>
			</section>
			<section class="tbreg-settings-card postbox" aria-labelledby="tbreg-privacy-title">
				<h2 id="tbreg-privacy-title"><?php esc_html_e( 'Privacidad y seguridad', 'toolsbox-registros' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Configura la autorización de datos y la verificación adicional contra envíos automáticos.', 'toolsbox-registros' ); ?></p>
				<?php
				$this->control( 'tbreg_settings[consent_text]', __( 'Texto de autorización de tratamiento de datos', 'toolsbox-registros' ), $settings['consent_text'], 'textarea' );
				$this->select_control(
					'tbreg_settings[captcha]',
					__( 'Verificación antispam adicional', 'toolsbox-registros' ),
					$settings['captcha'],
					array(
						'none'      => __( 'Sin captcha adicional', 'toolsbox-registros' ),
						'turnstile' => __( 'Cloudflare Turnstile', 'toolsbox-registros' ),
						'recaptcha' => __( 'Google reCAPTCHA v2', 'toolsbox-registros' ),
					)
				);
				?>
			</section>
		</section>
		<?php
	}

	/**
	 * Comprobante en PDF, organizado en pasos.
	 *
	 * @param array<string,mixed> $data Formulario.
	 * @return void
	 */
	private function pdf_panel( array $data ): void {
		$settings = $data['settings'];
		$design   = $settings['pdf'];
		$kind     = 'receipt' === $design['template'] ? 'receipt' : ( 'japanese' === $design['page_format'] ? 'sections' : 'classic' );
		$sample   = $data['id'] > 0 ? wp_nonce_url(
			add_query_arg(
				array(
					'action'  => 'tbreg_pdf_sample',
					'form_id' => $data['id'],
				),
				admin_url( 'admin-post.php' )
			),
			'tbreg_pdf_sample_' . $data['id']
		) : '';
		?>
		<section id="tbreg-panel-pdf" role="tabpanel" aria-labelledby="tbreg-tab-pdf" class="tbreg-panel" hidden>
			<section class="tbreg-settings-card postbox" aria-labelledby="tbreg-pdf-title">
				<div class="tbreg-card-heading">
					<div>
						<h2 id="tbreg-pdf-title"><?php esc_html_e( 'Comprobante en PDF', 'toolsbox-registros' ); ?></h2>
						<p class="description"><?php esc_html_e( 'Al terminar la inscripción, la persona puede descargar un PDF con sus datos. También lo descargas tú desde cada inscripción.', 'toolsbox-registros' ); ?></p>
					</div>
					<?php if ( '' !== $sample ) : ?>
						<a class="button tbreg-pdf-sample" href="<?php echo esc_url( $sample ); ?>" target="_blank" rel="noopener noreferrer" data-tbreg-dependent="pdf"><span class="dashicons dashicons-visibility" aria-hidden="true"></span> <?php esc_html_e( 'Ver PDF de ejemplo', 'toolsbox-registros' ); ?></a>
					<?php endif; ?>
				</div>
				<?php $this->checkbox_control( 'tbreg_settings[pdf_enabled]', __( 'Ofrecer PDF al inscrito', 'toolsbox-registros' ), $settings['pdf_enabled'], 'tbreg-pdf-options' ); ?>
				<div id="tbreg-pdf-options" data-tbreg-dependent="pdf">
					<p class="tbreg-pdf-sample-note" data-tbreg-dependent="pdf"><?php esc_html_e( 'El ejemplo usa lo último que guardaste: guarda antes de abrirlo para ver tus cambios.', 'toolsbox-registros' ); ?></p>
					<input type="hidden" name="tbreg_settings[pdf][template]" value="<?php echo esc_attr( $design['template'] ); ?>">
					<input type="hidden" name="tbreg_settings[pdf][page_format]" value="<?php echo esc_attr( $design['page_format'] ); ?>">
					<fieldset class="tbreg-pdf-kinds">
						<legend><?php esc_html_e( 'Paso 1 · ¿Qué tipo de PDF necesitas?', 'toolsbox-registros' ); ?></legend>
						<?php
						foreach ( array(
							'sections' => array( __( 'Formato de matrícula por secciones', 'toolsbox-registros' ), __( 'Recomendado. Cajas por sección con estilos configurables: bordes, colores, casillas y más.', 'toolsbox-registros' ) ),
							'classic'  => array( __( 'Formato de matrícula clásico', 'toolsbox-registros' ), __( 'Todos los datos en una sola caja, con espacio para la institución y condiciones.', 'toolsbox-registros' ) ),
							'receipt'  => array( __( 'Constancia sencilla', 'toolsbox-registros' ), __( 'Una página con los datos enviados y un texto libre. Ideal para eventos.', 'toolsbox-registros' ) ),
						) as $value => $texts ) :
							?>
							<label class="tbreg-choice-card"><input type="radio" name="tbreg_pdf_kind" value="<?php echo esc_attr( $value ); ?>" <?php checked( $kind, $value ); ?>><span><strong><?php echo esc_html( $texts[0] ); ?></strong><small><?php echo esc_html( $texts[1] ); ?></small></span></label>
						<?php endforeach; ?>
					</fieldset>

					<details class="tbreg-step" open>
						<summary><span class="tbreg-step-title"><?php esc_html_e( 'Paso 2 · Membrete, logo y colores', 'toolsbox-registros' ); ?></span><span class="tbreg-step-help"><?php esc_html_e( 'La imagen de fondo de cada página, el logo y los colores principales.', 'toolsbox-registros' ); ?></span></summary>
						<div class="tbreg-step-body">
							<div class="tbreg-settings-grid">
								<div>
								<?php
								$this->select_control(
									'tbreg_settings[pdf][page_background]',
									__( 'Fondo de las páginas', 'toolsbox-registros' ),
									$design['page_background'],
									array(
										'none'    => __( 'Sin membrete (banda de color con el título)', 'toolsbox-registros' ),
										'codwelt' => __( 'Membrete CodWelt', 'toolsbox-registros' ),
										'custom'  => __( 'Mi propio membrete (imagen tamaño carta)', 'toolsbox-registros' ),
									)
								);
								$this->background_control( $design['page_background_id'] );
								?>
								</div>
								<div data-tbreg-dependent="pdf_enrollment"><?php $this->logo_control( $design['logo_id'] ); ?></div>
							</div>
							<div class="tbreg-settings-grid">
								<?php
								$this->select_control(
									'tbreg_settings[pdf][page_size]',
									__( 'Tamaño de página', 'toolsbox-registros' ),
									$design['page_size'],
									array(
										'letter' => __( 'Carta', 'toolsbox-registros' ),
										'legal'  => __( 'Legal', 'toolsbox-registros' ),
										'oficio' => __( 'Oficio', 'toolsbox-registros' ),
										'a4'     => __( 'A4', 'toolsbox-registros' ),
										'custom' => __( 'Personalizado', 'toolsbox-registros' ),
									)
								);
								$this->control( 'tbreg_settings[pdf][page_height]', __( 'Alto personalizado (pt)', 'toolsbox-registros' ), (string) $design['page_height'], 'number' );
								$this->select_control(
									'tbreg_settings[pdf][background_fit]',
									__( 'Ajuste del fondo', 'toolsbox-registros' ),
									$design['background_fit'],
									array(
										'page' => __( 'Estirar a toda la página', 'toolsbox-registros' ),
										'top'  => __( 'Ancho completo, pegado arriba', 'toolsbox-registros' ),
									)
								);
								?>
							</div>
							<p class="description"><?php esc_html_e( 'Para un formato de una sola hoja larga como el del cliente, usa Personalizado con unos 1550 pt.', 'toolsbox-registros' ); ?></p>
							<div class="tbreg-pdf-colors">
								<?php
								$this->control( 'tbreg_settings[pdf][primary_color]', __( 'Color principal', 'toolsbox-registros' ), $design['primary_color'], 'color' );
								$this->control( 'tbreg_settings[pdf][accent_color]', __( 'Color de los títulos de sección', 'toolsbox-registros' ), $design['accent_color'], 'color' );
								?>
							</div>
							<div data-tbreg-dependent="pdf_enrollment">
								<?php
								$this->checkbox_control( 'tbreg_settings[pdf][watermark]', __( 'Usar el logo como marca de agua de fondo', 'toolsbox-registros' ), $design['watermark'] );
								$this->merge_control( 'tbreg_settings[pdf][title]', __( 'Título del documento', 'toolsbox-registros' ), $design['title'], 'text', 'tbreg-pdf-document-title' );
								echo '<p class="description">' . esc_html__( 'Si lo dejas vacío, el formato por secciones usa «Formato de inscripción y matrícula» y el clásico, el nombre del sitio.', 'toolsbox-registros' ) . '</p>';
								$this->title_style_control( $design );
								?>
								<div class="tbreg-settings-grid">
					<?php $this->font_picker( 'fallback', (int) $design['fallback_font_id'] ); ?>
									<?php $this->font_picker( 'body', (int) $design['body_font_id'] ); ?>
									<?php $this->font_picker( 'section', (int) $design['section_font_id'] ); ?>
								</div>
								<?php
								$this->checkbox_control( 'tbreg_settings[pdf][show_form_title]', __( 'Mostrar el nombre del formulario en el encabezado (cuando no hay subtítulo, se usa como subtítulo)', 'toolsbox-registros' ), (bool) $design['show_form_title'] );
								$this->merge_control( 'tbreg_settings[pdf][subtitle]', __( 'Subtítulo (una línea por renglón)', 'toolsbox-registros' ), $design['subtitle'], 'textarea', 'tbreg-pdf-subtitle' );
								$this->subtitle_style_control( $design );
								// Opcional: sin personalizar, el resaltado usa el color del texto que lo rodea.
								$highlight_custom = '' !== (string) $design['highlight_color'];
								echo '<div class="tbreg-control tbreg-style-color" role="group" aria-label="' . esc_attr__( 'Color del resaltado [[texto]]', 'toolsbox-registros' ) . '"><span>' . esc_html__( 'Color del resaltado [[texto]]', 'toolsbox-registros' ) . '</span><span class="tbreg-style-color-row">';
								echo '<label><input type="checkbox" data-tbreg-color-toggle' . checked( $highlight_custom, true, false ) . '> ' . esc_html__( 'Personalizar', 'toolsbox-registros' ) . '</label>';
								echo '<input type="color" name="tbreg_settings[pdf][highlight_color]" value="' . esc_attr( $highlight_custom ? (string) $design['highlight_color'] : (string) $design['primary_color'] ) . '" aria-label="' . esc_attr__( 'Color del resaltado [[texto]]', 'toolsbox-registros' ) . '"' . disabled( ! $highlight_custom, true, false ) . '></span></div>';
								echo '<p class="description">' . esc_html__( 'Si lo dejas vacío se usa «Formato de inscripción y matrícula» y el nombre del formulario. Los caracteres japoneses, chinos o coreanos solo se imprimen con una fuente propia que los tenga.', 'toolsbox-registros' ) . '</p>';
								$this->header_label_control( $design, $data['fields'] ?? array() );
								?>
							</div>
						</div>
					</details>

					<details class="tbreg-step">
						<summary><span class="tbreg-step-title"><?php esc_html_e( 'Paso 3 · Qué incluye el PDF', 'toolsbox-registros' ); ?></span><span class="tbreg-step-help"><?php esc_html_e( 'Casillas, foto, firmas, espacio de la institución y textos.', 'toolsbox-registros' ); ?></span></summary>
						<div class="tbreg-step-body">
							<div data-tbreg-dependent="pdf_receipt"><?php $this->control( 'tbreg_settings[receipt_text]', __( 'Texto de la segunda página', 'toolsbox-registros' ), $settings['receipt_text'], 'textarea' ); ?></div>
							<div data-tbreg-dependent="pdf_enrollment">
								<?php
								$this->checkbox_control( 'tbreg_settings[pdf][page_numbers]', __( 'Mostrar números de página', 'toolsbox-registros' ), $design['page_numbers'] );
								$this->block_order_control( $design['block_order'] );
								$this->checkbox_control( 'tbreg_settings[pdf][show_options]', __( 'Mostrar todas las opciones con casillas y marcar las elegidas', 'toolsbox-registros' ), $design['show_options'] );
								$this->checkbox_control( 'tbreg_settings[pdf][photo_box]', __( 'Incluir recuadro para la foto', 'toolsbox-registros' ), $design['photo_box'] );
								echo '<p class="description">' . esc_html__( 'Consejo: los campos de opciones de medio o tercio de ancho se imprimen lado a lado. Si las opciones tienen la forma «Fila | Opción» (por ejemplo «Sábados | 8:00 a 11:00»), se imprimen como cuadrícula.', 'toolsbox-registros' ) . '</p>';
								echo '<div class="tbreg-settings-grid">';
								$this->control( 'tbreg_settings[pdf][signatures]', __( 'Firmas (una por línea)', 'toolsbox-registros' ), $design['signatures'], 'textarea' );
								$this->control( 'tbreg_settings[pdf][office_fields]', __( 'Espacio de uso exclusivo de la institución (un dato por línea)', 'toolsbox-registros' ), $design['office_fields'], 'textarea' );
								echo '</div>';
								$this->control( 'tbreg_settings[pdf][footer]', __( 'Pie de página', 'toolsbox-registros' ), $design['footer'] );
								$this->select_control(
									'tbreg_settings[pdf][office_style]',
									__( 'Espacio de la institución', 'toolsbox-registros' ),
									$design['office_style'],
									array(
										'box'   => __( 'En caja', 'toolsbox-registros' ),
										'lines' => __( 'Solo líneas', 'toolsbox-registros' ),
									)
								);
								$this->control( 'tbreg_settings[pdf][office_title]', __( 'Leyenda de la institución', 'toolsbox-registros' ), $design['office_title'] );
								$this->control( 'tbreg_settings[pdf][office_label_size]', __( 'Tamaño de etiquetas (0: automático)', 'toolsbox-registros' ), (string) $design['office_label_size'], 'number' );
								$this->select_control(
									'tbreg_settings[pdf][signature_style]',
									__( 'Firmas', 'toolsbox-registros' ),
									$design['signature_style'],
									array(
										'box'   => __( 'En caja', 'toolsbox-registros' ),
										'lines' => __( 'Solo líneas', 'toolsbox-registros' ),
									)
								);
								?>
								<div class="tbreg-info-box">
									<p><?php esc_html_e( 'Los «Aspectos logísticos» y las «Condiciones de la matrícula» de la pestaña Inscripción ya se imprimen al final del PDF. Usa los campos de abajo solo para textos que deban salir únicamente en el PDF.', 'toolsbox-registros' ); ?></p>
								</div>
								<details class="tbreg-subsection">
									<summary><?php esc_html_e( 'Textos solo para el PDF (opcional)', 'toolsbox-registros' ); ?></summary>
									<?php
									$this->control( 'tbreg_settings[pdf][intro]', __( 'Texto introductorio', 'toolsbox-registros' ), $design['intro'], 'textarea' );
									$this->control( 'tbreg_settings[pdf][terms]', __( 'Condiciones adicionales', 'toolsbox-registros' ), $design['terms'], 'textarea' );
									$this->control( 'tbreg_settings[pdf][closing_text]', __( 'Texto de cierre', 'toolsbox-registros' ), $design['closing_text'], 'textarea' );
									echo '<p class="description">' . esc_html__( 'Empieza una línea con «## » para crear un título de sección. Encierra una línea entre ** para resaltarla en negrita.', 'toolsbox-registros' ) . '</p>';
									?>
								</details>
							</div>
						</div>
					</details>

					<details class="tbreg-step" data-tbreg-dependent="pdf_compact">
						<summary><span class="tbreg-step-title"><?php esc_html_e( 'Paso 4 · Estilo de las cajas', 'toolsbox-registros' ); ?></span><span class="tbreg-step-help"><?php esc_html_e( 'Empieza con un estilo listo y ajusta solo lo que quieras cambiar.', 'toolsbox-registros' ); ?></span></summary>
						<div class="tbreg-step-body"><?php $this->style_panel( $design['style'] ); ?></div>
					</details>

					<details class="tbreg-step">
						<summary><span class="tbreg-step-title"><?php esc_html_e( 'Paso 5 · Márgenes y alineación', 'toolsbox-registros' ); ?></span><span class="tbreg-step-help"><?php esc_html_e( 'Dónde empiezan y terminan los datos en la hoja y hacia qué lado se alinean.', 'toolsbox-registros' ); ?></span></summary>
						<div class="tbreg-step-body tbreg-page-layout">
							<div class="tbreg-page-controls">
								<?php
								$this->range_control( 'top_margin', __( 'Espacio arriba (primera página)', 'toolsbox-registros' ), __( 'Súbelo si los datos se montan sobre el membrete o el logo.', 'toolsbox-registros' ), $design['top_margin'], 0, 200 );
								$this->range_control( 'bottom_margin', __( 'Espacio abajo', 'toolsbox-registros' ), __( 'Súbelo si el contenido tapa el pie de página del membrete.', 'toolsbox-registros' ), $design['bottom_margin'], 0, 200 );
								$this->range_control( 'field_padding', __( 'Separación entre datos', 'toolsbox-registros' ), __( 'Distancia entre un dato y el siguiente. Menos espacio, menos páginas.', 'toolsbox-registros' ), $design['field_padding'], 8, 60 );
								$this->align_control( 'text_alignment', __( 'Alineación de los textos', 'toolsbox-registros' ), $design['text_alignment'] );
								$this->align_control( 'title_alignment', __( 'Alineación de los títulos', 'toolsbox-registros' ), $design['title_alignment'] );
								?>
								<p class="description"><?php esc_html_e( 'En las páginas siguientes el contenido empieza solo debajo del membrete.', 'toolsbox-registros' ); ?></p>
							</div>
							<figure class="tbreg-page-diagram" data-tbreg-page data-codwelt="<?php echo esc_url( TBREG_URL . 'assets/pdf/codwelt-membrete.jpg' ); ?>" aria-hidden="true">
								<div class="tbreg-page-sheet">
									<img alt="" hidden>
									<div class="tbreg-page-band"></div>
									<div class="tbreg-page-top"><span><?php esc_html_e( 'Espacio arriba', 'toolsbox-registros' ); ?></span></div>
									<div class="tbreg-page-content">
										<i class="tbreg-page-title"></i><i></i><i></i><i></i><i class="tbreg-page-title"></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i>
									</div>
									<div class="tbreg-page-bottom"><span><?php esc_html_e( 'Espacio abajo', 'toolsbox-registros' ); ?></span></div>
								</div>
								<figcaption><?php esc_html_e( 'Primera página', 'toolsbox-registros' ); ?></figcaption>
							</figure>
						</div>
					</details>
				</div>
			</section>
		</section>
		<?php
	}

	/**
	 * Configuración de correos existente, pendiente del servicio de envío.
	 *
	 * @param array<string,mixed> $settings Ajustes guardados.
	 * @return void
	 */
	private function notifications_panel( array $settings ): void {
		?>
		<section id="tbreg-panel-notifications" role="tabpanel" aria-labelledby="tbreg-tab-notifications" class="tbreg-panel" hidden>
			<div class="notice notice-info inline"><p><?php esc_html_e( 'El envío de correos llega en la próxima versión; la configuración ya se guarda.', 'toolsbox-registros' ); ?></p></div>
			<section class="tbreg-settings-card postbox" aria-labelledby="tbreg-notify-admin-title">
				<h2 id="tbreg-notify-admin-title"><?php esc_html_e( 'Aviso al administrador', 'toolsbox-registros' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Prepara los destinatarios y el asunto del aviso de una nueva inscripción.', 'toolsbox-registros' ); ?></p>
				<?php $this->checkbox_control( 'tbreg_settings[notify_admin][enabled]', __( 'Avisar al administrador', 'toolsbox-registros' ), $settings['notify_admin']['enabled'], 'tbreg-notify-admin-options' ); ?>
				<div id="tbreg-notify-admin-options" data-tbreg-dependent="notify_admin">
				<?php
				$this->control( 'tbreg_settings[notify_admin][to]', __( 'Destinatarios (correos separados por coma)', 'toolsbox-registros' ), $settings['notify_admin']['to'] );
				$this->merge_control( 'tbreg_settings[notify_admin][subject]', __( 'Asunto para el administrador', 'toolsbox-registros' ), $settings['notify_admin']['subject'], 'text', 'tbreg-admin-subject' );
				?>
				</div>
			</section>
			<section class="tbreg-settings-card postbox" aria-labelledby="tbreg-confirm-attendee-title">
				<h2 id="tbreg-confirm-attendee-title"><?php esc_html_e( 'Confirmación al inscrito', 'toolsbox-registros' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Prepara el correo que recibirá la persona inscrita.', 'toolsbox-registros' ); ?></p>
				<?php $this->checkbox_control( 'tbreg_settings[confirm_attendee][enabled]', __( 'Confirmar al inscrito por correo', 'toolsbox-registros' ), $settings['confirm_attendee']['enabled'], 'tbreg-confirm-attendee-options' ); ?>
				<div id="tbreg-confirm-attendee-options" data-tbreg-dependent="confirm_attendee">
				<?php
				$this->merge_control( 'tbreg_settings[confirm_attendee][subject]', __( 'Asunto para el inscrito', 'toolsbox-registros' ), $settings['confirm_attendee']['subject'], 'text', 'tbreg-attendee-subject' );
				$this->merge_control( 'tbreg_settings[confirm_attendee][body]', __( 'Mensaje para el inscrito', 'toolsbox-registros' ), $settings['confirm_attendee']['body'], 'textarea', 'tbreg-attendee-body' );
				?>
				</div>
			</section>
			<p id="tbreg-merge-status" role="status" aria-live="polite" aria-atomic="true"></p>
			<div id="tbreg-merge-picker" class="tbreg-merge-picker" role="dialog" aria-labelledby="tbreg-merge-title" data-tbreg-ui hidden>
				<div class="tbreg-inserter-heading"><h3 id="tbreg-merge-title"><?php esc_html_e( 'Insertar dato', 'toolsbox-registros' ); ?></h3><button type="button" class="button" id="tbreg-merge-close"><?php esc_html_e( 'Cerrar', 'toolsbox-registros' ); ?></button></div>
				<label for="tbreg-merge-search"><?php esc_html_e( 'Buscar dato por nombre', 'toolsbox-registros' ); ?></label>
				<input type="search" id="tbreg-merge-search" autocomplete="off">
				<div id="tbreg-merge-choices"></div>
				<p id="tbreg-merge-empty" role="status" hidden><?php esc_html_e( 'No se encontraron datos.', 'toolsbox-registros' ); ?></p>
			</div>
		</section>
		<?php
	}

	/**
	 * Asunto o mensaje con selector de datos por etiqueta.
	 *
	 * @param string $name Nombre del control.
	 * @param string $label Etiqueta visible.
	 * @param string $value Texto guardado.
	 * @param string $type Tipo de control.
	 * @param string $id Identificador único.
	 * @return void
	 */
	private function merge_control( string $name, string $label, string $value, string $type, string $id ): void {
		echo '<div class="tbreg-merge-control">';
		$this->control( $name, $label, $value, $type, $id );
		echo '<button type="button" class="button" data-tbreg-merge-target="' . esc_attr( $id ) . '" aria-haspopup="dialog" aria-controls="tbreg-merge-picker" aria-expanded="false" hidden>' . esc_html__( 'Insertar dato ▾', 'toolsbox-registros' ) . '<span class="screen-reader-text">: ' . esc_html( $label ) . '</span></button></div>';
	}

	/**
	 * Catálogo único que se abre en la posición de inserción elegida.
	 *
	 * @return void
	 */
	private function inserter(): void {
		$groups = array(
			__( 'Texto y contacto', 'toolsbox-registros' ) => array( 'text', 'textarea', 'email', 'tel', 'document', 'url' ),
			__( 'Selección', 'toolsbox-registros' )        => array( 'select', 'radio', 'checkbox' ),
			__( 'Fecha y número', 'toolsbox-registros' )   => array( 'date', 'time', 'number' ),
			__( 'Especiales', 'toolsbox-registros' )       => array( 'photo', 'consent', 'hidden' ),
			__( 'Diseño', 'toolsbox-registros' )           => array( 'heading' ),
		);
		$types  = Templates::types();
		?>
		<section id="tbreg-inserter" class="tbreg-inserter" role="dialog" aria-labelledby="tbreg-inserter-title" data-tbreg-ui hidden>
			<div class="tbreg-inserter-heading"><h3 id="tbreg-inserter-title"><?php esc_html_e( 'Agregar un campo', 'toolsbox-registros' ); ?></h3><button type="button" class="button" id="tbreg-close-inserter"><?php esc_html_e( 'Cerrar', 'toolsbox-registros' ); ?></button></div>
			<label for="tbreg-inserter-search"><?php esc_html_e( 'Buscar tipo de campo', 'toolsbox-registros' ); ?></label>
			<input type="search" id="tbreg-inserter-search" autocomplete="off">
			<p id="tbreg-inserter-empty" role="status" hidden><?php esc_html_e( 'No se encontraron tipos de campo.', 'toolsbox-registros' ); ?></p>
			<div class="tbreg-inserter-groups">
			<?php foreach ( $groups as $label => $members ) : ?>
				<div class="tbreg-inserter-group"><h4><?php echo esc_html( $label ); ?></h4><div class="tbreg-inserter-types">
				<?php foreach ( $members as $type ) : ?>
					<button type="button" class="button tbreg-add-field" data-type="<?php echo esc_attr( $type ); ?>"><?php echo esc_html( $types[ $type ] ); ?></button>
				<?php endforeach; ?>
				</div></div>
			<?php endforeach; ?>
			</div>
		</section>
		<?php
	}

	/**
	 * Panel compartido por todas las pestañas, con controles POST únicos.
	 *
	 * @param array<string,mixed> $data Formulario guardado.
	 * @param string              $entries_url Listado filtrado autorizado.
	 * @return void
	 */
	private function publish_panel( array $data, string $entries_url ): void {
		$settings = $data['settings'];
		$statuses = FormsListTable::form_statuses();
		if ( 'trash' !== $data['status'] ) {
			unset( $statuses['trash'] );
		}
		$updated = '' !== $data['updated_at'] ? strtotime( $data['updated_at'] . ' UTC' ) : false;
		$status  = $updated ? sprintf( /* translators: %s: Tiempo transcurrido desde el último guardado. */ __( 'Guardado hace %s', 'toolsbox-registros' ), human_time_diff( $updated ) ) : __( 'Sin guardar', 'toolsbox-registros' );
		$preview = wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'tbreg_preview_form',
					'id'     => $data['id'],
				),
				admin_url( 'admin-post.php' )
			),
			'tbreg_preview_form_' . $data['id']
		);
		?>
		<aside class="tbreg-publish postbox" aria-labelledby="tbreg-publish-title">
			<h2 id="tbreg-publish-title"><?php esc_html_e( 'Publicar', 'toolsbox-registros' ); ?></h2>
			<?php $this->select_control( 'tbreg_status', __( 'Estado del formulario', 'toolsbox-registros' ), $data['status'], $statuses ); ?>
			<p id="tbreg-email-warning" class="tbreg-warning" role="status" hidden><?php esc_html_e( 'No hay un campo con el rol Correo principal. Puedes publicar, pero no se podrá identificar el correo del inscrito.', 'toolsbox-registros' ); ?></p>
			<details class="tbreg-publish-details" open>
				<summary><?php esc_html_e( 'Cupos, fechas y vista previa', 'toolsbox-registros' ); ?></summary>
				<p><strong><?php esc_html_e( 'Inscritos / cupo:', 'toolsbox-registros' ); ?></strong>
				<?php if ( $data['id'] > 0 && current_user_can( 'tbreg_view_entries' ) ) : ?>
					<a href="<?php echo esc_url( $entries_url ); ?>"><?php echo esc_html( number_format_i18n( $data['entries_count'] ) ); ?></a>
				<?php else : ?>
					<?php echo esc_html( number_format_i18n( $data['entries_count'] ) ); ?>
				<?php endif; ?>
				/ <span id="tbreg-capacity-summary"><?php echo esc_html( $settings['capacity'] > 0 ? number_format_i18n( $settings['capacity'] ) : '∞' ); ?></span></p>
				<progress id="tbreg-capacity-progress" aria-label="<?php esc_attr_e( 'Ocupación del cupo', 'toolsbox-registros' ); ?>" data-count="<?php echo esc_attr( (string) $data['entries_count'] ); ?>" max="<?php echo esc_attr( (string) max( 1, $settings['capacity'] ) ); ?>" value="<?php echo esc_attr( (string) min( $data['entries_count'], max( 1, $settings['capacity'] ) ) ); ?>" <?php echo $settings['capacity'] > 0 ? '' : 'hidden'; ?>></progress>
				<p class="description"><?php esc_html_e( 'El contador incluye las inscripciones que ocupan cupo.', 'toolsbox-registros' ); ?></p>
				<p><strong><?php esc_html_e( 'Abre:', 'toolsbox-registros' ); ?></strong> <span id="tbreg-opens-summary"><?php echo esc_html( '' !== $settings['opens_at'] ? substr( str_replace( 'T', ' ', $settings['opens_at'] ), 0, 16 ) : __( 'Sin fecha', 'toolsbox-registros' ) ); ?></span><br>
				<strong><?php esc_html_e( 'Cierra:', 'toolsbox-registros' ); ?></strong> <span id="tbreg-closes-summary"><?php echo esc_html( '' !== $settings['closes_at'] ? substr( str_replace( 'T', ' ', $settings['closes_at'] ), 0, 16 ) : __( 'Sin fecha', 'toolsbox-registros' ) ); ?></span> <a href="#tbreg-opens-at" data-tbreg-settings-link><?php esc_html_e( 'Cambiar fechas', 'toolsbox-registros' ); ?></a></p>
				<p class="description"><?php echo esc_html( sprintf( /* translators: %s: Zona horaria del sitio. */ __( 'Hora del sitio: %s.', 'toolsbox-registros' ), wp_timezone_string() ) ); ?>
				<?php if ( in_array( wp_timezone_string(), array( 'UTC', '+00:00', 'Etc/UTC', 'GMT', 'Etc/GMT' ), true ) && current_user_can( 'manage_options' ) ) : ?>
					<a href="<?php echo esc_url( admin_url( 'options-general.php#timezone_string' ) ); ?>"><?php esc_html_e( 'Configurar zona horaria', 'toolsbox-registros' ); ?></a>
				<?php endif; ?></p>
				<?php if ( $data['id'] > 0 ) : ?>
					<a class="button" id="tbreg-preview-link" target="_blank" rel="noopener noreferrer" href="<?php echo esc_url( $preview ); ?>"><?php esc_html_e( 'Vista previa', 'toolsbox-registros' ); ?><span class="screen-reader-text"> <?php esc_html_e( '(abre una pestaña nueva)', 'toolsbox-registros' ); ?></span></a>
					<p class="description"><?php esc_html_e( 'Muestra la última versión guardada, sin enviar inscripciones.', 'toolsbox-registros' ); ?></p>
				<?php else : ?>
					<p class="description"><?php esc_html_e( 'Guarda el formulario para ver la vista previa.', 'toolsbox-registros' ); ?></p>
				<?php endif; ?>
			</details>
			<section id="tbreg-review" class="tbreg-review" data-level="ok" aria-labelledby="tbreg-review-title" data-tbreg-ui hidden>
				<h3 id="tbreg-review-title"><?php esc_html_e( 'Revisión', 'toolsbox-registros' ); ?></h3>
				<p id="tbreg-review-status" class="tbreg-review-status" role="status" aria-live="polite" aria-atomic="true"></p>
				<ul id="tbreg-review-list" class="tbreg-review-list"></ul>
			</section>
			<p id="tbreg-builder-status" role="status" aria-live="polite" aria-atomic="true"><?php echo esc_html( $status ); ?></p>
			<button type="submit" class="button button-primary button-large" data-tbreg-save><?php esc_html_e( 'Guardar formulario', 'toolsbox-registros' ); ?></button>
			<span class="tbreg-save-shortcut" aria-hidden="true">Ctrl / ⌘ + S</span>
		</aside>
		<?php
	}

	/**
	 * Renderiza un control de texto con etiqueta asociada.
	 *
	 * @param string $name Nombre interno.
	 * @param string $label Etiqueta visible.
	 * @param string $value Valor guardado.
	 * @param string $type Tipo de control.
	 * @param string $id Identificador opcional para enlaces y foco.
	 * @return void
	 */
	private function control( string $name, string $label, string $value, string $type = 'text', string $id = '' ): void {
		echo '<label class="tbreg-control"><span>' . esc_html( $label ) . '</span>';
		if ( 'textarea' === $type ) {
			echo '<textarea name="' . esc_attr( $name ) . '"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . ' rows="4">' . esc_textarea( $value ) . '</textarea>';
		} else {
			$value = 'datetime-local' === $type ? str_replace( ' ', 'T', $value ) : $value;
			echo '<input type="' . esc_attr( $type ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . ( '' !== $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . ( 'number' === $type ? ' min="0" step="1"' : '' ) . '>';
		}
		echo '</label>';
	}

	/**
	 * Renderiza un editor HTML de WordPress para un ajuste del formulario.
	 *
	 * @param string $name Nombre interno.
	 * @param string $label Etiqueta visible.
	 * @param string $value Valor guardado.
	 * @param string $id Identificador único del editor.
	 * @return void
	 */
	private function html_control( string $name, string $label, string $value, string $id ): void {
		echo '<div class="tbreg-control tbreg-html-control"><span>' . esc_html( $label ) . '</span>';
		wp_editor(
			$value,
			$id,
			array(
				'textarea_name' => $name,
				'textarea_rows' => 8,
				'media_buttons' => false,
				'quicktags'     => true,
				'teeny'         => true,
			)
		);
		echo '</div>';
	}

	/**
	 * Renderiza una lista de selección etiquetada.
	 *
	 * @param string               $name Nombre interno.
	 * @param string               $label Etiqueta visible.
	 * @param string               $value Valor guardado.
	 * @param array<string,string> $options Opciones del control.
	 * @return void
	 */
	private function select_control( string $name, string $label, string $value, array $options ): void {
		echo '<label class="tbreg-control"><span>' . esc_html( $label ) . '</span><select name="' . esc_attr( $name ) . '">';
		foreach ( $options as $key => $text ) {
			echo '<option value="' . esc_attr( $key ) . '" ' . selected( $key, $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></label>';
	}

	/**
	 * Renderiza el orden de los bloques del PDF por secciones.
	 *
	 * @param array<string> $order Orden normalizado.
	 */
	private function block_order_control( array $order ): void {
		$labels = array(
			'fields'     => __( 'Datos y campos', 'toolsbox-registros' ),
			'office'     => __( 'Institución', 'toolsbox-registros' ),
			'intro'      => __( 'Introducción', 'toolsbox-registros' ),
			'logistics'  => __( 'Aspectos logísticos', 'toolsbox-registros' ),
			'conditions' => __( 'Condiciones', 'toolsbox-registros' ),
			'terms'      => __( 'Condiciones adicionales', 'toolsbox-registros' ),
			'consent'    => __( 'Validación', 'toolsbox-registros' ),
			'closing'    => __( 'Texto de cierre', 'toolsbox-registros' ),
			'signatures' => __( 'Firmas', 'toolsbox-registros' ),
		);
		echo '<fieldset class="tbreg-pdf-block-order"><legend>' . esc_html__( 'Orden de las partes', 'toolsbox-registros' ) . '</legend><p class="description">' . esc_html__( 'Arrastra las partes para cambiar el orden. El formato por defecto conserva el orden actual.', 'toolsbox-registros' ) . '</p><ol data-tbreg-pdf-order>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Textos traducibles escapados individualmente.
		foreach ( $order as $key ) {
			if ( ! isset( $labels[ $key ] ) ) {
				continue;
			}
			echo '<li draggable="true" tabindex="0"><span class="dashicons dashicons-menu" aria-hidden="true"></span><span>' . esc_html( $labels[ $key ] ) . '</span><input type="hidden" name="tbreg_settings[pdf][block_order][]" value="' . esc_attr( $key ) . '"></li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Todas las variables se escapan en la expresión.
		}
		echo '</ol></fieldset>';
	}

	/**
	 * Etiquetas de los estilos del PDF, agrupadas como se muestran en el editor.
	 *
	 * @return array<string,array<string,array{0:string,1?:array<string,string>}>>
	 */
	private static function style_groups(): array {
		$align = array(
			'left'   => __( 'Izquierda', 'toolsbox-registros' ),
			'center' => __( 'Centrada', 'toolsbox-registros' ),
			'right'  => __( 'Derecha', 'toolsbox-registros' ),
		);
		return array(
			__( 'Cajas de sección', 'toolsbox-registros' ) => array(
				'section_header'           => array(
					__( 'Título de sección', 'toolsbox-registros' ),
					array(
						'band' => __( 'Banda de ancho completo', 'toolsbox-registros' ),
						'tab'  => __( 'Pestaña sobre el borde', 'toolsbox-registros' ),
						'none' => __( 'Solo texto', 'toolsbox-registros' ),
					),
				),
				'section_title_background' => array( __( 'Fondo del título (sin personalizar: color de títulos de sección)', 'toolsbox-registros' ) ),
				'section_title_color'      => array( __( 'Texto del título', 'toolsbox-registros' ) ),
				'section_title_size'       => array( __( 'Tamaño del título (pt)', 'toolsbox-registros' ) ),
				'section_title_radius'     => array( __( 'Radio de la pestaña (pt)', 'toolsbox-registros' ) ),
				'section_title_uppercase'  => array( __( 'Títulos en mayúsculas', 'toolsbox-registros' ) ),
				'section_title_alignment'  => array( __( 'Alineación del título', 'toolsbox-registros' ), array( 'inherit' => __( 'Igual que los títulos', 'toolsbox-registros' ) ) + $align ),
				'card_border_color'        => array( __( 'Borde de las cajas (sin personalizar: color de títulos de sección)', 'toolsbox-registros' ) ),
				'card_border_width'        => array( __( 'Grosor del borde (pt, 0 sin borde)', 'toolsbox-registros' ) ),
				'card_radius'              => array( __( 'Radio de las esquinas (pt)', 'toolsbox-registros' ) ),
				'card_background'          => array( __( 'Fondo de las cajas (sin personalizar: transparente)', 'toolsbox-registros' ) ),
				'card_padding_x'           => array( __( 'Relleno horizontal (pt)', 'toolsbox-registros' ) ),
				'card_padding_y'           => array( __( 'Relleno vertical (pt)', 'toolsbox-registros' ) ),
				'card_gap'                 => array( __( 'Separación entre cajas (pt)', 'toolsbox-registros' ) ),
			),
			__( 'Títulos de los grupos de opciones', 'toolsbox-registros' ) => array(
				'group_title_background' => array( __( 'Fondo (sin personalizar: color de títulos de sección)', 'toolsbox-registros' ) ),
				'group_title_color'      => array( __( 'Texto', 'toolsbox-registros' ) ),
				'group_title_width'      => array(
					__( 'Ancho de la banda', 'toolsbox-registros' ),
					array(
						'fit'  => __( 'Ajustada al texto', 'toolsbox-registros' ),
						'full' => __( 'Todo el ancho del campo', 'toolsbox-registros' ),
					),
				),
				'group_title_alignment'  => array( __( 'Alineación', 'toolsbox-registros' ), array( 'inherit' => __( 'Igual que los títulos', 'toolsbox-registros' ) ) + $align ),
				'group_title_radius'     => array( __( 'Radio de las esquinas (pt)', 'toolsbox-registros' ) ),
				'group_title_gap'        => array( __( 'Espacio extra entre el título y sus opciones (pt)', 'toolsbox-registros' ) ),
				'group_spacing'          => array( __( 'Espacio extra antes de cada grupo de opciones (pt)', 'toolsbox-registros' ) ),
			),
			__( 'Campos de texto', 'toolsbox-registros' )  => array(
				'input_style'          => array(
					__( 'Estilo de los campos', 'toolsbox-registros' ),
					array(
						'underline' => __( 'Etiqueta arriba y línea debajo', 'toolsbox-registros' ),
						'inline'    => __( 'Etiqueta y línea en el mismo renglón', 'toolsbox-registros' ),
						'box'       => __( 'Etiqueta arriba y recuadro', 'toolsbox-registros' ),
					),
				),
				'input_label_position' => array(
					__( 'Posición de la etiqueta', 'toolsbox-registros' ),
					array(
						'above'  => __( 'Encima de la línea', 'toolsbox-registros' ),
						'inline' => __( 'A la izquierda, en el mismo renglón', 'toolsbox-registros' ),
					),
				),
				'label_color'          => array( __( 'Color de las etiquetas', 'toolsbox-registros' ) ),
				'label_size'           => array( __( 'Tamaño de las etiquetas (pt)', 'toolsbox-registros' ) ),
				'label_uppercase'      => array( __( 'Etiquetas en mayúsculas', 'toolsbox-registros' ) ),
				'label_bold'           => array( __( 'Etiquetas en negrita', 'toolsbox-registros' ) ),
				'value_color'          => array( __( 'Color de las respuestas', 'toolsbox-registros' ) ),
				'input_line_color'     => array( __( 'Color de líneas y recuadros', 'toolsbox-registros' ) ),
				'input_line_width'     => array( __( 'Grosor de líneas y recuadros (pt)', 'toolsbox-registros' ) ),
				'input_background'     => array( __( 'Fondo del recuadro (sin personalizar: transparente)', 'toolsbox-registros' ) ),
				'input_radius'         => array( __( 'Radio del recuadro (pt)', 'toolsbox-registros' ) ),
			),
			__( 'Casillas y radios', 'toolsbox-registros' ) => array(
				'checkbox_position'     => array(
					__( 'Posición de la casilla', 'toolsbox-registros' ),
					array(
						'before' => __( 'Antes del texto', 'toolsbox-registros' ),
						'after'  => __( 'Después del texto, alineadas en columna', 'toolsbox-registros' ),
					),
				),
				'checkbox_size'         => array( __( 'Tamaño de la casilla (pt)', 'toolsbox-registros' ) ),
				'checkbox_border_color' => array( __( 'Borde de la casilla', 'toolsbox-registros' ) ),
				'checkbox_border_width' => array( __( 'Grosor del borde (pt)', 'toolsbox-registros' ) ),
				'checkbox_radius'       => array( __( 'Radio de la casilla (pt)', 'toolsbox-registros' ) ),
				'checkbox_background'   => array( __( 'Fondo de la casilla (sin personalizar: transparente)', 'toolsbox-registros' ) ),
				'checkbox_mark_color'   => array( __( 'Marca de la casilla (sin personalizar: color principal)', 'toolsbox-registros' ) ),
				'radio_shape'           => array(
					__( 'Forma de los radios y listas de una opción', 'toolsbox-registros' ),
					array(
						'square' => __( 'Cuadrada, como las casillas', 'toolsbox-registros' ),
						'circle' => __( 'Circular', 'toolsbox-registros' ),
					),
				),
				'radio_border_color'    => array( __( 'Borde de los radios (sin personalizar: igual que las casillas)', 'toolsbox-registros' ) ),
				'radio_mark_color'      => array( __( 'Marca de los radios (sin personalizar: igual que las casillas)', 'toolsbox-registros' ) ),
				'option_text_color'     => array( __( 'Color del texto de las opciones', 'toolsbox-registros' ) ),
				'option_size'           => array( __( 'Tamaño del texto de las opciones (pt)', 'toolsbox-registros' ) ),
				'option_row_height'     => array( __( 'Alto de cada fila de opciones (pt)', 'toolsbox-registros' ) ),
				'options_striped'       => array( __( 'Filas de opciones alternadas con fondo', 'toolsbox-registros' ) ),
				'stripe_color'          => array( __( 'Color de las filas alternadas', 'toolsbox-registros' ) ),
			),
			__( 'Texto, fecha y foto', 'toolsbox-registros' ) => array(
				'text_color'             => array( __( 'Color del texto general', 'toolsbox-registros' ) ),
				'text_size'              => array( __( 'Tamaño del texto general (pt)', 'toolsbox-registros' ) ),
				'muted_color'            => array( __( 'Color de textos secundarios', 'toolsbox-registros' ) ),
				'info_alignment'         => array(
					__( 'Alineación del texto informativo', 'toolsbox-registros' ),
					array(
						'inherit' => __( 'Igual que textos', 'toolsbox-registros' ),
						'left'    => __( 'Izquierda', 'toolsbox-registros' ),
						'justify' => __( 'Justificado', 'toolsbox-registros' ),
						'center'  => __( 'Centrado', 'toolsbox-registros' ),
					),
				),
				'info_text_size'         => array( __( 'Tamaño propio del texto informativo (0: general)', 'toolsbox-registros' ) ),
				'info_line_height'       => array( __( 'Interlineado del texto informativo (0: automático; 1,0–2,0: proporción)', 'toolsbox-registros' ) ),
				'info_paragraph_gap'     => array( __( 'Espacio entre párrafos (pt)', 'toolsbox-registros' ) ),
				'text_card_border_color' => array( __( 'Borde de cajas de texto (vacío: como las demás)', 'toolsbox-registros' ) ),
				'text_card_border_width' => array( __( 'Grosor del borde de cajas de texto (pt)', 'toolsbox-registros' ) ),
				'date_style'             => array(
					__( 'Fecha de la cabecera', 'toolsbox-registros' ),
					array(
						'line' => __( 'Con línea', 'toolsbox-registros' ),
						'box'  => __( 'En recuadro', 'toolsbox-registros' ),
					),
				),
				'photo_border_color'     => array( __( 'Borde del recuadro de foto', 'toolsbox-registros' ) ),
				'photo_radius'           => array( __( 'Radio del recuadro de foto (pt)', 'toolsbox-registros' ) ),
			),
		);
	}

	/**
	 * Ajustes rápidos del estilo: cada opción escribe varios estilos a la vez.
	 *
	 * @return array<int,array{0:string,1:array<int,array{0:string,1:array<string,mixed>}>}>
	 */
	private static function quick_styles(): array {
		return array(
			array(
				__( 'Títulos de sección', 'toolsbox-registros' ),
				array(
					array( __( 'Banda', 'toolsbox-registros' ), array( 'section_header' => 'band' ) ),
					array( __( 'Pestaña', 'toolsbox-registros' ), array( 'section_header' => 'tab' ) ),
					array( __( 'Solo texto', 'toolsbox-registros' ), array( 'section_header' => 'none' ) ),
				),
			),
			array(
				__( 'Alineación de secciones', 'toolsbox-registros' ),
				array(
					array( __( 'Igual que títulos', 'toolsbox-registros' ), array( 'section_title_alignment' => 'inherit' ) ),
					array( __( 'Izquierda', 'toolsbox-registros' ), array( 'section_title_alignment' => 'left' ) ),
					array( __( 'Centrada', 'toolsbox-registros' ), array( 'section_title_alignment' => 'center' ) ),
					array( __( 'Derecha', 'toolsbox-registros' ), array( 'section_title_alignment' => 'right' ) ),
				),
			),
			array(
				__( 'Cómo se ven los datos', 'toolsbox-registros' ),
				array(
					array( __( 'Línea debajo', 'toolsbox-registros' ), array( 'input_style' => 'underline' ) ),
					array(
						__( 'Mismo renglón', 'toolsbox-registros' ),
						array(
							'input_style'          => 'inline',
							'input_label_position' => 'inline',
						),
					),
					array( __( 'Recuadro', 'toolsbox-registros' ), array( 'input_style' => 'box' ) ),
				),
			),
			array(
				__( 'Posición de las etiquetas', 'toolsbox-registros' ),
				array(
					array( __( 'Encima', 'toolsbox-registros' ), array( 'input_label_position' => 'above' ) ),
					array( __( 'En el mismo renglón', 'toolsbox-registros' ), array( 'input_label_position' => 'inline' ) ),
				),
			),
			array(
				__( 'Bordes de las cajas', 'toolsbox-registros' ),
				array(
					array( __( 'Sin borde', 'toolsbox-registros' ), array( 'card_border_width' => 0 ) ),
					array( __( 'Finos', 'toolsbox-registros' ), array( 'card_border_width' => 0.7 ) ),
					array( __( 'Marcados', 'toolsbox-registros' ), array( 'card_border_width' => 1.2 ) ),
				),
			),
			array(
				__( 'Esquinas', 'toolsbox-registros' ),
				array(
					array(
						__( 'Rectas', 'toolsbox-registros' ),
						array(
							'card_radius'          => 0,
							'section_title_radius' => 0,
							'photo_radius'         => 0,
							'checkbox_radius'      => 0,
						),
					),
					array(
						__( 'Suaves', 'toolsbox-registros' ),
						array(
							'card_radius'          => 5,
							'section_title_radius' => 5,
							'photo_radius'         => 5,
							'checkbox_radius'      => 0,
						),
					),
					array(
						__( 'Redondeadas', 'toolsbox-registros' ),
						array(
							'card_radius'          => 10,
							'section_title_radius' => 4,
							'photo_radius'         => 10,
							'checkbox_radius'      => 1.5,
						),
					),
				),
			),
			array(
				__( 'Aire en los grupos de opciones', 'toolsbox-registros' ),
				array(
					array(
						__( 'Juntos', 'toolsbox-registros' ),
						array(
							'group_title_gap' => 0,
							'group_spacing'   => 0,
						),
					),
					array(
						__( 'Con aire', 'toolsbox-registros' ),
						array(
							'group_title_gap' => 4,
							'group_spacing'   => 10,
						),
					),
					array(
						__( 'Muy separados', 'toolsbox-registros' ),
						array(
							'group_title_gap' => 8,
							'group_spacing'   => 18,
						),
					),
				),
			),
			array(
				__( 'Casillas de las opciones', 'toolsbox-registros' ),
				array(
					array( __( 'Antes del texto', 'toolsbox-registros' ), array( 'checkbox_position' => 'before' ) ),
					array( __( 'Al final, en columna', 'toolsbox-registros' ), array( 'checkbox_position' => 'after' ) ),
				),
			),
			array(
				__( 'Opciones de una sola respuesta', 'toolsbox-registros' ),
				array(
					array( __( 'Cuadradas', 'toolsbox-registros' ), array( 'radio_shape' => 'square' ) ),
					array( __( 'Circulares', 'toolsbox-registros' ), array( 'radio_shape' => 'circle' ) ),
				),
			),
			array(
				__( 'Filas de opciones', 'toolsbox-registros' ),
				array(
					array( __( 'Fondo blanco', 'toolsbox-registros' ), array( 'options_striped' => false ) ),
					array( __( 'Alternadas en gris', 'toolsbox-registros' ), array( 'options_striped' => true ) ),
				),
			),
			array(
				__( 'Tamaño de letra', 'toolsbox-registros' ),
				array(
					array(
						__( 'Pequeña', 'toolsbox-registros' ),
						array(
							'label_size'         => 6.5,
							'text_size'          => 7.5,
							'option_size'        => 7.5,
							'section_title_size' => 7.5,
						),
					),
					array(
						__( 'Normal', 'toolsbox-registros' ),
						array(
							'label_size'         => 7.5,
							'text_size'          => 8.5,
							'option_size'        => 8.5,
							'section_title_size' => 8.5,
						),
					),
					array(
						__( 'Grande', 'toolsbox-registros' ),
						array(
							'label_size'         => 8.5,
							'text_size'          => 9.5,
							'option_size'        => 9.5,
							'section_title_size' => 10,
						),
					),
				),
			),
			array(
				__( 'Espacio dentro de las cajas', 'toolsbox-registros' ),
				array(
					array(
						__( 'Compacto', 'toolsbox-registros' ),
						array(
							'card_padding_x'    => 6,
							'card_padding_y'    => 5,
							'card_gap'          => 6,
							'option_row_height' => 13,
						),
					),
					array(
						__( 'Normal', 'toolsbox-registros' ),
						array(
							'card_padding_x'    => 10,
							'card_padding_y'    => 8,
							'card_gap'          => 10,
							'option_row_height' => 15,
						),
					),
					array(
						__( 'Amplio', 'toolsbox-registros' ),
						array(
							'card_padding_x'    => 14,
							'card_padding_y'    => 12,
							'card_gap'          => 16,
							'option_row_height' => 19,
						),
					),
				),
			),
		);
	}

	/**
	 * Controles de los estilos gráficos del PDF por secciones.
	 *
	 * Primero un estilo de partida, luego ajustes rápidos con vista previa y,
	 * plegados, todos los estilos uno por uno.
	 *
	 * @param array<string,mixed> $style Estilos guardados.
	 * @return void
	 */
	private function style_panel( array $style ): void {
		$schema = \Codwelt\ToolsBoxRegistros\Export\PdfStyle::schema();
		?>
		<div class="tbreg-pdf-style" data-tbreg-dependent="pdf_compact">
			<div class="tbreg-style-layout">
				<div class="tbreg-style-main">
					<h3 class="tbreg-style-heading"><span class="tbreg-style-number" aria-hidden="true">1</span><?php esc_html_e( 'Elige un estilo de partida', 'toolsbox-registros' ); ?></h3>
					<p class="description"><?php esc_html_e( 'Un clic cambia todo el aspecto de las cajas. Después puedes retocarlo abajo.', 'toolsbox-registros' ); ?></p>
					<div class="tbreg-style-presets" role="group" aria-label="<?php esc_attr_e( 'Estilos de partida', 'toolsbox-registros' ); ?>">
						<?php foreach ( \Codwelt\ToolsBoxRegistros\Export\PdfStyle::presets() as $preset => $item ) : ?>
							<button type="button" class="tbreg-preset-card" aria-pressed="false" data-tbreg-preset-name="<?php echo esc_attr( $preset ); ?>" data-tbreg-style-preset="<?php echo esc_attr( (string) wp_json_encode( $item['values'] ) ); ?>">
								<span class="tbreg-preset-thumb" aria-hidden="true"><?php $this->style_mock( true ); ?></span>
								<span class="tbreg-preset-text"><strong><?php echo esc_html( $item['label'] ); ?></strong><small><?php echo esc_html( $item['description'] ); ?></small></span>
								<span class="tbreg-preset-check dashicons dashicons-yes-alt" aria-hidden="true"></span>
							</button>
						<?php endforeach; ?>
					</div>

					<h3 class="tbreg-style-heading"><span class="tbreg-style-number" aria-hidden="true">2</span><?php esc_html_e( 'Ajustes rápidos', 'toolsbox-registros' ); ?></h3>
					<p class="description"><?php esc_html_e( 'Cambia una cosa a la vez y mira el resultado en la vista previa. Si una fila no tiene nada marcado es porque usas valores personalizados.', 'toolsbox-registros' ); ?></p>
					<div class="tbreg-quick-styles" data-tbreg-ui>
						<?php
						foreach ( self::quick_styles() as $index => $quick ) :
							$label_id = 'tbreg-quick-' . $index;
							?>
							<div class="tbreg-quick-row">
								<span class="tbreg-quick-label" id="<?php echo esc_attr( $label_id ); ?>"><?php echo esc_html( $quick[0] ); ?></span>
								<span class="tbreg-segmented" role="group" aria-labelledby="<?php echo esc_attr( $label_id ); ?>" data-tbreg-quick>
									<?php foreach ( $quick[1] as $option ) : ?>
										<button type="button" class="tbreg-segment" aria-pressed="false" data-tbreg-quick-values="<?php echo esc_attr( (string) wp_json_encode( $option[1] ) ); ?>"><?php echo esc_html( $option[0] ); ?></button>
									<?php endforeach; ?>
								</span>
							</div>
						<?php endforeach; ?>
						<div class="tbreg-quick-row">
							<span class="tbreg-quick-label"><?php esc_html_e( 'Colores', 'toolsbox-registros' ); ?></span>
							<span class="tbreg-quick-colors">
								<label><input type="color" value="<?php echo esc_attr( (string) $style['input_line_color'] ); ?>" data-tbreg-quick-color="<?php echo esc_attr( (string) wp_json_encode( array( 'card_border_color', 'input_line_color', 'checkbox_border_color', 'photo_border_color' ) ) ); ?>"> <?php esc_html_e( 'Bordes y líneas', 'toolsbox-registros' ); ?></label>
								<label><input type="color" value="<?php echo esc_attr( (string) $style['text_color'] ); ?>" data-tbreg-quick-color="<?php echo esc_attr( (string) wp_json_encode( array( 'label_color', 'value_color', 'text_color', 'option_text_color' ) ) ); ?>"> <?php esc_html_e( 'Textos', 'toolsbox-registros' ); ?></label>
							</span>
						</div>
						<p class="description tbreg-quick-note"><?php esc_html_e( 'El color de los títulos de sección se elige en el Paso 2.', 'toolsbox-registros' ); ?></p>
					</div>

					<details class="tbreg-style-all">
						<summary><span class="tbreg-style-number" aria-hidden="true">3</span><?php esc_html_e( 'Todos los detalles, uno por uno (opcional)', 'toolsbox-registros' ); ?></summary>
						<p class="description"><?php esc_html_e( 'Para afinar algo que los ajustes rápidos no cubren. Las medidas van en puntos (pt): 1 pt ≈ 0,35 mm.', 'toolsbox-registros' ); ?></p>
						<?php
						foreach ( self::style_groups() as $group => $items ) {
							echo '<details class="tbreg-pdf-style-group"><summary>' . esc_html( $group ) . '</summary><div class="tbreg-pdf-style-grid">';
							foreach ( $items as $key => $item ) {
								$this->style_control( $key, $item[0], $schema[ $key ], $style[ $key ] ?? $schema[ $key ]['default'], $item[1] ?? array() );
							}
							echo '</div></details>';
						}
						?>
					</details>
				</div>
				<aside class="tbreg-style-preview" aria-label="<?php esc_attr_e( 'Vista previa del estilo', 'toolsbox-registros' ); ?>">
					<p class="tbreg-style-preview-title"><span class="dashicons dashicons-visibility" aria-hidden="true"></span> <?php esc_html_e( 'Vista previa', 'toolsbox-registros' ); ?></p>
					<div class="tbreg-style-preview-sheet" aria-hidden="true"><?php $this->style_mock( false ); ?></div>
					<p class="description"><?php esc_html_e( 'Es una aproximación. Guarda y usa «Ver PDF de ejemplo» para ver el resultado exacto.', 'toolsbox-registros' ); ?></p>
				</aside>
			</div>
		</div>
		<?php
	}

	/**
	 * Maqueta HTML de una sección del PDF; el JavaScript le aplica los estilos.
	 *
	 * @param bool $mini Versión reducida para las tarjetas de estilo.
	 * @return void
	 */
	private function style_mock( bool $mini ): void {
		$box = static fn ( string $text, bool $on, string $kind = 'check' ): string => '<li><i class="tbreg-mock-box tbreg-mock-' . $kind . ( $on ? ' is-on' : '' ) . '"></i><span>' . esc_html( $text ) . '</span></li>';
		echo '<div class="tbreg-mock' . ( $mini ? ' tbreg-mock-mini' : '' ) . '" data-tbreg-mock>';
		echo '<div class="tbreg-mock-card"><div class="tbreg-mock-head"><span>' . esc_html__( 'Datos personales', 'toolsbox-registros' ) . '</span></div><div class="tbreg-mock-body">';
		echo '<div class="tbreg-mock-field"><span class="tbreg-mock-label">' . esc_html__( 'Nombre completo', 'toolsbox-registros' ) . '</span><span class="tbreg-mock-value">' . ( $mini ? '' : esc_html__( 'María Pérez Gómez', 'toolsbox-registros' ) ) . '</span></div>';
		if ( ! $mini ) {
			echo '<div class="tbreg-mock-field"><span class="tbreg-mock-label">' . esc_html__( 'Documento', 'toolsbox-registros' ) . '</span><span class="tbreg-mock-value">1.023.456.789</span></div>';
		}
		echo '<div class="tbreg-mock-group"><span>' . esc_html__( 'Horario', 'toolsbox-registros' ) . '</span></div><ul class="tbreg-mock-options">';
		echo $box( __( 'Sábados 8:00 a 11:00', 'toolsbox-registros' ), true ) . $box( __( 'Lunes y miércoles', 'toolsbox-registros' ), false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- El cierre escapa el texto.
		if ( ! $mini ) {
			echo $box( __( 'Martes y jueves', 'toolsbox-registros' ), false ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- El cierre escapa el texto.
			echo '</ul><div class="tbreg-mock-group"><span>' . esc_html__( 'Curso', 'toolsbox-registros' ) . '</span></div><ul class="tbreg-mock-options">';
			echo $box( __( 'Japonés', 'toolsbox-registros' ), false ) . $box( __( 'Coreano', 'toolsbox-registros' ), true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- El cierre escapa el texto.
		}
		echo '</ul></div></div>';
		if ( ! $mini ) {
			echo '<div class="tbreg-mock-card"><div class="tbreg-mock-head"><span>' . esc_html__( 'Nivel', 'toolsbox-registros' ) . '</span></div><div class="tbreg-mock-body"><ul class="tbreg-mock-options">';
			echo $box( __( 'Principiante', 'toolsbox-registros' ), true, 'radio' ) . $box( __( 'Intermedio', 'toolsbox-registros' ), false, 'radio' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- El cierre escapa el texto.
			echo '</ul></div></div>';
		}
		echo '</div>';
	}

	/**
	 * Un control de estilo según su tipo.
	 *
	 * @param string               $key Estilo.
	 * @param string               $label Etiqueta visible.
	 * @param array<string,mixed>  $spec Esquema del estilo.
	 * @param mixed                $value Valor guardado.
	 * @param array<string,string> $choices Opciones visibles para listas.
	 * @return void
	 */
	private function style_control( string $key, string $label, array $spec, mixed $value, array $choices ): void {
		$name = 'tbreg_settings[pdf][style][' . $key . ']';
		switch ( $spec['type'] ) {
			case 'bool':
				$this->checkbox_control( $name, $label, (bool) $value );
				return;
			case 'choice':
				$this->select_control( $name, $label, (string) $value, $choices );
				return;
			case 'number':
				$step = $spec['max'] <= 4 ? '0.05' : '0.5';
				echo '<label class="tbreg-control"><span>' . esc_html( $label ) . '</span><input type="number" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) (float) $value ) . '" min="' . esc_attr( (string) $spec['min'] ) . '" max="' . esc_attr( (string) $spec['max'] ) . '" step="' . esc_attr( $step ) . '"></label>';
				return;
		}
		if ( ! empty( $spec['required'] ) ) {
			$this->control( $name, $label, (string) $value, 'color' );
			return;
		}
		// Un color opcional se desactiva para heredar: el navegador no envía campos desactivados.
		$custom = '' !== (string) $value;
		echo '<div class="tbreg-control tbreg-style-color" role="group" aria-label="' . esc_attr( $label ) . '"><span>' . esc_html( $label ) . '</span><span class="tbreg-style-color-row">';
		echo '<label><input type="checkbox" data-tbreg-color-toggle' . checked( $custom, true, false ) . '> ' . esc_html__( 'Personalizar', 'toolsbox-registros' ) . '</label>';
		echo '<input type="color" name="' . esc_attr( $name ) . '" value="' . esc_attr( $custom ? (string) $value : '#ffffff' ) . '" aria-label="' . esc_attr( $label ) . '"' . disabled( $custom, false, false ) . '>';
		echo '</span></div>';
	}

	/**
	 * Medida del PDF con barra deslizante y su equivalencia en centímetros.
	 *
	 * @param string $key Ajuste del diseño.
	 * @param string $label Etiqueta visible.
	 * @param string $help Ayuda breve.
	 * @param int    $value Valor guardado, en puntos.
	 * @param int    $min Mínimo.
	 * @param int    $max Máximo.
	 * @return void
	 */
	private function range_control( string $key, string $label, string $help, int $value, int $min, int $max ): void {
		$id = 'tbreg-pdf-' . str_replace( '_', '-', $key );
		echo '<div class="tbreg-control tbreg-range"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>';
		echo '<span class="tbreg-range-row"><input type="range" id="' . esc_attr( $id ) . '" name="tbreg_settings[pdf][' . esc_attr( $key ) . ']" value="' . esc_attr( (string) $value ) . '" min="' . esc_attr( (string) $min ) . '" max="' . esc_attr( (string) $max ) . '" step="1" aria-describedby="' . esc_attr( $id ) . '-help">';
		echo '<output for="' . esc_attr( $id ) . '" data-tbreg-range-output>' . esc_html( $value . ' pt' ) . '</output></span>';
		echo '<span class="description" id="' . esc_attr( $id ) . '-help">' . esc_html( $help ) . '</span></div>';
	}

	/**
	 * Alineación como botones con icono.
	 *
	 * @param string $key Ajuste del diseño.
	 * @param string $label Etiqueta visible.
	 * @param string $value Valor guardado.
	 * @return void
	 */
	private function align_control( string $key, string $label, string $value ): void {
		$options = array(
			'left'   => __( 'Izquierda', 'toolsbox-registros' ),
			'center' => __( 'Centrada', 'toolsbox-registros' ),
			'right'  => __( 'Derecha', 'toolsbox-registros' ),
		);
		echo '<fieldset class="tbreg-control tbreg-align"><legend>' . esc_html( $label ) . '</legend><span class="tbreg-segmented">';
		foreach ( $options as $option => $text ) {
			echo '<label class="tbreg-segment"><input type="radio" name="tbreg_settings[pdf][' . esc_attr( $key ) . ']" value="' . esc_attr( $option ) . '"' . checked( $value, $option, false ) . '><span class="dashicons dashicons-editor-align' . esc_attr( $option ) . '" aria-hidden="true"></span> ' . esc_html( $text ) . '</label>';
		}
		echo '</span></fieldset>';
	}

	/**
	 * Fuente, tamaño, color y formato del título del PDF, con vista previa.
	 *
	 * @param array<string,mixed> $design Diseño guardado.
	 * @return void
	 */
	private function title_style_control( array $design ): void {
		$sizes = array( '0' => __( 'Automático', 'toolsbox-registros' ) );
		foreach ( \Codwelt\ToolsBoxRegistros\Export\PdfDesign::TITLE_SIZES as $size ) {
			if ( $size > 0 ) {
				/* translators: %d: tamaño en puntos. */
				$sizes[ (string) $size ] = sprintf( __( '%d pt', 'toolsbox-registros' ), $size );
			}
		}
		$color  = (string) $design['title_color'];
		$custom = '' !== $color;
		?>
		<fieldset class="tbreg-title-style">
			<legend><?php esc_html_e( 'Apariencia del título', 'toolsbox-registros' ); ?></legend>
			<div class="tbreg-title-preview" aria-hidden="true"><span data-tbreg-title-sample data-tbreg-font-sample="title"></span></div>
			<div class="tbreg-title-style-grid">
				<?php $this->font_picker( 'title', (int) $design['title_font_id'] ); ?>
				<?php $this->select_control( 'tbreg_settings[pdf][title_size]', __( 'Tamaño', 'toolsbox-registros' ), (string) $design['title_size'], $sizes ); ?>
				<div class="tbreg-control tbreg-style-color" role="group" aria-label="<?php esc_attr_e( 'Color del título', 'toolsbox-registros' ); ?>">
					<span><?php esc_html_e( 'Color', 'toolsbox-registros' ); ?></span>
					<span class="tbreg-style-color-row">
						<label><input type="checkbox" data-tbreg-color-toggle<?php checked( $custom ); ?>> <?php esc_html_e( 'Personalizar', 'toolsbox-registros' ); ?></label>
						<input type="color" name="tbreg_settings[pdf][title_color]" value="<?php echo esc_attr( $custom ? $color : (string) $design['primary_color'] ); ?>" aria-label="<?php esc_attr_e( 'Color del título', 'toolsbox-registros' ); ?>"<?php disabled( ! $custom ); ?>>
					</span>
				</div>
				<div class="tbreg-title-flags">
					<?php
					$this->checkbox_control( 'tbreg_settings[pdf][title_bold]', __( 'Negrita', 'toolsbox-registros' ), (bool) $design['title_bold'] );
					$this->checkbox_control( 'tbreg_settings[pdf][title_uppercase]', __( 'Todo en mayúsculas', 'toolsbox-registros' ), (bool) $design['title_uppercase'] );
					?>
				</div>
			</div>
			<p class="description"><?php esc_html_e( 'Sube el archivo .ttf de la fuente (por ejemplo, descargado de Google Fonts). La fuente también se usa en el subtítulo. Las letras que la fuente no tenga se imprimen con la fuente incluida. Sin personalizar, el color es el principal (blanco sobre la banda de color).', 'toolsbox-registros' ); ?></p>
		</fieldset>
		<?php
	}

	/**
	 * Fuente, tamaño, color y formato del subtítulo del PDF.
	 *
	 * @param array<string,mixed> $design Diseño guardado.
	 * @return void
	 */
	private function subtitle_style_control( array $design ): void {
		$sizes = array( '0' => __( 'Automático', 'toolsbox-registros' ) );
		foreach ( \Codwelt\ToolsBoxRegistros\Export\PdfDesign::TITLE_SIZES as $size ) {
			if ( $size > 0 ) {
				/* translators: %d: tamaño en puntos. */
				$sizes[ (string) $size ] = sprintf( __( '%d pt', 'toolsbox-registros' ), $size );
			}
		}
		$color  = (string) $design['subtitle_color'];
		$custom = '' !== $color;
		?>
		<fieldset class="tbreg-title-style tbreg-subtitle-style">
			<legend><?php esc_html_e( 'Apariencia del subtítulo', 'toolsbox-registros' ); ?></legend>
			<div class="tbreg-title-style-grid">
				<?php $this->font_picker( 'subtitle', (int) $design['subtitle_font_id'] ); ?>
				<?php $this->select_control( 'tbreg_settings[pdf][subtitle_size]', __( 'Tamaño', 'toolsbox-registros' ), (string) $design['subtitle_size'], $sizes ); ?>
				<div class="tbreg-control tbreg-style-color" role="group" aria-label="<?php esc_attr_e( 'Color del subtítulo', 'toolsbox-registros' ); ?>">
					<span><?php esc_html_e( 'Color', 'toolsbox-registros' ); ?></span>
					<span class="tbreg-style-color-row">
						<label><input type="checkbox" data-tbreg-color-toggle<?php checked( $custom ); ?>> <?php esc_html_e( 'Personalizar', 'toolsbox-registros' ); ?></label>
						<input type="color" name="tbreg_settings[pdf][subtitle_color]" value="<?php echo esc_attr( $custom ? $color : (string) $design['primary_color'] ); ?>" aria-label="<?php esc_attr_e( 'Color del subtítulo', 'toolsbox-registros' ); ?>"<?php disabled( ! $custom ); ?>>
					</span>
				</div>
				<div class="tbreg-title-flags">
					<?php $this->checkbox_control( 'tbreg_settings[pdf][subtitle_bold]', __( 'Negrita', 'toolsbox-registros' ), (bool) $design['subtitle_bold'] ); ?>
					<?php $this->checkbox_control( 'tbreg_settings[pdf][subtitle_uppercase]', __( 'Todo en mayúsculas', 'toolsbox-registros' ), (bool) $design['subtitle_uppercase'] ); ?>
				</div>
			</div>
		</fieldset>
		<?php
	}

	/**
	 * Selector de una fuente .ttf de la biblioteca de medios.
	 *
	 * @param string $key Prefijo del ajuste: title o header.
	 * @param int    $id  Adjunto guardado.
	 * @return void
	 */
	private function font_picker( string $key, int $id ): void {
		$path = $id > 0 ? get_attached_file( $id ) : false;
		$url  = $id > 0 ? wp_get_attachment_url( $id ) : false;
		$file = is_string( $path ) ? wp_basename( $path ) : '';
		?>
		<div class="tbreg-control tbreg-pdf-font" data-tbreg-font-for="<?php echo esc_attr( $key ); ?>" data-url="<?php echo esc_url( (string) $url ); ?>">
			<span>
			<?php
			$captions = array(
				'fallback' => __( 'Fuente para caracteres que falten', 'toolsbox-registros' ),
				'body'     => __( 'Fuente del texto (etiquetas, respuestas, opciones y textos)', 'toolsbox-registros' ),
				'section'  => __( 'Fuente de los títulos de sección y de grupo', 'toolsbox-registros' ),
			);
			echo esc_html( $captions[ $key ] ?? __( 'Fuente', 'toolsbox-registros' ) );
			?>
			</span>
			<input type="hidden" name="tbreg_settings[pdf][<?php echo esc_attr( $key ); ?>_font_id]" value="<?php echo esc_attr( (string) $id ); ?>">
			<span class="tbreg-pdf-font-name"><span class="dashicons dashicons-editor-textcolor" aria-hidden="true"></span> <strong data-tbreg-font-name><?php echo esc_html( '' !== $file ? $file : ( in_array( $key, array( 'header', 'subtitle' ), true ) ? __( 'La misma del título', 'toolsbox-registros' ) : __( 'DejaVu Sans (incluida)', 'toolsbox-registros' ) ) ); ?></strong></span>
			<span class="tbreg-pdf-logo-actions">
				<button type="button" class="button" data-tbreg-font="choose"><?php esc_html_e( 'Subir o elegir fuente .ttf', 'toolsbox-registros' ); ?></button>
				<button type="button" class="button-link" data-tbreg-font="remove"<?php echo 0 === $id ? ' hidden' : ''; ?>><?php echo esc_html( in_array( $key, array( 'header', 'subtitle' ), true ) ? __( 'Usar la del título', 'toolsbox-registros' ) : __( 'Usar la incluida', 'toolsbox-registros' ) ); ?></button>
			</span>
		</div>
		<?php
	}

	/**
	 * Nombre de la opción elegida (p. ej. el curso) en el encabezado del PDF.
	 *
	 * @param array<string,mixed>            $design Diseño guardado.
	 * @param array<int,array<string,mixed>> $fields Campos del formulario.
	 * @return void
	 */
	private function header_label_control( array $design, array $fields ): void {
		$choices = array( '' => __( '— No mostrar —', 'toolsbox-registros' ) );
		foreach ( $fields as $field ) {
			if ( empty( $field['archived'] ) && in_array( $field['type'] ?? '', array( 'radio', 'select', 'checkbox' ), true ) ) {
				$choices[ (string) $field['key'] ] = (string) $field['label'];
			}
		}
		if ( '' !== $design['header_field'] && ! isset( $choices[ $design['header_field'] ] ) ) {
			$choices[ (string) $design['header_field'] ] = __( '(campo eliminado)', 'toolsbox-registros' );
		}
		$sizes = array( '0' => __( 'Automático (24 pt)', 'toolsbox-registros' ) );
		foreach ( \Codwelt\ToolsBoxRegistros\Export\PdfDesign::TITLE_SIZES as $size ) {
			if ( $size > 0 ) {
				/* translators: %d: tamaño en puntos. */
				$sizes[ (string) $size ] = sprintf( __( '%d pt', 'toolsbox-registros' ), $size );
			}
		}
		?>
		<fieldset class="tbreg-title-style tbreg-header-label">
			<legend><?php esc_html_e( 'Nombre del curso en el encabezado', 'toolsbox-registros' ); ?></legend>
			<p class="description"><?php esc_html_e( 'Imprime en la parte de arriba la opción que eligió la persona, por ejemplo el idioma, con su propia fuente, tamaño y posición.', 'toolsbox-registros' ); ?></p>
			<label class="tbreg-control"><span><?php esc_html_e( 'Campo que se muestra', 'toolsbox-registros' ); ?></span>
				<select name="tbreg_settings[pdf][header_field]" data-tbreg-header-field>
					<?php foreach ( $choices as $key => $label ) : ?>
						<option value="<?php echo esc_attr( (string) $key ); ?>"<?php selected( (string) $design['header_field'], (string) $key ); ?>><?php echo esc_html( $label ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<div class="tbreg-header-options" data-tbreg-header-options>
				<div class="tbreg-header-preview-wrap" data-tbreg-ui>
					<div class="tbreg-header-preview" aria-hidden="true" data-tbreg-header-preview><img alt="" hidden><span data-tbreg-font-sample="header"></span></div>
					<label class="tbreg-header-try"><?php esc_html_e( 'Probar con', 'toolsbox-registros' ); ?> <select data-tbreg-header-try></select></label>
				</div>
				<div class="tbreg-control tbreg-header-map">
					<label for="tbreg-header-map"><?php esc_html_e( 'Texto en el PDF para cada opción (opcional)', 'toolsbox-registros' ); ?></label>
					<textarea id="tbreg-header-map" name="tbreg_settings[pdf][header_map]" rows="4" placeholder="<?php esc_attr_e( 'Japonés = JAPONÉS 日本語', 'toolsbox-registros' ); ?>"><?php echo esc_textarea( (string) $design['header_map'] ); ?></textarea>
					<span class="description"><?php esc_html_e( 'Una por línea, «Opción = Texto». Las opciones sin línea se imprimen con su nombre. Para chino, japonés o coreano elige abajo una fuente que tenga esos caracteres (por ejemplo Noto Sans KR o Noto Sans JP en .ttf).', 'toolsbox-registros' ); ?></span>
					<button type="button" class="button button-small" data-tbreg-header-fill><?php esc_html_e( 'Agregar las opciones que faltan', 'toolsbox-registros' ); ?></button>
				</div>
				<div class="tbreg-title-style-grid">
					<?php
					$this->font_picker( 'header', (int) $design['header_font_id'] );
					$this->select_control( 'tbreg_settings[pdf][header_size]', __( 'Tamaño', 'toolsbox-registros' ), (string) $design['header_size'], $sizes );
					$this->control( 'tbreg_settings[pdf][header_color]', __( 'Color', 'toolsbox-registros' ), (string) $design['header_color'], 'color' );
					?>
				</div>
				<div class="tbreg-header-position">
					<?php
					$this->align_control( 'header_alignment', __( 'Alineación', 'toolsbox-registros' ), (string) $design['header_alignment'] );
					$this->range_control( 'header_top', __( 'Distancia desde arriba', 'toolsbox-registros' ), __( 'Hasta la base de las letras. Úsala para ubicar el texto dentro de la franja de tu membrete.', 'toolsbox-registros' ), (int) $design['header_top'], 0, 400 );
					$this->range_control( 'header_margin', __( 'Margen lateral', 'toolsbox-registros' ), __( 'Espacio desde el borde izquierdo o derecho de la hoja.', 'toolsbox-registros' ), (int) $design['header_margin'], 0, 200 );
					?>
				</div>
				<div class="tbreg-title-flags">
					<?php
					$this->checkbox_control( 'tbreg_settings[pdf][header_uppercase]', __( 'Todo en mayúsculas', 'toolsbox-registros' ), (bool) $design['header_uppercase'] );
					$this->checkbox_control( 'tbreg_settings[pdf][header_bold]', __( 'Negrita', 'toolsbox-registros' ), (bool) $design['header_bold'] );
					$this->checkbox_control( 'tbreg_settings[pdf][header_all_pages]', __( 'Repetir en todas las páginas', 'toolsbox-registros' ), (bool) $design['header_all_pages'] );
					?>
				</div>
				<p class="description"><?php esc_html_e( 'El PDF de ejemplo no tiene respuestas, así que no muestra este texto: revísalo en la vista previa de arriba o descargando una inscripción.', 'toolsbox-registros' ); ?></p>
			</div>
		</fieldset>
		<?php
	}

	/**
	 * Selector del logo desde la biblioteca de medios.
	 *
	 * @param int $id Adjunto guardado.
	 * @return void
	 */
	private function logo_control( int $id ): void {
		$url = $id > 0 ? wp_get_attachment_image_url( $id, 'thumbnail' ) : false;
		echo '<div class="tbreg-control tbreg-pdf-logo"><span>' . esc_html__( 'Logo (JPG, PNG o WebP)', 'toolsbox-registros' ) . '</span>';
		echo '<input type="hidden" name="tbreg_settings[pdf][logo_id]" value="' . esc_attr( (string) $id ) . '">';
		echo '<img alt="" src="' . esc_url( (string) $url ) . '"' . ( false === $url ? ' hidden' : '' ) . '>';
		echo '<span class="tbreg-pdf-logo-actions"><button type="button" class="button" data-tbreg-logo="choose">' . esc_html__( 'Elegir logo', 'toolsbox-registros' ) . '</button> ';
		echo '<button type="button" class="button-link" data-tbreg-logo="remove"' . ( false === $url ? ' hidden' : '' ) . '>' . esc_html__( 'Quitar logo', 'toolsbox-registros' ) . '</button></span></div>';
	}

	/**
	 * Selector de un membrete propio desde la biblioteca de medios.
	 *
	 * @param int $id Adjunto guardado.
	 * @return void
	 */
	private function background_control( int $id ): void {
		$url = $id > 0 ? wp_get_attachment_image_url( $id, 'medium' ) : false;
		echo '<div class="tbreg-control tbreg-pdf-media tbreg-pdf-background"><span>' . esc_html__( 'Membrete personalizado (JPG, PNG o WebP)', 'toolsbox-registros' ) . '</span>';
		echo '<input type="hidden" name="tbreg_settings[pdf][page_background_id]" value="' . esc_attr( (string) $id ) . '">';
		echo '<img alt="" src="' . esc_url( (string) $url ) . '"' . ( false === $url ? ' hidden' : '' ) . '>';
		echo '<span class="tbreg-pdf-logo-actions"><button type="button" class="button" data-tbreg-background="choose">' . esc_html__( 'Elegir membrete', 'toolsbox-registros' ) . '</button> ';
		echo '<button type="button" class="button-link" data-tbreg-background="remove"' . ( false === $url ? ' hidden' : '' ) . '>' . esc_html__( 'Quitar membrete', 'toolsbox-registros' ) . '</button></span></div>';
	}

	/**
	 * Renderiza una casilla de configuración.
	 *
	 * @param string $name Nombre interno.
	 * @param string $label Etiqueta visible.
	 * @param bool   $value Estado guardado.
	 * @param string $controls Panel dependiente.
	 * @return void
	 */
	private function checkbox_control( string $name, string $label, bool $value, string $controls = '' ): void {
		echo '<label class="tbreg-control tbreg-checkbox tbreg-switch"><input type="checkbox" role="switch" name="' . esc_attr( $name ) . '" value="1"' . ( '' !== $controls ? ' aria-controls="' . esc_attr( $controls ) . '"' : '' ) . ' ' . checked( $value, true, false ) . '><span>' . esc_html( $label ) . '</span></label>';
	}
}
