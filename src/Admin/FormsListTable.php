<?php
/**
 * Listado paginado de formularios.
 *
 * @package ToolsBoxRegistros
 */

declare(strict_types=1);

namespace Codwelt\ToolsBoxRegistros\Admin;

use Codwelt\ToolsBoxRegistros\Repository\FormRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Adapta el repositorio a la tabla nativa de WordPress.
 */
final class FormsListTable extends \WP_List_Table {
	/**
	 * Repositorio del listado.
	 *
	 * @var FormRepository
	 */
	private FormRepository $forms;

	/**
	 * Formularios e inscritos por estado.
	 *
	 * @var array<string,array{forms:int,entries:int}>|null
	 */
	private ?array $summary = null;

	/**
	 * Inicializa la tabla.
	 *
	 * @param FormRepository|null $forms Repositorio opcional.
	 */
	public function __construct( ?FormRepository $forms = null ) {
		parent::__construct(
			array(
				'singular' => 'tbreg_form',
				'plural'   => 'tbreg_forms',
				'ajax'     => false,
			)
		);
		$this->forms = $forms ?? new FormRepository();
	}

	/**
	 * Nombres traducidos de estados de formularios.
	 *
	 * @return array<string,string>
	 */
	public static function form_statuses(): array {
		return array(
			'draft'     => __( 'Borrador', 'toolsbox-registros' ),
			'published' => __( 'Publicado', 'toolsbox-registros' ),
			'closed'    => __( 'Cerrado', 'toolsbox-registros' ),
			'trash'     => __( 'Papelera', 'toolsbox-registros' ),
		);
	}

	/**
	 * Nombres traducidos de estados de inscripciones.
	 *
	 * @return array<string,string>
	 */
	public static function entry_statuses(): array {
		return array(
			'confirmed' => __( 'Confirmado', 'toolsbox-registros' ),
			'pending'   => __( 'Pendiente', 'toolsbox-registros' ),
			'attended'  => __( 'Asistió', 'toolsbox-registros' ),
			'cancelled' => __( 'Cancelado', 'toolsbox-registros' ),
			'waitlist'  => __( 'Lista de espera', 'toolsbox-registros' ),
		);
	}

	/**
	 * Formularios e inscritos por estado, calculados una sola vez.
	 *
	 * @return array<string,array{forms:int,entries:int}>
	 */
	public function summary(): array {
		$this->summary ??= $this->forms->summary();
		return $this->summary;
	}

	/**
	 * Pestañas de estado con su número de formularios.
	 *
	 * @return array<string,string>
	 */
	protected function get_views(): array {
		$summary = $this->summary();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Filtro de lectura.
		$current = isset( $_GET['status'] ) && is_string( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : '';
		$active  = array_sum( array_map( static fn ( array $row ): int => $row['forms'], array_diff_key( $summary, array( 'trash' => true ) ) ) );
		$views   = array( '' => array( __( 'Todos', 'toolsbox-registros' ), $active ) );
		foreach ( array(
			'published' => __( 'Publicados', 'toolsbox-registros' ),
			'draft'     => __( 'Borradores', 'toolsbox-registros' ),
			'closed'    => __( 'Cerrados', 'toolsbox-registros' ),
			'trash'     => __( 'Papelera', 'toolsbox-registros' ),
		) as $status => $label ) {
			if ( '' === $current || $status === $current || ! empty( $summary[ $status ]['forms'] ) ) {
				$views[ $status ] = array( $label, $summary[ $status ]['forms'] ?? 0 );
			}
		}
		$links = array();
		foreach ( $views as $status => list( $label, $count ) ) {
			$url                                       = add_query_arg(
				array_filter(
					array(
						'page'   => 'toolsbox-registros',
						'status' => $status,
					)
				),
				admin_url( 'admin.php' )
			);
			$links[ '' === $status ? 'all' : $status ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%s)</span></a>',
				esc_url( $url ),
				$status === $current ? ' class="current" aria-current="page"' : '',
				esc_html( $label ),
				esc_html( number_format_i18n( $count ) )
			);
		}
		return $links;
	}

	/**
	 * Define las columnas.
	 *
	 * @return array<string,string>
	 */
	public function get_columns(): array {
		return array(
			'title'     => __( 'Formulario', 'toolsbox-registros' ),
			'status'    => __( 'Estado', 'toolsbox-registros' ),
			'entries'   => __( 'Inscritos', 'toolsbox-registros' ),
			'dates'     => __( 'Periodo de inscripción', 'toolsbox-registros' ),
			'shortcode' => __( 'Shortcode', 'toolsbox-registros' ),
		);
	}

	/**
	 * Orden disponible.
	 *
	 * @return array<string,array>
	 */
	protected function get_sortable_columns(): array {
		return array( 'title' => array( 'title', false ) );
	}

	/**
	 * Obtiene filtros de lectura y carga una página.
	 *
	 * @return void
	 */
	public function prepare_items(): void {
		Menu::require_access( 'tbreg_manage_forms' );
		$args = array(
			'per_page' => 20,
			'offset'   => ( $this->get_pagenum() - 1 ) * 20,
		);
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Filtros de lectura; no modifican datos.
		foreach ( array( 'status', 's', 'orderby', 'order' ) as $key ) {
			$value = isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
			if ( 'status' === $key && isset( self::form_statuses()[ $value ] ) ) {
				$args['status'] = $value;
			} elseif ( 's' === $key ) {
				$args['search'] = $value;
			} elseif ( in_array( $key, array( 'orderby', 'order' ), true ) ) {
				$args[ $key ] = $value;
			}
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$this->items           = $this->forms->all( $args );
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'title' );
		$this->set_pagination_args(
			array(
				'total_items' => $this->forms->count( $args ),
				'per_page'    => 20,
			)
		);
	}

	/**
	 * Título y acciones por fila.
	 *
	 * @param mixed $item Formulario.
	 * @return string
	 */
	public function column_title( $item ): string {
		$edit       = add_query_arg(
			array(
				'page' => 'toolsbox-registros-edit',
				'id'   => $item->id(),
			),
			admin_url( 'admin.php' )
		);
		$actions    = array( 'edit' => '<a href="' . esc_url( $edit ) . '">' . esc_html__( 'Editar', 'toolsbox-registros' ) . '</a>' );
		$operations = 'trash' === $item->get( 'status' ) ? array( 'restore' => __( 'Restaurar como borrador', 'toolsbox-registros' ) ) : array(
			'duplicate' => __( 'Duplicar', 'toolsbox-registros' ),
			'close'     => __( 'Cerrar inscripciones', 'toolsbox-registros' ),
			'trash'     => __( 'Papelera', 'toolsbox-registros' ),
		);
		foreach ( $operations as $operation => $label ) {
			$url                   = wp_nonce_url(
				add_query_arg(
					array(
						'action'    => 'tbreg_form_action',
						'operation' => $operation,
						'id'        => $item->id(),
					),
					admin_url( 'admin-post.php' )
				),
				'tbreg_form_action_' . $operation . '_' . $item->id()
			);
			$actions[ $operation ] = '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		}
		foreach ( array(
			'entries' => array( 'tbreg_view_entries', __( 'Ver inscritos', 'toolsbox-registros' ) ),
			'export'  => array( 'tbreg_export_entries', __( 'Exportar', 'toolsbox-registros' ) ),
		) as $action => $details ) {
			if ( current_user_can( $details[0] ) ) {
				$url                = add_query_arg(
					array(
						'page'    => 'toolsbox-registros-' . $action,
						'form_id' => $item->id(),
					),
					admin_url( 'admin.php' )
				);
				$actions[ $action ] = '<a href="' . esc_url( $url ) . '">' . esc_html( $details[1] ) . '</a>';
			}
		}
		$meta = array( '#' . $item->id() );
		if ( '' !== (string) $item->get( 'slug' ) ) {
			$meta[] = '/' . $item->get( 'slug' );
		}
		$updated = strtotime( (string) $item->get( 'updated_at' ) . ' UTC' );
		if ( false !== $updated && $updated > 0 ) {
			/* translators: %s: tiempo transcurrido, p. ej. «3 días». */
			$meta[] = sprintf( __( 'Actualizado hace %s', 'toolsbox-registros' ), human_time_diff( $updated ) );
		}
		return '<strong><a class="row-title" href="' . esc_url( $edit ) . '">' . esc_html( $item->get( 'title' ) ) . '</a></strong><span class="tbreg-form-meta">' . esc_html( implode( ' · ', $meta ) ) . '</span>' . $this->row_actions( $actions );
	}

	/**
	 * Valores escapados del resto de columnas.
	 *
	 * @param mixed  $item Formulario.
	 * @param string $column_name Columna solicitada.
	 * @return string
	 */
	public function column_default( $item, $column_name ): string {
		if ( 'shortcode' === $column_name ) {
			$shortcode = '[toolsbox_registro id="' . $item->id() . '"]';
			return '<span class="tbreg-shortcode-chip"><input class="tbreg-shortcode" readonly aria-label="' . esc_attr__( 'Shortcode del formulario', 'toolsbox-registros' ) . '" value="' . esc_attr( $shortcode ) . '"><button type="button" class="button button-small" data-tbreg-copy="' . esc_attr( $shortcode ) . '"><span class="dashicons dashicons-admin-page" aria-hidden="true"></span> ' . esc_html__( 'Copiar', 'toolsbox-registros' ) . '</button></span>';
		}
		if ( 'status' === $column_name ) {
			$status = (string) $item->get( 'status' );
			return '<span class="tbreg-status-badge" data-status="' . esc_attr( $status ) . '">' . esc_html( self::form_statuses()[ $status ] ?? $status ) . '</span>';
		}
		$settings = $item->settings();
		if ( 'entries' === $column_name ) {
			$count    = (int) $item->get( 'entries_count' );
			$capacity = (int) $settings['capacity'];
			$html     = '<span class="tbreg-entries-count">' . esc_html( number_format_i18n( $count ) ) . '</span>';
			if ( $capacity <= 0 ) {
				return $html . '<span class="tbreg-entries-capacity">' . esc_html__( 'Cupo ilimitado', 'toolsbox-registros' ) . '</span>';
			}
			$percent = min( 100, (int) round( $count / $capacity * 100 ) );
			$level   = $percent >= 100 ? 'full' : ( $percent >= 80 ? 'high' : 'ok' );
			/* translators: %s: cupo máximo. */
			$html .= '<span class="tbreg-entries-capacity">' . esc_html( sprintf( __( 'de %s cupos', 'toolsbox-registros' ), number_format_i18n( $capacity ) ) ) . '</span>';
			return $html . '<span class="tbreg-capacity-bar" data-level="' . esc_attr( $level ) . '" role="img" aria-label="' . esc_attr( $percent . ' %' ) . '"><span style="width:' . esc_attr( (string) $percent ) . '%"></span></span>';
		}
		if ( 'dates' === $column_name ) {
			if ( '' === $settings['opens_at'] && '' === $settings['closes_at'] ) {
				return '<span class="tbreg-dates-empty">' . esc_html__( 'Sin fechas límite', 'toolsbox-registros' ) . '</span>';
			}
			$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
			$html   = '';
			foreach ( array(
				'opens_at'  => __( 'Abre', 'toolsbox-registros' ),
				'closes_at' => __( 'Cierra', 'toolsbox-registros' ),
			) as $key => $label ) {
				$value = '' !== $settings[ $key ] ? mysql2date( $format, $settings[ $key ] ) : '—';
				$html .= '<span class="tbreg-date-line"><span class="tbreg-date-label">' . esc_html( $label ) . '</span> ' . esc_html( (string) $value ) . '</span>';
			}
			return $html;
		}
		return '';
	}

	/**
	 * Mensaje sin resultados.
	 *
	 * @return void
	 */
	public function no_items(): void {
		echo '<div class="tbreg-forms-empty"><span class="dashicons dashicons-clipboard" aria-hidden="true"></span><p>' . esc_html__( 'No se encontraron formularios.', 'toolsbox-registros' ) . '</p>';
		if ( current_user_can( 'tbreg_manage_forms' ) ) {
			echo '<a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=toolsbox-registros-edit' ) ) . '">' . esc_html__( 'Crear formulario', 'toolsbox-registros' ) . '</a>';
		}
		echo '</div>';
	}
}
