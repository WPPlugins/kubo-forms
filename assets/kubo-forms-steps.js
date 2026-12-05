/*
 * Kubo Forms: un formulario por secciones, paso a paso (0.3.0), y el orden aleatorio (0.4.0).
 *
 * Sin este script se ven todas las secciones y se envía entero; el servidor recorre la ruta igual
 * (Kubo_Forms_Submission::validate()). Con él, una sección cada vez, con Atrás, Siguiente, la barra y
 * «Sección 2 de 4». La regla de adónde se va es la del servidor (Kubo_Forms_Schema::next_section()): la última
 * pregunta con saltos contestada de la sección, si no la de la sección, y solo hacia delante.
 *
 * Las secciones que no están en la ruta quedan `disabled` (su `<fieldset>`): no se envían ni piden sus
 * obligatorios. Las ya pasadas, ocultas pero activas: lo contestado se envía. Este mismo fichero lo sirve la nube
 * (backend/src/lib/pasos.ts es su copia exacta).
 *
 * El orden aleatorio de las preguntas y de las opciones (`data-kubo-shuffle`) se hace aquí y no en el servidor: la
 * página de WordPress suele estar en caché y saldría siempre igual. Las preguntas se barajan dentro de su sección,
 * entre los huecos que ocupan (una columna, un párrafo o la casilla de aceptación se quedan donde están), y nunca las
 * que tienen lógica condicional. La nube baraja en el servidor y no pone el atributo.
 */
( function () {
	'use strict';

	function sectionsOf( form ) {
		return [].slice.call( form.querySelectorAll( '.kubo-forms-section' ) );
	}

	function valueOf( wrapper ) {
		var out = '';
		wrapper.querySelectorAll( 'input, select' ).forEach( function ( el ) {
			if ( el.matches( ':disabled' ) ) {
				return;
			}
			if ( 'radio' === el.type ) {
				if ( el.checked ) {
					out = el.value;
				}
			} else if ( 'SELECT' === el.tagName ) {
				out = el.value;
			}
		} );
		return out;
	}

	function target( sections, i ) {
		var to = sections[ i ].getAttribute( 'data-kubo-next' ) || 'next';
		sections[ i ].querySelectorAll( '[data-kubo-jumps]' ).forEach( function ( wrapper ) {
			var jumps;
			var value = valueOf( wrapper );
			if ( wrapper.hidden || '' === value ) {
				return;
			}
			try {
				jumps = JSON.parse( wrapper.getAttribute( 'data-kubo-jumps' ) );
			} catch ( e ) {
				return;
			}
			to = 'next';
			jumps.forEach( function ( jump ) {
				if ( jump.option === value ) {
					to = jump.to;
				}
			} );
		} );
		if ( 'submit' === to ) {
			return -1;
		}
		for ( var k = i + 1; 'next' !== to && k < sections.length; k++ ) {
			if ( sections[ k ].getAttribute( 'data-kubo-section' ) === to ) {
				return k;
			}
		}
		return i + 1 < sections.length ? i + 1 : -1;
	}

	function shuffle( list ) {
		for ( var i = list.length - 1; i > 0; i-- ) {
			var j = Math.floor( Math.random() * ( i + 1 ) );
			var t = list[ i ];
			list[ i ] = list[ j ];
			list[ j ] = t;
		}
		return list;
	}

	// Pone `items` en los huecos que ocupaban, en otro orden.
	function permute( items ) {
		var marks = items.map( function ( el ) {
			var mark = document.createComment( '' );
			el.parentNode.insertBefore( mark, el );
			return mark;
		} );
		shuffle( items.slice() ).forEach( function ( el, i ) {
			marks[ i ].parentNode.replaceChild( el, marks[ i ] );
		} );
	}

	function shuffleForm( form ) {
		var what = ' ' + ( form.getAttribute( 'data-kubo-shuffle' ) || '' ) + ' ';
		if ( -1 !== what.indexOf( ' questions ' ) ) {
			var groups = sectionsOf( form );
			( groups.length ? groups : [ form ] ).forEach( function ( group ) {
				permute( [].slice.call( group.children ).filter( function ( el ) {
					return el.matches( '.kubo-forms-field:not([data-kubo-if]):not(.kubo-forms-field--consent):not(.kubo-forms-field--newsletter)' );
				} ) );
			} );
		}
		if ( -1 !== what.indexOf( ' options ' ) ) {
			form.querySelectorAll( '.kubo-forms-options' ).forEach( function ( list ) {
				permute( [].slice.call( list.children ) );
			} );
			form.querySelectorAll( 'select' ).forEach( function ( select ) {
				permute( [].slice.call( select.options ).filter( function ( option ) {
					return '' !== option.value;
				} ) );
			} );
		}
	}

	function show( form, focus ) {
		var state = form.kuboSteps;
		var sections = sectionsOf( form );
		var current = state.path[ state.path.length - 1 ];
		var next = target( sections, current );
		sections.forEach( function ( section, i ) {
			section.hidden = i !== current;
			section.disabled = -1 === state.path.indexOf( i );
		} );
		state.back.hidden = state.path.length < 2;
		state.next.hidden = -1 === next;
		state.submit.hidden = -1 !== next;
		if ( state.copy ) {
			state.copy.hidden = -1 !== next;
		}
		state.bar.querySelector( 'progress' ).value = current + 1;
		state.bar.querySelector( '.kubo-forms-step-count' ).textContent = String( state.bar.getAttribute( 'data-kubo-step-text' ) || '%1$s / %2$s' )
			.replace( '%1$s', String( current + 1 ) )
			.replace( '%2$s', String( sections.length ) );
		if ( focus ) {
			var first = sections[ current ].querySelector( 'legend, input:not([type="hidden"]), select, textarea' );
			form.scrollIntoView( { block: 'start', behavior: matchMedia( '(prefers-reduced-motion: reduce)' ).matches ? 'auto' : 'smooth' } );
			if ( first ) {
				if ( 'LEGEND' === first.tagName ) {
					first.setAttribute( 'tabindex', '-1' );
				}
				first.focus( { preventScroll: true } );
			}
		}
	}

	// Lo de la sección de ahora tiene que valer antes de seguir: lo que pide el HTML (obligatorio, formato). El
	// servidor lo vuelve a mirar todo al enviar.
	function valid( form ) {
		var state = form.kuboSteps;
		var section = sectionsOf( form )[ state.path[ state.path.length - 1 ] ];
		var bad = null;
		section.querySelectorAll( 'input, select, textarea' ).forEach( function ( el ) {
			if ( ! bad && ! el.matches( ':disabled' ) && el.willValidate && ! el.checkValidity() ) {
				bad = el;
			}
		} );
		if ( bad ) {
			bad.reportValidity();
		}
		return ! bad;
	}

	function forward( form ) {
		var state = form.kuboSteps;
		var current = state.path[ state.path.length - 1 ];
		var next = target( sectionsOf( form ), current );
		if ( -1 === next || ! valid( form ) ) {
			return;
		}
		state.path.push( next );
		show( form, true );
	}

	// Ir a la sección de un control (un error del servidor): si está en la ruta, se vuelve hasta ella.
	function reveal( form, el ) {
		var state = form.kuboSteps;
		var section = el && el.closest( '.kubo-forms-section' );
		var index = sectionsOf( form ).indexOf( section );
		var at = state.path.indexOf( index );
		if ( -1 !== at ) {
			state.path = state.path.slice( 0, at + 1 );
			show( form, false );
		}
	}

	function setUp( form ) {
		var sections = sectionsOf( form );
		if ( sections.length < 2 || form.kuboSteps ) {
			return;
		}
		var state = {
			path: [ 0 ],
			bar: form.querySelector( '.kubo-forms-steps' ),
			back: form.querySelector( '.kubo-forms-back' ),
			next: form.querySelector( '.kubo-forms-next' ),
			submit: form.querySelector( '.kubo-forms-submit' ),
			copy: form.querySelector( '.kubo-forms-copy' ),
		};
		if ( ! state.bar || ! state.back || ! state.next || ! state.submit ) {
			return;
		}
		form.kuboSteps = state;
		form.classList.add( 'kubo-forms--steps' );
		state.bar.hidden = false;
		// Con los pasos, lo que no está en la ruta queda desactivado: los obligatorios ya no estorban a quien se salta
		// una sección (sin JavaScript no llevan `required`, Kubo_Forms_Schema::skippable()).
		form.querySelectorAll( '[data-kubo-required]' ).forEach( function ( el ) {
			el.required = true;
		} );
		state.back.addEventListener( 'click', function () {
			state.path.pop();
			show( form, true );
		} );
		state.next.addEventListener( 'click', function () {
			forward( form );
		} );
		// Intro en un campo de una sección que no es la última: Siguiente, no enviar.
		form.addEventListener( 'submit', function ( event ) {
			if ( ! state.submit.hidden ) {
				return;
			}
			event.preventDefault();
			event.stopPropagation();
			forward( form );
		} );
		form.addEventListener( 'change', function () {
			show( form, false );
		} );
		form.addEventListener( 'kubo-forms:invalid', function ( event ) {
			reveal( form, event.detail && event.detail.element );
		} );
		form.addEventListener( 'reset', function () {
			setTimeout( function () {
				state.path = [ 0 ];
				show( form, false );
			}, 0 );
		} );
		// Si la página vuelve con errores (sin JavaScript en el envío, o la nube), se recorre la ruta con lo que ya hay
		// escrito hasta la primera sección con uno.
		var invalid = form.querySelector( '[aria-invalid="true"]' );
		if ( invalid ) {
			var stop = sections.indexOf( invalid.closest( '.kubo-forms-section' ) );
			for ( var i = 0; -1 !== stop && i !== stop && -1 !== i && state.path.length <= sections.length; ) {
				i = target( sections, i );
				if ( -1 !== i ) {
					state.path.push( i );
				}
			}
			if ( state.path[ state.path.length - 1 ] !== stop ) {
				state.path = [ 0 ];
			}
		}
		show( form, false );
	}

	function setUpAll() {
		document.querySelectorAll( 'form.kubo-forms' ).forEach( function ( form ) {
			if ( form.hasAttribute( 'data-kubo-shuffle' ) && ! form.kuboShuffled ) {
				form.kuboShuffled = true;
				shuffleForm( form );
			}
			setUp( form );
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', setUpAll );
	} else {
		setUpAll();
	}
}() );
