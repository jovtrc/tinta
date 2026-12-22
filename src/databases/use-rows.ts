/**
 * A database's rows, a page at a time and sorted by the server: core's
 * `wp/v2/tinta-docs`, with Tinta's `tinta_sort` for properties. core-data
 * keeps them, so a change saved anywhere in the workspace shows here.
 */
import { useEntityRecords } from '@wordpress/core-data';
import { useEffect, useState } from '@wordpress/element';

import { config, POST_TYPE } from '../app/config';

export const ROWS_PER_PAGE = 50;

/**
 * Sorts by the page's title rather than by a property.
 */
export const TITLE = 'title';

/**
 * What the rows sort by: `TITLE`, `property:` and its id, or nothing for the
 * order the pages have in the tree.
 */
export interface Sort {
	by: string;
	order: 'asc' | 'desc';
}

export const TREE_ORDER: Sort = { by: '', order: 'asc' };

export interface Row {
	id: number;
	title: { raw?: string; rendered: string };
	meta: Record< string, unknown >;
}

interface Rows {
	rows: Row[];
	total: number;
}

/**
 * What to sort by for a property. Prefixed, since a property's id can be
 * "title" too.
 *
 * @param id Property id.
 */
export function byProperty( id: string ): string {
	return `property:${ id }`;
}

/**
 * The rows and how many there are in all; null until they first load. While
 * another page or order loads, the last rows stay.
 *
 * @param databaseId Database page ID.
 * @param sort       Order.
 * @param page       Page of rows, from 1.
 */
export function useRows(
	databaseId: number,
	sort: Sort,
	page: number
): { shown: Rows | null; isLoading: boolean; hasFailed: boolean } {
	const property = sort.by.startsWith( byProperty( '' ) )
		? sort.by.slice( byProperty( '' ).length )
		: undefined;
	const { records, totalItems, hasResolved } = useEntityRecords< Row >(
		'postType',
		POST_TYPE,
		{
			parent: databaseId,
			status: 'private',
			page,
			per_page: ROWS_PER_PAGE,
			orderby: sort.by === TITLE ? 'title' : 'menu_order',
			order: sort.order,
			_fields: 'id,title,meta',
			...( property && { tinta_sort: property } ),
			...( ! config.canCreate && { context: 'view' } ),
		}
	);
	const [ shown, setShown ] = useState< Rows | null >( null );
	const isLoaded = !! records && ( hasResolved || records.length > 0 );

	useEffect( () => {
		if ( isLoaded ) {
			setShown( { rows: records, total: totalItems ?? records.length } );
		}
	}, [ isLoaded, records, totalItems ] );

	return {
		shown,
		isLoading: ! isLoaded && ! hasResolved,
		hasFailed: ! records && hasResolved,
	};
}
