/**
 * A database's views: how its pages show, which ones and in what order.
 * Saved ones are kept in the database's meta, for everyone (PHP:
 * `Databases\Views`), and filters are the server's (`Databases\Row_Filter`).
 */
import { __ } from '@wordpress/i18n';

import type { Property, PropertyType } from './schema';

export const VIEWS_META = '_tinta_views';

/**
 * The view every database has, saved or not.
 */
export const DEFAULT_VIEW = 'default';

/**
 * Sorts by the page's title; other sorts name a property, none of which can
 * have this id.
 */
export const TITLE = 'title';

/**
 * Whoever looks, in a filter on people.
 */
export const ME = 'me';

export type Operator =
	| 'is'
	| 'is_not'
	| 'contains'
	| 'does_not_contain'
	| 'before'
	| 'after'
	| 'on_or_before'
	| 'on_or_after'
	| 'less_than'
	| 'greater_than'
	| 'at_most'
	| 'at_least'
	| 'is_empty'
	| 'is_not_empty';

/**
 * One thing a page's values have to meet: any of `value`, for the operators
 * that take one.
 */
export interface Condition {
	property: string;
	operator: Operator;
	value: Array< string | number | boolean >;
}

/**
 * What the pages sort by; without one, they go in the tree's order.
 */
export interface Sort {
	by: string;
	order: 'asc' | 'desc';
}

export type Layout = 'table' | 'board';

/**
 * `group_by` is the property a board's columns come from.
 */
export interface View {
	name: string;
	layout: Layout;
	group_by?: string;
	filters: Condition[];
	sort?: Sort;
}

/**
 * The operators each type of property takes, the usual one first.
 */
export const OPERATORS: Record< PropertyType, Operator[] > = {
	status: [ 'is', 'is_not', 'is_empty', 'is_not_empty' ],
	select: [ 'is', 'is_not', 'is_empty', 'is_not_empty' ],
	multi_select: [ 'is', 'is_not', 'is_empty', 'is_not_empty' ],
	person: [ 'is', 'is_not', 'is_empty', 'is_not_empty' ],
	date: [
		'is',
		'is_not',
		'before',
		'after',
		'on_or_before',
		'on_or_after',
		'is_empty',
		'is_not_empty',
	],
	number: [
		'is',
		'is_not',
		'less_than',
		'greater_than',
		'at_most',
		'at_least',
		'is_empty',
		'is_not_empty',
	],
	checkbox: [ 'is' ],
	text: [
		'contains',
		'does_not_contain',
		'is',
		'is_not',
		'is_empty',
		'is_not_empty',
	],
};

/**
 * Operators as they read between a property's name and a value.
 */
export function operatorLabels(): Record< Operator, string > {
	return {
		is: __( 'is', 'tinta' ),
		is_not: __( 'is not', 'tinta' ),
		contains: __( 'contains', 'tinta' ),
		does_not_contain: __( 'does not contain', 'tinta' ),
		before: __( 'is before', 'tinta' ),
		after: __( 'is after', 'tinta' ),
		on_or_before: __( 'is on or before', 'tinta' ),
		on_or_after: __( 'is on or after', 'tinta' ),
		less_than: __( 'is less than', 'tinta' ),
		greater_than: __( 'is greater than', 'tinta' ),
		at_most: __( 'is at most', 'tinta' ),
		at_least: __( 'is at least', 'tinta' ),
		is_empty: __( 'is empty', 'tinta' ),
		is_not_empty: __( 'is not empty', 'tinta' ),
	};
}

/**
 * Dates that move with the calendar, by label (PHP: `Relative_Date`).
 */
export function relativeDates(): Array< { value: string; label: string } > {
	return [
		{ value: 'today', label: __( 'Today', 'tinta' ) },
		{ value: 'yesterday', label: __( 'Yesterday', 'tinta' ) },
		{ value: 'tomorrow', label: __( 'Tomorrow', 'tinta' ) },
		{ value: 'this_week', label: __( 'This week', 'tinta' ) },
		{ value: 'last_week', label: __( 'Last week', 'tinta' ) },
		{ value: 'next_week', label: __( 'Next week', 'tinta' ) },
		{ value: 'this_month', label: __( 'This month', 'tinta' ) },
		{ value: 'last_month', label: __( 'Last month', 'tinta' ) },
		{ value: 'next_month', label: __( 'Next month', 'tinta' ) },
	];
}

/**
 * A database's views by id: the default one first, then the others in the
 * order they were made.
 *
 * @param meta The database page's meta.
 */
export function viewsOf( meta?: object ): Record< string, View > {
	const saved = ( meta as Record< string, unknown > | undefined )?.[
		VIEWS_META
	] as Record< string, View > | undefined;

	return {
		[ DEFAULT_VIEW ]: {
			name: __( 'All pages', 'tinta' ),
			layout: 'table',
			filters: [],
		},
		...saved,
	};
}

/**
 * The properties a board can group pages by: a page has one option of each.
 *
 * @param properties The database's properties.
 */
export function groupingProperties( properties: Property[] ): Property[] {
	return properties.filter( ( { type } ) =>
		[ 'status', 'select' ].includes( type )
	);
}

/**
 * A new condition on a property: complete when its type has a natural value
 * to start from.
 *
 * @param property Property.
 */
export function newCondition( property: Property ): Condition {
	const values: Partial< Record< PropertyType, Condition[ 'value' ] > > = {
		date: [ 'today' ],
		checkbox: [ true ],
	};

	return {
		property: property.id ?? '',
		operator: OPERATORS[ property.type ][ 0 ],
		value: values[ property.type ] ?? [],
	};
}

/**
 * Whether an operator compares with a value.
 *
 * @param operator Operator.
 */
export function takesValue( operator: Operator ): boolean {
	return operator !== 'is_empty' && operator !== 'is_not_empty';
}

/**
 * The conditions that say enough to filter by.
 *
 * @param filters Conditions.
 */
export function complete( filters: Condition[] ): Condition[] {
	return filters
		.filter(
			( { operator, value } ) => ! takesValue( operator ) || value.length
		)
		.map( ( condition ) =>
			takesValue( condition.operator )
				? condition
				: { ...condition, value: [] }
		);
}

/**
 * A view without what no longer fits the properties: they can change after
 * it was saved. A board whose property is gone shows as a table.
 *
 * @param view       View.
 * @param properties The database's properties.
 */
export function fitting( view: View, properties: Property[] ): View {
	const byId = new Map( properties.map( ( item ) => [ item.id, item ] ) );
	const { sort, group_by: groupBy, name, layout } = view;
	const isBoard =
		layout === 'board' &&
		groupingProperties( properties ).some( ( { id } ) => id === groupBy );

	return {
		name,
		layout: isBoard ? 'board' : 'table',
		...( isBoard && { group_by: groupBy } ),
		filters: view.filters.flatMap( ( condition ) => {
			const property = byId.get( condition.property );

			return property &&
				OPERATORS[ property.type ].includes( condition.operator )
				? {
						...condition,
						value: condition.value.filter( ( value ) =>
							fitsType( property, value )
						),
					}
				: [];
		} ),
		...( sort && ( sort.by === TITLE || byId.has( sort.by ) ) && { sort } ),
	};
}

/**
 * Whether a property's pages can be compared with a value.
 *
 * @param property Property.
 * @param value    Value in a condition.
 */
function fitsType(
	property: Property,
	value: string | number | boolean
): boolean {
	switch ( property.type ) {
		case 'person':
			return value === ME || typeof value === 'number';
		case 'date':
			return (
				/^\d{4}-/.test( String( value ) ) ||
				relativeDates().some( ( date ) => date.value === value )
			);
		case 'number':
			return typeof value === 'number';
		case 'checkbox':
			return typeof value === 'boolean';
		case 'text':
			return typeof value === 'string';
	}

	return ( property.options ?? [] ).some( ( { id } ) => id === value );
}
