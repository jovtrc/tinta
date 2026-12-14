/**
 * Picks up changes made outside this editor, so the next save doesn't undo
 * them: someone else's, while you were on another page, or an AI client's,
 * signed in as you, on the page you have open.
 */
import { store as coreStore } from '@wordpress/core-data';
import { useRegistry } from '@wordpress/data';
import type { DataRegistry } from '@wordpress/data';
import { useEffect } from '@wordpress/element';
import { addAction, removeAction } from '@wordpress/hooks';

import { POST_TYPE } from '../app/config';
import type { PageRecord } from './use-page-record';

const NAMESPACE = 'tinta/outside-changes';

/**
 * Loads the page again when the server has a newer version and nothing here
 * waits to be saved.
 *
 * @param registry Data registry.
 * @param pageId   Page ID.
 * @param modified When the server's version last changed (GMT).
 */
export async function loadOutsideChanges(
	registry: DataRegistry,
	pageId: number,
	modified = ''
) {
	const key: [ string, string, number ] = [ 'postType', POST_TYPE, pageId ];
	const { getEntityRecord, getEntityRecordNonTransientEdits } =
		registry.select( coreStore );
	const { clearEntityRecordEdits, invalidateResolution } =
		registry.dispatch( coreStore );
	const isEdited = () =>
		Object.keys( getEntityRecordNonTransientEdits( ...key ) ).length > 0 ||
		registry.select( coreStore ).isSavingEntityRecord( ...key );
	const page = getEntityRecord( ...key ) as PageRecord | undefined;

	if ( ! page || modified <= ( page.modified_gmt ?? '' ) || isEdited() ) {
		return;
	}

	await invalidateResolution( 'getEntityRecord', key );
	await registry.resolveSelect( coreStore ).getEntityRecord( ...key );

	if ( ! isEdited() ) {
		// The editor keeps the blocks it parsed from the old content as an edit.
		clearEntityRecordEdits( ...key );
	}
}

/**
 * Checks for a newer version of the open page on every Heartbeat tick.
 *
 * @param props        Props.
 * @param props.pageId Page ID.
 */
export function OutsideChanges( { pageId }: { pageId: number } ) {
	const registry = useRegistry();

	useEffect( () => {
		addAction(
			'heartbeat.send',
			NAMESPACE,
			( data: Record< string, unknown > ) => {
				data.tinta_page = pageId;
			}
		);
		addAction(
			'heartbeat.tick',
			NAMESPACE,
			( response: { tinta_page?: { id: number; modified: string } } ) => {
				if ( response.tinta_page?.id === pageId ) {
					loadOutsideChanges(
						registry,
						pageId,
						response.tinta_page.modified
					);
				}
			}
		);

		return () => {
			removeAction( 'heartbeat.send', NAMESPACE );
			removeAction( 'heartbeat.tick', NAMESPACE );
		};
	}, [ registry, pageId ] );

	return null;
}
