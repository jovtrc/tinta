/**
 * The page tree as the browser knows it: the pages loaded so far, by ID, and
 * the levels loaded so far, by parent. Every known page comes with the pages
 * it's inside. Each change touches only the pages and levels it affects.
 */

export interface TreePage {
	id: number;
	parent: number;
	title: string;
	icon: string;
	subpages: number;
	database: boolean;
}

export interface Level {
	ids: number[];
	total: number;
}

export interface TreeResponse {
	generation: number;
	pinned: number[];
	levels: Array< { parent: number; pages: number[]; total: number } >;
	pages: TreePage[];
}

export interface TreeState {
	pages: Record< number, TreePage >;
	levels: Record< number, Level >;
	generation: number | null;
	pinned: number[];
}

/**
 * How a response joins what's known: `replace` starts over, `merge` replaces
 * the levels it has, `append` adds its pages to the end of its levels. Only
 * `replace` takes the response's generation: the other levels stay as old as
 * the generation already known, so a newer one still reads them again.
 */
export type ReceiveMode = 'replace' | 'merge' | 'append';

export const EMPTY_TREE: TreeState = {
	pages: {},
	levels: {},
	generation: null,
	pinned: [],
};

/**
 * Adds a `tinta/v1/tree` response to the state.
 *
 * @param state Current state.
 * @param tree  Response.
 * @param mode  How it joins what's known.
 */
export function receiveTree(
	state: TreeState,
	tree: TreeResponse,
	mode: ReceiveMode
): TreeState {
	const pages = mode === 'replace' ? {} : { ...state.pages };
	const levels = mode === 'replace' ? {} : { ...state.levels };

	for ( const page of tree.pages ) {
		pages[ page.id ] = page;
	}

	for ( const { parent, pages: ids, total } of tree.levels ) {
		const known = mode === 'append' ? ( levels[ parent ]?.ids ?? [] ) : [];
		const seen = new Set( known );

		levels[ parent ] = {
			ids: [ ...known, ...ids.filter( ( id ) => ! seen.has( id ) ) ],
			total,
		};
	}

	return {
		pages,
		levels,
		generation:
			mode === 'replace' || state.generation === null
				? tree.generation
				: state.generation,
		pinned: tree.pinned,
	};
}

/**
 * Adds a new page at the end of its parent.
 *
 * @param state Current state.
 * @param page  New page.
 */
export function addPage( state: TreeState, page: TreePage ): TreeState {
	const level = state.levels[ page.parent ];

	return {
		...state,
		pages: {
			...withSubpages( state.pages, page.parent, 1 ),
			[ page.id ]: page,
		},
		levels: level
			? {
					...state.levels,
					[ page.parent ]: {
						ids:
							level.ids.length === level.total
								? [ ...level.ids, page.id ]
								: level.ids,
						total: level.total + 1,
					},
				}
			: state.levels,
	};
}

/**
 * Removes a page and the pages known inside it.
 *
 * @param state Current state.
 * @param id    Page ID.
 */
export function removePage( state: TreeState, id: number ): TreeState {
	const page = state.pages[ id ];
	if ( ! page ) {
		return state;
	}

	const gone = new Set( [ id ] );
	for ( const goneId of gone ) {
		for ( const childId of state.levels[ goneId ]?.ids ?? [] ) {
			gone.add( childId );
		}
	}

	const pages = withSubpages( state.pages, page.parent, -1 );
	const levels = withoutPage( state.levels, page.parent, id );
	for ( const goneId of gone ) {
		delete pages[ goneId ];
		delete levels[ goneId ];
	}

	return { ...state, pages, levels };
}

/**
 * Moves a page under a parent, at a position among its siblings, or last.
 *
 * @param state    Current state.
 * @param id       Page ID.
 * @param parent   New parent, or 0 for the top level.
 * @param position Position among the new siblings; undefined for last.
 */
export function movePage(
	state: TreeState,
	id: number,
	parent: number,
	position?: number
): TreeState {
	const page = state.pages[ id ];
	if ( ! page ) {
		return state;
	}

	const levels = withoutPage( state.levels, page.parent, id );
	const level = levels[ parent ];
	if ( level ) {
		const ids = [ ...level.ids ];
		const isLast = position === undefined || position >= ids.length;
		if ( ! isLast || ids.length === level.total ) {
			ids.splice( isLast ? ids.length : position, 0, id );
		}
		levels[ parent ] = { ids, total: level.total + 1 };
	}

	const pages = withSubpages(
		withSubpages( state.pages, page.parent, -1 ),
		parent,
		1
	);
	pages[ id ] = { ...page, parent };

	return { ...state, pages, levels };
}

/**
 * A page and the pages it's inside, from the top; empty if the page isn't known.
 *
 * @param id    Page ID.
 * @param pages Known pages.
 */
export function trailOf(
	id: number,
	pages: Record< number, TreePage >
): TreePage[] {
	const trail: TreePage[] = [];
	const seen = new Set< number >();

	for (
		let page = pages[ id ];
		page && ! seen.has( page.id );
		page = pages[ page.parent ]
	) {
		seen.add( page.id );
		trail.unshift( page );
	}

	return trail;
}

/**
 * Pages with one page's subpage count changed, if that page is known.
 *
 * @param pages Known pages.
 * @param id    Page ID, or 0 for the top level.
 * @param delta Change in the count.
 */
function withSubpages(
	pages: Record< number, TreePage >,
	id: number,
	delta: number
): Record< number, TreePage > {
	const page = pages[ id ];

	return page
		? {
				...pages,
				[ id ]: {
					...page,
					subpages: Math.max( 0, page.subpages + delta ),
				},
			}
		: { ...pages };
}

/**
 * Levels with a page taken out of its parent's level, if that level is loaded.
 *
 * @param levels Loaded levels.
 * @param parent Parent of the page.
 * @param id     Page ID.
 */
function withoutPage(
	levels: Record< number, Level >,
	parent: number,
	id: number
): Record< number, Level > {
	const level = levels[ parent ];

	return level
		? {
				...levels,
				[ parent ]: {
					ids: level.ids.filter( ( item ) => item !== id ),
					total: Math.max( 0, level.total - 1 ),
				},
			}
		: { ...levels };
}
