import { __, sprintf } from '@wordpress/i18n';
import { registerBlockType } from '@wordpress/blocks';
import { useBlockProps, InspectorControls } from '@wordpress/block-editor';
import { PanelBody, SelectControl, TextControl, TextareaControl } from '@wordpress/components';
import { useEffect } from '@wordpress/element';
import { slug, useSectionsAfter, targetOptions } from '../../shared/field';
import metadata from './block.json';

/**
 * Una sección nueva (0.3.0), como en Google Forms: el bloque es la frontera entre dos secciones. Arriba, adónde va
 * la sección anterior al terminar (la siguiente, otra de más adelante o enviar); debajo, el título y la descripción
 * de la que empieza. Su id es fijo desde que se pone: los saltos lo nombran (Kubo_Forms_Schema::target()).
 */
function Edit( { attributes, setAttributes, clientId } ) {
	const { sectionId, title, description, goTo } = attributes;
	const later = useSectionsAfter( clientId, true );
	useEffect( () => {
		if ( ! sectionId ) {
			setAttributes( { sectionId: slug( title ) || 'section_' + Math.random().toString( 36 ).slice( 2, 8 ) } );
		}
	}, [ sectionId ] ); // eslint-disable-line react-hooks/exhaustive-deps
	const options = targetOptions( later, __( 'Continue to this section', 'kubo-forms' ) );
	const chosen = options.find( ( o ) => o.value === goTo ) || options[ 0 ];
	return (
		<div { ...useBlockProps( { className: 'kubo-forms-editor-section' } ) }>
			<InspectorControls>
				<PanelBody title={ __( 'Section', 'kubo-forms' ) }>
					<SelectControl
						label={ __( 'After the previous section', 'kubo-forms' ) }
						help={ __( 'Questions with jumps in the previous section decide first.', 'kubo-forms' ) }
						value={ chosen.value }
						options={ options }
						onChange={ ( value ) => setAttributes( { goTo: value } ) }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
					<TextControl
						label={ __( 'Title', 'kubo-forms' ) }
						value={ title }
						onChange={ ( value ) => setAttributes( { title: value } ) }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
					<TextareaControl
						label={ __( 'Description', 'kubo-forms' ) }
						value={ description }
						onChange={ ( value ) => setAttributes( { description: value } ) }
						__nextHasNoMarginBottom
					/>
				</PanelBody>
			</InspectorControls>
			{ /* Con estilos en línea: el lienzo del editor es un iframe y editor.css no llega dentro. */ }
			<p style={ { margin: '0 0 8px', fontSize: 12, color: '#50575e', borderTop: '2px dashed #c3c4c7', paddingTop: 8 } }>
				{ sprintf(
					/* translators: %s: where the previous section goes */
					__( 'After the previous section: %s', 'kubo-forms' ),
					chosen.label
				) }
			</p>
			<p className="kubo-forms-section-title" style={ { margin: 0, fontSize: '1.25em', fontWeight: 600 } }>
				{ title || __( 'Untitled section', 'kubo-forms' ) }
			</p>
			{ description && <p className="kubo-forms-section-description">{ description }</p> }
		</div>
	);
}

registerBlockType( metadata.name, { edit: Edit } );
