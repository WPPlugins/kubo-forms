<?php
/**
 * El admin: la página de ajustes, las columnas de la lista de formularios y el panel del editor.
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lo que se ve en wp-admin y no es la pantalla de envíos (fase 2c).
 */
final class Kubo_Forms_Admin {

	const PAGE = 'kubo-forms-settings';

	/** La acción de admin-post.php de la tarjeta de la cuenta (y su nonce). */
	const CUENTA_ACTION = 'kubo_forms_cuenta';

	/**
	 * Engancha todo.
	 */
	public static function boot() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'enqueue_block_editor_assets', array( __CLASS__, 'editor_assets' ) );
		add_filter( 'manage_' . Kubo_Forms_Forms::POST_TYPE . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . Kubo_Forms_Forms::POST_TYPE . '_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( KUBO_FORMS_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_post_' . self::CUENTA_ACTION, array( __CLASS__, 'handle_cuenta' ) );
	}

	/**
	 * Kubo Forms → Ajustes.
	 */
	public static function menu() {
		add_submenu_page(
			'edit.php?post_type=' . Kubo_Forms_Forms::POST_TYPE,
			__( 'Kubo Forms settings', 'kubo-forms' ),
			__( 'Settings', 'kubo-forms' ),
			'manage_options',
			self::PAGE,
			array( __CLASS__, 'render_settings' )
		);
	}

	/**
	 * La URL de la página de ajustes.
	 *
	 * @return string
	 */
	public static function settings_url() {
		return admin_url( 'edit.php?post_type=' . Kubo_Forms_Forms::POST_TYPE . '&page=' . self::PAGE );
	}

	/**
	 * «Ajustes» junto a «Desactivar» en la lista de plugins.
	 *
	 * @param string[] $links Enlaces.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		array_unshift( $links, sprintf( '<a href="%1$s">%2$s</a>', esc_url( self::settings_url() ), esc_html__( 'Settings', 'kubo-forms' ) ) );
		return $links;
	}

	/**
	 * Los ajustes generales, con la API de ajustes de WordPress (nonce y capacidad los pone ella).
	 */
	public static function register_settings() {
		register_setting(
			'kubo_forms',
			Kubo_Forms_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'Kubo_Forms_Settings', 'sanitize_options' ),
				'default'           => array(),
			)
		);
		// Las secciones se pintan a mano, en tarjetas (render_settings()): la API de ajustes guarda y comprueba.
	}

	/**
	 * El campo del aviso por defecto.
	 */
	public static function field_notify_to() {
		$saved = get_option( Kubo_Forms_Settings::OPTION, array() );
		printf(
			'<input type="text" class="regular-text" id="kubo_forms_notify_to" name="%1$s[notify_to]" value="%2$s" placeholder="%3$s"><p class="description">%4$s</p>',
			esc_attr( Kubo_Forms_Settings::OPTION ),
			esc_attr( is_array( $saved ) && isset( $saved['notify_to'] ) ? $saved['notify_to'] : '' ),
			esc_attr( (string) get_option( 'admin_email' ) ),
			esc_html__( 'One or more addresses, separated by commas. Empty: the site administration email. Each form can use its own in its settings.', 'kubo-forms' )
		);
	}

	/**
	 * Kubo Mail: la casilla que enciende el paso de las altas (apagada hasta que el dueño la marque, 0.10.2) y, si su
	 * plugin está conectado, adónde van; si no, qué haría. Como «Más de Kubo» (`Kubo_Forms_Admin_UI::family()`), solo
	 * en las pantallas del plugin: la directriz 11 de wordpress.org no admite avisos de otros productos en el escritorio
	 * ni en el resto del admin.
	 */
	public static function section_kubo_mail() {
		printf(
			'<label><input type="checkbox" name="%1$s[kubo_mail_opt_in]" value="1"%2$s> %3$s</label><p class="description">%4$s</p>',
			esc_attr( Kubo_Forms_Settings::OPTION ),
			checked( Kubo_Forms_Kubo_Mail::enabled(), true, false ),
			esc_html__( 'Send newsletter sign-ups to Kubo Mail', 'kubo-forms' ),
			esc_html__( 'Off until you turn it on. When it is on and the Kubo Mail plugin is connected on this site, Kubo Forms hands that plugin the email and name of whoever ticks a form’s newsletter checkbox, the text they accepted, the page and the chosen list, and that plugin adds them to your Kubo Mail list after they confirm their email. Nothing else from the form is passed on.', 'kubo-forms' )
		);
		if ( Kubo_Forms_Kubo_Mail::available() && ! Kubo_Forms_Kubo_Mail::enabled() ) {
			printf(
				'<p><span class="kf-estado kf-estado--aviso">%1$s</span></p><p>%2$s</p>',
				esc_html__( 'Kubo Mail plugin connected · not sending', 'kubo-forms' ),
				esc_html__( 'Sign-ups are not handed to Kubo Mail until you tick the box above and save. Until then, the answer is saved with each submission and in the CSV.', 'kubo-forms' )
			);
			return;
		}
		if ( Kubo_Forms_Kubo_Mail::available() && ! Kubo_Forms_Kubo_Mail::has_list() ) {
			// Conectado y sin listas: el alta no tiene adónde ir. Se dice aquí y en el bloque, y cada envío lo anota.
			$url = Kubo_Forms_Kubo_Mail::settings_url();
			printf(
				'<p><span class="dashicons dashicons-warning" style="color:#996800" aria-hidden="true"></span> %1$s%2$s</p>',
				esc_html( Kubo_Forms_Kubo_Mail::no_list_notice() ),
				'' !== $url ? ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Kubo Mail settings', 'kubo-forms' ) . '</a>' : ''
			);
			return;
		}
		if ( Kubo_Forms_Kubo_Mail::available() ) {
			$list = Kubo_Forms_Kubo_Mail::list_name();
			printf(
				'<p><span class="dashicons dashicons-yes-alt" style="color:#00701a" aria-hidden="true"></span> %s</p>',
				esc_html(
					'' !== $list
						/* translators: %s: Kubo Mail list name */
						? sprintf( __( 'Connected. Whoever ticks a form’s newsletter checkbox joins your list “%s”, after confirming their email.', 'kubo-forms' ), $list )
						: __( 'Connected. Whoever ticks a form’s newsletter checkbox joins your list, after confirming their email.', 'kubo-forms' )
				)
			);
			if ( Kubo_Forms_Kubo_Mail::supports_lists() ) {
				printf( '<p class="description">%s</p>', esc_html__( 'Each form can send its newsletter checkbox to another of your Kubo Mail lists: choose it in the checkbox’s settings, in the form editor.', 'kubo-forms' ) );
			}
			return;
		}
		printf(
			'<p>%1$s</p><p><a href="%2$s" target="_blank" rel="noopener">%3$s</a></p>',
			esc_html__( 'Add the newsletter checkbox to a form, install and connect the Kubo Mail plugin and tick the box above: whoever ticks the checkbox will join your Kubo Mail list, with double opt-in and the proof of their consent. Without it, the answer is saved with each submission and in the CSV.', 'kubo-forms' ),
			esc_url( 'https://kubomail.app' ),
			esc_html__( 'About Kubo Mail', 'kubo-forms' )
		);
	}

	/**
	 * La explicación de la sección de datos.
	 */
	public static function section_data() {
		printf(
			'<p>%s</p>',
			esc_html__( 'Submissions are saved in this site’s database. Each form deletes its own after the period chosen in its settings (12 months by default), and spam after 14 days.', 'kubo-forms' )
		);
	}

	/**
	 * La casilla de borrar los datos al borrar el plugin.
	 */
	public static function field_delete_data() {
		printf(
			'<label><input type="checkbox" name="%1$s[delete_data]" value="1"%2$s> %3$s</label><p class="description">%4$s</p>',
			esc_attr( Kubo_Forms_Settings::OPTION ),
			checked( Kubo_Forms_Settings::defaults()['delete_data'], true, false ),
			esc_html__( 'Also delete all forms and submissions', 'kubo-forms' ),
			esc_html__( 'Off by default: deleting the plugin to reinstall it keeps your forms and the leads they received.', 'kubo-forms' )
		);
	}

	/**
	 * Kubo CRM: con el plugin de Kubo CRM conectado, que se manda por él (sin clave aquí); si no, la clave de conexión
	 * (se prueba al guardarla), qué se manda y cómo va la cola.
	 */
	public static function section_kubo_crm() {
		$name   = Kubo_Forms_Settings::OPTION;
		$plugin = Kubo_Forms_Kubo_Crm::plugin_status();
		// La casilla que enciende el reparto (0.10.2): conectar el plugin de Kubo CRM o pegar la clave dice por dónde,
		// no que se manden los envíos. Apagada hasta que el dueño la marque.
		printf(
			'<label><input type="checkbox" name="%1$s[crm_opt_in]" value="1"%2$s> %3$s</label><p class="description">%4$s</p>',
			esc_attr( $name ),
			checked( Kubo_Forms_Kubo_Crm::enabled(), true, false ),
			esc_html__( 'Send submissions to Kubo CRM', 'kubo-forms' ),
			esc_html__( 'Off until you turn it on. When it is on, each valid submission of the forms that do not stay out becomes a lead in Kubo CRM: through the Kubo CRM plugin if it is connected on this site, or else through the connection key below. Spam, files and the newsletter checkbox are not sent.', 'kubo-forms' )
		);
		if ( Kubo_Forms_Kubo_Crm::available() && ! Kubo_Forms_Kubo_Crm::enabled() ) {
			printf(
				'<p><span class="kf-estado kf-estado--aviso">%1$s</span> %2$s</p>',
				esc_html__( 'Not sending', 'kubo-forms' ),
				esc_html__( 'Kubo CRM is connected, but no submission is sent to it until you tick the box above and save.', 'kubo-forms' )
			);
		}
		if ( is_array( $plugin ) && ! empty( $plugin['conectado'] ) ) {
			self::crm_by_plugin( $plugin );
			return;
		}
		if ( is_array( $plugin ) ) {
			printf(
				'<p class="description">%1$s <a href="%2$s">%3$s</a></p>',
				esc_html__( 'The Kubo CRM plugin is installed but not connected. Connect it in its settings and Kubo Forms will send through it, with no key here. Until then, Kubo Forms uses its own connection below.', 'kubo-forms' ),
				esc_url( Kubo_Forms_Kubo_Crm::plugin_settings_url() ),
				esc_html__( 'Kubo CRM plugin settings', 'kubo-forms' )
			);
		}
		if ( Kubo_Forms_Kubo_Crm::connected() ) {
			$connection = Kubo_Forms_Kubo_Crm::connection();
			$counts     = Kubo_Forms_Kubo_Crm::queue_counts();
			printf(
				'<p><span class="kf-estado kf-estado--ok">%1$s</span> <code>%2$s</code>%3$s</p>',
				esc_html__( 'Connected', 'kubo-forms' ),
				esc_html( Kubo_Forms_Kubo_Crm::prefix( $connection['token'] ) ),
				'' !== $connection['name'] ? ' · ' . esc_html( $connection['name'] ) : ''
			);
			echo '<p>' . esc_html__( 'With sending on, each valid submission becomes a lead in Kubo CRM, a moment after it is saved. Spam, files and the newsletter checkbox are not sent. Each form can stay out in its settings, in the editor.', 'kubo-forms' ) . '</p>';
			if ( $counts['pending'] || $counts['failed'] ) {
				printf(
					'<p class="description">%s</p>',
					esc_html(
						sprintf(
							/* translators: 1: submissions waiting to be sent; 2: submissions that could not be sent */
							__( 'Waiting to be sent: %1$d. Not sent: %2$d (open the submission to see why and retry).', 'kubo-forms' ),
							$counts['pending'],
							$counts['failed']
						)
					)
				);
			}
			printf(
				'<label><input type="checkbox" name="%1$s[crm_disconnect]" value="1"> %2$s</label>',
				esc_attr( $name ),
				esc_html__( 'Disconnect Kubo CRM', 'kubo-forms' )
			);
			return;
		}
		printf(
			'<p>%1$s</p><label class="kf-campo-etiqueta" for="kubo_forms_crm_key">%2$s</label><input type="text" id="kubo_forms_crm_key" name="%3$s[crm_key]" value="" autocomplete="off" spellcheck="false" placeholder="kbw_…"><p class="description">%4$s</p><p><a href="%5$s" target="_blank" rel="noopener">%6$s</a></p>',
			esc_html__( 'Send each submission to Kubo CRM as a lead: with follow-ups, reminders and the whole pipeline. Nothing is sent until you paste the connection key here and tick “Send submissions to Kubo CRM”.', 'kubo-forms' ),
			esc_html__( 'Connection key', 'kubo-forms' ),
			esc_attr( $name ),
			esc_html__( 'In Kubo CRM: Integrations → Webhook (or WordPress). Paste the key (kbw_…) or the whole address. It is tested when you save.', 'kubo-forms' ),
			esc_url( 'https://kubocrm.com/?utm_source=kubo-forms&utm_medium=plugin' ),
			esc_html__( 'About Kubo CRM', 'kubo-forms' )
		);
	}

	/**
	 * Kubo CRM por su plugin: una sola conexión, la suya. Sin campo para la clave; si Kubo Forms aún guarda la suya,
	 * se dice que no se usa (salvo para lo que ya esperaba en su cola) y se puede quitar.
	 *
	 * @param array $plugin Kubo_Forms_Kubo_Crm::plugin_status().
	 */
	private static function crm_by_plugin( array $plugin ) {
		printf(
			'<p><span class="kf-estado kf-estado--ok">%1$s</span></p><p>%2$s</p>',
			esc_html__( 'Sent through the Kubo CRM plugin (connected)', 'kubo-forms' ),
			esc_html__( 'With sending on, each valid submission is handed to the Kubo CRM plugin, which sends it with its own connection and retries if Kubo CRM does not answer. There is no key to paste here. Spam, files and the newsletter checkbox are not sent. Each form can stay out in its settings, in the editor, or be switched off in the Kubo CRM plugin’s settings.', 'kubo-forms' )
		);
		if ( isset( $plugin['kubo_forms'] ) && 'apagado' === $plugin['kubo_forms'] ) {
			printf( '<p><span class="kf-estado kf-estado--aviso">%s</span></p>', esc_html__( 'Kubo Forms is switched off in the Kubo CRM plugin’s settings: no submission goes to Kubo CRM.', 'kubo-forms' ) );
		}
		printf( '<p><a href="%1$s">%2$s</a></p>', esc_url( Kubo_Forms_Kubo_Crm::plugin_settings_url() ), esc_html__( 'Kubo CRM plugin settings', 'kubo-forms' ) );
		if ( ! Kubo_Forms_Kubo_Crm::connected() ) {
			return;
		}
		$counts = Kubo_Forms_Kubo_Crm::queue_counts();
		printf(
			'<p class="description">%s</p>',
			esc_html(
				sprintf(
					/* translators: %s: start of the connection key, such as kbw_AbCd… */
					__( 'Kubo Forms still has its own connection key (%s), but it is not used while the Kubo CRM plugin is connected.', 'kubo-forms' ),
					Kubo_Forms_Kubo_Crm::prefix( Kubo_Forms_Kubo_Crm::connection()['token'] )
				)
			)
		);
		if ( $counts['pending'] || $counts['failed'] ) {
			printf(
				'<p class="description">%s</p>',
				esc_html(
					sprintf(
						/* translators: 1: submissions waiting to be sent; 2: submissions that could not be sent */
						__( 'What was already waiting in its queue is still sent through it. Waiting to be sent: %1$d. Not sent: %2$d.', 'kubo-forms' ),
						$counts['pending'],
						$counts['failed']
					)
				)
			);
		}
		printf(
			'<label><input type="checkbox" name="%1$s[crm_disconnect]" value="1"> %2$s</label>',
			esc_attr( Kubo_Forms_Settings::OPTION ),
			esc_html__( 'Remove Kubo Forms’ own connection key', 'kubo-forms' )
		);
	}

	/**
	 * Kubo Analytics: la conversión, con el tracker que ya esté en la página. Apagada hasta que el dueño la marque
	 * (0.10.1): ni al instalar ni al actualizar se enciende sola.
	 */
	public static function section_kubo_analytics() {
		printf(
			'<label><input type="checkbox" name="%1$s[analytics_opt_in]" value="1"%2$s> %3$s</label><p class="description">%4$s</p>',
			esc_attr( Kubo_Forms_Settings::OPTION ),
			checked( Kubo_Forms_Settings::defaults()['analytics'], true, false ),
			esc_html__( 'Count each submission as a conversion in Kubo Analytics', 'kubo-forms' ),
			esc_html__( 'Off until you turn it on. When it is on and the Kubo Analytics tracker is on the page, each submission accepted by the server sends the event “kubo_forms_submit” with the form’s name, never what was written, from the visitor’s browser through that tracker. Create a goal for that event in Kubo Analytics. Without the tracker, nothing happens.', 'kubo-forms' )
		);
	}

	/**
	 * La tarjeta «Cuenta de Kubo Forms»: sin cuenta, qué es y el alta; pendiente, el enlace del correo; conectada, la
	 * cuota, el interruptor del relé y los destinatarios. Pinta lo guardado: solo pregunta al servidor si ya hay
	 * cuenta y la última vez fue hace más de 5 minutos (`Kubo_Forms_Cuenta::actualizar()`).
	 */
	public static function section_cuenta() {
		if ( Kubo_Forms_Cuenta::exists() ) {
			$updated = Kubo_Forms_Cuenta::actualizar();
			if ( is_wp_error( $updated ) && 'kubo_forms_cuenta_clave_no_valida' === $updated->get_error_code() ) {
				self::cuenta_notice( 'error', $updated->get_error_message() );
			}
		}
		$cuenta = Kubo_Forms_Cuenta::get();
		echo '<div class="kf-tarjeta kf-cuenta" id="kubo-forms-cuenta"><h2 class="kf-seccion">' . esc_html__( 'Kubo Forms account', 'kubo-forms' ) . '</h2>';
		$notice = get_transient( self::cuenta_notice_key() );
		if ( is_array( $notice ) && isset( $notice['type'], $notice['message'] ) ) {
			delete_transient( self::cuenta_notice_key() );
			printf(
				'<div class="notice notice-%1$s inline"><p>%2$s</p></div>',
				'error' === $notice['type'] ? 'error' : 'success',
				esc_html( (string) $notice['message'] )
			);
		}
		if ( $cuenta['suspendida'] ) {
			self::cuenta_suspendida( $cuenta );
		}

		if ( 'conectado' === $cuenta['estado'] ) {
			self::cuenta_conectada( $cuenta );
		} elseif ( 'pendiente' === $cuenta['estado'] ) {
			printf(
				'<p><span class="kf-estado kf-estado--aviso">%1$s</span></p><p>%2$s</p>',
				esc_html__( 'Waiting for confirmation', 'kubo-forms' ),
				esc_html(
					'' !== $cuenta['email']
						/* translators: %s: masked email address, such as a••@example.com */
						? sprintf( __( 'We have sent a link to %s. Click it to connect the site.', 'kubo-forms' ), $cuenta['email'] )
						: __( 'We have sent you a link by email. Click it to connect the site.', 'kubo-forms' )
				)
			);
			echo '<p class="description">' . esc_html__( 'Until then, notifications go out through WordPress as always. If the email does not arrive, look in the spam folder.', 'kubo-forms' ) . '</p>';
			self::cuenta_form_open();
			printf(
				'<p class="kf-cuenta-botones"><button type="submit" name="do" value="actualizar" class="kf-boton kf-boton--primario">%1$s</button> <button type="submit" name="do" value="desconectar" class="kf-boton">%2$s</button></p></form>',
				esc_html__( 'I have clicked it', 'kubo-forms' ),
				esc_html__( 'Cancel', 'kubo-forms' )
			);
		} else {
			self::cuenta_alta();
		}
		echo '</div>';
	}

	/**
	 * Sin cuenta: qué es, qué se manda y el alta.
	 */
	private static function cuenta_alta() {
		$urls = Kubo_Forms_Cuenta::legal_urls();
		printf(
			'<p>%1$s</p><p>%2$s</p>',
			esc_html__( 'Send your form notifications through Kubo’s mail server, which is more reliable than the one many hosts provide. 100 a month are free, 5,000 with Pro; if they run out or something fails, they go out through WordPress as always.', 'kubo-forms' ),
			esc_html__( 'What is sent to Kubo: your account email and this site’s address, now; and with each notification, its recipients, subject and text, which Kubo does not keep. Automatic replies to visitors always go out through WordPress.', 'kubo-forms' )
		);
		// Sin conectar, también: quien pagó Pro busca dónde pegar la licencia, y no hay dónde (0.6.0).
		printf(
			'<p class="description">%1$s <a href="#kubo_forms_cuenta_email">%2$s</a></p>',
			esc_html__( 'Paid for Kubo Forms Pro? Pro goes with your Kubo Forms account: there is no license key to paste. Connect this site with the same email you paid with.', 'kubo-forms' ),
			esc_html__( 'Connect this site', 'kubo-forms' )
		);
		self::cuenta_form_open();
		printf(
			'<input type="hidden" name="do" value="registrar"><label class="kf-campo-etiqueta" for="kubo_forms_cuenta_email">%1$s</label><input type="email" id="kubo_forms_cuenta_email" name="email" value="%2$s" required autocomplete="email"><p class="description">%3$s</p>',
			esc_html__( 'Account email', 'kubo-forms' ),
			esc_attr( (string) get_option( 'admin_email' ) ),
			esc_html__( 'We will send a link here to confirm it. Notifications to this address go through Kubo Forms straight away.', 'kubo-forms' )
		);
		printf(
			'<p><label><input type="checkbox" name="comercial" value="1"> %s</label></p>',
			esc_html( Kubo_Forms_Cuenta::comercial_texto() )
		);
		echo '<p class="description">' . wp_kses(
			sprintf(
				/* translators: 1: link to the terms, 2: link to the privacy policy */
				__( 'By creating the account you accept the %1$s and the %2$s of Kubo Forms.', 'kubo-forms' ),
				sprintf( '<a href="%1$s" target="_blank" rel="noopener">%2$s</a>', esc_url( $urls['terms'] ), esc_html__( 'terms', 'kubo-forms' ) ),
				sprintf( '<a href="%1$s" target="_blank" rel="noopener">%2$s</a>', esc_url( $urls['privacy'] ), esc_html__( 'privacy policy', 'kubo-forms' ) )
			),
			array(
				'a' => array(
					'href'   => true,
					'target' => true,
					'rel'    => true,
				),
			)
		) . '</p>';
		printf( '<p><button type="submit" class="kf-boton kf-boton--primario">%s</button></p></form>', esc_html__( 'Create account and connect this site', 'kubo-forms' ) );
	}

	/**
	 * Suspendida desde el panel de Kubo (0.2.5): qué pasa con los avisos y dónde ver el motivo. El resto de la tarjeta
	 * sigue debajo: desconectar y borrar la cuenta valen igual.
	 *
	 * @param array $cuenta Kubo_Forms_Cuenta::get().
	 */
	private static function cuenta_suspendida( array $cuenta ) {
		echo '<div class="notice notice-error inline"><p>' . wp_kses(
			sprintf(
				/* translators: %s: the Kubo Forms app, such as app.kuboforms.com */
				__( 'Your Kubo Forms account is suspended. Your forms’ notifications go out through WordPress in the meantime. Sign in at %s to see why.', 'kubo-forms' ),
				sprintf( '<a href="%1$s" target="_blank" rel="noopener">%2$s</a>', esc_url( $cuenta['app'] ), esc_html( Kubo_Forms_Cuenta::app_host() ) )
			),
			array(
				'a' => array(
					'href'   => true,
					'target' => true,
					'rel'    => true,
				),
			)
		) . '</p></div>';
	}

	/**
	 * La app de Kubo Forms con la misma cuenta (0.8.0): «Entrar en la app» si ya tiene contraseña; si no, «Crear tu
	 * contraseña de la app», que pide al servidor un enlace al email de la cuenta. Con un servidor de antes, el enlace a la
	 * app sin más.
	 *
	 * @param array $cuenta Kubo_Forms_Cuenta::get().
	 */
	private static function app_cuenta( array $cuenta ) {
		$app    = $cuenta['cache']['app_cuenta'];
		$entrar = Kubo_Forms_Cuenta::APP . '/login';
		printf( '<h3 class="kf-campo-etiqueta">%s</h3>', esc_html__( 'Kubo Forms app', 'kubo-forms' ) );
		if ( is_array( $app ) && ! $app['reclamada'] ) {
			echo '<p class="description">' . esc_html__( 'Your account also works in the Kubo Forms app, with your cloud forms and your plan. Create your password with a link we send to the account email.', 'kubo-forms' ) . '</p>';
			self::cuenta_form_open();
			printf(
				'<input type="hidden" name="do" value="contrasena_app"><p><button type="submit" class="kf-boton">%s</button></p></form>',
				esc_html__( 'Create your app password', 'kubo-forms' )
			);
			return;
		}
		printf(
			'<p><a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s<span class="screen-reader-text"> %3$s</span></a></p>',
			esc_url( $entrar ),
			esc_html__( 'Sign in to the app', 'kubo-forms' ),
			/* translators: accessibility text */
			esc_html__( '(opens in a new tab)', 'kubo-forms' )
		);
	}

	/**
	 * Los avisos del mes por el relé (0.7.0): la cifra, una barra de adorno y, desde el 80 %, un aviso discreto con
	 * «Upgrade to Pro» o «Manage plan». La cuota la cuenta y la aplica el servidor (100 en Gratis, 5.000 en Pro); aquí solo
	 * se enseña, y agotada no se pierde nada: los avisos salen por WordPress (directriz 5). La usan Ajustes e Inicio.
	 *
	 * @param array      $cuota usados, limite.
	 * @param array|null $plan  Kubo_Forms_Cuenta::get()['cache']['plan'].
	 */
	public static function cuota( array $cuota, $plan ) {
		$parte = $cuota['limite'] > 0 ? min( 1, $cuota['usados'] / $cuota['limite'] ) : 1;
		printf(
			'<p><strong>%1$s</strong></p><div class="kf-barra" aria-hidden="true"><span class="kf-barra-uso%2$s" style="width:%3$d%%"></span></div>',
			esc_html(
				sprintf(
					/* translators: 1: notifications sent this month; 2: notifications included each month */
					__( '%1$s of %2$s notifications this month', 'kubo-forms' ),
					number_format_i18n( $cuota['usados'] ),
					number_format_i18n( $cuota['limite'] )
				)
			),
			$parte >= 0.8 ? ' kf-barra-uso--aviso' : '',
			(int) round( $parte * 100 )
		);
		if ( $parte < 0.8 ) {
			return;
		}
		$pro       = is_array( $plan ) && 'pro' === $plan['nombre'];
		$gestionar = is_array( $plan ) ? $plan['gestionar'] : Kubo_Forms_Cuenta::APP . '/configuracion/plan';
		printf(
			'<p><span class="kf-estado kf-estado--aviso">%1$s</span> %2$s <a href="%3$s" target="_blank" rel="noopener noreferrer">%4$s<span class="screen-reader-text"> %5$s</span></a></p>',
			$parte >= 1 ? esc_html__( 'This month’s notifications are used up', 'kubo-forms' ) : esc_html__( 'Close to this month’s limit', 'kubo-forms' ),
			esc_html__( 'When they run out, notifications go out through WordPress as always: none are lost.', 'kubo-forms' ),
			esc_url( $gestionar ),
			$pro ? esc_html__( 'Manage plan', 'kubo-forms' ) : esc_html__( 'Upgrade to Pro (5,000 a month)', 'kubo-forms' ),
			/* translators: accessibility text */
			esc_html__( '(opens in a new tab)', 'kubo-forms' )
		);
	}

	/**
	 * El plan de la nube (0.6.0): «Gratis» o «Pro hasta el …» con su renovación, el uso de la nube frente a sus topes, un
	 * aviso discreto cerca de un tope y «Gestionar plan» (Configuración → Plan de la app, en otra pestaña). **Solo se
	 * enseña**, en esta tarjeta de Ajustes: nada de WordPress se cuenta ni se limita (directriz 5), y no hay avisos en el
	 * resto del admin (directriz 11). Sin `plan` (un servidor de antes), no pinta nada.
	 *
	 * @param array|null $plan Kubo_Forms_Cuenta::get()['cache']['plan'].
	 */
	private static function plan( $plan ) {
		if ( ! is_array( $plan ) ) {
			return;
		}
		printf( '<h3 class="kf-campo-etiqueta">%s</h3>', esc_html__( 'Plan', 'kubo-forms' ) );
		if ( 'pro' === $plan['nombre'] ) {
			$nombre = $plan['hasta']
				/* translators: %s: date until which the Pro plan is paid */
				? sprintf( __( 'Pro until %s', 'kubo-forms' ), wp_date( get_option( 'date_format' ), $plan['hasta'] ) )
				: __( 'Pro', 'kubo-forms' );
			printf( '<p><span class="kf-estado kf-estado--ok">%1$s</span> %2$s</p>', esc_html( $nombre ), esc_html( self::renovacion( $plan ) ) );
		} else {
			printf( '<p><span class="kf-estado kf-estado--neutro">%s</span></p>', esc_html__( 'Free', 'kubo-forms' ) );
		}

		if ( $plan['nube'] ) {
			$f = $plan['nube']['formularios'];
			$r = $plan['nube']['respuestas'];
			printf(
				'<p>%1$s<br>%2$s</p>',
				esc_html(
					sprintf(
						/* translators: 1: forms in the cloud; 2: forms included in the plan */
						__( 'Cloud forms: %1$s of %2$s', 'kubo-forms' ),
						number_format_i18n( $f['usados'] ),
						number_format_i18n( $f['limite'] )
					)
				),
				esc_html(
					sprintf(
						/* translators: 1: responses to cloud forms this month; 2: responses included each month */
						__( 'Cloud responses this month: %1$s of %2$s', 'kubo-forms' ),
						number_format_i18n( $r['usados'] ),
						number_format_i18n( $r['limite'] )
					)
				)
			);
			// Discreto y solo aquí: a partir del 80 % de cualquiera de los dos topes de la nube.
			$cerca = false;
			foreach ( array( $f, $r ) as $u ) {
				if ( $u['limite'] > 0 && $u['usados'] >= 0.8 * $u['limite'] ) {
					$cerca = true;
				}
			}
			if ( $cerca ) {
				printf( '<p><span class="kf-estado kf-estado--aviso">%s</span></p>', esc_html__( 'Close to a limit of your cloud plan', 'kubo-forms' ) );
			}
		} elseif ( ! $plan['app'] ) {
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: %s: host of the Kubo Forms app (app.kuboforms.com) */
					__( 'The plan is managed in the Kubo Forms app (%s), signing in with this same email.', 'kubo-forms' ),
					Kubo_Forms_Cuenta::app_host()
				)
			) . '</p>';
		}
		echo '<p class="description">' . esc_html__( 'In WordPress, Kubo Forms has no limits: the plan only counts the forms you host in the Kubo Forms cloud.', 'kubo-forms' ) . '</p>';
		echo '<p class="description">' . esc_html__( 'Pro goes with your Kubo Forms account: there is no license key to paste. Connect this site with the same email you paid with.', 'kubo-forms' ) . '</p>';
		if ( 'pro' !== $plan['nombre'] ) {
			// Quien ha pagado y aquí ve «Gratis»: el Pro está en la cuenta del email con el que pagó.
			echo '<p class="description">' . esc_html__( 'Already paid for Pro? It is on the Kubo Forms account of the email you paid with: connect this site with that email, or check your plan in the app.', 'kubo-forms' ) . '</p>';
		}
		printf(
			'<p><a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s<span class="screen-reader-text"> %3$s</span></a></p>',
			esc_url( $plan['gestionar'] ),
			esc_html__( 'Manage plan', 'kubo-forms' ),
			/* translators: accessibility text */
			esc_html__( '(opens in a new tab)', 'kubo-forms' )
		);
	}

	/**
	 * Si un Pro con fecha se renueva y cada cuánto, en una frase ('' sin fecha). La usan Ajustes e Inicio.
	 *
	 * @param array $plan Kubo_Forms_Cuenta::get()['cache']['plan'].
	 * @return string
	 */
	public static function renovacion( array $plan ) {
		if ( empty( $plan['hasta'] ) ) {
			return '';
		}
		if ( empty( $plan['renueva'] ) ) {
			return __( 'It does not renew.', 'kubo-forms' );
		}
		return isset( $plan['ciclo'] ) && 12 === $plan['ciclo'] ? __( 'It renews every year.', 'kubo-forms' ) : __( 'It renews every month.', 'kubo-forms' );
	}

	/**
	 * Conectada: el email, la cuota, el interruptor, los destinatarios y desconectar.
	 *
	 * @param array $cuenta Kubo_Forms_Cuenta::get().
	 */
	private static function cuenta_conectada( array $cuenta ) {
		printf(
			'<p><span class="kf-estado kf-estado--%1$s">%2$s</span> %3$s</p>',
			$cuenta['suspendida'] ? 'error' : 'ok',
			$cuenta['suspendida'] ? esc_html__( 'Suspended', 'kubo-forms' ) : esc_html__( 'Connected', 'kubo-forms' ),
			esc_html( $cuenta['email'] )
		);
		if ( $cuenta['cache']['cuota'] ) {
			self::cuota( $cuenta['cache']['cuota'], $cuenta['cache']['plan'] );
		}

		self::plan( $cuenta['cache']['plan'] );
		self::app_cuenta( $cuenta );

		self::cuenta_form_open();
		printf(
			'<input type="hidden" name="do" value="rele"><p><label><input type="checkbox" name="rele" value="1"%1$s> %2$s</label> <button type="submit" class="kf-boton">%3$s</button></p><p class="description">%4$s</p></form>',
			checked( $cuenta['rele'], true, false ),
			esc_html__( 'Send notifications through Kubo Forms', 'kubo-forms' ),
			esc_html__( 'Save', 'kubo-forms' ),
			esc_html__( 'Only the notifications to you and your team. Automatic replies to visitors always go out through WordPress, and so does any notification Kubo Forms cannot deliver.', 'kubo-forms' )
		);

		printf( '<h3 class="kf-campo-etiqueta">%s</h3>', esc_html__( 'Recipients', 'kubo-forms' ) );
		if ( $cuenta['cache']['destinatarios'] ) {
			$paused = false;
			echo '<ul class="kf-cuenta-lista">';
			foreach ( $cuenta['cache']['destinatarios'] as $d ) {
				// Pausada (0.2.4): rebotó o marcó un aviso como spam, y el servidor ya no le manda por el relé.
				$pausa = isset( $d['pausado'] ) ? (string) $d['pausado'] : '';
				if ( 'rebote' === $pausa || 'queja' === $pausa ) {
					$paused = true;
					printf(
						'<li>%1$s <span class="kf-estado kf-estado--error">%2$s</span></li>',
						esc_html( $d['email'] ),
						'rebote' === $pausa
							? esc_html__( 'Bounced: notifications to this address go out through WordPress', 'kubo-forms' )
							: esc_html__( 'Marked as spam: notifications to this address go out through WordPress', 'kubo-forms' )
					);
					continue;
				}
				printf(
					'<li>%1$s <span class="kf-estado kf-estado--%2$s">%3$s</span></li>',
					esc_html( $d['email'] ),
					$d['verificado'] ? 'ok' : 'aviso',
					$d['verificado'] ? esc_html__( 'Verified', 'kubo-forms' ) : esc_html__( 'Waiting for confirmation', 'kubo-forms' )
				);
			}
			echo '</ul>';
			if ( $paused ) {
				echo '<p class="description">' . esc_html__( 'To send to a paused address through Kubo Forms again, add it below: it gets a new link, and once it is confirmed the pause is lifted.', 'kubo-forms' ) . '</p>';
			}
		}
		self::cuenta_form_open();
		printf(
			'<input type="hidden" name="do" value="destinatario"><label class="screen-reader-text" for="kubo_forms_cuenta_destinatario">%1$s</label><p class="kf-cuenta-fila"><input type="email" id="kubo_forms_cuenta_destinatario" name="email" value="" required autocomplete="off" placeholder="%2$s"> <button type="submit" class="kf-boton">%3$s</button></p><p class="description">%4$s</p></form>',
			esc_html__( 'Add a recipient', 'kubo-forms' ),
			esc_attr__( 'another@example.com', 'kubo-forms' ),
			esc_html__( 'Add', 'kubo-forms' ),
			esc_html__( 'Each address gets a link to confirm it. Until it is confirmed, notifications to it go out through WordPress.', 'kubo-forms' )
		);

		self::cuenta_form_open();
		printf(
			'<input type="hidden" name="do" value="desconectar"><p class="kf-cuenta-botones"><button type="submit" class="kf-boton">%1$s</button></p><p class="description">%2$s</p></form>',
			esc_html__( 'Disconnect', 'kubo-forms' ),
			esc_html__( 'This site’s key stops working and notifications go out through WordPress again. Your Kubo Forms account stays.', 'kubo-forms' )
		);

		self::cuenta_form_open();
		printf(
			'<input type="hidden" name="do" value="borrar_cuenta"><p class="kf-cuenta-botones"><button type="submit" class="kf-boton kf-boton--peligro">%1$s</button></p><p class="description">%2$s</p></form>',
			esc_html__( 'Delete my Kubo Forms account', 'kubo-forms' ),
			esc_html__( 'Deletes the account with all its sites, recipients and notification log in Kubo. Kubo Forms sends a link to the account email, and the account is deleted only when it is opened and confirmed there. Nothing in this WordPress changes.', 'kubo-forms' )
		);
	}

	/**
	 * El principio de cada formulario de la tarjeta: a admin-post.php, con su acción y su nonce.
	 */
	private static function cuenta_form_open() {
		printf( '<form method="post" action="%1$s" class="kf-ajustes"><input type="hidden" name="action" value="%2$s">', esc_url( admin_url( 'admin-post.php' ) ), esc_attr( self::CUENTA_ACTION ) );
		wp_nonce_field( self::CUENTA_ACTION );
	}

	/**
	 * Lo que pide la tarjeta de la cuenta (admin-post.php): nonce y `manage_options`, y de vuelta a Ajustes con el
	 * resultado.
	 */
	public static function handle_cuenta() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change these settings.', 'kubo-forms' ), 403 );
		}
		check_admin_referer( self::CUENTA_ACTION );
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		switch ( $do ) {
			case 'registrar':
				if ( Kubo_Forms_Cuenta::exists() ) {
					break;
				}
				$result = Kubo_Forms_Cuenta::registrar( isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '', ! empty( $_POST['comercial'] ) );
				self::cuenta_notice( is_wp_error( $result ) ? 'error' : 'success', is_wp_error( $result ) ? $result->get_error_message() : __( 'Account created. Check your email and click the link to connect the site.', 'kubo-forms' ) );
				break;
			case 'actualizar':
				$result = Kubo_Forms_Cuenta::actualizar( true );
				if ( is_wp_error( $result ) ) {
					self::cuenta_notice( 'error', $result->get_error_message() );
				} elseif ( 'conectado' === Kubo_Forms_Cuenta::get()['estado'] ) {
					self::cuenta_notice( 'success', __( 'Site connected. Notifications now go out through Kubo Forms.', 'kubo-forms' ) );
				} else {
					self::cuenta_notice( 'error', __( 'Kubo Forms has not received the confirmation yet. Click the link in the email and try again.', 'kubo-forms' ) );
				}
				break;
			case 'rele':
				Kubo_Forms_Cuenta::set_rele( ! empty( $_POST['rele'] ) );
				self::cuenta_notice( 'success', __( 'Saved.', 'kubo-forms' ) );
				break;
			case 'destinatario':
				$result = Kubo_Forms_Cuenta::anadir_destinatario( isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '' );
				if ( is_wp_error( $result ) ) {
					self::cuenta_notice( 'error', $result->get_error_message() );
				} else {
					self::cuenta_notice(
						'success',
						$result['verificado'] && '' === $result['pausado']
							? __( 'That address is already verified.', 'kubo-forms' )
							/* translators: %s: email address */
							: sprintf( __( 'We have sent a link to %s to confirm it.', 'kubo-forms' ), $result['email'] )
					);
				}
				break;
			case 'contrasena_app':
				$result = Kubo_Forms_Cuenta::contrasena_app();
				if ( is_wp_error( $result ) ) {
					self::cuenta_notice( 'error', $result->get_error_message() );
				} else {
					self::cuenta_notice(
						'success',
						'' !== $result
							/* translators: %s: masked email address, such as a••@example.com */
							? sprintf( __( 'Check your email: we have sent %s a link to create your Kubo Forms app password.', 'kubo-forms' ), $result )
							: __( 'Check your email: we have sent the account email a link to create your Kubo Forms app password.', 'kubo-forms' )
					);
				}
				break;
			case 'borrar_cuenta':
				$result = Kubo_Forms_Cuenta::borrar_cuenta();
				if ( is_wp_error( $result ) ) {
					self::cuenta_notice( 'error', $result->get_error_message() );
				} else {
					self::cuenta_notice(
						'success',
						'' !== $result
							/* translators: %s: masked email address, such as a••@example.com */
							? sprintf( __( 'Check your email: we have sent a link to %s. The account is deleted when you open it and confirm.', 'kubo-forms' ), $result )
							: __( 'Check your email: we have sent a link to the account email. The account is deleted when you open it and confirm.', 'kubo-forms' )
					);
				}
				break;
			case 'desconectar':
				Kubo_Forms_Cuenta::desconectar();
				self::cuenta_notice( 'success', __( 'Disconnected. Notifications go out through WordPress.', 'kubo-forms' ) );
				break;
		}
		wp_safe_redirect( self::settings_url() . '#kubo-forms-cuenta' );
		exit;
	}

	/**
	 * Un aviso para la tarjeta de la cuenta, en la siguiente carga de Ajustes (de quien lo pidió).
	 *
	 * @param string $type    'success' o 'error'.
	 * @param string $message Texto.
	 */
	private static function cuenta_notice( $type, $message ) {
		set_transient(
			self::cuenta_notice_key(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			MINUTE_IN_SECONDS
		);
	}

	/**
	 * El transient del aviso, por usuario.
	 *
	 * @return string
	 */
	private static function cuenta_notice_key() {
		return 'kubo_forms_cuenta_aviso_' . get_current_user_id();
	}

	/**
	 * La página de ajustes.
	 */
	public static function render_settings() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="wrap kf-app">';
		Kubo_Forms_Admin_UI::header( 'settings' );
		Kubo_Forms_Admin_UI::title( __( 'Settings', 'kubo-forms' ), __( 'The defaults for all your forms. Each form can change them in its own settings, in the editor.', 'kubo-forms' ) );
		settings_errors();
		echo '<form action="options.php" method="post" class="kf-ajustes">';
		settings_fields( 'kubo_forms' );

		echo '<div class="kf-tarjeta"><h2 class="kf-seccion">' . esc_html__( 'Notifications', 'kubo-forms' ) . '</h2>';
		printf( '<label class="kf-campo-etiqueta" for="kubo_forms_notify_to">%s</label>', esc_html__( 'Send notifications to', 'kubo-forms' ) );
		self::field_notify_to();
		echo '</div>';

		echo '<div class="kf-tarjeta"><h2 class="kf-seccion">' . esc_html__( 'Kubo Mail', 'kubo-forms' ) . '</h2>';
		self::section_kubo_mail();
		echo '</div>';

		echo '<div class="kf-tarjeta"><h2 class="kf-seccion">' . esc_html__( 'Kubo CRM', 'kubo-forms' ) . '</h2>';
		self::section_kubo_crm();
		echo '</div>';

		echo '<div class="kf-tarjeta"><h2 class="kf-seccion">' . esc_html__( 'Kubo Analytics', 'kubo-forms' ) . '</h2>';
		self::section_kubo_analytics();
		echo '</div>';

		echo '<div class="kf-tarjeta"><h2 class="kf-seccion">' . esc_html__( 'Your data', 'kubo-forms' ) . '</h2>';
		self::section_data();
		self::field_delete_data();
		echo '</div>';

		submit_button( __( 'Save changes', 'kubo-forms' ), 'primary kf-boton kf-boton--primario', 'submit', false );
		echo '</form>';
		// Fuera del formulario de ajustes: tiene sus propios formularios y botones (un formulario no puede ir dentro
		// de otro, y con Intro en un campo de arriba se pulsaría el primer botón, que sería el de la cuenta).
		self::section_cuenta();
		Kubo_Forms_Admin_UI::family();
		echo '</div>';
	}


	/**
	 * Las columnas de la lista de formularios: el shortcode y los envíos.
	 *
	 * @param string[] $columns Columnas.
	 * @return string[]
	 */
	public static function columns( $columns ) {
		$date = isset( $columns['date'] ) ? $columns['date'] : null;
		unset( $columns['date'] );
		$columns['kubo_forms_shortcode'] = __( 'Shortcode', 'kubo-forms' );
		$columns['kubo_forms_entries']   = __( 'Submissions', 'kubo-forms' );
		if ( $date ) {
			$columns['date'] = $date;
		}
		return $columns;
	}

	/**
	 * Una celda de esas columnas.
	 *
	 * @param string $column  Columna.
	 * @param int    $post_id Formulario.
	 */
	public static function column( $column, $post_id ) {
		if ( 'kubo_forms_shortcode' === $column ) {
			printf( '<code>[kubo_form id="%d"]</code>', (int) $post_id );
		} elseif ( 'kubo_forms_entries' === $column ) {
			$counts = Kubo_Forms_Entries::counts( (int) $post_id );
			echo esc_html( number_format_i18n( $counts['total'] ) );
			if ( $counts['new'] ) {
				/* translators: %s: number of unread submissions */
				printf( ' <span class="kubo-forms-new">%s</span>', esc_html( sprintf( _n( '(%s new)', '(%s new)', $counts['new'], 'kubo-forms' ), number_format_i18n( $counts['new'] ) ) ) );
			}
		}
	}

	/**
	 * El panel de ajustes del editor, solo en el editor de un formulario.
	 */
	public static function editor_assets() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || Kubo_Forms_Forms::POST_TYPE !== $screen->post_type ) {
			return;
		}
		$asset = include KUBO_FORMS_DIR . 'build/editor/index.asset.php';
		wp_enqueue_script( 'kubo-forms-editor', plugins_url( 'build/editor/index.js', KUBO_FORMS_FILE ), $asset['dependencies'], $asset['version'], true );
		// Sin ruta: WordPress busca el JSON en el paquete de idioma (wp-content/languages/plugins).
		wp_set_script_translations( 'kubo-forms-editor', 'kubo-forms' );
		wp_add_inline_script(
			'kubo-forms-editor',
			'window.kuboFormsEditor = ' . wp_json_encode(
				array(
					'notifyTo'       => implode( ', ', Kubo_Forms_Settings::defaults()['notify_to'] ),
					'submitLabel'    => __( 'Send', 'kubo-forms' ),
					'successMessage' => Kubo_Forms_Submission::message( 'ok' ),
					'notifySubject'  => Kubo_Forms_Mail::default_notify_subject(),
					'notifyBody'     => Kubo_Forms_Mail::default_notify_body(),
					'replySubject'   => Kubo_Forms_Mail::default_reply_subject(),
					'replyBody'      => Kubo_Forms_Mail::default_reply_body(),
					'siteHost'       => (string) wp_parse_url( home_url(), PHP_URL_HOST ),
					'crmConnected'   => Kubo_Forms_Kubo_Crm::active(),
					// Conectado pero con el reparto apagado en Ajustes (0.10.2): el panel lo dice en lugar del interruptor.
					'crmOff'         => Kubo_Forms_Kubo_Crm::available() && ! Kubo_Forms_Kubo_Crm::enabled(),
					'settingsUrl'    => current_user_can( 'manage_options' ) ? self::settings_url() : '',
					'templates'      => Kubo_Forms_Templates::for_editor(),
				)
			) . ';',
			'before'
		);
		// El texto de la aceptación, antes del script del bloque: su variación lo lee al registrarse.
		wp_add_inline_script(
			generate_block_asset_handle( 'kubo-forms/consent', 'editorScript' ),
			'window.kuboFormsPrivacyLabel = ' . wp_json_encode( Kubo_Forms_Templates::privacy_label() ) . ';',
			'before'
		);
		wp_add_inline_script(
			generate_block_asset_handle( 'kubo-forms/newsletter', 'editorScript' ),
			'window.kuboFormsNewsletter = ' . wp_json_encode(
				array(
					'connected'        => Kubo_Forms_Kubo_Mail::available(),
					// Si las altas se le pasan (la casilla de Ajustes, 0.10.2), y dónde se enciende.
					'enabled'          => Kubo_Forms_Kubo_Mail::enabled(),
					'formsSettingsUrl' => current_user_can( 'manage_options' ) ? self::settings_url() : '',
					'list'             => Kubo_Forms_Kubo_Mail::list_name(),
					'hasList'          => Kubo_Forms_Kubo_Mail::has_list(),
					// Vacío con un Kubo Mail anterior a la 1.2.4: entonces el bloque no enseña el selector.
					'lists'            => Kubo_Forms_Kubo_Mail::lists(),
					'settingsUrl'      => Kubo_Forms_Kubo_Mail::settings_url(),
					'defaultLabel'     => Kubo_Forms_Templates::newsletter_label(),
				)
			) . ';',
			'before'
		);
		wp_add_inline_script(
			generate_block_asset_handle( 'kubo-forms/privacy-info', 'editorScript' ),
			'window.kuboFormsPrivacyInfo = ' . wp_json_encode(
				array(
					'items'     => Kubo_Forms_Privacy::info_items(),
					'policyUrl' => function_exists( 'get_privacy_policy_url' ) ? get_privacy_policy_url() : '',
				)
			) . ';',
			'before'
		);
		wp_enqueue_style( 'kubo-forms-editor-ui', plugins_url( 'assets/editor.css', KUBO_FORMS_FILE ), array(), KUBO_FORMS_VERSION );
	}
}
