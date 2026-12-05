<?php
/**
 * Una sección no pinta nada por sí misma: Kubo_Forms_Render::form() abre y cierra el `<fieldset>` de cada una al
 * recorrer el formulario. Dentro de una columna o fuera de un formulario no cuenta (Kubo_Forms_Schema::collect()).
 *
 * @package KuboForms
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
