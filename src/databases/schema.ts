/**
 * A database's properties and its rows' values, as core's REST routes give
 * them in the page's meta (PHP: `Databases\Schema` and `Databases\Values`).
 */
import { __ } from '@wordpress/i18n';

export const DATABASE_META = '_tinta_database';

export const VALUES_META = '_tinta_values';

export type PropertyType =
	| 'status'
	| 'select'
	| 'multi_select'
	| 'person'
	| 'date'
	| 'number'
	| 'checkbox'
	| 'text';

export type Group = 'to_do' | 'in_progress' | 'done';

export interface PropertyOption {
	id?: number;
	name: string;
	color: string;
	group?: Group;
}

export interface Property {
	id?: string;
	key?: number;
	name: string;
	type: PropertyType;
	options?: PropertyOption[];
}

export interface Definition {
	properties: Property[];
	[ key: string ]: unknown;
}

export type Value = string | number | boolean | number[] | null;

export type Values = Record< string, Value >;

/**
 * Types whose values are options.
 */
export const WITH_OPTIONS: PropertyType[] = [
	'status',
	'select',
	'multi_select',
];

/**
 * Option colors as soft backgrounds, readable with the default text color.
 */
export const COLOR_BACKGROUNDS: Record< string, string > = {
	default: 'rgba(0, 0, 0, 0.06)',
	gray: 'hsl(220, 9%, 90%)',
	brown: 'hsl(25, 32%, 87%)',
	orange: 'hsl(30, 92%, 87%)',
	yellow: 'hsl(48, 92%, 83%)',
	green: 'hsl(135, 40%, 86%)',
	blue: 'hsl(205, 75%, 88%)',
	purple: 'hsl(270, 55%, 90%)',
	pink: 'hsl(330, 65%, 90%)',
	red: 'hsl(5, 85%, 89%)',
};

/**
 * Property types, by label.
 */
export function typeOptions(): Array< { value: PropertyType; label: string } > {
	return [
		{ value: 'status', label: __( 'Status', 'tinta' ) },
		{ value: 'select', label: __( 'Select', 'tinta' ) },
		{ value: 'multi_select', label: __( 'Multi-select', 'tinta' ) },
		{ value: 'person', label: __( 'Person', 'tinta' ) },
		{ value: 'date', label: __( 'Date', 'tinta' ) },
		{ value: 'number', label: __( 'Number', 'tinta' ) },
		{ value: 'checkbox', label: __( 'Checkbox', 'tinta' ) },
		{ value: 'text', label: __( 'Text', 'tinta' ) },
	];
}

/**
 * Option colors, by label.
 */
export function colorOptions(): Array< { value: string; label: string } > {
	return [
		{ value: 'default', label: __( 'Default', 'tinta' ) },
		{ value: 'gray', label: __( 'Gray', 'tinta' ) },
		{ value: 'brown', label: __( 'Brown', 'tinta' ) },
		{ value: 'orange', label: __( 'Orange', 'tinta' ) },
		{ value: 'yellow', label: __( 'Yellow', 'tinta' ) },
		{ value: 'green', label: __( 'Green', 'tinta' ) },
		{ value: 'blue', label: __( 'Blue', 'tinta' ) },
		{ value: 'purple', label: __( 'Purple', 'tinta' ) },
		{ value: 'pink', label: __( 'Pink', 'tinta' ) },
		{ value: 'red', label: __( 'Red', 'tinta' ) },
	];
}

/**
 * Status groups, by label.
 */
export function groupOptions(): Array< { value: Group; label: string } > {
	return [
		{ value: 'to_do', label: __( 'To do', 'tinta' ) },
		{ value: 'in_progress', label: __( 'In progress', 'tinta' ) },
		{ value: 'done', label: __( 'Done', 'tinta' ) },
	];
}

/**
 * A page's database definition, or null when it isn't a database.
 *
 * @param meta The page's meta.
 */
export function definitionOf( meta?: object ): Definition | null {
	const definition = ( meta as Record< string, unknown > | undefined )?.[
		DATABASE_META
	] as Definition | undefined;

	return Array.isArray( definition?.properties ) ? definition : null;
}

/**
 * A page's values, by property id.
 *
 * @param meta The page's meta.
 */
export function valuesOf( meta?: object ): Values {
	const values = ( meta as Record< string, unknown > | undefined )?.[
		VALUES_META
	];

	return values && typeof values === 'object' && ! Array.isArray( values )
		? ( values as Values )
		: {};
}
