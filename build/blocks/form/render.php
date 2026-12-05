<?php
/**
 * El HTML del bloque, en el servidor (lo mismo que el shortcode).
 *
 * @package KuboForms
 *
 * @var array    $attributes Atributos del bloque.
 * @var string   $content    Contenido interior (no tiene).
 * @var WP_Block $block      El bloque.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$kubo_forms_html = Kubo_Forms_Plugin::render_form( isset( $attributes['formId'] ) ? (int) $attributes['formId'] : 0 );
if ( '' !== $kubo_forms_html ) {
	// get_block_wrapper_attributes() ya viene escapado; wp_kses_data() no lo cambia (no lleva etiquetas) y deja
	// el escapado a la vista de Plugin Check. El formulario, con su lista propia (wp_kses_post() quitaría los <input>),
	// por Kubo_Forms_Render::kses(), que es wp_kses() y después los corchetes de los value como entidades.
	// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escapado por wp_kses() dentro de Kubo_Forms_Render::kses().
	printf( '<div %1$s>%2$s</div>', wp_kses_data( get_block_wrapper_attributes() ), Kubo_Forms_Render::kses( $kubo_forms_html ) );
}
