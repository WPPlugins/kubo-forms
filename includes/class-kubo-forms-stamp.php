<?php
/**
 * El sello del formulario: lo que sustituye al nonce para los visitantes.
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Un sello firmado (`<formulario>.<hora>.<firma>`) que viaja en el HTML del formulario.
 *
 * **Por qué no un nonce de WordPress**: un nonce de visitante caduca en 12-24 horas y una página cacheada lo
 * sirve días después, así que los formularios de las webs con caché dejan de funcionar sin que nadie lo vea.
 * Ninguno de los siete plugins estudiados usa el nonce con visitantes (`research_notes/…/05_*`). El sello no
 * protege de CSRF (un formulario público no lo necesita: cualquiera puede enviarlo), sino que demuestra que el
 * envío viene de un formulario que este sitio pintó, para ese formulario, y da la hora para el tiempo mínimo.
 *
 * Vale 7 días. Un envío antes de 3 segundos desde que se pintó es de un robot. Con una página cacheada la hora
 * es la del caché y el tiempo mínimo no dice nada; por eso la fase 2f pide un sello fresco al empezar a
 * rellenar (`GET /kubo-forms/v1/forms/{id}/stamp`, sin caché).
 */
final class Kubo_Forms_Stamp {

	const MAX_AGE  = 604800; // 7 días.
	const MIN_AGE  = 3;
	const SKEW     = 60;

	/**
	 * Un sello nuevo para un formulario.
	 *
	 * @param int      $form_id Formulario.
	 * @param int|null $now     Hora (para las pruebas).
	 * @return string
	 */
	public static function issue( $form_id, $now = null ) {
		$form_id = absint( $form_id );
		$time    = null === $now ? time() : (int) $now;
		return $form_id . '.' . $time . '.' . self::sign( $form_id, $time );
	}

	/**
	 * Comprueba un sello.
	 *
	 * @param string   $stamp   Sello recibido.
	 * @param int      $form_id Formulario al que dice pertenecer el envío.
	 * @param int|null $now     Hora (para las pruebas).
	 * @return string 'ok', 'too_fast', 'expired' o 'invalid'.
	 */
	public static function check( $stamp, $form_id, $now = null ) {
		$now   = null === $now ? time() : (int) $now;
		$parts = explode( '.', (string) $stamp );
		if ( 3 !== count( $parts ) || ! ctype_digit( $parts[0] ) || ! ctype_digit( $parts[1] ) ) {
			return 'invalid';
		}
		$stamp_form = (int) $parts[0];
		$time       = (int) $parts[1];
		if ( $stamp_form !== (int) $form_id || ! hash_equals( self::sign( $stamp_form, $time ), $parts[2] ) ) {
			return 'invalid';
		}
		$age = $now - $time;
		if ( $age < -self::SKEW ) {
			return 'invalid';
		}
		if ( $age > self::MAX_AGE ) {
			return 'expired';
		}
		return $age < self::MIN_AGE ? 'too_fast' : 'ok';
	}

	/**
	 * La firma: HMAC-SHA256 con una clave derivada de las sales del sitio, recortada a 32 caracteres.
	 *
	 * @param int $form_id Formulario.
	 * @param int $time    Hora.
	 * @return string
	 */
	private static function sign( $form_id, $time ) {
		return substr( hash_hmac( 'sha256', 'kubo-forms-stamp|' . $form_id . '|' . $time, wp_salt( 'nonce' ) ), 0, 32 );
	}
}
