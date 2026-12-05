<?php
/**
 * Los correos de cada envío (el aviso al dueño y la autorrespuesta), con su estado de entrega.
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manda la notificación al dueño y apunta si salió.
 *
 * - **Los destinatarios salen de los ajustes** (los del formulario, si no los generales, si no el email de
 *   administración), nunca de un campo del visitante: si no, el formulario sirve para mandar correo a
 *   cualquiera (Forminator, 2026). El filtro `kubo_forms_notification_to` los cambia.
 * - **Texto plano**: los valores van tal cual, sin HTML, así que nada de lo que escribe un visitante se
 *   interpreta. Nunca pasan por `do_shortcode()`.
 * - **Cabeceras limpias**: el `Reply-To` es el email que dejó el visitante solo si `is_email()` lo acepta y sin
 *   saltos de línea ni `,<>` en el nombre (la inyección de cabeceras de WPForms de 2026 iba por ahí).
 * - **El estado de entrega**: `wp_mail()` solo devuelve true o false; el motivo lo da `wp_mail_failed`, que se
 *   escucha solo durante esta llamada. Queda en `kubo_forms_deliveries`.
 * - **Plantillas** (asunto y cuerpo de cada correo, en los ajustes del formulario): `{nombre_del_campo}`,
 *   `{all_fields}` y unas pocas del sitio. Se rellenan de una pasada (`strtr`): un visitante que escribe
 *   `{email}` en su mensaje no hace que se sustituya por nada.
 * - **El relé de Kubo Forms** (`Kubo_Forms_Cuenta`): con la cuenta conectada, el aviso sale primero por él; si no
 *   sale, por `wp_mail` y la entrega dice por qué. **La autorrespuesta nunca va por el relé**: es a un visitante, y
 *   el servidor solo manda a direcciones verificadas de la cuenta.
 * - **La autorrespuesta** va solo al primer campo email del formulario con una dirección válida, apagada por
 *   defecto, nunca a un envío marcado como spam, y como mucho `REPLY_LIMIT` veces por dirección y hora: quien
 *   escribe la dirección de otro hace que el sitio le mande un correo, y sin tope serviría para bombardearle.
 */
final class Kubo_Forms_Mail {

	/** Autorrespuestas a la misma dirección, como mucho, en una hora. */
	const REPLY_LIMIT = 3;

	/**
	 * Manda la notificación de un envío.
	 *
	 * @param WP_Post $form     Formulario.
	 * @param int     $entry_id Envío.
	 * @param array   $values   Valores validados (name, label, type, value).
	 * @return bool Si salió.
	 */
	public static function notify( WP_Post $form, $entry_id, array $values ) {
		/**
		 * A quién va la notificación de un formulario. Solo direcciones válidas; las demás se descartan.
		 *
		 * @param string[] $to   Los de los ajustes del formulario o, si no tiene, los generales (por defecto, el email
		 *                       de administración).
		 * @param WP_Post  $form Formulario.
		 */
		$to = array_values( array_filter( array_map( 'sanitize_email', (array) apply_filters( 'kubo_forms_notification_to', Kubo_Forms_Settings::form( $form )['notify_to'], $form ) ), 'is_email' ) );
		if ( ! $to ) {
			Kubo_Forms_Entries::record_delivery( $entry_id, 'email', '', 'skipped', __( 'No valid recipient.', 'kubo-forms' ) );
			return false;
		}

		$settings = Kubo_Forms_Settings::form( $form );
		$subject  = '' !== $settings['notify_subject'] ? $settings['notify_subject'] : self::default_notify_subject();
		$body     = '' !== $settings['notify_body'] ? $settings['notify_body'] : self::default_notify_body();
		$tags     = self::tags( $form, $values, $entry_id );
		$subject  = self::header_safe( self::fill( $subject, $tags ) );
		$body     = self::fill( $body, $tags );

		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );
		$reply   = self::reply_to( $values );
		if ( '' !== $reply ) {
			$headers[] = 'Reply-To: ' . $reply;
		}

		// Con la cuenta de Kubo Forms conectada, primero el relé. Si no sale (cuota, una dirección sin verificar, el
		// servidor caído), sale por wp_mail como siempre y la entrega dice por qué: el aviso nunca se pierde por Kubo.
		$relay = '';
		if ( Kubo_Forms_Cuenta::rele_activo() ) {
			$result = Kubo_Forms_Cuenta::enviar( $to, $subject, $body, self::reply_email( $values ) );
			if ( $result['ok'] ) {
				// La nota va en la columna del motivo: con «Enviado», la página del envío la pinta como una nota.
				Kubo_Forms_Entries::record_delivery( $entry_id, 'email', implode( ', ', $to ), 'sent', __( 'Sent through Kubo Forms.', 'kubo-forms' ) );
				return true;
			}
			$relay = $result['motivo'];
		}

		return self::send( $entry_id, 'email', $to, $subject, $body, $headers, $relay );
	}

	/**
	 * La autorrespuesta a quien escribió, si el formulario la tiene encendida.
	 *
	 * @param WP_Post $form     Formulario.
	 * @param int     $entry_id Envío.
	 * @param array   $values   Valores validados.
	 * @return bool Si salió.
	 */
	public static function autoreply( WP_Post $form, $entry_id, array $values ) {
		$settings = Kubo_Forms_Settings::form( $form );
		if ( ! $settings['reply_enabled'] ) {
			return false;
		}
		$to = '';
		foreach ( $values as $value ) {
			if ( 'email' === $value['type'] && is_string( $value['value'] ) && is_email( $value['value'] ) ) {
				$to = $value['value'];
				break;
			}
		}
		if ( '' === $to ) {
			// Sin dirección no hay a quién responder (un campo email opcional que se dejó vacío): no es un fallo.
			return false;
		}

		$key   = 'kubo_forms_reply_' . md5( strtolower( $to ) );
		$count = (int) get_transient( $key );
		if ( $count >= self::REPLY_LIMIT ) {
			Kubo_Forms_Entries::record_delivery( $entry_id, 'autoreply', $to, 'skipped', __( 'Too many auto-replies to this address in the last hour.', 'kubo-forms' ) );
			return false;
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );

		$tags    = self::tags( $form, $values, $entry_id );
		$subject = self::header_safe( self::fill( '' !== $settings['reply_subject'] ? $settings['reply_subject'] : self::default_reply_subject(), $tags ) );
		$body    = self::fill( '' !== $settings['reply_body'] ? $settings['reply_body'] : self::default_reply_body(), $tags );
		$headers = array( 'Content-Type: text/plain; charset=UTF-8' );
		// Que responder a la autorrespuesta llegue al dueño, no al buzón del servidor que la envía.
		if ( $settings['notify_to'] ) {
			$headers[] = 'Reply-To: ' . $settings['notify_to'][0];
		}
		return self::send( $entry_id, 'autoreply', array( $to ), $subject, $body, $headers );
	}

	/**
	 * Una copia de sus respuestas para quien la pide (0.4.0): solo si marcó la casilla, al primer email válido que
	 * escribió, con el texto de cada campo (ni archivos ni nada del sitio) y con el mismo tope por dirección que la
	 * autorrespuesta, que comparte (`REPLY_LIMIT` a la hora). Siempre por WordPress: el relé de la cuenta solo manda a
	 * destinatarios verificados, y esta dirección la escribió un visitante.
	 *
	 * @param WP_Post $form     Formulario.
	 * @param int     $entry_id Envío.
	 * @param array   $values   Valores validados.
	 * @return bool
	 */
	public static function copy( WP_Post $form, $entry_id, array $values ) {
		$to = self::reply_email( $values );
		if ( '' === $to ) {
			return false;
		}
		$key   = 'kubo_forms_reply_' . md5( strtolower( $to ) );
		$count = (int) get_transient( $key );
		if ( $count >= self::REPLY_LIMIT ) {
			Kubo_Forms_Entries::record_delivery( $entry_id, 'copy', $to, 'skipped', __( 'Too many emails to this address in the last hour.', 'kubo-forms' ) );
			return false;
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );

		$lines = array();
		foreach ( $values as $value ) {
			if ( 'file' !== $value['type'] ) {
				$lines[] = ( '' !== $value['label'] ? $value['label'] : $value['name'] ) . ":\n" . ( '' !== self::text( $value ) ? self::text( $value ) : '—' );
			}
		}
		$title   = get_the_title( $form );
		/* translators: %s: form title */
		$subject = self::header_safe( sprintf( __( 'Your answers to "%s"', 'kubo-forms' ), $title ) );
		/* translators: 1: form title, 2: site name */
		$body    = sprintf( __( 'You asked for a copy of your answers to "%1$s" on %2$s. This is what was received:', 'kubo-forms' ), $title, get_bloginfo( 'name' ) ) . "\n\n" . implode( "\n\n", $lines ) . "\n";
		return self::send( $entry_id, 'copy', array( $to ), $subject, $body, array( 'Content-Type: text/plain; charset=UTF-8' ) );
	}

	/**
	 * La nota de un cuestionario que se publica después (0.5.0): a la dirección que escribió quien contesta, con lo que
	 * dejan ver los ajustes del cuestionario, y con el tope de la autorrespuesta (`REPLY_LIMIT` a la hora por dirección).
	 * Siempre por WordPress, como la copia.
	 *
	 * @param WP_Post $form  Formulario.
	 * @param array   $entry Envío (Kubo_Forms_Entries::get()), con su nota en `meta['quiz']`.
	 * @return bool Si se envió.
	 */
	public static function grade( WP_Post $form, array $entry ) {
		$to = self::reply_email( $entry['fields'] );
		if ( '' === $to || empty( $entry['meta']['quiz'] ) || ! is_array( $entry['meta']['quiz'] ) ) {
			return false;
		}
		$key   = 'kubo_forms_reply_' . md5( strtolower( $to ) );
		$count = (int) get_transient( $key );
		if ( $count >= self::REPLY_LIMIT ) {
			Kubo_Forms_Entries::record_delivery( $entry['id'], 'grade', $to, 'skipped', __( 'Too many emails to this address in the last hour.', 'kubo-forms' ) );
			return false;
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );

		$quiz  = Kubo_Forms_Settings::options( $form )['quiz'];
		$view  = Kubo_Forms_Render::quiz_texts( Kubo_Forms_Schema::quiz_view( Kubo_Forms_Schema::fields( $form ), $entry['meta']['quiz'], $quiz ) );
		$lines = array( $view['heading'] );
		foreach ( $view['items'] as $item ) {
			$line = $item['label'] . ' — ' . $item['mark'] . ( isset( $item['points_text'] ) ? ' (' . $item['points_text'] . ')' : '' );
			foreach ( array( 'feedback', 'answer_text' ) as $more ) {
				if ( ! empty( $item[ $more ] ) ) {
					$line .= "\n" . $item[ $more ];
				}
			}
			$lines[] = $line;
		}
		$title = get_the_title( $form );
		/* translators: %s: form title */
		$subject = self::header_safe( sprintf( __( 'Your grade for "%s"', 'kubo-forms' ), $title ) );
		/* translators: 1: form title, 2: site name */
		$body = sprintf( __( 'This is your grade for "%1$s" on %2$s.', 'kubo-forms' ), $title, get_bloginfo( 'name' ) ) . "\n\n" . implode( "\n\n", $lines ) . "\n";
		return self::send( $entry['id'], 'grade', array( $to ), $subject, $body, array( 'Content-Type: text/plain; charset=UTF-8' ) );
	}

	/**
	 * Las etiquetas que se pueden usar en los correos de un formulario, con su valor en este envío.
	 *
	 * @param WP_Post $form     Formulario.
	 * @param array   $values   Valores validados.
	 * @param int     $entry_id Envío.
	 * @return array<string, string> '{etiqueta}' => valor.
	 */
	public static function tags( WP_Post $form, array $values, $entry_id = 0 ) {
		$tags  = array();
		$lines = array();
		foreach ( $values as $value ) {
			$text = self::text( $value );
			// Las casillas de aceptación y newsletter no van en {all_fields}: «Sí» a la política no le dice nada a nadie.
			if ( ! Kubo_Forms_Schema::is_checkbox( $value['type'] ) ) {
				$lines[] = wp_strip_all_tags( '' !== $value['label'] ? $value['label'] : $value['name'] ) . ":\n" . ( '' === $text ? '—' : $text ) . "\n";
			}
			$tags[ '{' . $value['name'] . '}' ] = $text;
		}
		$entry = $entry_id ? Kubo_Forms_Entries::get( $entry_id ) : null;
		return $tags + array(
			'{all_fields}' => rtrim( implode( "\n", $lines ) ),
			'{form_title}' => wp_specialchars_decode( get_the_title( $form ), ENT_QUOTES ),
			'{site_name}'  => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'{site_url}'   => home_url( '/' ),
			'{page_url}'   => $entry && ! empty( $entry['page_url'] ) ? (string) $entry['page_url'] : '',
			'{date}'       => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ),
			'{entry_id}'   => (string) (int) $entry_id,
			// El envío en el admin (pide iniciar sesión): ahí se descargan sus archivos, que nunca van adjuntos.
			'{entry_url}'  => $entry_id ? Kubo_Forms_Entries_Page::url( array( 'entry' => (int) $entry_id ) ) : '',
		);
	}

	/**
	 * Rellena una plantilla de una pasada: lo que trae un valor no se vuelve a mirar.
	 *
	 * @param string $template Plantilla.
	 * @param array  $tags     Etiquetas.
	 * @return string
	 */
	public static function fill( $template, array $tags ) {
		return strtr( (string) $template, $tags );
	}

	/**
	 * Los textos por defecto (también los ve el editor, como ejemplo en cada campo).
	 *
	 * @return string
	 */
	public static function default_notify_subject() {
		/* translators: 1: {site_name} tag, 2: {form_title} tag. Keep the tags as they are. */
		return sprintf( __( '[%1$s] New submission: %2$s', 'kubo-forms' ), '{site_name}', '{form_title}' );
	}

	/**
	 * El cuerpo del aviso por defecto.
	 *
	 * @return string
	 */
	public static function default_notify_body() {
		/* translators: %s: {entry_id} tag. Keep the tag as it is. */
		return "{all_fields}\n\n--\n" . sprintf( __( 'Submission #%s, saved in Kubo Forms.', 'kubo-forms' ), '{entry_id}' )
			/* translators: %s: {entry_url} tag, the link to the submission in WordPress. Keep the tag as it is. */
			. "\n" . sprintf( __( 'See it in WordPress: %s', 'kubo-forms' ), '{entry_url}' ) . "\n{page_url}";
	}

	/**
	 * El asunto de la autorrespuesta por defecto.
	 *
	 * @return string
	 */
	public static function default_reply_subject() {
		/* translators: %s: {site_name} tag. Keep the tag as it is. */
		return sprintf( __( 'We have received your message — %s', 'kubo-forms' ), '{site_name}' );
	}

	/**
	 * El cuerpo de la autorrespuesta por defecto. Sin {all_fields}: lo que escribió alguien que usa la dirección de
	 * otro llegaría a ese otro con el nombre del sitio. El dueño puede añadirlo.
	 *
	 * @return string
	 */
	public static function default_reply_body() {
		return __( "Hello,\n\nThank you for writing to us. We have received your message and will reply as soon as we can.\n\nBest regards,\n{site_name}\n{site_url}", 'kubo-forms' );
	}

	/**
	 * Un valor como texto: las listas, separadas por comas, y las casillas, «Sí» o «No».
	 *
	 * @param array $value Valor validado.
	 * @return string
	 */
	private static function text( array $value ) {
		$text = is_array( $value['value'] ) ? implode( ', ', $value['value'] ) : (string) $value['value'];
		return Kubo_Forms_Schema::is_checkbox( $value['type'] ) ? ( '1' === $text ? __( 'Yes', 'kubo-forms' ) : __( 'No', 'kubo-forms' ) ) : $text;
	}

	/**
	 * Manda un correo y apunta la entrega.
	 *
	 * @param int      $entry_id Envío.
	 * @param string   $channel  'email' (el aviso) o 'autoreply'.
	 * @param string[] $to       Destinatarios.
	 * @param string   $subject  Asunto.
	 * @param string   $body     Cuerpo.
	 * @param string[] $headers  Cabeceras.
	 * @param string   $relay    Si antes se probó el relé de Kubo Forms y no salió, por qué ('' si no se probó).
	 * @return bool
	 */
	private static function send( $entry_id, $channel, array $to, $subject, $body, array $headers, $relay = '' ) {
		$error    = '';
		$listener = function ( $wp_error ) use ( &$error ) {
			$error = $wp_error instanceof WP_Error ? $wp_error->get_error_message() : 'wp_mail failed';
		};
		add_action( 'wp_mail_failed', $listener );
		$sent = wp_mail( $to, $subject, $body, $headers );
		remove_action( 'wp_mail_failed', $listener );

		$note = $sent ? '' : ( '' !== $error ? $error : __( 'WordPress could not send the email (wp_mail returned false).', 'kubo-forms' ) );
		if ( '' !== $relay ) {
			$note = $sent
				/* translators: %s: why Kubo Forms did not deliver the notification */
				? sprintf( __( 'Kubo Forms did not deliver it: %s Sent through WordPress.', 'kubo-forms' ), $relay )
				/* translators: 1: why Kubo Forms did not deliver the notification; 2: the WordPress error */
				: sprintf( __( 'Kubo Forms did not deliver it: %1$s WordPress could not send it either: %2$s', 'kubo-forms' ), $relay, $note );
		}
		Kubo_Forms_Entries::record_delivery( $entry_id, $channel, implode( ', ', $to ), $sent ? 'sent' : 'failed', $note );
		return $sent;
	}

	/**
	 * El primer email válido que dejó el visitante, sin nombre (el relé solo admite la dirección).
	 *
	 * @param array $values Valores.
	 * @return string '' si no hay.
	 */
	private static function reply_email( array $values ) {
		foreach ( $values as $value ) {
			if ( 'email' === $value['type'] && is_string( $value['value'] ) && is_email( $value['value'] ) ) {
				return $value['value'];
			}
		}
		return '';
	}

	/**
	 * El Reply-To: el primer email válido que dejó el visitante, con su nombre si hay un campo `name`.
	 *
	 * @param array $values Valores.
	 * @return string '' si no hay.
	 */
	private static function reply_to( array $values ) {
		$email = '';
		$name  = '';
		foreach ( $values as $value ) {
			if ( '' === $email && 'email' === $value['type'] && is_string( $value['value'] ) && is_email( $value['value'] ) ) {
				$email = $value['value'];
			}
			if ( '' === $name && 'name' === $value['name'] && is_string( $value['value'] ) ) {
				$name = $value['value'];
			}
		}
		if ( '' === $email ) {
			return '';
		}
		$name = trim( str_replace( array( ',', '<', '>', '"' ), '', self::header_safe( $name ) ) );
		return '' === $name ? $email : sprintf( '"%s" <%s>', $name, $email );
	}

	/**
	 * Quita saltos de línea (lo que permite meter cabeceras nuevas).
	 *
	 * @param string $text Texto.
	 * @return string
	 */
	private static function header_safe( $text ) {
		return trim( preg_replace( '/[\r\n\t\0]+/', ' ', (string) $text ) );
	}
}
