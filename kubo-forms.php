<?php
/**
 * Plugin Name:       Kubo Forms
 * Plugin URI:        https://kuboforms.com
 * Description:       Forms for WordPress that keep every submission, with spam protection that needs no Google CAPTCHA and native connections to Kubo CRM, Kubo Mail and Kubo Analytics.
 * Version:           0.10.3
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Kubo
 * Author URI:        https://kubocrm.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       kubo-forms
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * La versión está en cinco sitios que tienen que coincidir: la cabecera de arriba, esta constante (porque leer la
 * cabecera pide get_plugin_data(), que no existe en cron), `Stable tag` en readme.txt, `package.json` (y su
 * `package-lock.json`) y el `block.json` de cada bloque. `npm test` lo comprueba.
 */
define( 'KUBO_FORMS_VERSION', '0.10.3' );
define( 'KUBO_FORMS_FILE', __FILE__ );
define( 'KUBO_FORMS_DIR', plugin_dir_path( __FILE__ ) );

require_once KUBO_FORMS_DIR . 'includes/class-kubo-forms-install.php';
require_once KUBO_FORMS_DIR . 'includes/class-kubo-forms-settings.php';
require_once KUBO_FORMS_DIR . 'includes/class-kubo-forms-retention.php';
require_once KUBO_FORMS_DIR . 'includes/class-kubo-forms-forms.php';
require_once KUBO_FORMS_DIR . 'includes/class-kubo-forms-templates.php';
require_once KUBO_FORMS_DIR . 'includes/class-kubo-forms-privacy.php';
require_once KUBO_FORMS_DIR . 'includes/class-kubo-forms-kubo-mail.php';
require_once KUBO_FORMS_DIR . 'includes/class-kubo-forms-kubo-crm.php';
require_once KUBO_FORMS_DIR . 'includes/class-kubo-forms-cuenta.php';
require_once KUBO_FORMS_DIR . 'includes/class-kubo-forms-schema.php';
require_once KUBO_FORMS_DIR . 'includes/class-kubo-forms-render.php';
require_once KUBO_FORMS_DIR . 'includes/class-kubo-forms-stamp.php';
require_once KUBO_FORMS_DIR . 'includes/class-kubo-forms-spam.php';
require_once KUBO_FORMS_DIR . 'includes/class-kubo-forms-entries.php';
require_once KUBO_FORMS_DIR . 'includes/class-kubo-forms-mail.php';
require_once KUBO_FORMS_DIR . 'includes/class-kubo-forms-files.php';
require_once KUBO_FORMS_DIR . 'includes/class-kubo-forms-submission.php';
require_once KUBO_FORMS_DIR . 'includes/class-kubo-forms-endpoints.php';
require_once KUBO_FORMS_DIR . 'includes/class-kubo-forms-export.php';
require_once KUBO_FORMS_DIR . 'includes/admin/class-kubo-forms-admin.php';
require_once KUBO_FORMS_DIR . 'includes/admin/class-kubo-forms-entries-page.php';
require_once KUBO_FORMS_DIR . 'includes/admin/class-kubo-forms-home-page.php';
require_once KUBO_FORMS_DIR . 'includes/admin/class-kubo-forms-admin-ui.php';
require_once KUBO_FORMS_DIR . 'includes/class-kubo-forms-plugin.php';

register_activation_hook( __FILE__, array( 'Kubo_Forms_Install', 'activate' ) );
register_deactivation_hook(
	__FILE__,
	function () {
		Kubo_Forms_Retention::unschedule();
		// La cola de Kubo CRM también: desactivado, nadie la atiende y el evento se quedaba programado.
		wp_clear_scheduled_hook( Kubo_Forms_Kubo_Crm::HOOK );
		// Y los reintentos de lo que frenó el plugin de Kubo CRM, uno por envío (con su id): al volver, los rescata la cola.
		wp_unschedule_hook( Kubo_Forms_Kubo_Crm::LIMIT_HOOK );
	}
);

Kubo_Forms_Plugin::instance()->boot();
