<?php
/**
 * La cuenta de Kubo Forms y su relé de correo.
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * El lado del plugin de la cuenta de Kubo Forms (ROADMAP, fase 5): un servidor de Kubo (`api.kuboforms.com`, en
 * `backend/`) entrega los avisos de los formularios por un proveedor de correo autenticado, más fiable que el
 * `wp_mail` de muchos hostings.
 *
 * - **Nada sale hacia Kubo sin una acción de quien administra** (directriz 7): ni al activar ni al cargar una
 *   página. El alta la lanza el botón de Ajustes; el estado (`actualizar()`) solo se pregunta en esa pantalla, con
 *   la cuenta ya creada, y como mucho cada 5 minutos (`CACHE_TTL`). Lo demás sale de la opción guardada.
 * - **El plugin no cuenta ni corta nada** (directriz 5): la cuota la aplica el servidor. El plugin solo enseña lo
 *   que dice el servidor, y cualquier respuesta que no sea un envío hecho hace que el aviso salga por `wp_mail`.
 * - **Solo los avisos al dueño**, nunca las autorrespuestas: van a una dirección que escribió un visitante y el
 *   servidor solo manda a destinatarios verificados de la cuenta.
 * - **La clave del sitio (`kfs_…`) vive en una opción sin autocargar** y no se enseña: con ella se gasta la cuota
 *   de la cuenta. Un 401 dice que ya no vale (se desconectó desde otro sitio, o el servidor la borró por no
 *   confirmarse en una semana) y se borra.
 * - **Del contenido no se guarda nada en Kubo**, y aquí tampoco se guarda nada nuevo: el envío y su entrega ya
 *   estaban en las tablas del plugin.
 * - **Un destinatario puede estar pausado** (0.2.4): rebotó sin remedio o marcó el aviso como spam, y el servidor
 *   ya no le manda por el relé (contesta `destinatarios_pausados` y el aviso sale por `wp_mail`). Añadirlo otra vez
 *   le manda un enlace nuevo; confirmarlo quita la pausa.
 * - **Borrar la cuenta lo confirma el email de la cuenta** (0.2.4): la clave de este sitio puede tenerla quien
 *   administra solo este sitio (una agencia), así que `borrar_cuenta()` solo pide que el servidor mande el enlace.
 * - **Una cuenta suspendida desde el panel de Kubo** (0.2.5, backend 0.3.0) recibe 403 `cuenta_suspendida` en el
 *   estado, el relé, el alta y los destinatarios. No es un fallo de la clave: la cuenta sigue guardada, el aviso sale
 *   por `wp_mail` como con cualquier error del relé, se apunta `suspendida` (con la dirección de la app que diga el
 *   servidor) para que Ajustes lo diga claro, y se quita en cuanto el estado o el relé vuelven a contestar bien.
 *   Desconectar y borrar la cuenta siguen funcionando.
 */
final class Kubo_Forms_Cuenta {

	const OPTION = 'kubo_forms_cuenta';
	const API    = 'https://api.kuboforms.com';

	/** Cada cuánto, como mucho, se pregunta el estado al pintar Ajustes. */
	const CACHE_TTL = 300;

	/** Lo que se espera al relé dentro del envío de un visitante: si tarda más, sale por `wp_mail`. */
	const RELAY_TIMEOUT = 8;

	/** La app de los clientes, donde una cuenta suspendida ve el motivo (si el servidor no da otra). */
	const APP = 'https://app.kuboforms.com';

	/**
	 * Qué incluye cada plan de la nube, para la tarjeta «Qué incluye Pro» de Inicio (0.9.0): formularios y respuestas al
	 * mes en la nube, avisos al mes por el relé, si las páginas de la nube llevan «Creado con Kubo Forms» y si sus
	 * formularios pueden ser cuestionarios. **Es el respaldo**: lo que manda es lo que dice el servidor en `GET /v1/sitio`
	 * (`planes`, backend 0.21.0, `comparativaDePlanes()`), guardado en la caché; esto sale sin cuenta o con un servidor de
	 * antes. `backend/test/planes-plugin.test.ts` comprueba que coincide con la configuración por defecto del backend.
	 * Nada de WordPress se cuenta ni se limita con esto (directriz 5).
	 */
	const PLANES = array(
		'gratis' => array(
			'formularios'  => 3,
			'respuestas'   => 100,
			'avisos'       => 100,
			'pie'          => true,
			'cuestionario' => false,
		),
		'pro'    => array(
			'formularios'  => 50,
			'respuestas'   => 5000,
			'avisos'       => 5000,
			'pie'          => false,
			'cuestionario' => true,
		),
	);

	/**
	 * La dirección del backend, sin barra final. `KUBO_FORMS_API` la cambia (pruebas, un backend local).
	 *
	 * @return string
	 */
	public static function api() {
		$base = defined( 'KUBO_FORMS_API' ) ? (string) constant( 'KUBO_FORMS_API' ) : self::API;
		return untrailingslashit( $base );
	}

	/**
	 * La cuenta guardada, con todas sus claves.
	 *
	 * @return array sitio, clave, estado ('' si no hay, 'pendiente' o 'conectado'), email, rele, suspendida (bool),
	 *               app (la dirección de la app), cache (at, cuota, destinatarios).
	 */
	public static function get() {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		$cache = isset( $saved['cache'] ) && is_array( $saved['cache'] ) ? $saved['cache'] : array();
		$clave = isset( $saved['clave'] ) ? (string) $saved['clave'] : '';
		return array(
			'sitio'      => isset( $saved['sitio'] ) ? (string) $saved['sitio'] : '',
			'clave'      => $clave,
			'estado'     => '' !== $clave && isset( $saved['estado'] ) && in_array( $saved['estado'], array( 'pendiente', 'conectado' ), true ) ? $saved['estado'] : '',
			'email'      => isset( $saved['email'] ) ? (string) $saved['email'] : '',
			'rele'       => ! isset( $saved['rele'] ) || ! empty( $saved['rele'] ),
			// La opción guardada por la 0.2.4 no lleva ninguna de las dos.
			'suspendida' => '' !== $clave && ! empty( $saved['suspendida'] ),
			'app'        => isset( $saved['app'] ) ? self::clean_app( $saved['app'] ) : self::APP,
			'cache'      => array(
				'at'            => isset( $cache['at'] ) ? (int) $cache['at'] : 0,
				'cuota'         => isset( $cache['cuota'] ) && is_array( $cache['cuota'] ) ? $cache['cuota'] : null,
				'destinatarios' => isset( $cache['destinatarios'] ) && is_array( $cache['destinatarios'] ) ? $cache['destinatarios'] : array(),
				// El plan de la nube (0.6.0, backend 0.16.0): solo se enseña. La caché de la 0.5.0 no lo lleva.
				'plan'          => isset( $cache['plan'] ) && is_array( $cache['plan'] ) ? $cache['plan'] : null,
				// La cuenta de la app del mismo email (0.8.0): null con un servidor de antes o sin Auth.
				'app_cuenta'    => isset( $cache['app_cuenta'] ) && is_array( $cache['app_cuenta'] ) ? $cache['app_cuenta'] : null,
				// Qué incluye cada plan (0.9.0, backend 0.21.0): null con un servidor de antes; entonces, `PLANES`.
				'planes'        => isset( $cache['planes'] ) && is_array( $cache['planes'] ) ? $cache['planes'] : null,
			),
		);
	}

	/**
	 * Si hay una cuenta (pendiente o conectada).
	 *
	 * @return bool
	 */
	public static function exists() {
		return '' !== self::get()['estado'];
	}

	/**
	 * Si los avisos salen por el relé: cuenta conectada, con clave, y el interruptor encendido.
	 *
	 * @return bool
	 */
	public static function rele_activo() {
		$cuenta = self::get();
		return 'conectado' === $cuenta['estado'] && '' !== $cuenta['clave'] && $cuenta['rele'];
	}

	/**
	 * Enciende o apaga el relé (el interruptor de Ajustes).
	 *
	 * @param bool $on Encendido.
	 */
	public static function set_rele( $on ) {
		if ( self::exists() ) {
			self::save( array( 'rele' => (bool) $on ) );
		}
	}

	/**
	 * El alta: crea la cuenta (o añade este sitio a la que ya tiene ese email) y guarda la clave del sitio, que no
	 * vale hasta que se pulse el enlace del correo.
	 *
	 * @param string $email     Email de la cuenta.
	 * @param bool   $comercial Si marcó la casilla de correos comerciales.
	 * @return true|WP_Error
	 */
	public static function registrar( $email, $comercial ) {
		if ( self::es_licencia_freemius( $email ) ) {
			return self::error( 'licencia_freemius' );
		}
		$email = sanitize_email( (string) $email );
		if ( ! is_email( $email ) ) {
			return self::error( 'email_no_valido' );
		}
		$body = array(
			'email'     => $email,
			'sitio'     => home_url(),
			'idioma'    => self::idioma(),
			'comercial' => (bool) $comercial,
		);
		if ( $comercial ) {
			// El texto exacto que vio quien lo marcó: es la prueba del consentimiento (LSSI art. 21).
			$body['comercialTexto'] = self::comercial_texto();
		}
		$r = self::request( 'POST', '/v1/registro', $body );
		if ( 201 === $r['code'] && isset( $r['body']['clave'] ) && is_string( $r['body']['clave'] ) && preg_match( '/^kfs_[A-Za-z0-9_-]{43}$/', $r['body']['clave'] ) ) {
			update_option(
				self::OPTION,
				array(
					'sitio'  => isset( $r['body']['sitio'] ) && is_string( $r['body']['sitio'] ) ? sanitize_text_field( $r['body']['sitio'] ) : '',
					'clave'  => $r['body']['clave'],
					'estado' => 'pendiente',
					'email'  => self::clean_email( isset( $r['body']['email'] ) ? $r['body']['email'] : '' ),
					'rele'   => true,
					'cache'  => array( 'at' => time() ),
				),
				false
			);
			return true;
		}
		return self::error( self::code( $r ), $r['code'] );
	}

	/**
	 * Pregunta el estado del sitio (`GET /v1/sitio`): pasa a conectado cuando se pulsó el enlace, y guarda la cuota
	 * y los destinatarios. Sin `$force`, no pregunta si lo hizo hace menos de `CACHE_TTL`.
	 *
	 * @param bool $force Preguntar aunque la caché sea reciente (el botón «Ya lo he pulsado»).
	 * @return true|WP_Error
	 */
	public static function actualizar( $force = false ) {
		$cuenta = self::get();
		if ( '' === $cuenta['estado'] ) {
			return self::error( 'sin_cuenta' );
		}
		if ( ! $force && time() - $cuenta['cache']['at'] < self::CACHE_TTL ) {
			return true;
		}
		$r = self::request( 'GET', '/v1/sitio', null, $cuenta['clave'], 6 );
		if ( 401 === $r['code'] ) {
			delete_option( self::OPTION );
			return self::error( 'clave_no_valida' );
		}
		if ( self::suspended( $r ) ) {
			self::save( self::suspension( $r ) + array( 'cache' => array( 'at' => time() ) + $cuenta['cache'] ) );
			return self::error( 'cuenta_suspendida' );
		}
		if ( 200 !== $r['code'] || ! isset( $r['body']['estado'] ) ) {
			// Sin respuesta, se apunta igual la hora: si el servidor no contesta, Ajustes no espera en cada carga.
			self::save( array( 'cache' => array( 'at' => time() ) + $cuenta['cache'] ) );
			return self::error( self::code( $r ), $r['code'] );
		}
		$b = $r['body'];
		if ( 'conectado' !== $b['estado'] ) {
			self::save(
				array(
					'suspendida' => false,
					'estado'     => 'pendiente',
					'email'      => isset( $b['email'] ) ? self::clean_email( $b['email'] ) : $cuenta['email'],
					'cache'      => array( 'at' => time() ) + $cuenta['cache'],
				)
			);
			return true;
		}
		self::save(
			array(
				'suspendida' => false,
				'estado'     => 'conectado',
				'email'      => isset( $b['email'] ) ? self::clean_email( $b['email'] ) : $cuenta['email'],
				'cache'      => array(
					'at'            => time(),
					'cuota'         => self::clean_cuota( isset( $b['cuota'] ) ? $b['cuota'] : null ),
					'destinatarios' => self::clean_destinatarios( isset( $b['destinatarios'] ) ? $b['destinatarios'] : array() ),
					'plan'          => self::clean_plan( isset( $b['plan'] ) ? $b['plan'] : null ),
					'app_cuenta'    => isset( $b['app_cuenta']['reclamada'] ) ? array( 'reclamada' => true === $b['app_cuenta']['reclamada'] ) : null,
					'planes'        => self::clean_planes( isset( $b['planes'] ) ? $b['planes'] : null ),
				),
			)
		);
		return true;
	}

	/**
	 * Pide que otra dirección pueda recibir avisos: el servidor le manda un enlace, y hasta que lo pulse, los avisos
	 * a esa dirección salen por WordPress.
	 *
	 * @param string $email Dirección.
	 * @return array|WP_Error email, verificado, pausado ('' o el motivo: si estaba pausada, se le ha mandado un enlace).
	 */
	public static function anadir_destinatario( $email ) {
		$cuenta = self::get();
		if ( 'conectado' !== $cuenta['estado'] ) {
			return self::error( 'sin_cuenta' );
		}
		if ( self::es_licencia_freemius( $email ) ) {
			return new WP_Error( 'kubo_forms_cuenta_licencia_freemius', self::licencia_texto( __( 'This field adds an email address that receives your forms’ notifications.', 'kubo-forms' ) ) );
		}
		$email = sanitize_email( (string) $email );
		if ( ! is_email( $email ) ) {
			return self::error( 'email_no_valido' );
		}
		$r = self::request( 'POST', '/v1/destinatarios', array( 'email' => $email ), $cuenta['clave'] );
		if ( ( 200 === $r['code'] || 202 === $r['code'] ) && isset( $r['body']['email'] ) ) {
			$nuevo = array(
				'email'      => self::clean_email( $r['body']['email'] ),
				'verificado' => ! empty( $r['body']['verificado'] ),
				'pausado'    => self::clean_pausa( isset( $r['body']['pausado'] ) ? $r['body']['pausado'] : '' ),
			);
			$lista = array();
			foreach ( $cuenta['cache']['destinatarios'] as $d ) {
				if ( $d['email'] !== $nuevo['email'] ) {
					$lista[] = $d;
				}
			}
			$lista[] = $nuevo;
			self::save( array( 'cache' => array( 'destinatarios' => $lista ) + $cuenta['cache'] ) );
			return $nuevo;
		}
		self::after_error( $r );
		return self::error( self::code( $r ), $r['code'] );
	}

	/**
	 * «Crear tu contraseña de la app» (0.8.0): el servidor manda un enlace **al email de la cuenta** (no a quien pulsa
	 * aquí: puede administrar solo este sitio), con el que se elige la contraseña de la app y se reclama la cuenta.
	 *
	 * @return string|WP_Error El email enmascarado.
	 */
	public static function contrasena_app() {
		$cuenta = self::get();
		if ( 'conectado' !== $cuenta['estado'] ) {
			return self::error( 'sin_cuenta' );
		}
		$r = self::request( 'POST', '/v1/cuenta/contrasena-app', null, $cuenta['clave'] );
		if ( 202 === $r['code'] ) {
			return isset( $r['body']['email'] ) ? self::clean_email( $r['body']['email'] ) : '';
		}
		if ( 409 === $r['code'] ) {
			// Ya tiene contraseña: la tarjeta pasa a «Entrar en la app» sin esperar al siguiente estado.
			self::save( array( 'cache' => array( 'app_cuenta' => array( 'reclamada' => true ) ) + $cuenta['cache'] ) );
		}
		self::after_error( $r );
		return self::error( self::code( $r ), $r['code'] );
	}

	/**
	 * Pide borrar la cuenta entera: el servidor manda un enlace al email de la cuenta, y la cuenta se borra cuando
	 * quien lo recibe lo abre y pulsa el botón. Hasta entonces, nada cambia (aquí tampoco).
	 *
	 * @return string|WP_Error El email (enmascarado) al que fue el enlace.
	 */
	public static function borrar_cuenta() {
		$cuenta = self::get();
		if ( 'conectado' !== $cuenta['estado'] ) {
			return self::error( 'sin_cuenta' );
		}
		$r = self::request( 'POST', '/v1/cuenta/borrar', null, $cuenta['clave'] );
		if ( 202 === $r['code'] ) {
			return isset( $r['body']['email'] ) ? self::clean_email( $r['body']['email'] ) : '';
		}
		self::after_error( $r );
		return self::error( self::code( $r ), $r['code'] );
	}

	/**
	 * Desconecta el sitio: la clave deja de valer en el servidor (si contesta; si no, da igual: aquí se borra) y los
	 * avisos vuelven a salir por WordPress.
	 */
	public static function desconectar() {
		$cuenta = self::get();
		if ( '' !== $cuenta['clave'] ) {
			self::request( 'DELETE', '/v1/sitio', null, $cuenta['clave'], 5 );
		}
		delete_option( self::OPTION );
	}

	/**
	 * Manda un aviso por el relé. Nunca lanza: si no sale, dice por qué y quien llama lo manda por `wp_mail`.
	 *
	 * @param string[] $to       Destinatarios.
	 * @param string   $subject  Asunto (ya en una línea).
	 * @param string   $body     Texto plano.
	 * @param string   $reply_to El email del visitante para responder, o ''.
	 * @return array ok (bool), motivo (string traducido, '' si salió).
	 */
	public static function enviar( array $to, $subject, $body, $reply_to = '' ) {
		$cuenta = self::get();
		if ( 'conectado' !== $cuenta['estado'] || '' === $cuenta['clave'] ) {
			return self::fail( __( 'The site is not connected to Kubo Forms.', 'kubo-forms' ) );
		}
		$data = array(
			'para'   => array_values( array_map( 'strval', $to ) ),
			// El servidor admite 300: uno más largo se corta antes que perder el relé por eso.
			'asunto' => mb_substr( (string) $subject, 0, 300 ),
			'texto'  => (string) $body,
		);
		if ( '' !== $reply_to && is_email( $reply_to ) ) {
			$data['responderA'] = $reply_to;
		}
		$r = self::request( 'POST', '/v1/correo', $data, $cuenta['clave'], self::RELAY_TIMEOUT );
		if ( 200 === $r['code'] && isset( $r['body']['estado'] ) && 'enviado' === $r['body']['estado'] ) {
			if ( $cuenta['suspendida'] ) {
				// El relé vuelve a mandar: la reactivaron.
				self::save( array( 'suspendida' => false ) );
			}
			if ( isset( $r['body']['cuota'] ) ) {
				// La cuota llega con cada envío: la tarjeta de Ajustes la enseña sin preguntar otra vez.
				self::save( array( 'cache' => array( 'cuota' => self::clean_cuota( $r['body']['cuota'] ) ) + $cuenta['cache'] ) );
			}
			return array(
				'ok'     => true,
				'motivo' => '',
			);
		}
		self::after_error( $r );
		$code = self::code( $r );
		if ( 'destinatarios_sin_verificar' === $code ) {
			$addresses = array();
			foreach ( isset( $r['body']['sinVerificar'] ) && is_array( $r['body']['sinVerificar'] ) ? $r['body']['sinVerificar'] : array() as $address ) {
				$address = self::clean_email( $address );
				if ( '' !== $address ) {
					$addresses[] = $address;
				}
			}
			return self::fail(
				$addresses
					/* translators: %s: email addresses, separated by commas */
					? sprintf( __( 'These addresses are not verified in your Kubo Forms account: %s. Add them in Kubo Forms → Settings.', 'kubo-forms' ), implode( ', ', array_slice( $addresses, 0, 10 ) ) )
					: __( 'Some recipients are not verified in your Kubo Forms account. Add them in Kubo Forms → Settings.', 'kubo-forms' )
			);
		}
		if ( 'destinatarios_pausados' === $code ) {
			$addresses = array();
			foreach ( isset( $r['body']['pausados'] ) && is_array( $r['body']['pausados'] ) ? $r['body']['pausados'] : array() as $address ) {
				$address = self::clean_email( $address );
				if ( '' !== $address ) {
					$addresses[] = $address;
				}
			}
			return self::fail(
				$addresses
					/* translators: %s: email addresses, separated by commas */
					? sprintf( __( 'Kubo Forms has paused these addresses because they bounced or marked a notification as spam: %s. Add them again in Kubo Forms → Settings to confirm them.', 'kubo-forms' ), implode( ', ', array_slice( $addresses, 0, 10 ) ) )
					: __( 'Kubo Forms has paused some recipients because they bounced or marked a notification as spam. Add them again in Kubo Forms → Settings to confirm them.', 'kubo-forms' )
			);
		}
		if ( 'cuota_agotada' === $code ) {
			$cuota = self::clean_cuota( isset( $r['body']['cuota'] ) ? $r['body']['cuota'] : null );
			if ( $cuota ) {
				self::save( array( 'cache' => array( 'cuota' => $cuota ) + self::get()['cache'] ) );
				/* translators: %d: notifications included each month */
				return self::fail( sprintf( __( 'This month’s %d Kubo Forms notifications are used up.', 'kubo-forms' ), $cuota['limite'] ) );
			}
			return self::fail( __( 'This month’s Kubo Forms notifications are used up.', 'kubo-forms' ) );
		}
		return self::fail( self::message( $code, $r['code'] ) );
	}

	/**
	 * El texto de la casilla comercial (el mismo se pinta y se manda como prueba).
	 *
	 * @return string
	 */
	public static function comercial_texto() {
		return __( 'I want to receive news and tips from Kubo by email. I can unsubscribe at any time.', 'kubo-forms' );
	}

	/**
	 * Las condiciones y la privacidad de Kubo Forms, en el idioma de quien mira.
	 *
	 * @return array terms, privacy.
	 */
	public static function legal_urls() {
		return 'es' === self::idioma()
			? array(
				'terms'   => 'https://kuboforms.com/aviso-legal',
				'privacy' => 'https://kuboforms.com/privacidad',
			)
			: array(
				'terms'   => 'https://kuboforms.com/en/legal-notice',
				'privacy' => 'https://kuboforms.com/en/privacy',
			);
	}

	/**
	 * El idioma de la cuenta: el de quien la pide (será el de sus correos).
	 *
	 * @return string 'es' o 'en'.
	 */
	public static function idioma() {
		$locale = function_exists( 'get_user_locale' ) ? get_user_locale() : get_locale();
		return 0 === strpos( (string) $locale, 'es' ) ? 'es' : 'en';
	}

	/**
	 * Lo que dice un error del servidor, para quien administra.
	 *
	 * @param string $code   Código estable del servidor (`error`), o uno nuestro.
	 * @param int    $status Estado HTTP (0 sin respuesta).
	 * @return string
	 */
	public static function message( $code, $status = 0 ) {
		switch ( $code ) {
			case 'licencia_freemius':
				return self::licencia_texto( __( 'This field is the email of your Kubo Forms account.', 'kubo-forms' ) );
			case 'email_no_valido':
				return __( 'That email address is not valid.', 'kubo-forms' );
			case 'sitio_no_valido':
				return __( 'Kubo Forms does not accept this site’s address. It must start with http:// or https://.', 'kubo-forms' );
			case 'demasiados_intentos':
				return __( 'Too many attempts. Wait a while and try again.', 'kubo-forms' );
			case 'correo_no_enviado':
				return __( 'Kubo Forms could not send the confirmation email. Try again in a few minutes.', 'kubo-forms' );
			case 'demasiados_destinatarios':
				return __( 'Your Kubo Forms account already has the most recipients it can have.', 'kubo-forms' );
			case 'clave_no_valida':
				return __( 'Kubo Forms no longer recognises this site. Create the account again to reconnect it.', 'kubo-forms' );
			case 'sitio_sin_confirmar':
				return __( 'The site is not confirmed in Kubo Forms yet: click the link in the email.', 'kubo-forms' );
			case 'sin_cuenta':
				return __( 'The site is not connected to Kubo Forms.', 'kubo-forms' );
			case 'sin_respuesta':
				return __( 'Could not reach Kubo Forms. Try again in a while.', 'kubo-forms' );
			case 'cuenta_app_reclamada':
				return __( 'You already have a password for the Kubo Forms app: sign in with it. If you forgot it, use “Forgot your password” in the app.', 'kubo-forms' );
			case 'app_no_disponible':
				return __( 'The Kubo Forms app cannot create the password right now. Try again in a while.', 'kubo-forms' );
			case 'cuenta_suspendida':
				/* translators: %s: the Kubo Forms app, such as app.kuboforms.com */
				return sprintf( __( 'Your Kubo Forms account is suspended. Your forms’ notifications go out through WordPress in the meantime. Sign in at %s to see why.', 'kubo-forms' ), self::app_host() );
		}
		/* translators: %d: HTTP status code */
		return sprintf( __( 'Kubo Forms answered with an error (HTTP %d). Try again in a while.', 'kubo-forms' ), (int) $status );
	}

	/**
	 * Una petición al backend.
	 *
	 * @param string     $method  Método.
	 * @param string     $path    Ruta (`/v1/…`).
	 * @param array|null $body    Cuerpo JSON, o null.
	 * @param string     $clave   Clave del sitio, o ''.
	 * @param int        $timeout Segundos.
	 * @return array code (0 sin respuesta), body (array).
	 */
	private static function request( $method, $path, $body = null, $clave = '', $timeout = 10 ) {
		$headers = array( 'Accept' => 'application/json' );
		$args    = array(
			'method'      => $method,
			'timeout'     => $timeout,
			'redirection' => 0,
			'user-agent'  => 'KuboForms/' . KUBO_FORMS_VERSION . '; WordPress/' . get_bloginfo( 'version' ) . '; ' . home_url( '/' ),
		);
		if ( null !== $body ) {
			// Solo con cuerpo: Fastify responde 400 a un JSON vacío (un DELETE con Content-Type y sin cuerpo).
			$headers['Content-Type'] = 'application/json; charset=utf-8';
			$args['body']            = wp_json_encode( $body );
			$args['data_format']     = 'body';
		}
		if ( '' !== $clave ) {
			$headers['Authorization'] = 'Bearer ' . $clave;
		}
		$args['headers'] = $headers;
		// No wp_safe_remote_*: la dirección es la nuestra (o la de KUBO_FORMS_API), nunca de una petición, y en
		// desarrollo puede ser un backend en localhost.
		$response = wp_remote_request( self::api() . $path, $args );
		if ( is_wp_error( $response ) ) {
			return array(
				'code' => 0,
				'body' => array(),
			);
		}
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return array(
			'code' => (int) wp_remote_retrieve_response_code( $response ),
			'body' => is_array( $decoded ) ? $decoded : array(),
		);
	}

	/**
	 * El código de error de una respuesta: el del servidor (`error`) o uno nuestro.
	 *
	 * @param array $r Respuesta de request().
	 * @return string
	 */
	private static function code( array $r ) {
		if ( 0 === $r['code'] ) {
			return 'sin_respuesta';
		}
		if ( isset( $r['body']['error'] ) && is_string( $r['body']['error'] ) && preg_match( '/^[a-z_]{1,40}$/', $r['body']['error'] ) ) {
			return $r['body']['error'];
		}
		// El límite por IP del servidor contesta 429 sin nuestro código.
		return 429 === $r['code'] ? 'demasiados_intentos' : 'http';
	}

	/**
	 * Lo que una respuesta de error cambia aquí: un 401 borra la cuenta (la clave ya no vale) y un sitio sin
	 * confirmar vuelve a pendiente.
	 *
	 * @param array $r Respuesta de request().
	 */
	private static function after_error( array $r ) {
		if ( 401 === $r['code'] ) {
			delete_option( self::OPTION );
		} elseif ( self::suspended( $r ) ) {
			self::save( self::suspension( $r ) );
		} elseif ( 403 === $r['code'] && 'sitio_sin_confirmar' === self::code( $r ) ) {
			self::save( array( 'estado' => 'pendiente' ) );
		}
	}

	/**
	 * Si una respuesta dice que la cuenta está suspendida (403 `cuenta_suspendida`, backend 0.3.0).
	 *
	 * @param array $r Respuesta de request().
	 * @return bool
	 */
	private static function suspended( array $r ) {
		return 403 === $r['code'] && 'cuenta_suspendida' === self::code( $r );
	}

	/**
	 * Lo que se guarda de una suspensión: que lo está y la app donde ver el motivo. Solo `GET /v1/sitio` dice la app;
	 * sin ella, se queda la que ya hubiera.
	 *
	 * @param array $r Respuesta de request().
	 * @return array
	 */
	private static function suspension( array $r ) {
		$out = array( 'suspendida' => true );
		if ( isset( $r['body']['app'] ) ) {
			$out['app'] = self::clean_app( $r['body']['app'] );
		}
		return $out;
	}

	/**
	 * La dirección de la app que da el servidor: https y con host, o la de siempre.
	 *
	 * @param mixed $url Lo que dice el servidor.
	 * @return string
	 */
	private static function clean_app( $url ) {
		$url   = is_string( $url ) ? esc_url_raw( trim( $url ), array( 'https' ) ) : '';
		$parts = '' !== $url ? wp_parse_url( $url ) : false;
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! empty( $parts['user'] ) || ! empty( $parts['pass'] ) || strlen( $url ) > 200 ) {
			return self::APP;
		}
		return untrailingslashit( $url );
	}

	/**
	 * La app, como se nombra en un texto: su host (app.kuboforms.com).
	 *
	 * @return string
	 */
	public static function app_host() {
		$host = wp_parse_url( self::get()['app'], PHP_URL_HOST );
		return is_string( $host ) && '' !== $host ? $host : (string) wp_parse_url( self::APP, PHP_URL_HOST );
	}

	/**
	 * Mezcla cambios en la opción guardada (sin autocargar).
	 *
	 * @param array $changes Cambios.
	 */
	private static function save( array $changes ) {
		$saved = get_option( self::OPTION, array() );
		if ( ! is_array( $saved ) || empty( $saved['clave'] ) ) {
			return;
		}
		update_option( self::OPTION, array_merge( $saved, $changes ), false );
	}

	/**
	 * Un WP_Error con el mensaje de un código.
	 *
	 * @param string $code   Código.
	 * @param int    $status Estado HTTP, para el mensaje genérico.
	 * @return WP_Error
	 */
	private static function error( $code, $status = 0 ) {
		return new WP_Error( 'kubo_forms_cuenta_' . $code, self::message( $code, $status ) );
	}

	/**
	 * Un envío por el relé que no salió.
	 *
	 * @param string $motivo Por qué.
	 * @return array
	 */
	private static function fail( $motivo ) {
		return array(
			'ok'     => false,
			'motivo' => $motivo,
		);
	}

	/**
	 * Un email que llega del servidor, para guardarlo y pintarlo (el enmascarado lleva «••»).
	 *
	 * @param mixed $email Email.
	 * @return string
	 */
	private static function clean_email( $email ) {
		return is_string( $email ) ? mb_substr( sanitize_text_field( $email ), 0, 254 ) : '';
	}

	/**
	 * La cuota que llega del servidor.
	 *
	 * @param mixed $cuota usados, limite.
	 * @return array|null
	 */
	private static function clean_cuota( $cuota ) {
		if ( ! is_array( $cuota ) || ! isset( $cuota['usados'], $cuota['limite'] ) || ! is_numeric( $cuota['usados'] ) || ! is_numeric( $cuota['limite'] ) ) {
			return null;
		}
		return array(
			'usados' => max( 0, (int) $cuota['usados'] ),
			'limite' => max( 0, (int) $cuota['limite'] ),
		);
	}

	/**
	 * Si lo pegado tiene forma de clave de licencia de Freemius (`sk_` y unos 29 caracteres, la «License Key» que Freemius
	 * manda al comprar Pro). No hace falta en ningún sitio: Pro va con la cuenta de Kubo Forms del email con el que se
	 * pagó. Los campos que piden una clave (la conexión de Kubo CRM, el email de la cuenta) lo dicen en vez de un
	 * «no vale» genérico (0.6.0).
	 *
	 * @param string $text Lo pegado.
	 * @return bool
	 */
	public static function es_licencia_freemius( $text ) {
		return 1 === preg_match( '/^sk_\S{20,60}$/', trim( (string) $text ) );
	}

	/**
	 * El aviso para quien pega la licencia de Freemius, con lo que es el campo.
	 *
	 * @param string $campo Para qué sirve el campo donde se pegó.
	 * @return string
	 */
	public static function licencia_texto( $campo ) {
		return __( 'That is the license key Freemius sent you when you bought Pro. You don’t need it anywhere: Pro goes with your Kubo Forms account, the one with the email you paid with.', 'kubo-forms' ) . ' ' . $campo;
	}

	/**
	 * El plan de la nube que llega del servidor (0.6.0): gratis o Pro, hasta cuándo, si se renueva, el uso de la nube
	 * frente a sus topes y la dirección de Configuración → Plan de la app. **Solo para enseñarlo**: nada de WordPress se
	 * cuenta ni se limita con esto (directriz 5); los topes de la nube los aplica el servidor.
	 *
	 * @param mixed $plan nombre, app, hasta, renueva, ciclo, nube, gestionar.
	 * @return array|null
	 */
	private static function clean_plan( $plan ) {
		if ( ! is_array( $plan ) || ! isset( $plan['nombre'] ) || ! in_array( $plan['nombre'], array( 'gratis', 'pro' ), true ) ) {
			return null;
		}
		$hasta = isset( $plan['hasta'] ) && is_string( $plan['hasta'] ) ? strtotime( $plan['hasta'] ) : false;
		$nube  = null;
		if ( isset( $plan['nube']['formularios'], $plan['nube']['respuestas'] ) ) {
			$formularios = self::clean_cuota( $plan['nube']['formularios'] );
			$respuestas  = self::clean_cuota( $plan['nube']['respuestas'] );
			if ( $formularios && $respuestas ) {
				$nube = array(
					'formularios' => $formularios,
					'respuestas'  => $respuestas,
				);
			}
		}
		return array(
			'nombre'    => $plan['nombre'],
			'app'       => ! empty( $plan['app'] ),
			'hasta'     => $hasta ? (int) $hasta : 0,
			'renueva'   => ! empty( $plan['renueva'] ),
			'ciclo'     => isset( $plan['ciclo'] ) && 12 === (int) $plan['ciclo'] ? 12 : 1,
			'nube'      => $nube,
			'gestionar' => self::clean_gestionar( isset( $plan['gestionar'] ) ? $plan['gestionar'] : '' ),
		);
	}

	/**
	 * Qué incluye cada plan, para enseñarlo (Inicio): lo último que dijo el servidor o, sin eso, `PLANES`.
	 *
	 * @return array gratis y pro, cada uno con formularios, respuestas, avisos, pie y cuestionario.
	 */
	public static function planes() {
		$planes = self::get()['cache']['planes'];
		return is_array( $planes ) ? $planes : self::PLANES;
	}

	/**
	 * Lo que incluye cada plan según el servidor (0.9.0): los dos planes enteros, o nada (y se usa `PLANES`).
	 *
	 * @param mixed $planes gratis y pro, con formularios, respuestas, avisos (enteros) y pie, cuestionario (sí o no).
	 * @return array|null
	 */
	private static function clean_planes( $planes ) {
		if ( ! is_array( $planes ) ) {
			return null;
		}
		$out = array();
		foreach ( array_keys( self::PLANES ) as $nombre ) {
			$p = isset( $planes[ $nombre ] ) && is_array( $planes[ $nombre ] ) ? $planes[ $nombre ] : array();
			foreach ( array( 'formularios', 'respuestas', 'avisos' ) as $cifra ) {
				if ( ! isset( $p[ $cifra ] ) || ! is_int( $p[ $cifra ] ) || $p[ $cifra ] < 0 ) {
					return null;
				}
				$out[ $nombre ][ $cifra ] = $p[ $cifra ];
			}
			foreach ( array( 'pie', 'cuestionario' ) as $regla ) {
				if ( ! isset( $p[ $regla ] ) || ! is_bool( $p[ $regla ] ) ) {
					return null;
				}
				$out[ $nombre ][ $regla ] = $p[ $regla ];
			}
		}
		return $out;
	}

	/**
	 * La dirección de «Gestionar plan»: https y en el host de la app (la de siempre o la que dijo el servidor al
	 * suspender). Si no, Configuración → Plan de la app de siempre.
	 *
	 * @param mixed $url Lo que dice el servidor.
	 * @return string
	 */
	private static function clean_gestionar( $url ) {
		$por_defecto = self::APP . '/configuracion/plan';
		$url         = is_string( $url ) ? esc_url_raw( trim( $url ), array( 'https' ) ) : '';
		$parts       = '' !== $url ? wp_parse_url( $url ) : false;
		$hosts       = array( (string) wp_parse_url( self::APP, PHP_URL_HOST ), self::app_host() );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! in_array( $parts['host'], $hosts, true ) || ! empty( $parts['user'] ) || ! empty( $parts['pass'] ) || strlen( $url ) > 200 ) {
			return $por_defecto;
		}
		return $url;
	}

	/**
	 * Los destinatarios que llegan del servidor.
	 *
	 * @param mixed $list Lista de email, verificado, pausado.
	 * @return array
	 */
	private static function clean_destinatarios( $list ) {
		$out = array();
		foreach ( is_array( $list ) ? array_slice( $list, 0, 50 ) : array() as $d ) {
			if ( is_array( $d ) && isset( $d['email'] ) && '' !== self::clean_email( $d['email'] ) ) {
				$out[] = array(
					'email'      => self::clean_email( $d['email'] ),
					'verificado' => ! empty( $d['verificado'] ),
					'pausado'    => self::clean_pausa( isset( $d['pausado'] ) ? $d['pausado'] : '' ),
				);
			}
		}
		return $out;
	}

	/**
	 * Por qué está pausado un destinatario, según el servidor: 'rebote', 'queja' o '' si no lo está.
	 *
	 * @param mixed $pausa Lo que dice el servidor.
	 * @return string
	 */
	private static function clean_pausa( $pausa ) {
		return in_array( $pausa, array( 'rebote', 'queja' ), true ) ? $pausa : '';
	}
}
