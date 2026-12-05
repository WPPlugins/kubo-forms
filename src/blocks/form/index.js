/**
 * El bloque «Kubo Form» en el editor: elegir un formulario publicado. El HTML lo pinta el servidor
 * (render.php), así que el editor enseña la misma vista previa con ServerSideRender.
 */
import { registerBlockType } from '@wordpress/blocks';
import Edit from './edit';
import metadata from './block.json';

registerBlockType( metadata.name, { edit: Edit } );
