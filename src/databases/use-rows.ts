/**
 * A database's rows, a page at a time, filtered and sorted by the server:
 * core's `wp/v2/tinta-docs`, with Tinta's `tinta_filter` and `tinta_sort`
 * for properties. core-data keeps them, so a change saved anywhere in the
 * workspace shows here.
 */
import { store as coreStore } from '@wordpress/core-data';
import { useSelect } from '@wordpress/data';
import { useEffect, useMemo, useState } from '@wordpress/element';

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
 * The request for a page of rows.
 *
 * @param databaseId   Database page ID.
 * @param view         View.
 * @param view.filters Conditions the rows meet.
 * @param view.sort    Order.
 * @param page         Page of rows, from 1.
 * @param perPage      Rows in a page.
 */
function rowsQuery(
	databaseId: number,
	{ filters, sort }: Pick< View, 'filters' | 'sort' >,
	page: number,
	perPage: number
) {
	const conditions = complete( filters );

	return {
		parent: databaseId,
		status: 'private',
		page,
		per_page: perPage,
		orderby: sort?.by === TITLE ? 'title' : 'menu_order',
		order: sort?.order ?? 'asc',
		_fields: 'id,title,meta',
		...( sort && sort.by !== TITLE && { tinta_sort: sort.by } ),
		...( conditions.length && { tinta_filter: conditions } ),
		...( ! config.canCreate && { context: 'view' } ),
	};
}

type RowsQuery = ReturnType< typeof rowsQuery >;

/**
 * The rows on some pages and how many there are in all; null until they
 * first load. While others load, the last rows stay.
 *
 * @param databaseId Database page ID.
 * @param view       Conditions the rows meet, and their order.
 * @param pages      Pages of rows, from 1; none to load nothing yet.
 * @param perPage    Rows in a page.
 */
export function useRows(
	databaseId: number,
	view: Pick< View, 'filters' | 'sort' >,
	pages: number[],
	perPage = ROWS_PER_PAGE
): { shown: Rows | null; isLoading: boolean; hasFailed: boolean } {
	const key = JSON.stringify(
		pages.map( ( page ) => rowsQuery( databaseId, view, page, perPage ) )
	);
	const queries = useMemo< RowsQuery[] >( () => JSON.parse( key ), [ key ] );

	// Each page's rows: undefined while they load, null if they can't.
	const lists = useSelect(
		( select ) => {
			const { getEntityRecords, hasFinishedResolution } =
				select( coreStore );

			return queries.map( ( query ) => {
				const args: [ string, string, RowsQuery ] = [
					'postType',
					POST_TYPE,
					query,
				];
				const records = getEntityRecords( ...args ) as Row[] | null;

				return records?.length ||
					hasFinishedResolution( 'getEntityRecords', args )
					? records
					: undefined;
			} );
		},
		[ queries ]
	);
	const total = useSelect(
		( select ) =>
			queries.length
				? select( coreStore ).getEntityRecordsTotalItems(
						'postType',
						POST_TYPE,
						queries[ 0 ]
					)
				: null,
		[ queries ]
	);
	const [ shown, setShown ] = useState< Rows | null >( null );

	useEffect( () => {
		if ( lists.length && lists.every( Boolean ) ) {
			const rows = new Map(
				lists
					.flatMap( ( list ) => list ?? [] )
					.map( ( row ) => [ row.id, row ] )
			);
			setShown( {
				rows: [ ...rows.values() ],
				total: total ?? rows.size,
			} );
		}
	}, [ lists, total ] );

	return {
		shown,
		isLoading: lists.includes( undefined ),
		hasFailed: lists.includes( null ),
	};
}
