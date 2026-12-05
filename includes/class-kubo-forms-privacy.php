<?php
/**
 * Privacidad: exportar y borrar los datos de una persona, y el texto para la política del sitio.
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lo que WordPress pide a un plugin que guarda datos personales (Herramientas → Exportar / Borrar datos
 * personales, y Ajustes → Privacidad):
 *
 * - **Exportar**: los envíos en los que la persona escribió su dirección en un campo de email, con cada campo,
 *   la fecha, el formulario, la página y lo que aceptó.
 * - **Borrar**: esos envíos y sus entregas, enteros. Un envío de un formulario no tiene nada que no sea de quien
 *   lo escribió, así que no hay nada que anonimizar y conservar.
 * - **El texto sugerido para la política de privacidad** dice lo que hace el plugin, sin prometer cumplimiento
 *   (directriz 9 de wordpress.org): qué guarda, cuánto tiempo, que no guarda la IP y adónde lo manda.
 */
final class Kubo_Forms_Privacy {

	const PAGE_SIZE = 50;

	/**
	 * Engancha el exportador, el borrador y el texto de la política.
	 */
	public static function boot() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
		add_action( 'admin_init', array( __CLASS__, 'policy_text' ) );
	}

	/**
	 * El exportador.
	 *
	 * @param array $exporters Exportadores.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters['kubo-forms'] = array(
			'exporter_friendly_name' => __( 'Kubo Forms submissions', 'kubo-forms' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * El borrador.
	 *
	 * @param array $erasers Borradores.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['kubo-forms'] = array(
			'eraser_friendly_name' => __( 'Kubo Forms submissions', 'kubo-forms' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Los datos de una dirección, por páginas.
	 *
	 * @param string $email Dirección.
	 * @param int    $page  Página (desde 1).
	 * @return array data, done.
	 */
	public static function export( $email, $page = 1 ) {
		$entries = Kubo_Forms_Entries::by_email( $email );
		$slice   = array_slice( $entries, ( max( 1, (int) $page ) - 1 ) * self::PAGE_SIZE, self::PAGE_SIZE );
		$data    = array();
		foreach ( $slice as $entry ) {
			$items = array(
				array(
					'name'  => __( 'Form', 'kubo-forms' ),
					'value' => get_the_title( (int) $entry['form_id'] ),
				),
				array(
					'name'  => __( 'Date', 'kubo-forms' ),
					'value' => $entry['created_at'] . ' UTC',
				),
			);
			foreach ( $entry['fields'] as $field ) {
				$value = is_array( $field['value'] ) ? implode( ', ', $field['value'] ) : (string) $field['value'];
				if ( Kubo_Forms_Schema::is_checkbox( $field['type'] ) ) {
					$value = '1' === $value ? __( 'Yes', 'kubo-forms' ) : __( 'No', 'kubo-forms' );
				}
				$items[] = array(
					'name'  => wp_strip_all_tags( '' !== $field['label'] ? $field['label'] : $field['name'] ),
					'value' => $value,
				);
			}
			foreach ( $entry['consent'] as $consent ) {
				$items[] = array(
					/* translators: %s: date and time */
					'name'  => sprintf( __( 'Accepted on %s', 'kubo-forms' ), isset( $consent['accepted_at'] ) ? (string) $consent['accepted_at'] : '' ),
					'value' => wp_strip_all_tags( isset( $consent['text'] ) ? (string) $consent['text'] : '' ),
				);
			}
			if ( isset( $entry['meta']['quiz']['score'], $entry['meta']['quiz']['total'] ) ) {
				$items[] = array(
					'name'  => __( 'Grade', 'kubo-forms' ),
					/* translators: 1: points scored, 2: total points */
					'value' => sprintf( __( '%1$s of %2$s points', 'kubo-forms' ), (int) $entry['meta']['quiz']['score'], (int) $entry['meta']['quiz']['total'] ),
				);
			}
			if ( ! empty( $entry['page_url'] ) ) {
				$items[] = array(
					'name'  => __( 'Sent from', 'kubo-forms' ),
					'value' => (string) $entry['page_url'],
				);
			}
			$data[] = array(
				'group_id'    => 'kubo-forms',
				'group_label' => __( 'Form submissions', 'kubo-forms' ),
				'item_id'     => 'kubo-forms-entry-' . (int) $entry['id'],
				'data'        => $items,
			);
		}
		return array(
			'data' => $data,
			'done' => count( $entries ) <= (int) $page * self::PAGE_SIZE,
		);
	}

	/**
	 * Borra los envíos de una dirección. Como se borran, cada página vuelve a empezar por el principio.
	 *
	 * @param string $email Dirección.
	 * @param int    $page  Página (no se usa: lo borrado ya no sale).
	 * @return array items_removed, items_retained, messages, done.
	 */
	public static function erase( $email, $page = 1 ) {
		unset( $page );
		$entries = Kubo_Forms_Entries::by_email( $email );
		$batch   = array_slice( $entries, 0, self::PAGE_SIZE );
		$removed = $batch ? Kubo_Forms_Entries::delete( wp_list_pluck( $batch, 'id' ) ) : 0;
		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => count( $entries ) <= self::PAGE_SIZE,
		);
	}

	/**
	 * Los epígrafes de la información básica (la primera capa de la AEPD), con lo que dicen si el dueño no los
	 * cambia. Son un punto de partida para un formulario de contacto, no un texto legal: el bloque lo dice en el
	 * editor.
	 *
	 * @return array<string, array{label: string, default: string}>
	 */
	public static function info_items() {
		return array(
			'controller'  => array(
				'label'   => __( 'Controller', 'kubo-forms' ),
				'default' => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			),
			'purpose'     => array(
				'label'   => __( 'Purpose', 'kubo-forms' ),
				'default' => __( 'Answering your request.', 'kubo-forms' ),
			),
			'legalBasis'  => array(
				'label'   => __( 'Legal basis', 'kubo-forms' ),
				'default' => __( 'Your consent.', 'kubo-forms' ),
			),
			'recipients'  => array(
				'label'   => __( 'Recipients', 'kubo-forms' ),
				'default' => __( 'No data is passed on to third parties, except where required by law.', 'kubo-forms' ),
			),
			'rights'      => array(
				'label'   => __( 'Rights', 'kubo-forms' ),
				'default' => __( 'Access, rectify and erase your data, and the other rights explained in the additional information.', 'kubo-forms' ),
			),
		);
	}

	/**
	 * El HTML de la información básica.
	 *
	 * @param array $attrs Atributos del bloque (cada epígrafe; vacío, el texto por defecto).
	 * @return string
	 */
	public static function info_html( array $attrs ) {
		$rows = '';
		foreach ( self::info_items() as $key => $item ) {
			$text  = isset( $attrs[ $key ] ) && '' !== trim( (string) $attrs[ $key ] ) ? (string) $attrs[ $key ] : $item['default'];
			$rows .= sprintf( '<dt>%1$s</dt><dd>%2$s</dd>', esc_html( $item['label'] ), esc_html( $text ) );
		}
		$url = function_exists( 'get_privacy_policy_url' ) ? get_privacy_policy_url() : '';
		if ( '' !== $url ) {
			$rows .= sprintf(
				'<dt>%1$s</dt><dd><a href="%2$s">%3$s</a></dd>',
				esc_html__( 'Additional information', 'kubo-forms' ),
				esc_url( $url ),
				esc_html__( 'Privacy policy', 'kubo-forms' )
			);
		}
		return sprintf(
			'<div class="kubo-forms-privacy-info"><p class="kubo-forms-privacy-info__title">%1$s</p><dl>%2$s</dl></div>',
			esc_html__( 'Basic data protection information', 'kubo-forms' ),
			$rows
		);
	}

	/**
	 * El texto sugerido para la política de privacidad del sitio.
	 */
	public static function policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$paragraphs = array(
			__( 'When you send a form on this site, what you write in it is saved in this site\'s database, with the date, the page you sent it from and, if the form asks for it, the text you accepted and when. The site owner receives it by email.', 'kubo-forms' ),
			__( 'If the form sends an automatic reply, it goes only to the email address you wrote in it.', 'kubo-forms' ),
			__( 'If this site uses Kubo CRM, what you write in a form (not the files you attach) is also sent to Kubo CRM so that the site\'s team can answer and follow up your request.', 'kubo-forms' ),
			__( 'If this site sends its form notifications through a Kubo Forms account, each notification (what you wrote, as the email the site\'s team receives) passes through the Kubo Forms mail server on its way; Kubo Forms does not keep its content.', 'kubo-forms' ),
			__( 'If a form lets you attach a file, it is saved on this site, only the site\'s administrators can download it, and it is deleted with your message.', 'kubo-forms' ),
			__( 'If a form is a quiz, your grade is saved with your answers. If the grade is sent later, it goes only to the email address you wrote in the form.', 'kubo-forms' ),
			__( 'Your IP address is not saved with your message. To limit automated submissions, a one-way fingerprint of it is kept for ten minutes.', 'kubo-forms' ),
			__( 'Messages are deleted automatically after the period set for each form (12 months unless changed here), and messages marked as spam after 14 days.', 'kubo-forms' ),
			__( 'If a form has a newsletter checkbox and you tick it, and this site uses Kubo Mail, your email address and name are sent to Kubo Mail to subscribe you; Kubo Mail asks you to confirm by email first.', 'kubo-forms' ),
			__( 'You can ask for a copy of your messages or for them to be deleted using the contact details in this policy.', 'kubo-forms' ),
		);
		$text = '<p class="privacy-policy-tutorial">' . esc_html__( 'Suggested text, to adapt to how you use your forms:', 'kubo-forms' ) . '</p>';
		foreach ( $paragraphs as $paragraph ) {
			$text .= '<p>' . esc_html( $paragraph ) . '</p>';
		}
		wp_add_privacy_policy_content( 'Kubo Forms', wp_kses_post( $text ) );
	}
}
