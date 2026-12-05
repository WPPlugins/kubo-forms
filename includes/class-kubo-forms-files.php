<?php
/**
 * Los archivos que se suben con un formulario.
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Subir un archivo es lo que más agujeros ha dado en los plugins de formularios (Forminator, 2026: la
 * configuración del campo llegaba del navegador y dejaba subir `.php`). Por eso:
 *
 * - **Los tipos salen de una lista cerrada**, por grupos (documentos, imágenes, hojas de cálculo), y el campo
 *   elige entre ellos en el editor. Nada de lo que mande el navegador (el `accept`, el tipo MIME, la extensión)
 *   decide: se comprueba **por el contenido** con `wp_check_filetype_and_ext()`. Un `.php` con otro nombre, un
 *   HTML con extensión `.txt` o un SVG (puede llevar script) no entran.
 * - **Se guardan con un nombre aleatorio** y la extensión comprobada, en `uploads/kubo-forms/`, con un
 *   `.htaccess` que lo cierra (Apache), un `web.config` (IIS) y un `index.php` (sin listado). En Nginx el
 *   `.htaccess` no vale: lo que protege ahí es el nombre aleatorio de 32 caracteres, que no aparece en ninguna
 *   página. El nombre que dio el visitante solo se guarda como texto.
 * - **Se descargan solo desde el admin**, con nonce y la capacidad de ver envíos, como adjunto y con
 *   `nosniff`: el navegador no lo abre como página.
 * - **Se borran con su envío** (a mano, por la retención o al borrar los datos de una persona) y no se guardan
 *   nunca de un envío marcado como spam ni de uno con errores.
 * - **Nunca van adjuntos a la autorrespuesta** (la recibe una dirección que eligió el visitante): el aviso al
 *   dueño dice el nombre y enlaza el envío.
 */
final class Kubo_Forms_Files {

	const DIR = 'kubo-forms';

	/** Los tamaños máximos que se ofrecen, en MB. */
	const SIZES        = array( 1, 2, 5, 10, 20 );
	const DEFAULT_SIZE = 5;

	/** Campos de archivo por formulario, como mucho. */
	const MAX_FIELDS = 5;

	/**
	 * Los grupos de tipos que se pueden elegir: extensión (como las de `upload_mimes`) => tipo MIME.
	 *
	 * @return array<string, array<string, string>>
	 */
	public static function groups() {
		$groups = array(
			'documents'    => array(
				'pdf'  => 'application/pdf',
				'doc'  => 'application/msword',
				'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
				'odt'  => 'application/vnd.oasis.opendocument.text',
				'rtf'  => 'application/rtf',
				'txt'  => 'text/plain',
			),
			'images'       => array(
				'jpg|jpeg' => 'image/jpeg',
				'png'      => 'image/png',
				'gif'      => 'image/gif',
				'webp'     => 'image/webp',
			),
			'spreadsheets' => array(
				'xls'  => 'application/vnd.ms-excel',
				'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
				'ods'  => 'application/vnd.oasis.opendocument.spreadsheet',
				'csv'  => 'text/csv',
			),
		);

		/**
		 * Los grupos de tipos de archivo. Lo que se añada se comprueba igual, por el contenido; no añadas tipos que
		 * un navegador pueda ejecutar (HTML, SVG, JavaScript).
		 *
		 * @param array $groups Grupo => array( extensiones => MIME ).
		 */
		$groups = (array) apply_filters( 'kubo_forms_file_types', $groups );
		foreach ( $groups as $key => $mimes ) {
			$groups[ $key ] = array_filter(
				(array) $mimes,
				function ( $mime, $ext ) {
					return ! preg_match( '/(^|\|)(php\d?|phtml|phar|pht|html?|xhtml|svgz?|js|mjs|shtml|cgi|pl|py|sh|exe|htaccess)(\||$)/i', (string) $ext )
						&& ! preg_match( '/html|javascript|svg|php|x-sh|x-executable/i', (string) $mime );
				},
				ARRAY_FILTER_USE_BOTH
			);
		}
		return $groups;
	}

	/**
	 * Los tipos que admite un campo.
	 *
	 * @param array $field Campo normalizado.
	 * @return array<string, string> extensiones => MIME.
	 */
	public static function mimes( array $field ) {
		$groups = self::groups();
		$out    = array();
		foreach ( $field['file_types'] as $group ) {
			if ( isset( $groups[ $group ] ) ) {
				$out += $groups[ $group ];
			}
		}
		return $out;
	}

	/**
	 * Las extensiones que admite un campo, para enseñarlas y para el `accept`.
	 *
	 * @param array $field Campo normalizado.
	 * @return string[]
	 */
	public static function extensions( array $field ) {
		$out = array();
		foreach ( array_keys( self::mimes( $field ) ) as $exts ) {
			foreach ( explode( '|', $exts ) as $ext ) {
				$out[] = $ext;
			}
		}
		return $out;
	}

	/**
	 * El tamaño máximo de un campo, en bytes: el suyo, sin pasar del que admite el servidor.
	 *
	 * @param array $field Campo normalizado.
	 * @return int
	 */
	public static function max_bytes( array $field ) {
		return (int) min( $field['max_size'] * MB_IN_BYTES, wp_max_upload_size() );
	}

	/**
	 * Los archivos de una petición (`$_FILES['kubo_forms_files']`), uno por campo, solo los que PHP ha subido de
	 * verdad en esta petición (`is_uploaded_file()`): un `tmp_name` que apunte a otro fichero del servidor no se
	 * lee nunca.
	 *
	 * @param mixed $files El `$_FILES['kubo_forms_files']` tal cual.
	 * @return array<string, array> nombre del campo => name, tmp_name, error, size.
	 */
	public static function from_request( $files ) {
		$out = array();
		if ( ! is_array( $files ) || ! isset( $files['name'], $files['tmp_name'], $files['error'], $files['size'] ) || ! is_array( $files['name'] ) ) {
			return $out;
		}
		foreach ( $files['name'] as $field => $name ) {
			$field = (string) $field;
			if ( is_array( $name ) || ! isset( $files['tmp_name'][ $field ], $files['error'][ $field ], $files['size'][ $field ] ) ) {
				continue;
			}
			$error = (int) $files['error'][ $field ];
			$tmp   = (string) $files['tmp_name'][ $field ];
			if ( UPLOAD_ERR_OK === $error && ! is_uploaded_file( $tmp ) ) {
				continue;
			}
			$out[ $field ] = array(
				'name'     => (string) $name,
				'tmp_name' => UPLOAD_ERR_OK === $error ? $tmp : '',
				'error'    => $error,
				'size'     => (int) $files['size'][ $field ],
			);
		}
		return $out;
	}

	/**
	 * Comprueba un archivo contra su campo, sin moverlo.
	 *
	 * @param array      $field Campo normalizado.
	 * @param array|null $file  name, tmp_name, error, size; null si no se mandó.
	 * @return array `empty` (bool), `error` (texto o ''), y si vale `ext` y `type`.
	 */
	public static function check( array $field, $file ) {
		if ( ! is_array( $file ) || UPLOAD_ERR_NO_FILE === (int) $file['error'] || ( '' === $file['tmp_name'] && UPLOAD_ERR_OK === (int) $file['error'] ) ) {
			return array(
				'empty' => true,
				'error' => '',
			);
		}
		$max  = self::max_bytes( $field );
		$size = size_format( $max );
		if ( in_array( (int) $file['error'], array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) || (int) $file['size'] > $max ) {
			return array(
				'empty' => false,
				/* translators: %s: maximum file size, e.g. 5 MB */
				'error' => sprintf( __( 'The file is too large. The maximum is %s.', 'kubo-forms' ), $size ),
			);
		}
		if ( UPLOAD_ERR_OK !== (int) $file['error'] || ! is_file( $file['tmp_name'] ) || (int) $file['size'] <= 0 ) {
			return array(
				'empty' => false,
				'error' => __( 'The file could not be uploaded. Please try again.', 'kubo-forms' ),
			);
		}
		$check = wp_check_filetype_and_ext( $file['tmp_name'], sanitize_file_name( $file['name'] ), self::mimes( $field ) );
		if ( empty( $check['ext'] ) || empty( $check['type'] ) ) {
			return array(
				'empty' => false,
				/* translators: %s: list of allowed file extensions, e.g. PDF, DOC, JPG */
				'error' => sprintf( __( 'This type of file is not allowed. Allowed: %s.', 'kubo-forms' ), strtoupper( implode( ', ', self::extensions( $field ) ) ) ),
			);
		}
		return array(
			'empty' => false,
			'error' => '',
			'ext'   => strtolower( $check['ext'] ),
			'type'  => $check['type'],
		);
	}

	/**
	 * Guarda un archivo ya comprobado con un nombre aleatorio.
	 *
	 * @param array $field Campo normalizado.
	 * @param array $file  name, tmp_name, error, size.
	 * @param array $check Lo que devolvió check().
	 * @return array|null file (el nombre guardado), name (el del visitante), size, type; null si no se pudo.
	 */
	public static function store( array $field, array $file, array $check ) {
		if ( ! self::ensure_dir() ) {
			return null;
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$stored  = strtolower( wp_generate_password( 32, false, false ) ) . '.' . $check['ext'];
		$dir     = self::dir();
		$to_dir  = function ( $uploads ) use ( $dir ) {
			$uploads['path']   = $dir;
			$uploads['subdir'] = '/' . self::DIR;
			$uploads['url']    = $uploads['baseurl'] . '/' . self::DIR;
			return $uploads;
		};
		$name_it = function () use ( $stored ) {
			return $stored;
		};
		// Por referencia: wp_handle_sideload() no acepta un array escrito en la llamada.
		$upload = array(
			'name'     => 'upload.' . $check['ext'],
			'tmp_name' => $file['tmp_name'],
			'error'    => 0,
			'size'     => (int) $file['size'],
		);
		add_filter( 'upload_dir', $to_dir );
		$moved = wp_handle_sideload(
			$upload,
			array(
				'test_form'                => false,
				'mimes'                    => self::mimes( $field ),
				'unique_filename_callback' => $name_it,
			)
		);
		remove_filter( 'upload_dir', $to_dir );
		if ( ! is_array( $moved ) || isset( $moved['error'] ) || empty( $moved['file'] ) ) {
			return null;
		}
		return array(
			'file' => wp_basename( $moved['file'] ),
			'name' => self::display_name( $file['name'] ),
			'size' => (int) $file['size'],
			'type' => $check['type'],
		);
	}

	/**
	 * El nombre del archivo tal como lo dio el visitante, como texto seguro y corto.
	 *
	 * @param string $name Nombre.
	 * @return string
	 */
	public static function display_name( $name ) {
		$name = sanitize_file_name( wp_basename( (string) $name ) );
		return '' === $name ? 'file' : mb_substr( $name, 0, 150 );
	}

	/**
	 * La ruta de un archivo guardado, o '' si no está. Solo el nombre (`wp_basename`): lo guardado no puede
	 * salir de la carpeta aunque alguien escriba otra cosa en la base de datos.
	 *
	 * @param array $stored Lo de store().
	 * @return string
	 */
	public static function path( array $stored ) {
		$file = isset( $stored['file'] ) ? wp_basename( (string) $stored['file'] ) : '';
		if ( '' === $file || ! preg_match( '/^[a-z0-9]{32}\.[a-z0-9]{2,5}$/', $file ) ) {
			return '';
		}
		$path = self::dir() . '/' . $file;
		return is_file( $path ) ? $path : '';
	}

	/**
	 * Borra los archivos de un envío.
	 *
	 * @param array $files Lo guardado en el meta `files` del envío.
	 */
	public static function delete( array $files ) {
		foreach ( $files as $stored ) {
			$path = is_array( $stored ) ? self::path( $stored ) : '';
			if ( '' !== $path ) {
				wp_delete_file( $path );
			}
		}
	}

	/**
	 * La carpeta de los archivos.
	 *
	 * @return string
	 */
	public static function dir() {
		$uploads = wp_get_upload_dir();
		return untrailingslashit( $uploads['basedir'] ) . '/' . self::DIR;
	}

	/**
	 * Crea la carpeta con lo que la cierra, si no está.
	 *
	 * @return bool
	 */
	public static function ensure_dir() {
		$dir = self::dir();
		if ( ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		$guards = array(
			'.htaccess'  => "# Kubo Forms: los archivos subidos con los formularios solo se descargan desde el admin.\nRequire all denied\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
		);
		foreach ( $guards as $name => $content ) {
			/*
			 * Con PHP directo, no con WP_Filesystem: en un sitio que pide FTP o SSH para escribir (FS_METHOD distinto de
			 * `direct`, o sin credenciales guardadas), WP_Filesystem() no arranca durante el envío de un visitante, y
			 * se perdía todo envío con archivo. Es la carpeta de uploads, donde PHP ya escribe los archivos subidos
			 * (wp_handle_sideload() también lo hace sin WP_Filesystem).
			 */
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- uploads, en la petición del visitante: ver arriba.
			if ( ! is_file( $dir . '/' . $name ) && false === file_put_contents( $dir . '/' . $name, $content ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * El enlace de descarga de un archivo de un envío, desde el admin.
	 *
	 * @param int    $entry_id Envío.
	 * @param string $field    Nombre del campo.
	 * @return string
	 */
	public static function download_url( $entry_id, $field ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'kubo_forms_file',
					'entry'  => (int) $entry_id,
					'field'  => $field,
				),
				admin_url( 'admin-post.php' )
			),
			'kubo_forms_file_' . (int) $entry_id . '_' . $field
		);
	}

	/**
	 * Engancha la descarga.
	 */
	public static function boot() {
		add_action( 'admin_post_kubo_forms_file', array( __CLASS__, 'download' ) );
	}

	/**
	 * Descarga un archivo: con nonce y la capacidad de ver envíos, como adjunto.
	 */
	public static function download() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- el nonce lleva el envío y el campo: se leen para comprobarlo justo debajo.
		$entry_id = isset( $_GET['entry'] ) ? absint( $_GET['entry'] ) : 0;
		$field    = isset( $_GET['field'] ) ? sanitize_key( wp_unslash( $_GET['field'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		if ( ! current_user_can( 'kubo_forms_view_entries' ) || ! $entry_id || '' === $field ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'kubo-forms' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'kubo_forms_file_' . $entry_id . '_' . $field );
		$files  = Kubo_Forms_Entries::meta( $entry_id, 'files' );
		$stored = isset( $files[ $field ] ) && is_array( $files[ $field ] ) ? $files[ $field ] : array();
		$path   = self::path( $stored );
		if ( '' === $path ) {
			wp_die( esc_html__( 'This file is no longer available.', 'kubo-forms' ), '', array( 'response' => 404 ) );
		}
		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . str_replace( array( '"', "\r", "\n" ), '', self::display_name( $stored['name'] ) ) . '"' );
		header( 'Content-Length: ' . (int) filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- un archivo de hasta 20 MB, a trozos y sin cargarlo entero en memoria.
		readfile( $path );
		exit;
	}
}
