<?php
/**
 * Exportar envíos a CSV.
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * El CSV de los envíos de una vista (la de la pantalla: formulario, estado y búsqueda), por lotes.
 *
 * **Contra la inyección de fórmulas**: lo que escribe un visitante (`=HYPERLINK(…)`, `+cmd|…`) se convierte en
 * una fórmula al abrir el CSV en Excel o en Hojas de cálculo. Toda celda cuyo primer carácter que no sea un
 * espacio es `=`, `+`, `-`, `@` o un tabulador o retorno lleva delante un apóstrofo (el criterio de Forminator,
 * reescrito; Formidable solo escapa `=`). Con BOM para que Excel lea el UTF-8.
 */
final class Kubo_Forms_Export {

	const BATCH = 500;

	/**
	 * Una celda segura para una hoja de cálculo.
	 *
	 * @param mixed $value Valor.
	 * @return string
	 */
	public static function cell( $value ) {
		$text = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
		$trim = ltrim( $text, " \x0B" );
		if ( '' !== $trim && in_array( $trim[0], array( '=', '+', '-', '@', "\t", "\r" ), true ) ) {
			return "'" . $text;
		}
		return $text;
	}

	/**
	 * Escribe el CSV en un flujo.
	 *
	 * @param resource $out  Flujo (php://output al descargar).
	 * @param array    $args view, form_id, search (como Kubo_Forms_Entries::query()).
	 * @return int Filas escritas.
	 */
	public static function write( $out, array $args ) {
		// Las columnas: las fijas y la unión de los campos de los envíos, en el orden en que aparecen.
		$columns = array();
		$graded  = false;
		$after   = 0;
		do {
			$page = Kubo_Forms_Entries::query( array_merge( $args, array( 'per_page' => self::BATCH, 'after_id' => $after ) ) );
			foreach ( $page['rows'] as $row ) {
				$graded = $graded || isset( $row['meta']['quiz']['score'] );
				foreach ( $row['fields'] as $field ) {
					if ( ! isset( $columns[ $field['name'] ] ) ) {
						$columns[ $field['name'] ] = '' !== $field['label'] ? $field['label'] : $field['name'];
					}
				}
				$after = (int) $row['id'];
			}
		} while ( count( $page['rows'] ) === self::BATCH );

		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- escribe en php://output, no en disco.
		$header = array_merge(
			array( __( 'ID', 'kubo-forms' ), __( 'Date', 'kubo-forms' ), __( 'Form', 'kubo-forms' ), __( 'Status', 'kubo-forms' ) ),
			array_values( $columns ),
			// La nota del cuestionario (0.5.0), si alguno la tiene: dos números («3/5» lo lee una hoja de cálculo como fecha).
			$graded ? array( __( 'Points', 'kubo-forms' ), __( 'Total points', 'kubo-forms' ) ) : array(),
			array( __( 'Page', 'kubo-forms' ) )
		);
		// Sin carácter de escape (''), como pide RFC 4180: con '\\', un valor como `Hola\",=1+2,"` salía con las comillas sin
		// doblar y la hoja de cálculo partía la celda en otra que empezaba por `=`, una fórmula. Las comillas se doblan siempre.
		fputcsv( $out, array_map( array( __CLASS__, 'cell' ), $header ), ',', '"', '' );

		$titles = array();
		$count  = 0;
		$after  = 0;
		do {
			$page = Kubo_Forms_Entries::query( array_merge( $args, array( 'per_page' => self::BATCH, 'after_id' => $after ) ) );
			foreach ( $page['rows'] as $row ) {
				$by_name = array();
				foreach ( $row['fields'] as $field ) {
					$by_name[ $field['name'] ] = Kubo_Forms_Schema::is_checkbox( $field['type'] ) ? ( '1' === $field['value'] ? __( 'Yes', 'kubo-forms' ) : __( 'No', 'kubo-forms' ) ) : $field['value'];
				}
				$form_id = (int) $row['form_id'];
				if ( ! isset( $titles[ $form_id ] ) ) {
					$titles[ $form_id ] = get_the_title( $form_id );
				}
				$line = array( $row['id'], get_date_from_gmt( $row['created_at'] ), $titles[ $form_id ], self::status_label( $row['status'] ) );
				foreach ( array_keys( $columns ) as $name ) {
					$line[] = isset( $by_name[ $name ] ) ? $by_name[ $name ] : '';
				}
				if ( $graded ) {
					$has    = isset( $row['meta']['quiz']['score'], $row['meta']['quiz']['total'] );
					$line[] = $has ? (int) $row['meta']['quiz']['score'] : '';
					$line[] = $has ? (int) $row['meta']['quiz']['total'] : '';
				}
				$line[] = (string) $row['page_url'];
				fputcsv( $out, array_map( array( __CLASS__, 'cell' ), $line ), ',', '"', '' );
				++$count;
				$after = (int) $row['id'];
			}
		} while ( count( $page['rows'] ) === self::BATCH );
		return $count;
	}

	/**
	 * El nombre de un estado, para personas.
	 *
	 * @param string $status Estado.
	 * @return string
	 */
	public static function status_label( $status ) {
		$labels = array(
			'new'  => __( 'New', 'kubo-forms' ),
			'read' => __( 'Read', 'kubo-forms' ),
			'spam' => __( 'Spam', 'kubo-forms' ),
		);
		return isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
	}
}
