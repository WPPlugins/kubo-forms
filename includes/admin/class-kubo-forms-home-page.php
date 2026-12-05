<?php
/**
 * La página Inicio: el resumen de los formularios, la cuenta y qué incluye Pro.
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Kubo Forms → Inicio (0.9.0, decisión de la dueña del 29/11/2026), la primera entrada del menú.
 *
 * - **Solo lee lo que ya hay**: los formularios, la tabla de envíos y la cuenta guardada
 *   (`Kubo_Forms_Cuenta::get()`, con la caché que rellena Ajustes). Abrir Inicio no pregunta nada al servidor de Kubo
 *   (directriz 7, y `== External services ==` del readme no cambia); por eso dice de cuándo son las cifras de la cuenta.
 * - **Los últimos envíos no enseñan datos personales**: formulario, fecha y estado, con el enlace a su ficha en Envíos,
 *   que comprueba la capacidad como siempre. Sin `kubo_forms_view_entries`, la tarjeta no sale.
 * - **«Qué incluye Pro» solo informa** (directrices 5 y 11): Gratis frente a Pro con las cifras del servidor
 *   (`Kubo_Forms_Cuenta::planes()`), que en WordPress no hay límites y que Pro es de la nube y va con la cuenta, sin clave
 *   de licencia. Sin precios: el plugin no los enseña. Solo aquí, dentro de las pantallas del plugin, y nunca en el
 *   escritorio ni en el resto del admin. Con Pro, en su lugar, hasta cuándo y «Gestionar plan».
 */
final class Kubo_Forms_Home_Page {

	const SLUG = 'kubo-forms-home';

	/** Cuántos envíos enseña la lista. */
	const LATEST = 5;

	/**
	 * Engancha la página.
	 */
	public static function boot() {
		// Después de Envíos (prioridad 9, posición 1): con la posición 0, Inicio queda la primera de todas.
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 11 );
		add_filter( 'parent_file', array( __CLASS__, 'parent_file' ) );
		add_filter( 'submenu_file', array( __CLASS__, 'submenu_file' ) );
	}

	/**
	 * «Kubo Forms» abierto en el menú también cuando Inicio se abre por `admin.php?page=…`, que es adonde lleva el
	 * elemento de primer nivel (WordPress solo lo sabe solo con `edit.php?post_type=…&page=…`).
	 *
	 * @param string $parent_file El elemento de primer nivel que WordPress cree abierto.
	 * @return string
	 */
	public static function parent_file( $parent_file ) {
		return 'home' === Kubo_Forms_Admin_UI::screen() ? 'edit.php?post_type=' . Kubo_Forms_Forms::POST_TYPE : $parent_file;
	}

	/**
	 * …e Inicio marcado en su submenú.
	 *
	 * @param string|null $submenu_file La entrada del submenú que WordPress cree abierta.
	 * @return string|null
	 */
	public static function submenu_file( $submenu_file ) {
		return 'home' === Kubo_Forms_Admin_UI::screen() ? self::SLUG : $submenu_file;
	}

	/**
	 * Kubo Forms → Inicio, la primera del submenú. El elemento de primer nivel («Kubo Forms») lleva al primero de su
	 * submenú, así que también abre Inicio.
	 */
	public static function menu() {
		add_submenu_page(
			'edit.php?post_type=' . Kubo_Forms_Forms::POST_TYPE,
			__( 'Kubo Forms home', 'kubo-forms' ),
			__( 'Home', 'kubo-forms' ),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render' ),
			0
		);
	}

	/**
	 * La URL de la página.
	 *
	 * @return string
	 */
	public static function url() {
		return admin_url( 'edit.php?post_type=' . Kubo_Forms_Forms::POST_TYPE . '&page=' . self::SLUG );
	}

	/**
	 * La página.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$cuenta = Kubo_Forms_Cuenta::get();
		echo '<div class="wrap kf-app kf-inicio">';
		Kubo_Forms_Admin_UI::header( 'home' );
		Kubo_Forms_Admin_UI::title( __( 'Home', 'kubo-forms' ), __( 'Your forms at a glance: what has come in, your Kubo Forms account and what Pro adds in the cloud.', 'kubo-forms' ) );
		self::figures();
		echo '<div class="kf-inicio-rejilla">';
		if ( current_user_can( 'kubo_forms_view_entries' ) ) {
			self::latest();
		}
		self::account( $cuenta );
		echo '</div>';
		self::pro( $cuenta );
		Kubo_Forms_Admin_UI::family();
		echo '</div>';
	}

	/**
	 * Las cifras de arriba: formularios publicados (y borradores), envíos de 30 días sin el spam y los que esperan.
	 */
	private static function figures() {
		$posts     = wp_count_posts( Kubo_Forms_Forms::POST_TYPE );
		$published = isset( $posts->publish ) ? (int) $posts->publish : 0;
		$drafts    = isset( $posts->draft ) ? (int) $posts->draft : 0;
		$stats     = Kubo_Forms_Entries::stats();
		$items     = array(
			array(
				__( 'Published forms', 'kubo-forms' ),
				$published,
				/* translators: %s: number of draft forms */
				sprintf( _n( '%s draft', '%s drafts', $drafts, 'kubo-forms' ), number_format_i18n( $drafts ) ),
			),
			array( __( 'Last 30 days', 'kubo-forms' ), $stats['last_30'], __( 'Submissions received, without spam', 'kubo-forms' ) ),
			array( __( 'New', 'kubo-forms' ), $stats['new'], __( 'Waiting to be read', 'kubo-forms' ) ),
		);
		echo '<div class="kf-cifras kf-cifras--tres">';
		foreach ( $items as $item ) {
			printf(
				'<div class="kf-tarjeta kf-cifra"><p class="kf-etiqueta">%1$s</p><p class="kf-numero">%2$s</p><p class="kf-nota">%3$s</p></div>',
				esc_html( $item[0] ),
				esc_html( number_format_i18n( $item[1] ) ),
				esc_html( $item[2] )
			);
		}
		echo '</div>';
	}

	/**
	 * Los últimos envíos (sin el spam): formulario, fecha y estado, cada uno con el enlace a su ficha. Nada de lo que
	 * escribió quien lo mandó.
	 */
	private static function latest() {
		$rows = Kubo_Forms_Entries::query(
			array(
				'view'     => 'all',
				'per_page' => self::LATEST,
			)
		)['rows'];
		echo '<section class="kf-tarjeta kf-ultimos" aria-labelledby="kf-ultimos-titulo">';
		printf( '<h2 id="kf-ultimos-titulo" class="kf-seccion">%s</h2>', esc_html__( 'Latest submissions', 'kubo-forms' ) );
		if ( ! $rows ) {
			printf( '<p class="kf-vacio">%s</p>', esc_html__( 'No submissions yet. Put a form on any page with the “Kubo Form” block or its shortcode, and what people send will show up here.', 'kubo-forms' ) );
			echo '</section>';
			return;
		}
		printf(
			'<table class="kf-tabla"><thead><tr><th scope="col">%1$s</th><th scope="col">%2$s</th><th scope="col">%3$s</th></tr></thead><tbody>',
			esc_html__( 'Form', 'kubo-forms' ),
			esc_html__( 'Date', 'kubo-forms' ),
			esc_html__( 'Status', 'kubo-forms' )
		);
		$titles = array();
		foreach ( $rows as $row ) {
			$form_id = (int) $row['form_id'];
			if ( ! isset( $titles[ $form_id ] ) ) {
				$titles[ $form_id ] = get_the_title( $form_id );
			}
			$title = '' !== $titles[ $form_id ] ? $titles[ $form_id ] : '#' . $form_id;
			$new   = 'new' === $row['status'];
			printf(
				'<tr><td><a href="%1$s">%2$s<span class="screen-reader-text"> %3$s</span></a></td><td>%4$s</td><td><span class="kf-estado kf-estado--%5$s">%6$s</span></td></tr>',
				esc_url( Kubo_Forms_Entries_Page::url( array( 'entry' => (int) $row['id'] ) ) ),
				esc_html( $title ),
				/* translators: %d: submission id (accessibility text) */
				esc_html( sprintf( __( '(submission #%d)', 'kubo-forms' ), (int) $row['id'] ) ),
				esc_html( Kubo_Forms_Entries_Page::local_date( $row['created_at'] ) ),
				$new ? 'nuevo' : 'neutro',
				$new ? esc_html__( 'New', 'kubo-forms' ) : esc_html__( 'Read', 'kubo-forms' )
			);
		}
		echo '</tbody></table>';
		printf( '<p class="kf-pie-tarjeta"><a class="kf-enlace" href="%1$s">%2$s <span aria-hidden="true">→</span></a></p>', esc_url( Kubo_Forms_Entries_Page::url() ), esc_html__( 'See all submissions', 'kubo-forms' ) );
		echo '</section>';
	}

	/**
	 * La cuenta de Kubo Forms: su estado y, conectada, el uso del mes (avisos por el relé y, si el servidor mandó el
	 * plan, la nube). Lo guardado, sin preguntar al servidor; sin conectar, un botón a Ajustes.
	 *
	 * @param array $cuenta Kubo_Forms_Cuenta::get().
	 */
	private static function account( array $cuenta ) {
		$ajustes = Kubo_Forms_Admin::settings_url() . '#kubo-forms-cuenta';
		echo '<section class="kf-tarjeta kf-inicio-cuenta" aria-labelledby="kf-inicio-cuenta-titulo">';
		printf( '<h2 id="kf-inicio-cuenta-titulo" class="kf-seccion">%s</h2>', esc_html__( 'Kubo Forms account', 'kubo-forms' ) );

		if ( '' === $cuenta['estado'] ) {
			printf(
				'<p><span class="kf-estado kf-estado--neutro">%1$s</span></p><p>%2$s</p><p>%3$s</p>',
				esc_html__( 'Not connected', 'kubo-forms' ),
				esc_html__( 'A free Kubo Forms account sends your form notifications through Kubo’s mail server, more reliable than the one many hosts provide, and gives you forms with a link in the Kubo Forms cloud.', 'kubo-forms' ),
				esc_html__( 'Optional: everything in WordPress works the same without it.', 'kubo-forms' )
			);
			self::settings_button( $ajustes, __( 'Connect in Settings', 'kubo-forms' ), true );
			echo '</section>';
			return;
		}

		if ( 'pendiente' === $cuenta['estado'] ) {
			printf(
				'<p><span class="kf-estado kf-estado--aviso">%1$s</span></p><p>%2$s</p>',
				esc_html__( 'Waiting for confirmation', 'kubo-forms' ),
				esc_html(
					'' !== $cuenta['email']
						/* translators: %s: masked email address, such as a••@example.com */
						? sprintf( __( 'We have sent a link to %s. Click it, then open Settings to finish connecting the site.', 'kubo-forms' ), $cuenta['email'] )
						: __( 'We have sent you a link by email. Click it, then open Settings to finish connecting the site.', 'kubo-forms' )
				)
			);
			self::settings_button( $ajustes, __( 'Go to Settings', 'kubo-forms' ), true );
			echo '</section>';
			return;
		}

		if ( $cuenta['suspendida'] ) {
			printf( '<p><span class="kf-estado kf-estado--error">%s</span></p>', esc_html__( 'Suspended', 'kubo-forms' ) );
			echo '<p>' . wp_kses(
				sprintf(
					/* translators: %s: the Kubo Forms app, such as app.kuboforms.com */
					__( 'Your Kubo Forms account is suspended. Your forms’ notifications go out through WordPress in the meantime. Sign in at %s to see why.', 'kubo-forms' ),
					sprintf( '<a href="%1$s" target="_blank" rel="noopener">%2$s</a>', esc_url( $cuenta['app'] ), esc_html( Kubo_Forms_Cuenta::app_host() ) )
				),
				array(
					'a' => array(
						'href'   => true,
						'target' => true,
						'rel'    => true,
					),
				)
			) . '</p>';
			self::settings_button( $ajustes, __( 'Go to Settings', 'kubo-forms' ), true );
			echo '</section>';
			return;
		}

		printf(
			'<p class="kf-inicio-email"><span class="kf-estado kf-estado--ok">%1$s</span> %2$s</p>',
			esc_html__( 'Connected', 'kubo-forms' ),
			esc_html( $cuenta['email'] )
		);
		$cache = $cuenta['cache'];
		if ( $cache['cuota'] || ( is_array( $cache['plan'] ) && $cache['plan']['nube'] ) ) {
			printf( '<h3 class="kf-campo-etiqueta">%s</h3>', esc_html__( 'This month', 'kubo-forms' ) );
		}
		if ( $cache['cuota'] ) {
			Kubo_Forms_Admin::cuota( $cache['cuota'], $cache['plan'] );
		}
		if ( is_array( $cache['plan'] ) && $cache['plan']['nube'] ) {
			$f = $cache['plan']['nube']['formularios'];
			$r = $cache['plan']['nube']['respuestas'];
			printf(
				'<p>%1$s<br>%2$s</p>',
				esc_html(
					sprintf(
						/* translators: 1: forms in the cloud; 2: forms included in the plan */
						__( 'Cloud forms: %1$s of %2$s', 'kubo-forms' ),
						number_format_i18n( $f['usados'] ),
						number_format_i18n( $f['limite'] )
					)
				),
				esc_html(
					sprintf(
						/* translators: 1: responses to cloud forms this month; 2: responses included each month */
						__( 'Cloud responses this month: %1$s of %2$s', 'kubo-forms' ),
						number_format_i18n( $r['usados'] ),
						number_format_i18n( $r['limite'] )
					)
				)
			);
		}
		if ( $cache['at'] > 0 ) {
			printf(
				'<p class="description">%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: how long ago, such as "5 mins" */
						__( 'Figures from %s ago. Opening Settings updates them.', 'kubo-forms' ),
						human_time_diff( $cache['at'] )
					)
				)
			);
		}
		self::settings_button( $ajustes, __( 'Account settings', 'kubo-forms' ), false );
		echo '</section>';
	}

	/**
	 * Un botón a la tarjeta de la cuenta en Ajustes.
	 *
	 * @param string $url     Dirección.
	 * @param string $label   Texto.
	 * @param bool   $primary Si es el botón principal.
	 */
	private static function settings_button( $url, $label, $primary ) {
		printf(
			'<p class="kf-pie-tarjeta"><a class="kf-boton%1$s" href="%2$s">%3$s</a></p>',
			$primary ? ' kf-boton--primario' : '',
			esc_url( $url ),
			esc_html( $label )
		);
	}

	/**
	 * «Qué incluye Pro»: Gratis frente a Pro, siempre (también sin cuenta), salvo con Pro, que enseña hasta cuándo.
	 *
	 * @param array $cuenta Kubo_Forms_Cuenta::get().
	 */
	private static function pro( array $cuenta ) {
		$plan      = 'conectado' === $cuenta['estado'] && is_array( $cuenta['cache']['plan'] ) ? $cuenta['cache']['plan'] : null;
		$gestionar = $plan ? $plan['gestionar'] : Kubo_Forms_Cuenta::APP . '/configuracion/plan';
		$nueva     = sprintf( '<span class="screen-reader-text"> %s</span>', esc_html__( '(opens in a new tab)', 'kubo-forms' ) );

		if ( $plan && 'pro' === $plan['nombre'] ) {
			echo '<section class="kf-tarjeta kf-pro kf-pro--activo" aria-labelledby="kf-pro-titulo">';
			printf( '<h2 id="kf-pro-titulo" class="kf-seccion">%s</h2>', esc_html__( 'Kubo Forms Pro', 'kubo-forms' ) );
			printf(
				'<p class="kf-pro-tienes"><span class="kf-estado kf-estado--ok">%1$s</span> %2$s</p>',
				esc_html(
					$plan['hasta']
						/* translators: %s: date until which the Pro plan is paid */
						? sprintf( __( 'You have Pro until %s', 'kubo-forms' ), wp_date( get_option( 'date_format' ), $plan['hasta'] ) )
						: __( 'You have Pro', 'kubo-forms' )
				),
				esc_html( Kubo_Forms_Admin::renovacion( $plan ) )
			);
			printf( '<p>%s</p>', esc_html__( 'Pro is for the Kubo Forms cloud: more forms and responses, more notifications through Kubo’s mail server, no “Created with Kubo Forms” footer and quizzes in cloud forms. In WordPress, Kubo Forms has no limits, with or without Pro.', 'kubo-forms' ) );
			printf(
				'<p class="kf-pie-tarjeta"><a class="kf-boton" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s%3$s</a></p>',
				esc_url( $gestionar ),
				esc_html__( 'Manage plan', 'kubo-forms' ),
				wp_kses( $nueva, Kubo_Forms_Admin_UI::inline_html() )
			);
			echo '</section>';
			return;
		}

		$planes = Kubo_Forms_Cuenta::planes();
		$g      = $planes['gratis'];
		$p      = $planes['pro'];
		echo '<section class="kf-tarjeta kf-pro" aria-labelledby="kf-pro-titulo">';
		echo '<div class="kf-pro-cabeza">';
		printf( '<h2 id="kf-pro-titulo" class="kf-seccion">%s</h2>', esc_html__( 'What Pro includes', 'kubo-forms' ) );
		if ( $plan ) {
			printf( '<span class="kf-estado kf-estado--neutro">%s</span>', esc_html__( 'Your plan: Free', 'kubo-forms' ) );
		}
		echo '</div>';
		printf(
			'<p class="kf-pro-entrada"><strong>%1$s</strong> %2$s</p>',
			esc_html__( 'In WordPress, Kubo Forms has no limits.', 'kubo-forms' ),
			esc_html__( 'Every feature, form and submission on your site is free, with or without an account. Pro is a plan of your Kubo Forms account for what runs in the Kubo Forms cloud.', 'kubo-forms' )
		);
		printf(
			'<div class="kf-comparativa-marco"><table class="kf-comparativa"><caption class="screen-reader-text">%1$s</caption><thead><tr><td></td><th scope="col">%2$s</th><th scope="col" class="kf-comparativa-pro">%3$s</th></tr></thead><tbody>',
			esc_html__( 'Free and Pro, side by side', 'kubo-forms' ),
			esc_html__( 'Free', 'kubo-forms' ),
			esc_html__( 'Pro', 'kubo-forms' )
		);
		$rows = array(
			array( __( 'Forms and submissions in WordPress', 'kubo-forms' ), '', __( 'No limits', 'kubo-forms' ), __( 'No limits', 'kubo-forms' ) ),
			array( __( 'Forms in the Kubo Forms cloud', 'kubo-forms' ), '', number_format_i18n( $g['formularios'] ), number_format_i18n( $p['formularios'] ) ),
			array( __( 'Cloud responses a month', 'kubo-forms' ), '', number_format_i18n( $g['respuestas'] ), number_format_i18n( $p['respuestas'] ) ),
			array( __( 'Notifications a month through Kubo’s mail server', 'kubo-forms' ), __( 'When they run out, they go out through WordPress: none are lost.', 'kubo-forms' ), number_format_i18n( $g['avisos'] ), number_format_i18n( $p['avisos'] ) ),
			array( __( 'Cloud pages without the “Created with Kubo Forms” footer', 'kubo-forms' ), '', ! $g['pie'], ! $p['pie'] ),
			array( __( 'Quiz mode in cloud forms', 'kubo-forms' ), __( 'In WordPress, quizzes are free.', 'kubo-forms' ), $g['cuestionario'], $p['cuestionario'] ),
		);
		foreach ( $rows as $row ) {
			printf(
				'<tr><th scope="row">%1$s%2$s</th><td>%3$s</td><td class="kf-comparativa-pro">%4$s</td></tr>',
				esc_html( $row[0] ),
				'' !== $row[1] ? '<span class="kf-nota">' . esc_html( $row[1] ) . '</span>' : '',
				wp_kses( self::cell( $row[2] ), Kubo_Forms_Admin_UI::inline_html() ),
				wp_kses( self::cell( $row[3] ), Kubo_Forms_Admin_UI::inline_html() )
			);
		}
		echo '</tbody></table></div>';
		printf( '<p class="description kf-pro-nota">%s</p>', esc_html__( 'Pro goes with your Kubo Forms account, not with this site: there is no license key to paste and nothing to install. Use the same email here and in the Kubo Forms app.', 'kubo-forms' ) );
		printf(
			'<p class="kf-pie-tarjeta"><a class="kf-boton kf-boton--primario" href="%1$s" target="_blank" rel="noopener noreferrer">%2$s%3$s</a></p>',
			esc_url( $gestionar ),
			esc_html__( 'Upgrade to Pro', 'kubo-forms' ),
			wp_kses( $nueva, Kubo_Forms_Admin_UI::inline_html() )
		);
		echo '</section>';
	}

	/**
	 * Una celda de la comparativa: una cifra o un texto, o sí y no con un signo y su texto para lectores de pantalla.
	 *
	 * @param string|bool $value Lo que dice.
	 * @return string HTML escapado.
	 */
	private static function cell( $value ) {
		if ( true === $value ) {
			return sprintf( '<span class="kf-si" aria-hidden="true">✓</span><span class="screen-reader-text">%s</span>', esc_html__( 'Included', 'kubo-forms' ) );
		}
		if ( false === $value ) {
			return sprintf( '<span class="kf-no" aria-hidden="true">—</span><span class="screen-reader-text">%s</span>', esc_html__( 'Not included', 'kubo-forms' ) );
		}
		return esc_html( (string) $value );
	}
}
