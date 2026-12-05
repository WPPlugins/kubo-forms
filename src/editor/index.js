/**
 * Los paneles de un formulario en la barra lateral del editor:
 *   - «Ajustes del formulario»: a quién avisar, el texto del botón y cuánto se guardan los envíos;
 *   - «Correos»: el asunto y el texto del aviso y de la autorrespuesta, con las etiquetas de sus campos;
 *   - «Tras enviar»: un mensaje, una página del sitio o una URL;
 *   - «Respuestas» (0.4.0): orden aleatorio, prellenado por enlace, cerrar el formulario y la copia para quien la pida.
 *     Van en `options`, con la misma forma que en la nube (Kubo_Forms_Schema::options()).
 *   - «Cuestionario» (0.5.0): si lo es y qué ve quien contesta de su nota (`options.quiz`).
 * Todo se guarda en el meta `kubo_forms_settings` del formulario (Kubo_Forms_Settings::form() lo lee con sus
 * valores por defecto y lo limpia).
 */
import { __, sprintf } from '@wordpress/i18n';
import { registerPlugin } from '@wordpress/plugins';
import './templates';
import { PluginDocumentSettingPanel as EditorDocumentSettingPanel } from '@wordpress/editor';
import { useSelect, useDispatch } from '@wordpress/data';
import { useEffect, useMemo } from '@wordpress/element';
import { useEntityProp } from '@wordpress/core-data';
import {
	TextControl,
	TextareaControl,
	SelectControl,
	ToggleControl,
	Notice,
	ExternalLink,
	__experimentalVStack as VStack,
} from '@wordpress/components';

/**
 * El panel de ajustes del documento. Está en `wp.editor` desde WordPress 6.6; en la 6.5 (el mínimo del plugin) solo en
 * `wp.editPost`, que la pantalla de edición de entradas ya carga. Se busca al pintar, no al cargar el script.
 *
 * @param {Object} props Lo que recibe el panel.
 * @return {Element|null} El panel.
 */
function PluginDocumentSettingPanel( props ) {
	const Panel = EditorDocumentSettingPanel || window.wp?.editPost?.PluginDocumentSettingPanel;
	return Panel ? <Panel { ...props } /> : null;
}

const RETENTION = [
	{ value: 90, label: __( '3 months', 'kubo-forms' ) },
	{ value: 180, label: __( '6 months', 'kubo-forms' ) },
	{ value: 365, label: __( '12 months', 'kubo-forms' ) },
	{ value: 730, label: __( '24 months', 'kubo-forms' ) },
	{ value: 0, label: __( 'Never delete', 'kubo-forms' ) },
];

const PANEL = 'kubo-forms-settings/kubo-forms-settings';

/**
 * Los ajustes del formulario y cómo cambiarlos.
 *
 * @return {Array} [ ajustes, set( clave, valor ) ]
 */
function useSettings() {
	const [ meta, setMeta ] = useEntityProp( 'postType', 'kubo_form', 'meta' );
	const settings = ( meta && meta.kubo_forms_settings ) || {};
	const set = ( key, value ) =>
		setMeta( {
			...meta,
			kubo_forms_settings: { ...settings, [ key ]: value },
		} );
	return [ settings, set ];
}

/**
 * Los campos del formulario que se está editando: nombre y si es de email.
 *
 * El selector solo devuelve `getBlocks()`, que es la misma lista mientras no cambien los bloques, y la lista de campos se
 * saca fuera con `useMemo`. Montada dentro del selector era un array nuevo en cada llamada: con SCRIPT_DEBUG, el aviso
 * «useSelect returns different values when called with the same state», y en todo caso un render de los paneles por
 * cada cambio del editor, fuera o no de los bloques.
 *
 * @return {Array<{name: string, email: boolean}>} Campos.
 */
function useFields() {
	const blocks = useSelect(
		( select ) => select( 'core/block-editor' ).getBlocks(),
		[]
	);
	return useMemo( () => {
		const out = [];
		const walk = ( list ) =>
			list.forEach( ( block ) => {
				const attrs = block.attributes || {};
				if ( block.name.startsWith( 'kubo-forms/' ) && attrs.fieldName ) {
					out.push( {
						name: attrs.fieldName,
						email: block.name === 'kubo-forms/input' && attrs.type === 'email',
					} );
				}
				walk( block.innerBlocks || [] );
			} );
		walk( blocks );
		return out;
	}, [ blocks ] );
}

function Panel() {
	const { postType, postId } = useSelect(
		( select ) => ( {
			postType: select( 'core/editor' ).getCurrentPostType(),
			postId: select( 'core/editor' ).getCurrentPostId(),
		} ),
		[]
	);
	const [ settings, set ] = useSettings();
	// Abierto al entrar: son los ajustes principales del formulario y, cerrado, nadie lo encuentra.
	const opened = useSelect( ( select ) => select( 'core/editor' ).isEditorPanelOpened( PANEL ), [] );
	const { toggleEditorPanelOpened } = useDispatch( 'core/editor' );
	useEffect( () => {
		if ( postType === 'kubo_form' && ! opened ) {
			toggleEditorPanelOpened( PANEL );
		}
	}, [ postType ] ); // eslint-disable-line react-hooks/exhaustive-deps
	if ( postType !== 'kubo_form' ) {
		return null;
	}
	const defaults = window.kuboFormsEditor || {};

	return (
		<PluginDocumentSettingPanel
			name="kubo-forms-settings"
			title={ __( 'Form settings', 'kubo-forms' ) }
		>
			<VStack spacing={ 4 }>
				<TextControl
					label={ __( 'Send notifications to', 'kubo-forms' ) }
					help={ sprintf(
						/* translators: %s: the default notification address */
						__(
							'One or more addresses, separated by commas. Empty: %s.',
							'kubo-forms'
						),
						defaults.notifyTo || ''
					) }
					type="text"
					value={ settings.notify_to || '' }
					onChange={ ( value ) => set( 'notify_to', value ) }
					__nextHasNoMarginBottom
					__next40pxDefaultSize
				/>
				<TextControl
					label={ __( 'Button text', 'kubo-forms' ) }
					placeholder={ defaults.submitLabel }
					value={ settings.submit_label || '' }
					onChange={ ( value ) => set( 'submit_label', value ) }
					__nextHasNoMarginBottom
					__next40pxDefaultSize
				/>
				<SelectControl
					label={ __( 'Delete submissions after', 'kubo-forms' ) }
					help={ __(
						'Personal data should not be kept longer than needed. Spam is deleted after 14 days.',
						'kubo-forms'
					) }
					value={ settings.retention_days ?? 365 }
					options={ RETENTION }
					onChange={ ( value ) =>
						set( 'retention_days', parseInt( value, 10 ) )
					}
					__nextHasNoMarginBottom
					__next40pxDefaultSize
				/>
				{ defaults.crmConnected && (
					<ToggleControl
						label={ __( 'Send submissions to Kubo CRM', 'kubo-forms' ) }
						help={ __( 'Each valid submission becomes a lead. Spam, files and the newsletter checkbox are not sent.', 'kubo-forms' ) }
						checked={ ! settings.crm_skip }
						onChange={ ( value ) => set( 'crm_skip', ! value ) }
						__nextHasNoMarginBottom
					/>
				) }
				{ defaults.crmOff && (
					<p className="kubo-forms-editor-note">
						{ __(
							'Kubo CRM is connected, but sending submissions to it is off in Kubo Forms settings.',
							'kubo-forms'
						) }
					</p>
				) }
				{ !! postId && (
					<p className="kubo-forms-editor-embed">
						{ __(
							'Insert it with the “Kubo Form” block or this shortcode:',
							'kubo-forms'
						) }{ ' ' }
						<code>{ `[kubo_form id="${ postId }"]` }</code>
					</p>
				) }
				{ defaults.settingsUrl && (
					<ExternalLink href={ defaults.settingsUrl }>
						{ __( 'Kubo Forms settings', 'kubo-forms' ) }
					</ExternalLink>
				) }
			</VStack>
		</PluginDocumentSettingPanel>
	);
}

function EmailsPanel() {
	const postType = useSelect( ( select ) => select( 'core/editor' ).getCurrentPostType(), [] );
	const [ settings, set ] = useSettings();
	const fields = useFields();
	if ( postType !== 'kubo_form' ) {
		return null;
	}
	const defaults = window.kuboFormsEditor || {};
	const tags = [
		...fields.map( ( field ) => `{${ field.name }}` ),
		'{all_fields}',
		'{form_title}',
		'{site_name}',
		'{site_url}',
		'{page_url}',
		'{date}',
		'{entry_id}',
		'{entry_url}',
	];
	const hasEmail = fields.some( ( field ) => field.email );

	return (
		<PluginDocumentSettingPanel
			name="kubo-forms-emails"
			title={ __( 'Emails', 'kubo-forms' ) }
		>
			<VStack spacing={ 4 }>
				<p className="kubo-forms-editor-tags">
					{ __(
						'You can use these tags in the subject and the text. Each one is replaced by what was sent:',
						'kubo-forms'
					) }{ ' ' }
					{ tags.map( ( tag ) => (
						<code key={ tag }>{ tag }</code>
					) ) }
				</p>
				<TextControl
					label={ __( 'Notification subject', 'kubo-forms' ) }
					placeholder={ defaults.notifySubject }
					value={ settings.notify_subject || '' }
					onChange={ ( value ) => set( 'notify_subject', value ) }
					__nextHasNoMarginBottom
					__next40pxDefaultSize
				/>
				<TextareaControl
					label={ __( 'Notification text', 'kubo-forms' ) }
					help={ __( 'Empty: every field of the submission.', 'kubo-forms' ) }
					placeholder={ defaults.notifyBody }
					value={ settings.notify_body || '' }
					onChange={ ( value ) => set( 'notify_body', value ) }
					rows={ 5 }
					__nextHasNoMarginBottom
				/>
				<ToggleControl
					label={ __( 'Send an automatic reply', 'kubo-forms' ) }
					help={ __(
						'To the address written in the form’s email field, once the submission is saved. Not to spam.',
						'kubo-forms'
					) }
					checked={ !! settings.reply_enabled }
					onChange={ ( value ) => set( 'reply_enabled', value ) }
					__nextHasNoMarginBottom
				/>
				{ !! settings.reply_enabled && ! hasEmail && (
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'This form has no email field, so the reply has nowhere to go. Add the “Email” field.',
							'kubo-forms'
						) }
					</Notice>
				) }
				{ !! settings.reply_enabled && (
					<>
						<TextControl
							label={ __( 'Reply subject', 'kubo-forms' ) }
							placeholder={ defaults.replySubject }
							value={ settings.reply_subject || '' }
							onChange={ ( value ) => set( 'reply_subject', value ) }
							__nextHasNoMarginBottom
							__next40pxDefaultSize
						/>
						<TextareaControl
							label={ __( 'Reply text', 'kubo-forms' ) }
							help={ __(
								'Anyone can type someone else’s address in a form. {all_fields} would send what they wrote to that person, in your name: use it only if you need it.',
								'kubo-forms'
							) }
							placeholder={ defaults.replyBody }
							value={ settings.reply_body || '' }
							onChange={ ( value ) => set( 'reply_body', value ) }
							rows={ 6 }
							__nextHasNoMarginBottom
						/>
					</>
				) }
			</VStack>
		</PluginDocumentSettingPanel>
	);
}

function ConfirmationPanel() {
	const postType = useSelect( ( select ) => select( 'core/editor' ).getCurrentPostType(), [] );
	const [ settings, set ] = useSettings();
	const pages = useSelect(
		( select ) =>
			select( 'core' ).getEntityRecords( 'postType', 'page', {
				per_page: 100,
				status: 'publish',
				orderby: 'title',
				order: 'asc',
				_fields: 'id,title',
			} ),
		[]
	);
	if ( postType !== 'kubo_form' ) {
		return null;
	}
	const defaults = window.kuboFormsEditor || {};
	const type = settings.confirmation || 'message';
	const url = settings.confirmation_url || '';
	let host = '';
	try {
		host = url ? new URL( url ).host : '';
	} catch ( e ) {
		host = '';
	}
	const invalid = url !== '' && ( host === '' || ! /^https?:\/\//i.test( url ) );
	const outside = ! invalid && host !== '' && host !== defaults.siteHost;

	return (
		<PluginDocumentSettingPanel
			name="kubo-forms-confirmation"
			title={ __( 'After sending', 'kubo-forms' ) }
		>
			<VStack spacing={ 4 }>
				<SelectControl
					label={ __( 'Whoever sends the form', 'kubo-forms' ) }
					value={ type }
					options={ [
						{ value: 'message', label: __( 'Sees a message', 'kubo-forms' ) },
						{ value: 'page', label: __( 'Goes to a page of your site', 'kubo-forms' ) },
						{ value: 'url', label: __( 'Goes to an address', 'kubo-forms' ) },
					] }
					onChange={ ( value ) => set( 'confirmation', value ) }
					__nextHasNoMarginBottom
					__next40pxDefaultSize
				/>
				{ type === 'message' && (
					<TextareaControl
						label={ __( 'Message after sending', 'kubo-forms' ) }
						placeholder={ defaults.successMessage }
						value={ settings.success_message || '' }
						onChange={ ( value ) => set( 'success_message', value ) }
						__nextHasNoMarginBottom
					/>
				) }
				{ type === 'page' && (
					<SelectControl
						label={ __( 'Page', 'kubo-forms' ) }
						help={ __(
							'A thank-you page is where an ad or analytics tool counts the conversion. If the page stops being published, the form shows the message instead.',
							'kubo-forms'
						) }
						value={ settings.confirmation_page || 0 }
						options={ [
							{ value: 0, label: __( '— Choose a page —', 'kubo-forms' ) },
							...( pages || [] ).map( ( page ) => ( {
								value: page.id,
								label: page.title.rendered || `#${ page.id }`,
							} ) ),
						] }
						onChange={ ( value ) => set( 'confirmation_page', parseInt( value, 10 ) ) }
						__nextHasNoMarginBottom
						__next40pxDefaultSize
					/>
				) }
				{ type === 'url' && (
					<>
						<TextControl
							label={ __( 'Address', 'kubo-forms' ) }
							type="url"
							placeholder="https://"
							value={ url }
							onChange={ ( value ) => set( 'confirmation_url', value ) }
							__nextHasNoMarginBottom
							__next40pxDefaultSize
						/>
						{ invalid && (
							<Notice status="error" isDismissible={ false }>
								{ __(
									'This is not a web address (it must start with https:// or http://). Until it is, the form shows the message.',
									'kubo-forms'
								) }
							</Notice>
						) }
						{ outside && (
							<Notice status="warning" isDismissible={ false }>
								{ sprintf(
									/* translators: %s: a website host, e.g. example.com */
									__(
										'This address is on another site (%s). Check it: everyone who sends the form will go there.',
										'kubo-forms'
									),
									host
								) }
							</Notice>
						) }
					</>
				) }
			</VStack>
		</PluginDocumentSettingPanel>
	);
}

/**
 * Una fecha en UTC (`AAAA-MM-DDTHH:MM:00Z`) para un `datetime-local`, en la hora del ordenador, y al revés.
 *
 * @param {string} utc Fecha guardada.
 * @return {string} Para el campo.
 */
function localInput( utc ) {
	if ( ! utc ) {
		return '';
	}
	const d = new Date( utc );
	const pad = ( n ) => String( n ).padStart( 2, '0' );
	return `${ d.getFullYear() }-${ pad( d.getMonth() + 1 ) }-${ pad( d.getDate() ) }T${ pad( d.getHours() ) }:${ pad( d.getMinutes() ) }`;
}

function ResponsesPanel() {
	const postType = useSelect( ( select ) => select( 'core/editor' ).getCurrentPostType(), [] );
	const [ settings, set ] = useSettings();
	const fields = useFields();
	if ( postType !== 'kubo_form' ) {
		return null;
	}
	const options = settings.options || {};
	const setOption = ( key, value ) => set( 'options', { ...options, [ key ]: value } );
	const hasEmail = fields.some( ( field ) => field.email );
	const example = fields.find( ( field ) => ! field.email );

	return (
		<PluginDocumentSettingPanel name="kubo-forms-responses" title={ __( 'Responses', 'kubo-forms' ) }>
			<VStack spacing={ 4 }>
				<ToggleControl
					label={ __( 'Shuffle the questions', 'kubo-forms' ) }
					help={ __( 'Within each section. Questions with conditional logic, and the privacy and newsletter checkboxes, stay where they are.', 'kubo-forms' ) }
					checked={ !! options.shuffle_questions }
					onChange={ ( value ) => setOption( 'shuffle_questions', value ) }
					__nextHasNoMarginBottom
				/>
				<ToggleControl
					label={ __( 'Shuffle the options', 'kubo-forms' ) }
					checked={ !! options.shuffle_options }
					onChange={ ( value ) => setOption( 'shuffle_options', value ) }
					__nextHasNoMarginBottom
				/>
				<ToggleControl
					label={ __( 'Pre-fill from the link', 'kubo-forms' ) }
					help={ sprintf(
						/* translators: %s: an example address ending, e.g. ?kf_name=Ana */
						__( 'Add the field name and the answer to the page address, e.g. %s. Not for files or checkboxes.', 'kubo-forms' ),
						`?kf_${ example ? example.name : 'name' }=…`
					) }
					checked={ !! options.prefill }
					onChange={ ( value ) => setOption( 'prefill', value ) }
					__nextHasNoMarginBottom
				/>
				<ToggleControl
					label={ __( 'Send respondents a copy of their answers', 'kubo-forms' ) }
					help={ __( 'Only to whoever ticks the box, to the email they wrote, through WordPress and at most three an hour per address.', 'kubo-forms' ) }
					checked={ !! options.copy }
					onChange={ ( value ) => setOption( 'copy', value ) }
					__nextHasNoMarginBottom
				/>
				{ options.copy && ! hasEmail && (
					<Notice status="warning" isDismissible={ false }>
						{ __( 'Add an email field: without one there is nowhere to send the copy, and the box does not show.', 'kubo-forms' ) }
					</Notice>
				) }
				<ToggleControl
					label={ __( 'Closed: not accepting responses', 'kubo-forms' ) }
					checked={ !! options.closed }
					onChange={ ( value ) => setOption( 'closed', value ) }
					__nextHasNoMarginBottom
				/>
				<TextControl
					type="datetime-local"
					label={ __( 'Close it on', 'kubo-forms' ) }
					help={ __( 'In your computer’s time. Empty: it stays open.', 'kubo-forms' ) }
					value={ localInput( options.close_at ) }
					onChange={ ( value ) => setOption( 'close_at', value ? new Date( value ).toISOString() : '' ) }
					__nextHasNoMarginBottom
					__next40pxDefaultSize
				/>
				<TextareaControl
					label={ __( 'Message when it is closed', 'kubo-forms' ) }
					placeholder={ __( 'This form is closed and is not accepting responses.', 'kubo-forms' ) }
					value={ options.closed_message || '' }
					onChange={ ( value ) => setOption( 'closed_message', value ) }
					__nextHasNoMarginBottom
				/>
			</VStack>
		</PluginDocumentSettingPanel>
	);
}

/**
 * «Cuestionario» (0.5.0): encenderlo, cuándo ve la nota quien contesta y qué ve. Las respuestas correctas y los puntos
 * van en cada pregunta (su panel «Cuestionario»). En `options.quiz`, como en la nube (Kubo_Forms_Schema::quiz_options()).
 */
function QuizPanel() {
	const postType = useSelect( ( select ) => select( 'core/editor' ).getCurrentPostType(), [] );
	const [ settings, set ] = useSettings();
	const fields = useFields();
	if ( postType !== 'kubo_form' ) {
		return null;
	}
	const options = settings.options || {};
	const quiz = options.quiz || {};
	const show = ( key ) => quiz[ key ] === undefined || quiz[ key ] === null || !! quiz[ key ];
	const setQuiz = ( key, value ) => set( 'options', { ...options, quiz: { ...quiz, [ key ]: value } } );
	const hasEmail = fields.some( ( field ) => field.email );

	return (
		<PluginDocumentSettingPanel name="kubo-forms-quiz" title={ __( 'Quiz', 'kubo-forms' ) }>
			<VStack spacing={ 4 }>
				<ToggleControl
					label={ __( 'Make this a quiz', 'kubo-forms' ) }
					help={ __( 'Set the correct answer and the points in each question. The server grades each response: the answers never appear in the page.', 'kubo-forms' ) }
					checked={ !! quiz.enabled }
					onChange={ ( value ) => setQuiz( 'enabled', value ) }
					__nextHasNoMarginBottom
				/>
				{ quiz.enabled && (
					<>
						<SelectControl
							label={ __( 'Release the grade', 'kubo-forms' ) }
							value={ quiz.release === 'manual' ? 'manual' : 'immediate' }
							options={ [
								{ value: 'immediate', label: __( 'Right after submitting', 'kubo-forms' ) },
								{ value: 'manual', label: __( 'Later, by email, when you send it', 'kubo-forms' ) },
							] }
							onChange={ ( value ) => setQuiz( 'release', value ) }
							__nextHasNoMarginBottom
							__next40pxDefaultSize
						/>
						{ quiz.release === 'manual' && ! hasEmail && (
							<Notice status="warning" isDismissible={ false }>
								{ __( 'Add an email field: the grade is sent to the address the respondent writes.', 'kubo-forms' ) }
							</Notice>
						) }
						{ quiz.release === 'manual' && hasEmail && (
							<p className="components-base-control__help">
								{ __( 'Send it from Submissions: select the responses and choose “Send grades by email”.', 'kubo-forms' ) }
							</p>
						) }
						<ToggleControl
							label={ __( 'Respondents see the questions they missed', 'kubo-forms' ) }
							checked={ show( 'show_missed' ) }
							onChange={ ( value ) => setQuiz( 'show_missed', value ) }
							__nextHasNoMarginBottom
						/>
						<ToggleControl
							label={ __( 'Respondents see the correct answers', 'kubo-forms' ) }
							checked={ show( 'show_missed' ) && show( 'show_correct' ) }
							disabled={ ! show( 'show_missed' ) }
							onChange={ ( value ) => setQuiz( 'show_correct', value ) }
							__nextHasNoMarginBottom
						/>
						<ToggleControl
							label={ __( 'Respondents see the points of each question', 'kubo-forms' ) }
							checked={ show( 'show_points' ) }
							onChange={ ( value ) => setQuiz( 'show_points', value ) }
							__nextHasNoMarginBottom
						/>
					</>
				) }
			</VStack>
		</PluginDocumentSettingPanel>
	);
}

registerPlugin( 'kubo-forms-settings', { render: Panel } );
registerPlugin( 'kubo-forms-emails', { render: EmailsPanel } );
registerPlugin( 'kubo-forms-confirmation', { render: ConfirmationPanel } );
registerPlugin( 'kubo-forms-responses', { render: ResponsesPanel } );
registerPlugin( 'kubo-forms-quiz', { render: QuizPanel } );
