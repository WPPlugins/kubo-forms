<?php
/**
 * Borrar los envíos cuando pasa su plazo.
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Una tarea diaria (WP-Cron) borra los envíos de cada formulario más antiguos que su plazo (12 meses por
 * defecto, ver Kubo_Forms_Settings) y el spam de más de 14 días, con sus entregas. El RGPD pide un plazo de
 * conservación, y los demás plugins de formularios guardan para siempre.
 *
 * Por lotes de 500 y como mucho 20 lotes por pasada: un sitio con años de envíos no se queda bloqueado; lo que
 * quede, al día siguiente.
 */
final class Kubo_Forms_Retention {

	const HOOK      = 'kubo_forms_daily';
	const SPAM_DAYS = 14;
	const BATCH     = 500;

	/**
	 * Engancha la tarea y la programa si no lo está (una actualización no pasa por la activación).
	 */
	public static function boot() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action(
			'init',
			function () {
				if ( ! wp_next_scheduled( self::HOOK ) ) {
					wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::HOOK );
				}
			}
		);
	}

	/**
	 * Al desactivar el plugin.
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * La pasada diaria.
	 *
	 * @return int Envíos borrados.
	 */
	public static function run() {
		global $wpdb;
		$table   = Kubo_Forms_Install::entries_table();
		$deleted = 0;

		$spam_cutoff = gmdate( 'Y-m-d H:i:s', time() - self::SPAM_DAYS * DAY_IN_SECONDS );
		for ( $i = 0; $i < 20; $i++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
			$ids      = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status = 'spam' AND created_at < %s ORDER BY id LIMIT %d", $table, $spam_cutoff, self::BATCH ) );
			$deleted += self::delete_ids( $ids );
			if ( count( $ids ) < self::BATCH ) {
				break;
			}
		}

		$forms = get_posts(
			array(
				'post_type'      => Kubo_Forms_Forms::POST_TYPE,
				// `any` deja fuera la papelera: los envíos de un formulario en la papelera no se borraban nunca.
				'post_status'    => array_values( get_post_stati() ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);
		foreach ( $forms as $form_id ) {
			$days = Kubo_Forms_Settings::form( get_post( $form_id ) )['retention_days'];
			if ( $days <= 0 ) {
				continue;
			}
			$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
			for ( $i = 0; $i < 20; $i++ ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
				$ids      = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE form_id = %d AND created_at < %s ORDER BY id LIMIT %d', $table, $form_id, $cutoff, self::BATCH ) );
				$deleted += self::delete_ids( $ids );
				if ( count( $ids ) < self::BATCH ) {
					break;
				}
			}
		}

		// Los envíos de un formulario que ya no existe (borrado del todo) no tienen plazo propio: el de por defecto.
		// Sin esto se quedaban para siempre, con sus datos personales.
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - Kubo_Forms_Settings::DEFAULT_RETENTION * DAY_IN_SECONDS );
		$known  = $forms ? array_map( 'absint', $forms ) : array( 0 );
		$in     = implode( ',', array_fill( 0, count( $known ), '%d' ) );
		for ( $i = 0; $i < 20; $i++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabla propia; los marcadores de NOT IN se montan arriba y los valores van en un array.
			$ids      = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE form_id NOT IN ($in) AND created_at < %s ORDER BY id LIMIT %d", array_merge( array( $table ), $known, array( $cutoff, self::BATCH ) ) ) );
			$deleted += self::delete_ids( $ids );
			if ( count( $ids ) < self::BATCH ) {
				break;
			}
		}
		return $deleted;
	}

	/**
	 * Borra unos envíos con sus entregas y sus archivos (Kubo_Forms_Entries::delete(), el único borrado).
	 *
	 * @param array $ids Ids.
	 * @return int Borrados.
	 */
	private static function delete_ids( array $ids ) {
		return Kubo_Forms_Entries::delete( $ids );
	}
}
