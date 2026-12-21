/**
 * A database's properties, from its record in core-data: the record the
 * database page itself loads, so a change saved there shows on its rows.
 */
import { store as coreStore } from '@wordpress/core-data';
import { useSelect } from '@wordpress/data';

import { config, POST_TYPE } from '../app/config';
import { store as workspaceStore } from '../app/store';
import { definitionOf, type Definition } from './schema';

/**
 * The arguments that load a database's record: the editable one for people
 * who edit pages, the readable one for the rest.
 *
 * @param pageId Database page ID.
 */
export function recordArgs(
	pageId: number
): [ string, string, number, { context: 'view' }? ] {
	return config.canCreate
		? [ 'postType', POST_TYPE, pageId ]
		: [ 'postType', POST_TYPE, pageId, { context: 'view' } ];
}

/**
 * A database's own text, from before it was one, as the server renders it.
 *
 * @param pageId Database page ID.
 */
export function useContent( pageId: number ): string {
	return useSelect(
		( select ) => {
			const record = select( coreStore ).getEntityRecord(
				...recordArgs( pageId )
			) as { content?: { rendered: string } } | undefined;

			return record?.content?.rendered.trim() ?? '';
		},
		[ pageId ]
	);
}

/**
 * The properties of a page the tree knows as a database; null otherwise, or
 * until they load.
 *
 * @param pageId Page ID, or 0.
 */
export function useDefinition( pageId: number ): Definition | null {
	return useSelect(
		( select ) => {
			if (
				! pageId ||
				! select( workspaceStore ).getPage( pageId )?.database
			) {
				return null;
			}

			const record = select( coreStore ).getEntityRecord(
				...recordArgs( pageId )
			) as { meta?: object } | undefined;

			return definitionOf( record?.meta );
		},
		[ pageId ]
	);
}
