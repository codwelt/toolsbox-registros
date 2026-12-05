<?php
/**
 * Consulta histórica y edición protegida de una inscripción.
 *
 * @package ToolsBoxRegistros
 */

declare(strict_types=1);
namespace Codwelt\ToolsBoxRegistros\Admin;

use Codwelt\ToolsBoxRegistros\Domain\Field;
use Codwelt\ToolsBoxRegistros\Domain\FieldTypeRegistry;
use Codwelt\ToolsBoxRegistros\Repository\EntryRepository;
use Codwelt\ToolsBoxRegistros\Repository\FormRepository;
use Codwelt\ToolsBoxRegistros\Services\Photo;
use Codwelt\ToolsBoxRegistros\Services\TransientStore;
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/** Conserva consentimiento y campos históricos; detecta ediciones simultáneas. */
final class EntryDetailPage {
	/**
	 * Inscripciones.
	 *
	 * @var EntryRepository
	 */
	private EntryRepository $entries;
	/**
	 * Formularios.
	 *
	 * @var FormRepository
	 */
	private FormRepository $forms;
	/**
	 * Inicializa repositorios.
	 *
	 * @param EntryRepository|null $entries Inscripciones opcionales.
	 * @param FormRepository|null  $forms Formularios opcionales.
	 */
	public function __construct( ?EntryRepository $entries = null, ?FormRepository $forms = null ) {
		$this->entries = $entries ?? new EntryRepository();
		$this->forms   = $forms ?? new FormRepository();
	}
	/**
	 * Valida permisos, nonce, revisión y estructura antes de editar.
	 *
	 * @param array<string,mixed> $input Entrada sin slashes.
	 * @return bool|\WP_Error
	 */
	public function save( array $input ): bool|\WP_Error {
		if ( ! current_user_can( 'tbreg_view_entries' ) || ! current_user_can( 'tbreg_edit_entries' ) ) {
			return new \WP_Error( 'tbreg_forbidden', __( 'No tienes permiso para editar inscripciones.', 'toolsbox-registros' ) );
		}
		$id = filter_var( $input['tbreg_id'] ?? null, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		if ( false === $id || ! is_string( $input['tbreg_nonce'] ?? null ) || ! wp_verify_nonce( $input['tbreg_nonce'], 'tbreg_save_entry_' . $id ) ) {
			return new \WP_Error( 'tbreg_invalid_nonce', __( 'La sesión ha caducado o la inscripción no es válida.', 'toolsbox-registros' ) );
		}
		foreach ( array( 'tbreg_revision', 'tbreg_form_revision' ) as $key ) {
			if ( ! is_string( $input[ $key ] ?? null ) || ! preg_match( '/^[a-f0-9]{64}$/D', $input[ $key ] ) ) {
				return new \WP_Error( 'tbreg_conflict', __( 'Recarga la inscripción antes de editarla.', 'toolsbox-registros' ) );
			}
		}
		if ( ! is_array( $input['tbreg_values'] ?? null ) || ! is_string( $input['tbreg_status'] ?? null ) || strlen( (string) wp_json_encode( $input['tbreg_values'] ) ) > 1048576 ) {
			return new \WP_Error( 'tbreg_invalid_data', __( 'Los valores o el estado no son válidos.', 'toolsbox-registros' ) );
		}
		$entry = $this->entries->find( $id );
		$form  = null === $entry ? null : $this->forms->find( (int) $entry['form_id'] );
		if ( null === $form ) {
			return new \WP_Error( 'tbreg_not_found', __( 'La inscripción o su formulario ya no existe.', 'toolsbox-registros' ) );
		}
		if ( ! $this->entries->supportsTransactions() ) {
			return new \WP_Error( 'tbreg_storage', __( 'Las tablas deben usar InnoDB para editar inscripciones.', 'toolsbox-registros' ) );
		}
		$values = $input['tbreg_values'];
		foreach ( $form->fields() as $field ) {
			if ( $field->storesValue() && 'checkbox' === $field->get( 'type' ) && ! array_key_exists( $field->key(), $values ) ) {
				$values[ $field->key() ] = array();
			}
		}
		return $this->entries->updateValues( $id, $values, $input['tbreg_revision'], $input['tbreg_form_revision'], $input['tbreg_status'] );
	}
	/**
	 * POST autenticado y PRG con errores privados de una sola lectura.
	 *
	 * @return void
	 */
	public function handle_save(): void {
		Menu::require_access( 'tbreg_view_entries' );
		Menu::require_access( 'tbreg_edit_entries' );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Compara el método con POST; no se guarda ni se muestra.
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			wp_die( esc_html__( 'La edición requiere POST.', 'toolsbox-registros' ), '', array( 'response' => 405 ) );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.NonceVerification.Missing -- save() valida nonce específico, capacidades, revisión, tamaño y valores.
		$input  = wp_unslash( $_POST );
		$result = $this->save( $input );
		$id     = isset( $input['tbreg_id'] ) && is_scalar( $input['tbreg_id'] ) ? absint( $input['tbreg_id'] ) : 0;
		$args   = array(
			'page' => 'toolsbox-registros-entry',
			'id'   => $id,
		);
		if ( is_wp_error( $result ) ) {
			$payload = array(
				'message' => $result->get_error_message(),
				'errors'  => $result->get_error_data()['fields'] ?? array(),
				'values'  => array(),
			);
			$entry   = $this->entries->find( $id );
			$form    = null === $entry ? null : $this->forms->find( (int) $entry['form_id'] );
			if ( null !== $form && 'tbreg_validation' === $result->get_error_code() ) {
				foreach ( $form->fields() as $field ) {
					$value = $input['tbreg_values'][ $field->key() ] ?? null;
					if ( ! $field->storesValue() || in_array( $field->get( 'type' ), array( 'hidden', 'consent', 'photo' ), true ) ) {
						continue;
					}
					if ( is_scalar( $value ) ) {
						$sanitized                          = ( new FieldTypeRegistry() )->get( $field->get( 'type' ) )->sanitize( $value, $field );
						$payload['values'][ $field->key() ] = is_array( $sanitized ) ? array_map( static fn ( string $item ): string => mb_substr( $item, 0, 5000 ), $sanitized ) : mb_substr( $sanitized, 0, 5000 );
					} elseif ( 'checkbox' === $field->get( 'type' ) && is_array( $value ) && count( $value ) <= 500 && count( array_filter( $value, 'is_scalar' ) ) === count( $value ) ) {
						$payload['values'][ $field->key() ] = ( new FieldTypeRegistry() )->get( 'checkbox' )->sanitize( $value, $field );
					}
				}
			}
			$token = bin2hex( random_bytes( 16 ) );
			TransientStore::set( 'tbreg_entry_error_' . get_current_user_id() . '_' . $token, $payload, 300 );
			$args['tbreg_error'] = $token;
			$args['edit']        = 1;
		} else {
			$args['tbreg_notice'] = Notices::put( __( 'Inscripción actualizada.', 'toolsbox-registros' ) );
		}
		wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php' ) ), 303 );
		exit;
	}
	/**
	 * Muestra la inscripción organizada en secciones, con resumen lateral.
	 *
	 * @return void
	 */
	public function render(): void {
		Menu::require_access( 'tbreg_view_entries' );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- ID y modo de lectura; la edición se autoriza en POST.
		$id      = isset( $_GET['id'] ) && is_scalar( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		$editing = isset( $_GET['edit'] ) && is_string( $_GET['edit'] ) && '1' === sanitize_key( wp_unslash( $_GET['edit'] ) ) && current_user_can( 'tbreg_edit_entries' );
		$token   = isset( $_GET['tbreg_error'] ) && is_string( $_GET['tbreg_error'] ) ? sanitize_key( $_GET['tbreg_error'] ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$entry = $this->entries->find( $id );
		$form  = null === $entry ? null : $this->forms->find( (int) $entry['form_id'] );
		if ( null === $entry || null === $form ) {
			wp_die( esc_html__( 'La inscripción o su formulario no existe.', 'toolsbox-registros' ), '', array( 'response' => 404 ) );
		}
		$values   = $this->entries->values( $id );
		$registry = new FieldTypeRegistry();
		$feedback = array();
		if ( $editing && preg_match( '/^[a-f0-9]{32}$/D', $token ) ) {
			$key      = 'tbreg_entry_error_' . get_current_user_id() . '_' . $token;
			$feedback = TransientStore::get( $key );
			$feedback = is_array( $feedback ) ? $feedback : array();
			TransientStore::delete( $key );
		}
		$statuses  = FormsListTable::entry_statuses();
		$user      = empty( $entry['user_id'] ) ? false : get_userdata( (int) $entry['user_id'] );
		$person    = $user ? $user->display_name . ' (#' . $entry['user_id'] . ')' : ( empty( $entry['user_id'] ) ? __( 'Visitante', 'toolsbox-registros' ) : '#' . $entry['user_id'] );
		$layout    = $this->layout( $form->fields(), $values );
		$name      = $layout['name'];
		$entry_url = add_query_arg(
			array(
				'page' => 'toolsbox-registros-entry',
				'id'   => $id,
			),
			admin_url( 'admin.php' )
		);
		/* translators: %d: ID de la inscripción. */
		$number = sprintf( __( 'Inscripción #%d', 'toolsbox-registros' ), $id );
		?>
		<div class="wrap tbreg-admin tbreg-entry-page">
		<p class="tbreg-entry-back"><a href="<?php echo esc_url( EntriesFilters::list_url( array( 'form_id' => $form->id() ) ) ); ?>">&larr; <?php esc_html_e( 'Volver a inscripciones', 'toolsbox-registros' ); ?></a></p>
		<header class="tbreg-entry-header">
			<div class="tbreg-entry-identity">
				<?php if ( '' !== $layout['photo'] ) : ?>
					<img class="tbreg-entry-avatar" src="<?php echo esc_attr( $layout['photo'] ); ?>" alt="">
				<?php else : ?>
					<span class="tbreg-entry-avatar tbreg-entry-initials" aria-hidden="true"><?php echo esc_html( $this->initials( '' !== $name ? $name : (string) $id ) ); ?></span>
				<?php endif; ?>
				<div>
					<h1><?php echo esc_html( '' !== $name ? $name : $number ); ?></h1>
					<p class="tbreg-entry-subtitle">
						<?php
						$parts = array_filter( array( '' !== $name ? $number : '', $form->get( 'title' ), (string) ( $entry['email'] ?? '' ) ) );
						echo esc_html( implode( ' · ', $parts ) );
						?>
					</p>
				</div>
			</div>
			<span class="tbreg-entry-status" data-status="<?php echo esc_attr( $entry['status'] ); ?>"><?php echo esc_html( $statuses[ $entry['status'] ] ?? $entry['status'] ); ?></span>
			<div class="tbreg-entry-actions">
				<?php if ( $form->settings()['pdf_enabled'] ) : ?>
					<a class="button" href="
					<?php
					echo esc_url(
						wp_nonce_url(
							add_query_arg(
								array(
									'action'   => 'tbreg_receipt',
									'entry_id' => $id,
								),
								admin_url( 'admin-post.php' )
							),
							'tbreg_receipt_' . $id
						)
					);
					?>
											"><span class="dashicons dashicons-pdf" aria-hidden="true"></span> <?php esc_html_e( 'Descargar PDF de inscripción', 'toolsbox-registros' ); ?></a>
				<?php endif; ?>
				<?php if ( $editing ) : ?>
					<a class="button" href="<?php echo esc_url( $entry_url ); ?>"><?php esc_html_e( 'Cancelar edición', 'toolsbox-registros' ); ?></a>
				<?php elseif ( current_user_can( 'tbreg_edit_entries' ) ) : ?>
					<a class="button button-primary" href="<?php echo esc_url( add_query_arg( 'edit', 1, $entry_url ) ); ?>"><span class="dashicons dashicons-edit" aria-hidden="true"></span> <?php esc_html_e( 'Editar datos y estado', 'toolsbox-registros' ); ?></a>
				<?php endif; ?>
			</div>
		</header>
		<hr class="wp-header-end">
		<?php
		Notices::render();
		if ( ! empty( $feedback['message'] ) ) {
			echo '<div class="notice notice-error" role="alert"><p>' . esc_html( $feedback['message'] ) . '</p></div>';
		}
		if ( $editing ) :
			?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="tbreg-entry-editor tbreg-registration" novalidate>
		<input type="hidden" name="action" value="tbreg_save_entry"><input type="hidden" name="tbreg_id" value="<?php echo esc_attr( (string) $id ); ?>"><input type="hidden" name="tbreg_revision" value="<?php echo esc_attr( EntryRepository::revision( $entry, $values ) ); ?>"><input type="hidden" name="tbreg_form_revision" value="<?php echo esc_attr( $form->revision() ); ?>">
			<?php wp_nonce_field( 'tbreg_save_entry_' . $id, 'tbreg_nonce' ); ?>
		<?php endif; ?>
		<div class="tbreg-entry-layout">
			<div class="tbreg-entry-main tbreg-entry-values">
				<?php if ( $editing ) : ?>
					<p class="tbreg-entry-note"><?php esc_html_e( 'Los campos eliminados, las fotografías, el consentimiento y los valores ocultos se conservan sin editar. Los datos históricos que no cambies se mantienen.', 'toolsbox-registros' ); ?></p>
				<?php endif; ?>
				<?php
				$focused = false;
				foreach ( $layout['sections'] as $section ) :
					?>
					<section class="tbreg-entry-section">
						<h2 class="tbreg-entry-section-title"><?php echo esc_html( $section['title'] ); ?></h2>
						<div class="tbreg-entry-grid<?php echo $editing ? ' tbreg-fields' : ''; ?>">
						<?php
						foreach ( $section['items'] as $item ) {
							if ( null === $item['field'] ) {
								$this->read_item( $item['label'], $item['text'], 'full' );
								continue;
							}
							$field = $item['field'];
							$value = $values[ $field->key() ] ?? '';
							if ( $editing && $field->storesValue() && ! $field->get( 'archived' ) && ! in_array( $field->get( 'type' ), array( 'hidden', 'consent', 'photo' ), true ) ) {
								$error = $feedback['errors'][ $field->key() ] ?? '';
								// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- El FieldType genera HTML escapado por contexto.
								echo $this->editor_control( $registry, $field, $feedback['values'][ $field->key() ] ?? $value, $values[ $field->key() ] ?? '', $id, $error, ! $focused && '' !== $error );
								$focused = $focused || '' !== $error;
								continue;
							}
							$text = $this->display( $registry, $field, $value );
							$this->read_item( $item['label'], $text, $this->read_width( $field, $text ) );
						}
						?>
						</div>
					</section>
				<?php endforeach; ?>
				<?php if ( $editing ) : ?>
					<div class="tbreg-entry-savebar"><?php submit_button( __( 'Guardar inscripción', 'toolsbox-registros' ), 'primary', 'submit', false ); ?> <a class="button" href="<?php echo esc_url( $entry_url ); ?>"><?php esc_html_e( 'Cancelar', 'toolsbox-registros' ); ?></a></div>
				<?php endif; ?>
			</div>
			<aside class="tbreg-entry-side">
				<?php if ( '' !== $layout['photo'] ) : ?>
					<div class="tbreg-entry-card tbreg-entry-photo">
						<h2><?php echo esc_html( $layout['photo_label'] ); ?></h2>
						<img class="tbreg-photo-preview" src="<?php echo esc_attr( $layout['photo'] ); ?>" alt="<?php echo esc_attr( $layout['photo_label'] ); ?>">
					</div>
				<?php endif; ?>
				<div class="tbreg-entry-card">
					<h2><?php esc_html_e( 'Resumen', 'toolsbox-registros' ); ?></h2>
					<dl class="tbreg-entry-metadata">
						<dt><?php echo $editing ? '<label for="tbreg-detail-status">' . esc_html__( 'Estado', 'toolsbox-registros' ) . '</label>' : esc_html__( 'Estado', 'toolsbox-registros' ); ?></dt>
						<dd>
						<?php if ( $editing ) : ?>
							<select name="tbreg_status" id="tbreg-detail-status">
							<?php foreach ( $statuses as $key => $label ) : ?>
								<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $entry['status'], $key ); ?>><?php echo esc_html( $label ); ?></option>
							<?php endforeach; ?>
							</select>
						<?php else : ?>
							<span class="tbreg-entry-status" data-status="<?php echo esc_attr( $entry['status'] ); ?>"><?php echo esc_html( $statuses[ $entry['status'] ] ?? $entry['status'] ); ?></span>
						<?php endif; ?>
						</dd>
						<?php
						foreach (
							array(
								__( 'Formulario', 'toolsbox-registros' )  => $form->get( 'title' ),
								__( 'Fecha de inscripción', 'toolsbox-registros' ) => EntriesFilters::display_date( $entry['created_at'] ),
								__( 'Última actualización', 'toolsbox-registros' ) => EntriesFilters::display_date( $entry['updated_at'] ),
								__( 'Usuario', 'toolsbox-registros' )     => $person,
							) as $label => $text
						) :
							?>
							<dt><?php echo esc_html( $label ); ?></dt><dd><?php echo esc_html( (string) $text ); ?></dd>
						<?php endforeach; ?>
					</dl>
				</div>
				<details class="tbreg-entry-card tbreg-entry-technical">
					<summary><h2><?php esc_html_e( 'Datos técnicos', 'toolsbox-registros' ); ?></h2></summary>
					<dl class="tbreg-entry-metadata">
						<dt><?php esc_html_e( 'Página de origen', 'toolsbox-registros' ); ?></dt>
						<dd><?php echo '' !== (string) $entry['source_url'] ? '<a href="' . esc_url( (string) $entry['source_url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( (string) $entry['source_url'] ) . '</a>' : '&mdash;'; ?></dd>
						<?php
						$technical = array(
							__( 'Navegador', 'toolsbox-registros' )    => $entry['user_agent'],
							__( 'Huella de IP', 'toolsbox-registros' ) => $entry['ip_hash'],
						);
						foreach ( $layout['hidden'] as $label => $text ) {
							$technical[ $label ] = $text;
						}
						foreach ( $technical as $label => $text ) :
							?>
							<dt><?php echo esc_html( (string) $label ); ?></dt><dd class="tbreg-entry-code"><?php echo esc_html( '' !== (string) $text ? (string) $text : '—' ); ?></dd>
						<?php endforeach; ?>
					</dl>
				</details>
			</aside>
		</div>
		<?php
		if ( $editing ) {
			echo '</form>';
		}
		?>
		</div>
		<?php
	}
	/**
	 * Agrupa los campos por encabezado y separa foto, nombre, ocultos e históricos.
	 *
	 * @param Field[]             $fields Campos del formulario.
	 * @param array<string,mixed> $values Valores guardados.
	 * @return array{sections:array<int,array{title:string,items:array<int,array{field:?Field,label:string,text:string}>}>,photo:string,photo_label:string,name:string,hidden:array<string,string>}
	 */
	private function layout( array $fields, array $values ): array {
		$sections = array();
		$current  = array(
			'title' => __( 'Datos de la inscripción', 'toolsbox-registros' ),
			'items' => array(),
		);
		$history  = array();
		$photo    = '';
		$label    = '';
		$names    = array();
		$hidden   = array();
		$registry = new FieldTypeRegistry();
		foreach ( $fields as $field ) {
			$type  = $field->get( 'type' );
			$value = $values[ $field->key() ] ?? '';
			if ( 'heading' === $type ) {
				if ( $field->get( 'archived' ) ) {
					continue;
				}
				if ( array() !== $current['items'] ) {
					$sections[] = $current;
				}
				$current = array(
					'title' => $field->get( 'label' ),
					'items' => array(),
				);
				continue;
			}
			if ( 'photo' === $type ) {
				if ( '' === $photo && '' !== Photo::jpeg( (string) $value ) ) {
					$photo = (string) $value;
					$label = $field->get( 'label' );
				}
				continue;
			}
			if ( 'name' === $field->get( 'role' ) && is_scalar( $value ) && '' !== trim( (string) $value ) ) {
				$names[] = trim( (string) $value );
			}
			if ( 'hidden' === $type ) {
				$hidden[ $field->get( 'label' ) ] = $registry->get( $type )->toExport( $value, $field );
				continue;
			}
			$item = array(
				'field' => $field,
				'label' => $field->get( 'label' ) . ( $field->get( 'archived' ) ? __( ' (eliminado)', 'toolsbox-registros' ) : '' ),
				'text'  => '',
			);
			if ( $field->get( 'archived' ) ) {
				$history[] = $item;
				continue;
			}
			$current['items'][] = $item;
		}
		if ( array() !== $current['items'] ) {
			$sections[] = $current;
		}
		// Conserva también valores huérfanos sin permitir su modificación.
		$known = array_map( static fn ( Field $field ): string => $field->key(), $fields );
		foreach ( $values as $key => $value ) {
			if ( ! in_array( $key, $known, true ) ) {
				$history[] = array(
					'field' => null,
					'label' => (string) $key,
					'text'  => is_array( $value ) ? implode( ', ', $value ) : (string) $value,
				);
			}
		}
		if ( array() !== $history ) {
			$sections[] = array(
				'title' => __( 'Datos históricos', 'toolsbox-registros' ),
				'items' => $history,
			);
		}
		return array(
			'sections'    => $sections,
			'photo'       => $photo,
			'photo_label' => '' !== $label ? $label : __( 'Fotografía', 'toolsbox-registros' ),
			'name'        => implode( ' ', $names ),
			'hidden'      => $hidden,
		);
	}
	/**
	 * Texto legible de un valor guardado.
	 *
	 * @param FieldTypeRegistry $registry Tipos de campo.
	 * @param Field             $field Campo.
	 * @param mixed             $value Valor guardado.
	 * @return string|string[] Lista para opciones múltiples.
	 */
	private function display( FieldTypeRegistry $registry, Field $field, mixed $value ): string|array {
		if ( 'consent' === $field->get( 'type' ) ) {
			return '1' === (string) $value ? __( 'Sí', 'toolsbox-registros' ) : __( 'No registrado', 'toolsbox-registros' );
		}
		if ( is_array( $value ) ) {
			return array_values( array_filter( array_map( static fn ( mixed $item ): string => $registry->get( $field->get( 'type' ) )->toExport( array( $item ), $field ), $value ), static fn ( string $text ): bool => '' !== $text ) );
		}
		return $registry->get( $field->get( 'type' ) )->toExport( $value, $field );
	}
	/**
	 * Ancho de lectura: los datos cortos se muestran en dos columnas.
	 *
	 * @param Field           $field Campo.
	 * @param string|string[] $text Valor mostrado.
	 * @return string
	 */
	private function read_width( Field $field, string|array $text ): string {
		$long = is_array( $text ) ? count( $text ) > 3 || mb_strlen( implode( ', ', $text ) ) > 60 : mb_strlen( $text ) > 60 || str_contains( $text, "\n" );
		return $long || 'textarea' === $field->get( 'type' ) || mb_strlen( $field->get( 'label' ) ) > 70 ? 'full' : ( 'third' === $field->get( 'width' ) ? 'third' : 'half' );
	}
	/**
	 * Imprime un dato de solo lectura.
	 *
	 * @param string          $label Etiqueta.
	 * @param string|string[] $text Valor o lista de valores.
	 * @param string          $width Ancho del campo (full, half, third).
	 * @return void
	 */
	private function read_item( string $label, string|array $text, string $width ): void {
		echo '<div class="tbreg-entry-value tbreg-width-' . esc_attr( $width ) . '"><span class="tbreg-entry-label">' . esc_html( $label ) . '</span>';
		if ( is_array( $text ) ) {
			echo array() === $text ? '<p class="tbreg-entry-empty">—</p>' : '<ul class="tbreg-entry-chips"><li>' . implode( '</li><li>', array_map( 'esc_html', $text ) ) . '</li></ul>';
		} elseif ( '' === trim( $text ) ) {
			echo '<p class="tbreg-entry-empty">—</p>';
		} else {
			echo '<p>' . nl2br( esc_html( $text ) ) . '</p>';
		}
		echo '</div>';
	}
	/**
	 * Control editable que conserva valores históricos fuera del catálogo.
	 *
	 * @param FieldTypeRegistry $registry Tipos de campo.
	 * @param Field             $field Campo.
	 * @param mixed             $value Valor a mostrar.
	 * @param mixed             $stored Valor guardado.
	 * @param int               $id Inscripción.
	 * @param string            $error Error de validación.
	 * @param bool              $autofocus Enfocar el primer error.
	 * @return string HTML escapado por el tipo de campo.
	 */
	private function editor_control( FieldTypeRegistry $registry, Field $field, mixed $value, mixed $stored, int $id, string $error, bool $autofocus ): string {
		$data             = $field->toArray();
		$data['required'] = false;
		// Un valor histórico fuera del catálogo debe verse y conservarse si no cambia.
		if ( $registry->get( $field->get( 'type' ) )->supportsOptions() ) {
			foreach ( is_array( $stored ) ? $stored : array( $stored ) as $old ) {
				if ( '' !== (string) $old && ! in_array( $old, array_column( $data['options'], 'value' ), true ) ) {
					$data['options'][] = array(
						'value' => (string) $old,
						'label' => (string) $old . __( ' (valor anterior)', 'toolsbox-registros' ),
					);
				}
			}
		}
		// Los controles del navegador no deben impedir guardar datos antiguos sin cambios.
		$data['validation'] = array();
		$data['default']    = '';
		return $registry->get( $field->get( 'type' ) )->render(
			Field::fromArray( $data ),
			$value,
			array(
				'id'        => 'tbreg-entry-' . $id . '-' . $field->key(),
				'error'     => $error,
				'autofocus' => $autofocus,
			)
		);
	}
	/**
	 * Iniciales para el avatar de la cabecera.
	 *
	 * @param string $name Nombre visible.
	 * @return string
	 */
	private function initials( string $name ): string {
		$split = preg_split( '/\s+/u', trim( $name ) );
		$words = array_slice( false === $split ? array() : $split, 0, 2 );
		return mb_strtoupper( implode( '', array_map( static fn ( string $word ): string => mb_substr( $word, 0, 1 ), $words ) ) );
	}
}
