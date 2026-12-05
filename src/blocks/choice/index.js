import { __ } from '@wordpress/i18n';
import { registerBlockType } from '@wordpress/blocks';
import { useBlockProps, InspectorControls } from '@wordpress/block-editor';
import { SelectControl, TextareaControl, TextControl } from '@wordpress/components';
import { FieldSettings, Label, Help, useAutoName, Jumps, Quiz } from '../../shared/field';
import metadata from './block.json';

const DISPLAYS = [
	{ value: 'select', label: __( 'Dropdown', 'kubo-forms' ) },
	{ value: 'radio', label: __( 'Radio buttons', 'kubo-forms' ) },
	{ value: 'checkbox', label: __( 'Checkboxes', 'kubo-forms' ) },
];

function Edit( { attributes, setAttributes } ) {
	useAutoName( attributes, setAttributes );
	const { display, options } = attributes;
	return (
		<div { ...useBlockProps( { className: 'kubo-forms-field' } ) }>
			<FieldSettings attributes={ attributes } setAttributes={ setAttributes }>
				<SelectControl
					label={ __( 'Display', 'kubo-forms' ) }
					value={ display }
					options={ DISPLAYS }
					onChange={ ( value ) => setAttributes( { display: value } ) }
					__nextHasNoMarginBottom
					__next40pxDefaultSize
				/>
				{ display === 'select' && (
					<TextControl
						label={ __( 'First line of the dropdown', 'kubo-forms' ) }
						placeholder="—"
						value={ attributes.placeholder }
						onChange={ ( placeholder ) => setAttributes( { placeholder } ) }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
				) }
				<TextareaControl
					label={ __( 'Options, one per line', 'kubo-forms' ) }
					value={ options.join( '\n' ) }
					onChange={ ( value ) => setAttributes( { options: value.split( '\n' ) } ) }
					__nextHasNoMarginBottom
				/>
			</FieldSettings>
			<InspectorControls>
				{ display !== 'checkbox' && <Jumps attributes={ attributes } setAttributes={ setAttributes } /> }
				<Quiz attributes={ attributes } setAttributes={ setAttributes } type={ display } />
			</InspectorControls>
			<Label attributes={ attributes } as={ display === 'select' ? 'label' : 'p' } />
			{ display === 'select' ? (
				<select disabled>
					<option>{ attributes.placeholder || '—' }</option>
					{ options.filter( Boolean ).map( ( option, i ) => <option key={ i }>{ option }</option> ) }
				</select>
			) : (
				<ul className="kubo-forms-options">
					{ options.filter( Boolean ).map( ( option, i ) => (
						<li key={ i }>
							<input type={ display } disabled /> { option }
						</li>
					) ) }
				</ul>
			) }
			<Help attributes={ attributes } />
		</div>
	);
}

registerBlockType( metadata.name, {
	edit: Edit,
	variations: [
		...DISPLAYS.map( ( d ) => ( {
			name: d.value,
			title: d.label,
			attributes: { display: d.value },
			isActive: [ 'display' ],
			scope: [ 'inserter', 'transform' ],
			isDefault: d.value === 'select',
		} ) ),
		{
			name: 'source',
			icon: 'megaphone',
			title: __( 'How did you hear about us?', 'kubo-forms' ),
			attributes: {
				label: __( 'How did you hear about us?', 'kubo-forms' ),
				fieldName: 'source',
				display: 'select',
				placeholder: __( 'Choose one', 'kubo-forms' ),
				options: [
					__( 'Search engine', 'kubo-forms' ),
					__( 'Social media', 'kubo-forms' ),
					__( 'A recommendation', 'kubo-forms' ),
					__( 'Other', 'kubo-forms' ),
				],
			},
			isActive: ( block ) => block.fieldName === 'source',
			scope: [ 'inserter' ],
		},
	],
} );
