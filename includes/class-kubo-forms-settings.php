<?php
/**
 * Los ajustes: los de cada formulario y los generales.
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * - **De cada formulario** (meta `kubo_forms_settings`, lo editan los paneles del editor): a quién avisar, el
 *   texto del botón, el mensaje de enviado, cuántos días se guardan sus envíos, el asunto y el texto de los
 *   correos (aviso y autorrespuesta) y qué pasa tras enviar (un mensaje, una página del sitio o una URL).
 * - **Generales** (opción `kubo_forms_options`, la página Kubo Forms → Ajustes): el aviso por defecto, si al
 *   borrar el plugin se borran también los formularios y los envíos, y lo que sale hacia otros servicios (Kubo CRM,
 *   Kubo Mail, Kubo Analytics), apagado hasta que el dueño lo encienda.
 *
 * Todo se lee por aquí, con sus valores por defecto y limpio: lo guardado lo pudo escribir cualquiera que
 * edite formularios, y el destinatario de un correo no puede ser cualquier cosa.
 */
final class Kubo_Forms_Settings {

	const META   = 'kubo_forms_settings';
	const OPTION = 'kubo_forms_options';

	/** Los plazos de conservación que se ofrecen, en días; 0 es no borrar nunca. */
	const RETENTION_CHOICES = array( 90, 180, 365, 730, 0 );
	const DEFAULT_RETENTION = 365;

	/** Qué pasa tras enviar. */
	const CONFIRMATIONS = array( 'message', 'page', 'url' );

	/** Los textos de los correos: el asunto va a una cabecera (una línea), el cuerpo es texto plano. */
	const SUBJECT_MAX = 200;
	const BODY_MAX    = 5000;

	/**
	 * Registra el meta de los formularios, para que el editor lo lea y lo guarde por la REST.
	 */
	public static function register_meta() {
		register_post_meta(
			Kubo_Forms_Forms::POST_TYPE,
			self::META,
			array(
				'type'              => 'object',
				'single'            => true,
				'default'           => array(),
				'sanitize_callback' => array( __CLASS__, 'sanitize_form_settings' ),
				'auth_callback'     => function ( $allowed, $meta_key, $post_id ) {
					return current_user_can( 'edit_post', $post_id );
				},
				'show_in_rest'      => array(
					'schema' => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => array(
							'notify_to'       => array( 'type' => 'string' ),
							'submit_label'    => array( 'type' => 'string' ),
							'success_message' => array( 'type' => 'string' ),
							'retention_days'  => array( 'type' => 'integer' ),
							'notify_subject'  => array( 'type' => 'string' ),
							'notify_body'     => array( 'type' => 'string' ),
							'reply_enabled'   => array( 'type' => 'boolean' ),
							'reply_subject'   => array( 'type' => 'string' ),
							'reply_body'      => array( 'type' => 'string' ),
							'confirmation'    => array( 'type' => 'string' ),
							'confirmation_page' => array( 'type' => 'integer' ),
							'confirmation_url'  => array( 'type' => 'string' ),
							'crm_skip'          => array( 'type' => 'boolean' ),
							// Los ajustes que comparte con la nube (0.4.0): Kubo_Forms_Schema::options().
							'options'           => array(
								'type'                 => 'object',
								'additionalProperties' => false,
								'properties'           => array(
									'shuffle_questions' => array( 'type' => 'boolean' ),
									'shuffle_options'   => array( 'type' => 'boolean' ),
									'prefill'           => array( 'type' => 'boolean' ),
									'closed'            => array( 'type' => 'boolean' ),
									'close_at'          => array( 'type' => 'string' ),
									'closed_message'    => array( 'type' => 'string' ),
									'copy'              => array( 'type' => 'boolean' ),
									// El cuestionario (0.5.0): Kubo_Forms_Schema::quiz_options().
									'quiz'              => array(
										'type'                 => 'object',
										'additionalProperties' => false,
										'properties'           => array(
											'enabled'      => array( 'type' => 'boolean' ),
											'release'      => array(
												'type' => 'string',
												'enum' => array( 'immediate', 'manual' ),
											),
											'show_missed'  => array( 'type' => 'boolean' ),
											'show_correct' => array( 'type' => 'boolean' ),
											'show_points'  => array( 'type' => 'boolean' ),
										),
									),
								),
							),
						),
					),
				),
			)
		);
	}

	/**
	 * Limpia los ajustes de un formulario antes de guardarlos.
	 *
	 * @param mixed $value Lo recibido.
	 * @return array
	 */
	public static function sanitize_form_settings( $value ) {
		$value = is_array( $value ) ? $value : array();
		$out   = array(
			'notify_to'       => implode( ', ', self::emails( isset( $value['notify_to'] ) ? (string) $value['notify_to'] : '' ) ),
			'submit_label'    => isset( $value['submit_label'] ) ? mb_substr( sanitize_text_field( (string) $value['submit_label'] ), 0, 60 ) : '',
			'success_message' => isset( $value['success_message'] ) ? mb_substr( sanitize_textarea_field( (string) $value['success_message'] ), 0, 500 ) : '',
			'retention_days'  => self::DEFAULT_RETENTION,
			'notify_subject'  => self::subject_text( isset( $value['notify_subject'] ) ? $value['notify_subject'] : '' ),
			'notify_body'     => self::body_text( isset( $value['notify_body'] ) ? $value['notify_body'] : '' ),
			'reply_enabled'   => ! empty( $value['reply_enabled'] ),
			'reply_subject'   => self::subject_text( isset( $value['reply_subject'] ) ? $value['reply_subject'] : '' ),
			'reply_body'      => self::body_text( isset( $value['reply_body'] ) ? $value['reply_body'] : '' ),
			'confirmation'    => isset( $value['confirmation'] ) && in_array( $value['confirmation'], self::CONFIRMATIONS, true ) ? $value['confirmation'] : 'message',
			'confirmation_page' => isset( $value['confirmation_page'] ) ? absint( $value['confirmation_page'] ) : 0,
			'confirmation_url'  => self::external_url( isset( $value['confirmation_url'] ) ? $value['confirmation_url'] : '' ),
			// Con el reparto a Kubo CRM encendido en Ajustes, todos los formularios le mandan sus envíos salvo los que se
			// queden fuera.
			'crm_skip'          => ! empty( $value['crm_skip'] ),
			'options'           => Kubo_Forms_Schema::options( isset( $value['options'] ) ? $value['options'] : array() ),
		);
		if ( isset( $value['retention_days'] ) && in_array( (int) $value['retention_days'], self::RETENTION_CHOICES, true ) ) {
			$out['retention_days'] = (int) $value['retention_days'];
		}
		return $out;
	}

	/**
	 * Los ajustes de un formulario, con los valores por defecto.
	 *
	 * @param WP_Post $form Formulario.
	 * @return array notify_to (lista de emails), submit_label, success_message, retention_days, y los de los
	 *               correos y la confirmación tal como se guardaron (vacío: el texto por defecto, que pone Kubo_Forms_Mail).
	 */
	public static function form( WP_Post $form ) {
		$saved    = self::sanitize_form_settings( get_post_meta( $form->ID, self::META, true ) );
		$notify   = self::emails( $saved['notify_to'] );
		$defaults = self::defaults();
		return array(
			'notify_to'       => $notify ? $notify : $defaults['notify_to'],
			'submit_label'    => '' !== $saved['submit_label'] ? $saved['submit_label'] : __( 'Send', 'kubo-forms' ),
			'success_message' => $saved['success_message'],
			'retention_days'  => $saved['retention_days'],
		) + $saved;
	}

	/**
	 * Los ajustes que el formulario comparte con la nube (Kubo_Forms_Schema::options()).
	 *
	 * @param WP_Post $form Formulario.
	 * @return array
	 */
	public static function options( WP_Post $form ) {
		return self::form( $form )['options'];
	}

	/**
	 * Adónde va quien envía el formulario, si no se queda en la página con el mensaje.
	 *
	 * Una página que ya no está publicada (o que no es una página) o una URL que no vale vuelven al mensaje: un
	 * formulario no puede dejar de confirmar el envío porque alguien borró la página de gracias.
	 *
	 * @param WP_Post $form Formulario.
	 * @return string '' para el mensaje.
	 */
	public static function redirect_url( WP_Post $form ) {
		$settings = self::form( $form );
		$url      = '';
		if ( 'page' === $settings['confirmation'] && $settings['confirmation_page'] ) {
			$page = get_post( $settings['confirmation_page'] );
			$url  = $page && 'page' === $page->post_type && 'publish' === $page->post_status ? (string) get_permalink( $page ) : '';
		} elseif ( 'url' === $settings['confirmation'] ) {
			$url = $settings['confirmation_url'];
		}

		/**
		 * Adónde se manda a quien envía el formulario ('' para quedarse con el mensaje).
		 *
		 * @param string  $url  La página o la URL de los ajustes del formulario.
		 * @param WP_Post $form Formulario.
		 */
		return self::external_url( (string) apply_filters( 'kubo_forms_redirect_url', $url, $form ) );
	}

	/**
	 * Una URL http(s) con un host, o ''.
	 *
	 * @param mixed $url URL.
	 * @return string
	 */
	public static function external_url( $url ) {
		$url = esc_url_raw( trim( (string) $url ), array( 'http', 'https' ) );
		return '' !== $url && strlen( $url ) <= 2000 && wp_parse_url( $url, PHP_URL_HOST ) ? $url : '';
	}

	/**
	 * El asunto de un correo: una línea.
	 *
	 * @param mixed $text Texto.
	 * @return string
	 */
	private static function subject_text( $text ) {
		return mb_substr( sanitize_text_field( (string) $text ), 0, self::SUBJECT_MAX );
	}

	/**
	 * El cuerpo de un correo: texto plano, con saltos de línea.
	 *
	 * @param mixed $text Texto.
	 * @return string
	 */
	private static function body_text( $text ) {
		return mb_substr( sanitize_textarea_field( (string) $text ), 0, self::BODY_MAX );
	}

	/**
	 * Los ajustes generales.
	 *
	 * @return array notify_to (lista), delete_data (bool), analytics (bool: si el dueño encendió la conversión de Kubo
	 *               Analytics), crm (bool: si encendió el reparto de los envíos a Kubo CRM), kubo_mail (bool: si encendió
	 *               el paso de las altas de la casilla de newsletter a Kubo Mail).
	 */
	public static function defaults() {
		$saved  = get_option( self::OPTION, array() );
		$saved  = is_array( $saved ) ? $saved : array();
		$notify = self::emails( isset( $saved['notify_to'] ) ? (string) $saved['notify_to'] : '' );
		return array(
			'notify_to'   => $notify ? $notify : array( (string) get_option( 'admin_email' ) ),
			'delete_data' => ! empty( $saved['delete_data'] ),
			// Apagado mientras el dueño no lo encienda (0.10.1, revisión de wordpress.org: nada de rastreo sin un «sí»
			// explícito). Se lee de `analytics_opt_in`, no de `analytics`: hasta la 0.10.0 la casilla venía marcada y
			// guardar Ajustes por otro motivo dejaba `analytics => true` sin que nadie lo eligiera, así que ese valor
			// antiguo no cuenta como consentimiento y toda instalación empieza apagada.
			'analytics'   => ! empty( $saved['analytics_opt_in'] ),
			// Lo mismo para los envíos que salen hacia otro plugin o servicio (0.10.2, revisión de wordpress.org: conectar
			// el plugin de Kubo CRM no es aceptar que reciba todos los envíos). Claves nuevas: hasta la 0.10.1 bastaba con
			// conectar, así que nada guardado antes cuenta como un «sí», y toda instalación empieza apagada.
			'crm'         => ! empty( $saved['crm_opt_in'] ),
			'kubo_mail'   => ! empty( $saved['kubo_mail_opt_in'] ),
		);
	}

	/**
	 * Limpia los ajustes generales al guardarlos (la página de ajustes).
	 *
	 * @param mixed $value Lo recibido.
	 * @return array
	 */
	public static function sanitize_options( $value ) {
		$value = is_array( $value ) ? $value : array();
		// La conexión con Kubo CRM se guarda aparte (Kubo_Forms_Kubo_Crm::OPTION, sin autocargar) y se prueba al
		// guardarla: la clave no se queda en estas opciones.
		if ( ! empty( $value['crm_disconnect'] ) ) {
			Kubo_Forms_Kubo_Crm::disconnect();
		} elseif ( isset( $value['crm_key'] ) && '' !== trim( (string) $value['crm_key'] ) ) {
			$connected = Kubo_Forms_Kubo_Crm::connect( (string) $value['crm_key'] );
			if ( is_wp_error( $connected ) && function_exists( 'add_settings_error' ) ) {
				add_settings_error( self::OPTION, 'kubo_forms_crm', $connected->get_error_message() );
			}
		}
		return array(
			'notify_to'        => implode( ', ', self::emails( isset( $value['notify_to'] ) ? (string) $value['notify_to'] : '' ) ),
			'delete_data'      => ! empty( $value['delete_data'] ),
			'analytics_opt_in' => ! empty( $value['analytics_opt_in'] ),
			'crm_opt_in'       => ! empty( $value['crm_opt_in'] ),
			'kubo_mail_opt_in' => ! empty( $value['kubo_mail_opt_in'] ),
		);
	}

	/**
	 * Las direcciones válidas de una lista separada por comas (como mucho 10).
	 *
	 * @param string $list Lista.
	 * @return string[]
	 */
	public static function emails( $list ) {
		$out = array();
		foreach ( explode( ',', $list ) as $item ) {
			$email = sanitize_email( trim( $item ) );
			// Sin distinguir mayúsculas: ventas@ y VENTAS@ son el mismo buzón, y recibiría el aviso dos veces.
			if ( is_email( $email ) && ! isset( $out[ strtolower( $email ) ] ) ) {
				$out[ strtolower( $email ) ] = $email;
			}
		}
		return array_slice( array_values( $out ), 0, 10 );
	}
}
