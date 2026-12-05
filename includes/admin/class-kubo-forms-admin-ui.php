<?php
/**
 * Lo común de las pantallas de Kubo Forms: la cabecera con sus pestañas y «Más de Kubo».
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Las pantallas del plugin con el aspecto de las de Kubo Mail (el mismo titular): todo bajo `.kf-app`, para no
 * tocar el resto del admin, con el cubo y «Kubo FORMS» arriba, pestañas, tarjetas blancas y títulos pequeños en
 * mayúsculas.
 *
 * **«Más de Kubo»** enseña los otros productos de Kubo **solo en las pantallas del plugin** (Inicio, Formularios, Envíos
 * y Ajustes), abajo y sin taparlas: la directriz 11 de wordpress.org no admite avisos de venta en el escritorio ni en
 * el resto del admin. Lo que el sitio ya usa (Kubo Mail conectado) sale como «Conectado», no como anuncio.
 */
final class Kubo_Forms_Admin_UI {

	/**
	 * Engancha la hoja de estilos y la cabecera de la lista de formularios (una pantalla de WordPress).
	 */
	public static function boot() {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'all_admin_notices', array( __CLASS__, 'forms_list_header' ), 1 );
		add_action( 'admin_footer', array( __CLASS__, 'forms_list_footer' ) );
	}

	/**
	 * Si la pantalla actual es una de Kubo Forms (Inicio, la lista de formularios, los envíos o los ajustes).
	 *
	 * @return string '' o 'home', 'forms', 'entries', 'settings'.
	 */
	public static function screen() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return '';
		}
		if ( false !== strpos( (string) $screen->id, Kubo_Forms_Home_Page::SLUG ) ) {
			return 'home';
		}
		if ( 'edit-' . Kubo_Forms_Forms::POST_TYPE === $screen->id ) {
			return 'forms';
		}
		if ( false !== strpos( (string) $screen->id, Kubo_Forms_Entries_Page::SLUG ) ) {
			return 'entries';
		}
		if ( false !== strpos( (string) $screen->id, Kubo_Forms_Admin::PAGE ) ) {
			return 'settings';
		}
		return '';
	}

	/**
	 * El icono del menú en todas las pantallas (`Kubo_Forms_Forms::menu_icon_css()`), y la hoja de estilos solo en
	 * las del plugin.
	 */
	public static function enqueue() {
		wp_register_style( 'kubo-forms-menu', false, array(), KUBO_FORMS_VERSION );
		wp_enqueue_style( 'kubo-forms-menu' );
		wp_add_inline_style( 'kubo-forms-menu', Kubo_Forms_Forms::menu_icon_css() );
		if ( '' !== self::screen() ) {
			wp_enqueue_style( 'kubo-forms-admin', plugins_url( 'assets/admin.css', KUBO_FORMS_FILE ), array(), KUBO_FORMS_VERSION );
		}
	}

	/**
	 * La cabecera: el cubo, «Kubo FORMS», el botón de crear y las pestañas.
	 *
	 * @param string $active 'home', 'forms', 'entries' o 'settings'.
	 */
	public static function header( $active ) {
		$tabs = array(
			'home'     => array( __( 'Home', 'kubo-forms' ), Kubo_Forms_Home_Page::url(), 'manage_options' ),
			'forms'   => array( __( 'Forms', 'kubo-forms' ), admin_url( 'edit.php?post_type=' . Kubo_Forms_Forms::POST_TYPE ), Kubo_Forms_Forms::MANAGE_CAP ),
			'entries' => array( __( 'Submissions', 'kubo-forms' ), Kubo_Forms_Entries_Page::url(), 'kubo_forms_view_entries' ),
			'settings' => array( __( 'Settings', 'kubo-forms' ), Kubo_Forms_Admin::settings_url(), 'manage_options' ),
		);
		$new = Kubo_Forms_Entries::view_counts()['new'];
		echo '<div class="kf-cabecera"><div class="kf-marca"><span class="kf-cubo" aria-hidden="true"></span><span class="kf-nombre">Kubo<span>FORMS</span></span>';
		printf( '<span class="kf-version">%s</span></div>', esc_html( KUBO_FORMS_VERSION ) );
		if ( current_user_can( Kubo_Forms_Forms::MANAGE_CAP ) ) {
			printf(
				'<a class="kf-boton kf-boton--primario" href="%1$s"><span aria-hidden="true">+</span> %2$s</a>',
				esc_url( admin_url( 'post-new.php?post_type=' . Kubo_Forms_Forms::POST_TYPE ) ),
				esc_html__( 'New form', 'kubo-forms' )
			);
		}
		echo '</div><nav class="kf-pestanas" aria-label="' . esc_attr__( 'Kubo Forms', 'kubo-forms' ) . '">';
		foreach ( $tabs as $key => $tab ) {
			if ( ! current_user_can( $tab[2] ) ) {
				continue;
			}
			$badge = 'entries' === $key && $new ? sprintf( ' <span class="kf-contador">%s</span>', esc_html( number_format_i18n( $new ) ) ) : '';
			printf(
				'<a href="%1$s"%2$s>%3$s%4$s</a>',
				esc_url( $tab[1] ),
				$active === $key ? ' class="is-active" aria-current="page"' : '',
				esc_html( $tab[0] ),
				wp_kses( $badge, self::inline_html() )
			);
		}
		echo '</nav>';
	}

	/**
	 * El título de la pantalla y su frase.
	 *
	 * @param string $title       Título.
	 * @param string $description Frase.
	 */
	public static function title( $title, $description = '' ) {
		printf( '<h1 class="kf-titulo">%s</h1>', esc_html( $title ) );
		if ( '' !== $description ) {
			printf( '<p class="kf-descripcion">%s</p>', esc_html( $description ) );
		}
		// Donde WordPress pone los avisos de otros plugins: debajo del título, no encima de la cabecera.
		echo '<hr class="wp-header-end">';
	}

	/**
	 * La lista de formularios es una pantalla de WordPress: la cabecera va encima, por el aviso de admin.
	 */
	public static function forms_list_header() {
		if ( 'forms' !== self::screen() ) {
			return;
		}
		echo '<div class="kf-app kf-app--lista">';
		self::header( 'forms' );
		echo '</div>';
	}

	/**
	 * Y «Más de Kubo», al final.
	 */
	public static function forms_list_footer() {
		if ( 'forms' !== self::screen() ) {
			return;
		}
		echo '<div class="kf-app kf-app--pie">';
		self::family();
		echo '</div>';
	}

	/**
	 * Las cifras de arriba de los envíos.
	 */
	public static function stats() {
		$stats = Kubo_Forms_Entries::stats();
		$items = array(
			array( __( 'New', 'kubo-forms' ), $stats['new'], __( 'Waiting to be read', 'kubo-forms' ) ),
			array( __( 'Last 30 days', 'kubo-forms' ), $stats['last_30'], __( 'Submissions received', 'kubo-forms' ) ),
			array( __( 'Spam stopped', 'kubo-forms' ), $stats['spam_30'], __( 'In the last 30 days', 'kubo-forms' ) ),
			array( __( 'Emails that failed', 'kubo-forms' ), $stats['failed_30'], __( 'Check the submission to see why', 'kubo-forms' ) ),
		);
		echo '<div class="kf-cifras">';
		foreach ( $items as $i => $item ) {
			printf(
				'<div class="kf-tarjeta kf-cifra%4$s"><p class="kf-etiqueta">%1$s</p><p class="kf-numero">%2$s</p><p class="kf-nota">%3$s</p></div>',
				esc_html( $item[0] ),
				esc_html( number_format_i18n( $item[1] ) ),
				esc_html( $item[2] ),
				3 === $i && $item[1] > 0 ? ' kf-cifra--aviso' : ''
			);
		}
		echo '</div>';
	}

	/**
	 * Los otros productos de Kubo.
	 *
	 * @return array<string, array> nombre, frase, url, si ya está en uso.
	 */
	public static function products() {
		return array(
			'crm'       => array(
				'name' => 'Kubo CRM',
				'text' => __( 'Every lead from your forms in one pipeline, with follow-ups and reminders, so none goes cold.', 'kubo-forms' ),
				'url'  => 'https://kubocrm.com/',
				// Si ya lo tiene conectado, mande o no los envíos (eso lo decide la casilla de Ajustes).
				'on'   => Kubo_Forms_Kubo_Crm::available(),
			),
			'mail'      => array(
				'name' => 'Kubo Mail',
				'text' => __( 'Newsletters for businesses. Your forms’ newsletter checkbox fills your list on its own, with double opt-in.', 'kubo-forms' ),
				'url'  => 'https://kubomail.app/',
				'on'   => Kubo_Forms_Kubo_Mail::available(),
			),
			'analytics' => array(
				'name' => 'Kubo Analytics',
				'text' => __( 'Cookieless analytics for WordPress: see which pages and campaigns bring the people who write to you.', 'kubo-forms' ),
				'url'  => 'https://kuboanalytics.com/',
				// Solo el plugin de Kubo Analytics, y como «instalado»: tener el plugin no dice que el sitio esté conectado.
				'on'   => self::kubo_analytics_installed(),
			),
		);
	}

	/**
	 * Si el plugin de Kubo Analytics está en el sitio. Es el mismo código que el de SimpleData, con las mismas
	 * constantes (`SIMPLEDATA_VERSION` es cierta con los dos), así que se distinguen por el nombre de su fichero
	 * principal: `kubo-analytics.php`.
	 *
	 * @param string|null $main_file El fichero principal (para las pruebas); por defecto, `SIMPLEDATA_PLUGIN_FILE`.
	 * @return bool
	 */
	public static function kubo_analytics_installed( $main_file = null ) {
		if ( null === $main_file ) {
			$main_file = defined( 'SIMPLEDATA_PLUGIN_FILE' ) ? (string) constant( 'SIMPLEDATA_PLUGIN_FILE' ) : '';
		}
		return '' !== $main_file && 'kubo-analytics.php' === wp_basename( $main_file );
	}

	/**
	 * «Más de Kubo».
	 */
	public static function family() {
		echo '<section class="kf-familia" aria-labelledby="kf-familia-titulo">';
		printf(
			'<div class="kf-familia-cabeza"><h2 id="kf-familia-titulo" class="kf-seccion">%1$s</h2><p>%2$s</p></div><div class="kf-familia-lista">',
			esc_html__( 'More from Kubo', 'kubo-forms' ),
			esc_html__( 'Kubo Forms works on its own. These are the other Kubo tools it connects to.', 'kubo-forms' )
		);
		foreach ( self::products() as $key => $product ) {
			$link = $product['on']
				? sprintf( '<span class="kf-estado kf-estado--ok">%s</span>', 'analytics' === $key ? esc_html__( 'Installed', 'kubo-forms' ) : esc_html__( 'Connected', 'kubo-forms' ) )
				: sprintf(
					'<a class="kf-enlace" href="%1$s" target="_blank" rel="noopener">%2$s <span class="screen-reader-text">%3$s</span><span aria-hidden="true">→</span></a>',
					esc_url( add_query_arg( array( 'utm_source' => 'kubo-forms', 'utm_medium' => 'plugin' ), $product['url'] ) ),
					/* translators: %s: product name */
					esc_html( sprintf( __( 'Discover %s', 'kubo-forms' ), $product['name'] ) ),
					esc_html__( '(opens in a new tab)', 'kubo-forms' )
				);
			printf(
				'<div class="kf-producto kf-producto--%1$s"><div class="kf-producto-nombre"><span class="kf-cubo kf-cubo--pequeno" aria-hidden="true"></span>%2$s</div><p>%3$s</p>%4$s</div>',
				esc_attr( $key ),
				esc_html( $product['name'] ),
				esc_html( $product['text'] ),
				wp_kses( $link, self::inline_html() )
			);
		}
		echo '</div></section>';
	}

	/**
	 * Lo que admite `wp_kses()` en los trozos de HTML que el admin monta antes de imprimirlos (un enlace, una etiqueta de
	 * estado, la burbuja de un número). Cada trozo ya sale escapado al montarlo; se vuelve a pasar por kses al imprimirlo
	 * para que todo lo que llega a la pantalla vaya escapado en el mismo sitio (revisión de wordpress.org, 0.10.1).
	 *
	 * @return array
	 */
	public static function inline_html() {
		$attrs = array(
			'class'       => true,
			'aria-hidden' => true,
		);
		return array(
			'a'      => $attrs + array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
			'span'   => $attrs,
			'br'     => array(),
			'strong' => array(),
		);
	}
}
