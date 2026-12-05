<?php
/**
 * La definición de un formulario: sus campos, leídos de los bloques guardados.
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lee los campos de un formulario de su `post_content` (los bloques `kubo-forms/*` que guardó el editor).
 *
 * **Es la única fuente de la configuración de un campo**: el render la usa para pintar y el envío
 * para validar. Lo que mande el navegador (tipo, obligatorio, opciones, destinatarios…) no se lee nunca: en
 * Forminator, falsificar la configuración del campo de subida desde el cliente permitió subir ficheros
 * ejecutables (agosto de 2026, `research_notes/…/02_quejas_y_seguridad.md`).
 *
 * Cada campo sale normalizado: nombre único y seguro (`[a-z0-9_]`, máx. 40), tipo de una lista cerrada,
 * opciones como texto plano. Un nombre repetido recibe un sufijo (`email_2`) en vez de pisar al primero.
 */
final class Kubo_Forms_Schema {

	/** Los bloques que son campos, y el tipo que da cada uno si no lo dice su atributo. */
	const FIELD_BLOCKS = array(
		'kubo-forms/input'      => 'text',
		'kubo-forms/textarea'   => 'textarea',
		'kubo-forms/choice'     => 'select',
		'kubo-forms/consent'    => 'consent',
		'kubo-forms/newsletter' => 'newsletter',
		'kubo-forms/file'       => 'file',
	);

	/**
	 * El `fieldName` por defecto de cada bloque, el mismo `default` que su `block.json`. El editor no guarda en el
	 * contenido un atributo que vale lo que su `default`, así que una casilla de newsletter insertada desde el
	 * insertador llegaba sin `fieldName` y el nombre salía de la etiqueta («i_want_to_receive_news_…»). Una prueba
	 * comprueba que esta lista y los `block.json` dicen lo mismo.
	 */
	const DEFAULT_FIELD_NAMES = array(
		'kubo-forms/newsletter' => 'newsletter',
	);

	/**
	 * Si un tipo es una casilla suelta de sí o no (la aceptación y la newsletter): su valor es '1' o '', su
	 * etiqueta admite un enlace, se enseña como «Sí»/«No» y lo que dice se guarda como prueba con el envío.
	 *
	 * @param string $type Tipo.
	 * @return bool
	 */
	public static function is_checkbox( $type ) {
		return 'consent' === $type || 'newsletter' === $type;
	}

	/** Los tipos de `kubo-forms/input`. */
	const INPUT_TYPES = array( 'text', 'email', 'tel', 'number', 'url', 'date' );

	/** Cómo se pinta `kubo-forms/choice`. */
	const CHOICE_DISPLAYS = array( 'select', 'radio', 'checkbox' );

	const MAX_FIELDS  = 100;
	const MAX_OPTIONS = 200;

	/** La lógica condicional: cómo se compara y cuántas reglas tiene un campo como mucho. */
	const CONDITION_OPS = array( 'is', 'is_not', 'contains', 'not_contains', 'empty', 'not_empty' );
	const MAX_RULES     = 10;

	/**
	 * Las secciones (0.3.0): el bloque que corta el formulario en páginas, como las secciones de Google Forms. Solo
	 * cuenta en el primer nivel del formulario (no dentro de columnas ni grupos) y como mucho `MAX_SECTIONS`.
	 */
	const SECTION_BLOCK = 'kubo-forms/section';
	const MAX_SECTIONS  = 50;

	/**
	 * Los destinos de un salto: la sección siguiente, enviar el formulario o el id de una sección de más adelante.
	 * Los saltos solo van hacia delante: hacia atrás no hay bucles que recorrer, y la lógica condicional (que solo
	 * mira los campos de antes) sigue diciendo lo mismo en el servidor y en la página.
	 */
	const JUMP_NEXT   = 'next';
	const JUMP_SUBMIT = 'submit';

	/**
	 * Los patrones de una respuesta corta (0.4.0): una lista fija, nunca una expresión regular que escriba quien
	 * edita. Una expresión del usuario se ejecutaría con retroceso en PCRE (y en el navegador), y una mal hecha para
	 * el envío de todos o, con `pcre.backtrack_limit`, falla sin decir nada; además PCRE y JavaScript no la leen igual.
	 * Cada patrón de aquí se comprueba en tiempo lineal (`pattern_ok()`).
	 */
	const PATTERNS = array( 'digits', 'letters', 'alphanumeric', 'postal_code_es', 'nif_es' );

	/**
	 * El modo cuestionario (0.5.0): las preguntas que se corrigen solas (opción única, varias opciones, desplegable y
	 * respuesta corta), cuántas respuestas aceptadas puede tener una respuesta corta y los puntos de una pregunta.
	 * **Las respuestas correctas y los mensajes no salen nunca en la página**: corrige el servidor, al recibir.
	 */
	const QUIZ_TYPES  = array( 'radio', 'select', 'checkbox', 'text' );
	const MAX_ANSWERS = 20;
	const MAX_POINTS  = 100;

	/**
	 * Caché por petición: id del formulario => campos.
	 *
	 * @var array<int, array>
	 */
	private static $cache = array();

	/**
	 * Los campos de un formulario, en orden.
	 *
	 * @param WP_Post $form El formulario.
	 * @return array<int, array> Cada uno con name, type, label, required, help, placeholder, options, rows, autocomplete, conditions,
	 *                           file_types, max_size y kubo_mail_list.
	 */
	public static function fields( WP_Post $form ) {
		return self::definition( $form )['fields'];
	}

	/**
	 * Las secciones de un formulario, en orden: la primera (sin bloque, `id` vacío) y una por cada bloque de sección.
	 * Cada una con id, title, description y next (adónde se va al terminarla: 'next', 'submit' o el id de otra). Un
	 * formulario sin bloques de sección tiene una sola. Cada campo dice la suya en `section` (su índice aquí).
	 *
	 * @param WP_Post $form El formulario.
	 * @return array<int, array>
	 */
	public static function sections( WP_Post $form ) {
		return self::definition( $form )['sections'];
	}

	/**
	 * Los campos y las secciones, de una pasada y con caché.
	 *
	 * @param WP_Post $form El formulario.
	 * @return array fields y sections.
	 */
	private static function definition( WP_Post $form ) {
		if ( isset( self::$cache[ $form->ID ] ) ) {
			return self::$cache[ $form->ID ];
		}
		$fields   = array();
		$used     = array();
		$sections = array( self::first_section() );
		// Los dos destinos fijos de un salto no pueden ser el id de una sección.
		$ids = array(
			self::JUMP_NEXT   => true,
			self::JUMP_SUBMIT => true,
		);
		self::collect( parse_blocks( $form->post_content ), $fields, $used, $sections, $ids, 0 );
		self::$cache[ $form->ID ] = array(
			'fields'   => $fields,
			'sections' => $sections,
		);
		return self::$cache[ $form->ID ];
	}

	/**
	 * La primera sección, la que empieza el formulario sin bloque de sección.
	 *
	 * @return array
	 */
	private static function first_section() {
		return array(
			'id'          => '',
			'title'       => '',
			'description' => '',
			'next'        => self::JUMP_NEXT,
		);
	}

	/**
	 * Un campo normalizado a partir de los atributos de su bloque, sin nombre único todavía. Lo usan también los
	 * render de cada bloque, para pintar exactamente lo que validará el servidor.
	 *
	 * @param string $block_name Nombre del bloque.
	 * @param array  $attrs      Atributos guardados.
	 * @return array|null Null si el bloque no es un campo.
	 */
	public static function normalize( $block_name, array $attrs ) {
		if ( ! isset( self::FIELD_BLOCKS[ $block_name ] ) ) {
			return null;
		}
		$type = self::FIELD_BLOCKS[ $block_name ];
		if ( 'kubo-forms/input' === $block_name ) {
			$asked = isset( $attrs['type'] ) ? (string) $attrs['type'] : 'text';
			$type  = in_array( $asked, self::INPUT_TYPES, true ) ? $asked : 'text';
		}
		$display = 'select';
		if ( 'kubo-forms/choice' === $block_name ) {
			$asked   = isset( $attrs['display'] ) ? (string) $attrs['display'] : 'select';
			$display = in_array( $asked, self::CHOICE_DISPLAYS, true ) ? $asked : 'select';
			$type    = $display;
		}

		$label = isset( $attrs['label'] ) ? (string) $attrs['label'] : '';
		// La etiqueta de la casilla de aceptación admite un enlace (a la política de privacidad); las demás, texto.
		$label = self::is_checkbox( $type )
			? wp_kses( $label, array( 'a' => array( 'href' => true, 'target' => true, 'rel' => true ), 'strong' => array(), 'em' => array() ) )
			: sanitize_text_field( wp_strip_all_tags( $label ) );

		$options = array();
		if ( 'kubo-forms/choice' === $block_name && isset( $attrs['options'] ) && is_array( $attrs['options'] ) ) {
			foreach ( array_slice( $attrs['options'], 0, self::MAX_OPTIONS ) as $option ) {
				$option = sanitize_text_field( (string) $option );
				if ( '' !== $option && ! in_array( $option, $options, true ) ) {
					$options[] = $option;
				}
			}
		}

		$rows = isset( $attrs['rows'] ) ? (int) $attrs['rows'] : 5;

		return array(
			'block'          => $block_name,
			'name'           => self::safe_name( isset( $attrs['fieldName'] ) ? (string) $attrs['fieldName'] : ( self::DEFAULT_FIELD_NAMES[ $block_name ] ?? '' ), $label ),
			'type'           => $type,
			'label'          => $label,
			// La aceptación es obligatoria salvo que se diga lo contrario; la newsletter no lo es nunca, diga lo que
			// diga el bloque: suscribir a alguien no puede ser condición para escribir (RGPD, art. 7.4).
			'required'       => 'newsletter' === $type ? false : ( 'consent' === $type ? ( ! isset( $attrs['required'] ) || (bool) $attrs['required'] ) : ! empty( $attrs['required'] ) ),
			'help'           => isset( $attrs['help'] ) ? sanitize_text_field( (string) $attrs['help'] ) : '',
			'placeholder'    => isset( $attrs['placeholder'] ) ? sanitize_text_field( (string) $attrs['placeholder'] ) : '',
			'options'        => $options,
			'rows'           => max( 2, min( 20, $rows ) ),
			'autocomplete'   => self::autocomplete( $type, isset( $attrs['autocomplete'] ) ? (string) $attrs['autocomplete'] : '' ),
			'conditions'     => self::conditions( isset( $attrs['conditions'] ) ? $attrs['conditions'] : null ),
			// Los archivos (kubo-forms/file): los grupos de tipos de una lista cerrada (Kubo_Forms_Files) y el tamaño
			// máximo de los que se ofrecen. Lo que no esté en la lista no se admite.
			'file_types'     => 'file' === $type ? self::file_types( isset( $attrs['fileTypes'] ) ? $attrs['fileTypes'] : null ) : array(),
			'max_size'       => 'file' === $type && isset( $attrs['maxSize'] ) && in_array( (int) $attrs['maxSize'], Kubo_Forms_Files::SIZES, true ) ? (int) $attrs['maxSize'] : Kubo_Forms_Files::DEFAULT_SIZE,
			// La newsletter (0.2.2): el id de la lista de Kubo Mail elegida en el bloque, o '' (la de Ajustes de Kubo
			// Mail). Sale de aquí, del formulario guardado, nunca de lo que mande el navegador.
			'kubo_mail_list' => 'newsletter' === $type ? self::list_id( isset( $attrs['kuboMailList'] ) ? $attrs['kuboMailList'] : '' ) : '',
			// Ir a una sección según la respuesta (0.3.0): solo en una opción única o un desplegable, como en Google Forms.
			'jumps'          => 'radio' === $type || 'select' === $type ? self::jumps( isset( $attrs['jumps'] ) ? $attrs['jumps'] : null, $options ) : array(),
			// La validación de la respuesta (0.4.0): longitud en el texto y el párrafo, rango en el número y un patrón fijo
			// en el texto.
			'validation'     => self::validation( $type, isset( $attrs['validation'] ) ? $attrs['validation'] : null ),
			// El cuestionario (0.5.0): la respuesta correcta, los puntos y los mensajes. Solo los lee el servidor.
			'quiz'           => self::quiz( $type, isset( $attrs['quiz'] ) ? $attrs['quiz'] : null, $options ),
		);
	}

	/**
	 * Lo del cuestionario de una pregunta, limpio: `answers` (las respuestas correctas: en las opciones, solo las que
	 * existen, una en la opción única y el desplegable y las que haga falta en varias opciones; en la respuesta corta,
	 * hasta `MAX_ANSWERS` aceptadas), `points` (de 0 a `MAX_POINTS`, 1 si no se dice y 0 sin respuesta correcta) y los
	 * mensajes de si acierta (`correct`) y si falla (`incorrect`). En los demás tipos, todo vacío.
	 *
	 * @param string   $type    Tipo del campo.
	 * @param mixed    $given   Lo guardado en el bloque.
	 * @param string[] $options Las opciones ya limpias.
	 * @return array
	 */
	public static function quiz( $type, $given, array $options ) {
		$given = is_array( $given ) ? $given : array();
		$out   = array(
			'points'    => 0,
			'answers'   => array(),
			'correct'   => '',
			'incorrect' => '',
		);
		if ( ! in_array( $type, self::QUIZ_TYPES, true ) ) {
			return $out;
		}
		$text = 'text' === $type;
		$list = isset( $given['answers'] ) && is_array( $given['answers'] ) ? array_values( $given['answers'] ) : array();
		$seen = array();
		foreach ( array_slice( $list, 0, $text ? self::MAX_ANSWERS : self::MAX_OPTIONS ) as $answer ) {
			if ( ! is_string( $answer ) ) {
				continue;
			}
			$answer = $text ? trim( self::cut( sanitize_text_field( $answer ), 200 ) ) : sanitize_text_field( $answer );
			$key    = $text ? self::answer_key( $answer ) : $answer;
			if ( '' === $key || isset( $seen[ $key ] ) || ( ! $text && ! in_array( $answer, $options, true ) ) ) {
				continue;
			}
			$seen[ $key ]     = true;
			$out['answers'][] = $answer;
		}
		if ( 'radio' === $type || 'select' === $type ) {
			$out['answers'] = array_slice( $out['answers'], 0, 1 );
		}
		if ( $out['answers'] ) {
			$out['points'] = isset( $given['points'] ) ? max( 0, min( self::MAX_POINTS, (int) $given['points'] ) ) : 1;
		}
		foreach ( array( 'correct', 'incorrect' ) as $key ) {
			$out[ $key ] = isset( $given[ $key ] ) && is_string( $given[ $key ] ) ? self::cut( sanitize_textarea_field( $given[ $key ] ), 500 ) : '';
		}
		return $out;
	}

	/**
	 * Una respuesta corta como se compara: sin distinguir mayúsculas, sin los espacios de los lados y con los de dentro
	 * de uno en uno («  Gran   Vía » es «gran vía»).
	 *
	 * @param string $text Texto.
	 * @return string
	 */
	public static function answer_key( $text ) {
		return self::lower( trim( (string) preg_replace( '/[ \t\r\n]+/', ' ', $text ) ) );
	}

	/**
	 * Si una respuesta es la correcta: en la respuesta corta, una de las aceptadas; en varias opciones, exactamente las
	 * correctas (ni una de más ni una de menos); en las demás, la correcta. Sin contestar, no.
	 *
	 * @param array $field Campo.
	 * @param mixed $value Valor limpio.
	 * @return bool
	 */
	public static function answer_right( array $field, $value ) {
		$answers = isset( $field['quiz']['answers'] ) ? $field['quiz']['answers'] : array();
		if ( 'checkbox' === $field['type'] ) {
			if ( ! is_array( $value ) || count( $value ) !== count( $answers ) ) {
				return false;
			}
			return ! array_diff( $answers, $value ) && ! array_diff( $value, $answers );
		}
		if ( ! is_string( $value ) || '' === $value ) {
			return false;
		}
		if ( 'text' === $field['type'] ) {
			return in_array( self::answer_key( $value ), array_map( array( __CLASS__, 'answer_key' ), $answers ), true );
		}
		return in_array( $value, $answers, true );
	}

	/**
	 * La nota de un envío: las preguntas con respuesta correcta a las que ha llegado quien contesta (las de una sección
	 * saltada o que no se ven no cuentan, ni para la nota ni para el total), cada una con sus puntos si acierta.
	 *
	 * @param array $fields Campos.
	 * @param array $values Valores validados (Kubo_Forms_Submission::validate()): name, label, type, value.
	 * @return array score, total e items (name, points, earned, correct).
	 */
	public static function grade( array $fields, array $values ) {
		$by = array();
		foreach ( $values as $value ) {
			$by[ $value['name'] ] = $value['value'];
		}
		$out = array(
			'score' => 0,
			'total' => 0,
			'items' => array(),
		);
		foreach ( $fields as $field ) {
			if ( empty( $field['quiz']['answers'] ) || ! array_key_exists( $field['name'], $by ) ) {
				continue;
			}
			$right          = self::answer_right( $field, $by[ $field['name'] ] );
			$points         = (int) $field['quiz']['points'];
			$earned         = $right ? $points : 0;
			$out['score']  += $earned;
			$out['total']  += $points;
			$out['items'][] = array(
				'name'    => $field['name'],
				'points'  => $points,
				'earned'  => $earned,
				'correct' => $right,
			);
		}
		return $out;
	}

	/**
	 * Lo que ve quien contesta de su nota, según los ajustes del cuestionario: la nota siempre; cada pregunta (si ha
	 * acertado y su mensaje) solo con `show_missed`; sus puntos con `show_points`; y la respuesta correcta de las que
	 * ha fallado con `show_correct`. Una pregunta que ya no está en el formulario no sale.
	 *
	 * @param array $fields  Campos (del formulario de ahora).
	 * @param array $grade   La nota de grade().
	 * @param array $options Ajustes del cuestionario (options()['quiz']).
	 * @return array score, total e items (label, correct, feedback y, según los ajustes, points, earned y answers).
	 */
	public static function quiz_view( array $fields, array $grade, array $options ) {
		$by = array();
		foreach ( $fields as $field ) {
			$by[ $field['name'] ] = $field;
		}
		$out = array(
			'score' => (int) $grade['score'],
			'total' => (int) $grade['total'],
			'items' => array(),
		);
		if ( empty( $options['show_missed'] ) ) {
			return $out;
		}
		foreach ( $grade['items'] as $item ) {
			if ( ! isset( $by[ $item['name'] ] ) ) {
				continue;
			}
			$field = $by[ $item['name'] ];
			$quiz  = isset( $field['quiz'] ) ? $field['quiz'] : self::quiz( '', null, array() );
			$view  = array(
				'label'    => wp_strip_all_tags( $field['label'] ),
				'correct'  => (bool) $item['correct'],
				'feedback' => $item['correct'] ? $quiz['correct'] : $quiz['incorrect'],
			);
			if ( ! empty( $options['show_points'] ) ) {
				$view['points'] = (int) $item['points'];
				$view['earned'] = (int) $item['earned'];
			}
			if ( ! empty( $options['show_correct'] ) && ! $item['correct'] ) {
				$view['answers'] = $quiz['answers'];
			}
			$out['items'][] = $view;
		}
		return $out;
	}

	/**
	 * Los ajustes del cuestionario, limpios: si está encendido, cuándo ve la nota quien contesta (`immediate`, al
	 * enviar, o `manual`, por email cuando la publica quien edita) y qué ve (las preguntas falladas, las respuestas
	 * correctas y los puntos, todo encendido si no se dice).
	 *
	 * @param mixed $given Lo guardado.
	 * @return array
	 */
	public static function quiz_options( $given ) {
		$given = is_array( $given ) ? $given : array();
		$show  = function ( $key ) use ( $given ) {
			return ! isset( $given[ $key ] ) || ! empty( $given[ $key ] );
		};
		return array(
			'enabled'      => ! empty( $given['enabled'] ),
			'release'      => isset( $given['release'] ) && 'manual' === $given['release'] ? 'manual' : 'immediate',
			'show_missed'  => $show( 'show_missed' ),
			'show_correct' => $show( 'show_correct' ),
			'show_points'  => $show( 'show_points' ),
		);
	}

	/**
	 * La validación de un campo, limpia: `min_length` y `max_length` (0 es sin límite) en el texto y el párrafo,
	 * `min` y `max` (un número como texto, o '') en el número, y `pattern` (uno de `PATTERNS`, o '') en el texto.
	 *
	 * @param string $type  Tipo del campo.
	 * @param mixed  $given Lo guardado en el bloque.
	 * @return array
	 */
	public static function validation( $type, $given ) {
		$given = is_array( $given ) ? $given : array();
		$out   = array(
			'min_length' => 0,
			'max_length' => 0,
			'min'        => '',
			'max'        => '',
			'pattern'    => '',
		);
		if ( 'text' === $type || 'textarea' === $type ) {
			$top               = 'textarea' === $type ? 10000 : 1000;
			$out['min_length'] = isset( $given['min_length'] ) ? max( 0, min( $top, (int) $given['min_length'] ) ) : 0;
			$out['max_length'] = isset( $given['max_length'] ) ? max( 0, min( $top, (int) $given['max_length'] ) ) : 0;
			if ( $out['max_length'] > 0 && $out['min_length'] > $out['max_length'] ) {
				$out['min_length'] = $out['max_length'];
			}
		}
		if ( 'number' === $type ) {
			foreach ( array( 'min', 'max' ) as $key ) {
				$value       = isset( $given[ $key ] ) && ( is_string( $given[ $key ] ) || is_int( $given[ $key ] ) || is_float( $given[ $key ] ) ) ? trim( (string) $given[ $key ] ) : '';
				$out[ $key ] = '' !== $value && strlen( $value ) <= 30 && is_numeric( $value ) ? $value : '';
			}
		}
		if ( 'text' === $type && isset( $given['pattern'] ) && in_array( $given['pattern'], self::PATTERNS, true ) ) {
			$out['pattern'] = $given['pattern'];
		}
		return $out;
	}

	/**
	 * Si un texto cumple un patrón fijo. Clases de caracteres ancladas, sin alternativas que se repitan, o código:
	 * tiempo lineal en el texto.
	 *
	 * @param string $pattern Uno de PATTERNS.
	 * @param string $value   Valor limpio (no vacío).
	 * @return bool
	 */
	public static function pattern_ok( $pattern, $value ) {
		switch ( $pattern ) {
			case 'digits':
				return 1 === preg_match( '/^[0-9]+$/', $value );
			case 'letters':
				return 1 === preg_match( "/^[\\p{L}\\p{M} '’-]+$/u", $value );
			case 'alphanumeric':
				return 1 === preg_match( '/^[\\p{L}\\p{M}\\p{Nd}]+$/u', $value );
			case 'postal_code_es':
				return 1 === preg_match( '/^(0[1-9]|[1-4][0-9]|5[0-2])[0-9]{3}$/', $value );
			case 'nif_es':
				// Un DNI (8 cifras y su letra) o un NIE (X, Y o Z, 7 cifras y su letra), con espacios o guiones o sin ellos.
				$nif = strtoupper( str_replace( array( ' ', '-' ), '', $value ) );
				if ( 1 === preg_match( '/^[0-9]{8}[A-Z]$/', $nif ) ) {
					$number = (int) substr( $nif, 0, 8 );
				} elseif ( 1 === preg_match( '/^[XYZ][0-9]{7}[A-Z]$/', $nif ) ) {
					$number = (int) ( strpos( 'XYZ', $nif[0] ) . substr( $nif, 1, 7 ) );
				} else {
					return false;
				}
				return substr( 'TRWAGMYFPDXBNJZSQVHLCKE', $number % 23, 1 ) === substr( $nif, -1 );
		}
		return true;
	}

	/**
	 * Los ajustes del formulario que comparten el plugin y la nube (0.4.0), limpios: orden aleatorio de las preguntas
	 * y de las opciones, prellenado por enlace, cerrar el formulario (ya, o desde una fecha en UTC, con su mensaje) y
	 * mandar una copia de sus respuestas a quien la pida. En WordPress van en el meta del formulario
	 * (`kubo_forms_settings`, clave `options`) y en la nube en `ajustes.opciones`, con la misma forma.
	 *
	 * @param mixed $given Lo guardado.
	 * @return array
	 */
	public static function options( $given ) {
		$given = is_array( $given ) ? $given : array();
		$flag  = function ( $key ) use ( $given ) {
			return ! empty( $given[ $key ] );
		};
		return array(
			'shuffle_questions' => $flag( 'shuffle_questions' ),
			'shuffle_options'   => $flag( 'shuffle_options' ),
			'prefill'           => $flag( 'prefill' ),
			'closed'            => $flag( 'closed' ),
			'close_at'          => self::utc_minute( isset( $given['close_at'] ) ? $given['close_at'] : '' ),
			'closed_message'    => isset( $given['closed_message'] ) && is_string( $given['closed_message'] ) ? self::cut( sanitize_textarea_field( $given['closed_message'] ), 500 ) : '',
			'copy'              => $flag( 'copy' ),
			'quiz'              => self::quiz_options( isset( $given['quiz'] ) ? $given['quiz'] : null ),
		);
	}

	/**
	 * Una fecha y hora en UTC, al minuto: `AAAA-MM-DDTHH:MM:00Z` (entre los años 2000 y 2100), o ''.
	 *
	 * @param mixed $given Lo guardado.
	 * @return string
	 */
	public static function utc_minute( $given ) {
		if ( ! is_string( $given ) || 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::\d{2}(?:\.\d{1,3})?)?Z?$/', $given, $m ) ) {
			return '';
		}
		list( , $y, $mo, $d, $h, $mi ) = array_map( 'intval', $m );
		if ( $y < 2000 || $y > 2100 || ! checkdate( $mo, $d, $y ) || $h > 23 || $mi > 59 ) {
			return '';
		}
		return sprintf( '%04d-%02d-%02dT%02d:%02d:00Z', $y, $mo, $d, $h, $mi );
	}

	/**
	 * Si el formulario está cerrado ahora: a mano, o pasada su fecha.
	 *
	 * @param array $options Ajustes de options().
	 * @param int   $now     Marca de tiempo.
	 * @return bool
	 */
	public static function is_closed( array $options, $now ) {
		return ! empty( $options['closed'] ) || ( '' !== $options['close_at'] && $now >= strtotime( $options['close_at'] ) );
	}

	/**
	 * Lo que dice un enlace con respuestas (`?nombre=valor`, 0.4.0), limpio con las reglas del envío: solo en los
	 * campos de texto y de opciones (nunca en un archivo ni en una casilla de aceptación o de newsletter), cada valor
	 * cortado como se guardaría, y en las opciones solo las que existen. Un nombre sirve también con `kf_` delante: en
	 * WordPress, `name` o `email` sueltos en la dirección chocan con las variables de consulta.
	 *
	 * @param array $fields Campos.
	 * @param array $query  Lo de la dirección, por nombre (texto o lista).
	 * @return array Valores por nombre.
	 */
	public static function prefill( array $fields, array $query ) {
		$out = array();
		foreach ( $fields as $field ) {
			if ( 'file' === $field['type'] || self::is_checkbox( $field['type'] ) ) {
				continue;
			}
			$given = isset( $query[ 'kf_' . $field['name'] ] ) ? $query[ 'kf_' . $field['name'] ] : ( isset( $query[ $field['name'] ] ) ? $query[ $field['name'] ] : null );
			if ( null === $given ) {
				continue;
			}
			if ( 'checkbox' === $field['type'] ) {
				$list  = is_array( $given ) ? array_values( $given ) : array( $given );
				$value = array();
				foreach ( array_slice( $list, 0, count( $field['options'] ) ) as $item ) {
					$item = is_string( $item ) ? sanitize_text_field( $item ) : '';
					if ( in_array( $item, $field['options'], true ) && ! in_array( $item, $value, true ) ) {
						$value[] = $item;
					}
				}
				if ( $value ) {
					$out[ $field['name'] ] = $value;
				}
				continue;
			}
			if ( ! is_string( $given ) ) {
				continue;
			}
			$value = 'textarea' === $field['type'] ? trim( self::cut( sanitize_textarea_field( $given ), 10000 ) ) : trim( self::cut( sanitize_text_field( $given ), 1000 ) );
			if ( '' === $value || ( in_array( $field['type'], array( 'select', 'radio' ), true ) && ! in_array( $value, $field['options'], true ) ) ) {
				continue;
			}
			$out[ $field['name'] ] = $value;
		}
		return $out;
	}

	/**
	 * Un bloque de sección, limpio. `go_to` es adónde va la sección ANTERIOR al terminar: el bloque es la frontera
	 * entre las dos, y así lo pinta el editor («Al terminar la sección anterior…»), como Google Forms entre secciones.
	 *
	 * @param array $attrs Atributos guardados.
	 * @return array id (sin hacer único todavía), title, description y go_to.
	 */
	public static function normalize_section( array $attrs ) {
		$title = isset( $attrs['title'] ) ? self::cut( sanitize_text_field( (string) $attrs['title'] ), 200 ) : '';
		return array(
			'id'          => self::safe_name( isset( $attrs['sectionId'] ) ? (string) $attrs['sectionId'] : '', $title ),
			'title'       => $title,
			'description' => isset( $attrs['description'] ) ? self::cut( sanitize_textarea_field( (string) $attrs['description'] ), 1000 ) : '',
			'go_to'       => self::target( isset( $attrs['goTo'] ) ? $attrs['goTo'] : '' ),
		);
	}

	/**
	 * Un destino de salto limpio: 'next', 'submit' o un id de sección (`safe_name()`).
	 *
	 * @param mixed $given Lo guardado.
	 * @return string
	 */
	public static function target( $given ) {
		$id = self::safe_name( is_string( $given ) ? $given : '', '' );
		return '' === $id ? self::JUMP_NEXT : $id;
	}

	/**
	 * Los saltos de una pregunta: una lista de option y to, solo de opciones que existen y una vez cada una.
	 *
	 * @param mixed    $given   Lo guardado en el bloque.
	 * @param string[] $options Las opciones ya limpias.
	 * @return array
	 */
	private static function jumps( $given, array $options ) {
		$out  = array();
		$seen = array();
		if ( ! is_array( $given ) ) {
			return $out;
		}
		foreach ( array_slice( $given, 0, self::MAX_OPTIONS ) as $jump ) {
			if ( ! is_array( $jump ) ) {
				continue;
			}
			$option = sanitize_text_field( isset( $jump['option'] ) && is_string( $jump['option'] ) ? $jump['option'] : '' );
			if ( '' === $option || isset( $seen[ $option ] ) || ! in_array( $option, $options, true ) ) {
				continue;
			}
			$seen[ $option ] = true;
			$out[]           = array(
				'option' => $option,
				'to'     => self::target( isset( $jump['to'] ) ? $jump['to'] : '' ),
			);
		}
		return $out;
	}

	/**
	 * Adónde lleva una respuesta a una pregunta con saltos: su destino, 'next' si su opción no tiene, o '' si la
	 * pregunta no decide (sin saltos o sin contestar).
	 *
	 * @param array $field Campo.
	 * @param mixed $value Valor limpio.
	 * @return string
	 */
	public static function jump_target( array $field, $value ) {
		if ( empty( $field['jumps'] ) || ! is_string( $value ) || '' === $value ) {
			return '';
		}
		foreach ( $field['jumps'] as $jump ) {
			if ( $jump['option'] === $value ) {
				return $jump['to'];
			}
		}
		return self::JUMP_NEXT;
	}

	/**
	 * La sección a la que se va desde `$current` con un destino: el índice, o -1 para enviar. Un id que no existe o
	 * que no está más adelante es la siguiente: los saltos solo van hacia delante.
	 *
	 * @param array  $sections Secciones.
	 * @param int    $current  Índice de la sección que se termina.
	 * @param string $target   'next', 'submit' o un id.
	 * @return int
	 */
	public static function next_section( array $sections, $current, $target ) {
		$count = count( $sections );
		if ( self::JUMP_SUBMIT === $target ) {
			return -1;
		}
		if ( self::JUMP_NEXT !== $target ) {
			foreach ( $sections as $i => $section ) {
				if ( $i > $current && $section['id'] === $target ) {
					return $i;
				}
			}
		}
		return $current + 1 < $count ? $current + 1 : -1;
	}

	/**
	 * Las secciones que una respuesta puede saltarse: las que quedan entre una sección y cualquier destino posible
	 * de ella (el suyo o el de una pregunta con saltos). Sin JavaScript se ven todas, y un obligatorio de una de estas
	 * no puede llevar `required` en el HTML: el navegador no dejaría enviar a quien se la salta. Lo exige el servidor.
	 *
	 * @param array $fields   Campos.
	 * @param array $sections Secciones.
	 * @return array<int, bool> Índice => si puede saltarse.
	 */
	public static function skippable( array $fields, array $sections ) {
		$count = count( $sections );
		$out   = array_fill( 0, $count, false );
		foreach ( $sections as $i => $section ) {
			$targets = array( $section['next'] );
			foreach ( $fields as $field ) {
				if ( isset( $field['section'] ) && $i === $field['section'] && ! empty( $field['jumps'] ) ) {
					$targets = array_merge( $targets, wp_list_pluck( $field['jumps'], 'to' ) );
				}
			}
			foreach ( $targets as $target ) {
				$to = self::next_section( $sections, $i, $target );
				for ( $k = $i + 1; $k < ( -1 === $to ? $count : $to ); $k++ ) {
					$out[ $k ] = true;
				}
			}
		}
		return $out;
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
	 * El id de una lista de Kubo Mail tal como se guarda en el bloque: letras, números, guiones y guiones bajos (un
	 * UUID), como mucho 64; cualquier otra cosa es '' (la lista de Ajustes de Kubo Mail).
	 *
	 * @param mixed $given Lo guardado en el bloque.
	 * @return string
	 */
	public static function list_id( $given ) {
		$id = is_string( $given ) ? trim( $given ) : '';
		return 1 === preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $id ) ? $id : '';
	}

	/**
	 * Los grupos de tipos de un campo de archivo: los conocidos de los pedidos, o documentos e imágenes.
	 *
	 * @param mixed $given Lo guardado en el bloque.
	 * @return string[]
	 */
	private static function file_types( $given ) {
		$known = array_keys( Kubo_Forms_Files::groups() );
		$out   = array_values( array_intersect( $known, is_array( $given ) ? array_map( 'strval', $given ) : array() ) );
		return $out ? $out : array_values( array_intersect( array( 'documents', 'images' ), $known ) );
	}

	/**
	 * Las condiciones de un campo, limpias: `match` ('all' o 'any') y `rules` (field, op, value). Sin reglas, el
	 * campo se ve siempre.
	 *
	 * @param mixed $given Lo guardado en el bloque.
	 * @return array
	 */
	public static function conditions( $given ) {
		$out = array(
			'match' => 'all',
			'rules' => array(),
		);
		if ( ! is_array( $given ) ) {
			return $out;
		}
		$out['match'] = isset( $given['match'] ) && 'any' === $given['match'] ? 'any' : 'all';
		$rules        = isset( $given['rules'] ) && is_array( $given['rules'] ) ? $given['rules'] : array();
		foreach ( array_slice( $rules, 0, self::MAX_RULES ) as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$field = self::safe_name( isset( $rule['field'] ) ? (string) $rule['field'] : '', '' );
			$op    = isset( $rule['op'] ) && in_array( $rule['op'], self::CONDITION_OPS, true ) ? $rule['op'] : 'is';
			if ( '' !== $field ) {
				$out['rules'][] = array(
					'field' => $field,
					'op'    => $op,
					'value' => mb_substr( sanitize_text_field( isset( $rule['value'] ) ? (string) $rule['value'] : '' ), 0, 200 ),
				);
			}
		}
		return $out;
	}

	/**
	 * Si un campo se ve, con los valores de los campos anteriores.
	 *
	 * **Solo cuentan los campos de antes**, y uno que no se ve cuenta como vacío: así no hay ciclos ni orden que
	 * dependa de nada más que del formulario, y el render, el envío y el JavaScript (assets/kubo-forms.js, que
	 * repite esta regla) llegan siempre a lo mismo. Comparan sin distinguir mayúsculas ni espacios de los lados.
	 *
	 * @param array $field  Campo normalizado.
	 * @param array $before Valores de los campos anteriores, por nombre ('' si no se ven): texto o lista.
	 * @return bool
	 */
	public static function visible( array $field, array $before ) {
		$rules = isset( $field['conditions']['rules'] ) ? $field['conditions']['rules'] : array();
		if ( ! $rules ) {
			return true;
		}
		$any = 'any' === $field['conditions']['match'];
		foreach ( $rules as $rule ) {
			$met = self::rule_met( $rule, isset( $before[ $rule['field'] ] ) ? $before[ $rule['field'] ] : '' );
			if ( $met && $any ) {
				return true;
			}
			if ( ! $met && ! $any ) {
				return false;
			}
		}
		return ! $any;
	}

	/**
	 * Un texto en minúsculas, para comparar sin distinguir mayúsculas. Con mbstring, también las letras con acento
	 * (como `toLowerCase()` del script); sin ella (WordPress no la exige ni la imita), `strtolower()`, que solo baja
	 * las ASCII: las reglas siguen funcionando en vez de dar un error fatal en cada envío.
	 *
	 * @param string $text Texto.
	 * @return string
	 */
	public static function lower( $text ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
	}

	/**
	 * Si un valor cumple una regla.
	 *
	 * @param array           $rule  field, op, value.
	 * @param string|string[] $value Valor del campo al que mira.
	 * @return bool
	 */
	private static function rule_met( array $rule, $value ) {
		$list   = array_map(
			function ( $item ) {
				return self::lower( trim( (string) $item ) );
			},
			is_array( $value ) ? $value : ( '' === trim( (string) $value ) ? array() : array( $value ) )
		);
		$wanted = self::lower( trim( $rule['value'] ) );
		switch ( $rule['op'] ) {
			case 'empty':
				return ! $list;
			case 'not_empty':
				return (bool) $list;
			case 'is_not':
				return ! in_array( $wanted, $list, true );
			case 'contains':
			case 'not_contains':
				$found = false;
				foreach ( $list as $item ) {
					$found = $found || ( '' !== $wanted && false !== strpos( $item, $wanted ) );
				}
				return 'contains' === $rule['op'] ? $found : ! $found;
			default:
				return in_array( $wanted, $list, true );
		}
	}

	/**
	 * Recorre los bloques (también dentro de columnas y grupos) y añade los campos y, en el primer nivel, las secciones.
	 *
	 * @param array $blocks   Bloques de parse_blocks().
	 * @param array $fields   Campos encontrados (por referencia).
	 * @param array $used     Nombres ya usados (por referencia).
	 * @param array $sections Secciones (por referencia).
	 * @param array $ids      Ids de sección ya usados (por referencia).
	 * @param int   $depth    Nivel: 0 es el formulario.
	 */
	private static function collect( array $blocks, array &$fields, array &$used, array &$sections, array &$ids, $depth ) {
		foreach ( $blocks as $block ) {
			if ( count( $fields ) >= self::MAX_FIELDS ) {
				return;
			}
			if ( self::SECTION_BLOCK === $block['blockName'] ) {
				if ( 0 === $depth && count( $sections ) < self::MAX_SECTIONS ) {
					$section                                   = self::normalize_section( (array) $block['attrs'] );
					$sections[ count( $sections ) - 1 ]['next'] = $section['go_to'];
					$id                                        = self::unique( '' === $section['id'] ? 'section_' . ( count( $sections ) + 1 ) : $section['id'], $ids );
					$ids[ $id ]                                = true;
					$sections[]                                = array(
						'id'          => $id,
						'title'       => $section['title'],
						'description' => $section['description'],
						'next'        => self::JUMP_NEXT,
					);
				}
				continue;
			}
			$field = empty( $block['blockName'] ) ? null : self::normalize( $block['blockName'], (array) $block['attrs'] );
			// Como mucho Kubo_Forms_Files::MAX_FIELDS campos de archivo: los de más no se pintan ni se aceptan.
			if ( $field && 'file' === $field['type'] && count( wp_list_filter( $fields, array( 'type' => 'file' ) ) ) >= Kubo_Forms_Files::MAX_FIELDS ) {
				$field = null;
			}
			if ( $field ) {
				$field['name']          = self::unique( '' === $field['name'] ? 'field_' . ( count( $fields ) + 1 ) : $field['name'], $used );
				$field['section']       = count( $sections ) - 1;
				$used[ $field['name'] ] = true;
				$fields[]               = $field;
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				self::collect( $block['innerBlocks'], $fields, $used, $sections, $ids, $depth + 1 );
			}
		}
	}

	/**
	 * Un nombre de campo seguro: el guardado o, si no hay, uno a partir de la etiqueta.
	 *
	 * @param string $name  Nombre guardado.
	 * @param string $label Etiqueta.
	 * @return string `[a-z0-9_]`, máx. 40, o '' si no sale nada.
	 */
	public static function safe_name( $name, $label ) {
		$base = '' !== trim( $name ) ? $name : $label;
		$base = strtolower( remove_accents( wp_strip_all_tags( $base ) ) );
		$base = trim( (string) preg_replace( '/[^a-z0-9]+/', '_', $base ), '_' );
		return substr( $base, 0, 40 );
	}

	/**
	 * Añade `_2`, `_3`… si el nombre ya está.
	 *
	 * @param string $name Nombre.
	 * @param array  $used Usados.
	 * @return string
	 */
	private static function unique( $name, array $used ) {
		if ( ! isset( $used[ $name ] ) ) {
			return $name;
		}
		$n = 2;
		while ( isset( $used[ substr( $name, 0, 36 ) . '_' . $n ] ) ) {
			++$n;
		}
		return substr( $name, 0, 36 ) . '_' . $n;
	}

	/**
	 * El `autocomplete` de un campo: el elegido si es uno de los conocidos, y si no, el obvio por tipo.
	 *
	 * @param string $type  Tipo.
	 * @param string $asked Elegido en el editor.
	 * @return string
	 */
	private static function autocomplete( $type, $asked ) {
		$known = array( 'name', 'given-name', 'family-name', 'email', 'tel', 'organization', 'street-address', 'postal-code', 'address-level2', 'country-name', 'url', 'off' );
		if ( in_array( $asked, $known, true ) ) {
			return $asked;
		}
		$by_type = array(
			'email' => 'email',
			'tel'   => 'tel',
			'url'   => 'url',
		);
		return isset( $by_type[ $type ] ) ? $by_type[ $type ] : '';
	}

	/**
	 * Vacía la caché (al guardar un formulario y en las pruebas).
	 *
	 * @param int $form_id Id, o 0 para todo.
	 */
	public static function forget( $form_id = 0 ) {
		if ( $form_id ) {
			unset( self::$cache[ (int) $form_id ] );
		} else {
			self::$cache = array();
		}
	}
}
