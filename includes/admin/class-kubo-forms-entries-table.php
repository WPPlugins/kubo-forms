<?php
/**
 * La lista de envíos (WP_List_Table, pintada en el servidor).
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Todo lo que se pinta sale escapado: los valores los escribió un visitante, y un XSS en la vista de envíos lo
 * ejecutaría el navegador de quien administra (el fallo más repetido en los plugins de formularios).
 */
final class Kubo_Forms_Entries_Table extends WP_List_Table {

	/**
	 * Formularios por id, para no pedir el título en cada fila.
	 *
	 * @var array<int, string>
	 */
	private $titles = array();

	/**
	 * El estado del aviso por correo de las filas de esta página.
	 *
	 * @var array<int, string>
	 */
	private $emails = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'entry',
				'plural'   => 'entries',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Lo que pide la vista (pestaña, formulario y búsqueda), leído de la URL.
	 *
	 * @return array view, form_id, search.
	 */
	public static function current_args() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- solo lectura: filtran la lista.
		$view = isset( $_REQUEST['view'] ) ? sanitize_key( wp_unslash( $_REQUEST['view'] ) ) : 'all';
		return array(
			'view'    => in_array( $view, array( 'all', 'new', 'spam' ), true ) ? $view : 'all',
			'form_id' => isset( $_REQUEST['form_id'] ) ? absint( $_REQUEST['form_id'] ) : 0,
			'search'  => isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '',
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Carga la página de envíos que toca.
	 */
	public function prepare_items() {
		$args                  = self::current_args();
		$result                = Kubo_Forms_Entries::query( array_merge( $args, array( 'page' => $this->get_pagenum(), 'per_page' => 20 ) ) );
		$this->items           = $result['rows'];
		$this->emails          = Kubo_Forms_Entries::email_statuses( wp_list_pluck( $this->items, 'id' ) );
		$this->_column_headers = array( $this->get_columns(), array(), array(), 'summary' );
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => 20,
			)
		);
	}

	/**
	 * Las columnas.
	 *
	 * @return array
	 */
	public function get_columns() {
		return array(
			'cb'       => '<input type="checkbox">',
			'summary'  => __( 'Submission', 'kubo-forms' ),
			'form'     => __( 'Form', 'kubo-forms' ),
			'delivery' => __( 'Notification', 'kubo-forms' ),
			'date'     => __( 'Date', 'kubo-forms' ),
		);
	}

	/**
	 * Las pestañas: todos (sin spam), nuevos y spam.
	 *
	 * @return array
	 */
	protected function get_views() {
		$args   = self::current_args();
		$counts = Kubo_Forms_Entries::view_counts( $args['form_id'] );
		$labels = array(
			/* translators: %s: number of submissions */
			'all'  => _n_noop( 'All <span class="count">(%s)</span>', 'All <span class="count">(%s)</span>', 'kubo-forms' ),
			/* translators: %s: number of submissions */
			'new'  => _n_noop( 'New <span class="count">(%s)</span>', 'New <span class="count">(%s)</span>', 'kubo-forms' ),
			/* translators: %s: number of submissions */
			'spam' => _n_noop( 'Spam <span class="count">(%s)</span>', 'Spam <span class="count">(%s)</span>', 'kubo-forms' ),
		);
		$views  = array();
		foreach ( $labels as $view => $label ) {
			$url            = add_query_arg( array_filter( array( 'view' => 'all' === $view ? null : $view, 'form_id' => $args['form_id'] ? $args['form_id'] : null ) ), Kubo_Forms_Entries_Page::url() );
			$views[ $view ] = sprintf(
				'<a href="%1$s"%2$s>%3$s</a>',
				esc_url( $url ),
				$args['view'] === $view ? ' class="current" aria-current="page"' : '',
				sprintf( translate_nooped_plural( $label, $counts[ $view ], 'kubo-forms' ), esc_html( number_format_i18n( $counts[ $view ] ) ) )
			);
		}
		return $views;
	}

	/**
	 * Las acciones en lote, según la pestaña.
	 *
	 * @return array
	 */
	protected function get_bulk_actions() {
		if ( ! current_user_can( 'kubo_forms_manage_entries' ) ) {
			return array();
		}
		$args    = self::current_args();
		$actions = 'spam' === $args['view']
			? array( 'ham' => __( 'Not spam', 'kubo-forms' ) )
			: array(
				'read' => __( 'Mark as read', 'kubo-forms' ),
				'spam' => __( 'Mark as spam', 'kubo-forms' ),
			);
		if ( 'spam' !== $args['view'] ) {
			// El cuestionario (0.5.0): mandar la nota a quien contestó, si el formulario la publica después.
			$actions['grade'] = __( 'Send grades by email', 'kubo-forms' );
		}
		$actions['delete'] = __( 'Delete permanently', 'kubo-forms' );
		return $actions;
	}

	/**
	 * El filtro por formulario y la exportación, encima de la lista.
	 *
	 * @param string $which 'top' o 'bottom'.
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}
		$args  = self::current_args();
		$forms = get_posts(
			array(
				'post_type'      => Kubo_Forms_Forms::POST_TYPE,
				'post_status'    => array( 'publish', 'draft', 'private' ),
				'posts_per_page' => 200,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
		echo '<div class="alignleft actions">';
		printf( '<label class="screen-reader-text" for="kubo-forms-filter-form">%s</label>', esc_html__( 'Filter by form', 'kubo-forms' ) );
		echo '<select name="form_id" id="kubo-forms-filter-form">';
		printf( '<option value="0">%s</option>', esc_html__( 'All forms', 'kubo-forms' ) );
		foreach ( $forms as $form ) {
			printf( '<option value="%1$d"%2$s>%3$s</option>', (int) $form->ID, selected( $args['form_id'], $form->ID, false ), esc_html( get_the_title( $form ) ) );
		}
		echo '</select>';
		submit_button( __( 'Filter', 'kubo-forms' ), '', 'filter_action', false );
		echo '</div>';

		if ( current_user_can( 'kubo_forms_export_entries' ) && $this->has_items() ) {
			printf(
				'<div class="alignleft actions"><a class="button" href="%1$s">%2$s</a></div>',
				esc_url( Kubo_Forms_Entries_Page::export_url( $args ) ),
				esc_html__( 'Export CSV', 'kubo-forms' )
			);
		}
	}

	/**
	 * La casilla de cada fila.
	 *
	 * @param array $item Envío.
	 * @return string
	 */
	protected function column_cb( $item ) {
		return sprintf( '<input type="checkbox" name="entry[]" value="%d">', (int) $item['id'] );
	}

	/**
	 * La columna principal: quién y el principio del mensaje, con el enlace al detalle y las acciones.
	 *
	 * @param array $item Envío.
	 * @return string
	 */
	protected function column_summary( $item ) {
		$summary = Kubo_Forms_Entries::summary( $item['fields'] );
		$who     = '' !== $summary['who'] ? $summary['who'] : sprintf( /* translators: %d: submission id */ __( 'Submission #%d', 'kubo-forms' ), (int) $item['id'] );
		$link    = Kubo_Forms_Entries_Page::url( array( 'entry' => (int) $item['id'] ) );
		$title   = sprintf(
			'<a class="row-title" href="%1$s">%2$s</a>%3$s',
			esc_url( $link ),
			esc_html( $who ),
			'new' === $item['status'] ? ' <span class="kubo-forms-badge">' . esc_html__( 'New', 'kubo-forms' ) . '</span>' : ''
		);
		$excerpt = '' !== $summary['excerpt'] ? '<p class="kubo-forms-excerpt">' . esc_html( $summary['excerpt'] ) . '</p>' : '';
		if ( isset( $item['meta']['quiz']['score'], $item['meta']['quiz']['total'] ) ) {
			/* translators: 1: points scored, 2: total points */
			$excerpt .= '<p class="kubo-forms-excerpt">' . esc_html( sprintf( __( 'Grade: %1$s/%2$s', 'kubo-forms' ), number_format_i18n( (int) $item['meta']['quiz']['score'] ), number_format_i18n( (int) $item['meta']['quiz']['total'] ) ) ) . ( isset( $item['meta']['quiz_released'] ) ? ' · ' . esc_html__( 'released', 'kubo-forms' ) : '' ) . '</p>';
		}

		$actions = array( 'view' => sprintf( '<a href="%1$s">%2$s</a>', esc_url( $link ), esc_html__( 'View', 'kubo-forms' ) ) );
		if ( current_user_can( 'kubo_forms_manage_entries' ) ) {
			$do = 'spam' === $item['status'] ? 'ham' : 'spam';
			$actions[ $do ] = sprintf(
				'<a href="%1$s">%2$s</a>',
				esc_url( Kubo_Forms_Entries_Page::action_url( $do, (int) $item['id'] ) ),
				'ham' === $do ? esc_html__( 'Not spam', 'kubo-forms' ) : esc_html__( 'Spam', 'kubo-forms' )
			);
			$actions['delete'] = sprintf(
				'<a class="submitdelete" href="%1$s">%2$s</a>',
				esc_url( Kubo_Forms_Entries_Page::action_url( 'delete', (int) $item['id'] ) ),
				esc_html__( 'Delete permanently', 'kubo-forms' )
			);
		}
		return $title . $excerpt . $this->row_actions( $actions );
	}

	/**
	 * El formulario, con el enlace que filtra por él.
	 *
	 * @param array $item Envío.
	 * @return string
	 */
	protected function column_form( $item ) {
		$form_id = (int) $item['form_id'];
		if ( ! isset( $this->titles[ $form_id ] ) ) {
			$this->titles[ $form_id ] = get_the_title( $form_id );
		}
		return sprintf( '<a href="%1$s">%2$s</a>', esc_url( Kubo_Forms_Entries_Page::url( array( 'form_id' => $form_id ) ) ), esc_html( '' !== $this->titles[ $form_id ] ? $this->titles[ $form_id ] : '#' . $form_id ) );
	}

	/**
	 * Si el aviso salió.
	 *
	 * @param array $item Envío.
	 * @return string
	 */
	protected function column_delivery( $item ) {
		if ( 'spam' === $item['status'] ) {
			/* translators: %s: why it was marked as spam */
			return esc_html( sprintf( __( 'Spam (%s)', 'kubo-forms' ), Kubo_Forms_Entries_Page::spam_reason_label( (string) $item['spam_reason'] ) ) );
		}
		return Kubo_Forms_Entries_Page::delivery_badge( isset( $this->emails[ (int) $item['id'] ] ) ? $this->emails[ (int) $item['id'] ] : '' );
	}

	/**
	 * La fecha, en la hora del sitio.
	 *
	 * @param array $item Envío.
	 * @return string
	 */
	protected function column_date( $item ) {
		$local = Kubo_Forms_Entries_Page::local_date( $item['created_at'] );
		return esc_html( $local );
	}

	/**
	 * Sin envíos.
	 */
	public function no_items() {
		esc_html_e( 'No submissions yet.', 'kubo-forms' );
	}
}
