/**
 * Al crear un formulario, el selector de plantillas; y en el editor de un formulario, el panel de campos abierto
 * a la izquierda. Es la forma de trabajar de WPForms (campos a un lado, el formulario en medio, arrastrar), con
 * el editor de bloques de WordPress: el insertador solo ofrece los campos y unos pocos bloques de texto
 * (`allowed_blocks`), así que abierto hace de panel de campos.
 *
 * Las plantillas vienen del PHP (Kubo_Forms_Templates::for_editor()), las mismas que los patrones del
 * insertador: una sola lista.
 */
import { __ } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';
import { useSelect, useDispatch } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';
import { parse } from '@wordpress/blocks';
import { useViewportMatch } from '@wordpress/compose';
import { Modal } from '@wordpress/components';

function Card( { title, description, fields, onClick } ) {
	return (
		<li>
			<button type="button" className="kubo-forms-templates__card" onClick={ onClick }>
				<span className="kubo-forms-templates__preview" aria-hidden="true">
					{ fields.slice( 0, 5 ).map( ( field, i ) => (
						<span key={ i } className="kubo-forms-templates__field">
							<span className="kubo-forms-templates__label">{ field }</span>
							<span className="kubo-forms-templates__input" />
						</span>
					) ) }
					{ fields.length > 0 && <span className="kubo-forms-templates__button" /> }
				</span>
				<strong className="kubo-forms-templates__title">{ title }</strong>
				<span className="kubo-forms-templates__description">{ description }</span>
			</button>
		</li>
	);
}

function TemplateChooser() {
	const { postType, isNew, title, meta } = useSelect(
		( select ) => ( {
			postType: select( 'core/editor' ).getCurrentPostType(),
			isNew: select( 'core/editor' ).isEditedPostNew(),
			title: select( 'core/editor' ).getEditedPostAttribute( 'title' ),
			meta: select( 'core/editor' ).getEditedPostAttribute( 'meta' ),
		} ),
		[]
	);
	const [ open, setOpen ] = useState( true );
	const editor = useDispatch( 'core/editor' );
	const wide = useViewportMatch( 'large' );
	const templates = ( window.kuboFormsEditor || {} ).templates || [];
	const choosing = postType === 'kubo_form' && isNew && open && templates.length > 0;

	// El panel de campos, abierto al entrar (en pantallas anchas: en una estrecha taparía el formulario).
	useEffect( () => {
		if ( postType === 'kubo_form' && wide && ! choosing && editor.setIsInserterOpened ) {
			editor.setIsInserterOpened( true );
		}
	}, [ postType, choosing ] ); // eslint-disable-line react-hooks/exhaustive-deps

	if ( ! choosing ) {
		return null;
	}

	const choose = ( template ) => {
		editor.resetEditorBlocks( template ? parse( template.content ) : [] );
		if ( template && ! title ) {
			editor.editPost( { title: template.title } );
		}
		// Los ajustes que trae la plantilla (0.10.0: el cuestionario encendido, la copia y el mensaje de cerrado), ya
		// limpios por Kubo_Forms_Schema::options(). Los demás ajustes del formulario no se tocan.
		if ( template && template.options ) {
			const settings = ( meta && meta.kubo_forms_settings ) || {};
			editor.editPost( {
				meta: { ...meta, kubo_forms_settings: { ...settings, options: template.options } },
			} );
		}
		setOpen( false );
	};

	return (
		<Modal
			title={ __( 'Start from a template', 'kubo-forms' ) }
			onRequestClose={ () => setOpen( false ) }
			size="large"
			className="kubo-forms-templates"
		>
			<p className="kubo-forms-templates__intro">
				{ __( 'Pick a starting point. Afterwards, drag fields in from the left panel, reorder them and change any text.', 'kubo-forms' ) }
			</p>
			<ul className="kubo-forms-templates__grid">
				{ templates.map( ( template ) => (
					<Card key={ template.name } { ...template } onClick={ () => choose( template ) } />
				) ) }
				<Card
					title={ __( 'Blank form', 'kubo-forms' ) }
					description={ __( 'No fields: add your own from the left panel.', 'kubo-forms' ) }
					fields={ [] }
					onClick={ () => choose( null ) }
				/>
			</ul>
		</Modal>
	);
}

registerPlugin( 'kubo-forms-templates', { render: TemplateChooser } );
