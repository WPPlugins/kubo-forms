<?php
/**
 * Un envío: validar contra la definición guardada, guardar y avisar.
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Procesa un envío. Lo usan las dos puertas, la REST (con JavaScript) y el POST normal (sin él), con el mismo
 * resultado: `status` ('ok', 'invalid', 'expired', 'rate_limited'), `errors` (nombre del campo => texto) y,
 * si se guardó, `entry_id`.
 *
 * - **Solo vale la definición guardada** (`Kubo_Forms_Schema`): tipo, obligatorio y opciones salen de ahí. Del
 *   navegador solo se leen los valores, y solo los de campos que existen; lo demás se ignora.
 * - **El spam recibe la misma respuesta que un envío bueno** (como WPForms: al robot no se le dice qué falló),
 *   se guarda como `spam` con su motivo y no manda correos ni conexiones.
 * - **Se guarda antes de avisar**: si el correo falla, el envío sigue ahí y la entrega queda como fallida.
 * - **Un envío repetido** (mismo sello y mismos valores: el doble clic, o volver a enviar tras recargar) no crea
 *   otro: la clave `submission_key` es única.
 */
final class Kubo_Forms_Submission {

	const MAX_TEXT     = 1000;
	const MAX_TEXTAREA = 10000;

	/**
	 * Procesa un envío.
	 *
	 * @param WP_Post $form  Formulario publicado.
	 * @param array   $input `fields` (array de valores por nombre, sin barras), `stamp`, `page` (URL) y `files`
	 *                       (los archivos de la petición, de Kubo_Forms_Files::from_request(): ya comprobado que
	 *                       PHP los subió en esta petición).
	 * @return array
	 */
	public static function handle( WP_Post $form, array $input ) {
		$raw   = isset( $input['fields'] ) && is_array( $input['fields'] ) ? $input['fields'] : array();
		$stamp = isset( $input['stamp'] ) ? (string) $input['stamp'] : '';

		// Cerrado (0.4.0): a mano o pasada su fecha. Antes que nada: no se guarda ni se cuenta.
		if ( Kubo_Forms_Schema::is_closed( Kubo_Forms_Settings::options( $form ), time() ) ) {
			return self::result( 'closed', array(), 0, $form );
		}

		$stamp_status = Kubo_Forms_Stamp::check( $stamp, $form->ID );
		if ( 'expired' === $stamp_status ) {
			return self::result( 'expired', array(), 0, $form );
		}

		$spam_reason = '';
		if ( ! Kubo_Forms_Spam::trap_passed( $form, $raw ) ) {
			$spam_reason = 'honeypot';
		} elseif ( 'invalid' === $stamp_status ) {
			$spam_reason = 'stamp';
		} elseif ( 'too_fast' === $stamp_status ) {
			$spam_reason = 'time';
		}

		$files = isset( $input['files'] ) && is_array( $input['files'] ) ? $input['files'] : array();

		list( $values, $errors, $uploads ) = self::validate( Kubo_Forms_Schema::fields( $form ), $raw, $files, Kubo_Forms_Schema::sections( $form ) );

		if ( '' === $spam_reason && $errors ) {
			return self::result( 'invalid', $errors, 0, $form );
		}

		// Después de validar: un envío con errores no guarda nada, y contarlo dejaba fuera 10 minutos a quien se
		// equivocaba diez veces seguidas. El spam sí cuenta: se guarda.
		if ( ! Kubo_Forms_Spam::within_rate_limit() ) {
			return self::result( 'rate_limited', array(), 0, $form );
		}

		/**
		 * El punto de entrada de los antispam externos (SpamGuard, Akismet…). Reciben lo que decidió el antispam
		 * local y pueden marcar el envío como spam (`reason`, un motivo corto) y guardar con él lo que necesiten para
		 * aprender después (`meta`, por ejemplo `array( 'spamguard' => array( 'analysis_id' => … ) )`): cuando el
		 * dueño lo corrige, `kubo_forms_entry_status_changed` les dice el envío, y `Kubo_Forms_Entries::meta()` les
		 * devuelve lo que guardaron. Si `reason` ya trae algo, el local ya lo ha parado: no hace falta preguntar fuera.
		 *
		 * @param array   $check  `reason` ('' si no es spam) y `meta` (array).
		 * @param array   $values Valores validados: lista de name, label, type, value.
		 * @param WP_Post $form   Formulario.
		 */
		$check       = apply_filters( 'kubo_forms_spam_check', array( 'reason' => $spam_reason, 'meta' => array() ), $values, $form );
		$check       = is_array( $check ) ? $check : array();
		$spam_reason = substr( sanitize_key( isset( $check['reason'] ) ? (string) $check['reason'] : $spam_reason ), 0, 20 );
		$meta        = isset( $check['meta'] ) && is_array( $check['meta'] ) ? $check['meta'] : array();

		// El cuestionario (0.5.0): la nota la pone el servidor, con lo validado y antes de recortar el spam. Para quien
		// envía sale siempre, también en el spam y en lo repetido: para él, todo es un envío correcto.
		$quiz  = Kubo_Forms_Settings::options( $form )['quiz'];
		$grade = $quiz['enabled'] ? Kubo_Forms_Schema::grade( Kubo_Forms_Schema::fields( $form ), $values ) : null;

		if ( '' !== $spam_reason ) {
			// Por encima del tope de la hora, el spam no se guarda; para el robot, todo va bien, como siempre.
			if ( ! Kubo_Forms_Spam::spam_within_hourly_cap() ) {
				return self::with_grade( self::result( 'ok', array(), 0, $form ), $form, $grade );
			}
			// Y se guarda recortado: un robot manda los 10.000 caracteres de un mensaje en cada envío.
			$values = self::trim_spam( $values );
		}

		// Los archivos solo se guardan de un envío bueno: de un spam o de uno con errores no queda nada en el disco.
		$stored = array();
		if ( '' === $spam_reason ) {
			foreach ( $uploads as $name => $upload ) {
				$saved = Kubo_Forms_Files::store( $upload['field'], $upload['file'], $upload['check'] );
				if ( null === $saved ) {
					Kubo_Forms_Files::delete( $stored );
					return self::result( 'invalid', array( $name => __( 'The file could not be saved. Please try again.', 'kubo-forms' ) ), 0, $form );
				}
				$stored[ $name ] = $saved;
			}
		}
		// Después del antispam externo: lo suyo no puede pisar dónde están los archivos ni la nota.
		unset( $meta['files'], $meta['quiz'] );
		if ( $stored ) {
			$meta['files'] = $stored;
		}
		if ( $grade ) {
			$meta['quiz'] = $grade;
			if ( 'manual' !== $quiz['release'] ) {
				// La ve al enviar: ya está publicada, y mandar las notas después no se la vuelve a mandar.
				$meta['quiz_released'] = array( 'at' => gmdate( 'Y-m-d H:i:s' ) );
			}
		}

		$key = hash( 'sha256', $form->ID . '|' . $stamp . '|' . wp_json_encode( $raw ) . '|' . wp_json_encode( wp_list_pluck( $stored, 'size' ) ) );
		$id  = Kubo_Forms_Entries::insert(
			array(
				'form_id'        => $form->ID,
				'status'         => '' === $spam_reason ? 'new' : 'spam',
				'spam_reason'    => '' === $spam_reason ? null : $spam_reason,
				'submission_key' => $key,
				'fields'         => $values,
				'consent'        => self::consent( Kubo_Forms_Schema::fields( $form ), $values ),
				'page_url'       => self::page_url( isset( $input['page'] ) ? (string) $input['page'] : '' ),
				'meta'           => $meta,
			)
		);
		if ( ! $id && $stored ) {
			// Repetido (el mismo envío dos veces): el primero ya tiene sus archivos.
			Kubo_Forms_Files::delete( $stored );
		}

		if ( $id && '' === $spam_reason ) {
			Kubo_Forms_Mail::notify( $form, $id, $values );
			Kubo_Forms_Mail::autoreply( $form, $id, $values );
			// La copia para quien la pide (0.4.0): solo con la casilla marcada, y con sus topes.
			if ( ! empty( $input['copy'] ) && Kubo_Forms_Settings::options( $form )['copy'] ) {
				Kubo_Forms_Mail::copy( $form, $id, $values );
			}

			/**
			 * Un envío válido guardado. Aquí se enganchan las conexiones (Kubo CRM, Kubo Mail, webhooks).
			 *
			 * @param int     $entry_id Id del envío.
			 * @param WP_Post $form     Formulario.
			 * @param array   $values   Valores: lista de name, label, type, value.
			 */
			do_action( 'kubo_forms_entry_saved', $id, $form, $values );
		}

		// Spam, repetido (insert() da 0) o guardado: para quien envía, todo es un envío correcto.
		return self::with_grade( self::result( 'ok', array(), $id, $form ), $form, $grade );
	}

	/**
	 * Añade al resultado la nota de un cuestionario: lo que ve quien contesta (Kubo_Forms_Schema::quiz_view()) si se
	 * enseña al enviar, o que le llegará por email si la publica quien edita. Sin cuestionario, nada.
	 *
	 * @param array      $result Resultado.
	 * @param WP_Post    $form   Formulario.
	 * @param array|null $grade  Nota (Kubo_Forms_Schema::grade()).
	 * @return array
	 */
	private static function with_grade( array $result, WP_Post $form, $grade ) {
		if ( null === $grade ) {
			return $result;
		}
		$quiz           = Kubo_Forms_Settings::options( $form )['quiz'];
		$result['quiz'] = 'manual' === $quiz['release']
			? array( 'pending' => true )
			: Kubo_Forms_Schema::quiz_view( Kubo_Forms_Schema::fields( $form ), $grade, $quiz ) + array( 'grade' => $grade );
		return $result;
	}

	/**
	 * Valida y limpia los valores contra la definición.
	 *
	 * **Las secciones se recorren como las recorre quien contesta** (0.3.0): desde la primera, cada una lleva a la
	 * siguiente, a la que diga su última pregunta con saltos contestada o a la que diga la sección, y lo que queda en
	 * una sección saltada no se valida, no es obligatorio y no se guarda, como un campo oculto. Sin JavaScript se ven
	 * todas y llega todo: quien decide la ruta es esto.
	 *
	 * @param array $fields   Campos de la definición.
	 * @param array $raw      Valores recibidos por nombre.
	 * @param array $files    Archivos recibidos por nombre (Kubo_Forms_Files::from_request()).
	 * @param array $sections Secciones de la definición (Kubo_Forms_Schema::sections()); sin ellas, una sola.
	 * @return array Lista [ valores, errores, archivos ]. Valores: name, label, type, value (texto o lista de
	 *               textos; en un archivo, su nombre). Archivos: los que valen, por nombre, con field, file y check.
	 */
	public static function validate( array $fields, array $raw, array $files = array(), array $sections = array() ) {
		$values  = array();
		$errors  = array();
		$seen    = array();
		$uploads = array();
		$active  = 0;
		$pending = '';
		foreach ( $fields as $field ) {
			$name    = $field['name'];
			$section = isset( $field['section'] ) ? (int) $field['section'] : 0;
			while ( $active >= 0 && $section > $active ) {
				$active  = Kubo_Forms_Schema::next_section( $sections, $active, '' !== $pending ? $pending : ( isset( $sections[ $active ] ) ? $sections[ $active ]['next'] : 'next' ) );
				$pending = '';
			}
			// Un campo que no se ve por su lógica condicional, o de una sección que se ha saltado, no se valida ni se
			// guarda, traiga lo que traiga: sin JavaScript se pueden mandar todos, y una casilla obligatoria oculta no
			// puede impedir el envío.
			if ( $section !== $active || ! Kubo_Forms_Schema::visible( $field, $seen ) ) {
				$seen[ $name ] = '';
				continue;
			}
			if ( 'file' === $field['type'] ) {
				$file  = isset( $files[ $name ] ) ? $files[ $name ] : null;
				$check = Kubo_Forms_Files::check( $field, $file );
				if ( $check['empty'] && $field['required'] ) {
					$errors[ $name ] = __( 'Please choose a file.', 'kubo-forms' );
				} elseif ( '' !== $check['error'] ) {
					$errors[ $name ] = $check['error'];
				} elseif ( ! $check['empty'] ) {
					$uploads[ $name ] = array(
						'field' => $field,
						'file'  => $file,
						'check' => $check,
					);
				}
				$value         = $check['empty'] ? '' : Kubo_Forms_Files::display_name( $file['name'] );
				$seen[ $name ] = $value;
				$values[]      = array(
					'name'  => $name,
					'label' => wp_strip_all_tags( $field['label'] ),
					'type'  => 'file',
					'value' => $value,
				);
				continue;
			}
			$given         = array_key_exists( $name, $raw ) ? $raw[ $name ] : null;
			$value         = self::clean( $field, $given );
			$seen[ $name ] = $value;
			$empty         = '' === $value || array() === $value;
			$jump          = Kubo_Forms_Schema::jump_target( $field, $value );
			if ( '' !== $jump ) {
				// La última pregunta con saltos contestada de la sección decide adónde se va.
				$pending = $jump;
			}

			if ( $empty ) {
				if ( $field['required'] ) {
					$errors[ $name ] = 'consent' === $field['type'] ? __( 'You need to accept this to send the form.', 'kubo-forms' ) : __( 'This field is required.', 'kubo-forms' );
				}
			} else {
				$error = self::check( $field, $value, $given );
				if ( '' !== $error ) {
					$errors[ $name ] = $error;
				}
			}

			$values[] = array(
				'name'  => $name,
				'label' => wp_strip_all_tags( $field['label'] ),
				'type'  => $field['type'],
				'value' => $value,
			);
		}
		return array( $values, $errors, $uploads );
	}

	/**
	 * El valor limpio de un campo (sin validar todavía).
	 *
	 * @param array $field Campo.
	 * @param mixed $given Lo recibido.
	 * @return string|string[]
	 */
	private static function clean( array $field, $given ) {
		if ( 'checkbox' === $field['type'] ) {
			$list = is_array( $given ) ? $given : array();
			$out  = array();
			foreach ( array_slice( $list, 0, count( $field['options'] ) + 1 ) as $item ) {
				if ( is_string( $item ) && '' !== trim( $item ) ) {
					$out[] = sanitize_text_field( $item );
				}
			}
			return array_values( array_unique( $out ) );
		}
		if ( ! is_string( $given ) ) {
			return '';
		}
		if ( Kubo_Forms_Schema::is_checkbox( $field['type'] ) ) {
			return '1' === $given ? '1' : '';
		}
		if ( 'textarea' === $field['type'] ) {
			return trim( self::cut( sanitize_textarea_field( $given ), self::MAX_TEXTAREA ) );
		}
		return trim( self::cut( sanitize_text_field( $given ), self::MAX_TEXT ) );
	}

	/**
	 * Comprueba el formato de un valor no vacío.
	 *
	 * @param array           $field Campo.
	 * @param string|string[] $value Valor limpio.
	 * @param mixed           $given Lo recibido (para saber si se recortó algo).
	 * @return string Error, o '' si vale.
	 */
	private static function check( array $field, $value, $given ) {
		switch ( $field['type'] ) {
			case 'email':
				return is_email( $value ) ? '' : __( 'Enter a valid email address.', 'kubo-forms' );
			case 'tel':
				$digits = preg_replace( '/\D/', '', $value );
				return preg_match( '/^\+?[0-9 ().\-]{6,25}$/', $value ) && strlen( $digits ) >= 6 && strlen( $digits ) <= 15
					? '' : __( 'Enter a valid phone number.', 'kubo-forms' );
			case 'number':
				return is_numeric( $value ) ? self::check_rules( $field, $value ) : __( 'Enter a number.', 'kubo-forms' );
			case 'url':
				$scheme = wp_parse_url( $value, PHP_URL_SCHEME );
				return in_array( $scheme, array( 'http', 'https' ), true ) && filter_var( $value, FILTER_VALIDATE_URL ) ? '' : __( 'Enter a full web address, starting with https://', 'kubo-forms' );
			case 'date':
				$parts = explode( '-', $value );
				return 3 === count( $parts ) && checkdate( (int) $parts[1], (int) $parts[2], (int) $parts[0] ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value )
					? '' : __( 'Enter a valid date.', 'kubo-forms' );
			case 'select':
			case 'radio':
				return in_array( $value, $field['options'], true ) ? '' : __( 'Choose one of the options.', 'kubo-forms' );
			case 'checkbox':
				return array_diff( $value, $field['options'] ) || ( is_array( $given ) && count( $given ) > count( $field['options'] ) )
					? __( 'Choose from the options.', 'kubo-forms' ) : '';
			case 'text':
			case 'textarea':
				return self::check_rules( $field, $value );
		}
		return '';
	}

	/**
	 * La validación de la respuesta que eligió quien edita (0.4.0): longitud, rango y patrón fijo. Después de la del
	 * tipo: un número que no es un número ya ha dicho «Escribe un número».
	 *
	 * @param array  $field Campo.
	 * @param string $value Valor limpio, no vacío.
	 * @return string Error, o '' si vale.
	 */
	private static function check_rules( array $field, $value ) {
		$rules = isset( $field['validation'] ) ? $field['validation'] : array();
		if ( ! $rules ) {
			return '';
		}
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : strlen( $value );
		if ( $rules['min_length'] > 0 && $length < $rules['min_length'] ) {
			/* translators: %d: minimum number of characters */
			return sprintf( _n( 'Enter at least %d character.', 'Enter at least %d characters.', $rules['min_length'], 'kubo-forms' ), $rules['min_length'] );
		}
		if ( $rules['max_length'] > 0 && $length > $rules['max_length'] ) {
			/* translators: %d: maximum number of characters */
			return sprintf( _n( 'Enter at most %d character.', 'Enter at most %d characters.', $rules['max_length'], 'kubo-forms' ), $rules['max_length'] );
		}
		if ( '' !== $rules['min'] && (float) $value < (float) $rules['min'] ) {
			/* translators: %s: the smallest number allowed */
			return sprintf( __( 'Enter a number of at least %s.', 'kubo-forms' ), $rules['min'] );
		}
		if ( '' !== $rules['max'] && (float) $value > (float) $rules['max'] ) {
			/* translators: %s: the largest number allowed */
			return sprintf( __( 'Enter a number of at most %s.', 'kubo-forms' ), $rules['max'] );
		}
		if ( '' !== $rules['pattern'] && ! Kubo_Forms_Schema::pattern_ok( $rules['pattern'], $value ) ) {
			return self::pattern_message( $rules['pattern'] );
		}
		return '';
	}

	/**
	 * Lo que se dice cuando una respuesta no cumple su patrón.
	 *
	 * @param string $pattern Uno de Kubo_Forms_Schema::PATTERNS.
	 * @return string
	 */
	public static function pattern_message( $pattern ) {
		$messages = array(
			'digits'         => __( 'Use digits only.', 'kubo-forms' ),
			'letters'        => __( 'Use letters only.', 'kubo-forms' ),
			'alphanumeric'   => __( 'Use only letters and digits, without spaces.', 'kubo-forms' ),
			'postal_code_es' => __( 'Enter a five-digit Spanish postcode.', 'kubo-forms' ),
			'nif_es'         => __( 'Enter a valid DNI or NIE, with its letter.', 'kubo-forms' ),
		);
		return isset( $messages[ $pattern ] ) ? $messages[ $pattern ] : '';
	}

	/**
	 * La prueba de cada aceptación marcada: el texto exacto que vio la persona (el de la definición guardada, no
	 * el que diga el navegador) y la hora.
	 *
	 * @param array $fields Campos.
	 * @param array $values Valores validados.
	 * @return array
	 */
	private static function consent( array $fields, array $values ) {
		// Por nombre, no por posición: validate() se salta los campos ocultos por la lógica condicional, y con un
		// oculto antes de la casilla el índice de $values apuntaba a otro campo y se guardaba su etiqueta.
		$by_name = array_column( $fields, null, 'name' );
		$given   = array();
		foreach ( $values as $value ) {
			if ( Kubo_Forms_Schema::is_checkbox( $value['type'] ) && '1' === $value['value'] && isset( $by_name[ $value['name'] ] ) ) {
				$given[ $value['name'] ] = array(
					'text'        => $by_name[ $value['name'] ]['label'],
					'accepted_at' => gmdate( 'c' ),
					'kind'        => $value['type'],
				);
			}
		}
		return $given;
	}

	/**
	 * Los valores de un spam, cada uno cortado a `Kubo_Forms_Spam::SPAM_VALUE_MAX` caracteres.
	 *
	 * @param array $values Valores validados.
	 * @return array
	 */
	private static function trim_spam( array $values ) {
		foreach ( $values as $i => $value ) {
			if ( is_string( $value['value'] ) ) {
				$values[ $i ]['value'] = self::cut( $value['value'], Kubo_Forms_Spam::SPAM_VALUE_MAX );
			} elseif ( is_array( $value['value'] ) ) {
				$values[ $i ]['value'] = array_map(
					function ( $item ) {
						return self::cut( (string) $item, Kubo_Forms_Spam::SPAM_VALUE_MAX );
					},
					$value['value']
				);
			}
		}
		return $values;
	}

	/**
	 * La página desde la que se envió: solo si es de este sitio.
	 *
	 * @param string $url URL recibida.
	 * @return string
	 */
	private static function page_url( $url ) {
		$url = esc_url_raw( self::cut( $url, 2000 ), array( 'http', 'https' ) );
		return '' !== $url && wp_parse_url( $url, PHP_URL_HOST ) === wp_parse_url( home_url(), PHP_URL_HOST ) ? $url : '';
	}

	/**
	 * Corta un texto a un número de caracteres sin partir uno de varios bytes.
	 *
	 * @param string $text  Texto.
	 * @param int    $limit Caracteres.
	 * @return string
	 */
	private static function cut( $text, $limit ) {
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit ) : substr( $text, 0, $limit );
	}

	/**
	 * El mensaje para quien envía, según el resultado.
	 *
	 * @param string       $status Estado.
	 * @param WP_Post|null $form   Formulario, para el filtro.
	 * @return string
	 */
	public static function message( $status, $form = null ) {
		$messages = array(
			'ok'           => __( 'Thank you. We have received your message.', 'kubo-forms' ),
			'invalid'      => __( 'Please check the fields marked below.', 'kubo-forms' ),
			'expired'      => __( 'This form had been open for too long. Please send it again.', 'kubo-forms' ),
			'rate_limited' => __( 'Too many submissions in a short time. Please wait a few minutes and try again.', 'kubo-forms' ),
			'closed'       => __( 'This form is closed and is not accepting responses.', 'kubo-forms' ),
		);

		/**
		 * El mensaje para quien envía un formulario.
		 *
		 * @param string       $message Texto.
		 * @param string       $status  'ok', 'invalid', 'expired', 'rate_limited' o 'closed'.
		 * @param WP_Post|null $form    Formulario.
		 */
		$message = $messages[ $status ];
		if ( 'ok' === $status && $form instanceof WP_Post ) {
			$own     = Kubo_Forms_Settings::form( $form )['success_message'];
			$message = '' !== $own ? $own : $message;
		}
		if ( 'closed' === $status && $form instanceof WP_Post ) {
			$own     = Kubo_Forms_Settings::options( $form )['closed_message'];
			$message = '' !== $own ? $own : $message;
		}
		return (string) apply_filters( 'kubo_forms_message', $message, $status, $form );
	}

	/**
	 * El resultado, con el mensaje para quien envía.
	 *
	 * @param string $status   Estado.
	 * @param array  $errors   Errores por campo.
	 * @param int    $entry_id Id guardado (0 si no).
	 * @param mixed  $form     Formulario: el mensaje de enviado puede ser el suyo (sin él, la REST respondía el genérico).
	 * @return array
	 */
	private static function result( $status, array $errors = array(), $entry_id = 0, $form = null ) {
		return array(
			'status'   => $status,
			'message'  => self::message( $status, $form instanceof WP_Post ? $form : null ),
			'errors'   => $errors,
			'entry_id' => (int) $entry_id,
			// Adónde ir tras enviar ('' para quedarse con el mensaje). También al spam: para quien envía, todo va bien.
			'redirect' => 'ok' === $status && $form instanceof WP_Post ? Kubo_Forms_Settings::redirect_url( $form ) : '',
		);
	}
}
