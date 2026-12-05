<?php
/**
 * Al borrar el plugin desde WordPress.
 *
 * **Por defecto no se borran los formularios ni los envíos**: son leads de quien usa el plugin, y borrar el
 * plugin para reinstalarlo es frecuente. Solo si el dueño marcó «Borrar también todos los formularios y envíos»
 * en Kubo Forms → Ajustes. Los ajustes y la tarea diaria se borran siempre.
 *
 * En multisitio, lo mismo en cada sitio de la red, cada uno con lo que haya marcado su administrador: sus tablas,
 * sus opciones, sus capacidades y la clave de su cuenta de Kubo Forms. Se escribe como una función anónima y no
 * con `function`: las pruebas incluyen este fichero más de una vez.
 *
 * @package KuboForms
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$kubo_forms_uninstall_site = function () {
	$kubo_forms_options = get_option( 'kubo_forms_options', array() );

	if ( is_array( $kubo_forms_options ) && ! empty( $kubo_forms_options['delete_data'] ) ) {
		global $wpdb;
		$kubo_forms_ids = get_posts(
			array(
				'post_type'      => 'kubo_form',
				// `any` deja fuera la papelera: un formulario en ella se quedaba en la base de datos.
				'post_status'    => array_values( get_post_stati() ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);
		foreach ( $kubo_forms_ids as $kubo_forms_id ) {
			wp_delete_post( $kubo_forms_id, true );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- las tablas del plugin, al borrarlo.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i, %i', $wpdb->prefix . 'kubo_forms_entries', $wpdb->prefix . 'kubo_forms_deliveries' ) );

		// Y los archivos subidos con los formularios.
		$kubo_forms_uploads = wp_get_upload_dir();
		$kubo_forms_dir     = untrailingslashit( $kubo_forms_uploads['basedir'] ) . '/kubo-forms';
		if ( is_dir( $kubo_forms_dir ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			global $wp_filesystem;
			if ( $wp_filesystem || WP_Filesystem() ) {
				$wp_filesystem->rmdir( $kubo_forms_dir, true );
			}
		}
	}

	delete_option( 'kubo_forms_options' );
	delete_option( 'kubo_forms_crm' );
	// La cuenta de Kubo Forms: borrar el plugin es desconectar el sitio. Se avisa al servidor para que su clave deje de
	// valer (la cuenta sigue en Kubo, con sus otros sitios), y si no contesta en 3 s, da igual: la clave se va de aquí.
	// Las clases del plugin no están cargadas al desinstalar: la petición va escrita aquí, como `desconectar()`.
	$kubo_forms_cuenta = get_option( 'kubo_forms_cuenta', array() );
	if ( is_array( $kubo_forms_cuenta ) && isset( $kubo_forms_cuenta['clave'] ) && is_string( $kubo_forms_cuenta['clave'] ) && preg_match( '/^kfs_[A-Za-z0-9_-]{43}$/', $kubo_forms_cuenta['clave'] ) ) {
		$kubo_forms_api = defined( 'KUBO_FORMS_API' ) ? (string) constant( 'KUBO_FORMS_API' ) : 'https://api.kuboforms.com';
		wp_remote_request(
			untrailingslashit( $kubo_forms_api ) . '/v1/sitio',
			array(
				'method'      => 'DELETE',
				'timeout'     => 3,
				'redirection' => 0,
				'headers'     => array(
					'Accept'        => 'application/json',
					'Authorization' => 'Bearer ' . $kubo_forms_cuenta['clave'],
				),
			)
		);
	}
	delete_option( 'kubo_forms_cuenta' );
	wp_clear_scheduled_hook( 'kubo_forms_crm_queue' );
	wp_unschedule_hook( 'kubo_forms_crm_plugin_retry' );
	delete_option( 'kubo_forms_db_version' );
	delete_transient( 'kubo_forms_new_count' );
	wp_clear_scheduled_hook( 'kubo_forms_daily' );

	// Las capacidades del plugin, de todos los roles: sin el plugin no significan nada y se quedaban en la base de datos.
	foreach ( wp_roles()->role_objects as $kubo_forms_role ) {
		foreach ( array( 'kubo_forms_view_entries', 'kubo_forms_manage_entries', 'kubo_forms_export_entries' ) as $kubo_forms_cap ) {
			$kubo_forms_role->remove_cap( $kubo_forms_cap );
		}
	}
};

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) as $kubo_forms_site ) {
		switch_to_blog( (int) $kubo_forms_site );
		$kubo_forms_uninstall_site();
		restore_current_blog();
	}
} else {
	$kubo_forms_uninstall_site();
}
