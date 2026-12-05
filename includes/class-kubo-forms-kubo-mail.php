<?php
/**
 * La casilla de newsletter, hasta Kubo Mail.
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Si el sitio tiene el plugin de Kubo Mail conectado, quien marca la casilla de newsletter de un formulario se
 * apunta en su lista. Kubo Forms no habla con Kubo Mail: le da el alta a su plugin, que ya hace lo mismo con
 * Contact Form 7 o WPForms (`Kubo_Mail_Formularios_Externos::encolar()`, pública): su cola con reintentos, el
 * doble opt-in y la prueba con el texto exacto de la casilla.
 *
 * - **Solo con «Send newsletter sign-ups to Kubo Mail» marcada en Ajustes** (0.10.2, revisión de wordpress.org): que
 *   el plugin de Kubo Mail esté conectado y que un formulario tenga la casilla de newsletter no dice que el dueño quiera
 *   pasarle las altas (la casilla también sirve como prueba guardada con el envío y en el CSV, y Kubo Mail pudo
 *   conectarse después). `enabled()` lo lee de `kubo_mail_opt_in`, una clave nueva: apagado en toda instalación, también
 *   en las que ya lo hacían. Apagado, la casilla se guarda con el envío y no se le pasa nada a Kubo Mail.
 * - **Solo la casilla marcada, el correo, el nombre y la página.** Nada más del formulario (ni el mensaje ni el
 *   teléfono): es lo mismo que Kubo Mail toma de los otros plugins.
 * - **Un solo camino a Kubo Mail**: este. Si un día Kubo Forms se conecta directamente (fase 2h), no puede
 *   apuntar a la misma persona dos veces: recibiría dos correos de confirmación.
 * - **Nunca rompe un envío**: el envío ya está guardado cuando esto corre, y todo va en un `try`. Lo que pase
 *   queda como una entrega más del envío («Kubo Mail»), visible en su detalle.
 * - **Depende de una función de otro plugin** (del mismo titular): si cambia de forma, `available()` deja de ser
 *   cierto y la casilla se sigue guardando como prueba, sin más.
 * - **La lista se elige por formulario** (0.2.2, con Kubo Mail 1.2.4 o posterior): el bloque guarda su id
 *   (`kuboMailList`) y aquí se lee del formulario guardado. Si ya no está en la clave, va a la de Ajustes de Kubo
 *   Mail, como sin elegir, y la entrega lo anota. Sin ninguna lista, no se intenta: la entrega consta como no hecha.
 */
final class Kubo_Forms_Kubo_Mail {

	const ORIGIN = 'kubo-forms';

	/** La versión de Kubo Mail desde la que `encolar()` acepta la lista (`lista`). */
	const LISTS_SINCE = '1.2.4';

	/** La pantalla de Ajustes del plugin de Kubo Mail (`Kubo_Mail_Admin::AJUSTES`). */
	const SETTINGS_PAGE = 'kubo-mail-ajustes';

	/**
	 * Engancha el alta tras guardar un envío válido (el spam no llega aquí).
	 */
	public static function boot() {
		add_action( 'kubo_forms_entry_saved', array( __CLASS__, 'on_entry_saved' ), 20, 3 );
	}

	/**
	 * Si el plugin de Kubo Mail está activo y conectado, con la función que usamos.
	 *
	 * @return bool
	 */
	public static function available() {
		return class_exists( 'Kubo_Mail' )
			&& is_callable( array( 'Kubo_Mail', 'conectado' ) )
			&& is_callable( array( 'Kubo_Mail_Formularios_Externos', 'encolar' ) )
			&& (bool) Kubo_Mail::conectado();
	}

	/**
	 * Si el dueño ha encendido en Ajustes el paso de las altas a Kubo Mail (apagado por defecto).
	 *
	 * @return bool
	 */
	public static function enabled() {
		return Kubo_Forms_Settings::defaults()['kubo_mail'];
	}

	/**
	 * Si las altas de la casilla de newsletter van a Kubo Mail: su plugin conectado y el paso encendido en Ajustes.
	 *
	 * @return bool
	 */
	public static function active() {
		return self::enabled() && self::available();
	}

	/**
	 * Si el plugin de Kubo Mail instalado deja elegir la lista por formulario: `encolar()` acepta `lista` desde la
	 * 1.2.4. Con uno anterior, el bloque no enseña el selector y no se le pasa nada (lo ignoraría).
	 *
	 * @return bool
	 */
	public static function supports_lists() {
		return self::available()
			&& defined( 'KUBO_MAIL_VERSION' )
			&& version_compare( (string) KUBO_MAIL_VERSION, self::LISTS_SINCE, '>=' )
			&& is_callable( array( 'Kubo_Mail', 'listas' ) )
			&& is_callable( array( 'Kubo_Mail', 'lista' ) );
	}

	/**
	 * Una lista como la da Kubo Mail, reducida a su id y su nombre; null si no es una lista.
	 *
	 * @param mixed $list Lo que devolvió Kubo Mail.
	 * @return array{id: string, nombre: string}|null
	 */
	private static function clean_list( $list ) {
		if ( ! is_array( $list ) || ! isset( $list['id'] ) || ! is_scalar( $list['id'] ) || '' === (string) $list['id'] ) {
			return null;
		}
		return array(
			'id'     => (string) $list['id'],
			'nombre' => isset( $list['nombre'] ) && is_scalar( $list['nombre'] ) ? (string) $list['nombre'] : '',
		);
	}

	/**
	 * La lista de Ajustes de Kubo Mail (o la primera de la clave, si allí no hay ninguna elegida): la que usa
	 * `encolar()` sin `lista`. Null si no hay ninguna.
	 *
	 * @return array{id: string, nombre: string}|null
	 */
	public static function default_list() {
		if ( ! self::available() || ! is_callable( array( 'Kubo_Mail', 'lista' ) ) ) {
			return null;
		}
		return self::clean_list( Kubo_Mail::lista() );
	}

	/**
	 * Las listas de la clave de Kubo Mail, para el selector del bloque. Vacío si el plugin instalado no deja
	 * elegirlas (antes de la 1.2.4).
	 *
	 * @return array<int, array{id: string, nombre: string}>
	 */
	public static function lists() {
		if ( ! self::supports_lists() ) {
			return array();
		}
		$lists = array();
		foreach ( (array) Kubo_Mail::listas() as $list ) {
			$list = self::clean_list( $list );
			if ( null !== $list ) {
				$lists[] = $list;
			}
		}
		return $lists;
	}

	/**
	 * Si Kubo Mail tiene adónde apuntar a alguien. Con Kubo Mail conectado y sin ninguna lista, el alta se perdería:
	 * el bloque y Ajustes lo dicen, y la entrega del envío consta como no hecha («sin lista»). Si el plugin no deja
	 * preguntar por su lista, no se sabe, y decide `encolar()`.
	 *
	 * @return bool
	 */
	public static function has_list() {
		if ( ! self::available() ) {
			return false;
		}
		if ( ! is_callable( array( 'Kubo_Mail', 'lista' ) ) ) {
			return true;
		}
		return null !== self::default_list() || array() !== self::lists();
	}

	/**
	 * El nombre de la lista de Ajustes de Kubo Mail, o '' si no se sabe.
	 *
	 * @return string
	 */
	public static function list_name() {
		$list = self::default_list();
		return null === $list ? '' : $list['nombre'];
	}

	/**
	 * Adónde va el alta de una casilla con esta lista elegida (`kubo_mail_list` del campo, del formulario guardado).
	 *
	 * @param string $chosen Id de la lista elegida en el bloque, o ''.
	 * @return array{list: ?array, pass: bool, missing: bool} La lista (null si no hay ninguna); si se le pasa su id a
	 *                                                         `encolar()`; si la elegida ya no está en la clave.
	 */
	public static function target( $chosen ) {
		$chosen = Kubo_Forms_Schema::list_id( $chosen );
		if ( '' !== $chosen && self::supports_lists() ) {
			$list = self::clean_list( Kubo_Mail::lista( $chosen ) );
			if ( null !== $list ) {
				return array(
					'list'    => $list,
					'pass'    => true,
					'missing' => false,
				);
			}
			return array(
				'list'    => self::default_list(),
				'pass'    => false,
				'missing' => true,
			);
		}
		$list = self::default_list();
		if ( null === $list && ! is_callable( array( 'Kubo_Mail', 'lista' ) ) ) {
			// Sin forma de preguntar, se le da el alta y decide él.
			$list = array(
				'id'     => '',
				'nombre' => '',
			);
		}
		return array(
			'list'    => $list,
			'pass'    => false,
			'missing' => false,
		);
	}

	/**
	 * La pantalla de Ajustes de Kubo Mail, donde se comprueba la conexión (y llegan las listas nuevas) y se elige su
	 * lista. '' para quien no puede abrirla.
	 *
	 * @return string
	 */
	public static function settings_url() {
		return current_user_can( 'manage_options' ) ? admin_url( 'admin.php?page=' . self::SETTINGS_PAGE ) : '';
	}

	/**
	 * La casilla de newsletter marcada en unos valores: su nombre, o null si nadie la marcó.
	 *
	 * @param array $values Valores validados: name, label, type, value.
	 * @return string|null
	 */
	public static function ticked( array $values ) {
		foreach ( $values as $value ) {
			if ( 'newsletter' === $value['type'] && ! is_array( $value['value'] ) && '1' === (string) $value['value'] ) {
				return (string) $value['name'];
			}
		}
		return null;
	}

	/**
	 * La lista elegida en el bloque de una casilla, leída del formulario guardado (nunca de la petición).
	 *
	 * @param WP_Post $form Formulario.
	 * @param string  $name Nombre de la casilla.
	 * @return string Id de la lista, o ''.
	 */
	public static function chosen_list( WP_Post $form, $name ) {
		foreach ( Kubo_Forms_Schema::fields( $form ) as $field ) {
			if ( 'newsletter' === $field['type'] && $name === $field['name'] ) {
				return isset( $field['kubo_mail_list'] ) ? (string) $field['kubo_mail_list'] : '';
			}
		}
		return '';
	}

	/**
	 * El alta que sale de unos valores: null si nadie marcó la casilla o no hay un correo válido.
	 *
	 * @param array $values Valores validados: name, label, type, value.
	 * @return array|null marcada, texto, correo, nombre.
	 */
	public static function subscription( array $values ) {
		$text  = null;
		$email = '';
		$names = array();
		foreach ( $values as $value ) {
			$v = is_array( $value['value'] ) ? '' : (string) $value['value'];
			if ( 'newsletter' === $value['type'] && '1' === $v && null === $text ) {
				$text = wp_strip_all_tags( (string) $value['label'] );
			} elseif ( 'email' === $value['type'] && '' === $email && is_email( $v ) ) {
				$email = $v;
			} elseif ( in_array( $value['name'], array( 'name', 'first_name', 'last_name' ), true ) && '' !== $v ) {
				$names[ $value['name'] ] = $v;
			}
		}
		if ( null === $text || '' === $email ) {
			return null;
		}
		$name = isset( $names['name'] ) ? $names['name'] : trim( ( isset( $names['first_name'] ) ? $names['first_name'] : '' ) . ' ' . ( isset( $names['last_name'] ) ? $names['last_name'] : '' ) );
		if ( isset( $names['name'], $names['last_name'] ) ) {
			$name .= ' ' . $names['last_name'];
		}
		return array(
			'marcada' => true,
			'texto'   => $text,
			'correo'  => $email,
			'nombre'  => $name,
		);
	}

	/**
	 * Un envío guardado: si marcó la casilla, Kubo Mail está conectado y el dueño lo ha encendido en Ajustes, a su cola. Antes de llamar se mira lo que
	 * Kubo Mail no diría (`encolar()` solo devuelve `false`): que haya una lista y un correo válido. Sin una de las
	 * dos, la entrega «Kubo Mail» del envío consta como no hecha, con el motivo.
	 *
	 * @param int     $entry_id Envío.
	 * @param WP_Post $form     Formulario.
	 * @param array   $values   Valores.
	 */
	public static function on_entry_saved( $entry_id, $form, $values ) {
		$values = (array) $values;
		$ticked = self::ticked( $values );
		if ( null === $ticked || ! self::active() ) {
			return;
		}
		$error = '';
		$note  = '';
		try {
			$target = self::target( $form instanceof WP_Post ? self::chosen_list( $form, $ticked ) : '' );
			$list   = $target['list'];
			if ( null === $list ) {
				Kubo_Forms_Entries::record_delivery( (int) $entry_id, 'kubo_mail', '', 'skipped', self::no_list_reason() );
				return;
			}
			$subscription = self::subscription( $values );
			if ( null === $subscription ) {
				Kubo_Forms_Entries::record_delivery( (int) $entry_id, 'kubo_mail', $list['nombre'], 'skipped', __( 'No valid email: the form has no email field with a valid address.', 'kubo-forms' ) );
				return;
			}
			$entry                  = Kubo_Forms_Entries::get( $entry_id );
			$subscription['pagina'] = $entry && ! empty( $entry['page_url'] ) ? (string) $entry['page_url'] : '';
			if ( $target['pass'] ) {
				$subscription['lista'] = $list['id'];
			}
			if ( $target['missing'] ) {
				$note = __( 'The list chosen in this form is no longer in Kubo Mail: the subscription went to the list in Kubo Mail settings.', 'kubo-forms' );
			}
			$queued = (bool) Kubo_Mail_Formularios_Externos::encolar( self::ORIGIN, $subscription );
			if ( ! $queued ) {
				$error = __( 'Kubo Mail did not accept the subscription.', 'kubo-forms' );
			}
		} catch ( Throwable $e ) {
			$queued = false;
			$list   = isset( $list ) && is_array( $list ) ? $list : array( 'nombre' => '' );
			$error  = $e->getMessage();
		}
		Kubo_Forms_Entries::record_delivery( (int) $entry_id, 'kubo_mail', $list['nombre'], $queued ? 'sent' : 'failed', $queued ? $note : $error );
	}

	/**
	 * El aviso del bloque y de Ajustes con Kubo Mail conectado y sin ninguna lista.
	 *
	 * @return string
	 */
	public static function no_list_notice() {
		return __( 'Create a list in Kubo Mail: until then, the answer is only saved with the submission.', 'kubo-forms' );
	}

	/**
	 * El motivo de una entrega que no se hizo por no haber ninguna lista en Kubo Mail.
	 *
	 * @return string
	 */
	public static function no_list_reason() {
		return __( 'No list: create a list in Kubo Mail. Until then, the answer is only saved with the submission.', 'kubo-forms' );
	}
}
