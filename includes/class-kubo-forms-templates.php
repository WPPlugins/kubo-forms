<?php
/**
 * Las plantillas de formulario: con qué se puede empezar.
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Una sola lista de plantillas para tres sitios: el formulario nuevo (contacto), el selector que sale al crear
 * uno (`src/editor`) y los patrones del insertador (pestaña «Patrones», categoría Kubo Forms). Así no hay tres
 * copias que se separen.
 *
 * - Cada campo lleva su `fieldName` fijo y estable: es la clave del dato en cada envío y en lo que se mande a
 *   Kubo CRM o Kubo Mail, y una plantilla es el punto de partida de muchos formularios.
 * - Los textos son traducibles: un sitio en español empieza con «Nombre» y «Mensaje», no con «Name».
 * - La aceptación enlaza la política de privacidad del sitio si WordPress la tiene (Ajustes → Privacidad).
 */
final class Kubo_Forms_Templates {

	const CATEGORY = 'kubo-forms';

	/** Si ya se registraron los patrones en esta petición. */
	private static $registered = false;

	/**
	 * Engancha los patrones: solo en el admin y en la REST, que es de donde los lee el editor
	 * (`/wp/v2/block-patterns/patterns`). En `init` se montaban las siete plantillas en cada carga de la web.
	 */
	public static function boot() {
		add_action( 'admin_init', array( __CLASS__, 'register_patterns' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'register_patterns' ) );
	}

	/**
	 * Las plantillas, en el orden en que se ofrecen.
	 *
	 * @return array<string, array> slug => title, description, blocks (lista de [bloque, atributos]).
	 */
	public static function all() {
		$name    = array( 'kubo-forms/input', array( 'label' => __( 'Name', 'kubo-forms' ), 'fieldName' => 'name', 'required' => true, 'autocomplete' => 'name' ) );
		$email   = array( 'kubo-forms/input', array( 'label' => __( 'Email', 'kubo-forms' ), 'fieldName' => 'email', 'type' => 'email', 'required' => true, 'autocomplete' => 'email' ) );
		$phone   = array( 'kubo-forms/input', array( 'label' => __( 'Phone', 'kubo-forms' ), 'fieldName' => 'phone', 'type' => 'tel', 'autocomplete' => 'tel' ) );
		$message = array( 'kubo-forms/textarea', array( 'label' => __( 'Message', 'kubo-forms' ), 'fieldName' => 'message', 'required' => true ) );
		$privacy = array( 'kubo-forms/consent', array( 'label' => self::privacy_label(), 'fieldName' => 'privacy' ) );
		$news    = array( 'kubo-forms/newsletter', array( 'label' => self::newsletter_label(), 'fieldName' => 'newsletter' ) );
		// La información básica de protección de datos, junto al botón (la primera capa de la AEPD).
		$info    = array( 'kubo-forms/privacy-info', array() );
		$phone_required = array( $phone[0], array_merge( $phone[1], array( 'required' => true ) ) );

		return array(
			'contact'  => array(
				'title'       => __( 'Contact', 'kubo-forms' ),
				'description' => __( 'Name, email, phone and a message.', 'kubo-forms' ),
				'blocks'      => array( $name, $email, $phone, $message, $privacy, $news, $info ),
			),
			'quote'    => array(
				'title'       => __( 'Quote request', 'kubo-forms' ),
				'description' => __( 'What they need, by when and the details, to send a quote.', 'kubo-forms' ),
				'blocks'      => array(
					$name,
					$email,
					$phone,
					array( 'kubo-forms/input', array( 'label' => __( 'Company', 'kubo-forms' ), 'fieldName' => 'company', 'autocomplete' => 'organization' ) ),
					array(
						'kubo-forms/choice',
						array(
							'label'       => __( 'What do you need?', 'kubo-forms' ),
							'fieldName'   => 'service',
							'required'    => true,
							'display'     => 'select',
							'placeholder' => __( 'Choose one', 'kubo-forms' ),
							'options'     => array( __( 'Service 1', 'kubo-forms' ), __( 'Service 2', 'kubo-forms' ), __( 'Other', 'kubo-forms' ) ),
						),
					),
					array(
						'kubo-forms/choice',
						array(
							'label'     => __( 'When do you need it?', 'kubo-forms' ),
							'fieldName' => 'timeline',
							'display'   => 'radio',
							'options'   => array( __( 'As soon as possible', 'kubo-forms' ), __( 'In 1 to 3 months', 'kubo-forms' ), __( 'No rush', 'kubo-forms' ) ),
						),
					),
					array( 'kubo-forms/textarea', array( 'label' => __( 'Tell us about the project', 'kubo-forms' ), 'fieldName' => 'message', 'required' => true ) ),
					$privacy,
					$news,
					$info,
				),
			),
			'callback' => array(
				'title'       => __( 'Call me back', 'kubo-forms' ),
				'description' => __( 'A name, a phone number and the best time to call.', 'kubo-forms' ),
				'blocks'      => array(
					$name,
					$phone_required,
					array(
						'kubo-forms/choice',
						array(
							'label'     => __( 'Best time to call', 'kubo-forms' ),
							'fieldName' => 'slot',
							'display'   => 'radio',
							'options'   => array( __( 'Morning', 'kubo-forms' ), __( 'Afternoon', 'kubo-forms' ), __( 'Any time', 'kubo-forms' ) ),
						),
					),
					$privacy,
					$info,
				),
			),
			'booking'  => array(
				'title'       => __( 'Booking', 'kubo-forms' ),
				'description' => __( 'A date, a time of day and how many people.', 'kubo-forms' ),
				'blocks'      => array(
					$name,
					$email,
					$phone_required,
					array( 'kubo-forms/input', array( 'label' => __( 'Date', 'kubo-forms' ), 'fieldName' => 'date', 'type' => 'date', 'required' => true ) ),
					array(
						'kubo-forms/choice',
						array(
							'label'     => __( 'Time of day', 'kubo-forms' ),
							'fieldName' => 'slot',
							'required'  => true,
							'display'   => 'radio',
							'options'   => array( __( 'Morning', 'kubo-forms' ), __( 'Afternoon', 'kubo-forms' ), __( 'Evening', 'kubo-forms' ) ),
						),
					),
					array( 'kubo-forms/input', array( 'label' => __( 'Number of people', 'kubo-forms' ), 'fieldName' => 'people', 'type' => 'number', 'required' => true ) ),
					array( 'kubo-forms/textarea', array( 'label' => __( 'Anything we should know?', 'kubo-forms' ), 'fieldName' => 'message', 'rows' => 3 ) ),
					$privacy,
					$info,
				),
			),
			'jobs'     => array(
				'title'       => __( 'Job application', 'kubo-forms' ),
				'description' => __( 'Contact details, the position, a CV, a portfolio link and a cover letter.', 'kubo-forms' ),
				'blocks'      => array(
					$name,
					$email,
					$phone,
					array(
						'kubo-forms/choice',
						array(
							'label'     => __( 'Position', 'kubo-forms' ),
							'fieldName' => 'position',
							'required'  => true,
							'display'   => 'select',
							'options'   => array( __( 'Open application', 'kubo-forms' ), __( 'Position 1', 'kubo-forms' ) ),
						),
					),
					array( 'kubo-forms/file', array( 'label' => __( 'CV', 'kubo-forms' ), 'fieldName' => 'cv', 'required' => true, 'fileTypes' => array( 'documents' ), 'maxSize' => 5 ) ),
					array( 'kubo-forms/input', array( 'label' => __( 'LinkedIn or portfolio', 'kubo-forms' ), 'fieldName' => 'portfolio', 'type' => 'url', 'autocomplete' => 'url' ) ),
					array( 'kubo-forms/textarea', array( 'label' => __( 'Why would you like to work with us?', 'kubo-forms' ), 'fieldName' => 'cover_letter', 'required' => true, 'rows' => 8 ) ),
					$privacy,
					$info,
				),
			),
			'feedback' => array(
				'title'       => __( 'Feedback', 'kubo-forms' ),
				'description' => __( 'A rating and what could be better. The email is optional.', 'kubo-forms' ),
				'blocks'      => array(
					array(
						'kubo-forms/choice',
						array(
							'label'     => __( 'How would you rate us?', 'kubo-forms' ),
							'fieldName' => 'rating',
							'required'  => true,
							'display'   => 'radio',
							'options'   => array( __( 'Very good', 'kubo-forms' ), __( 'Good', 'kubo-forms' ), __( 'Fair', 'kubo-forms' ), __( 'Poor', 'kubo-forms' ) ),
						),
					),
					array( 'kubo-forms/textarea', array( 'label' => __( 'What could we do better?', 'kubo-forms' ), 'fieldName' => 'message' ) ),
					array( 'kubo-forms/input', array( 'label' => __( 'Email', 'kubo-forms' ), 'fieldName' => 'email', 'type' => 'email', 'autocomplete' => 'email', 'help' => __( 'Only if you want us to reply.', 'kubo-forms' ) ) ),
					$privacy,
					$info,
				),
			),
			'newsletter' => array(
				'title'       => __( 'Newsletter', 'kubo-forms' ),
				'description' => __( 'An email address and, if they want, a name.', 'kubo-forms' ),
				'blocks'      => array(
					$email,
					array( 'kubo-forms/input', array( 'label' => __( 'Name', 'kubo-forms' ), 'fieldName' => 'name', 'autocomplete' => 'name' ) ),
					array( 'kubo-forms/newsletter', array( 'label' => self::newsletter_label(), 'fieldName' => 'newsletter' ) ),
					$privacy,
					$info,
				),
			),
			'quiz'       => self::quiz( $name, $email, $privacy, $info ),
			'survey'     => self::survey( $privacy, $info ),
			'event'      => self::event( $name, $email, $phone, $privacy, $news, $info ),
			'rating'     => self::rating( $privacy, $info ),
		);
	}

	/*
	 * Las cuatro de 0.10.0 usan lo que hace como Google Forms (0.3.0-0.5.0): el cuestionario, las secciones con saltos,
	 * los ajustes de las respuestas y la lógica condicional. La nube tiene las mismas, con los mismos `fieldName`, los
	 * mismos ids de sección y los mismos ajustes (`backend/src/lib/plantillas-formularios.ts`): lo comprueba la paridad
	 * (`plantillas` en `tests/paridad/casos.json`), también en español, con `bin/es_ES.json`.
	 *
	 * `options` son los ajustes del formulario que trae la plantilla (`Kubo_Forms_Schema::options()`): el selector del
	 * editor los pone al elegirla. Los patrones del insertador solo ponen los bloques.
	 */

	/**
	 * Cuestionario con nota: una pregunta de cada tipo que se corrige sola, con su respuesta correcta, sus puntos y sus
	 * mensajes, y la nota al enviar. El email, para poder mandar la nota después si se cambia a «Después, por email».
	 *
	 * @param array $name    Bloque del nombre.
	 * @param array $email   Bloque del email.
	 * @param array $privacy Bloque de la aceptación.
	 * @param array $info    Bloque de la información básica.
	 * @return array
	 */
	private static function quiz( array $name, array $email, array $privacy, array $info ) {
		$question = function ( $field_name, $label, $display, array $options, array $answers, $points, $correct, $incorrect, array $extra = array() ) {
			return array(
				'kubo-forms/choice',
				array_merge(
					array(
						'label'     => $label,
						'fieldName' => $field_name,
						'required'  => true,
						'display'   => $display,
						'options'   => $options,
						'quiz'      => array(
							'answers'   => $answers,
							'points'    => $points,
							'correct'   => $correct,
							'incorrect' => $incorrect,
						),
					),
					$extra
				),
			);
		};
		$canberra = __( 'Canberra', 'kubo-forms' );
		$mars     = __( 'Mars', 'kubo-forms' );
		$venus    = __( 'Venus', 'kubo-forms' );
		return array(
			'title'       => __( 'Quiz with a score', 'kubo-forms' ),
			'description' => __( 'Questions that mark themselves, with points, feedback and the score when sending.', 'kubo-forms' ),
			'options'     => array(
				'quiz' => array(
					'enabled' => true,
					'release' => 'immediate',
				),
			),
			'blocks'      => array(
				$name,
				array( $email[0], array_merge( $email[1], array( 'help' => __( 'To send you your score if it is published later.', 'kubo-forms' ) ) ) ),
				$question(
					'q_capital',
					__( 'What is the capital of Australia?', 'kubo-forms' ),
					'radio',
					array( __( 'Sydney', 'kubo-forms' ), $canberra, __( 'Melbourne', 'kubo-forms' ), __( 'Perth', 'kubo-forms' ) ),
					array( $canberra ),
					1,
					__( 'Right: Canberra has been the capital since 1913.', 'kubo-forms' ),
					__( 'It is Canberra, built as a compromise between Sydney and Melbourne.', 'kubo-forms' )
				),
				$question(
					'q_planets',
					__( 'Which of these are planets of the Solar System?', 'kubo-forms' ),
					'checkbox',
					array( $mars, __( 'Pluto', 'kubo-forms' ), $venus, __( 'The Moon', 'kubo-forms' ) ),
					array( $mars, $venus ),
					2,
					__( 'Right: Mars and Venus. Pluto has been a dwarf planet since 2006.', 'kubo-forms' ),
					__( 'They are Mars and Venus: Pluto is a dwarf planet and the Moon is a satellite.', 'kubo-forms' ),
					array( 'help' => __( 'Choose all that apply.', 'kubo-forms' ) )
				),
				$question(
					'q_hexagon',
					__( 'How many sides does a hexagon have?', 'kubo-forms' ),
					'select',
					array( '5', '6', '7', '8' ),
					array( '6' ),
					1,
					'',
					__( 'A hexagon has six sides.', 'kubo-forms' ),
					array( 'placeholder' => __( 'Choose one', 'kubo-forms' ) )
				),
				array(
					'kubo-forms/input',
					array(
						'label'     => __( 'Which gas do plants take from the air to make their food?', 'kubo-forms' ),
						'fieldName' => 'q_gas',
						'required'  => true,
						'help'      => __( 'A short answer.', 'kubo-forms' ),
						'quiz'      => array(
							'answers'   => array( __( 'Carbon dioxide', 'kubo-forms' ), 'CO2' ),
							'points'    => 1,
							'correct'   => '',
							'incorrect' => __( 'It is carbon dioxide (CO2).', 'kubo-forms' ),
						),
					),
				),
				$question(
					'q_war',
					__( 'In which year did the Second World War end?', 'kubo-forms' ),
					'radio',
					array( '1918', '1939', '1945', '1989' ),
					array( '1945' ),
					1,
					'',
					__( 'It ended in 1945.', 'kubo-forms' )
				),
				$privacy,
				$info,
			),
		);
	}

	/**
	 * Encuesta en varias secciones, con la barra de progreso y saltos: quien no ha usado el producto se salta las
	 * preguntas de uso y va a las suyas, y quien lo ha usado se salta esas y va a la última.
	 *
	 * @param array $privacy Bloque de la aceptación.
	 * @param array $info    Bloque de la información básica.
	 * @return array
	 */
	private static function survey( array $privacy, array $info ) {
		$yes = __( 'Yes', 'kubo-forms' );
		$no  = __( 'No', 'kubo-forms' );
		return array(
			'title'       => __( 'Survey in sections', 'kubo-forms' ),
			'description' => __( 'Sections with a progress bar, and each answer leads to the questions that fit.', 'kubo-forms' ),
			'blocks'      => array(
				array(
					'kubo-forms/choice',
					array(
						'label'     => __( 'Have you used our product?', 'kubo-forms' ),
						'fieldName' => 'used',
						'required'  => true,
						'display'   => 'radio',
						'options'   => array( $yes, $no ),
						'jumps'     => array(
							array(
								'option' => $no,
								'to'     => 'not_yet',
							),
						),
					),
				),
				array(
					'kubo-forms/section',
					array(
						'sectionId'   => 'experience',
						'title'       => __( 'Your experience', 'kubo-forms' ),
						'description' => __( 'A few questions about how you use it.', 'kubo-forms' ),
						'goTo'        => 'next',
					),
				),
				array(
					'kubo-forms/choice',
					array(
						'label'     => __( 'How often do you use it?', 'kubo-forms' ),
						'fieldName' => 'frequency',
						'required'  => true,
						'display'   => 'radio',
						'options'   => array( __( 'Every day', 'kubo-forms' ), __( 'Every week', 'kubo-forms' ), __( 'Every month', 'kubo-forms' ), __( 'Less often', 'kubo-forms' ) ),
					),
				),
				array(
					'kubo-forms/choice',
					array(
						'label'     => __( 'What do you use it for?', 'kubo-forms' ),
						'fieldName' => 'uses',
						'display'   => 'checkbox',
						'options'   => array( __( 'Work', 'kubo-forms' ), __( 'Studies', 'kubo-forms' ), __( 'Personal projects', 'kubo-forms' ), __( 'Other', 'kubo-forms' ) ),
					),
				),
				array(
					'kubo-forms/choice',
					array(
						'label'     => __( 'How satisfied are you?', 'kubo-forms' ),
						'fieldName' => 'satisfaction',
						'required'  => true,
						'display'   => 'radio',
						'options'   => array( __( 'Very satisfied', 'kubo-forms' ), __( 'Satisfied', 'kubo-forms' ), __( 'Neither satisfied nor dissatisfied', 'kubo-forms' ), __( 'Dissatisfied', 'kubo-forms' ), __( 'Very dissatisfied', 'kubo-forms' ) ),
					),
				),
				array( 'kubo-forms/textarea', array( 'label' => __( 'What would you improve?', 'kubo-forms' ), 'fieldName' => 'improve', 'rows' => 4 ) ),
				array(
					'kubo-forms/section',
					array(
						'sectionId'   => 'not_yet',
						'title'       => __( 'Before you try it', 'kubo-forms' ),
						'description' => __( 'Tell us what has held you back.', 'kubo-forms' ),
						// Al terminar la sección anterior (quien sí lo ha usado), se salta esta y va a la última.
						'goTo'        => 'about_you',
					),
				),
				array(
					'kubo-forms/choice',
					array(
						'label'     => __( 'What has stopped you so far?', 'kubo-forms' ),
						'fieldName' => 'reasons',
						'display'   => 'checkbox',
						'options'   => array( __( 'I did not know about it', 'kubo-forms' ), __( 'The price', 'kubo-forms' ), __( 'I use something else', 'kubo-forms' ), __( 'I do not need it', 'kubo-forms' ), __( 'Other', 'kubo-forms' ) ),
					),
				),
				array(
					'kubo-forms/choice',
					array(
						'label'     => __( 'Would you like to try it?', 'kubo-forms' ),
						'fieldName' => 'interest',
						'required'  => true,
						'display'   => 'radio',
						'options'   => array( $yes, __( 'Maybe', 'kubo-forms' ), $no ),
					),
				),
				array(
					'kubo-forms/section',
					array(
						'sectionId'   => 'about_you',
						'title'       => __( 'To finish', 'kubo-forms' ),
						'description' => __( 'Two last questions.', 'kubo-forms' ),
						'goTo'        => 'next',
					),
				),
				array(
					'kubo-forms/choice',
					array(
						'label'       => __( 'How did you hear about us?', 'kubo-forms' ),
						'fieldName'   => 'source',
						'display'     => 'select',
						'placeholder' => __( 'Choose one', 'kubo-forms' ),
						'options'     => array( __( 'Search engine', 'kubo-forms' ), __( 'Social media', 'kubo-forms' ), __( 'A recommendation', 'kubo-forms' ), __( 'Other', 'kubo-forms' ) ),
					),
				),
				array( 'kubo-forms/input', array( 'label' => __( 'Email', 'kubo-forms' ), 'fieldName' => 'email', 'type' => 'email', 'autocomplete' => 'email', 'help' => __( 'Only if you want us to tell you about the results.', 'kubo-forms' ) ) ),
				$privacy,
				$info,
			),
		);
	}

	/**
	 * Inscripción a un evento: los datos, la sesión, las preferencias (talleres, comida y accesibilidad, con lo que
	 * necesita solo si dice que sí) y el consentimiento; la copia para quien la pida y el mensaje de cerrado, listo
	 * para cuando se ponga la fecha de cierre (no hay tope de respuestas que poner: no existe).
	 *
	 * @param array $name    Bloque del nombre.
	 * @param array $email   Bloque del email.
	 * @param array $phone   Bloque del teléfono.
	 * @param array $privacy Bloque de la aceptación.
	 * @param array $news    Bloque de la newsletter.
	 * @param array $info    Bloque de la información básica.
	 * @return array
	 */
	private static function event( array $name, array $email, array $phone, array $privacy, array $news, array $info ) {
		$yes = __( 'Yes', 'kubo-forms' );
		return array(
			'title'       => __( 'Event registration', 'kubo-forms' ),
			'description' => __( 'Details, the session, preferences and consent, with a copy for whoever asks and a closing message.', 'kubo-forms' ),
			'options'     => array(
				'copy'           => true,
				'closed_message' => __( 'Registration for this event is closed.', 'kubo-forms' ),
			),
			'blocks'      => array(
				$name,
				$email,
				$phone,
				array( 'kubo-forms/input', array( 'label' => __( 'Company or organisation', 'kubo-forms' ), 'fieldName' => 'company', 'autocomplete' => 'organization' ) ),
				array(
					'kubo-forms/choice',
					array(
						'label'     => __( 'Which session will you attend?', 'kubo-forms' ),
						'fieldName' => 'session',
						'required'  => true,
						'display'   => 'radio',
						'options'   => array( __( 'Morning (10:00 to 13:00)', 'kubo-forms' ), __( 'Afternoon (16:00 to 19:00)', 'kubo-forms' ), __( 'Both', 'kubo-forms' ) ),
					),
				),
				array(
					'kubo-forms/choice',
					array(
						'label'     => __( 'Which workshops interest you?', 'kubo-forms' ),
						'fieldName' => 'workshops',
						'display'   => 'checkbox',
						'options'   => array( __( 'Workshop 1', 'kubo-forms' ), __( 'Workshop 2', 'kubo-forms' ), __( 'Workshop 3', 'kubo-forms' ) ),
						'help'      => __( 'As many as you like: it helps us plan the rooms.', 'kubo-forms' ),
					),
				),
				array(
					'kubo-forms/choice',
					array(
						'label'       => __( 'Dietary requirements', 'kubo-forms' ),
						'fieldName'   => 'diet',
						'display'     => 'select',
						'placeholder' => __( 'Choose one', 'kubo-forms' ),
						'options'     => array( __( 'None', 'kubo-forms' ), __( 'Vegetarian', 'kubo-forms' ), __( 'Vegan', 'kubo-forms' ), __( 'Gluten-free', 'kubo-forms' ), __( 'Other', 'kubo-forms' ) ),
					),
				),
				array(
					'kubo-forms/choice',
					array(
						'label'     => __( 'Do you need any accessibility support?', 'kubo-forms' ),
						'fieldName' => 'accessibility',
						'display'   => 'radio',
						'options'   => array( __( 'No', 'kubo-forms' ), $yes ),
					),
				),
				array(
					'kubo-forms/textarea',
					array(
						'label'      => __( 'Tell us what you need', 'kubo-forms' ),
						'fieldName'  => 'accessibility_needs',
						'required'   => true,
						'rows'       => 3,
						'conditions' => array(
							'match' => 'all',
							'rules' => array(
								array(
									'field' => 'accessibility',
									'op'    => 'is',
									'value' => $yes,
								),
							),
						),
					),
				),
				$privacy,
				$news,
				$info,
			),
		);
	}

	/**
	 * Valoración: la recomendación de 0 a 10 (NPS), una nota de 1 a 5, el porqué y si se le puede contactar, con el
	 * email solo si dice que sí. No hay un campo de estrellas ni de escala: son opciones únicas.
	 *
	 * @param array $privacy Bloque de la aceptación.
	 * @param array $info    Bloque de la información básica.
	 * @return array
	 */
	private static function rating( array $privacy, array $info ) {
		$yes = __( 'Yes', 'kubo-forms' );
		return array(
			'title'       => __( 'Rating and NPS', 'kubo-forms' ),
			'description' => __( 'How likely they are to recommend you (0 to 10), a score out of 5, why, and whether you may contact them.', 'kubo-forms' ),
			'blocks'      => array(
				array(
					'kubo-forms/choice',
					array(
						'label'     => __( 'How likely are you to recommend us to a friend or colleague?', 'kubo-forms' ),
						'fieldName' => 'nps',
						'required'  => true,
						'display'   => 'radio',
						'options'   => array( '0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '10' ),
						'help'      => __( '0 is not at all likely and 10 is extremely likely.', 'kubo-forms' ),
					),
				),
				array(
					'kubo-forms/choice',
					array(
						'label'     => __( 'Overall, how would you rate your experience?', 'kubo-forms' ),
						'fieldName' => 'rating',
						'required'  => true,
						'display'   => 'radio',
						'options'   => array( __( '5 - Excellent', 'kubo-forms' ), __( '4 - Good', 'kubo-forms' ), __( '3 - Fair', 'kubo-forms' ), __( '2 - Poor', 'kubo-forms' ), __( '1 - Very poor', 'kubo-forms' ) ),
					),
				),
				array( 'kubo-forms/textarea', array( 'label' => __( 'What is the main reason for your score?', 'kubo-forms' ), 'fieldName' => 'reason', 'rows' => 4 ) ),
				array(
					'kubo-forms/choice',
					array(
						'label'     => __( 'May we contact you about your answers?', 'kubo-forms' ),
						'fieldName' => 'contact',
						'required'  => true,
						'display'   => 'radio',
						'options'   => array( $yes, __( 'No', 'kubo-forms' ) ),
					),
				),
				array(
					'kubo-forms/input',
					array(
						'label'        => __( 'Email', 'kubo-forms' ),
						'fieldName'    => 'email',
						'type'         => 'email',
						'required'     => true,
						'autocomplete' => 'email',
						'conditions'   => array(
							'match' => 'all',
							'rules' => array(
								array(
									'field' => 'contact',
									'op'    => 'is',
									'value' => $yes,
								),
							),
						),
					),
				),
				$privacy,
				$info,
			),
		);
	}

	/**
	 * Los ajustes que trae una plantilla, limpios (`Kubo_Forms_Schema::options()`), o null si no trae ninguno.
	 *
	 * @param string $slug Plantilla.
	 * @return array|null
	 */
	public static function options( $slug ) {
		$all = self::all();
		return isset( $all[ $slug ]['options'] ) ? Kubo_Forms_Schema::options( $all[ $slug ]['options'] ) : null;
	}

	/**
	 * Los bloques de una plantilla, en el formato de `template` de register_post_type().
	 *
	 * @param string $slug Plantilla.
	 * @return array
	 */
	public static function blocks( $slug ) {
		$all = self::all();
		return isset( $all[ $slug ] ) ? $all[ $slug ]['blocks'] : array();
	}

	/**
	 * El HTML de bloques de una plantilla, como lo guarda el editor.
	 *
	 * @param string $slug Plantilla.
	 * @return string
	 */
	public static function content( $slug ) {
		$blocks = array();
		foreach ( self::blocks( $slug ) as $block ) {
			$blocks[] = array(
				'blockName'    => $block[0],
				'attrs'        => $block[1],
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			);
		}
		return serialize_blocks( $blocks );
	}

	/**
	 * Las plantillas para el selector del editor.
	 *
	 * @return array Lista de name, title, description, fields (etiquetas), content y options (los ajustes que trae, o null).
	 */
	public static function for_editor() {
		$out = array();
		foreach ( self::all() as $slug => $template ) {
			$out[] = array(
				'name'        => $slug,
				'title'       => $template['title'],
				'description' => $template['description'],
				'fields'      => array_values(
					array_filter(
						array_map(
							function ( $block ) {
								return isset( $block[1]['label'] ) ? wp_strip_all_tags( $block[1]['label'] ) : '';
							},
							$template['blocks']
						)
					)
				),
				'content'     => self::content( $slug ),
				'options'     => self::options( $slug ),
			);
		}
		return $out;
	}

	/**
	 * Las plantillas como patrones del insertador, solo en el editor de un formulario.
	 */
	public static function register_patterns() {
		if ( self::$registered || ! function_exists( 'register_block_pattern' ) ) {
			return;
		}
		self::$registered = true;
		register_block_pattern_category( self::CATEGORY, array( 'label' => __( 'Kubo Forms', 'kubo-forms' ) ) );
		foreach ( self::all() as $slug => $template ) {
			register_block_pattern(
				'kubo-forms/' . $slug,
				array(
					'title'       => $template['title'],
					'description' => $template['description'],
					'categories'  => array( self::CATEGORY ),
					'postTypes'   => array( Kubo_Forms_Forms::POST_TYPE ),
					'content'     => self::content( $slug ),
				)
			);
		}
	}

	/**
	 * El texto de la casilla de newsletter. Dice para qué y que se puede dejar: es lo que Kubo Mail guarda como
	 * prueba del consentimiento.
	 *
	 * @return string
	 */
	public static function newsletter_label() {
		return __( 'I want to receive news by email. I can unsubscribe at any time.', 'kubo-forms' );
	}

	/**
	 * El texto de la casilla de privacidad: con enlace a la política del sitio, si la tiene.
	 *
	 * @return string
	 */
	public static function privacy_label() {
		$url = function_exists( 'get_privacy_policy_url' ) ? get_privacy_policy_url() : '';
		if ( '' === $url ) {
			return __( 'I have read and accept the privacy policy.', 'kubo-forms' );
		}
		/* translators: %s: URL of the site's privacy policy */
		return sprintf( __( 'I have read and accept the <a href="%s">privacy policy</a>.', 'kubo-forms' ), esc_url( $url ) );
	}
}
