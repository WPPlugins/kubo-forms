<?php
/**
 * El HTML del campo: lo pinta Kubo_Forms_Render con la definición del formulario, no con estos atributos.
 *
 * @package KuboForms
 *
 * @var array    $attributes Atributos del bloque.
 * @var WP_Block $block      El bloque.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

echo Kubo_Forms_Render::kses( Kubo_Forms_Render::field_html( $block->name, $attributes ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_kses() con Kubo_Forms_Render::allowed_html(), dentro de kses().
