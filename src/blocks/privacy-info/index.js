import { __ } from '@wordpress/i18n';
import { registerBlockType } from '@wordpress/blocks';
import { useBlockProps, InspectorControls } from '@wordpress/block-editor';
import { PanelBody, TextareaControl } from '@wordpress/components';
import metadata from './block.json';

/**
 * La información básica de protección de datos (la primera capa que pide la AEPD), junto al botón. Cada
 * epígrafe empieza con un texto pensado para un formulario de contacto; vacío, se usa ese texto
 * (Kubo_Forms_Privacy::info_items(), que el PHP deja en window.kuboFormsPrivacyInfo).
 */
const info = window.kuboFormsPrivacyInfo || { items: {} };

function Edit( { attributes, setAttributes } ) {
	const items = Object.entries( info.items );
	return (
		<div { ...useBlockProps( { className: 'kubo-forms-privacy-info' } ) }>
			<InspectorControls>
				<PanelBody title={ __( 'Basic data protection information', 'kubo-forms' ) }>
					<p>
						{ __( 'A starting point for a contact form, not legal advice: adapt each line to what you do with the data. Empty lines use the suggested text.', 'kubo-forms' ) }
					</p>
					{ items.map( ( [ key, item ] ) => (
						<TextareaControl
							key={ key }
							label={ item.label }
							placeholder={ item.default }
							value={ attributes[ key ] }
							onChange={ ( value ) => setAttributes( { [ key ]: value } ) }
							rows={ 2 }
							__nextHasNoMarginBottom
						/>
					) ) }
				</PanelBody>
			</InspectorControls>
			<p className="kubo-forms-privacy-info__title">{ __( 'Basic data protection information', 'kubo-forms' ) }</p>
			<dl>
				{ items.map( ( [ key, item ] ) => (
					<div key={ key }>
						<dt>{ item.label }</dt>
						<dd>{ attributes[ key ] || item.default }</dd>
					</div>
				) ) }
				{ info.policyUrl && (
					<div>
						<dt>{ __( 'Additional information', 'kubo-forms' ) }</dt>
						<dd>{ __( 'Privacy policy', 'kubo-forms' ) }</dd>
					</div>
				) }
			</dl>
		</div>
	);
}

registerBlockType( metadata.name, { edit: Edit } );
