import { __ } from '@wordpress/i18n';
import { registerBlockType } from '@wordpress/blocks';
import { useBlockProps, RichText } from '@wordpress/block-editor';
import { FieldSettings, Help, useAutoName } from '../../shared/field';
import metadata from './block.json';

/**
 * La casilla de aceptación. Se escribe la etiqueta en el propio bloque, con un enlace a la política de
 * privacidad si se quiere (el servidor solo admite enlaces, negrita y cursiva). Nunca sale marcada: el RGPD no
 * admite «las casillas ya marcadas» como consentimiento.
 */
function Edit( { attributes, setAttributes } ) {
	useAutoName( attributes, setAttributes );
	return (
		<div { ...useBlockProps( { className: 'kubo-forms-field kubo-forms-field--consent' } ) }>
			<FieldSettings attributes={ attributes } setAttributes={ setAttributes } />
			<input type="checkbox" disabled />
			<span>
				<RichText
					tagName="span"
					value={ attributes.label }
					onChange={ ( label ) => setAttributes( { label } ) }
					allowedFormats={ [ 'core/link', 'core/bold', 'core/italic' ] }
					placeholder={ __( 'I have read and accept the privacy policy.', 'kubo-forms' ) }
				/>
				{ attributes.required && <span className="kubo-forms-required"> *</span> }
			</span>
			<Help attributes={ attributes } />
		</div>
	);
}

registerBlockType( metadata.name, {
	edit: Edit,
	// Arrastrada al formulario, ya trae el texto de la privacidad con el enlace a la política del sitio
	// (Kubo_Forms_Templates::privacy_label(), que el PHP deja en window.kuboFormsPrivacyLabel).
	variations: [
		{
			name: 'privacy',
			icon: 'privacy',
			title: __( 'Privacy acceptance', 'kubo-forms' ),
			attributes: {
				label: window.kuboFormsPrivacyLabel || __( 'I have read and accept the privacy policy.', 'kubo-forms' ),
				fieldName: 'privacy',
			},
			isActive: ( block ) => block.fieldName === 'privacy',
			scope: [ 'inserter' ],
			isDefault: true,
		},
	],
} );
