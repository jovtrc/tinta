/**
 * How deep a page's subtree goes and how many pages are inside it, from
 * `tinta/v1/tree/{id}`: the browser loads the tree a level at a time, so it
 * doesn't know.
 */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';

export interface Subtree {
	height: number;
	inside: number;
}

/**
 * Measures a page's subtree.
 *
 * @param pageId Page ID.
 */
export function measureSubtree( pageId: number ): Promise< Subtree > {
	return apiFetch< Subtree >( { path: `/tinta/v1/tree/${ pageId }` } );
}

/**
 * A page's subtree, measured when the page changes; null until it's known.
 *
 * @param pageId Page ID.
 */
export function useSubtree( pageId: number ): Subtree | null {
	const [ subtree, setSubtree ] = useState< {
		pageId: number;
		measure: Subtree;
	} | null >( null );

	useEffect( () => {
		let isCurrent = true;
		measureSubtree( pageId )
			.then(
				( measure ) => isCurrent && setSubtree( { pageId, measure } )
			)
			.catch( () => undefined );

		return () => {
			isCurrent = false;
		};
	}, [ pageId ] );

	return subtree?.pageId === pageId ? subtree.measure : null;
}
