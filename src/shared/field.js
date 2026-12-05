/**
 * Lo común a los bloques de campo en el editor: el panel de ajustes (etiqueta, nombre interno, obligatorio,
 * ayuda) y el nombre que se pone solo a partir de la etiqueta.
 *
 * El nombre es la clave del dato en cada envío y en lo que se manda a Kubo CRM o a Kubo Mail: si cambiara con
 * la etiqueta, los envíos antiguos y los nuevos no casarían. Por eso se fija la primera vez que hay etiqueta y
 * a partir de ahí solo cambia si se edita a mano. El servidor lo vuelve a limpiar y lo hace único
 * (Kubo_Forms_Schema): esto es solo lo que se ve en el editor.
 */
import { __, sprintf } from '@wordpress/i18n';
import { InspectorControls, useBlockEditContext } from '@wordpress/block-editor';
import {
	PanelBody,
	TextControl,
	TextareaControl,
	ToggleControl,
	SelectControl,
	CheckboxControl,
	Button,
	__experimentalVStack as VStack,
} from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { useEffect, useMemo } from '@wordpress/element';

export function slug( text ) {
	return ( text || '' )
		.normalize( 'NFD' )
		.replace( /[̀-ͯ]/g, '' )
		.toLowerCase()
		.replace( /<[^>]*>/g, '' )
		.replace( /[^a-z0-9]+/g, '_' )
		.replace( /^_+|_+$/g, '' )
		.slice( 0, 40 );
}

export function useAutoName( attributes, setAttributes ) {
	const { label, fieldName } = attributes;
	useEffect( () => {
		if ( ! fieldName && label ) {
			setAttributes( { fieldName: slug( label ) } );
		}
	}, [ label, fieldName ] ); // eslint-disable-line react-hooks/exhaustive-deps
}

export function FieldSettings( { attributes, setAttributes, children } ) {
	const { label, fieldName, required, help } = attributes;
	return (
		<InspectorControls>
			<PanelBody title={ __( 'Field', 'kubo-forms' ) }>
				<TextControl
					label={ __( 'Label', 'kubo-forms' ) }
					value={ label }
					onChange={ ( value ) => setAttributes( { label: value } ) }
					__nextHasNoMarginBottom
					__next40pxDefaultSize
				/>
				<TextControl
					label={ __( 'Field name', 'kubo-forms' ) }
					help={ __( 'The key of this value in each submission and in what is sent to Kubo CRM or Kubo Mail. Changing it later separates old and new submissions.', 'kubo-forms' ) }
					value={ fieldName }
					onChange={ ( value ) => setAttributes( { fieldName: slug( value ) } ) }
					__nextHasNoMarginBottom
					__next40pxDefaultSize
				/>
				<ToggleControl
					label={ __( 'Required', 'kubo-forms' ) }
					checked={ !! required }
					onChange={ ( value ) => setAttributes( { required: value } ) }
					__nextHasNoMarginBottom
				/>
				<TextControl
					label={ __( 'Help text', 'kubo-forms' ) }
					value={ help }
					onChange={ ( value ) => setAttributes( { help: value } ) }
					__nextHasNoMarginBottom
					__next40pxDefaultSize
				/>
				{ children }
			</PanelBody>
			<Conditions attributes={ attributes } setAttributes={ setAttributes } />
		</InspectorControls>
	);
}

const FIELD_BLOCKS = [
	'kubo-forms/input',
	'kubo-forms/textarea',
	'kubo-forms/choice',
	'kubo-forms/consent',
	'kubo-forms/newsletter',
];
const MAX_RULES = 10;

/**
 * Las secciones que vienen después de un bloque (0.3.0): los bloques de sección del primer nivel del formulario que
 * están más abajo, con su número («Sección 3») y su id. Son los únicos destinos de un salto: solo hacia delante, como
 * Kubo_Forms_Schema::next_section() en el servidor.
 *
 * @param {string} clientId Este bloque.
 * @return {Array} id, title, number.
 */
export function useSectionsAfter( clientId ) {
	// Del store, solo lo que ya es estable (la lista de bloques y un id); la lista de secciones se deriva fuera, como en
	// useFields() de src/editor/index.js: montada en el selector era un array nuevo en cada llamada.
	const { blocks, top } = useSelect(
		( select ) => {
			const store = select( 'core/block-editor' );
			const parents = store.getBlockParents( clientId );
			return {
				blocks: store.getBlocks(),
				top: parents.length ? parents[ 0 ] : clientId,
			};
		},
		[ clientId ]
	);
	return useMemo( () => {
		const out = [];
		let reached = false;
		let number = 1;
		blocks.forEach( ( block ) => {
			if ( block.name === 'kubo-forms/section' ) {
				number++;
				if ( reached && block.clientId !== top && block.attributes.sectionId ) {
					out.push( { id: block.attributes.sectionId, title: block.attributes.title, number } );
				}
			}
			if ( block.clientId === top ) {
				reached = true;
			}
		} );
		return out;
	}, [ blocks, top ] );
}

/**
 * Las opciones de un destino: seguir, cada sección de más adelante y enviar.
 *
 * @param {Array}  later Secciones de useSectionsAfter().
 * @param {string} next  El texto de «seguir».
 * @return {Array} value, label.
 */
export function targetOptions( later, next ) {
	return [
		{ value: 'next', label: next },
		...later.map( ( section ) => ( {
			value: section.id,
			label: section.title
				? /* translators: 1: section number, 2: section title */ sprintf( __( 'Go to section %1$d (%2$s)', 'kubo-forms' ), section.number, section.title )
				: /* translators: %d: section number */ sprintf( __( 'Go to section %d', 'kubo-forms' ), section.number ),
		} ) ),
		{ value: 'submit', label: __( 'Submit the form', 'kubo-forms' ) },
	];
}

/**
 * «Ir a una sección según la respuesta» (0.3.0), en una opción única o un desplegable. Cada opción con su destino;
 * apagado, la pregunta no decide nada y manda lo que diga la sección.
 */
export function Jumps( { attributes, setAttributes } ) {
	const { clientId } = useBlockEditContext();
	const later = useSectionsAfter( clientId );
	const jumps = attributes.jumps || [];
	const options = ( attributes.options || [] ).map( ( o ) => o.trim() ).filter( Boolean );
	const on = jumps.length > 0;
	const targetOf = ( option ) => ( jumps.find( ( j ) => j.option === option ) || { to: 'next' } ).to;
	const set = ( option, to ) =>
		setAttributes( { jumps: options.map( ( o ) => ( { option: o, to: o === option ? to : targetOf( o ) } ) ) } );
	return (
		<PanelBody title={ __( 'Go to a section based on the answer', 'kubo-forms' ) } initialOpen={ on }>
			<VStack spacing={ 3 }>
				<ToggleControl
					label={ __( 'Choose where each answer goes', 'kubo-forms' ) }
					help={ later.length === 0 ? __( 'Add a section below this question first.', 'kubo-forms' ) : undefined }
					checked={ on }
					disabled={ ! on && later.length === 0 }
					onChange={ ( value ) =>
						setAttributes( { jumps: value ? options.map( ( o ) => ( { option: o, to: 'next' } ) ) : [] } )
					}
					__nextHasNoMarginBottom
				/>
				{ on &&
					options.map( ( option ) => (
						<SelectControl
							key={ option }
							label={ option }
							value={ targetOf( option ) }
							options={ targetOptions( later, __( 'Continue to the next section', 'kubo-forms' ) ) }
							onChange={ ( to ) => set( option, to ) }
							__nextHasNoMarginBottom
							__next40pxDefaultSize
						/>
					) ) }
			</VStack>
		</PanelBody>
	);
}

/**
 * Los campos que van antes de este en el formulario: la lógica condicional solo puede mirar esos (la misma regla
 * que Kubo_Forms_Schema::visible() en el servidor).
 *
 * @param {string} clientId Este bloque.
 * @return {Array} name, label, block, options.
 */
function useEarlierFields( clientId ) {
	// La lista de bloques, estable, del store; los campos, derivados fuera (ver useSectionsAfter()).
	const blocks = useSelect(
		( select ) => select( 'core/block-editor' ).getBlocks(),
		[]
	);
	return useMemo( () => {
		const out = [];
		let reached = false;
		const walk = ( list ) =>
			list.forEach( ( block ) => {
				if ( reached || block.clientId === clientId ) {
					reached = true;
					return;
				}
				const attrs = block.attributes || {};
				if ( FIELD_BLOCKS.includes( block.name ) && attrs.fieldName ) {
					out.push( {
						name: attrs.fieldName,
						label: ( attrs.label || attrs.fieldName ).replace( /<[^>]*>/g, '' ),
						block: block.name,
						options: block.name === 'kubo-forms/choice' ? attrs.options || [] : [],
					} );
				}
				walk( block.innerBlocks || [] );
			} );
		walk( blocks );
		return out;
	}, [ blocks, clientId ] );
}

function operators( field ) {
	if ( field && ( field.block === 'kubo-forms/consent' || field.block === 'kubo-forms/newsletter' ) ) {
		return [
			{ value: 'not_empty', label: __( 'is ticked', 'kubo-forms' ) },
			{ value: 'empty', label: __( 'is not ticked', 'kubo-forms' ) },
		];
	}
	return [
		{ value: 'is', label: __( 'is', 'kubo-forms' ) },
		{ value: 'is_not', label: __( 'is not', 'kubo-forms' ) },
		{ value: 'contains', label: __( 'contains', 'kubo-forms' ) },
		{ value: 'not_contains', label: __( 'does not contain', 'kubo-forms' ) },
		{ value: 'not_empty', label: __( 'is filled in', 'kubo-forms' ) },
		{ value: 'empty', label: __( 'is empty', 'kubo-forms' ) },
	];
}

/** «Lógica condicional»: enseñar este campo solo si se cumplen unas reglas sobre los campos de antes. */
function Conditions( { attributes, setAttributes } ) {
	const { clientId } = useBlockEditContext();
	const earlier = useEarlierFields( clientId );
	const conditions = attributes.conditions || { match: 'all', rules: [] };
	const rules = conditions.rules || [];
	const save = ( next ) => setAttributes( { conditions: { ...conditions, ...next } } );
	const fieldOf = ( name ) => earlier.find( ( field ) => field.name === name );
	const newRule = () => {
		const field = earlier[ 0 ];
		return { field: field ? field.name : '', op: operators( field )[ 0 ].value, value: '' };
	};
	const setRule = ( index, change ) =>
		save( { rules: rules.map( ( rule, i ) => ( i === index ? { ...rule, ...change } : rule ) ) } );

	return (
		<PanelBody title={ __( 'Conditional logic', 'kubo-forms' ) } initialOpen={ rules.length > 0 }>
			<VStack spacing={ 3 }>
				<ToggleControl
					label={ __( 'Show this field only if…', 'kubo-forms' ) }
					help={
						rules.length > 0
							? __( 'While it is hidden, it is not sent and not required.', 'kubo-forms' )
							: undefined
					}
					checked={ rules.length > 0 }
					disabled={ rules.length === 0 && earlier.length === 0 }
					onChange={ ( on ) => save( { rules: on ? [ newRule() ] : [] } ) }
					__nextHasNoMarginBottom
				/>
				{ rules.length === 0 && earlier.length === 0 && (
					<p className="kubo-forms-editor-note">
						{ __( 'A field can only depend on the fields above it. Add those first.', 'kubo-forms' ) }
					</p>
				) }
				{ rules.length > 1 && (
					<SelectControl
						label={ __( 'Show it when', 'kubo-forms' ) }
						value={ conditions.match || 'all' }
						options={ [
							{ value: 'all', label: __( 'all these are true', 'kubo-forms' ) },
							{ value: 'any', label: __( 'any of these is true', 'kubo-forms' ) },
						] }
						onChange={ ( value ) => save( { match: value } ) }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
				) }
				{ rules.map( ( rule, index ) => {
					const field = fieldOf( rule.field );
					const ops = operators( field );
					const needsValue = rule.op !== 'empty' && rule.op !== 'not_empty';
					return (
						<div className="kubo-forms-editor-rule" key={ index }>
							<SelectControl
								label={ __( 'Field', 'kubo-forms' ) }
								value={ rule.field }
								options={ [
									...( field ? [] : [ { value: rule.field, label: __( '(field not found)', 'kubo-forms' ) } ] ),
									...earlier.map( ( f ) => ( { value: f.name, label: f.label } ) ),
								] }
								onChange={ ( value ) => {
									const next = fieldOf( value );
									const nextOps = operators( next ).map( ( op ) => op.value );
									setRule( index, {
										field: value,
										op: nextOps.includes( rule.op ) ? rule.op : nextOps[ 0 ],
										value: '',
									} );
								} }
								__nextHasNoMarginBottom
								__next40pxDefaultSize
							/>
							<SelectControl
								label={ __( 'Condition', 'kubo-forms' ) }
								hideLabelFromVision
								value={ rule.op }
								options={ ops }
								onChange={ ( value ) => setRule( index, { op: value } ) }
								__nextHasNoMarginBottom
								__next40pxDefaultSize
							/>
							{ needsValue &&
								( field && field.options.length > 0 ? (
									<SelectControl
										label={ __( 'Value', 'kubo-forms' ) }
										hideLabelFromVision
										value={ rule.value }
										options={ [
											{ value: '', label: __( '— Choose —', 'kubo-forms' ) },
											...field.options.map( ( option ) => ( { value: option, label: option } ) ),
										] }
										onChange={ ( value ) => setRule( index, { value } ) }
										__nextHasNoMarginBottom
										__next40pxDefaultSize
									/>
								) : (
									<TextControl
										label={ __( 'Value', 'kubo-forms' ) }
										hideLabelFromVision
										placeholder={ __( 'Value', 'kubo-forms' ) }
										value={ rule.value }
										onChange={ ( value ) => setRule( index, { value } ) }
										__nextHasNoMarginBottom
										__next40pxDefaultSize
									/>
								) ) }
							<Button
								variant="link"
								isDestructive
								onClick={ () => save( { rules: rules.filter( ( r, i ) => i !== index ) } ) }
							>
								{ __( 'Remove this condition', 'kubo-forms' ) }
							</Button>
						</div>
					);
				} ) }
				{ rules.length > 0 && rules.length < MAX_RULES && (
					<Button variant="secondary" onClick={ () => save( { rules: [ ...rules, newRule() ] } ) }>
						{ __( 'Add a condition', 'kubo-forms' ) }
					</Button>
				) }
			</VStack>
		</PanelBody>
	);
}

const PATTERNS = [
	{ value: '', label: __( 'Any text', 'kubo-forms' ) },
	{ value: 'digits', label: __( 'Digits only', 'kubo-forms' ) },
	{ value: 'letters', label: __( 'Letters only', 'kubo-forms' ) },
	{ value: 'alphanumeric', label: __( 'Letters and digits, without spaces', 'kubo-forms' ) },
	{ value: 'postal_code_es', label: __( 'Spanish postcode', 'kubo-forms' ) },
	{ value: 'nif_es', label: __( 'Spanish DNI or NIE', 'kubo-forms' ) },
];

/**
 * «Validación de la respuesta» (0.4.0): longitud en el texto y el párrafo, rango en el número y un patrón de una lista
 * fija en el texto (Kubo_Forms_Schema::validation()). El servidor lo vuelve a comprobar todo.
 */
export function Validation( { attributes, setAttributes, type } ) {
	const rules = attributes.validation || {};
	const set = ( change ) => setAttributes( { validation: { ...rules, ...change } } );
	const count = ( value ) => ( value === '' ? 0 : Math.max( 0, parseInt( value, 10 ) || 0 ) );
	const isText = type === 'text' || type === 'textarea';
	if ( ! isText && type !== 'number' ) {
		return null;
	}
	const used = isText ? !! ( rules.min_length || rules.max_length || rules.pattern ) : !! ( rules.min || rules.max );
	return (
		<PanelBody title={ __( 'Response validation', 'kubo-forms' ) } initialOpen={ used }>
			<VStack spacing={ 3 }>
				{ isText && (
					<>
						<TextControl
							type="number"
							min={ 0 }
							label={ __( 'Minimum length (characters)', 'kubo-forms' ) }
							value={ rules.min_length || '' }
							onChange={ ( value ) => set( { min_length: count( value ) } ) }
							__nextHasNoMarginBottom
							__next40pxDefaultSize
						/>
						<TextControl
							type="number"
							min={ 0 }
							label={ __( 'Maximum length (characters)', 'kubo-forms' ) }
							value={ rules.max_length || '' }
							onChange={ ( value ) => set( { max_length: count( value ) } ) }
							__nextHasNoMarginBottom
							__next40pxDefaultSize
						/>
					</>
				) }
				{ type === 'text' && (
					<SelectControl
						label={ __( 'Format', 'kubo-forms' ) }
						help={ __( 'A fixed list, so every check is fast and the same in the browser and on the server.', 'kubo-forms' ) }
						value={ rules.pattern || '' }
						options={ PATTERNS }
						onChange={ ( pattern ) => set( { pattern } ) }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
				) }
				{ type === 'number' && (
					<>
						<TextControl
							type="number"
							step="any"
							label={ __( 'Minimum', 'kubo-forms' ) }
							value={ rules.min ?? '' }
							onChange={ ( min ) => set( { min } ) }
							__nextHasNoMarginBottom
							__next40pxDefaultSize
						/>
						<TextControl
							type="number"
							step="any"
							label={ __( 'Maximum', 'kubo-forms' ) }
							value={ rules.max ?? '' }
							onChange={ ( max ) => set( { max } ) }
							__nextHasNoMarginBottom
							__next40pxDefaultSize
						/>
					</>
				) }
			</VStack>
		</PanelBody>
	);
}

/** Si el formulario que se edita es un cuestionario (su ajuste, en el meta del formulario). */
function useQuizOn() {
	return useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		const meta = editor && editor.getEditedPostAttribute ? editor.getEditedPostAttribute( 'meta' ) : null;
		return !! meta?.kubo_forms_settings?.options?.quiz?.enabled;
	}, [] );
}

const QUIZ_TYPES = [ 'radio', 'select', 'checkbox', 'text' ];

/**
 * «Cuestionario» (0.5.0): la respuesta correcta (en las opciones, de entre ellas; en la respuesta corta, las aceptadas,
 * una por línea, sin distinguir mayúsculas ni espacios), los puntos y los mensajes. Solo en un formulario con el
 * cuestionario encendido. Corrige el servidor (Kubo_Forms_Schema::grade()): nada de esto sale en la página.
 */
export function Quiz( { attributes, setAttributes, type } ) {
	const on = useQuizOn();
	if ( ! on || ! QUIZ_TYPES.includes( type ) ) {
		return null;
	}
	const quiz = attributes.quiz || {};
	const set = ( change ) => setAttributes( { quiz: { ...quiz, ...change } } );
	const answers = Array.isArray( quiz.answers ) ? quiz.answers : [];
	const options = Array.isArray( attributes.options ) ? attributes.options.filter( Boolean ) : [];
	return (
		<PanelBody title={ __( 'Quiz', 'kubo-forms' ) } initialOpen>
			<VStack spacing={ 3 }>
				{ type === 'text' && (
					<TextareaControl
						label={ __( 'Accepted answers', 'kubo-forms' ) }
						help={ __( 'One per line. Upper and lower case and extra spaces do not matter.', 'kubo-forms' ) }
						value={ answers.join( '\n' ) }
						onChange={ ( value ) => set( { answers: value.split( '\n' ) } ) }
						__nextHasNoMarginBottom
					/>
				) }
				{ type === 'checkbox' && (
					<fieldset>
						<legend className="kubo-forms-quiz-legend">{ __( 'Correct answers', 'kubo-forms' ) }</legend>
						{ options.map( ( option ) => (
							<CheckboxControl
								key={ option }
								label={ option }
								checked={ answers.includes( option ) }
								onChange={ ( checked ) => set( { answers: checked ? [ ...answers.filter( ( a ) => options.includes( a ) ), option ] : answers.filter( ( a ) => a !== option ) } ) }
								__nextHasNoMarginBottom
							/>
						) ) }
					</fieldset>
				) }
				{ ( type === 'radio' || type === 'select' ) && (
					<SelectControl
						label={ __( 'Correct answer', 'kubo-forms' ) }
						value={ answers[ 0 ] && options.includes( answers[ 0 ] ) ? answers[ 0 ] : '' }
						options={ [ { value: '', label: __( '— None —', 'kubo-forms' ) }, ...options.map( ( option ) => ( { value: option, label: option } ) ) ] }
						onChange={ ( value ) => set( { answers: value ? [ value ] : [] } ) }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
				) }
				<TextControl
					type="number"
					min={ 0 }
					max={ 100 }
					label={ __( 'Points', 'kubo-forms' ) }
					value={ quiz.points ?? 1 }
					onChange={ ( value ) => set( { points: Math.max( 0, Math.min( 100, parseInt( value, 10 ) || 0 ) ) } ) }
					__nextHasNoMarginBottom
					__next40pxDefaultSize
				/>
				<TextareaControl
					label={ __( 'Message if the answer is right', 'kubo-forms' ) }
					value={ quiz.correct || '' }
					onChange={ ( correct ) => set( { correct } ) }
					__nextHasNoMarginBottom
				/>
				<TextareaControl
					label={ __( 'Message if the answer is wrong', 'kubo-forms' ) }
					value={ quiz.incorrect || '' }
					onChange={ ( incorrect ) => set( { incorrect } ) }
					__nextHasNoMarginBottom
				/>
			</VStack>
		</PanelBody>
	);
}

/** La etiqueta tal como se verá, con el asterisco si es obligatorio. */
export function Label( { attributes, as: Tag = 'label' } ) {
	const { label, fieldName, required } = attributes;
	return (
		<Tag className="kubo-forms-label">
			{ label || fieldName || __( '(no label)', 'kubo-forms' ) }
			{ required && <span className="kubo-forms-required"> *</span> }
			{ attributes.conditions?.rules?.length > 0 && (
				// Con su estilo en línea: el lienzo del editor es un iframe y editor.css no llega dentro.
				<span
					className="kubo-forms-editor-cond"
					style={ {
						marginLeft: 8,
						padding: '1px 7px',
						borderRadius: 999,
						background: '#eef2ff',
						color: '#3730a3',
						fontSize: 11,
						fontWeight: 500,
						verticalAlign: 2,
					} }
				>
					{ __( 'conditional', 'kubo-forms' ) }
				</span>
			) }
		</Tag>
	);
}

export function Help( { attributes } ) {
	return attributes.help ? <p className="kubo-forms-help">{ attributes.help }</p> : null;
}
