<?php
/**
 * El HTML de un formulario en la página pública.
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pinta un formulario: el `<form>` y, dentro, sus bloques con `do_blocks()`. Cada bloque de campo llama a
 * `field_html()`, que toma **el siguiente campo de la definición** (`Kubo_Forms_Schema::fields()`, el mismo
 * recorrido en el mismo orden) en vez de sus propios atributos: así el nombre, el tipo y el «obligatorio» que
 * se pintan son los que validará el servidor, también cuando dos campos se llamaban igual y uno recibió `_2`.
 *
 * Accesible y sin JavaScript: cada campo con su `<label for>`; los grupos de opciones en `<fieldset>` con
 * `<legend>`; la ayuda y el error enlazados con `aria-describedby`; los obligatorios con `required` (el
 * navegador valida aunque no haya JavaScript) y un asterisco que el lector de pantalla no lee (ya dice
 * «obligatorio» por el `required`).
 *
 * Los nombres van como `kubo_forms_fields[<nombre>]`: un POST a una página con un campo `name` o `email` a
 * secas choca con las variables de consulta de WordPress (`name` busca una entrada con ese slug y da un 404).
 */
final class Kubo_Forms_Render {

	/**
	 * El formulario que se está pintando: form, instance, fields, next. Null fuera de un formulario.
	 *
	 * @var array|null
	 */
	private static $current = null;

	/**
	 * Cuántas veces se ha pintado cada formulario en esta petición (para ids únicos si sale dos veces).
	 *
	 * @var array<int, int>
	 */
	private static $instances = array();

	/**
	 * Vuelve a contar las instancias desde 1, como en una petición nueva. Para las pruebas, que pintan muchas
	 * veces el mismo formulario en una sola ejecución.
	 */
	public static function reset_instances() {
		self::$instances = array();
	}

	/**
	 * El HTML completo de un formulario publicado.
	 *
	 * @param WP_Post $form El formulario.
	 * @return string
	 */
	public static function form( WP_Post $form ) {
		$instance = isset( self::$instances[ $form->ID ] ) ? self::$instances[ $form->ID ] + 1 : 1;

		self::$instances[ $form->ID ] = $instance;

		wp_enqueue_style( 'kubo-forms' );
		$id      = sprintf( 'kubo-forms-%d-%d', $form->ID, $instance );
		$options = Kubo_Forms_Settings::options( $form );

		// Cerrado (0.4.0): su mensaje en lugar del formulario.
		if ( Kubo_Forms_Schema::is_closed( $options, time() ) ) {
			return sprintf( '<div id="%1$s" class="kubo-forms kubo-forms--closed"><p class="kubo-forms-message">%2$s</p></div>', esc_attr( $id ), esc_html( Kubo_Forms_Submission::message( 'closed', $form ) ) );
		}

		// Tras enviarlo sin JavaScript, la redirección vuelve con ?kubo_forms_sent=<id>: el mensaje de enviado y,
		// debajo, el formulario vacío otra vez (antes solo quedaba el mensaje y había que recargar). Solo en la
		// primera instancia, la que se envía por defecto.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo decide qué mensaje se enseña.
		$sent = 1 === $instance && isset( $_GET['kubo_forms_sent'] ) && absint( $_GET['kubo_forms_sent'] ) === $form->ID;

		$posted        = Kubo_Forms_Endpoints::posted_for( $form->ID, $instance );
		$previous      = self::$current;
		$sections      = Kubo_Forms_Schema::sections( $form );
		$prefill       = array();
		if ( ! $posted && $options['prefill'] && 1 === $instance ) {
			// El prellenado por enlace (0.4.0), limpio con las reglas del envío. Solo decide qué se pinta.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- solo rellena el formulario que se pinta.
			$prefill = Kubo_Forms_Schema::prefill( Kubo_Forms_Schema::fields( $form ), map_deep( wp_unslash( $_GET ), 'strval' ) );
		}
		self::$current = array(
			'form'      => $form,
			'instance'  => $instance,
			'fields'    => Kubo_Forms_Schema::fields( $form ),
			'next'      => 0,
			'posted'    => $posted,
			'trap'      => Kubo_Forms_Spam::trap_name( $form ),
			'trap_at'   => Kubo_Forms_Spam::trap_position( $form ),
			'trap_done' => false,
			'seen'      => array(),
			'skippable' => Kubo_Forms_Schema::skippable( Kubo_Forms_Schema::fields( $form ), $sections ),
			'prefill'   => $prefill,
			'points'    => $options['quiz']['enabled'] && $options['quiz']['show_points'],
		);
		$steps = count( $sections ) > 1;
		if ( $steps ) {
			// Por secciones (0.3.0): cada una en su `<fieldset>`, todas visibles. El script de los pasos
			// (assets/kubo-forms-steps.js) enseña una cada vez; sin él, es un formulario largo que se envía entero.
			$inner = self::section_open( $sections, 0 );
			$index = 0;
			foreach ( parse_blocks( $form->post_content ) as $block ) {
				if ( Kubo_Forms_Schema::SECTION_BLOCK === $block['blockName'] ) {
					if ( $index + 1 < count( $sections ) ) {
						++$index;
						$inner .= '</fieldset>' . self::section_open( $sections, $index );
					}
					continue;
				}
				$inner .= render_block( $block );
			}
			$inner .= '</fieldset>';
		} else {
			// Los bloques del formulario (campos, y párrafos o columnas que haya puesto el editor).
			$inner = do_blocks( $form->post_content );
		}
		// Si no se pintó antes de ningún campo (un formulario sin campos), la trampa va al final.
		$trap = self::$current['trap_done'] ? '' : self::trap_html();

		self::$current = $previous;

		// El aviso del envío, arriba del formulario: el error que devolvió el POST sin JavaScript, el de enviado tras
		// la redirección, o vacío para que lo rellene el script (assets/kubo-forms.js, que lo lee por su clase).
		$message = '';
		if ( $posted ) {
			$message = sprintf( '<p class="kubo-forms-message kubo-forms-message--error">%s</p>', esc_html( $posted['result']['message'] ) );
		} elseif ( $sent ) {
			$message = sprintf( '<p class="kubo-forms-message kubo-forms-message--ok">%s</p>', esc_html( Kubo_Forms_Submission::message( 'ok', $form ) ) );
			// La nota del cuestionario (0.5.0), de la redirección firmada (Kubo_Forms_Endpoints::read_result()).
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- la firma del valor hace de nonce.
			$result = isset( $_GET['kubo_forms_result'] ) ? Kubo_Forms_Endpoints::read_result( sanitize_text_field( wp_unslash( $_GET['kubo_forms_result'] ) ), $form->ID ) : null;
			if ( $result && $options['quiz']['enabled'] ) {
				$message .= self::quiz_html( self::quiz_texts( ! empty( $result['pending'] ) ? array( 'pending' => true ) : Kubo_Forms_Schema::quiz_view( Kubo_Forms_Schema::fields( $form ), $result['grade'], $options['quiz'] ) ) );
			}
		}
		$message = sprintf( '<div class="kubo-forms-response" role="%1$s" aria-live="polite">%2$s</div>', $posted ? 'alert' : 'status', $message );
		wp_enqueue_script( 'kubo-forms' );
		$shuffle = trim( ( $options['shuffle_questions'] ? 'questions ' : '' ) . ( $options['shuffle_options'] ? 'options' : '' ) );
		if ( $steps || '' !== $shuffle ) {
			// Los pasos y el orden aleatorio (que se hace en el navegador: la página puede estar en caché).
			wp_enqueue_script( 'kubo-forms-steps' );
		}
		$copy = '';
		if ( $options['copy'] && wp_list_filter( Kubo_Forms_Schema::fields( $form ), array( 'type' => 'email' ) ) ) {
			$copy = sprintf(
				'<div class="kubo-forms-field kubo-forms-field--newsletter kubo-forms-copy"><input type="checkbox" id="%1$s-copy" name="kubo_forms_copy" value="1"%3$s><label for="%1$s-copy">%2$s</label></div>',
				esc_attr( $id ),
				esc_html__( 'Send me a copy of my answers', 'kubo-forms' ),
				$posted && ! empty( $posted['copy'] ) ? ' checked' : ''
			);
		}

		/**
		 * El texto del botón de enviar.
		 *
		 * @param string  $label El texto.
		 * @param WP_Post $form  El formulario.
		 */
		$submit = (string) apply_filters( 'kubo_forms_submit_label', Kubo_Forms_Settings::form( $form )['submit_label'], $form );

		return sprintf(
			'<form id="%1$s" class="kubo-forms" method="post"%13$s%14$s%17$s data-kubo-form="%2$d" aria-label="%3$s" data-kubo-rest="%10$s" data-kubo-sending="%11$s" data-kubo-failed="%12$s">'
				. '%4$s%15$s'
				. '<input type="hidden" name="kubo_forms_form" value="%2$d">'
				. '<input type="hidden" name="kubo_forms_instance" value="%5$d">'
				. '<input type="hidden" name="kubo_forms_stamp" value="%6$s">'
				. '%7$s%8$s%18$s'
				. '<div class="kubo-forms-actions">%16$s<button type="submit" class="kubo-forms-submit wp-element-button">%9$s</button></div>'
				. '</form>',
			esc_attr( $id ),
			(int) $form->ID,
			esc_attr( get_the_title( $form ) ),
			$message,
			(int) $instance,
			esc_attr( Kubo_Forms_Stamp::issue( $form->ID ) ),
			$inner,
			$trap,
			esc_html( $submit ),
			esc_url( rest_url( Kubo_Forms_Endpoints::REST_NAMESPACE . '/forms/' . $form->ID . '/submissions' ) ),
			esc_attr__( 'Sending…', 'kubo-forms' ),
			esc_attr__( 'The message could not be sent. Check your connection and try again.', 'kubo-forms' ),
			// Con un campo de archivo, sin JavaScript el formulario tiene que mandarse como multipart.
			wp_list_filter( Kubo_Forms_Schema::fields( $form ), array( 'type' => 'file' ) ) ? ' enctype="multipart/form-data"' : '',
			// La conversión en Kubo Analytics (assets/kubo-forms.js), solo si el dueño la ha encendido en Ajustes (0.10.1).
			Kubo_Forms_Settings::defaults()['analytics'] ? ' data-kubo-track="kubo_forms_submit"' : '',
			$steps ? self::progress_html( count( $sections ) ) : '',
			$steps ? self::step_buttons_html() : '',
			'' === $shuffle ? '' : sprintf( ' data-kubo-shuffle="%s"', esc_attr( $shuffle ) ),
			$copy
		);
	}

	/**
	 * Los textos de la nota que ve quien contesta (Kubo_Forms_Schema::quiz_view()), ya escritos: la REST los manda así
	 * y el script los pinta con `textContent`; sin JavaScript, quiz_html().
	 *
	 * @param array $view Lo de quiz_view(), o `pending` si la nota llega luego por email.
	 * @return array
	 */
	public static function quiz_texts( array $view ) {
		if ( ! empty( $view['pending'] ) ) {
			return array(
				'pending' => true,
				'heading' => __( 'Your grade will be sent to you by email once it is released.', 'kubo-forms' ),
				'items'   => array(),
			);
		}
		/* translators: 1: points scored, 2: total points */
		$view['heading'] = sprintf( __( 'Your score: %1$s of %2$s points', 'kubo-forms' ), number_format_i18n( $view['score'] ), number_format_i18n( $view['total'] ) );
		foreach ( $view['items'] as $i => $item ) {
			$item['mark'] = $item['correct'] ? __( 'Correct', 'kubo-forms' ) : __( 'Incorrect', 'kubo-forms' );
			if ( isset( $item['points'] ) ) {
				$item['points_text'] = number_format_i18n( $item['earned'] ) . '/' . number_format_i18n( $item['points'] );
			}
			if ( ! empty( $item['answers'] ) ) {
				/* translators: %s: the correct answer or answers */
				$item['answer_text'] = sprintf( _n( 'Correct answer: %s', 'Correct answers: %s', count( $item['answers'] ), 'kubo-forms' ), implode( ', ', $item['answers'] ) );
			}
			$view['items'][ $i ] = $item;
		}
		return $view;
	}

	/**
	 * La nota en HTML, para la página sin JavaScript: lo mismo que pinta el script (assets/kubo-forms.js, `showQuiz()`).
	 *
	 * @param array $view Lo de quiz_texts().
	 * @return string
	 */
	public static function quiz_html( array $view ) {
		$items = '';
		foreach ( $view['items'] as $item ) {
			$items .= sprintf(
				'<li class="kubo-forms-quiz-item kubo-forms-quiz-item--%1$s"><p class="kubo-forms-quiz-question">%2$s%3$s</p><p class="kubo-forms-quiz-mark">%4$s</p>%5$s%6$s</li>',
				$item['correct'] ? 'right' : 'wrong',
				esc_html( $item['label'] ),
				isset( $item['points_text'] ) ? ' <span class="kubo-forms-quiz-points">' . esc_html( $item['points_text'] ) . '</span>' : '',
				esc_html( $item['mark'] ),
				'' !== $item['feedback'] ? '<p class="kubo-forms-quiz-feedback">' . esc_html( $item['feedback'] ) . '</p>' : '',
				isset( $item['answer_text'] ) ? '<p class="kubo-forms-quiz-answer">' . esc_html( $item['answer_text'] ) . '</p>' : ''
			);
		}
		return sprintf(
			'<div class="kubo-forms-quiz"><p class="kubo-forms-quiz-score">%1$s</p>%2$s</div>',
			esc_html( $view['heading'] ),
			'' === $items ? '' : '<ol class="kubo-forms-quiz-items">' . $items . '</ol>'
		);
	}

	/**
	 * Dónde va el formulario por secciones: la barra y «Sección 1 de 3». Oculta hasta que la enseña el script de los
	 * pasos: sin JavaScript se ven todas las secciones y no hay paso en el que estar.
	 *
	 * @param int $count Secciones.
	 * @return string
	 */
	private static function progress_html( $count ) {
		return sprintf(
			'<div class="kubo-forms-steps" hidden data-kubo-step-text="%1$s"><progress class="kubo-forms-progress" max="%2$d" value="1"></progress><p class="kubo-forms-step-count" aria-live="polite"></p></div>',
			/* translators: 1: current section number, 2: number of sections */
			esc_attr__( 'Section %1$s of %2$s', 'kubo-forms' ),
			(int) $count
		);
	}

	/**
	 * Atrás y Siguiente, ocultos hasta que el script de los pasos los enseña. Son `type="button"`: sin JavaScript no
	 * hacen nada, y nunca envían el formulario.
	 *
	 * @return string
	 */
	private static function step_buttons_html() {
		return sprintf(
			'<button type="button" class="kubo-forms-back wp-element-button" hidden>%1$s</button><button type="button" class="kubo-forms-next wp-element-button" hidden>%2$s</button>',
			esc_html__( 'Back', 'kubo-forms' ),
			esc_html__( 'Next', 'kubo-forms' )
		);
	}

	/**
	 * El principio de una sección: su `<fieldset>`, con su título como `<legend>` y su descripción. `data-kubo-next`
	 * es adónde va al terminarla (lo lee el script de los pasos, con la misma regla que el servidor).
	 *
	 * @param array $sections Secciones.
	 * @param int   $index    La que empieza.
	 * @return string
	 */
	private static function section_open( array $sections, $index ) {
		$section = $sections[ $index ];
		$title   = '' === $section['title'] ? '' : sprintf( '<legend class="kubo-forms-section-title">%s</legend>', esc_html( $section['title'] ) );
		$text    = '' === $section['description'] ? '' : sprintf( '<p class="kubo-forms-section-description">%s</p>', nl2br( esc_html( $section['description'] ) ) );
		return sprintf(
			'<fieldset class="kubo-forms-section" data-kubo-section="%1$s" data-kubo-next="%2$s">%3$s%4$s',
			esc_attr( $section['id'] ),
			esc_attr( $section['next'] ),
			$title,
			$text
		);
	}

	/**
	 * El HTML de un bloque de campo. Fuera de un formulario (un bloque de campo pegado en una página), nada.
	 *
	 * @param string $block_name Nombre del bloque.
	 * @param array  $attrs      Atributos (solo para comprobar que el campo es el que toca).
	 * @return string
	 */
	public static function field_html( $block_name, array $attrs ) {
		if ( null === self::$current ) {
			return '';
		}
		$fields = self::$current['fields'];
		$index  = self::$current['next'];
		if ( ! isset( $fields[ $index ] ) || $fields[ $index ]['block'] !== $block_name ) {
			// No debería pasar (mismo contenido, mismo recorrido). Si pasa, no se pinta un campo que el servidor
			// no validaría.
			return '';
		}
		++self::$current['next'];
		unset( $attrs );

		$prefix = '';
		if ( $index === self::$current['trap_at'] && ! self::$current['trap_done'] ) {
			$prefix                         = self::trap_html();
			self::$current['trap_done'] = true;
		}
		return $prefix . self::field_markup( $fields[ $index ] );
	}

	/**
	 * La trampa antispam (ver Kubo_Forms_Spam): un campo con aspecto de campo real, fuera de la pantalla por la
	 * hoja de estilos (no con `display:none` en línea, que es lo que buscan los robots, ni con JavaScript: sin él se
	 * vería), fuera del orden del tabulador y oculto a los lectores de pantalla. Si la hoja de estilos no carga, se
	 * ve con su etiqueta, que dice que se deje vacío.
	 *
	 * @return string
	 */
	private static function trap_html() {
		$id = sprintf( 'kubo-forms-%d-%d-%s', self::$current['form']->ID, self::$current['instance'], self::$current['trap'] );
		return sprintf(
			'<div class="kubo-forms-hp" aria-hidden="true"><label for="%1$s">%2$s</label><input type="text" id="%1$s" name="%3$s" value="" tabindex="-1" autocomplete="off"></div>',
			esc_attr( $id ),
			esc_html__( 'Leave this field empty', 'kubo-forms' ),
			esc_attr( 'kubo_forms_fields[' . self::$current['trap'] . ']' )
		);
	}

	/**
	 * El HTML de un campo, con lo que se había escrito y su error si el envío sin JavaScript volvió con errores.
	 *
	 * @param array $field Campo de la definición.
	 * @return string
	 */
	private static function field_markup( array $field ) {
		$posted = self::$current['posted'];
		$given  = $posted && array_key_exists( $field['name'], $posted['raw'] ) ? $posted['raw'][ $field['name'] ] : null;
		if ( ! $posted && isset( self::$current['prefill'][ $field['name'] ] ) ) {
			$given = self::$current['prefill'][ $field['name'] ];
		}
		$failed = $posted && isset( $posted['result']['errors'][ $field['name'] ] ) ? $posted['result']['errors'][ $field['name'] ] : '';
		$text   = is_string( $given ) ? $given : '';
		$list   = is_array( $given ) ? $given : array();

		// La lógica condicional, con lo que se había escrito (si el envío sin JavaScript volvió con errores): un
		// campo que no toca se pinta oculto y desactivado (no se envía ni lo pide el navegador). El script
		// (assets/kubo-forms.js) lo enseña o lo oculta según se va contestando; sin él, tras el primer envío el
		// servidor vuelve a pintar los que ya tocan.
		$visible = Kubo_Forms_Schema::visible( $field, self::$current['seen'] );
		$off     = $visible ? '' : ' disabled';

		self::$current['seen'][ $field['name'] ] = $visible ? ( is_array( $given ) ? $given : $text ) : '';

		$base = sprintf( 'kubo-forms-%d-%d-%s', self::$current['form']->ID, self::$current['instance'], $field['name'] );
		$name = 'kubo_forms_fields[' . $field['name'] . ']';

		$described = array();
		$help      = '';
		if ( '' !== $field['help'] ) {
			$help        = sprintf( '<p id="%1$s-help" class="kubo-forms-help">%2$s</p>', esc_attr( $base ), esc_html( $field['help'] ) );
			$described[] = $base . '-help';
		}
		$described[] = $base . '-error';
		$error       = '' === $failed
			? sprintf( '<p id="%s-error" class="kubo-forms-error" hidden></p>', esc_attr( $base ) )
			: sprintf( '<p id="%1$s-error" class="kubo-forms-error">%2$s</p>', esc_attr( $base ), esc_html( $failed ) );
		$aria        = sprintf( ' aria-describedby="%s"', esc_attr( implode( ' ', $described ) ) ) . ( '' === $failed ? '' : ' aria-invalid="true"' );
		// En una sección que una respuesta puede saltarse, el obligatorio no va en el HTML (sin JavaScript se ven todas y
		// el navegador no dejaría enviar a quien se la salta): lo pide el servidor, y el script de los pasos lo pone.
		$skippable   = ! empty( self::$current['skippable'][ isset( $field['section'] ) ? $field['section'] : 0 ] );
		$required    = ( $field['required'] ? ( $skippable ? ' data-kubo-required="1"' : ' required' ) : '' ) . $off;
		$mark        = $field['required'] ? ' <span class="kubo-forms-required" aria-hidden="true">*</span>' : '';
		if ( ! empty( self::$current['points'] ) && ! empty( $field['quiz']['answers'] ) ) {
			// Los puntos de la pregunta (0.5.0), si el cuestionario los enseña. Solo los puntos: la respuesta no sale nunca.
			/* translators: %s: points of a quiz question */
			$mark .= sprintf( ' <span class="kubo-forms-points">%s</span>', esc_html( sprintf( _n( '(%s point)', '(%s points)', (int) $field['quiz']['points'], 'kubo-forms' ), number_format_i18n( (int) $field['quiz']['points'] ) ) ) );
		}
		$label_text  = '' !== $field['label'] ? $field['label'] : $field['name'];

		switch ( $field['type'] ) {
			case 'radio':
			case 'checkbox':
				$items = '';
				foreach ( $field['options'] as $i => $option ) {
					$items .= sprintf(
						'<li><input type="%1$s" id="%2$s-%3$d" name="%4$s" value="%5$s"%6$s%8$s><label for="%2$s-%3$d">%7$s</label></li>',
						esc_attr( $field['type'] ),
						esc_attr( $base ),
						(int) $i,
						esc_attr( 'checkbox' === $field['type'] ? $name . '[]' : $name ),
						self::inert( esc_attr( $option ) ),
						// Un grupo de casillas obligatorio no se puede expresar en HTML (required en cada una obligaría a
						// marcarlas todas): lo valida el servidor. Los radios sí.
						'radio' === $field['type'] ? $required : $off,
						esc_html( $option ),
						( 'radio' === $field['type'] ? $text === $option : in_array( $option, $list, true ) ) ? ' checked' : ''
					);
				}
				$control = sprintf(
					'<fieldset class="kubo-forms-group"%1$s><legend class="kubo-forms-label">%2$s%3$s</legend><ul class="kubo-forms-options">%4$s</ul></fieldset>',
					$aria,
					esc_html( $label_text ),
					$mark,
					$items
				);
				return self::wrap( $field, $control . $help . $error, $visible );

			case 'consent':
			case 'newsletter':
				$control = sprintf(
					'<input type="checkbox" id="%1$s" name="%2$s" value="1"%3$s%4$s%7$s><label for="%1$s">%5$s%6$s</label>',
					esc_attr( $base ),
					esc_attr( $name ),
					$required,
					$aria,
					wp_kses( $label_text, array( 'a' => array( 'href' => true, 'target' => true, 'rel' => true ), 'strong' => array(), 'em' => array() ) ),
					$mark,
					// Marcada solo si la persona la había marcado y el envío volvió con errores: nunca de entrada.
					'1' === $text ? ' checked' : ''
				);
				return self::wrap( $field, $control . $help . $error, $visible );

			case 'file':
				// El `accept` y el tamaño son una ayuda para elegir: lo que decide es Kubo_Forms_Files::check().
				$exts    = Kubo_Forms_Files::extensions( $field );
				$control = sprintf(
					'<input type="file" id="%1$s" name="%2$s" accept="%3$s" data-kubo-max="%4$d" data-kubo-too-big="%5$s"%6$s%7$s>',
					esc_attr( $base ),
					esc_attr( 'kubo_forms_files[' . $field['name'] . ']' ),
					esc_attr( '.' . implode( ',.', $exts ) ),
					(int) Kubo_Forms_Files::max_bytes( $field ),
					/* translators: %s: maximum file size, e.g. 5 MB */
					esc_attr( sprintf( __( 'The file is too large. The maximum is %s.', 'kubo-forms' ), size_format( Kubo_Forms_Files::max_bytes( $field ) ) ) ),
					$required,
					$aria
				);
				$limits  = sprintf(
					'<p class="kubo-forms-help kubo-forms-file-limits">%s</p>',
					/* translators: 1: allowed file types, e.g. PDF, DOC, JPG; 2: maximum size, e.g. 5 MB */
					esc_html( sprintf( __( '%1$s · up to %2$s', 'kubo-forms' ), strtoupper( implode( ', ', $exts ) ), size_format( Kubo_Forms_Files::max_bytes( $field ) ) ) )
				);
				$label   = sprintf( '<label class="kubo-forms-label" for="%1$s">%2$s%3$s</label>', esc_attr( $base ), esc_html( $label_text ), $mark );
				return self::wrap( $field, $label . $control . $limits . $help . $error, $visible );

			case 'select':
				$options = '' === $field['placeholder'] ? '<option value="">—</option>' : sprintf( '<option value="">%s</option>', esc_html( $field['placeholder'] ) );
				foreach ( $field['options'] as $option ) {
					$options .= sprintf( '<option value="%1$s"%3$s>%2$s</option>', self::inert( esc_attr( $option ) ), esc_html( $option ), $text === $option ? ' selected' : '' );
				}
				$control = sprintf( '<select id="%1$s" name="%2$s"%3$s%4$s>%5$s</select>', esc_attr( $base ), esc_attr( $name ), $required, $aria, $options );
				break;

			case 'textarea':
				$control = sprintf(
					'<textarea id="%1$s" name="%2$s" rows="%3$d"%4$s%5$s%6$s>%7$s</textarea>',
					esc_attr( $base ),
					esc_attr( $name ),
					(int) $field['rows'],
					'' === $field['placeholder'] ? '' : ' placeholder="' . esc_attr( $field['placeholder'] ) . '"',
					$required . self::rule_attributes( $field ),
					$aria,
					self::inert( esc_textarea( $text ) )
				);
				break;

			default:
				$extra = '';
				if ( 'tel' === $field['type'] ) {
					$extra .= ' inputmode="tel"';
				}
				if ( '' !== $field['autocomplete'] ) {
					$extra .= ' autocomplete="' . esc_attr( $field['autocomplete'] ) . '"';
				}
				$extra .= self::rule_attributes( $field );
				$control = sprintf(
					'<input type="%1$s" id="%2$s" name="%3$s"%4$s%5$s%6$s%7$s%8$s>',
					esc_attr( $field['type'] ),
					esc_attr( $base ),
					esc_attr( $name ),
					'' === $field['placeholder'] ? '' : ' placeholder="' . esc_attr( $field['placeholder'] ) . '"',
					$extra,
					$required,
					$aria,
					'' === $text ? '' : ' value="' . self::inert( esc_attr( $text ) ) . '"'
				);
		}

		$label = sprintf( '<label class="kubo-forms-label" for="%1$s">%2$s%3$s</label>', esc_attr( $base ), esc_html( $label_text ), $mark );
		return self::wrap( $field, $label . $control . $help . $error, $visible );
	}

	/**
	 * Lo que el navegador puede comprobar de la validación de un campo (0.4.0): longitud, rango y, en los patrones que
	 * se escriben igual en HTML, `pattern`. Es una ayuda: el servidor lo vuelve a comprobar todo
	 * (Kubo_Forms_Submission::check_rules()), también lo que el navegador no sabe (la letra de un DNI).
	 *
	 * @param array $field Campo.
	 * @return string Atributos, con un espacio delante.
	 */
	public static function rule_attributes( array $field ) {
		$rules = isset( $field['validation'] ) ? $field['validation'] : array();
		$out   = '';
		if ( ! empty( $rules['min_length'] ) ) {
			$out .= sprintf( ' minlength="%d"', (int) $rules['min_length'] );
		}
		if ( ! empty( $rules['max_length'] ) ) {
			$out .= sprintf( ' maxlength="%d"', (int) $rules['max_length'] );
		}
		foreach ( array( 'min', 'max' ) as $key ) {
			if ( isset( $rules[ $key ] ) && '' !== $rules[ $key ] ) {
				$out .= sprintf( ' %1$s="%2$s"', $key, esc_attr( $rules[ $key ] ) );
			}
		}
		if ( 'number' === $field['type'] ) {
			$out .= ' step="any"';
		}
		$html = array(
			'digits'         => '[0-9]+',
			'postal_code_es' => '(0[1-9]|[1-4][0-9]|5[0-2])[0-9]{3}',
		);
		if ( ! empty( $rules['pattern'] ) && isset( $html[ $rules['pattern'] ] ) ) {
			$out .= sprintf( ' pattern="%s" inputmode="numeric"', esc_attr( $html[ $rules['pattern'] ] ) );
		}
		return $out;
	}

	/**
	 * Un valor ya escapado que no puede despertar un shortcode: `[` y `]` como entidades.
	 *
	 * El bloque se pinta en `the_content` antes de `do_shortcode()` (prioridad 11), así que lo que escribió un
	 * visitante y vuelve a la página tras un envío sin JavaScript con errores (`[caption]…[/caption]`, o el
	 * shortcode de otro plugin) se ejecutaría en el servidor. Con `&#91;` y `&#93;` el navegador enseña y vuelve a
	 * mandar los corchetes tal cual, y `do_shortcode()` no ve nada. Para los textos de las opciones, que escribe
	 * quien edita el formulario, solo en su `value` (el que se compara con lo enviado).
	 *
	 * @param string $escaped Texto ya pasado por esc_attr() o esc_textarea().
	 * @return string
	 */
	private static function inert( $escaped ) {
		return str_replace( array( '[', ']' ), array( '&#91;', '&#93;' ), $escaped );
	}

	/**
	 * Lo que se imprime de un formulario o de un campo: `wp_kses()` con `allowed_html()` y, después, los corchetes de
	 * cada `value="…"` como entidades. Hace falta el segundo paso porque kses decodifica las entidades de los
	 * atributos (el `&#91;` de `inert()` vuelve a ser `[`), y `do_shortcode()` sí busca shortcodes en los valores de
	 * los atributos entre comillas: ejecuta la función del shortcode aunque luego descarte lo que devuelve.
	 *
	 * @param string $html HTML del formulario o del campo.
	 * @return string
	 */
	public static function kses( $html ) {
		$html = wp_kses( (string) $html, self::allowed_html() );
		return (string) preg_replace_callback(
			'/(\svalue=")([^"]*)(")/',
			function ( $match ) {
				return $match[1] . self::inert( $match[2] ) . $match[3];
			},
			$html
		);
	}

	/**
	 * Que `wptexturize()` no toque el contenido de un `<textarea>`: lo que escribió el visitante volvería con
	 * comillas tipográficas o guiones largos, y se guardaría así al reenviarlo. Las etiquetas de la lista se saltan
	 * enteras, con su contenido.
	 *
	 * @param string[] $tags Etiquetas que wptexturize() no toca.
	 * @return string[]
	 */
	public static function no_texturize( $tags ) {
		$tags   = (array) $tags;
		$tags[] = 'textarea';
		return array_values( array_unique( $tags ) );
	}

	/**
	 * Lo que admite `wp_kses()` al imprimir un formulario: lo de una entrada más las etiquetas de formulario.
	 *
	 * Hace falta porque `wp_kses_post()` conserva `<form>`, `<select>` o `<textarea>` pero **quita todos los
	 * `<input>`**, y un formulario impreso con él se queda sin campos.
	 *
	 * @return array
	 */
	public static function allowed_html() {
		// Las etiquetas que se añaden aquí no reciben los atributos globales de kses (aria-*, data-*): van a mano.
		$common = array(
			'id'               => true,
			'class'            => true,
			'name'             => true,
			'value'            => true,
			'required'         => true,
			'disabled'         => true,
			'hidden'           => true,
			'aria-label'       => true,
			'aria-describedby' => true,
			'aria-invalid'     => true,
			'aria-hidden'      => true,
			'data-*'           => true,
		);
		$tags   = wp_kses_allowed_html( 'post' );
		$extra  = array(
			'form'     => array( 'method' => true, 'action' => true, 'novalidate' => true, 'enctype' => true ),
			'input'    => array( 'type' => true, 'placeholder' => true, 'autocomplete' => true, 'inputmode' => true, 'checked' => true, 'min' => true, 'max' => true, 'step' => true, 'maxlength' => true, 'minlength' => true, 'pattern' => true, 'tabindex' => true, 'accept' => true ),
			'select'   => array( 'multiple' => true ),
			'option'   => array( 'selected' => true ),
			'textarea' => array( 'rows' => true, 'placeholder' => true, 'maxlength' => true, 'minlength' => true ),
			'button'   => array( 'type' => true ),
			'label'    => array( 'for' => true ),
			'fieldset' => array(),
			'legend'   => array(),
			'p'        => array(),
			'progress' => array( 'max' => true, 'value' => true ),
			'ul'       => array(),
			'ol'       => array(),
			'li'       => array(),
			'span'     => array(),
			'div'      => array(),
		);
		foreach ( $extra as $tag => $attrs ) {
			$tags[ $tag ] = array_merge( isset( $tags[ $tag ] ) ? $tags[ $tag ] : array(), $common, $attrs );
		}
		return $tags;
	}

	/**
	 * El contenedor de un campo.
	 *
	 * @param array  $field   Campo.
	 * @param string $html    Contenido ya escapado.
	 * @param bool   $visible Si toca enseñarlo (lógica condicional).
	 * @return string
	 */
	private static function wrap( array $field, $html, $visible = true ) {
		$conditions = '';
		if ( $field['conditions']['rules'] ) {
			$conditions = sprintf( ' data-kubo-if="%s"', esc_attr( wp_json_encode( $field['conditions'] ) ) ) . ( $visible ? '' : ' hidden' );
		}
		if ( ! empty( $field['jumps'] ) ) {
			// Los saltos de la pregunta, para el script de los pasos. No dicen nada que no diga ya la página.
			$conditions .= sprintf( ' data-kubo-jumps="%s"', esc_attr( wp_json_encode( $field['jumps'] ) ) );
		}
		return sprintf( '<div class="kubo-forms-field kubo-forms-field--%1$s"%3$s>%2$s</div>', esc_attr( $field['type'] ), $html, $conditions );
	}
}
