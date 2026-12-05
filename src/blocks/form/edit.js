import { __ } from '@wordpress/i18n';
import { useBlockProps, InspectorControls } from '@wordpress/block-editor';
import { PanelBody, SelectControl, Placeholder, Spinner } from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { store as coreStore } from '@wordpress/core-data';
import ServerSideRender from '@wordpress/server-side-render';

export default function Edit( { attributes, setAttributes } ) {
	const { formId } = attributes;
	const forms = useSelect(
		( select ) =>
			select( coreStore ).getEntityRecords( 'postType', 'kubo_form', {
				per_page: 100,
				status: 'publish',
				_fields: 'id,title',
			} ),
		[]
	);

	const options = [
		{ value: 0, label: __( 'Choose a form…', 'kubo-forms' ) },
		...( forms || [] ).map( ( form ) => ( {
			value: form.id,
			label: form.title?.rendered || __( '(no title)', 'kubo-forms' ),
		} ) ),
	];
	const picker = (
		<SelectControl
			label={ __( 'Form', 'kubo-forms' ) }
			value={ formId }
			options={ options }
			onChange={ ( value ) => setAttributes( { formId: parseInt( value, 10 ) || 0 } ) }
			__nextHasNoMarginBottom
			__next40pxDefaultSize
		/>
	);

	return (
		<div { ...useBlockProps() }>
			<InspectorControls>
				<PanelBody title={ __( 'Form', 'kubo-forms' ) }>{ picker }</PanelBody>
			</InspectorControls>
			{ ! forms && <Spinner /> }
			{ forms && ! formId && (
				<Placeholder icon="feedback" label={ __( 'Kubo Form', 'kubo-forms' ) }>
					{ forms.length ? picker : __( 'Create a form in Kubo Forms first.', 'kubo-forms' ) }
				</Placeholder>
			) }
			{ !! formId && <ServerSideRender block="kubo-forms/form" attributes={ attributes } /> }
		</div>
	);
}
