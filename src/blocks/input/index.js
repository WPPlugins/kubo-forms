import { __ } from '@wordpress/i18n';
import { registerBlockType } from '@wordpress/blocks';
import { useBlockProps, InspectorControls } from '@wordpress/block-editor';
import { SelectControl, TextControl } from '@wordpress/components';
import { FieldSettings, Label, Help, useAutoName, Validation, Quiz } from '../../shared/field';
import metadata from './block.json';

const TYPES = [
	{ value: 'text', label: __( 'Text', 'kubo-forms' ) },
	{ value: 'email', label: __( 'Email', 'kubo-forms' ) },
	{ value: 'tel', label: __( 'Phone', 'kubo-forms' ) },
	{ value: 'number', label: __( 'Number', 'kubo-forms' ) },
	{ value: 'url', label: __( 'Website', 'kubo-forms' ) },
	{ value: 'date', label: __( 'Date', 'kubo-forms' ) },
];

function Edit( { attributes, setAttributes } ) {
	useAutoName( attributes, setAttributes );
	return (
		<div { ...useBlockProps( { className: 'kubo-forms-field' } ) }>
			<FieldSettings attributes={ attributes } setAttributes={ setAttributes }>
				<SelectControl
					label={ __( 'Type', 'kubo-forms' ) }
					value={ attributes.type }
					options={ TYPES }
					onChange={ ( type ) => setAttributes( { type } ) }
					__nextHasNoMarginBottom
					__next40pxDefaultSize
				/>
				<TextControl
					label={ __( 'Placeholder', 'kubo-forms' ) }
					value={ attributes.placeholder }
					onChange={ ( placeholder ) => setAttributes( { placeholder } ) }
					__nextHasNoMarginBottom
					__next40pxDefaultSize
				/>
			</FieldSettings>
			<InspectorControls>
				<Validation attributes={ attributes } setAttributes={ setAttributes } type={ attributes.type || 'text' } />
				<Quiz attributes={ attributes } setAttributes={ setAttributes } type={ attributes.type || 'text' } />
			</InspectorControls>
			<Label attributes={ attributes } />
			<input type={ attributes.type } placeholder={ attributes.placeholder } disabled />
			<Help attributes={ attributes } />
		</div>
	);
}

/*
 * Los campos ya hechos, como en el panel de campos de WPForms: «Nombre», «Email» o «Teléfono» se arrastran al
 * formulario con su etiqueta, su nombre interno estable (la clave del dato en cada envío) y el autocompletado del
 * navegador puesto. Solo en el insertador: cambiar el tipo de un campo (transformar) no le toca la etiqueta.
 */
const PRESETS = [
	{ name: 'name', icon: 'admin-users', title: __( 'Name', 'kubo-forms' ), attributes: { fieldName: 'name', required: true, autocomplete: 'name' }, keywords: [ __( 'first name', 'kubo-forms' ) ] },
	{ name: 'last-name', icon: 'admin-users', title: __( 'Last name', 'kubo-forms' ), attributes: { fieldName: 'last_name', autocomplete: 'family-name' }, keywords: [ __( 'surname', 'kubo-forms' ) ] },
	{ name: 'email', icon: 'email', title: __( 'Email', 'kubo-forms' ), attributes: { type: 'email', fieldName: 'email', required: true, autocomplete: 'email' } },
	{ name: 'phone', icon: 'phone', title: __( 'Phone', 'kubo-forms' ), attributes: { type: 'tel', fieldName: 'phone', autocomplete: 'tel' }, keywords: [ __( 'mobile', 'kubo-forms' ) ] },
	{ name: 'company', icon: 'building', title: __( 'Company', 'kubo-forms' ), attributes: { fieldName: 'company', autocomplete: 'organization' } },
	{ name: 'website', icon: 'admin-site', title: __( 'Website', 'kubo-forms' ), attributes: { type: 'url', fieldName: 'website', autocomplete: 'url' } },
	{ name: 'number', icon: 'calculator', title: __( 'Number', 'kubo-forms' ), attributes: { type: 'number' } },
	{ name: 'date', icon: 'calendar-alt', title: __( 'Date', 'kubo-forms' ), attributes: { type: 'date' } },
];

registerBlockType( metadata.name, {
	edit: Edit,
	variations: [
		...PRESETS.map( ( p ) => ( {
			...p,
			attributes: { label: p.title, ...p.attributes },
			// Un campo es «Email» si es de tipo email y se llama email; uno de tipo email con otro nombre es un
			// campo de texto más (su etiqueta ya dice qué es).
			isActive: ( block, variation ) =>
				( block.type || 'text' ) === ( variation.type || 'text' ) &&
				( ! variation.fieldName || block.fieldName === variation.fieldName ),
			scope: [ 'inserter' ],
		} ) ),
		...TYPES.map( ( t ) => ( {
			name: 'type-' + t.value,
			title: t.label,
			attributes: { type: t.value },
			isActive: () => false,
			scope: [ 'transform' ],
		} ) ),
	],
} );
