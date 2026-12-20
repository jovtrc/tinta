/**
 * Reads the page tree again when a Heartbeat tick reports a newer generation,
 * so other people's changes show up without a reload.
 */
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect } from '@wordpress/element';
import { addAction, removeAction } from '@wordpress/hooks';

import { store as workspaceStore } from './store';

const NAMESPACE = 'tinta/tree-refresh';

/**
 * Asks for the generation on each tick and reads the tree again when it changed.
 *
 * @param pageId Open page, to keep its branch.
 */
export function useTreeRefresh( pageId: number ) {
	const generation = useSelect(
		( select ) => select( workspaceStore ).getGeneration(),
		[]
	);
	const { refreshTree } = useDispatch( workspaceStore );

	useEffect( () => {
		if ( generation === null ) {
			return;
		}

		addAction(
			'heartbeat.send',
			NAMESPACE,
			( data: Record< string, unknown > ) => {
				data.tinta_tree = generation;
			}
		);
		addAction(
			'heartbeat.tick',
			NAMESPACE,
			( response: Record< string, unknown > ) => {
				const latest = response.tinta_tree;
				if ( typeof latest === 'number' && latest !== generation ) {
					refreshTree( pageId );
				}
			}
		);

		return () => {
			removeAction( 'heartbeat.send', NAMESPACE );
			removeAction( 'heartbeat.tick', NAMESPACE );
		};
	}, [ generation, pageId, refreshTree ] );
}
