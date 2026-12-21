/**
 * The properties of a page that is a row of a database: editable in the
 * editor and on a row that is a database too, shown in the reader.
 */
import { store as coreStore } from '@wordpress/core-data';
import { useDispatch, useSelect } from '@wordpress/data';
import { store as editorStore } from '@wordpress/editor';
import { __ } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';

import { config, POST_TYPE } from '../app/config';
import { RowProperties } from './row-properties';
import { valuesOf, VALUES_META, type Value } from './schema';
import { recordArgs, useDefinition } from './use-definition';

/**
 * The open page's properties, saved with the page. Each change sends every
 * value, so the ones not changed stay as they show.
 */
export function EditorRowFields() {
	const { parentId, meta } = useSelect( ( select ) => {
		const { getEditedPostAttribute } = select( editorStore );

		return {
			parentId: getEditedPostAttribute( 'parent' ) as number,
			meta: getEditedPostAttribute( 'meta' ) as object | undefined,
		};
	}, [] );
	const definition = useDefinition( parentId );
	const { editPost } = useDispatch( editorStore );

	if ( ! definition ) {
		return null;
	}

	const values = valuesOf( meta );

	return (
		<RowProperties
			definition={ definition }
			values={ values }
			onChange={ ( id, value ) =>
				editPost( {
					meta: { [ VALUES_META ]: { ...values, [ id ]: value } },
				} )
			}
		/>
	);
}

/**
 * The properties of a row that is a database itself, whose page isn't the
 * editor: each change saves on its own.
 *
 * @param props          Props.
 * @param props.pageId   The page.
 * @param props.parentId The page's parent.
 */
export function SavedRowFields( {
	pageId,
	parentId,
}: {
	pageId: number;
	parentId: number;
} ) {
	const definition = useDefinition( parentId );
	const meta = useSelect(
		( select ) =>
			definition
				? (
						select( coreStore ).getEntityRecord(
							...recordArgs( pageId )
						) as { meta?: object } | undefined
					 )?.meta
				: undefined,
		[ definition, pageId ]
	);
	const { saveEntityRecord } = useDispatch( coreStore );
	const { createErrorNotice } = useDispatch( noticesStore );

	if ( ! definition ) {
		return null;
	}

	const save = ( id: string, value: Value | null ) =>
		saveEntityRecord(
			'postType',
			POST_TYPE,
			{ id: pageId, meta: { [ VALUES_META ]: { [ id ]: value } } },
			{ throwOnError: true }
		).catch( ( error: { message?: string } ) =>
			createErrorNotice(
				error?.message ||
					__( 'The property could not be saved.', 'tinta' ),
				{ type: 'snackbar' }
			)
		);

	return (
		<RowProperties
			definition={ definition }
			values={ valuesOf( meta ) }
			onChange={ config.canCreate ? save : undefined }
		/>
	);
}

/**
 * A page's properties, read-only.
 *
 * @param props          Props.
 * @param props.parentId The page's parent.
 * @param props.meta     The page's meta.
 */
export function ReaderRowFields( {
	parentId,
	meta,
}: {
	parentId: number;
	meta?: object;
} ) {
	const definition = useDefinition( parentId );

	return definition ? (
		<RowProperties definition={ definition } values={ valuesOf( meta ) } />
	) : null;
}
