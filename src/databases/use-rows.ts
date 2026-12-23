/**
 * A database's rows, a page at a time, filtered and sorted by the server:
 * core's `wp/v2/tinta-docs`, with Tinta's `tinta_filter` and `tinta_sort`
 * for properties. core-data keeps them, so a change saved anywhere in the
 * workspace shows here.
 */
import { useEntityRecords } from '@wordpress/core-data';
import { useEffect, useState } from '@wordpress/element';

import { config, POST_TYPE } from '../app/config';
import { complete, TITLE, type View } from './views';

export const ROWS_PER_PAGE = 50;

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
 * The rows and how many there are in all; null until they first load. While
 * another page, order or filter loads, the last rows stay.
 *
 * @param databaseId   Database page ID.
 * @param view         View.
 * @param view.filters Conditions the rows meet.
 * @param view.sort    Order.
 * @param page         Page of rows, from 1.
 */
export function useRows(
	databaseId: number,
	{ filters, sort }: Pick< View, 'filters' | 'sort' >,
	page: number
): { shown: Rows | null; isLoading: boolean; hasFailed: boolean } {
	const conditions = complete( filters );
	const { records, totalItems, hasResolved } = useEntityRecords< Row >(
		'postType',
		POST_TYPE,
		{
			parent: databaseId,
			status: 'private',
			page,
			per_page: ROWS_PER_PAGE,
			orderby: sort?.by === TITLE ? 'title' : 'menu_order',
			order: sort?.order ?? 'asc',
			_fields: 'id,title,meta',
			...( sort && sort.by !== TITLE && { tinta_sort: sort.by } ),
			...( conditions.length && { tinta_filter: conditions } ),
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
