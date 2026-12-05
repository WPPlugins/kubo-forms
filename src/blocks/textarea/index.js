import { __ } from '@wordpress/i18n';
import { registerBlockType } from '@wordpress/blocks';
import { useBlockProps, InspectorControls } from '@wordpress/block-editor';
import { RangeControl, TextControl } from '@wordpress/components';
import { FieldSettings, Label, Help, useAutoName, Validation } from '../../shared/field';
import metadata from './block.json';

function Edit( { attributes, setAttributes } ) {
	useAutoName( attributes, setAttributes );
	return (
		<div { ...useBlockProps( { className: 'kubo-forms-field' } ) }>
			<FieldSettings attributes={ attributes } setAttributes={ setAttributes }>
				<TextControl
					label={ __( 'Placeholder', 'kubo-forms' ) }
					value={ attributes.placeholder }
					onChange={ ( placeholder ) => setAttributes( { placeholder } ) }
					__nextHasNoMarginBottom
					__next40pxDefaultSize
				/>
				<RangeControl
					label={ __( 'Rows', 'kubo-forms' ) }
					value={ attributes.rows }
					min={ 2 }
					max={ 20 }
					onChange={ ( rows ) => setAttributes( { rows } ) }
					__nextHasNoMarginBottom
					__next40pxDefaultSize
				/>
			</FieldSettings>
			<InspectorControls>
				<Validation attributes={ attributes } setAttributes={ setAttributes } type={ 'textarea' } />
			</InspectorControls>
			<Label attributes={ attributes } />
			<textarea rows={ attributes.rows } placeholder={ attributes.placeholder } disabled />
			<Help attributes={ attributes } />
		</div>
	);
}

registerBlockType( metadata.name, {
	edit: Edit,
	// «Mensaje», ya hecho: el campo que lleva casi cualquier formulario de contacto.
	variations: [
		{
			name: 'message',
			icon: 'format-chat',
			title: __( 'Message', 'kubo-forms' ),
			attributes: { label: __( 'Message', 'kubo-forms' ), fieldName: 'message', required: true },
			isActive: ( block ) => block.fieldName === 'message',
			scope: [ 'inserter' ],
		},
	],
} );
