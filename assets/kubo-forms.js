/*
 * Kubo Forms: el envío sin recargar la página.
 *
 * El formulario funciona sin este script (se envía y vuelve con el mensaje). Con él:
 *   - al pulsar Enviar, el botón se desactiva y dice «Enviando…» (y no se puede enviar dos veces);
 *   - si va bien, el mensaje de enviado sale arriba y el formulario se vacía para otro envío;
 *   - si hay errores, se marcan en cada campo, sin perder lo escrito, y el foco va al primero;
 *   - si el formulario llevaba demasiado tiempo abierto, se reintenta una vez con el sello nuevo;
 *   - si no hay conexión con el servidor, se dice, y lo escrito sigue ahí para volver a enviarlo;
 *   - si el formulario manda a una página de gracias o a otra URL, va ahí (el botón sigue en «Enviando…»);
 *   - con un campo de archivo, se manda como multipart, y un archivo demasiado grande se dice antes de subirlo.
 *
 * Manda lo mismo que el formulario a la ruta REST de Kubo Forms; el servidor valida igual que sin JavaScript
 * (Kubo_Forms_Submission). Sin jQuery ni dependencias: solo se carga en las páginas con un formulario.
 *
 * La lógica condicional: un campo con `data-kubo-if` se enseña o se oculta según lo que se va contestando, con la
 * misma regla que el servidor (Kubo_Forms_Schema::visible(): solo miran los campos de antes, y uno oculto cuenta
 * como vacío). Oculto, sus controles quedan desactivados: no se envían ni los pide el navegador.
 *
 * Al enviarse bien, el formulario dispara `kubo-forms:sent` ({ formId }), para medir la conversión (Kubo
 * Analytics, Google Analytics…) sin tocar este script. Si el dueño lo encendió en Ajustes (`data-kubo-track`) y el
 * tracker de Kubo Analytics está en la página, le manda el evento con el nombre del formulario: nunca lo escrito, y
 * solo después de que el servidor acepte el envío.
 */
( function () {
	'use strict';

	var FIELD = /^kubo_forms_fields\[([a-z0-9_]+)\](\[\])?$/;
	// Lo que tarda como mínimo una persona (Kubo_Forms_Stamp::MIN_AGE) y la edad a partir de la que un sello viene
	// de una página cacheada y se pide otro al empezar a rellenar (así el tiempo mínimo cuenta desde ahí).
	var MIN_MS = 3000;
	var OLD_STAMP = 600;
	var loadedAt = Date.now();

	function values( form ) {
		var fields = {};
		var data = new FormData( form );
		data.forEach( function ( value, key ) {
			var m = FIELD.exec( key );
			if ( ! m ) {
				return;
			}
			if ( m[ 2 ] ) {
				( fields[ m[ 1 ] ] = fields[ m[ 1 ] ] || [] ).push( String( value ) );
			} else {
				fields[ m[ 1 ] ] = String( value );
			}
		} );
		return fields;
	}

	function say( form, text, ok ) {
		var box = form.querySelector( '.kubo-forms-response' );
		if ( ! box ) {
			return;
		}
		box.setAttribute( 'role', ok ? 'status' : 'alert' );
		box.textContent = '';
		var p = document.createElement( 'p' );
		p.className = 'kubo-forms-message kubo-forms-message--' + ( ok ? 'ok' : 'error' );
		p.textContent = text;
		box.appendChild( p );
		// Que se vea: en un formulario largo, el aviso de arriba puede quedar fuera de la pantalla.
		var top = box.getBoundingClientRect().top;
		if ( top < 0 || top > window.innerHeight - 40 ) {
			box.scrollIntoView( { behavior: matchMedia( '(prefers-reduced-motion: reduce)' ).matches ? 'auto' : 'smooth', block: 'center' } );
		}
	}

	// La nota del cuestionario (0.5.0), como la da la REST: los textos ya escritos, pintados con textContent. Lo mismo
	// que Kubo_Forms_Render::quiz_html() sin JavaScript.
	function showQuiz( form, quiz ) {
		var box = form.querySelector( '.kubo-forms-response' );
		if ( ! box || ! quiz || ! quiz.heading ) {
			return;
		}
		var el = function ( tag, cls, text ) {
			var node = document.createElement( tag );
			node.className = cls;
			if ( text ) {
				node.textContent = text;
			}
			return node;
		};
		var wrap = el( 'div', 'kubo-forms-quiz' );
		wrap.appendChild( el( 'p', 'kubo-forms-quiz-score', quiz.heading ) );
		if ( quiz.items && quiz.items.length ) {
			var list = el( 'ol', 'kubo-forms-quiz-items' );
			quiz.items.forEach( function ( item ) {
				var li = el( 'li', 'kubo-forms-quiz-item kubo-forms-quiz-item--' + ( item.correct ? 'right' : 'wrong' ) );
				var q = el( 'p', 'kubo-forms-quiz-question', item.label );
				if ( item.points_text ) {
					q.appendChild( document.createTextNode( ' ' ) );
					q.appendChild( el( 'span', 'kubo-forms-quiz-points', item.points_text ) );
				}
				li.appendChild( q );
				li.appendChild( el( 'p', 'kubo-forms-quiz-mark', item.mark ) );
				if ( item.feedback ) {
					li.appendChild( el( 'p', 'kubo-forms-quiz-feedback', item.feedback ) );
				}
				if ( item.answer_text ) {
					li.appendChild( el( 'p', 'kubo-forms-quiz-answer', item.answer_text ) );
				}
				list.appendChild( li );
			} );
			wrap.appendChild( list );
		}
		box.appendChild( wrap );
	}

	function clearErrors( form ) {
		form.querySelectorAll( '[aria-invalid="true"]' ).forEach( function ( el ) {
			el.removeAttribute( 'aria-invalid' );
		} );
		form.querySelectorAll( '.kubo-forms-error' ).forEach( function ( el ) {
			el.textContent = '';
			el.hidden = true;
		} );
	}

	function showErrors( form, errors ) {
		var first = null;
		Object.keys( errors ).forEach( function ( name ) {
			var error = document.getElementById( form.id + '-' + name + '-error' );
			if ( error ) {
				error.textContent = errors[ name ];
				error.hidden = false;
			}
			form.querySelectorAll( '[name="kubo_forms_fields[' + name + ']"], [name="kubo_forms_fields[' + name + '][]"], [name="kubo_forms_files[' + name + ']"]' ).forEach( function ( el ) {
				el.setAttribute( 'aria-invalid', 'true' );
				first = first || el;
			} );
		} );
		if ( first ) {
			// Por secciones, el script de los pasos vuelve antes a la del primer error (kubo-forms-steps.js).
			form.dispatchEvent( new CustomEvent( 'kubo-forms:invalid', { detail: { element: first } } ) );
			first.focus();
		}
	}

	function busy( form, on ) {
		var button = form.querySelector( '.kubo-forms-submit' );
		if ( ! button ) {
			return;
		}
		if ( on ) {
			button.dataset.label = button.textContent;
			button.textContent = form.dataset.kuboSending || '…';
		} else if ( button.dataset.label ) {
			button.textContent = button.dataset.label;
		}
		button.disabled = on;
		button.classList.toggle( 'is-sending', on );
		form.setAttribute( 'aria-busy', on ? 'true' : 'false' );
	}

	function send( form, retried ) {
		var stamp = form.querySelector( '[name="kubo_forms_stamp"]' );
		var body;
		var headers = { Accept: 'application/json' };
		if ( form.querySelector( 'input[type="file"]' ) ) {
			// Con archivos, el formulario tal cual (multipart), como sin JavaScript: el servidor lee lo mismo.
			body = new FormData( form );
			body.set( 'page', location.href );
		} else {
			headers[ 'Content-Type' ] = 'application/json';
			var copy = form.querySelector( '[name="kubo_forms_copy"]' );
			body = JSON.stringify( { fields: values( form ), stamp: stamp ? stamp.value : '', page: location.href, copy: !! ( copy && copy.checked && ! copy.disabled ) } );
		}
		return fetch( form.dataset.kuboRest, {
			method: 'POST',
			credentials: 'same-origin',
			headers: headers,
			body: body,
		} ).then( function ( response ) {
			return response.json().then( function ( body ) {
				// Caducado: el servidor manda un sello nuevo, y se reintenta una vez sin que la persona haga nada.
				if ( 409 === response.status && body.stamp && stamp && ! retried ) {
					stamp.value = body.stamp;
					return send( form, true );
				}
				return { status: response.status, body: body };
			} );
		} );
	}

	/*
	 * El servidor contesta igual a un envío bueno y a uno que toma por spam (para no enseñar al robot qué le delata),
	 * así que aquí no se sabe. Lo que sí se ve en la página: la trampa rellena o un envío más rápido que una persona.
	 * Entonces no se cuenta como conversión ni se avisa con `kubo-forms:sent`: inflaría las cifras.
	 */
	function looksHuman( form ) {
		var trap = form.querySelector( '.kubo-forms-hp input' );
		return ! ( trap && '' !== trap.value ) && Date.now() - loadedAt >= MIN_MS;
	}

	// Un sello de hace más de diez minutos viene de una página cacheada: se pide otro al empezar a rellenar.
	function freshStamp( event ) {
		var form = event.target && event.target.closest && event.target.closest( 'form.kubo-forms[data-kubo-rest]' );
		if ( ! form || form.dataset.kuboFresh || ! window.fetch ) {
			return;
		}
		form.dataset.kuboFresh = '1';
		var stamp = form.querySelector( '[name="kubo_forms_stamp"]' );
		var time = stamp ? Number( String( stamp.value ).split( '.' )[ 1 ] ) : 0;
		if ( ! time || Date.now() / 1000 - time < OLD_STAMP ) {
			return;
		}
		loadedAt = Date.now();
		fetch( form.dataset.kuboRest.replace( /\/submissions(\?|$)/, '/stamp$1' ), { credentials: 'same-origin', headers: { Accept: 'application/json' } } )
			.then( function ( response ) {
				return response.ok ? response.json() : null;
			} )
			.then( function ( body ) {
				if ( body && body.stamp ) {
					stamp.value = body.stamp;
				}
			} )
			.catch( function () {} );
	}

	function track( form ) {
		var tracker = window.simpledata;
		if ( form.dataset.kuboTrack && tracker && 'function' === typeof tracker.track ) {
			try {
				tracker.track( form.dataset.kuboTrack, { form: form.getAttribute( 'aria-label' ) || String( form.dataset.kuboForm ) } );
			} catch ( e ) {}
		}
	}

	function onSubmit( event ) {
		var form = event.target;
		if ( ! form.matches || ! form.matches( 'form.kubo-forms[data-kubo-rest]' ) || ! window.fetch || ! window.FormData ) {
			return;
		}
		event.preventDefault();
		if ( 'true' === form.getAttribute( 'aria-busy' ) ) {
			return;
		}
		clearErrors( form );
		// Un archivo demasiado grande se dice antes de subirlo: el servidor lo rechazaría igual, después de esperar.
		var tooBig = {};
		form.querySelectorAll( 'input[type="file"][data-kubo-max]' ).forEach( function ( el ) {
			var file = ! el.disabled && el.files && el.files[ 0 ];
			var name = /\[([a-z0-9_]+)\]$/.exec( el.name );
			if ( file && name && file.size > Number( el.dataset.kuboMax ) ) {
				tooBig[ name[ 1 ] ] = el.dataset.kuboTooBig;
			}
		} );
		if ( Object.keys( tooBig ).length ) {
			say( form, tooBig[ Object.keys( tooBig )[ 0 ] ], false );
			showErrors( form, tooBig );
			return;
		}
		var human = looksHuman( form );
		busy( form, true );
		send( form, false )
			.then( function ( result ) {
				var body = result.body || {};
				if ( 200 === result.status && 'ok' === body.status && body.redirect ) {
					if ( human ) {
						track( form );
						form.dispatchEvent( new CustomEvent( 'kubo-forms:sent', { bubbles: true, detail: { formId: Number( form.dataset.kuboForm ), redirect: body.redirect } } ) );
					}
					window.location.assign( body.redirect );
					return;
				}
				busy( form, false );
				if ( 200 === result.status && 'ok' === body.status ) {
					// reset() devuelve cada campo a su valor inicial, también el sello: si se renovó, se conserva.
					var stamp = form.querySelector( '[name="kubo_forms_stamp"]' );
					var kept = stamp ? stamp.value : '';
					form.reset();
					if ( stamp ) {
						stamp.value = kept;
					}
					say( form, body.message, true );
					showQuiz( form, body.quiz );
					if ( human ) {
						track( form );
						form.dispatchEvent( new CustomEvent( 'kubo-forms:sent', { bubbles: true, detail: { formId: Number( form.dataset.kuboForm ) } } ) );
					}
					return;
				}
				say( form, body.message || form.dataset.kuboFailed, false );
				if ( body.errors ) {
					showErrors( form, body.errors );
				}
			} )
			.catch( function () {
				busy( form, false );
				say( form, form.dataset.kuboFailed, false );
			} );
	}

	// --- Lógica condicional -----------------------------------------------------------------------------

	function fieldValue( form, name ) {
		var controls = form.querySelectorAll( '[name="kubo_forms_fields[' + name + ']"], [name="kubo_forms_fields[' + name + '][]"]' );
		var list = [];
		var single = null;
		controls.forEach( function ( el ) {
			// `:disabled` y no `.disabled`: un control de una sección que no está en la ruta lo está por su `<fieldset>`.
			if ( el.matches( ':disabled' ) ) {
				return;
			}
			if ( 'checkbox' === el.type || 'radio' === el.type ) {
				if ( el.checked ) {
					list.push( el.value );
				}
			} else {
				single = el.value;
			}
		} );
		return null !== single ? ( '' === single.trim() ? [] : [ single ] ) : list;
	}

	function ruleMet( rule, values ) {
		var list = values.map( function ( v ) {
			return String( v ).trim().toLowerCase();
		} );
		var wanted = String( rule.value || '' ).trim().toLowerCase();
		var found = list.some( function ( v ) {
			return '' !== wanted && -1 !== v.indexOf( wanted );
		} );
		switch ( rule.op ) {
			case 'empty':
				return 0 === list.length;
			case 'not_empty':
				return list.length > 0;
			case 'is_not':
				return -1 === list.indexOf( wanted );
			case 'contains':
				return found;
			case 'not_contains':
				return ! found;
			default:
				return -1 !== list.indexOf( wanted );
		}
	}

	function applyConditions( form ) {
		// En el orden del formulario: lo que se acaba de ocultar ya cuenta como vacío para los de después.
		form.querySelectorAll( '[data-kubo-if]' ).forEach( function ( wrapper ) {
			var spec;
			try {
				spec = JSON.parse( wrapper.getAttribute( 'data-kubo-if' ) );
			} catch ( e ) {
				return;
			}
			var rules = spec.rules || [];
			var results = rules.map( function ( rule ) {
				return ruleMet( rule, fieldValue( form, rule.field ) );
			} );
			var show = 'any' === spec.match ? results.indexOf( true ) !== -1 : results.indexOf( false ) === -1;
			if ( wrapper.hidden !== ! show ) {
				wrapper.hidden = ! show;
			}
			wrapper.querySelectorAll( 'input, select, textarea' ).forEach( function ( el ) {
				el.disabled = ! show;
			} );
		} );
	}

	function onChange( event ) {
		var form = event.target.closest && event.target.closest( 'form.kubo-forms' );
		if ( form && form.querySelector( '[data-kubo-if]' ) ) {
			applyConditions( form );
		}
	}

	function setUp() {
		document.querySelectorAll( 'form.kubo-forms' ).forEach( function ( form ) {
			if ( form.querySelector( '[data-kubo-if]' ) ) {
				applyConditions( form );
			}
		} );
	}

	document.addEventListener( 'submit', onSubmit );
	document.addEventListener( 'focusin', freshStamp );
	document.addEventListener( 'input', onChange );
	document.addEventListener( 'change', onChange );
	// Tras vaciar el formulario (enviado), los campos condicionales vuelven a como empiezan.
	document.addEventListener( 'reset', function ( event ) {
		var form = event.target;
		if ( form.matches && form.matches( 'form.kubo-forms' ) ) {
			setTimeout( function () {
				applyConditions( form );
			}, 0 );
		}
	} );
	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', setUp );
	} else {
		setUp();
	}
}() );
