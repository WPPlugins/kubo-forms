<?php
/**
 * La pantalla de envíos: lista, detalle, acciones y exportación.
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Kubo Forms → Envíos.
 *
 * - **Capacidades propias**, una por tipo de acción (`kubo_forms_view_entries`, `…_manage_entries`,
 *   `…_export_entries`): los envíos son datos personales y por defecto solo los ve el administrador
 *   (Kubo_Forms_Install::grant_capabilities()).
 * - **Toda acción comprueba nonce y capacidad**, también las de una fila: en varios plugins de formularios se
 *   podían leer, exportar o borrar envíos ajenos (IDOR) porque solo se miraba una de las dos.
 * - Abrir un envío lo marca como leído.
 */
final class Kubo_Forms_Entries_Page {

	const SLUG = 'kubo-forms-entries';

	/**
	 * El sufijo de la página que da add_submenu_page().
	 *
	 * @var string
	 */
	private static $hook = '';

	/**
	 * Engancha la página.
	 */
	public static function boot() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 9 );
		add_action( 'admin_post_kubo_forms_entry', array( __CLASS__, 'handle_action' ) );
		add_action( 'admin_post_kubo_forms_export', array( __CLASS__, 'handle_export' ) );
	}

	/**
	 * Kubo Forms → Envíos, con el número de envíos nuevos, y el mismo número en «Kubo Forms» (el elemento de primer
	 * nivel): con el menú plegado, el submenú no se ve. El número sale de una caché (`Kubo_Forms_Entries::new_count()`):
	 * esto corre en todas las pantallas del admin, y sin envíos que mirar no hace ninguna consulta.
	 */
	public static function menu() {
		$new   = current_user_can( 'kubo_forms_view_entries' ) ? Kubo_Forms_Entries::new_count() : 0;
		$title = __( 'Submissions', 'kubo-forms' );
		if ( $new ) {
			$title .= ' ' . self::bubble( $new );
			self::add_top_level_bubble( self::bubble( $new ) );
		}
		self::$hook = (string) add_submenu_page(
			'edit.php?post_type=' . Kubo_Forms_Forms::POST_TYPE,
			__( 'Submissions', 'kubo-forms' ),
			$title,
			'kubo_forms_view_entries',
			self::SLUG,
			array( __CLASS__, 'render' ),
			1
		);
		add_action( 'load-' . self::$hook, array( __CLASS__, 'load' ) );
	}

	/**
	 * La burbuja de WordPress con un número (la de los comentarios pendientes), con su texto para lectores de pantalla.
	 *
	 * @param int $count Envíos nuevos.
	 * @return string
	 */
	public static function bubble( $count ) {
		return sprintf(
			'<span class="awaiting-mod count-%1$d"><span class="pending-count" aria-hidden="true">%2$s</span><span class="screen-reader-text">%3$s</span></span>',
			(int) $count,
			esc_html( number_format_i18n( $count ) ),
			/* translators: %s: number of new submissions */
			esc_html( sprintf( _n( '%s new submission', '%s new submissions', $count, 'kubo-forms' ), number_format_i18n( $count ) ) )
		);
	}

	/**
	 * Pone la burbuja en «Kubo Forms» del menú lateral. WordPress crea ese elemento con el tipo de contenido antes de
	 * `admin_menu`, así que aquí ya está en `$menu`.
	 *
	 * @param string $bubble HTML de la burbuja.
	 */
	private static function add_top_level_bubble( $bubble ) {
		global $menu;
		if ( ! is_array( $menu ) ) {
			return;
		}
		$parent = 'edit.php?post_type=' . Kubo_Forms_Forms::POST_TYPE;
		foreach ( $menu as $position => $item ) {
			if ( isset( $item[0], $item[2] ) && $parent === $item[2] && false === strpos( (string) $item[0], 'awaiting-mod' ) ) {
				$menu[ $position ][0] .= ' ' . $bubble; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- así se pone un número en un menú que crea WordPress.
				break;
			}
		}
	}

	/**
	 * Al cargar la página: las acciones en lote y la hoja de estilos.
	 */
	public static function load() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- se comprueba abajo, antes de actuar.
		$action = '';
		foreach ( array( 'action', 'action2' ) as $key ) {
			$value = isset( $_REQUEST[ $key ] ) ? sanitize_key( wp_unslash( $_REQUEST[ $key ] ) ) : '';
			if ( '' !== $value && '-1' !== $value ) {
				$action = $value;
				break;
			}
		}
		$ids = isset( $_REQUEST['entry'] ) && is_array( $_REQUEST['entry'] ) ? Kubo_Forms_Entries::ids( array_map( 'intval', wp_unslash( $_REQUEST['entry'] ) ) ) : array();
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( '' === $action || ! $ids ) {
			// El formulario de la lista es GET: sin acción, que la URL no arrastre el nonce (como las listas de WordPress).
			if ( ! empty( $_GET['_wp_http_referer'] ) && isset( $_SERVER['REQUEST_URI'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo limpia la URL.
				wp_safe_redirect( remove_query_arg( array( '_wp_http_referer', '_wpnonce', 'action', 'action2', 'filter_action' ), esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) ) );
				exit;
			}
			return;
		}
		// Capacidad y nonce antes de tocar nada (apply() vuelve a mirar la capacidad).
		if ( ! current_user_can( 'kubo_forms_manage_entries' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage submissions.', 'kubo-forms' ), 403 );
		}
		check_admin_referer( 'bulk-entries' );
		$done = self::apply( $action, $ids );
		wp_safe_redirect( add_query_arg( array( 'done' => $done, 'did' => $action ), wp_get_referer() ? wp_get_referer() : self::url() ) );
		exit;
	}

	/**
	 * Carga la clase de la lista, que necesita WP_List_Table (solo existe en el admin, y solo hace falta aquí).
	 */
	private static function load_table() {
		require_once KUBO_FORMS_DIR . 'includes/admin/class-kubo-forms-entries-table.php';
	}

	/**
	 * Aplica una acción a unos envíos, comprobando la capacidad.
	 *
	 * @param string $action 'read', 'spam', 'ham', 'delete' o 'crm_retry'.
	 * @param int[]  $ids    Envíos.
	 * @return int Cuántos.
	 */
	private static function apply( $action, array $ids ) {
		if ( ! current_user_can( 'kubo_forms_manage_entries' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage submissions.', 'kubo-forms' ), 403 );
		}
		switch ( $action ) {
			case 'read':
				return Kubo_Forms_Entries::set_status( $ids, 'read' );
			case 'spam':
				return Kubo_Forms_Entries::set_status( $ids, 'spam' );
			case 'ham':
				return Kubo_Forms_Entries::set_status( $ids, 'read' );
			case 'delete':
				return Kubo_Forms_Entries::delete( $ids );
			case 'crm_retry':
				// Vuelve a la cola y sale al acabar esta petición.
				return count( array_filter( array_map( array( 'Kubo_Forms_Kubo_Crm', 'retry' ), $ids ) ) );
			case 'grade':
				return self::send_grades( $ids );
		}
		return 0;
	}

	/**
	 * Manda la nota de unos envíos (0.5.0): de los que tienen nota y no son spam, de un formulario que la publica
	 * después, y una vez cada uno (lo que no sale, por el tope o por un fallo, se puede volver a mandar).
	 *
	 * @param int[] $ids Envíos.
	 * @return int Cuántas notas salieron.
	 */
	private static function send_grades( array $ids ) {
		$sent = 0;
		foreach ( array_slice( $ids, 0, 200 ) as $id ) {
			$entry = Kubo_Forms_Entries::get( $id );
			$form  = $entry ? get_post( (int) $entry['form_id'] ) : null;
			if ( ! $entry || ! $form || 'spam' === $entry['status'] || empty( $entry['meta']['quiz'] ) || isset( $entry['meta']['quiz_released'] ) ) {
				continue;
			}
			if ( 'manual' !== Kubo_Forms_Settings::options( $form )['quiz']['release'] ) {
				continue;
			}
			if ( Kubo_Forms_Mail::grade( $form, $entry ) ) {
				Kubo_Forms_Entries::update_meta( $id, 'quiz_released', array( 'at' => gmdate( 'Y-m-d H:i:s' ) ) );
				++$sent;
			}
		}
		return $sent;
	}

	/**
	 * Una acción sobre un envío (los enlaces de cada fila y los botones del detalle).
	 */
	public static function handle_action() {
		if ( ! current_user_can( 'kubo_forms_manage_entries' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage submissions.', 'kubo-forms' ), 403 );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- el nonce lleva la acción y el envío: se leen para comprobarlo justo debajo.
		$id     = isset( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0;
		$action = isset( $_GET['do'] ) ? sanitize_key( wp_unslash( $_GET['do'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		check_admin_referer( 'kubo_forms_entry_' . $action . '_' . $id );
		$done = self::apply( $action, array( $id ) );
		$back = 'delete' === $action ? self::url() : wp_get_referer();
		wp_safe_redirect( add_query_arg( array( 'done' => $done, 'did' => $action ), $back ? $back : self::url() ) );
		exit;
	}

	/**
	 * La descarga del CSV.
	 */
	public static function handle_export() {
		if ( ! current_user_can( 'kubo_forms_export_entries' ) ) {
			wp_die( esc_html__( 'You are not allowed to export submissions.', 'kubo-forms' ), 403 );
		}
		check_admin_referer( 'kubo_forms_export' );
		self::load_table();
		$args = Kubo_Forms_Entries_Table::current_args();
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="kubo-forms-' . gmdate( 'Y-m-d' ) . '.csv"' );
		header( 'X-Content-Type-Options: nosniff' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- la descarga va directa a la respuesta.
		Kubo_Forms_Export::write( $out, $args );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * La URL de la pantalla.
	 *
	 * @param array $args Parámetros.
	 * @return string
	 */
	public static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'post_type' => Kubo_Forms_Forms::POST_TYPE, 'page' => self::SLUG ), $args ), admin_url( 'edit.php' ) );
	}

	/**
	 * La URL de una acción sobre un envío, con su nonce.
	 *
	 * @param string $action Acción.
	 * @param int    $id     Envío.
	 * @return string
	 */
	public static function action_url( $action, $id ) {
		return wp_nonce_url( add_query_arg( array( 'action' => 'kubo_forms_entry', 'do' => $action, 'entry' => $id ), admin_url( 'admin-post.php' ) ), 'kubo_forms_entry_' . $action . '_' . $id );
	}

	/**
	 * La URL de la exportación de una vista, con su nonce.
	 *
	 * @param array $args view, form_id, search.
	 * @return string
	 */
	public static function export_url( array $args ) {
		return wp_nonce_url(
			add_query_arg(
				array_filter(
					array(
						'action'  => 'kubo_forms_export',
						'view'    => $args['view'],
						'form_id' => $args['form_id'] ? $args['form_id'] : null,
						's'       => '' !== $args['search'] ? $args['search'] : null,
					)
				),
				admin_url( 'admin-post.php' )
			),
			'kubo_forms_export'
		);
	}

	/**
	 * El motivo de un spam, para personas.
	 *
	 * @param string $reason Código.
	 * @return string
	 */
	public static function spam_reason_label( $reason ) {
		$labels = array(
			'honeypot' => __( 'hidden field', 'kubo-forms' ),
			'time'     => __( 'sent too fast', 'kubo-forms' ),
			'stamp'    => __( 'invalid token', 'kubo-forms' ),
			'manual'   => __( 'marked by hand', 'kubo-forms' ),
			'spamguard' => 'SpamGuard',
		);
		return isset( $labels[ $reason ] ) ? $labels[ $reason ] : ( '' !== $reason ? $reason : __( 'marked by hand', 'kubo-forms' ) );
	}

	/**
	 * Una fecha guardada en UTC, en la hora y el idioma del sitio (wp_date() traduce los meses;
	 * get_date_from_gmt() no).
	 *
	 * @param string $utc Fecha en UTC ('Y-m-d H:i:s' o ISO 8601).
	 * @return string
	 */
	public static function local_date( $utc ) {
		$time = strtotime( (string) $utc . ( preg_match( '/(Z|[+-]\d{2}:?\d{2})$/', (string) $utc ) ? '' : ' UTC' ) );
		return false === $time ? '' : (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
	}

	/**
	 * El estado de una entrega, con texto (no solo color).
	 *
	 * @param string $status 'sent', 'failed', 'skipped' o ''.
	 * @return string HTML escapado.
	 */
	public static function delivery_badge( $status ) {
		$labels = array(
			'sent'    => __( 'Sent', 'kubo-forms' ),
			'failed'  => __( 'Failed', 'kubo-forms' ),
			'skipped' => __( 'Not sent', 'kubo-forms' ),
			'pending' => __( 'Waiting', 'kubo-forms' ),
			'sending' => __( 'Waiting', 'kubo-forms' ),
		);
		if ( ! isset( $labels[ $status ] ) ) {
			return '—';
		}
		return sprintf( '<span class="kubo-forms-delivery kubo-forms-delivery--%1$s">%2$s</span>', esc_attr( $status ), esc_html( $labels[ $status ] ) );
	}

	/**
	 * La página: la lista o, con `entry`, el detalle.
	 */
	public static function render() {
		if ( ! current_user_can( 'kubo_forms_view_entries' ) ) {
			wp_die( esc_html__( 'You are not allowed to view submissions.', 'kubo-forms' ), 403 );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- solo lectura.
		$entry = isset( $_GET['entry'] ) && ! is_array( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0;
		$done  = isset( $_GET['done'] ) ? absint( $_GET['done'] ) : null;
		$did   = isset( $_GET['did'] ) ? sanitize_key( wp_unslash( $_GET['did'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		echo '<div class="wrap kubo-forms-admin kf-app">';
		Kubo_Forms_Admin_UI::header( 'entries' );
		if ( $entry ) {
			self::render_detail( $entry, null !== $done && '' !== $did ? array( $did, $done ) : null );
		} else {
			Kubo_Forms_Admin_UI::title( __( 'Submissions', 'kubo-forms' ), __( 'Everything your forms received, kept in your WordPress even if an email fails.', 'kubo-forms' ) );
			if ( null !== $done && '' !== $did ) {
				self::notice( $did, $done );
			}
			self::render_list();
		}
		Kubo_Forms_Admin_UI::family();
		echo '</div>';
	}

	/**
	 * El aviso tras una acción.
	 *
	 * @param string $did  Acción.
	 * @param int    $done Cuántos.
	 */
	private static function notice( $did, $done ) {
		$messages = array(
			/* translators: %s: number of submissions */
			'read'   => _n_noop( '%s submission marked as read.', '%s submissions marked as read.', 'kubo-forms' ),
			/* translators: %s: number of submissions */
			'spam'   => _n_noop( '%s submission marked as spam.', '%s submissions marked as spam.', 'kubo-forms' ),
			/* translators: %s: number of submissions */
			'ham'    => _n_noop( '%s submission marked as not spam.', '%s submissions marked as not spam.', 'kubo-forms' ),
			/* translators: %s: number of submissions */
			'crm_retry' => _n_noop( '%s submission is being sent to Kubo CRM again.', '%s submissions are being sent to Kubo CRM again.', 'kubo-forms' ),
			/* translators: %s: number of grades */
			'grade'  => _n_noop( '%s grade sent by email.', '%s grades sent by email.', 'kubo-forms' ),
			/* translators: %s: number of submissions */
			'delete' => _n_noop( '%s submission deleted.', '%s submissions deleted.', 'kubo-forms' ),
		);
		if ( isset( $messages[ $did ] ) ) {
			printf( '<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html( sprintf( translate_nooped_plural( $messages[ $did ], $done, 'kubo-forms' ), number_format_i18n( $done ) ) ) );
		}
	}

	/**
	 * La lista.
	 */
	private static function render_list() {
		self::load_table();
		$table = new Kubo_Forms_Entries_Table();
		$table->prepare_items();
		Kubo_Forms_Admin_UI::stats();
		echo '<div class="kf-tarjeta kf-tarjeta--tabla">';
		$table->views();
		echo '<form method="get">';
		printf( '<input type="hidden" name="post_type" value="%1$s"><input type="hidden" name="page" value="%2$s">', esc_attr( Kubo_Forms_Forms::POST_TYPE ), esc_attr( self::SLUG ) );
		$args = Kubo_Forms_Entries_Table::current_args();
		if ( 'all' !== $args['view'] ) {
			printf( '<input type="hidden" name="view" value="%s">', esc_attr( $args['view'] ) );
		}
		$table->search_box( __( 'Search submissions', 'kubo-forms' ), 'kubo-forms-search' );
		$table->display();
		echo '</form></div>';
	}

	/**
	 * El detalle de un envío. Abrirlo lo marca como leído.
	 *
	 * @param int        $id     Envío.
	 * @param array|null $notice Aviso de una acción recién hecha: [ acción, cuántos ].
	 */
	public static function render_detail( $id, $notice = null ) {
		$entry = Kubo_Forms_Entries::get( $id );
		if ( ! $entry ) {
			Kubo_Forms_Admin_UI::title( __( 'Submissions', 'kubo-forms' ) );
			printf( '<div class="kf-tarjeta"><p>%s</p></div>', esc_html__( 'This submission does not exist or was deleted.', 'kubo-forms' ) );
			return;
		}
		if ( 'new' === $entry['status'] ) {
			Kubo_Forms_Entries::set_status( array( $id ), 'read' );
			$entry['status'] = 'read';
		}
		$form_title = get_the_title( (int) $entry['form_id'] );

		printf( '<p class="kf-volver"><a href="%1$s">&larr; %2$s</a></p>', esc_url( self::url() ), esc_html__( 'All submissions', 'kubo-forms' ) );
		/* translators: 1: submission id, 2: form title */
		Kubo_Forms_Admin_UI::title( sprintf( __( 'Submission #%1$d · %2$s', 'kubo-forms' ), $id, $form_title ) );
		if ( $notice ) {
			self::notice( $notice[0], $notice[1] );
		}
		printf(
			'<p class="kubo-forms-meta">%1$s · %2$s</p>',
			esc_html( self::local_date( $entry['created_at'] ) ),
			esc_html( 'spam' === $entry['status'] ? sprintf( /* translators: %s: why it was marked as spam */ __( 'Spam (%s)', 'kubo-forms' ), self::spam_reason_label( (string) $entry['spam_reason'] ) ) : Kubo_Forms_Export::status_label( $entry['status'] ) )
		);

		echo '<div class="kubo-forms-detail"><div class="kubo-forms-detail-main"><table class="widefat striped kubo-forms-values"><tbody>';
		$files = isset( $entry['meta']['files'] ) && is_array( $entry['meta']['files'] ) ? $entry['meta']['files'] : array();
		foreach ( $entry['fields'] as $field ) {
			$value = is_array( $field['value'] ) ? implode( ', ', $field['value'] ) : (string) $field['value'];
			if ( Kubo_Forms_Schema::is_checkbox( $field['type'] ) ) {
				$value = '1' === $value ? __( 'Yes', 'kubo-forms' ) : __( 'No', 'kubo-forms' );
			}
			$html = '' === $value ? '<span class="kubo-forms-empty">—</span>' : nl2br( esc_html( $value ) );
			if ( '' !== $value && 'email' === $field['type'] && is_email( $value ) ) {
				$html = sprintf( '<a href="%1$s">%2$s</a>', esc_url( 'mailto:' . $value ), esc_html( $value ) );
			} elseif ( '' !== $value && 'tel' === $field['type'] ) {
				$html = sprintf( '<a href="%1$s">%2$s</a>', esc_url( 'tel:' . preg_replace( '/[^0-9+]/', '', $value ) ), esc_html( $value ) );
			} elseif ( '' !== $value && 'file' === $field['type'] ) {
				$stored = isset( $files[ $field['name'] ] ) && is_array( $files[ $field['name'] ] ) ? $files[ $field['name'] ] : array();
				// El archivo se descarga, nunca se abre en el navegador (Kubo_Forms_Files::download()). Si ya no está
				// (un spam, o borrado), solo el nombre que dio el visitante.
				$html = '' !== Kubo_Forms_Files::path( $stored )
					? sprintf( '<a class="button button-small" href="%1$s">%2$s</a> <span class="kubo-forms-file-size">%3$s</span>', esc_url( Kubo_Forms_Files::download_url( $id, $field['name'] ) ), esc_html( $value ), esc_html( size_format( (int) $stored['size'] ) ) )
					: esc_html( $value ) . ' <span class="kubo-forms-file-size">' . esc_html__( '(not saved)', 'kubo-forms' ) . '</span>';
			}
			printf( '<tr><th scope="row">%1$s</th><td>%2$s</td></tr>', esc_html( '' !== $field['label'] ? $field['label'] : $field['name'] ), wp_kses( $html, Kubo_Forms_Admin_UI::inline_html() ) );
		}
		echo '</tbody></table></div><div class="kubo-forms-detail-side">';

		// Las acciones.
		if ( current_user_can( 'kubo_forms_manage_entries' ) ) {
			echo '<div class="kubo-forms-box"><h2>' . esc_html__( 'Actions', 'kubo-forms' ) . '</h2><p>';
			$do = 'spam' === $entry['status'] ? 'ham' : 'spam';
			printf( '<a class="button" href="%1$s">%2$s</a> ', esc_url( self::action_url( $do, $id ) ), 'ham' === $do ? esc_html__( 'Not spam', 'kubo-forms' ) : esc_html__( 'Mark as spam', 'kubo-forms' ) );
			printf( '<a class="button button-link-delete" href="%1$s">%2$s</a>', esc_url( self::action_url( 'delete', $id ) ), esc_html__( 'Delete permanently', 'kubo-forms' ) );
			echo '</p></div>';
		}

		// La nota del cuestionario (0.5.0).
		if ( isset( $entry['meta']['quiz']['items'] ) && is_array( $entry['meta']['quiz']['items'] ) ) {
			$form = get_post( (int) $entry['form_id'] );
			echo '<div class="kubo-forms-box"><h2>' . esc_html__( 'Grade', 'kubo-forms' ) . '</h2>';
			/* translators: 1: points scored, 2: total points */
			printf( '<p class="kubo-forms-grade"><strong>%s</strong></p>', esc_html( sprintf( __( '%1$s of %2$s points', 'kubo-forms' ), number_format_i18n( (int) $entry['meta']['quiz']['score'] ), number_format_i18n( (int) $entry['meta']['quiz']['total'] ) ) ) );
			$labels = array();
			foreach ( $form ? Kubo_Forms_Schema::fields( $form ) : array() as $field ) {
				$labels[ $field['name'] ] = wp_strip_all_tags( $field['label'] );
			}
			echo '<ul class="kubo-forms-grade-items">';
			foreach ( $entry['meta']['quiz']['items'] as $item ) {
				printf(
					'<li>%1$s %2$s <span class="kubo-forms-muted">%3$s/%4$s</span></li>',
					! empty( $item['correct'] ) ? '&#10003;' : '&#10007;',
					esc_html( isset( $item['name'], $labels[ $item['name'] ] ) && '' !== $labels[ $item['name'] ] ? $labels[ $item['name'] ] : ( isset( $item['name'] ) ? $item['name'] : '' ) ),
					esc_html( number_format_i18n( isset( $item['earned'] ) ? (int) $item['earned'] : 0 ) ),
					esc_html( number_format_i18n( isset( $item['points'] ) ? (int) $item['points'] : 0 ) )
				);
			}
			echo '</ul>';
			if ( isset( $entry['meta']['quiz_released']['at'] ) ) {
				/* translators: %s: date and time */
				printf( '<p class="kubo-forms-muted">%s</p>', esc_html( sprintf( __( 'Released on %s', 'kubo-forms' ), self::local_date( $entry['meta']['quiz_released']['at'] ) ) ) );
			} elseif ( $form && 'manual' === Kubo_Forms_Settings::options( $form )['quiz']['release'] && 'spam' !== $entry['status'] && current_user_can( 'kubo_forms_manage_entries' ) ) {
				printf( '<p><a class="button button-small" href="%1$s">%2$s</a></p>', esc_url( self::action_url( 'grade', $id ) ), esc_html__( 'Send the grade by email', 'kubo-forms' ) );
			}
			echo '</div>';
		}

		// La notificación y las conexiones.
		echo '<div class="kubo-forms-box"><h2>' . esc_html__( 'Notifications', 'kubo-forms' ) . '</h2>';
		$deliveries = Kubo_Forms_Entries::deliveries( $id );
		if ( ! $deliveries ) {
			echo '<p>' . esc_html( 'spam' === $entry['status'] ? __( 'Nothing is sent for spam.', 'kubo-forms' ) : __( 'Nothing was sent.', 'kubo-forms' ) ) . '</p>';
		}
		foreach ( $deliveries as $delivery ) {
			$channels = array(
				'email'     => __( 'Email', 'kubo-forms' ),
				'autoreply' => __( 'Auto-reply', 'kubo-forms' ),
				'copy'      => __( 'Copy for the respondent', 'kubo-forms' ),
				'grade'     => __( 'Grade for the respondent', 'kubo-forms' ),
				'kubo_mail' => 'Kubo Mail',
				'kubo_crm'  => 'Kubo CRM',
			);
			$channel  = isset( $channels[ $delivery['channel'] ] ) ? $channels[ $delivery['channel'] ] : $delivery['channel'];
			printf(
				'<p><strong>%1$s</strong> %2$s<br><span class="kubo-forms-muted">%3$s</span>%4$s</p>',
				esc_html( $channel ),
				wp_kses( self::delivery_badge( $delivery['status'] ), Kubo_Forms_Admin_UI::inline_html() ),
				esc_html( $delivery['target'] ),
				'' !== (string) $delivery['last_error'] ? '<br><span class="kubo-forms-muted">' . esc_html( $delivery['last_error'] ) . '</span>' : ''
			);
			// Kubo CRM: uno que no salió se puede volver a mandar.
			if ( 'kubo_crm' === $delivery['channel'] && in_array( $delivery['status'], array( 'failed', 'skipped' ), true ) && Kubo_Forms_Kubo_Crm::active() && current_user_can( 'kubo_forms_manage_entries' ) ) {
				printf( '<p><a class="button button-small" href="%1$s">%2$s</a></p>', esc_url( self::action_url( 'crm_retry', $id ) ), esc_html__( 'Send to Kubo CRM again', 'kubo-forms' ) );
			}
		}
		echo '</div>';

		// La prueba del consentimiento.
		if ( $entry['consent'] ) {
			echo '<div class="kubo-forms-box"><h2>' . esc_html__( 'Consent', 'kubo-forms' ) . '</h2>';
			foreach ( $entry['consent'] as $consent ) {
				printf(
					'<p>%3$s%1$s<br><span class="kubo-forms-muted">%2$s</span></p>',
					wp_kses( isset( $consent['text'] ) ? (string) $consent['text'] : '', array( 'a' => array( 'href' => true ), 'strong' => array(), 'em' => array() ) ),
					/* translators: %s: date and time */
					esc_html( sprintf( __( 'Accepted on %s', 'kubo-forms' ), isset( $consent['accepted_at'] ) ? self::local_date( $consent['accepted_at'] ) : '' ) ),
					isset( $consent['kind'] ) && 'newsletter' === $consent['kind'] ? '<strong>' . esc_html__( 'Newsletter', 'kubo-forms' ) . ':</strong> ' : ''
				);
			}
			echo '</div>';
		}

		if ( '' !== esc_url( (string) $entry['page_url'], array( 'http', 'https' ) ) ) {
			printf(
				'<div class="kubo-forms-box"><h2>%1$s</h2><p><a href="%2$s">%3$s</a></p></div>',
				esc_html__( 'Sent from', 'kubo-forms' ),
				esc_url( (string) $entry['page_url'], array( 'http', 'https' ) ),
				esc_html( (string) $entry['page_url'] )
			);
		}
		echo '</div></div>';
	}
}
