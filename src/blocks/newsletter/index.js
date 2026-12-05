import { __, sprintf } from '@wordpress/i18n';
import { registerBlockType } from '@wordpress/blocks';
import { useBlockProps, RichText, InspectorControls } from '@wordpress/block-editor';
import { PanelBody, TextControl, SelectControl, Notice, ExternalLink } from '@wordpress/components';
import metadata from './block.json';

/**
 * La casilla de newsletter: aparte de la aceptación, nunca marcada y nunca obligatoria (el servidor lo impone
 * aunque se toque el bloque). Lo que dice se guarda como prueba con el envío y, con Kubo Mail conectado, es el
 * texto que Kubo Mail guarda como consentimiento. Pasarle las altas a Kubo Mail lo enciende el dueño en Ajustes de Kubo
 * Forms (`enabled`, 0.10.2): conectado y sin encender, el panel lo dice.
 *
 * Con Kubo Mail 1.2.4 o posterior, el panel deja elegir la lista de este formulario (`kuboMailList`, su id; vacío es
 * la de Ajustes de Kubo Mail). El servidor la lee del formulario guardado, no de lo que mande el navegador, y si ya no
 * está en la clave usa la de Ajustes: aquí solo se avisa.
 */
const data = window.kuboFormsNewsletter || {};
const lists = Array.isArray( data.lists ) ? data.lists : [];

function SettingsLink() {
	return data.settingsUrl ? (
		<ExternalLink href={ data.settingsUrl }>{ __( 'Kubo Mail settings', 'kubo-forms' ) }</ExternalLink>
	) : null;
}

function KuboMailPanel( { attributes, setAttributes } ) {
	if ( ! data.connected ) {
		return (
			<p>
				{ __( 'The answer is saved with each submission and shown in the CSV. With the Kubo Mail plugin connected, whoever ticks it joins your list.', 'kubo-forms' ) }
			</p>
		);
	}
	if ( ! data.enabled ) {
		// Conectado, pero el dueño no ha encendido el paso de las altas en Ajustes de Kubo Forms (0.10.2).
		return (
			<Notice status="warning" isDismissible={ false } className="kubo-forms-newsletter-notice">
				{ __( 'Sending sign-ups to Kubo Mail is off in Kubo Forms settings: until you turn it on, the answer is only saved with the submission.', 'kubo-forms' ) }{ ' ' }
				{ data.formsSettingsUrl ? (
					<ExternalLink href={ data.formsSettingsUrl }>{ __( 'Kubo Forms settings', 'kubo-forms' ) }</ExternalLink>
				) : null }
			</Notice>
		);
	}
	if ( ! data.hasList ) {
		return (
			<Notice status="warning" isDismissible={ false } className="kubo-forms-newsletter-notice">
				{ __( 'Create a list in Kubo Mail: until then, the answer is only saved with the submission.', 'kubo-forms' ) }{ ' ' }
				<SettingsLink />
			</Notice>
		);
	}
	const chosen = attributes.kuboMailList || '';
	const found = chosen ? lists.find( ( list ) => list.id.toLowerCase() === chosen.toLowerCase() ) : null;
	const missing = lists.length > 0 && chosen !== '' && ! found;
	const name = found ? found.nombre : data.list;
	const options = [
		{
			label: data.list
				? sprintf(
					/* translators: %s: Kubo Mail list name */
					__( 'The one in Kubo Mail settings (%s)', 'kubo-forms' ),
					data.list
				)
				: __( 'The one in Kubo Mail settings', 'kubo-forms' ),
			value: '',
		},
		...lists.map( ( list ) => ( { label: list.nombre || list.id, value: list.id } ) ),
	];
	if ( missing ) {
		options.push( { label: __( 'A list that is no longer in Kubo Mail', 'kubo-forms' ), value: chosen, disabled: true } );
	}
	return (
		<>
			{ missing ? (
				<Notice status="warning" isDismissible={ false } className="kubo-forms-newsletter-notice">
					{ __( 'The list chosen for this checkbox is no longer in Kubo Mail: until you choose another, whoever ticks it joins the list in Kubo Mail settings.', 'kubo-forms' ) }
				</Notice>
			) : (
				<Notice status="success" isDismissible={ false } className="kubo-forms-newsletter-notice">
					{ name
						? sprintf(
							/* translators: %s: Kubo Mail list name */
							__( 'Whoever ticks it joins your Kubo Mail list “%s”, after confirming their email.', 'kubo-forms' ),
							name
						)
						: __( 'Whoever ticks it joins your Kubo Mail list, after confirming their email.', 'kubo-forms' ) }
				</Notice>
			) }
			{ lists.length > 0 && (
				<SelectControl
					label={ __( 'Kubo Mail list', 'kubo-forms' ) }
					value={ found ? found.id : chosen }
					options={ options }
					onChange={ ( kuboMailList ) => setAttributes( { kuboMailList } ) }
					help={ <SettingsLink /> }
					__nextHasNoMarginBottom
					__next40pxDefaultSize
				/>
			) }
		</>
	);
}

function Edit( { attributes, setAttributes } ) {
	return (
		<div { ...useBlockProps( { className: 'kubo-forms-field kubo-forms-field--newsletter' } ) }>
			<InspectorControls>
				<PanelBody title={ __( 'Newsletter', 'kubo-forms' ) }>
					<KuboMailPanel attributes={ attributes } setAttributes={ setAttributes } />
					<TextControl
						label={ __( 'Help text', 'kubo-forms' ) }
						value={ attributes.help }
						onChange={ ( help ) => setAttributes( { help } ) }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
				</PanelBody>
			</InspectorControls>
			<input type="checkbox" disabled />
			<RichText
				tagName="span"
				value={ attributes.label }
				onChange={ ( label ) => setAttributes( { label } ) }
				allowedFormats={ [ 'core/link', 'core/bold', 'core/italic' ] }
				placeholder={ data.defaultLabel }
			/>
			{ attributes.help && <p className="kubo-forms-help">{ attributes.help }</p> }
		</div>
	);
}

registerBlockType( metadata.name, {
	edit: Edit,
	variations: [
		{
			name: 'default',
			title: __( 'Newsletter checkbox', 'kubo-forms' ),
			attributes: { label: data.defaultLabel || '', fieldName: 'newsletter' },
			isDefault: true,
			scope: [ 'inserter' ],
		},
	],
} );
