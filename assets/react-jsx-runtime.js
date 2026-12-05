/**
 * Kubo Forms: el `react-jsx-runtime` de WordPress 6.6 para WordPress 6.5.
 *
 * Los scripts del editor se compilan con el JSX automático de @wordpress/scripts, que depende del script
 * `react-jsx-runtime` (`window.ReactJSXRuntime`). WordPress lo trae desde la 6.6; en la 6.5 no existe y, sin una
 * dependencia, WordPress no carga los bloques ni el panel del formulario. El plugin lo registra con este fichero solo
 * si WordPress no lo tiene. Hace lo mismo que el de React con `React.createElement`: `jsxs` (hijos fijos) los pasa
 * uno a uno, como el JSX clásico, para que React no pida un `key` a cada uno.
 */
( function ( React ) {
	if ( ! React || window.ReactJSXRuntime ) {
		return;
	}
	var own = Object.prototype.hasOwnProperty;
	function runtime( isStatic ) {
		return function ( type, props, key ) {
			var config = {};
			var name;
			for ( name in props ) {
				if ( own.call( props, name ) && 'children' !== name ) {
					config[ name ] = props[ name ];
				}
			}
			if ( undefined !== key ) {
				config.key = key;
			}
			if ( ! props || ! own.call( props, 'children' ) ) {
				return React.createElement( type, config );
			}
			if ( isStatic && Array.isArray( props.children ) ) {
				return React.createElement.apply( null, [ type, config ].concat( props.children ) );
			}
			return React.createElement( type, config, props.children );
		};
	}
	window.ReactJSXRuntime = { jsx: runtime( false ), jsxs: runtime( true ), Fragment: React.Fragment };
}( window.React ) );
