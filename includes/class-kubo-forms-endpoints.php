<?php
/**
 * Las dos puertas de un envío: la REST (con JavaScript) y el POST normal (sin él).
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * - `POST /wp-json/kubo-forms/v1/forms/{id}/submissions`: lo que usa el JavaScript del formulario (`assets/kubo-forms.js`).
 *   Responde JSON: 200 si se guardó (o era spam), 422 con los errores, 409 si el formulario caducó (con un sello
 *   nuevo) y 429 si se pasa el límite.
 * - `GET /wp-json/kubo-forms/v1/forms/{id}/stamp`: un sello fresco, sin caché.
 * - **Sin JavaScript**, el `<form>` se envía a la misma página: `template_redirect` lo procesa. Si va bien,
 *   redirige (303) a la misma página con `?kubo_forms_sent=<id>`, para que recargar no lo envíe otra vez; si
 *   no, la página se pinta con los errores y lo que había escrito.
 *
 * No hay nonce: los visitantes no tienen sesión y un nonce en una página cacheada caduca (ver
 * `Kubo_Forms_Stamp`), así que el formulario dejaría de funcionar sin que nadie lo viera. Enviar un formulario
 * publicado es algo que puede hacer cualquiera, sin privilegios: no hay nada que proteger de CSRF. Lo que protege
 * estas puertas, en `Kubo_Forms_Submission::handle()`:
 *
 * - el **sello firmado** (`Kubo_Forms_Stamp`, HMAC con una clave del sitio): el envío viene de un formulario que este
 *   sitio pintó, para ese formulario, hace menos de 7 días y más de 3 segundos;
 * - la **trampa** (`Kubo_Forms_Spam`, un campo que una persona no ve y un robot rellena);
 * - el **límite por IP** (10 envíos cada 10 minutos, `kubo_forms_rate_limit`) y un tope de spam por hora para todo el
 *   sitio;
 * - y que solo se aceptan formularios **publicados**, con los campos de su definición guardada (lo que mande el
 *   navegador no cambia ni el tipo ni los destinatarios), cada valor limpio y validado según su campo.
 */
final class Kubo_Forms_Endpoints {

	const REST_NAMESPACE = 'kubo-forms/v1';

	/**
	 * El resultado del POST sin JavaScript de esta petición, para que el formulario lo pinte.
	 *
	 * @var array|null form_id, instance, result, raw.
	 */
	private static $posted = null;

	/**
	 * Registra los ganchos.
	 */
	public static function boot() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		add_action( 'template_redirect', array( __CLASS__, 'handle_plain_post' ) );
	}

	/**
	 * Las rutas REST. Públicas a propósito (`permission_callback` `__return_true`): cualquier visitante, sin sesión,
	 * puede enviar un formulario publicado o pedir un sello nuevo para él, como en el formulario sin JavaScript. No leen
	 * ni devuelven nada guardado: el envío solo responde su propio resultado y el sello no da acceso a nada. Lo que las
	 * protege está arriba, en la cabecera de la clase.
	 */
	public static function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/forms/(?P<id>\d+)/submissions',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_submit' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'id'     => array( 'type' => 'integer', 'required' => true ),
					// Por JSON; con archivos llega como formulario (multipart), con los nombres del formulario.
					'fields' => array( 'type' => 'object' ),
					'stamp'  => array( 'type' => 'string' ),
					'page'   => array( 'type' => 'string' ),
					// La casilla «Envíame una copia» (0.4.0).
					'copy'   => array( 'type' => 'boolean' ),
				),
			)
		);
		register_rest_route(
			self::REST_NAMESPACE,
			'/forms/(?P<id>\d+)/stamp',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'rest_stamp' ),
				'permission_callback' => '__return_true',
				'args'                => array( 'id' => array( 'type' => 'integer', 'required' => true ) ),
			)
		);
	}

	/**
	 * El envío por REST.
	 *
	 * @param WP_REST_Request $request Petición.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_submit( WP_REST_Request $request ) {
		$form = Kubo_Forms_Forms::get( (int) $request['id'] );
		if ( ! $form ) {
			return new WP_Error( 'kubo_forms_not_found', __( 'This form does not exist.', 'kubo-forms' ), array( 'status' => 404 ) );
		}
		// Con archivos, el script manda el formulario tal cual (multipart): los campos en `kubo_forms_fields` y el
		// sello en `kubo_forms_stamp`, como sin JavaScript.
		$fields = $request['fields'];
		if ( ! is_array( $fields ) ) {
			$fields = $request->get_param( 'kubo_forms_fields' );
			$fields = is_array( $fields ) ? map_deep( $fields, 'strval' ) : array();
		}
		$stamp  = null !== $request['stamp'] ? $request['stamp'] : $request->get_param( 'kubo_forms_stamp' );
		$params = $request->get_file_params();
		$result = Kubo_Forms_Submission::handle(
			$form,
			array(
				'fields' => (array) $fields,
				'stamp'  => is_string( $stamp ) ? $stamp : '',
				'page'   => (string) $request['page'],
				'copy'   => true === $request['copy'] || '1' === $request->get_param( 'kubo_forms_copy' ),
				'files'  => Kubo_Forms_Files::from_request( isset( $params['kubo_forms_files'] ) ? $params['kubo_forms_files'] : null ),
			)
		);
		$codes  = array(
			'ok'           => 200,
			'invalid'      => 422,
			'expired'      => 409,
			'rate_limited' => 429,
			'closed'       => 403,
		);
		$body   = array(
			'status'  => $result['status'],
			'message' => $result['message'],
			'errors'  => (object) $result['errors'],
		);
		if ( 'expired' === $result['status'] ) {
			$body['stamp'] = Kubo_Forms_Stamp::issue( $form->ID );
		}
		if ( '' !== $result['redirect'] ) {
			$body['redirect'] = $result['redirect'];
		}
		if ( isset( $result['quiz'] ) ) {
			// La nota del cuestionario (0.5.0), con sus textos: el script la pinta con `textContent`.
			$quiz = $result['quiz'];
			unset( $quiz['grade'] );
			$body['quiz'] = Kubo_Forms_Render::quiz_texts( $quiz );
		}
		$response = new WP_REST_Response( $body, $codes[ $result['status'] ] );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Un sello nuevo.
	 *
	 * @param WP_REST_Request $request Petición.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function rest_stamp( WP_REST_Request $request ) {
		$form = Kubo_Forms_Forms::get( (int) $request['id'] );
		if ( ! $form ) {
			return new WP_Error( 'kubo_forms_not_found', __( 'This form does not exist.', 'kubo-forms' ), array( 'status' => 404 ) );
		}
		$response = new WP_REST_Response( array( 'stamp' => Kubo_Forms_Stamp::issue( $form->ID ) ) );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * El POST sin JavaScript. Solo actúa si el POST trae `kubo_forms_form`.
	 */
	public static function handle_plain_post() {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- los envíos de visitantes se verifican con el sello firmado (Kubo_Forms_Stamp), no con un nonce: un nonce en una página cacheada caduca.
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] || empty( $_POST['kubo_forms_form'] ) ) {
			return;
		}
		$form = Kubo_Forms_Forms::get( absint( $_POST['kubo_forms_form'] ) );
		if ( ! $form ) {
			return;
		}
		$raw = array();
		if ( isset( $_POST['kubo_forms_fields'] ) && is_array( $_POST['kubo_forms_fields'] ) ) {
			// Cada valor se limpia según su campo en Kubo_Forms_Submission::validate(); aquí solo se quitan las barras.
			$raw = map_deep( wp_unslash( $_POST['kubo_forms_fields'] ), 'strval' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		}
		$stamp    = isset( $_POST['kubo_forms_stamp'] ) ? sanitize_text_field( wp_unslash( $_POST['kubo_forms_stamp'] ) ) : '';
		$instance = isset( $_POST['kubo_forms_instance'] ) ? absint( $_POST['kubo_forms_instance'] ) : 1;
		$copy     = isset( $_POST['kubo_forms_copy'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['kubo_forms_copy'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- el sello firmado hace de nonce (arriba); cada archivo se comprueba en Kubo_Forms_Files (is_uploaded_file, tipo por el contenido, tamaño).
		$files  = Kubo_Forms_Files::from_request( isset( $_FILES['kubo_forms_files'] ) ? $_FILES['kubo_forms_files'] : null );
		$here   = self::current_url();
		$result = Kubo_Forms_Submission::handle(
			$form,
			array(
				'fields' => $raw,
				'stamp'  => $stamp,
				'page'   => $here,
				'copy'   => $copy,
				'files'  => $files,
			)
		);

		if ( 'ok' === $result['status'] && '' !== $result['redirect'] ) {
			self::redirect_to( $result['redirect'] );
			exit;
		}
		if ( 'ok' === $result['status'] ) {
			$target = add_query_arg( 'kubo_forms_sent', $form->ID, remove_query_arg( array( 'kubo_forms_sent', 'kubo_forms_result' ), $here ) );
			if ( isset( $result['quiz'] ) ) {
				// La nota viaja en la redirección, firmada y con una hora de plazo: la página no guarda nada.
				$target = add_query_arg( 'kubo_forms_result', rawurlencode( self::result_token( $form->ID, $result['quiz'] ) ), $target );
			}
			$target .= '#kubo-forms-' . $form->ID . '-' . $instance;
			wp_safe_redirect( $target, 303 );
			exit;
		}

		nocache_headers();
		self::$posted = array(
			'form_id'  => $form->ID,
			'instance' => $instance,
			'result'   => $result,
			'raw'      => $raw,
			'copy'     => $copy,
		);
	}

	/**
	 * La nota de un envío sin JavaScript para la redirección: la nota (o que llegará por email), el formulario y una
	 * hora de plazo, firmados con una clave del sitio. Quien la falsificara solo se enseñaría a sí mismo otra nota.
	 *
	 * @param int   $form_id Formulario.
	 * @param array $quiz    Lo de `quiz` en el resultado de Kubo_Forms_Submission::handle().
	 * @return string
	 */
	public static function result_token( $form_id, array $quiz ) {
		$data    = array(
			'f' => (int) $form_id,
			'x' => time() + HOUR_IN_SECONDS,
			'g' => empty( $quiz['pending'] ) && isset( $quiz['grade'] ) ? $quiz['grade'] : null,
		);
		$payload = rtrim( strtr( base64_encode( (string) wp_json_encode( $data ) ), '+/', '-_' ), '=' );
		return $payload . '.' . hash_hmac( 'sha256', $payload, wp_salt( 'nonce' ) . 'kubo-forms-result' );
	}

	/**
	 * Lee una nota de result_token(): de este formulario, en plazo y con la firma buena.
	 *
	 * @param string $token   Lo de la dirección.
	 * @param int    $form_id Formulario que se pinta.
	 * @return array|null `grade` (con score, total e items) o `pending`.
	 */
	public static function read_result( $token, $form_id ) {
		$parts = explode( '.', (string) $token );
		if ( 2 !== count( $parts ) || strlen( $parts[0] ) > 8000 || ! hash_equals( hash_hmac( 'sha256', $parts[0], wp_salt( 'nonce' ) . 'kubo-forms-result' ), $parts[1] ) ) {
			return null;
		}
		$data = json_decode( (string) base64_decode( strtr( $parts[0], '-_', '+/' ) ), true );
		if ( ! is_array( $data ) || ! isset( $data['f'], $data['x'] ) || (int) $data['f'] !== (int) $form_id || (int) $data['x'] < time() ) {
			return null;
		}
		if ( ! isset( $data['g'] ) || ! is_array( $data['g'] ) ) {
			return array( 'pending' => true );
		}
		$grade = wp_parse_args( $data['g'], array( 'score' => 0, 'total' => 0, 'items' => array() ) );
		return array( 'grade' => array( 'score' => (int) $grade['score'], 'total' => (int) $grade['total'], 'items' => is_array( $grade['items'] ) ? array_values( array_filter( $grade['items'], 'is_array' ) ) : array() ) );
	}

	/**
	 * La redirección tras enviar, con `wp_safe_redirect()` también a otro sitio: la URL la eligió quien edita el
	 * formulario (Kubo_Forms_Settings::redirect_url()), así que solo ese host se añade a los permitidos, y solo
	 * para esta redirección.
	 *
	 * @param string $url Destino.
	 */
	private static function redirect_to( $url ) {
		$host  = (string) wp_parse_url( $url, PHP_URL_HOST );
		$allow = function ( $hosts ) use ( $host ) {
			$hosts[] = $host;
			return $hosts;
		};
		add_filter( 'allowed_redirect_hosts', $allow );
		wp_safe_redirect( $url, 303 );
		remove_filter( 'allowed_redirect_hosts', $allow );
	}

	/**
	 * Lo que se envió sin JavaScript a este formulario y esta instancia, si fue así.
	 *
	 * @param int $form_id  Formulario.
	 * @param int $instance Instancia en la página.
	 * @return array|null result y raw.
	 */
	public static function posted_for( $form_id, $instance ) {
		if ( ! self::$posted || self::$posted['form_id'] !== (int) $form_id || self::$posted['instance'] !== (int) $instance ) {
			return null;
		}
		return self::$posted;
	}

	/**
	 * Para las pruebas: lo que se habría recibido sin JavaScript.
	 *
	 * @param array|null $posted form_id, instance, result, raw.
	 */
	public static function set_posted( $posted ) {
		self::$posted = $posted;
	}

	/**
	 * La URL de esta petición: el origen de `home_url()` (no el `Host` que manda el navegador) y la ruta de
	 * `REQUEST_URI`, que ya incluye la carpeta si WordPress está en una (`home_url( $uri )` la repetiría).
	 *
	 * @return string
	 */
	private static function current_url() {
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$uri    = '/' . ltrim( (string) wp_parse_url( $uri, PHP_URL_PATH ), '/' ) . ( wp_parse_url( $uri, PHP_URL_QUERY ) ? '?' . wp_parse_url( $uri, PHP_URL_QUERY ) : '' );
		$home   = wp_parse_url( home_url() );
		$origin = $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		return $origin . $uri;
	}
}
