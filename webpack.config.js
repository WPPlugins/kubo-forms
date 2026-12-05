/**
 * La configuración de @wordpress/scripts más una entrada que no es un bloque: el panel de ajustes del
 * formulario en el editor (src/editor). Los bloques los sigue encontrando solo, por sus block.json.
 */
const path = require( 'path' );
const defaults = require( '@wordpress/scripts/config/webpack.config' );

const [ scripts, ...rest ] = Array.isArray( defaults ) ? defaults : [ defaults ];
const blocks = scripts.entry;

module.exports = [
	{
		...scripts,
		entry: async () => ( {
			...( typeof blocks === 'function' ? await blocks() : blocks ),
			'editor/index': path.resolve( __dirname, 'src/editor/index.js' ),
		} ),
	},
	...rest,
];
