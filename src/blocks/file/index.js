/**
 * «Subir archivo»: un archivo que adjunta quien escribe (un CV, una foto, un documento).
 *
 * Los tipos se eligen por grupos de una lista cerrada y el servidor los comprueba por el contenido
 * (Kubo_Forms_Files): aquí solo se elige entre ellos. Los archivos se descargan desde el envío, en el admin.
 */
import { __, sprintf } from '@wordpress/i18n';
import { registerBlockType } from '@wordpress/blocks';
import { useBlockProps } from '@wordpress/block-editor';
import { CheckboxControl, SelectControl, BaseControl } from '@wordpress/components';
import { FieldSettings, Label, Help, useAutoName } from '../../shared/field';
import metadata from './block.json';

const GROUPS = [
	{ key: 'documents', label: __( 'Documents (PDF, Word, ODT, RTF, TXT)', 'kubo-forms' ), exts: 'PDF, DOC, DOCX, ODT, RTF, TXT' },
	{ key: 'images', label: __( 'Images (JPG, PNG, GIF, WebP)', 'kubo-forms' ), exts: 'JPG, JPEG, PNG, GIF, WEBP' },
	{ key: 'spreadsheets', label: __( 'Spreadsheets (Excel, ODS, CSV)', 'kubo-forms' ), exts: 'XLS, XLSX, ODS, CSV' },
];
const SIZES = [ 1, 2, 5, 10, 20 ];

function Edit( { attributes, setAttributes } ) {
	useAutoName( attributes, setAttributes );
	const types = attributes.fileTypes && attributes.fileTypes.length ? attributes.fileTypes : [ 'documents', 'images' ];
	const toggle = ( key, on ) => {
		const next = on ? [ ...new Set( [ ...types, key ] ) ] : types.filter( ( t ) => t !== key );
		// Siempre al menos un grupo: sin ninguno, el campo no admitiría nada.
		if ( next.length ) {
			setAttributes( { fileTypes: next } );
		}
	};
	const exts = GROUPS.filter( ( g ) => types.includes( g.key ) )
		.map( ( g ) => g.exts )
		.join( ', ' );

	return (
		<div { ...useBlockProps( { className: 'kubo-forms-field kubo-forms-field--file' } ) }>
			<FieldSettings attributes={ attributes } setAttributes={ setAttributes }>
				<BaseControl
					id="kubo-forms-file-types"
					label={ __( 'Allowed files', 'kubo-forms' ) }
					help={ __( 'Each file is checked by its content, not by its name. Web pages, scripts and SVG are never allowed.', 'kubo-forms' ) }
					__nextHasNoMarginBottom
				>
					{ GROUPS.map( ( group ) => (
						<CheckboxControl
							key={ group.key }
							label={ group.label }
							checked={ types.includes( group.key ) }
							onChange={ ( on ) => toggle( group.key, on ) }
							__nextHasNoMarginBottom
						/>
					) ) }
				</BaseControl>
				<SelectControl
					label={ __( 'Maximum size', 'kubo-forms' ) }
					help={ __( 'It cannot be more than what your server accepts.', 'kubo-forms' ) }
					value={ attributes.maxSize || 5 }
					options={ SIZES.map( ( mb ) => ( { value: mb, label: `${ mb } MB` } ) ) }
					onChange={ ( value ) => setAttributes( { maxSize: parseInt( value, 10 ) } ) }
					__nextHasNoMarginBottom
					__next40pxDefaultSize
				/>
			</FieldSettings>
			<Label attributes={ attributes } />
			<input type="file" disabled />
			<p className="kubo-forms-help kubo-forms-file-limits">
				{ sprintf(
					/* translators: 1: allowed file types, e.g. PDF, DOC, JPG; 2: maximum size, e.g. 5 MB */
					__( '%1$s · up to %2$s', 'kubo-forms' ),
					exts,
					`${ attributes.maxSize || 5 } MB`
				) }
			</p>
			<Help attributes={ attributes } />
		</div>
	);
}

registerBlockType( metadata.name, {
	edit: Edit,
	// Los dos que más se piden, ya hechos.
	variations: [
		{
			name: 'cv',
			icon: 'media-document',
			title: __( 'CV', 'kubo-forms' ),
			description: __( 'A CV in PDF or Word.', 'kubo-forms' ),
			attributes: { label: __( 'CV', 'kubo-forms' ), fieldName: 'cv', fileTypes: [ 'documents' ], maxSize: 5 },
			isActive: ( block ) => block.fieldName === 'cv',
			scope: [ 'inserter' ],
		},
		{
			name: 'photo',
			icon: 'format-image',
			title: __( 'Photo', 'kubo-forms' ),
			description: __( 'A photo, up to 10 MB.', 'kubo-forms' ),
			attributes: { label: __( 'Photo', 'kubo-forms' ), fieldName: 'photo', fileTypes: [ 'images' ], maxSize: 10 },
			isActive: ( block ) => block.fieldName === 'photo',
			scope: [ 'inserter' ],
		},
	],
} );
