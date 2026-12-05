<?php
/**
 * Los formularios: un tipo de contenido propio.
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Cada formulario es un post `kubo_form`, editado con el editor de bloques.
 *
 * Así un formulario se reutiliza en varias páginas (bloque «Kubo Form» o `[kubo_form id="…"]`), cada envío
 * apunta a su formulario por id y sus campos se pueden leer en el servidor al validar: **la configuración de
 * un campo nunca se toma de lo que manda el navegador**. No es público (no tiene URL propia) y solo lo editan
 * quienes administran el sitio (`MANAGE_CAP`).
 */
final class Kubo_Forms_Forms {

	const POST_TYPE = 'kubo_form';

	/**
	 * Registra el tipo de contenido.
	 */
	public static function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'          => array(
					'name'          => __( 'Forms', 'kubo-forms' ),
					'singular_name' => __( 'Form', 'kubo-forms' ),
					'menu_name'     => __( 'Kubo Forms', 'kubo-forms' ),
					'all_items'     => __( 'Forms', 'kubo-forms' ),
					'add_new_item'  => __( 'Add new form', 'kubo-forms' ),
					'edit_item'     => __( 'Edit form', 'kubo-forms' ),
					'new_item'      => __( 'New form', 'kubo-forms' ),
					'search_items'  => __( 'Search forms', 'kubo-forms' ),
					'not_found'     => __( 'No forms yet.', 'kubo-forms' ),
				),
				'public'          => false,
				'show_ui'         => true,
				'show_in_menu'    => true,
				'show_in_rest'    => true,
				'menu_position'   => 26,
				'menu_icon'       => self::menu_icon(),
				// custom-fields: sin él, WordPress no da el meta por la REST y el panel de ajustes del editor sale vacío.
				'supports'        => array( 'title', 'editor', 'revisions', 'custom-fields' ),
				/*
				 * Un formulario decide adónde van los correos, la redirección y las conexiones: solo lo toca quien
				 * administra el sitio (ROADMAP, «Lo que manda»). Con el `capability_type` de las páginas, un editor
				 * podía cambiar los destinatarios. Leerlo sigue siendo `read` (el selector del bloque lista los
				 * publicados para cualquiera que edite una página).
				 */
				'capability_type' => 'page',
				'capabilities'    => self::capabilities(),
				'map_meta_cap'    => true,
				'rewrite'         => false,
				'query_var'       => false,
				// La plantilla de un formulario nuevo no se monta aquí, en cada `init`: solo la lee el editor de
				// bloques, y la pone `editor_template()` al abrirlo.
			)
		);
	}

	/**
	 * Al abrir el editor de entradas (`load-post.php` y `load-post-new.php`): la plantilla con la que empieza un
	 * formulario nuevo, lo de casi siempre: nombre, email, mensaje y la aceptación. Montarla son siete plantillas
	 * traducidas; antes se hacía en cada carga de cualquier página del sitio.
	 */
	public static function editor_template() {
		$type = get_post_type_object( self::POST_TYPE );
		if ( $type && ! $type->template ) {
			$type->template = self::template();
		}
	}

	/**
	 * Lo que da la REST de un formulario a quien no lo puede editar: su id y su título, lo que necesita el selector
	 * del bloque. Con `show_in_rest`, `GET /wp/v2/kubo_form/<id>` respondía a cualquiera, sin sesión, con el meta
	 * (a quién se avisa, la URL de la redirección, la autorrespuesta, si va a Kubo CRM) y el formulario pintado.
	 *
	 * @param WP_REST_Response $response Respuesta.
	 * @param WP_Post          $post     Formulario.
	 * @return WP_REST_Response
	 */
	public static function rest_prepare( $response, $post ) {
		if ( ! $response instanceof WP_REST_Response || ! $post instanceof WP_Post || current_user_can( 'edit_post', $post->ID ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( is_array( $data ) ) {
			unset( $data['meta'], $data['content'], $data['excerpt'] );
			$response->set_data( $data );
		}
		return $response;
	}

	/** La capacidad que hace falta para crear, editar o borrar formularios. */
	const MANAGE_CAP = 'manage_options';

	/**
	 * Las capacidades del tipo de contenido: todas las de escribir, a `MANAGE_CAP`.
	 *
	 * @return array
	 */
	public static function capabilities() {
		$caps = array();
		foreach ( array( 'edit_posts', 'edit_others_posts', 'edit_private_posts', 'edit_published_posts', 'publish_posts', 'read_private_posts', 'delete_posts', 'delete_private_posts', 'delete_published_posts', 'delete_others_posts', 'create_posts' ) as $cap ) {
			$caps[ $cap ] = self::MANAGE_CAP;
		}
		return $caps;
	}

	/**
	 * Los bloques con los que empieza un formulario nuevo.
	 *
	 * @return array
	 */
	private static function template() {
		// La plantilla de contacto: el selector del editor ofrece las demás (Kubo_Forms_Templates).
		return Kubo_Forms_Templates::blocks( 'contact' );
	}

	/**
	 * El icono del menú: una clase de dashicon que no existe (`dashicons-kubo-forms`), no un SVG.
	 *
	 * Con un SVG en base64, WordPress lo pinta como fondo con su color y `svg-painter.js` lo tiñe **cuando ya ha
	 * cargado la página**: siempre hay un salto, de negro a blanco o de gris a blanco. Los dashicons no lo tienen
	 * porque los pinta el CSS desde el primer momento. Con la clase, WordPress pone `dashicons-before` y el color de
	 * los iconos del menú en el `::before` (normal, al pasar el ratón, la pantalla activa, cada esquema de color), y
	 * `menu_icon_css()` dibuja el cubo con una máscara rellena de `currentColor`.
	 *
	 * @return string
	 */
	public static function menu_icon() {
		return 'dashicons-kubo-forms';
	}

	/**
	 * El CSS del icono del menú, para todas las pantallas del admin (el menú está en todas). El SVG solo da la forma:
	 * de una máscara solo cuenta el canal alfa.
	 *
	 * @return string
	 */
	public static function menu_icon_css() {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 263 265"><path fill-rule="evenodd" d="M0 93.7A9 9 0 0 1 13.4 85.8L114.9 142.2A9 9 0 0 1 119.5 150.1L119.5 256A9 9 0 0 1 106.5 264.1L5 213.3A9 9 0 0 1 0 205.3ZM249.6 85.8A9 9 0 0 1 263 93.7L263 205.3A9 9 0 0 1 258 213.3L156.5 264.1A9 9 0 0 1 143.5 256L143.5 150.1A9 9 0 0 1 148.1 142.2ZM127.5 0.9A9 9 0 0 1 135.5 0.9L234.7 50.5A9 9 0 0 1 235.1 66.4L135.9 121.6A9 9 0 0 1 127.1 121.6L27.9 66.4A9 9 0 0 1 28.3 50.5Z"/></svg>';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- data URI de la máscara del icono.
		$url = 'url("data:image/svg+xml;base64,' . base64_encode( $svg ) . '")';
		return '#adminmenu .dashicons-kubo-forms::before{content:"";background-color:currentColor;-webkit-mask:' . $url . ' center/18px 18px no-repeat;mask:' . $url . ' center/18px 18px no-repeat}';
	}

	/**
	 * Un formulario publicado por su id, o null.
	 *
	 * @param int $id Id del formulario.
	 * @return WP_Post|null
	 */
	public static function get( $id ) {
		$post = get_post( absint( $id ) );
		if ( ! $post || self::POST_TYPE !== $post->post_type || 'publish' !== $post->post_status ) {
			return null;
		}
		return $post;
	}
}
