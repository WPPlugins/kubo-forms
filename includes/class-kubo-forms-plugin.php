<?php
/**
 * Arranque del plugin.
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Engancha todo lo demás. Un único objeto, para que la Pro o cualquier extensión futura lo encuentre con
 * `Kubo_Forms_Plugin::instance()` y se enganche por las acciones `kubo_forms_*`, nunca con ramas dentro de
 * este plugin (ver «Lo que manda» en ROADMAP.md: nada de código bloqueado).
 */
final class Kubo_Forms_Plugin {

	/**
	 * La instancia.
	 *
	 * @var Kubo_Forms_Plugin|null
	 */
	private static $instance = null;

	/**
	 * La instancia única.
	 *
	 * @return Kubo_Forms_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Registra los ganchos.
	 */
	public function boot() {
		add_action( 'plugins_loaded', array( 'Kubo_Forms_Install', 'maybe_upgrade' ) );
		Kubo_Forms_Endpoints::boot();
		Kubo_Forms_Retention::boot();
		Kubo_Forms_Templates::boot();
		Kubo_Forms_Privacy::boot();
		Kubo_Forms_Kubo_Mail::boot();
		Kubo_Forms_Files::boot();
		Kubo_Forms_Kubo_Crm::boot();
		add_action( 'init', array( 'Kubo_Forms_Settings', 'register_meta' ) );
		if ( is_admin() ) {
			Kubo_Forms_Admin::boot();
			Kubo_Forms_Entries_Page::boot();
			Kubo_Forms_Home_Page::boot();
			Kubo_Forms_Admin_UI::boot();
		}
		add_action( 'init', array( 'Kubo_Forms_Forms', 'register_post_type' ) );
		add_action( 'load-post.php', array( 'Kubo_Forms_Forms', 'editor_template' ) );
		add_action( 'load-post-new.php', array( 'Kubo_Forms_Forms', 'editor_template' ) );
		add_filter( 'rest_prepare_' . Kubo_Forms_Forms::POST_TYPE, array( 'Kubo_Forms_Forms', 'rest_prepare' ), 10, 2 );
		add_action( 'init', array( $this, 'register_blocks' ) );
		add_action( 'init', array( $this, 'register_shortcode' ) );
		add_filter( 'no_texturize_tags', array( 'Kubo_Forms_Render', 'no_texturize' ) );
		add_filter( 'block_categories_all', array( $this, 'block_category' ) );
		add_filter( 'allowed_block_types_all', array( $this, 'allowed_blocks' ), 10, 2 );
		add_action( 'current_screen', array( __CLASS__, 'hide_fields_outside_forms' ) );
		add_action( 'save_post_' . Kubo_Forms_Forms::POST_TYPE, array( 'Kubo_Forms_Schema', 'forget' ) );

		// En `plugins_loaded` y no al incluir el fichero: entonces aún no habían cargado los plugins de después ni
		// el tema, y nadie llegaba a tiempo de escucharlo.
		add_action(
			'plugins_loaded',
			function () {
				/**
				 * Cuando Kubo Forms ha registrado sus ganchos. Punto de entrada para extensiones.
				 *
				 * @param Kubo_Forms_Plugin $plugin La instancia.
				 */
				do_action( 'kubo_forms_loaded', $this );
			},
			20
		);
	}

	/**
	 * Registra los bloques compilados en build/ (los fuentes están en src/).
	 */
	public function register_blocks() {
		// Los scripts del editor dependen de `react-jsx-runtime`, que WordPress trae desde la 6.6. En la 6.5 (el mínimo)
		// no existe y WordPress no cargaría ningún script que dependa de él: se registra el del plugin, solo entonces.
		if ( ! wp_script_is( 'react-jsx-runtime', 'registered' ) ) {
			wp_register_script( 'react-jsx-runtime', plugins_url( 'assets/react-jsx-runtime.js', KUBO_FORMS_FILE ), array( 'react' ), KUBO_FORMS_VERSION, true );
		}
		wp_register_style( 'kubo-forms', plugins_url( 'assets/kubo-forms.css', KUBO_FORMS_FILE ), array(), KUBO_FORMS_VERSION );
		// El envío sin recargar. Sin dependencias (ni jQuery), diferido y solo en las páginas con un formulario
		// (Kubo_Forms_Render::form() lo pone en la cola): sin él, el formulario se envía igual, recargando.
		wp_register_script(
			'kubo-forms',
			plugins_url( 'assets/kubo-forms.js', KUBO_FORMS_FILE ),
			array(),
			KUBO_FORMS_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		// Los pasos de un formulario por secciones (0.3.0): Atrás, Siguiente y la barra. Aparte del de arriba y solo en
		// los formularios que lo necesitan, para que uno de una página no cargue nada más que antes.
		wp_register_script(
			'kubo-forms-steps',
			plugins_url( 'assets/kubo-forms-steps.js', KUBO_FORMS_FILE ),
			array(),
			KUBO_FORMS_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		// Las traducciones (también las de los scripts de cada bloque, por el `textdomain` de su block.json) las carga
		// WordPress del paquete de idioma de translate.wordpress.org: el plugin no lleva ninguna (0.10.1).
		foreach ( self::block_order() as $block ) {
			register_block_type( KUBO_FORMS_DIR . 'build/blocks/' . $block, self::block_args( $block ) );
		}
	}

	/**
	 * El orden en que se registran los bloques, que es el orden en que salen en el insertador: el editor los pinta en
	 * el orden en que los registra su JavaScript, y WordPress pone los scripts en el de su registro en PHP. Con Kubo
	 * Mail conectado y el paso de las altas encendido en Ajustes, la casilla de newsletter va la primera del grupo «Kubo
	 * Forms»: es lo que llena su lista.
	 *
	 * @return string[]
	 */
	public static function block_order() {
		$order = array( 'form', 'input', 'textarea', 'choice', 'consent', 'newsletter', 'privacy-info', 'file', 'section' );
		if ( Kubo_Forms_Kubo_Mail::active() ) {
			$order = array_merge( array( 'newsletter' ), array_values( array_diff( $order, array( 'newsletter' ) ) ) );
		}
		return $order;
	}

	/**
	 * Lo que cambia del `block.json` de un bloque al registrarlo: con Kubo Mail conectado y el paso encendido, la
	 * descripción de la casilla de newsletter dice adónde va quien la marca. Va aquí y no en JavaScript porque el editor toma la
	 * descripción del registro de PHP (`get_block_editor_server_block_settings()`).
	 *
	 * @param string $block Carpeta del bloque.
	 * @return array
	 */
	public static function block_args( $block ) {
		if ( 'newsletter' !== $block || ! Kubo_Forms_Kubo_Mail::active() ) {
			return array();
		}
		return array(
			'description' => __( 'A separate checkbox to subscribe to your newsletter, never pre-ticked and never required: whoever ticks it joins your Kubo Mail list.', 'kubo-forms' ),
		);
	}

	/**
	 * La categoría «Kubo Forms» del insertador de bloques.
	 *
	 * @param array $categories Categorías.
	 * @return array
	 */
	public function block_category( $categories ) {
		array_unshift(
			$categories,
			array(
				'slug'  => 'kubo-forms',
				'title' => __( 'Kubo Forms', 'kubo-forms' ),
			)
		);
		return $categories;
	}

	/**
	 * En el editor de un formulario, solo los campos y unos pocos bloques de maquetación y texto. Fuera de él, la
	 * lista no se toca: devolver la de PHP sin los campos ocultaba los bloques que otros plugins registran solo en
	 * JavaScript, que no están en esa lista. Los campos se quitan del insertador con `hide_fields_outside_forms()`.
	 *
	 * @param bool|string[]           $allowed Bloques permitidos.
	 * @param WP_Block_Editor_Context $context Contexto del editor.
	 * @return bool|string[]
	 */
	public function allowed_blocks( $allowed, $context ) {
		if ( empty( $context->post ) || Kubo_Forms_Forms::POST_TYPE !== $context->post->post_type ) {
			return $allowed;
		}
		return array_merge(
			self::form_only_blocks(),
			array( 'core/paragraph', 'core/heading', 'core/columns', 'core/column', 'core/group', 'core/separator', 'core/spacer' )
		);
	}

	/**
	 * Los bloques que solo tienen sentido dentro de un formulario: los campos y la información de privacidad.
	 *
	 * @return string[]
	 */
	public static function form_only_blocks() {
		return array_merge( array_keys( Kubo_Forms_Schema::FIELD_BLOCKS ), array( 'kubo-forms/privacy-info', Kubo_Forms_Schema::SECTION_BLOCK ) );
	}

	/**
	 * Fuera del editor de un formulario (páginas, entradas, el editor del sitio, los widgets), los campos no salen
	 * en el insertador: no pintarían nada. Se cambia `supports.inserter` en el registro de PHP, que es lo que manda
	 * en la definición que recibe el editor (`get_block_editor_server_block_settings()`), y un campo que ya esté en
	 * una página se sigue pudiendo editar o borrar.
	 *
	 * @param WP_Screen $screen La pantalla.
	 */
	public static function hide_fields_outside_forms( $screen ) {
		$in_form  = $screen instanceof WP_Screen && Kubo_Forms_Forms::POST_TYPE === $screen->post_type;
		$registry = WP_Block_Type_Registry::get_instance();
		foreach ( self::form_only_blocks() as $name ) {
			$type = $registry->get_registered( $name );
			if ( ! $type ) {
				continue;
			}
			$supports = is_array( $type->supports ) ? $type->supports : array();
			if ( $in_form ) {
				unset( $supports['inserter'] );
			} else {
				$supports['inserter'] = false;
			}
			$type->supports = $supports;
		}
	}

	/**
	 * `[kubo_form id="123"]`, para temas y constructores que no usan bloques: pinta lo mismo que el bloque.
	 */
	public function register_shortcode() {
		add_shortcode( 'kubo_form', array( $this, 'shortcode' ) );
	}

	/**
	 * El shortcode. Devuelve lo mismo que imprime el bloque, con el mismo escape: `Kubo_Forms_Render::kses()`
	 * (wp_kses() con las etiquetas de formulario). Sin él, el HTML de los bloques del formulario (do_blocks()) salía
	 * por el shortcode sin escapar (revisión de wordpress.org, 1 de diciembre de 2026).
	 *
	 * @param array|string $atts Atributos.
	 * @return string
	 */
	public function shortcode( $atts ) {
		$atts = shortcode_atts( array( 'id' => 0 ), $atts, 'kubo_form' );
		return Kubo_Forms_Render::kses( self::render_form( absint( $atts['id'] ) ) );
	}

	/**
	 * El HTML de un formulario. Lo usan el bloque y el shortcode.
	 *
	 * @param int $form_id Id del formulario.
	 * @return string
	 */
	public static function render_form( $form_id ) {
		$form = Kubo_Forms_Forms::get( $form_id );
		if ( ! $form ) {
			// A quien puede editar se le dice qué pasa; al visitante no se le enseña nada.
			if ( current_user_can( 'edit_pages' ) ) {
				return '<p class="kubo-forms-notice">' . esc_html__( 'Kubo Forms: choose a published form.', 'kubo-forms' ) . '</p>';
			}
			return '';
		}
		return Kubo_Forms_Render::form( $form );
	}
}
