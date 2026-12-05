<?php
/**
 * Cada envío, a Kubo CRM.
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manda cada envío válido al webhook universal de Kubo CRM (`POST /api/entradas/<kbw_token>`), el mismo que usa su
 * plugin de WordPress con Contact Form 7 o WPForms. Lo que hay detrás está en
 * `research_notes/…/04_integracion_kubo_crm_mail_analytics.md`.
 *
 * - **Nada sale sin que el dueño lo active** (directriz 7): sin la clave de conexión pegada en Ajustes no se hace
 *   ninguna petición. Cada formulario puede quedarse fuera.
 * - **Y tener por dónde no basta: manda la casilla «Send submissions to Kubo CRM» de Ajustes** (0.10.2, revisión de
 *   wordpress.org: conectar el plugin de Kubo CRM no es aceptar que reciba todos los envíos). `enabled()` lo lee de
 *   `crm_opt_in`, una clave nueva, así que toda instalación empieza apagada, también la que ya mandaba. Apagada, ningún
 *   envío nuevo va a Kubo CRM por ningún camino (su plugin o la clave), la cola propia no manda lo que esperaba (se
 *   queda pendiente y sale si se vuelve a encender) y lo que esperaba al plugin se cierra sin enviar.
 * - **La cola es la tabla de entregas**: una fila `kubo_crm` por envío, con su estado (`pending`, `sent`,
 *   `failed`), sus intentos y `next_at`. Se guarda antes de mandar y se manda al acabar la petición, así quien
 *   rellena no espera a Kubo CRM; si no contesta, se reintenta con espera creciente (unos ocho días). El cuerpo
 *   se monta del envío guardado cada vez: no se copia nada a otra tabla.
 * - **`_kubo.id_envio` es estable** (el sitio y el número de envío): un reintento que sí llegó la primera vez,
 *   Kubo CRM lo reconoce y no crea otro lead.
 * - **No se manda**: el spam (sí si después se saca del spam), los archivos, ni la casilla de newsletter, que va
 *   a Kubo Mail por su propio camino (si llegara al CRM, su puente CRM→Mail mandaría otro correo de
 *   confirmación). La aceptación de la privacidad va como prueba en `_kubo.consentimiento`.
 * - **Sin la IP de quien rellena**: el plugin no la guarda, y detrás de un proxy sería la misma para todos y
 *   Kubo CRM frenaría a gente de verdad.
 * - **Una sola conexión, y gana el plugin de Kubo CRM** (0.2.5, decisión de la dueña del 28/11/2026): si el plugin de
 *   Kubo CRM (1.2.0 o posterior, `Kubo_CRM_Externos`) está en el sitio y conectado, cada envío se le entrega a él
 *   (`entregar()`, que solo lo guarda en su cola: no sale nada desde aquí) y no se pide clave. Lo que conteste
 *   decide: `encolado` y `apagado` cierran la entrega aquí (enviada por su plugin, o apagada en Kubo CRM) y **nunca**
 *   se manda además por la clave propia; solo con `no_disponible` se usa la clave de Kubo Forms, si la hay. Lo que ya
 *   esperaba en la cola propia sigue saliendo por ella: no se migra. Sin ese plugin, o con uno sin esa API (1.0,
 *   1.1), todo como antes.
 * - **`limite` no es `no_disponible`, y nada que no conozcamos lo es** (0.2.6, contrato con Kubo CRM): solo
 *   `no_disponible` (o que `entregar()` lance: el plugin roto) deja ir por la clave propia. `limite` es el freno del
 *   plugin de Kubo CRM (30 entregas por minuto y formulario, 120 en total), que no guarda nada y pide que se le vuelva a
 *   entregar más tarde; cualquier otro valor, también uno que añada una versión futura, se trata igual, para que un
 *   valor nuevo no pueda saltarse el freno con esta versión ya instalada. El envío se queda pendiente «por el
 *   plugin», con su nota, y un evento único de wp-cron (`LIMIT_HOOK`, con el envío) vuelve a entregárselo a los 2-3
 *   minutos, con azar para que una ráfaga no vuelva toda a la vez; nunca por la clave propia. A los `LIMIT_MAX`
 *   reintentos, falla con su nota y «Reintentar» empieza la cuenta de cero. La fila no lleva `next_at`: así la cola
 *   propia no la toma por suya.
 */
final class Kubo_Forms_Kubo_Crm {

	const OPTION  = 'kubo_forms_crm';
	const CHANNEL = 'kubo_crm';
	const HOOK    = 'kubo_forms_crm_queue';
	const BASE    = 'https://app.kubocrm.com';

	/** Esperas tras cada fallo, en segundos: 1 min, 5 min, 15 min, 1 h, 3 h, 6 h, 12 h y después un día. */
	const WAITS        = array( 60, 300, 900, 3600, 10800, 21600, 43200, 86400 );
	const MAX_ATTEMPTS = 15;

	/** Los códigos que dicen que el envío no vale (no se reintenta). */
	const DATA_ERRORS = array( 400, 413, 415, 422 );

	/** La API pública del plugin de Kubo CRM (1.2.0), su versión y la pantalla de sus ajustes. */
	const PLUGIN_API     = 'Kubo_CRM_Externos';
	const PLUGIN_VERSION = 1;
	const PLUGIN_PAGE    = 'kubo-crm-ajustes';

	/** El reintento de un envío que el plugin de Kubo CRM frenó (`limite`): cuántas veces, y a cuántos segundos. */
	const LIMIT_HOOK = 'kubo_forms_crm_plugin_retry';
	const LIMIT_MAX  = 10;
	const LIMIT_WAIT = 120;
	const LIMIT_JIT  = 60;

	/**
	 * Lo encolado en esta petición: se manda al acabarla.
	 *
	 * @var int[]
	 */
	private static $recent = array();

	/**
	 * Engancha la cola.
	 */
	public static function boot() {
		add_action( 'kubo_forms_entry_saved', array( __CLASS__, 'on_entry_saved' ), 30, 2 );
		add_action( 'kubo_forms_entry_status_changed', array( __CLASS__, 'on_status_changed' ), 10, 3 );
		add_action( self::HOOK, array( __CLASS__, 'process_due' ) );
		add_action( self::LIMIT_HOOK, array( __CLASS__, 'plugin_retry' ) );
		add_action( Kubo_Forms_Retention::HOOK, array( __CLASS__, 'process_due' ), 20 );
		add_action( 'shutdown', array( __CLASS__, 'send_recent' ), 100 );
	}

	/**
	 * La conexión guardada.
	 *
	 * @return array base, token, name ('' si no hay).
	 */
	public static function connection() {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		return array(
			'base'  => isset( $saved['base'] ) ? (string) $saved['base'] : '',
			'token' => isset( $saved['token'] ) ? (string) $saved['token'] : '',
			'name'  => isset( $saved['name'] ) ? (string) $saved['name'] : '',
		);
	}

	/**
	 * Si hay una conexión.
	 *
	 * @return bool
	 */
	public static function connected() {
		$c = self::connection();
		return '' !== $c['token'] && '' !== $c['base'];
	}

	/**
	 * Lo que pega el dueño: la clave `kbw_…` o la dirección entera del webhook.
	 *
	 * @param string $text Texto.
	 * @return array|WP_Error base y token.
	 */
	public static function parse( $text ) {
		$text = trim( (string) $text );
		// La licencia de Freemius pegada aquí (0.6.0): decir qué es, no «no vale».
		if ( Kubo_Forms_Cuenta::es_licencia_freemius( $text ) ) {
			return new WP_Error( 'kubo_forms_crm_licencia', Kubo_Forms_Cuenta::licencia_texto( __( 'This field is for the connection key of Kubo CRM (kbw_…), from Integrations in Kubo CRM, only if you use Kubo CRM.', 'kubo-forms' ) ) );
		}
		if ( preg_match( '/^kbw_[A-Za-z0-9_-]{43}$/', $text ) ) {
			return array(
				'base'  => self::BASE,
				'token' => $text,
			);
		}
		$parts = wp_parse_url( $text );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || empty( $parts['path'] )
			|| ! preg_match( '#^/api/entradas/(kbw_[A-Za-z0-9_-]{43})/?$#', $parts['path'], $m ) ) {
			return new WP_Error( 'kubo_forms_crm_key', __( 'That does not look like a Kubo CRM connection key. Copy it again from Integrations in Kubo CRM.', 'kubo-forms' ) );
		}
		$host  = strtolower( $parts['host'] );
		$local = in_array( $host, array( 'localhost', '127.0.0.1' ), true );
		if ( 'https' !== strtolower( $parts['scheme'] ) && ! ( 'http' === strtolower( $parts['scheme'] ) && $local ) ) {
			return new WP_Error( 'kubo_forms_crm_https', __( 'The address must start with https://.', 'kubo-forms' ) );
		}
		return array(
			'base'  => strtolower( $parts['scheme'] ) . '://' . $host . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' ),
			'token' => $m[1],
		);
	}

	/**
	 * Cómo se enseña una clave: el principio, nunca entera.
	 *
	 * @param string $token Clave.
	 * @return string
	 */
	public static function prefix( $token ) {
		return substr( (string) $token, 0, 8 ) . '…';
	}

	/**
	 * Guarda una conexión nueva y la prueba. Sin texto, la borra.
	 *
	 * @param string $text Lo que pegó el dueño.
	 * @return true|WP_Error
	 */
	public static function connect( $text ) {
		$parsed = self::parse( $text );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}
		$test = self::test( $parsed );
		if ( ! $test['ok'] ) {
			return new WP_Error( 'kubo_forms_crm_test', $test['message'] );
		}
		update_option( self::OPTION, $parsed + array( 'name' => $test['name'] ), false );
		return true;
	}

	/**
	 * Quita la conexión. Lo que esperaba en la cola ya no sale: queda como no enviado. Lo que espera al plugin de Kubo
	 * CRM (`limite`, sin `next_at`) no es de esta conexión y sigue esperándolo.
	 */
	public static function disconnect() {
		global $wpdb;
		delete_option( self::OPTION );
		wp_clear_scheduled_hook( self::HOOK );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'skipped', last_error = %s, next_at = NULL WHERE channel = %s AND status = 'pending' AND next_at IS NOT NULL", Kubo_Forms_Install::deliveries_table(), __( 'Kubo CRM was disconnected.', 'kubo-forms' ), self::CHANNEL ) );
	}

	/**
	 * La prueba de conexión: `POST /api/entradas/<token>/prueba`, que no crea ningún lead.
	 *
	 * @param array $connection base y token.
	 * @return array ok, message, name.
	 */
	public static function test( array $connection ) {
		$response = wp_safe_remote_post(
			$connection['base'] . '/api/entradas/' . $connection['token'] . '/prueba',
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type' => 'application/json; charset=utf-8',
					'Accept'       => 'application/json',
				),
				'body'        => wp_json_encode( array( '_kubo' => array( 'cliente' => self::client() ) ) ),
				'user-agent'  => self::agent(),
				'data_format' => 'body',
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'ok'      => false,
				/* translators: %s: error from the HTTP library */
				'message' => sprintf( __( 'Could not reach Kubo CRM: %s', 'kubo-forms' ), self::without_key( $response->get_error_message(), $connection ) ),
				'name'    => '',
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( 200 === $code && is_array( $body ) && ! empty( $body['ok'] ) ) {
			return array(
				'ok'      => true,
				'message' => '',
				'name'    => isset( $body['integracion']['nombre'] ) && is_string( $body['integracion']['nombre'] ) ? mb_substr( sanitize_text_field( $body['integracion']['nombre'] ), 0, 120 ) : '',
			);
		}
		if ( 429 === $code ) {
			$message = __( 'Too many tests in a row. Wait a few minutes and try again.', 'kubo-forms' );
		} elseif ( $code >= 300 && $code < 500 ) {
			$message = __( 'Kubo CRM does not recognise this connection key, or the connection is paused there.', 'kubo-forms' );
		} else {
			/* translators: %d: HTTP status code */
			$message = sprintf( __( 'Kubo CRM answered with an error (HTTP %d). Try again in a while.', 'kubo-forms' ), $code );
		}
		return array(
			'ok'      => false,
			'message' => $message,
			'name'    => '',
		);
	}

	/**
	 * Si el plugin de Kubo CRM está en el sitio con la API para otros plugins (1.2.0 o posterior). Las versiones 1.0
	 * y 1.1 no la tienen: con ellas, Kubo Forms sigue con su conexión.
	 *
	 * La API es un contrato que solo crece (`VERSION_API` sube cuando se añade algo, y `entregar()` y `estado()` no
	 * cambian), así que vale cualquier versión desde la 1: con un `=== 1`, el día que suba a 2 Kubo Forms dejaría de
	 * entregar sin avisar.
	 *
	 * @param string $class La clase (las pruebas preguntan por otra).
	 * @return bool
	 */
	private static function plugin_api( $class = self::PLUGIN_API ) {
		return class_exists( $class ) && defined( $class . '::VERSION_API' ) && (int) constant( $class . '::VERSION_API' ) >= self::PLUGIN_VERSION
			&& is_callable( array( $class, 'entregar' ) ) && is_callable( array( $class, 'estado' ) );
	}

	/**
	 * Lo que dice el plugin de Kubo CRM de sí mismo (`estado()`), o null si no está o no tiene la API.
	 *
	 * @param string $form_id Un formulario, si se pregunta por él.
	 * @return array|null api, version, conectado, kubo_forms ('encendido' o 'apagado'), formulario.
	 */
	public static function plugin_status( $form_id = '' ) {
		if ( ! self::plugin_api() ) {
			return null;
		}
		try {
			$status = call_user_func( array( self::PLUGIN_API, 'estado' ), (string) $form_id );
		} catch ( Throwable $e ) {
			// Su contrato dice que nunca lanza; si lo hiciera, es como no tenerlo.
			return null;
		}
		return is_array( $status ) ? $status : null;
	}

	/**
	 * Si el plugin de Kubo CRM está y conectado: entonces los envíos nuevos van por él.
	 *
	 * @return bool
	 */
	public static function plugin_connected() {
		$status = self::plugin_status();
		return is_array( $status ) && ! empty( $status['conectado'] );
	}

	/**
	 * Si el dueño ha encendido el reparto a Kubo CRM en Ajustes (apagado por defecto: Kubo_Forms_Settings::defaults()).
	 *
	 * @return bool
	 */
	public static function enabled() {
		return Kubo_Forms_Settings::defaults()['crm'];
	}

	/**
	 * Si hay por dónde mandar a Kubo CRM: el plugin de Kubo CRM conectado o la clave propia. No dice si se manda: eso
	 * es `active()`.
	 *
	 * @return bool
	 */
	public static function available() {
		return self::plugin_connected() || self::connected();
	}

	/**
	 * Si los envíos van a Kubo CRM: hay por dónde y el dueño lo ha encendido en Ajustes.
	 *
	 * @return bool
	 */
	public static function active() {
		return self::enabled() && self::available();
	}

	/**
	 * La pantalla de ajustes del plugin de Kubo CRM.
	 *
	 * @return string
	 */
	public static function plugin_settings_url() {
		return add_query_arg( 'page', self::PLUGIN_PAGE, admin_url( 'admin.php' ) );
	}

	/**
	 * Un envío válido: a Kubo CRM, si el dueño lo ha encendido, hay por dónde y el formulario no se ha quedado fuera.
	 *
	 * @param int     $entry_id Envío.
	 * @param WP_Post $form     Formulario.
	 */
	public static function on_entry_saved( $entry_id, $form ) {
		if ( $form instanceof WP_Post && self::enabled() && empty( Kubo_Forms_Settings::form( $form )['crm_skip'] ) ) {
			self::dispatch( (int) $entry_id, $form );
		}
	}

	/**
	 * Un envío que se saca del spam a mano también va a Kubo CRM, si no fue ya, por el mismo camino.
	 *
	 * @param int    $entry_id Envío.
	 * @param string $status   Estado nuevo.
	 * @param string $old      Estado anterior.
	 */
	public static function on_status_changed( $entry_id, $status, $old ) {
		if ( 'spam' !== $old || 'spam' === $status || ! self::active() ) {
			return;
		}
		$entry = Kubo_Forms_Entries::get( $entry_id );
		$form  = $entry ? get_post( (int) $entry['form_id'] ) : null;
		if ( ! $form || ! empty( Kubo_Forms_Settings::form( $form )['crm_skip'] ) ) {
			return;
		}
		foreach ( Kubo_Forms_Entries::deliveries( $entry_id ) as $delivery ) {
			if ( self::CHANNEL === $delivery['channel'] ) {
				return;
			}
		}
		self::dispatch( (int) $entry_id, $form );
	}

	/**
	 * Decide por dónde va un envío a Kubo CRM (solo con el reparto encendido en Ajustes): primero el plugin de Kubo CRM,
	 * si está conectado; si contesta `no_disponible` (o no está), la cola propia, si hay clave. Nunca los dos.
	 *
	 * @param int     $entry_id Envío.
	 * @param WP_Post $form     Formulario.
	 * @param bool    $again    Si es el reintento de uno que el plugin frenó (sigue su cuenta); si no, empieza de cero.
	 * @return bool Si quedó apuntado (entregado, apagado en Kubo CRM, esperando al plugin o en la cola propia).
	 */
	private static function dispatch( $entry_id, WP_Post $form, $again = false ) {
		// El interruptor de Ajustes manda sobre todo camino: sin él encendido, nada sale hacia Kubo CRM.
		if ( ! self::enabled() ) {
			return false;
		}
		// Un reintento de `limite` que quedara programado ya no hace falta: esta entrega decide (y uno nuevo, si toca).
		wp_clear_scheduled_hook( self::LIMIT_HOOK, array( (int) $entry_id ) );
		$via = self::hand_to_plugin( $entry_id, $form );
		if ( 'limite' === $via ) {
			self::wait_for_plugin( $entry_id, $again );
			return true;
		}
		if ( 'encolado' === $via ) {
			self::mark( $entry_id, 'sent', __( 'Sent by the Kubo CRM plugin.', 'kubo-forms' ) );
			return true;
		}
		if ( 'apagado' === $via ) {
			self::mark( $entry_id, 'skipped', __( 'Switched off in Kubo CRM.', 'kubo-forms' ) );
			return true;
		}
		if ( 'grande' === $via ) {
			self::mark( $entry_id, 'failed', __( 'The submission is too large for Kubo CRM.', 'kubo-forms' ) );
			return true;
		}
		if ( self::connected() ) {
			self::enqueue( $entry_id );
			return true;
		}
		return false;
	}

	/**
	 * Le entrega un envío al plugin de Kubo CRM, con el mismo cuerpo que va por la clave propia.
	 *
	 * @param int     $entry_id Envío.
	 * @param WP_Post $form     Formulario.
	 * @return string 'encolado', 'apagado', 'limite' (frenado, o un valor que no conocemos: otra vez más tarde, por él),
	 *                'grande' (no cabe) o 'no_disponible' (sin el plugin, sin conectar, que lance, o lo que diga él).
	 */
	private static function hand_to_plugin( $entry_id, WP_Post $form ) {
		if ( ! self::plugin_connected() ) {
			return 'no_disponible';
		}
		$entry = Kubo_Forms_Entries::get( $entry_id );
		if ( ! $entry ) {
			return 'no_disponible';
		}
		$json = self::payload( $entry, $form );
		$body = false === $json ? null : json_decode( $json, true );
		if ( ! is_array( $body ) ) {
			return 'grande';
		}
		try {
			$answer = call_user_func( array( self::PLUGIN_API, 'entregar' ), 'kubo-forms', (string) $form->ID, wp_specialchars_decode( get_the_title( $form ), ENT_QUOTES ), $body );
		} catch ( Throwable $e ) {
			return 'no_disponible';
		}
		// El contrato con Kubo CRM: solo `no_disponible` deja ir por la clave propia. Cualquier otro valor que no
		// conozcamos (uno que añada una versión futura) se trata como `limite`: no cierra la entrega ni se salta el freno;
		// se le vuelve a entregar más tarde, con el tope de reintentos.
		return in_array( $answer, array( 'encolado', 'apagado', 'no_disponible' ), true ) ? $answer : 'limite';
	}

	/**
	 * El plugin de Kubo CRM ha frenado este envío (`limite`) y no lo ha guardado: se queda pendiente con su nota y se
	 * le vuelve a entregar en unos minutos, hasta `LIMIT_MAX` veces. La cuenta va en `attempts` de la entrega.
	 *
	 * @param int  $entry_id Envío.
	 * @param bool $again    Si es un reintento programado (sigue la cuenta) o una entrega nueva (desde cero).
	 */
	private static function wait_for_plugin( $entry_id, $again ) {
		global $wpdb;
		$table = Kubo_Forms_Install::deliveries_table();
		$tries = 0;
		if ( $again ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
			$tries = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT attempts FROM %i WHERE entry_id = %d AND channel = %s', $table, $entry_id, self::CHANNEL ) );
		}
		if ( $tries >= self::LIMIT_MAX ) {
			self::mark( $entry_id, 'failed', __( 'Kubo CRM kept receiving too many submissions, so this one was not delivered. You can retry it.', 'kubo-forms' ) );
			return;
		}
		self::mark( $entry_id, 'pending', __( 'Kubo CRM is receiving a lot of submissions; it will be retried in a few minutes.', 'kubo-forms' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET attempts = %d WHERE entry_id = %d AND channel = %s', $table, $tries + 1, $entry_id, self::CHANNEL ) );
		wp_schedule_single_event( time() + self::LIMIT_WAIT + wp_rand( 0, self::LIMIT_JIT ), self::LIMIT_HOOK, array( (int) $entry_id ) );
	}

	/**
	 * Los que esperan al plugin de Kubo CRM sin su reintento programado (el plugin se desactivó y se volvió a activar, o
	 * el evento se perdió): se les vuelve a programar. Lo llaman el cron de la cola y la tarea diaria.
	 */
	private static function rescue_waiting() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT entry_id FROM %i WHERE channel = %s AND status = 'pending' AND next_at IS NULL AND updated_at <= %s ORDER BY updated_at LIMIT 50", Kubo_Forms_Install::deliveries_table(), self::CHANNEL, gmdate( 'Y-m-d H:i:s', time() - 15 * MINUTE_IN_SECONDS ) ) );
		foreach ( $ids as $entry_id ) {
			if ( ! wp_next_scheduled( self::LIMIT_HOOK, array( (int) $entry_id ) ) ) {
				wp_schedule_single_event( time() + wp_rand( 0, self::LIMIT_JIT ), self::LIMIT_HOOK, array( (int) $entry_id ) );
			}
		}
	}

	/**
	 * El reintento programado de un envío que el plugin de Kubo CRM frenó: se le vuelve a entregar por el mismo camino
	 * que uno nuevo. Solo si sigue esperando al plugin (pendiente y sin `next_at`): uno que ya salió, que se reintentó a
	 * mano o que está en la cola propia no se toca.
	 *
	 * @param int $entry_id Envío.
	 */
	public static function plugin_retry( $entry_id ) {
		global $wpdb;
		$entry_id = (int) $entry_id;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
		$waiting = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE entry_id = %d AND channel = %s AND status = 'pending' AND next_at IS NULL", Kubo_Forms_Install::deliveries_table(), $entry_id, self::CHANNEL ) );
		if ( 1 !== $waiting ) {
			return;
		}
		$entry = Kubo_Forms_Entries::get( $entry_id );
		$form  = $entry ? get_post( (int) $entry['form_id'] ) : null;
		if ( ! $form instanceof WP_Post ) {
			return;
		}
		if ( ! self::enabled() ) {
			self::mark( $entry_id, 'skipped', self::off_note() );
			return;
		}
		if ( ! empty( Kubo_Forms_Settings::form( $form )['crm_skip'] ) ) {
			self::mark( $entry_id, 'skipped', __( 'This form no longer sends to Kubo CRM.', 'kubo-forms' ) );
			return;
		}
		if ( ! self::dispatch( $entry_id, $form, true ) ) {
			self::mark( $entry_id, 'skipped', __( 'Kubo CRM is no longer connected.', 'kubo-forms' ) );
		}
	}

	/**
	 * La nota de un envío que no salió porque el reparto a Kubo CRM está apagado en Ajustes.
	 *
	 * @return string
	 */
	public static function off_note() {
		return __( 'Sending submissions to Kubo CRM is off in Kubo Forms settings.', 'kubo-forms' );
	}

	/**
	 * Cierra la entrega de un envío que no pasa por la cola propia (lo entregó el plugin de Kubo CRM, o está apagado
	 * allí), con su nota.
	 *
	 * @param int    $entry_id Envío.
	 * @param string $status   'sent', 'skipped' o 'failed'.
	 * @param string $note     Lo que dirá la página del envío.
	 */
	private static function mark( $entry_id, $status, $note ) {
		global $wpdb;
		$target = __( 'Kubo CRM plugin', 'kubo-forms' );
		Kubo_Forms_Entries::record_delivery( $entry_id, self::CHANNEL, $target, $status, $note );
		// Una fila de antes (un reintento) se queda con el destino y la hora de la cola propia si no se cambian aquí.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET target = %s, next_at = NULL WHERE entry_id = %d AND channel = %s', Kubo_Forms_Install::deliveries_table(), $target, $entry_id, self::CHANNEL ) );
	}

	/**
	 * Pone un envío en la cola, para mandarlo al acabar la petición.
	 *
	 * @param int $entry_id Envío.
	 */
	public static function enqueue( $entry_id ) {
		global $wpdb;
		$target = self::prefix( self::connection()['token'] );
		Kubo_Forms_Entries::record_delivery( $entry_id, self::CHANNEL, $target, 'pending' );
		// El destino también: una fila que antes fue del plugin de Kubo CRM (apagado, o frenado) diría que sale por él.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET attempts = 0, target = %s, next_at = %s WHERE entry_id = %d AND channel = %s', Kubo_Forms_Install::deliveries_table(), $target, current_time( 'mysql', true ), $entry_id, self::CHANNEL ) );
		self::$recent[] = (int) $entry_id;
	}

	/**
	 * Al acabar la petición: lo encolado en ella. La respuesta ya ha salido hacia el navegador si el servidor lo
	 * permite (FastCGI), así que quien rellena no espera a Kubo CRM.
	 */
	public static function send_recent() {
		if ( ! self::$recent ) {
			return;
		}
		// Sin mirar `headers_sent()`: cuando se pinta la página ya se han enviado las cabeceras, y con esa condición
		// la respuesta no se cerraba casi nunca y el visitante esperaba a Kubo CRM.
		if ( function_exists( 'fastcgi_finish_request' ) && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			fastcgi_finish_request();
		}
		$ids          = array_unique( self::$recent );
		self::$recent = array();
		foreach ( $ids as $entry_id ) {
			self::send( $entry_id );
		}
	}

	/**
	 * Lo que toca reintentar (el cron, y la tarea diaria por si el cron de WordPress no corre).
	 *
	 * @return int Cuántos se intentaron.
	 */
	public static function process_due() {
		global $wpdb;
		self::rescue_waiting();
		// Apagado en Ajustes: lo que esperaba en la cola se queda pendiente, sin salir, hasta que se vuelva a encender.
		if ( ! self::connected() || ! self::enabled() ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT entry_id FROM %i WHERE channel = %s AND status IN ('pending', 'sending') AND next_at <= %s ORDER BY next_at LIMIT 50", Kubo_Forms_Install::deliveries_table(), self::CHANNEL, current_time( 'mysql', true ) ) );
		foreach ( $ids as $entry_id ) {
			self::send( (int) $entry_id );
		}
		self::schedule_next();
		return count( $ids );
	}

	/**
	 * Manda un envío de la cola. Lo reclama antes (`pending` → `sending`), así el envío al acabar la petición y el
	 * cron no mandan el mismo a la vez; uno que se quedó en `sending` (un corte) vuelve a valer pasados 5 minutos.
	 *
	 * @param int $entry_id Envío.
	 * @return string 'sent', 'pending' (se reintentará), 'failed' o '' (no estaba en la cola).
	 */
	public static function send( $entry_id ) {
		global $wpdb;
		if ( ! self::enabled() ) {
			// Sin reclamarlo: sigue pendiente para cuando el dueño lo encienda.
			return '';
		}
		$table = Kubo_Forms_Install::deliveries_table();
		$now   = current_time( 'mysql', true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
		$claimed = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'sending', next_at = %s WHERE entry_id = %d AND channel = %s AND ( status = 'pending' OR ( status = 'sending' AND next_at <= %s ) )", $table, gmdate( 'Y-m-d H:i:s', time() + 5 * MINUTE_IN_SECONDS ), $entry_id, self::CHANNEL, $now ) );
		if ( 1 !== (int) $claimed ) {
			return '';
		}
		$connection = self::connection();
		$entry      = Kubo_Forms_Entries::get( $entry_id );
		$form       = $entry ? get_post( (int) $entry['form_id'] ) : null;
		if ( ! $entry || ! $form || '' === $connection['token'] ) {
			self::finish( $entry_id, 'skipped', __( 'The submission or the connection no longer exists.', 'kubo-forms' ) );
			return 'failed';
		}
		$body = self::payload( $entry, $form );
		if ( false === $body ) {
			self::finish( $entry_id, 'failed', __( 'The submission is too large for Kubo CRM.', 'kubo-forms' ) );
			return 'failed';
		}
		$result = self::post( $connection, $body );
		if ( 'ok' === $result['result'] ) {
			self::finish( $entry_id, 'sent', '' );
			return 'sent';
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
		$attempts = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT attempts FROM %i WHERE entry_id = %d AND channel = %s', $table, $entry_id, self::CHANNEL ) ) + 1;
		if ( 'failed' === $result['result'] || $attempts >= self::MAX_ATTEMPTS ) {
			self::finish( $entry_id, 'failed', $result['message'] );
			return 'failed';
		}
		$wait = max( $result['retry_after'], self::WAITS[ min( $attempts - 1, count( self::WAITS ) - 1 ) ] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'pending', attempts = %d, last_error = %s, next_at = %s, updated_at = %s WHERE entry_id = %d AND channel = %s", $table, $attempts, mb_substr( $result['message'], 0, 1000 ), gmdate( 'Y-m-d H:i:s', time() + $wait ), $now, $entry_id, self::CHANNEL ) );
		self::schedule_next();
		return 'pending';
	}

	/**
	 * Vuelve a mandar uno que falló o no salió (el botón «Reintentar» del envío).
	 *
	 * @param int $entry_id Envío.
	 * @return bool
	 */
	public static function retry( $entry_id ) {
		foreach ( Kubo_Forms_Entries::deliveries( $entry_id ) as $delivery ) {
			if ( self::CHANNEL === $delivery['channel'] && in_array( $delivery['status'], array( 'failed', 'skipped' ), true ) && self::active() ) {
				// Por el mismo camino que un envío nuevo: con el plugin de Kubo CRM conectado, por él.
				$entry = Kubo_Forms_Entries::get( $entry_id );
				$form  = $entry ? get_post( (int) $entry['form_id'] ) : null;
				return $form instanceof WP_Post && self::dispatch( (int) $entry_id, $form );
			}
		}
		return false;
	}

	/**
	 * Cuántos esperan y cuántos fallaron (la tarjeta de Ajustes).
	 *
	 * @return array pending, failed.
	 */
	public static function queue_counts() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia; la pantalla de ajustes.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT status, COUNT(*) AS n FROM %i WHERE channel = %s AND status IN ('pending', 'sending', 'failed') GROUP BY status", Kubo_Forms_Install::deliveries_table(), self::CHANNEL ), ARRAY_A );
		$out  = array(
			'pending' => 0,
			'failed'  => 0,
		);
		foreach ( $rows as $row ) {
			$out[ 'failed' === $row['status'] ? 'failed' : 'pending' ] += (int) $row['n'];
		}
		return $out;
	}

	/**
	 * El cuerpo para el webhook: cada campo por su etiqueta, y en `_kubo` de dónde viene, qué es cada campo, la
	 * prueba de la aceptación y el identificador del envío.
	 *
	 * @param array   $entry Envío.
	 * @param WP_Post $form  Formulario.
	 * @return string|false JSON, o false si no cabe en los 64 KB del webhook.
	 */
	public static function payload( array $entry, WP_Post $form ) {
		list( $page, $utm ) = self::split_page( (string) $entry['page_url'] );
		$values             = $utm;
		$hints              = array();
		$fields             = array();
		foreach ( $entry['fields'] as $field ) {
			// La newsletter va a Kubo Mail por su camino; los archivos no salen del sitio; la aceptación, como prueba.
			if ( Kubo_Forms_Schema::is_checkbox( $field['type'] ) || 'file' === $field['type'] || count( $values ) >= 100 ) {
				continue;
			}
			$value = is_array( $field['value'] ) ? implode( ', ', $field['value'] ) : trim( (string) $field['value'] );
			if ( '' === $value ) {
				continue;
			}
			$label = self::free_label( $values, '' !== $field['label'] ? wp_strip_all_tags( $field['label'] ) : $field['name'] );

			$values[ $label ] = $value;
			$hint             = self::hint( $field );
			if ( '' !== $hint ) {
				$hints[ $label ] = $hint;
			}
			$fields[] = array(
				'nombre'   => $field['name'],
				'etiqueta' => $label,
				'tipo'     => $field['type'],
			);
		}
		$consent = array();
		foreach ( (array) $entry['consent'] as $key => $item ) {
			if ( is_array( $item ) && ( ! isset( $item['kind'] ) || 'newsletter' !== $item['kind'] ) && 'newsletter' !== $key ) {
				$consent[] = array(
					'texto'       => wp_strip_all_tags( isset( $item['text'] ) ? (string) $item['text'] : '' ),
					'aceptado_en' => isset( $item['accepted_at'] ) ? (string) $item['accepted_at'] : '',
				);
			}
		}
		$meta = array(
			'v'              => 1,
			'id_envio'       => self::submission_id( (int) $entry['id'] ),
			'origen'         => array(
				'plugin'        => 'kubo-forms',
				'formulario'    => wp_specialchars_decode( get_the_title( $form ), ENT_QUOTES ),
				'id_formulario' => (string) $form->ID,
				'pagina'        => $page,
			),
			'pistas'         => (object) $hints,
			'cliente'        => self::client(),
			// Todavía los ignora Kubo CRM: van ya para que la fase 4 no obligue a cambiar el plugin.
			'consentimiento' => $consent,
			'campos'         => $fields,
		);
		// El webhook admite 64 KB: se recortan los textos largos hasta que quepa.
		foreach ( array( 5000, 2000, 800, 300 ) as $cap ) {
			$cut = array();
			foreach ( $values as $key => $value ) {
				$cut[ $key ] = mb_substr( $value, 0, $cap );
			}
			$cut['_kubo'] = $meta;
			$json         = wp_json_encode( $cut, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
			if ( is_string( $json ) && strlen( $json ) <= 60000 ) {
				return $json;
			}
		}
		return false;
	}

	/**
	 * El identificador del envío para Kubo CRM: el sitio y el número, el mismo en cada reintento.
	 *
	 * @param int $entry_id Envío.
	 * @return string
	 */
	public static function submission_id( $entry_id ) {
		return 'kf' . substr( md5( home_url() ), 0, 12 ) . '_' . (int) $entry_id;
	}

	/**
	 * Manda el cuerpo y dice qué hacer.
	 *
	 * @param array  $connection base y token.
	 * @param string $body       JSON.
	 * @return array result ('ok', 'retry' o 'failed'), message, retry_after (segundos).
	 */
	private static function post( array $connection, $body ) {
		$response = wp_safe_remote_post(
			$connection['base'] . '/api/entradas/' . $connection['token'],
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'headers'     => array(
					'Content-Type' => 'application/json; charset=utf-8',
					'Accept'       => 'application/json',
				),
				'body'        => $body,
				'user-agent'  => self::agent(),
				'data_format' => 'body',
			)
		);
		$out = array(
			'result'      => 'retry',
			'message'     => '',
			'retry_after' => 0,
		);
		if ( is_wp_error( $response ) ) {
			$out['message'] = mb_substr( self::without_key( $response->get_error_message(), $connection ), 0, 300 );
			return $out;
		}
		$code   = (int) wp_remote_retrieve_response_code( $response );
		$answer = json_decode( wp_remote_retrieve_body( $response ), true );
		$answer = is_array( $answer ) ? $answer : array();
		if ( $code >= 200 && $code < 300 ) {
			if ( true === ( isset( $answer['ok'] ) ? $answer['ok'] : null ) ) {
				$out['result'] = 'ok';
			} else {
				$out['result']  = 'failed';
				$out['message'] = __( 'The answer did not come from Kubo CRM.', 'kubo-forms' );
			}
			return $out;
		}
		if ( 429 === $code ) {
			$after              = wp_remote_retrieve_header( $response, 'retry-after' );
			$after              = is_array( $after ) ? reset( $after ) : $after;
			$out['retry_after'] = ctype_digit( (string) $after ) ? min( (int) $after, DAY_IN_SECONDS ) : 0;
			$out['message']     = __( 'Kubo CRM asked to wait (HTTP 429).', 'kubo-forms' );
			return $out;
		}
		if ( $code >= 300 && $code < 400 ) {
			$out['result']  = 'failed';
			$out['message'] = __( 'The address redirects somewhere else: paste the connection key again.', 'kubo-forms' );
			return $out;
		}
		if ( in_array( $code, self::DATA_ERRORS, true ) ) {
			$out['result']  = 'failed';
			if ( 422 === $code ) {
				$out['message'] = __( 'Kubo CRM needs an email or a phone to create a lead, and this form has neither.', 'kubo-forms' );
			} else {
				/* translators: %d: HTTP status code */
				$out['message'] = sprintf( __( 'Kubo CRM did not accept the submission (HTTP %d).', 'kubo-forms' ), $code );
			}
			return $out;
		}
		// 404 (la conexión no existe o está en pausa) y 5xx: se reintenta; si sigue igual, acaba en fallido.
		if ( 404 === $code ) {
			$out['message'] = __( 'Kubo CRM does not recognise the connection key, or it is paused.', 'kubo-forms' );
		} else {
			/* translators: %d: HTTP status code */
			$out['message'] = sprintf( __( 'Kubo CRM answered with an error (HTTP %d).', 'kubo-forms' ), $code );
		}
		return $out;
	}

	/**
	 * Cierra una entrega de la cola.
	 *
	 * @param int    $entry_id Envío.
	 * @param string $status   'sent', 'failed' o 'skipped'.
	 * @param string $error    Motivo.
	 */
	private static function finish( $entry_id, $status, $error ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, attempts = attempts + 1, last_error = %s, next_at = NULL, updated_at = %s WHERE entry_id = %d AND channel = %s', Kubo_Forms_Install::deliveries_table(), $status, '' === $error ? null : mb_substr( $error, 0, 1000 ), current_time( 'mysql', true ), $entry_id, self::CHANNEL ) );
	}

	/**
	 * Programa el cron para el siguiente que espera, si no lo está ya antes.
	 */
	private static function schedule_next() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
		$next = $wpdb->get_var( $wpdb->prepare( "SELECT MIN(next_at) FROM %i WHERE channel = %s AND status IN ('pending', 'sending')", Kubo_Forms_Install::deliveries_table(), self::CHANNEL ) );
		if ( ! $next ) {
			return;
		}
		$at        = max( time() + MINUTE_IN_SECONDS, (int) strtotime( $next . ' UTC' ) );
		$scheduled = wp_next_scheduled( self::HOOK );
		if ( ! $scheduled || $scheduled > $at ) {
			wp_clear_scheduled_hook( self::HOOK );
			wp_schedule_single_event( $at, self::HOOK );
		}
	}

	/**
	 * La pista de un campo para Kubo CRM (a qué columna del lead va), por su tipo o su nombre.
	 *
	 * @param array $field Valor guardado: name, type.
	 * @return string
	 */
	private static function hint( array $field ) {
		if ( 'email' === $field['type'] ) {
			return 'email';
		}
		if ( 'tel' === $field['type'] ) {
			return 'telefono';
		}
		$names = array(
			'name'         => 'nombre',
			'nombre'       => 'nombre',
			'first_name'   => 'nombre_pila',
			'last_name'    => 'apellidos',
			'company'      => 'empresa',
			'empresa'      => 'empresa',
			'position'     => 'cargo',
			'job_title'    => 'cargo',
			'website'      => 'web',
			'web'          => 'web',
			'city'         => 'ciudad',
			'ciudad'       => 'ciudad',
			'message'      => 'mensaje',
			'mensaje'      => 'mensaje',
			'cover_letter' => 'mensaje',
			'subject'      => 'asunto',
			'asunto'       => 'asunto',
		);
		return isset( $names[ $field['name'] ] ) ? $names[ $field['name'] ] : '';
	}

	/**
	 * La página sin su consulta, y sus `utm_*` aparte (van como campos: una dirección puede llevar datos de alguien).
	 *
	 * @param string $url Página.
	 * @return array [ página, utm ].
	 */
	private static function split_page( $url ) {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return array( '', array() );
		}
		$page = ( isset( $parts['scheme'] ) ? $parts['scheme'] : 'https' ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' ) . ( isset( $parts['path'] ) ? $parts['path'] : '/' );
		$utm  = array();
		if ( ! empty( $parts['query'] ) ) {
			parse_str( $parts['query'], $query );
			foreach ( array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content' ) as $key ) {
				if ( isset( $query[ $key ] ) && is_string( $query[ $key ] ) && '' !== $query[ $key ] ) {
					$utm[ $key ] = mb_substr( sanitize_text_field( $query[ $key ] ), 0, 200 );
				}
			}
		}
		return array( $page, $utm );
	}

	/**
	 * Una etiqueta que no esté ya usada: dos campos «Teléfono» no se pisan, y `_kubo` está reservada.
	 *
	 * @param array  $values Lo que ya hay.
	 * @param string $label  Etiqueta.
	 * @return string
	 */
	private static function free_label( array $values, $label ) {
		$label = mb_substr( trim( $label ), 0, 100 );
		$label = '' === $label || '_kubo' === $label ? 'campo' : $label;
		$base  = $label;
		$n     = 2;
		while ( isset( $values[ $label ] ) ) {
			$label = mb_substr( $base, 0, 95 ) . ' (' . $n . ')';
			++$n;
		}
		return $label;
	}

	/**
	 * Quién manda (`_kubo.cliente`).
	 *
	 * @return array
	 */
	private static function client() {
		return array(
			'version' => KUBO_FORMS_VERSION,
			'sitio'   => untrailingslashit( home_url() ),
		);
	}

	/**
	 * El user-agent de las peticiones.
	 *
	 * @return string
	 */
	private static function agent() {
		return 'KuboForms/' . KUBO_FORMS_VERSION . '; WordPress/' . get_bloginfo( 'version' ) . '; ' . home_url( '/' );
	}

	/**
	 * Un mensaje de error sin la clave entera (las librerías HTTP repiten la URL).
	 *
	 * @param string $message    Mensaje.
	 * @param array  $connection Conexión.
	 * @return string
	 */
	private static function without_key( $message, array $connection ) {
		return str_replace( $connection['token'], self::prefix( $connection['token'] ), (string) $message );
	}
}
