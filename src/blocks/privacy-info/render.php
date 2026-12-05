<?php
/**
 * La información básica de protección de datos. No es un campo: se pinta donde la ponga el formulario.
 *
 * @package KuboForms
 *
 * @var array $attributes Atributos del bloque.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

echo wp_kses_post( Kubo_Forms_Privacy::info_html( $attributes ) );
