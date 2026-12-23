/**
 * A database's pages in a table: a column for the title and one for each
 * property, sorted from their headers, fifty rows at a time. The server
 * filters, sorts and pages them, so it works the same with thousands. It's a
 * plain table: WordPress keeps its own (DataViews) inside its screens'
 * scripts, out of plugins' reach, and nothing here needs a second copy of it.
 */
import { Button, Spinner } from '@wordpress/components';
import { useEffect, useRef } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { __, isRTL, sprintf } from '@wordpress/i18n';
import {
	arrowDown,
	arrowUp,
	chevronLeft,
	chevronRight,
} from '@wordpress/icons';
import type { MouseEvent, ReactNode } from 'react';

import { pageUrl } from '../app/config';
import { PageIcon } from '../app/page-icon';
import { navigateTo } from '../app/use-page-route';
import { ICON_META } from '../editor/page-header';
import { PropertyValue } from './row-properties';
import { definitionOf, valuesOf, type Property } from './schema';
import { usePeople, type Person } from './use-people';
import { ROWS_PER_PAGE, useRows, type Row } from './use-rows';
import type { OpenView } from './use-view';
import { complete, TITLE, type Sort } from './views';

/**
 * Renders the table, or a note when there's nothing to show in it.
 *
 * @param props            Props.
 * @param props.pageId     Database page ID.
 * @param props.title      Database title.
 * @param props.properties The database's properties.
 * @param props.current    The open view and its actions.
 */
export function DatabaseTable( {
	pageId,
	title,
	properties,
	current,
}: {
	pageId: number;
	title: string;
	properties: Property[];
	current: OpenView;
} ) {
	const { view, page, setPage, setSort } = current;
	const top = useRef< HTMLDivElement >( null );
	const { shown, isLoading, hasFailed } = useRows( pageId, view, page );
	const isFiltered = complete( view.filters ).length > 0;
	const isPageGone = hasFailed && page > 1;
	const people = usePeople(
		properties.some( ( { type } ) => type === 'person' )
	);

	useEffect( () => {
		if ( isPageGone ) {
			setPage( 1 );
		}
	}, [ isPageGone, setPage ] );

	if ( hasFailed && ! isPageGone ) {
		return (
			<p className="tinta-database__empty">
				{ isFiltered
					? __(
							'The filters could not be applied. If this database’s properties just changed, try again in a minute.',
							'tinta'
						)
					: __( 'The pages could not be loaded.', 'tinta' ) }
			</p>
		);
	}

	if ( ! shown ) {
		return <Spinner />;
	}

	if ( ! shown.total ) {
		return (
			<p className="tinta-database__empty">
				{ isFiltered
					? __( 'No pages match the filters.', 'tinta' )
					: __( 'No pages yet.', 'tinta' ) }
			</p>
		);
	}

	const header = ( by: string, name: string ) => (
		<ColumnHeader
			key={ by }
			by={ by }
			sort={ view.sort }
			onSort={ setSort }
		>
			{ name }
		</ColumnHeader>
	);

	return (
		<>
			<div ref={ top } className="tinta-table__scroller">
				<table
					className="tinta-table"
					aria-label={ sprintf(
						/* translators: %s: database title. */
						__( 'Pages in “%s”', 'tinta' ),
						title
					) }
					aria-busy={ isLoading }
				>
					<thead>
						<tr>
							{ header( TITLE, __( 'Title', 'tinta' ) ) }
							{ properties.map( ( { id = '', name } ) =>
								header( id, name )
							) }
						</tr>
					</thead>
					<tbody>
						{ shown.rows.map( ( row ) => (
							<TableRow
								key={ row.id }
								row={ row }
								properties={ properties }
								people={ people }
							/>
						) ) }
					</tbody>
				</table>
			</div>
			<Pagination
				page={ page }
				total={ shown.total }
				onChange={ ( changed ) => {
					setPage( changed );
					top.current?.scrollIntoView();
				} }
			/>
		</>
	);
}

/**
 * A column's header: sorts up, then down, then back to the tree's order.
 *
 * @param props          Props.
 * @param props.by       What it sorts by.
 * @param props.sort     Current order, if not the tree's.
 * @param props.onSort   Changes the order.
 * @param props.children Column name.
 */
function ColumnHeader( {
	by,
	sort,
	onSort,
	children,
}: {
	by: string;
	sort?: Sort;
	onSort: ( sort?: Sort ) => void;
	children: ReactNode;
} ) {
	const isAscending = sort?.by === by && sort.order === 'asc';
	const isDescending = sort?.by === by && sort.order === 'desc';
	let ariaSort: 'ascending' | 'descending' | 'none' = 'none';
	let icon;
	let following: Sort | undefined = { by, order: 'asc' };

	if ( isAscending ) {
		ariaSort = 'ascending';
		icon = arrowUp;
		following = { by, order: 'desc' };
	} else if ( isDescending ) {
		ariaSort = 'descending';
		icon = arrowDown;
		following = undefined;
	}

	return (
		<th scope="col" aria-sort={ ariaSort }>
			<Button
				size="compact"
				icon={ icon }
				iconPosition="right"
				iconSize={ 16 }
				onClick={ () => onSort( following ) }
			>
				{ children }
			</Button>
		</th>
	);
}

/**
 * A page of the database: its title, which opens it, and its values.
 *
 * @param props            Props.
 * @param props.row        The page.
 * @param props.properties The database's properties.
 * @param props.people     People a person property can name.
 */
function TableRow( {
	row,
	properties,
	people,
}: {
	row: Row;
	properties: Property[];
	people: Person[];
} ) {
	const values = valuesOf( row.meta );
	const open = ( event: MouseEvent ) => {
		if ( event.button === 0 && ! event.metaKey && ! event.ctrlKey ) {
			event.preventDefault();
			navigateTo( row.id );
		}
	};

	return (
		<tr>
			<th scope="row">
				<a
					className="tinta-table__title"
					href={ pageUrl( row.id ) }
					onClick={ open }
				>
					<span className="tinta-table__icon" aria-hidden="true">
						<PageIcon
							page={ {
								icon: String( row.meta[ ICON_META ] ?? '' ),
								database: !! definitionOf( row.meta ),
							} }
						/>
					</span>
					<span>
						{ decodeEntities(
							row.title.raw ?? row.title.rendered
						) || __( 'Untitled', 'tinta' ) }
					</span>
				</a>
			</th>
			{ properties.map( ( property ) => {
				const value = values[ property.id ?? '' ] ?? null;

				return (
					<td
						key={ property.id }
						className={ `is-${ property.type }` }
					>
						{ ( value !== null ||
							property.type === 'checkbox' ) && (
							<PropertyValue
								property={ property }
								value={ value }
								people={ people }
							/>
						) }
					</td>
				);
			} ) }
		</tr>
	);
}

/**
 * Which rows show out of how many, and the buttons to the others; nothing
 * when they all fit.
 *
 * @param props          Props.
 * @param props.page     Page of rows, from 1.
 * @param props.total    Rows in all.
 * @param props.onChange Goes to a page of rows.
 */
function Pagination( {
	page,
	total,
	onChange,
}: {
	page: number;
	total: number;
	onChange: ( page: number ) => void;
} ) {
	if ( total <= ROWS_PER_PAGE ) {
		return null;
	}

	const last = page * ROWS_PER_PAGE;

	return (
		<nav
			className="tinta-table__pagination"
			aria-label={ __( 'Table pages', 'tinta' ) }
		>
			<span aria-live="polite">
				{ sprintf(
					/* translators: 1: first row shown, 2: last row shown, 3: number of rows. */
					__( '%1$d–%2$d of %3$d', 'tinta' ),
					last - ROWS_PER_PAGE + 1,
					Math.min( last, total ),
					total
				) }
			</span>
			<Button
				size="compact"
				icon={ isRTL() ? chevronRight : chevronLeft }
				label={ __( 'Previous page', 'tinta' ) }
				disabled={ page === 1 }
				accessibleWhenDisabled
				onClick={ () => onChange( page - 1 ) }
			/>
			<Button
				size="compact"
				icon={ isRTL() ? chevronLeft : chevronRight }
				label={ __( 'Next page', 'tinta' ) }
				disabled={ last >= total }
				accessibleWhenDisabled
				onClick={ () => onChange( page + 1 ) }
			/>
		</nav>
	);
}
