<?php
/**
 * El antispam local: trampa, tiempo y límite por IP. Sin servicios externos.
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lo que decide que un envío es de un robot sin preguntar a nadie fuera.
 *
 * - **La trampa** es un campo más, con nombre de campo real («website», «blog_url»), que la hoja de
 *   estilos saca de la pantalla y el lector de pantalla no lee. Tiene que llegar **y** llegar vacío. Su nombre
 *   sale solo del id del formulario, no de su fecha de modificación: una página cacheada antes de editar el
 *   formulario tiene que seguir valiendo, o la gente de verdad acabaría marcada como spam.
 * - **El tiempo mínimo** y la firma los da el sello (`Kubo_Forms_Stamp`).
 * - **El límite por IP** cuenta en un transient con la clave `hmac(ip)`: la IP no se guarda en ningún sitio. Una
 *   IPv6 cuenta por su /64. Además, el spam que se guarda tiene un tope por hora para todo el sitio, y cada valor se
 *   guarda cortado.
 *   Solo se lee `REMOTE_ADDR`: `X-Forwarded-For` y compañía los escribe quien envía (WPForms todavía los mira
 *   primero). Detrás de un proxy, el dueño puede decir de qué cabecera fiarse con el filtro
 *   `kubo_forms_client_ip`.
 */
final class Kubo_Forms_Spam {

	/**
	 * Los nombres que puede tomar la trampa: parecen campos reales, no se usan en un formulario normal y no son datos
	 * de contacto que rellene el navegador. Hasta la 0.2.1 dos eran `company_site` y `address_2`, y el autorrelleno
	 * de Chrome (empresa, segunda línea de la dirección) los llenaba y la persona quedaba como spam. Los nuevos van en
	 * las mismas posiciones: los formularios que tenían `website`, `homepage` o `fax` siguen con la misma.
	 */
	const TRAP_NAMES = array( 'website', 'homepage', 'blog_url', 'fax', 'portfolio' );

	/**
	 * La lista de antes de la 0.2.1. Una página cacheada antes de actualizar sigue mandando la trampa con el nombre
	 * viejo, y sin él esa gente de verdad quedaría como spam: se acepta también (`trap_names()`). Se podrá quitar
	 * cuando las cachés se hayan renovado, en una versión posterior.
	 */
	const LEGACY_TRAP_NAMES = array( 'website', 'homepage', 'company_site', 'fax', 'address_2' );

	const RATE_LIMIT  = 10;  // Envíos…
	const RATE_WINDOW = 600; // …cada 10 minutos, por IP (de una IPv6, por su /64).

	/** Spam que se guarda como mucho cada hora en todo el sitio (filtro `kubo_forms_spam_hourly_cap`). */
	const SPAM_HOURLY_CAP = 200;

	/** Lo que se guarda de cada valor de un spam: lo justo para reconocerlo y devolverlo si no lo era. */
	const SPAM_VALUE_MAX = 1000;

	/**
	 * El nombre de la trampa de un formulario, que no choca con ninguno de sus campos.
	 *
	 * @param WP_Post $form Formulario.
	 * @return string
	 */
	public static function trap_name( WP_Post $form ) {
		return self::pick_trap( $form, self::TRAP_NAMES );
	}

	/**
	 * Los nombres con los que puede llegar la trampa de un formulario: el de ahora y, si era otro, el de antes de la
	 * 0.2.1 (páginas cacheadas). El primero es el que se pinta.
	 *
	 * @param WP_Post $form Formulario.
	 * @return string[]
	 */
	public static function trap_names( WP_Post $form ) {
		return array_values( array_unique( array( self::trap_name( $form ), self::pick_trap( $form, self::LEGACY_TRAP_NAMES ) ) ) );
	}

	/**
	 * Si lo recibido trae la trampa vacía: alguno de sus nombres tiene que llegar, y ninguno con algo escrito.
	 *
	 * @param WP_Post $form Formulario.
	 * @param array   $raw  Valores recibidos por nombre.
	 * @return bool
	 */
	public static function trap_passed( WP_Post $form, array $raw ) {
		$seen = false;
		foreach ( self::trap_names( $form ) as $name ) {
			if ( ! array_key_exists( $name, $raw ) ) {
				continue;
			}
			if ( '' !== ( is_string( $raw[ $name ] ) ? $raw[ $name ] : 'x' ) ) {
				return false;
			}
			$seen = true;
		}
		return $seen;
	}

	/**
	 * El nombre de la trampa de una lista que no choca con ningún campo del formulario: siempre el mismo para el
	 * mismo formulario y la misma lista.
	 *
	 * @param WP_Post  $form  Formulario.
	 * @param string[] $names Lista.
	 * @return string
	 */
	private static function pick_trap( WP_Post $form, array $names ) {
		$used = wp_list_pluck( Kubo_Forms_Schema::fields( $form ), 'name' );
		$free = array_values( array_diff( $names, $used ) );
		$seed = hexdec( substr( md5( 'kubo-forms-trap|' . $form->ID ), 0, 6 ) );
		return $free ? $free[ $seed % count( $free ) ] : 'kf_' . substr( md5( (string) $seed ), 0, 8 );
	}

	/**
	 * Antes de qué campo va la trampa (para que no sea siempre el primero ni el último).
	 *
	 * @param WP_Post $form Formulario.
	 * @return int Índice del campo.
	 */
	public static function trap_position( WP_Post $form ) {
		$count = count( Kubo_Forms_Schema::fields( $form ) );
		return $count ? hexdec( substr( md5( 'kubo-forms-trap-position|' . $form->ID ), 0, 6 ) ) % $count : 0;
	}

	/**
	 * La IP del visitante, solo para el límite (nunca se guarda).
	 *
	 * @return string
	 */
	public static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		/**
		 * La IP del visitante para el límite de envíos. Detrás de un proxy de confianza, devolver la de su cabecera.
		 *
		 * @param string $ip La de REMOTE_ADDR.
		 */
		$ip = (string) apply_filters( 'kubo_forms_client_ip', $ip );
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/**
	 * Cuenta un envío de esta IP y dice si pasa el límite.
	 *
	 * @return bool true si se puede seguir.
	 */
	public static function within_rate_limit() {
		$ip = self::rate_bucket( self::client_ip() );
		if ( '' === $ip ) {
			return true;
		}
		$key   = 'kubo_forms_rl_' . substr( hash_hmac( 'sha256', $ip, wp_salt( 'nonce' ) ), 0, 32 );
		$count = (int) get_transient( $key );

		/**
		 * Cuántos envíos se aceptan de una misma IP cada 10 minutos.
		 *
		 * @param int $limit Por defecto, 10.
		 */
		$limit = (int) apply_filters( 'kubo_forms_rate_limit', self::RATE_LIMIT );
		if ( $count >= $limit ) {
			return false;
		}
		set_transient( $key, $count + 1, self::RATE_WINDOW );
		return true;
	}

	/**
	 * Lo que cuenta como «una IP» para el límite: una IPv4 entera, y de una IPv6 su /64. Un proveedor da a cada
	 * conexión un /64 entero (2^64 direcciones), así que contar cada IPv6 por separado no limitaba nada: un robot
	 * cambia de dirección en cada envío sin salir de su red.
	 *
	 * @param string $ip IP válida, o ''.
	 * @return string
	 */
	public static function rate_bucket( $ip ) {
		if ( '' === $ip || ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return $ip;
		}
		$packed = inet_pton( $ip );
		if ( false === $packed || 16 !== strlen( $packed ) ) {
			return $ip;
		}
		// Una IPv4 escrita como IPv6 (::ffff:1.2.3.4) es esa IPv4: con el /64 caerían todas en el mismo grupo.
		if ( 0 === strpos( $packed, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			return (string) inet_ntop( substr( $packed, 12 ) );
		}
		return inet_ntop( substr( $packed, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
	}

	/**
	 * Cuenta un spam que se va a guardar y dice si cabe en el tope de la hora, para todo el sitio. Una red de robots
	 * con muchas IP pasa el límite por IP, y cada spam es una fila: el tope deja la base de datos en paz. El que pasa
	 * del tope recibe la misma respuesta que siempre (al robot no se le dice nada) y no se guarda. Los envíos buenos
	 * no cuentan aquí ni tienen tope: nunca se pierde uno de verdad por culpa de los robots.
	 *
	 * @return bool true si se puede guardar.
	 */
	public static function spam_within_hourly_cap() {
		/**
		 * Cuántos envíos marcados como spam se guardan como mucho cada hora en todo el sitio.
		 *
		 * @param int $cap Por defecto, 200. 0 o menos: sin tope.
		 */
		$cap = (int) apply_filters( 'kubo_forms_spam_hourly_cap', self::SPAM_HOURLY_CAP );
		if ( $cap <= 0 ) {
			return true;
		}
		$key   = 'kubo_forms_spam_' . gmdate( 'YmdH' );
		$count = (int) get_transient( $key );
		if ( $count >= $cap ) {
			return false;
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS + 5 * MINUTE_IN_SECONDS );
		return true;
	}
}
