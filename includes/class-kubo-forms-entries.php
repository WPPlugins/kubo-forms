<?php
/**
 * Los envíos guardados y sus entregas.
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lectura y escritura de las tablas `kubo_forms_entries` y `kubo_forms_deliveries`. Los valores y la prueba
 * del consentimiento van como JSON, nunca serializados con PHP.
 */
final class Kubo_Forms_Entries {

	/**
	 * Guarda un envío.
	 *
	 * @param array $entry form_id, status, spam_reason, submission_key, fields, consent, page_url.
	 * @return int Id, o 0 si no se guardó (por ejemplo, un envío repetido con la misma clave).
	 */
	public static function insert( array $entry ) {
		global $wpdb;
		$table = Kubo_Forms_Install::entries_table();

		// Un envío repetido (misma clave) no crea otro. Se mira antes de insertar porque el índice único da un
		// error de base de datos que WordPress imprime en pantalla con WP_DEBUG.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia; un envío no se cachea.
		$exists = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE submission_key = %s', $table, $entry['submission_key'] ) );
		if ( $exists ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- tabla propia.
		$ok = $wpdb->insert(
			$table,
			array(
				'form_id'        => (int) $entry['form_id'],
				'created_at'     => current_time( 'mysql', true ),
				'status'         => $entry['status'],
				'spam_reason'    => $entry['spam_reason'],
				'submission_key' => $entry['submission_key'],
				// Con los acentos tal cual (no \u00ed): la búsqueda de la pantalla de envíos busca en este texto.
				'fields'         => wp_json_encode( $entry['fields'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
				'consent'        => $entry['consent'] ? wp_json_encode( $entry['consent'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : null,
				'page_url'       => '' === $entry['page_url'] ? null : $entry['page_url'],
				'meta'           => empty( $entry['meta'] ) ? null : wp_json_encode( $entry['meta'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		if ( ! $ok ) {
			return 0;
		}
		if ( 'new' === $entry['status'] ) {
			self::forget_new_count();
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Un envío, con sus valores y su consentimiento ya decodificados.
	 *
	 * @param int $id Id.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Kubo_Forms_Install::entries_table(), $id ), ARRAY_A );
		if ( ! $row ) {
			return null;
		}
		return self::decode( $row );
	}

	/** Los estados de un envío. «No es spam» lo devuelve a `read`. */
	const STATUSES = array( 'new', 'read', 'spam' );

	/**
	 * Decodifica el JSON de una fila.
	 *
	 * @param array $row Fila.
	 * @return array
	 */
	private static function decode( array $row ) {
		$row['fields']  = json_decode( (string) $row['fields'], true );
		$row['fields']  = is_array( $row['fields'] ) ? $row['fields'] : array();
		$row['consent'] = null === $row['consent'] ? array() : (array) json_decode( $row['consent'], true );
		$row['meta']    = empty( $row['meta'] ) ? array() : (array) json_decode( $row['meta'], true );
		return $row;
	}

	/**
	 * Lo que guardó un antispam externo (u otro integrador) con un envío, bajo su clave.
	 *
	 * @param int    $id  Envío.
	 * @param string $key Clave del integrador ('spamguard').
	 * @return array
	 */
	public static function meta( $id, $key ) {
		$entry = self::get( $id );
		return $entry && isset( $entry['meta'][ $key ] ) && is_array( $entry['meta'][ $key ] ) ? $entry['meta'][ $key ] : array();
	}

	/**
	 * Guarda lo de un integrador con un envío, bajo su clave (el antispam externo apunta aquí qué corrección
	 * envió ya, para no repetirla ni perder una vuelta atrás). Solo arrays pequeños: es una columna del envío,
	 * no un almacén; por encima de 2 KB por clave no se guarda.
	 *
	 * @param int    $id    Envío.
	 * @param string $key   Clave del integrador ('spamguard').
	 * @param array  $value Lo suyo; un array vacío lo borra.
	 * @return bool Si se guardó.
	 */
	public static function update_meta( $id, $key, array $value ) {
		global $wpdb;
		$entry = self::get( $id );
		$key   = sanitize_key( (string) $key );
		if ( ! $entry || '' === $key || strlen( (string) wp_json_encode( $value ) ) > 2048 ) {
			return false;
		}
		$meta = $entry['meta'];
		if ( $value ) {
			$meta[ $key ] = $value;
		} else {
			unset( $meta[ $key ] );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
		return false !== $wpdb->update(
			Kubo_Forms_Install::entries_table(),
			array( 'meta' => $meta ? wp_json_encode( $meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : null ),
			array( 'id' => (int) $id ),
			array( '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Una página de envíos.
	 *
	 * @param array $args view ('all': todo menos el spam; 'new'; 'spam'), form_id, search, page, per_page.
	 * @return array rows (decodificadas) y total.
	 */
	public static function query( array $args ) {
		global $wpdb;
		$args = wp_parse_args(
			$args,
			array(
				'view'     => 'all',
				'form_id'  => 0,
				'search'   => '',
				'page'     => 1,
				'per_page' => 20,
				'after_id' => 0,
			)
		);
		$params   = self::query_params( $args );
		$table    = Kubo_Forms_Install::entries_table();
		$per_page = max( 1, min( 500, (int) $args['per_page'] ) );
		$offset   = ( max( 1, (int) $args['page'] ) - 1 ) * $per_page;

		// Una sola consulta fija para todas las combinaciones de filtros: cada condición se apaga con su valor
		// neutro (0, ''), así que no hay SQL montado con cadenas.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE ( ( %s = 'all' AND status <> 'spam' ) OR status = %s ) AND ( %d = 0 OR form_id = %d ) AND ( %d = 0 OR id < %d ) AND ( %s = '' OR fields LIKE %s )", $table, $params[0], $params[1], $params[2], $params[3], $params[4], $params[5], $params[6], $params[7] ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE ( ( %s = 'all' AND status <> 'spam' ) OR status = %s ) AND ( %d = 0 OR form_id = %d ) AND ( %d = 0 OR id < %d ) AND ( %s = '' OR fields LIKE %s ) ORDER BY id DESC LIMIT %d OFFSET %d", $table, $params[0], $params[1], $params[2], $params[3], $params[4], $params[5], $params[6], $params[7], $per_page, $offset ), ARRAY_A );

		return array(
			'rows'  => array_map( array( __CLASS__, 'decode' ), (array) $rows ),
			'total' => $total,
		);
	}

	/**
	 * Los valores de la consulta de envíos, en el orden de sus marcadores: la vista dos veces («all» enciende el
	 * «todo menos el spam»; las demás comparan el estado), el formulario dos, el corte por id dos y la búsqueda dos.
	 *
	 * @param array $args view, form_id, search, after_id.
	 * @return array
	 */
	private static function query_params( array $args ) {
		global $wpdb;
		$view    = in_array( $args['view'], array( 'new', 'spam' ), true ) ? $args['view'] : 'all';
		$form_id = max( 0, (int) $args['form_id'] );
		$after   = max( 0, (int) $args['after_id'] );
		$search  = trim( (string) $args['search'] );
		// Busca en los valores tal como se guardaron (JSON con los acentos tal cual: «Lucía» se encuentra).
		$like = '' === $search ? '' : '%' . $wpdb->esc_like( $search ) . '%';
		return array( $view, $view, $form_id, $form_id, $after, $after, $like, $like );
	}

	/**
	 * Las cifras de arriba de la pantalla de envíos: sin leer, recibidos y spam en 30 días, y avisos por correo que
	 * fallaron en 30 días. Dos consultas, con fechas fijas (sin SQL montado).
	 *
	 * @return array new, last_30, spam_30, failed_30.
	 */
	public static function stats() {
		global $wpdb;
		$since = gmdate( 'Y-m-d H:i:s', time() - 30 * DAY_IN_SECONDS );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT SUM(status = 'new') AS fresh, SUM(status <> 'spam' AND created_at >= %s) AS recent, SUM(status = 'spam' AND created_at >= %s) AS spam FROM %i", $since, $since, Kubo_Forms_Install::entries_table() ), ARRAY_A );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
		$failed = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE channel = 'email' AND status = 'failed' AND updated_at >= %s", Kubo_Forms_Install::deliveries_table(), $since ) );
		return array(
			'new'       => (int) ( $row ? $row['fresh'] : 0 ),
			'last_30'   => (int) ( $row ? $row['recent'] : 0 ),
			'spam_30'   => (int) ( $row ? $row['spam'] : 0 ),
			'failed_30' => $failed,
		);
	}

	/**
	 * Cuántos envíos hay en cada vista (para las pestañas).
	 *
	 * @param int $form_id Formulario, o 0 para todos.
	 * @return array all, new, spam.
	 */
	public static function view_counts( $form_id = 0 ) {
		global $wpdb;
		$table = Kubo_Forms_Install::entries_table();
		if ( $form_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i WHERE form_id = %d GROUP BY status', $table, $form_id ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i GROUP BY status', $table ), ARRAY_A );
		}
		$by = wp_list_pluck( (array) $rows, 'n', 'status' );
		return array(
			'all'  => (int) ( isset( $by['new'] ) ? $by['new'] : 0 ) + (int) ( isset( $by['read'] ) ? $by['read'] : 0 ),
			'new'  => (int) ( isset( $by['new'] ) ? $by['new'] : 0 ),
			'spam' => (int) ( isset( $by['spam'] ) ? $by['spam'] : 0 ),
		);
	}

	/** El transient con el número de envíos nuevos (el del menú). */
	const NEW_COUNT_CACHE = 'kubo_forms_new_count';

	/**
	 * Cuántos envíos nuevos hay, para el número del menú: sale en todas las pantallas del admin, así que se guarda en
	 * un transient que se vacía cuando cambia (`forget_new_count()`: guardar, cambiar el estado y borrar) y caduca a
	 * la hora por si alguien toca la tabla por otro camino.
	 *
	 * @return int
	 */
	public static function new_count() {
		$cached = get_transient( self::NEW_COUNT_CACHE );
		if ( false !== $cached && is_numeric( $cached ) ) {
			return (int) $cached;
		}
		$count = self::view_counts()['new'];
		set_transient( self::NEW_COUNT_CACHE, $count, HOUR_IN_SECONDS );
		return $count;
	}

	/**
	 * Vacía el número de envíos nuevos del menú.
	 */
	public static function forget_new_count() {
		delete_transient( self::NEW_COUNT_CACHE );
	}

	/**
	 * Cambia el estado de unos envíos y avisa de cada cambio real.
	 *
	 * @param int[]  $ids    Envíos.
	 * @param string $status 'new', 'read' o 'spam'.
	 * @return int Cambiados.
	 */
	public static function set_status( array $ids, $status ) {
		global $wpdb;
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return 0;
		}
		$changed = 0;
		foreach ( self::ids( $ids ) as $id ) {
			$entry = self::get( $id );
			if ( ! $entry || $entry['status'] === $status ) {
				continue;
			}
			// El motivo es del spam: marcado a mano es «manual», y fuera del spam no queda ninguno.
			$reason = 'spam' === $status ? ( '' !== (string) $entry['spam_reason'] ? $entry['spam_reason'] : 'manual' ) : null;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
			$wpdb->update( Kubo_Forms_Install::entries_table(), array( 'status' => $status, 'spam_reason' => $reason ), array( 'id' => $id ), array( '%s', '%s' ), array( '%d' ) );
			++$changed;
			self::forget_new_count();

			/**
			 * El estado de un envío ha cambiado: lo ha marcado el dueño (spam, no spam, leído). Así aprenden los
			 * antispam externos: `$entry['meta']` trae lo que guardaron con `kubo_forms_spam_check`.
			 *
			 * @param int    $id     Envío.
			 * @param string $status Estado nuevo.
			 * @param string $old    Estado anterior.
			 * @param array  $entry  El envío, antes del cambio.
			 */
			do_action( 'kubo_forms_entry_status_changed', $id, $status, $entry['status'], $entry );
		}
		return $changed;
	}

	/**
	 * Los envíos en los que alguien escribió esta dirección en un campo de email: lo que piden el exportador y el
	 * borrador de datos personales de WordPress (Kubo_Forms_Privacy). Primero se buscan por texto en el JSON y
	 * después se comprueba campo a campo: una dirección que aparece dentro de un mensaje no es la de quien escribió.
	 *
	 * @param string $email Dirección.
	 * @return array Envíos decodificados, del más nuevo al más viejo (como mucho 1.000).
	 */
	public static function by_email( $email ) {
		global $wpdb;
		$email = strtolower( trim( (string) $email ) );
		if ( ! is_email( $email ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE fields LIKE %s ORDER BY id DESC LIMIT 1000', Kubo_Forms_Install::entries_table(), '%' . $wpdb->esc_like( $email ) . '%' ), ARRAY_A );
		$out  = array();
		foreach ( (array) $rows as $row ) {
			$entry = self::decode( $row );
			foreach ( $entry['fields'] as $field ) {
				if ( 'email' === $field['type'] && is_string( $field['value'] ) && strtolower( $field['value'] ) === $email ) {
					$out[] = $entry;
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Ids de envío válidos: enteros positivos, sin repetir. Con `absint()`, un -1 de la petición sería el envío 1.
	 *
	 * @param array $ids Ids recibidos.
	 * @return int[]
	 */
	public static function ids( array $ids ) {
		return array_values(
			array_unique(
				array_filter(
					array_map( 'intval', $ids ),
					function ( $id ) {
						return $id > 0;
					}
				)
			)
		);
	}

	/**
	 * Borra unos envíos, sus entregas y sus archivos. Todo borrado pasa por aquí (a mano, la retención y el
	 * borrador de datos personales): un archivo que se quedara en el disco sin su envío no lo borraría nadie.
	 *
	 * @param int[] $ids Envíos.
	 * @return int Borrados.
	 */
	public static function delete( array $ids ) {
		global $wpdb;
		$ids = self::ids( $ids );
		if ( ! $ids ) {
			return 0;
		}
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $marks son solo marcadores %d.
		$metas = $wpdb->get_col( $wpdb->prepare( "SELECT meta FROM %i WHERE meta IS NOT NULL AND id IN ($marks)", array_merge( array( Kubo_Forms_Install::entries_table() ), $ids ) ) );
		foreach ( $metas as $meta ) {
			$meta = json_decode( (string) $meta, true );
			if ( is_array( $meta ) && isset( $meta['files'] ) && is_array( $meta['files'] ) ) {
				Kubo_Forms_Files::delete( $meta['files'] );
			}
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $marks son solo marcadores %d.
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE entry_id IN ($marks)", array_merge( array( Kubo_Forms_Install::deliveries_table() ), $ids ) ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $marks son solo marcadores %d.
		$deleted = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ($marks)", array_merge( array( Kubo_Forms_Install::entries_table() ), $ids ) ) );
		self::forget_new_count();
		return $deleted;
	}

	/**
	 * Un resumen corto de un envío para la lista: el nombre o el email y el principio del primer texto.
	 *
	 * @param array $fields Valores (name, label, type, value).
	 * @return array who, excerpt.
	 */
	public static function summary( array $fields ) {
		$who     = '';
		$excerpt = '';
		foreach ( $fields as $field ) {
			$value = is_array( $field['value'] ) ? implode( ', ', $field['value'] ) : (string) $field['value'];
			if ( '' === $value || Kubo_Forms_Schema::is_checkbox( $field['type'] ) ) {
				continue;
			}
			if ( '' === $who && ( 'name' === $field['name'] || 'email' === $field['type'] ) ) {
				$who = $value;
			} elseif ( '' === $excerpt && in_array( $field['type'], array( 'textarea', 'text' ), true ) && $value !== $who ) {
				$excerpt = $value;
			}
		}
		return array(
			'who'     => $who,
			'excerpt' => wp_html_excerpt( $excerpt, 90, '…' ),
		);
	}

	/**
	 * Cuántos envíos tiene un formulario, sin contar el spam, y cuántos sin leer.
	 *
	 * @param int $form_id Formulario.
	 * @return array total, new.
	 */
	public static function counts( $form_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS total, SUM(status = 'new') AS fresh FROM %i WHERE form_id = %d AND status <> 'spam'", Kubo_Forms_Install::entries_table(), $form_id ), ARRAY_A );
		return array(
			'total' => (int) ( $row ? $row['total'] : 0 ),
			'new'   => (int) ( $row ? $row['fresh'] : 0 ),
		);
	}

	/**
	 * Apunta el resultado de una entrega (un correo, una conexión). Una fila por envío y canal; cada intento
	 * suma uno y deja el último error.
	 *
	 * @param int    $entry_id Envío.
	 * @param string $channel  'email', 'kubo_crm', 'kubo_mail', 'webhook'…
	 * @param string $target   A quién o adónde (sin secretos).
	 * @param string $status   'sent', 'failed' o 'skipped'.
	 * @param string $error    Error, si lo hubo.
	 */
	public static function record_delivery( $entry_id, $channel, $target, $status, $error = '' ) {
		global $wpdb;
		$table = Kubo_Forms_Install::deliveries_table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE entry_id = %d AND channel = %s', $table, $entry_id, $channel ) );
		$data = array(
			'status'     => $status,
			// mb_substr (WordPress la da aunque falte mbstring): con substr, un acento en el corte dejaba medio carácter.
			'last_error' => '' === $error ? null : mb_substr( $error, 0, 1000 ),
			'updated_at' => current_time( 'mysql', true ),
		);
		if ( $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET status = %s, last_error = %s, updated_at = %s, attempts = attempts + 1 WHERE id = %d', $table, $data['status'], $data['last_error'], $data['updated_at'], $id ) );
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- tabla propia.
		$wpdb->insert(
			$table,
			$data + array(
				'entry_id' => (int) $entry_id,
				'channel'  => $channel,
				'target'   => mb_substr( $target, 0, 255 ), // varchar(255): caracteres, no bytes.
				'attempts' => 1,
			),
			array( '%s', '%s', '%s', '%d', '%s', '%s', '%d' )
		);
	}

	/**
	 * El estado del aviso por correo de varios envíos, en una consulta (la lista tiene 20 filas).
	 *
	 * @param int[] $ids Envíos.
	 * @return array<int, string> Estado por envío; los que no tienen aviso no salen.
	 */
	public static function email_statuses( array $ids ) {
		global $wpdb;
		$ids = self::ids( $ids );
		if ( ! $ids ) {
			return array();
		}
		$marks = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $marks son solo marcadores %d.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT entry_id, status FROM %i WHERE channel = 'email' AND entry_id IN ($marks)", array_merge( array( Kubo_Forms_Install::deliveries_table() ), $ids ) ), ARRAY_A );
		return array_map( 'strval', wp_list_pluck( (array) $rows, 'status', 'entry_id' ) );
	}

	/**
	 * Las entregas de un envío.
	 *
	 * @param int $entry_id Envío.
	 * @return array
	 */
	public static function deliveries( $entry_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- tabla propia.
		return $wpdb->get_results( $wpdb->prepare( 'SELECT channel, target, status, attempts, last_error, updated_at FROM %i WHERE entry_id = %d ORDER BY id', Kubo_Forms_Install::deliveries_table(), $entry_id ), ARRAY_A );
	}
}
