<?php
/**
 * Tablas y versión de la base de datos.
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Crea y actualiza las tablas propias.
 *
 * Los envíos van en una tabla propia y no en posts: crecen sin límite, se consultan por formulario y fecha, y
 * nada de lo que escribe un visitante debe acabar en `post_content` (ahí pasaría por los filtros de contenido,
 * shortcodes incluidos). El contenido de cada envío se guarda como JSON, nunca serializado con PHP: un
 * `unserialize()` sobre datos de un visitante es una inyección de objetos.
 *
 * La versión del esquema se guarda en `kubo_forms_db_version`; `maybe_upgrade()` corre en cada carga y solo
 * hace algo si cambia, así que una actualización desde wordpress.org (que no vuelve a llamar a la activación)
 * también migra.
 */
final class Kubo_Forms_Install {

	const DB_VERSION        = '4';
	const DB_VERSION_OPTION = 'kubo_forms_db_version';

	/**
	 * Gancho de activación.
	 */
	public static function activate() {
		self::install();
		Kubo_Forms_Forms::register_post_type();
		flush_rewrite_rules();
	}

	/**
	 * Migra si la versión guardada no es la del código.
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::DB_VERSION_OPTION ) !== self::DB_VERSION ) {
			self::install();
			return;
		}
		// Se lee en cada carga: tiene que autocargarse. Hasta la 0.2.1 se guardaba sin autocargar, y cada petición
		// hacía una consulta solo para ella. `wp_load_alloptions()` ya está en caché: mirarlo no cuesta nada.
		$autoloaded = wp_load_alloptions();
		if ( ! isset( $autoloaded[ self::DB_VERSION_OPTION ] ) ) {
			self::autoload_db_version();
		}
	}

	/**
	 * Vuelve a guardar la versión del esquema para que se autocargue, con funciones que existen en todas las versiones
	 * de WordPress que admite el plugin: la que cambia solo el autoload de una opción la marcó la revisión de
	 * wordpress.org de la 0.10.1 como posterior al mínimo (6.5), y `update_option()` con el mismo valor no cambia nada
	 * (tampoco el autoload). Se borra y se añade con autoload; si otra petición la añade entre las dos, `add_option()`
	 * no hace nada y la siguiente carga lo vuelve a intentar.
	 */
	private static function autoload_db_version() {
		delete_option( self::DB_VERSION_OPTION );
		add_option( self::DB_VERSION_OPTION, self::DB_VERSION, '', true );
	}

	/** Las capacidades propias: ver los envíos, gestionarlos (estado y borrar) y exportarlos. */
	const CAPABILITIES = array( 'kubo_forms_view_entries', 'kubo_forms_manage_entries', 'kubo_forms_export_entries' );

	/**
	 * Da las capacidades al administrador. Los envíos son datos personales: por defecto solo los ve quien
	 * administra el sitio; otro rol los ve si se le da la capacidad (con un plugin de roles).
	 */
	public static function grant_capabilities() {
		$role = get_role( 'administrator' );
		if ( $role ) {
			foreach ( self::CAPABILITIES as $cap ) {
				$role->add_cap( $cap );
			}
		}
	}

	/**
	 * El nombre de la tabla de envíos, con el prefijo del sitio.
	 *
	 * @return string
	 */
	public static function entries_table() {
		global $wpdb;
		return $wpdb->prefix . 'kubo_forms_entries';
	}

	/**
	 * La tabla de entregas: una fila por correo o conexión de cada envío, con su estado e intentos. Es lo que deja
	 * ver si la notificación salió («los correos no llegan» es la queja que más se repite) y la cola de reintentos.
	 *
	 * @return string
	 */
	public static function deliveries_table() {
		global $wpdb;
		return $wpdb->prefix . 'kubo_forms_deliveries';
	}

	/**
	 * Crea o actualiza las tablas con dbDelta (idempotente).
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table      = self::entries_table();
		$deliveries = self::deliveries_table();
		$charset    = $wpdb->get_charset_collate();

		// dbDelta pide dos espacios tras PRIMARY KEY y una columna por línea. Versión 2: el motivo del spam, la clave
		// contra envíos repetidos y la tabla de entregas. Versión 3: `meta`, lo que guardan los antispam externos.
		// Versión 4: `next_at` en las entregas, cuándo se reintenta una que espera (la cola de Kubo CRM).
		self::grant_capabilities();
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				form_id bigint(20) unsigned NOT NULL,
				created_at datetime NOT NULL,
				status varchar(20) NOT NULL DEFAULT 'new',
				spam_reason varchar(20) NULL,
				submission_key char(64) NULL,
				fields longtext NOT NULL,
				meta longtext NULL,
				consent longtext NULL,
				page_url text NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY submission_key (submission_key),
				KEY form_created (form_id, created_at),
				KEY status_created (status, created_at)
			) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$deliveries} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				entry_id bigint(20) unsigned NOT NULL,
				channel varchar(20) NOT NULL,
				target varchar(255) NOT NULL DEFAULT '',
				status varchar(20) NOT NULL,
				attempts smallint(5) unsigned NOT NULL DEFAULT 0,
				last_error text NULL,
				updated_at datetime NOT NULL,
				next_at datetime NULL,
				PRIMARY KEY  (id),
				KEY entry_channel (entry_id, channel),
				KEY status_updated (status, updated_at),
				KEY status_next (status, next_at)
			) {$charset};"
		);

		update_option( self::DB_VERSION_OPTION, self::DB_VERSION, true );
	}
}
