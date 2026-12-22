/**
 * `tinta/workspace` store: the page tree, loaded a level at a time from
 * `tinta/v1/tree` (see `tree-state.ts`), with its generation and the pages
 * pinned for everyone, and the actions that change it. The first request
 * brings what the sidebar shows first and comes preloaded with the screen.
 * Administrators save pins for everyone through core's `wp/v2/settings`.
 */
import apiFetch from '@wordpress/api-fetch';
import { store as coreStore } from '@wordpress/core-data';
import { createReduxStore, createSelector, register } from '@wordpress/data';
import type { DataRegistry } from '@wordpress/data';
import { addQueryArgs } from '@wordpress/url';

import { DATABASE_META } from '../../databases/schema';
import { config, POST_TYPE } from '../config';
import {
	addPage,
	EMPTY_TREE,
	movePage,
	receiveTree,
	removePage,
	trailOf,
	type Level,
	type ReceiveMode,
	type TreePage,
	type TreeResponse,
	type TreeState,
} from './tree-state';

export type { Level, TreePage } from './tree-state';

export type PageChanges = Partial<
	Pick< TreePage, 'title' | 'icon' | 'database' >
>;

/**
 * Most levels one request asks for, as the route allows.
 */
const MAX_LEVELS = 500;

/**
 * Makes core-data load its lists of pages again, like a database's rows,
 * after a change that didn't go through it. Its own saves already do.
 *
 * @param registry Data registry.
 */
function reloadPageLists( registry: DataRegistry ) {
	registry
		.dispatch( coreStore )
		.receiveEntityRecords( 'postType', POST_TYPE, [], undefined, true );
}

type Action =
	| { type: 'RECEIVE_TREE'; tree: TreeResponse; mode: ReceiveMode }
	| { type: 'SET_PINNED'; pinned: number[] }
	| { type: 'ADD_PAGE'; page: TreePage }
	| { type: 'REMOVE_PAGE'; id: number }
	| { type: 'MOVE_PAGE'; id: number; parent: number; position?: number }
	| { type: 'UPDATE_PAGE'; id: number; changes: PageChanges };

interface LoadOptions {
	offset?: number;
	pages?: number[];
}

interface ThunkDispatch {
	( action: Action ): void;
	loadLevels: ( parents: number[], options?: LoadOptions ) => Promise< void >;
	reloadLevels: (
		parents: number[],
		pages?: number[]
	) => Promise< void > | undefined;
	refreshTree: ( pageId?: number ) => Promise< void >;
	setPinnedForEveryone: ( pinned: number[] ) => Promise< void >;
	invalidateResolutionForStore: () => void;
}

interface ThunkArgs {
	dispatch: ThunkDispatch;
	select: {
		getPage: ( id: number ) => TreePage | undefined;
		getLevel: ( parent: number ) => Level | undefined;
		getLoadedParents: () => number[];
		getPinnedForEveryone: () => number[];
		hasTrail: ( id: number ) => boolean;
	};
	resolveSelect: { getGeneration: () => Promise< number | null > };
	registry: DataRegistry;
}

/**
 * The path of the first tree request, as the workspace screen preloads it.
 *
 * @param pageId Opened page, or 0.
 */
function openPath( pageId: number ): string {
	return '/tinta/v1/tree?open=1' + ( pageId ? `&pages=${ pageId }` : '' );
}

const actions = {
	receiveTree: ( tree: TreeResponse, mode: ReceiveMode ): Action => ( {
		type: 'RECEIVE_TREE',
		tree,
		mode,
	} ),

	/**
	 * Loads levels of the tree, from an offset, and pages with the pages they're inside.
	 *
	 * @param parents        Pages whose subpages to load; 0 for the top level.
	 * @param options        Options.
	 * @param options.offset Subpages to skip in each level, to add to it.
	 * @param options.pages  Pages to load too.
	 */
	loadLevels:
		( parents: number[], { offset = 0, pages = [] }: LoadOptions = {} ) =>
		async ( { dispatch }: ThunkArgs ) => {
			const tree = await apiFetch< TreeResponse >( {
				path: addQueryArgs( '/tinta/v1/tree', {
					parents:
						parents.slice( 0, MAX_LEVELS ).join( ',' ) || undefined,
					pages: pages.join( ',' ) || undefined,
					offset: offset || undefined,
				} ),
			} );

			dispatch(
				actions.receiveTree( tree, offset ? 'append' : 'merge' )
			);
		},

	/**
	 * Loads the next part of a long level.
	 *
	 * @param parent Page whose subpages to load, or 0.
	 */
	loadMore:
		( parent: number ) =>
		async ( { dispatch, select }: ThunkArgs ) => {
			await dispatch.loadLevels( [ parent ], {
				offset: select.getLevel( parent )?.ids.length ?? 0,
			} );
		},

	/**
	 * Reads the tree again: what the sidebar shows first and every level
	 * loaded so far. Runs when someone else changed the tree.
	 *
	 * @param pageId Open page, to keep its branch.
	 */
	refreshTree:
		( pageId = 0 ) =>
		async ( { dispatch, select, registry }: ThunkArgs ) => {
			const tree = await apiFetch< TreeResponse >( {
				path: addQueryArgs( openPath( pageId ), {
					parents:
						select
							.getLoadedParents()
							.slice( 0, MAX_LEVELS )
							.join( ',' ) || undefined,
				} ),
			} );

			dispatch( actions.receiveTree( tree, 'replace' ) );
			dispatch.invalidateResolutionForStore();
			reloadPageLists( registry );
		},

	/**
	 * Saves the pages pinned for everyone (administrators). The sidebar shows
	 * the new order at once; a failed save reloads the tree.
	 *
	 * @param pinned Page IDs, in order.
	 */
	setPinnedForEveryone:
		( pinned: number[] ) =>
		async ( { dispatch }: ThunkArgs ) => {
			dispatch( { type: 'SET_PINNED', pinned } );
			try {
				await apiFetch( {
					path: '/wp/v2/settings',
					method: 'POST',
					data: { tinta_settings: { pinned } },
				} );
			} catch ( error ) {
				dispatch.refreshTree();
				throw error;
			}
		},

	/**
	 * Pins a page for everyone, or unpins it (administrators).
	 *
	 * @param id Page ID.
	 */
	togglePinForEveryone:
		( id: number ) =>
		async ( { dispatch, select }: ThunkArgs ) => {
			const pinned = select.getPinnedForEveryone();

			await dispatch.setPinnedForEveryone(
				pinned.includes( id )
					? pinned.filter( ( pinnedId ) => pinnedId !== id )
					: [ ...pinned, id ]
			);
		},

	updatePage: ( id: number, changes: PageChanges ): Action => ( {
		type: 'UPDATE_PAGE',
		id,
		changes,
	} ),

	/**
	 * Creates a private page; the server puts it after its siblings.
	 *
	 * @param parent Parent page ID, or 0 for the top level.
	 * @return The new page's ID.
	 */
	createPage:
		( parent = 0 ) =>
		async ( { dispatch, registry }: ThunkArgs ): Promise< number > => {
			const record = await registry
				.dispatch( coreStore )
				.saveEntityRecord(
					'postType',
					POST_TYPE,
					{ title: '', status: 'private', parent },
					{ throwOnError: true }
				);

			dispatch( {
				type: 'ADD_PAGE',
				page: {
					id: record.id,
					parent,
					title: '',
					icon: '',
					subpages: 0,
					database: false,
				},
			} );

			return record.id;
		},

	/**
	 * Moves a page and its subpages to the trash.
	 *
	 * @param id Page ID.
	 */
	trashPage:
		( id: number ) =>
		async ( { dispatch, select, registry }: ThunkArgs ) => {
			const parent = select.getPage( id )?.parent ?? 0;

			await registry
				.dispatch( coreStore )
				.deleteEntityRecord(
					'postType',
					POST_TYPE,
					id,
					{},
					{ throwOnError: true }
				);

			dispatch( { type: 'REMOVE_PAGE', id } );
			dispatch.reloadLevels( [ parent ] );
		},

	/**
	 * Moves a page in the tree at once, then on the server; then reloads the
	 * levels it left and joined.
	 *
	 * @param id       Page ID.
	 * @param parent   New parent, or 0 for the top level.
	 * @param position Position among the new siblings; leave it out for last.
	 */
	movePage:
		( id: number, parent: number, position?: number ) =>
		async ( { dispatch, select, registry }: ThunkArgs ) => {
			const from = select.getPage( id )?.parent ?? 0;

			dispatch( { type: 'MOVE_PAGE', id, parent, position } );
			try {
				await apiFetch( {
					path: `/tinta/v1/docs/${ id }/move`,
					method: 'POST',
					data: { parent, position },
				} );
			} finally {
				dispatch.reloadLevels( [ from, parent ], [ id ] );
				reloadPageLists( registry );
			}
		},

	/**
	 * Reloads the loaded levels among some parents, and some pages.
	 *
	 * @param parents Parents whose levels to reload.
	 * @param pages   Pages to reload too.
	 */
	reloadLevels:
		( parents: number[], pages: number[] = [] ) =>
		( { dispatch, select }: ThunkArgs ) => {
			const loaded = [ ...new Set( parents ) ].filter(
				( parent ) => !! select.getLevel( parent )
			);

			if ( loaded.length || pages.length ) {
				return dispatch.loadLevels( loaded, { pages } );
			}
		},

	/**
	 * Renames a page in the tree at once, then on the server; reloads if that fails.
	 *
	 * @param id    Page ID.
	 * @param title New title.
	 */
	renamePage:
		( id: number, title: string ) =>
		async ( { dispatch, select, registry }: ThunkArgs ) => {
			dispatch( { type: 'UPDATE_PAGE', id, changes: { title } } );
			try {
				await registry
					.dispatch( coreStore )
					.saveEntityRecord(
						'postType',
						POST_TYPE,
						{ id, title },
						{ throwOnError: true }
					);
			} catch ( error ) {
				dispatch.reloadLevels(
					[ select.getPage( id )?.parent ?? 0 ],
					[ id ]
				);
				throw error;
			}
		},

	/**
	 * Changes a page in the tree at once, then saves fields of its record;
	 * reloads it if that fails.
	 *
	 * @param id      Page ID.
	 * @param changes Changes the tree shows.
	 * @param record  Fields to save.
	 */
	savePage:
		(
			id: number,
			changes: PageChanges,
			record: Record< string, unknown >
		) =>
		async ( { dispatch, select, registry }: ThunkArgs ) => {
			dispatch( { type: 'UPDATE_PAGE', id, changes } );
			try {
				await registry
					.dispatch( coreStore )
					.saveEntityRecord(
						'postType',
						POST_TYPE,
						{ id, ...record },
						{ throwOnError: true }
					);
			} catch ( error ) {
				dispatch.reloadLevels(
					[ select.getPage( id )?.parent ?? 0 ],
					[ id ]
				);
				throw error;
			}
		},

	/**
	 * Turns a page into a database with no properties yet, or a database back
	 * into a page; the tree follows once the server agrees, so the open page
	 * never shows the page as what it isn't yet.
	 *
	 * @param id         Page ID.
	 * @param isDatabase Whether it becomes a database.
	 */
	setDatabase:
		( id: number, isDatabase: boolean ) =>
		async ( { dispatch, registry }: ThunkArgs ) => {
			await registry.dispatch( coreStore ).saveEntityRecord(
				'postType',
				POST_TYPE,
				{
					id,
					meta: {
						[ DATABASE_META ]: isDatabase
							? { properties: [] }
							: null,
					},
				},
				{ throwOnError: true }
			);

			dispatch( {
				type: 'UPDATE_PAGE',
				id,
				changes: { database: isDatabase },
			} );
		},

	/**
	 * Reads the tree again, after restoring or deleting from the trash, or importing.
	 *
	 * @param pageId Open page, to keep its branch.
	 */
	refreshPages:
		( pageId = 0 ) =>
		( { dispatch }: ThunkArgs ) =>
			dispatch.refreshTree( pageId ),
};

/**
 * Applies an action to the tree.
 *
 * @param state  Current state.
 * @param action Action.
 */
function reducer( state: TreeState = EMPTY_TREE, action: Action ): TreeState {
	switch ( action.type ) {
		case 'RECEIVE_TREE':
			return receiveTree( state, action.tree, action.mode );
		case 'SET_PINNED':
			return { ...state, pinned: action.pinned };
		case 'ADD_PAGE':
			return addPage( state, action.page );
		case 'REMOVE_PAGE':
			return removePage( state, action.id );
		case 'MOVE_PAGE':
			return movePage( state, action.id, action.parent, action.position );
		case 'UPDATE_PAGE': {
			const page = state.pages[ action.id ];

			return page
				? {
						...state,
						pages: {
							...state.pages,
							[ action.id ]: { ...page, ...action.changes },
						},
					}
				: state;
		}
	}

	return state;
}

const selectors = {
	getGeneration: ( state: TreeState ): number | null => state.generation,
	getPinnedForEveryone: ( state: TreeState ): number[] => state.pinned,
	getPage: ( state: TreeState, id: number ): TreePage | undefined =>
		state.pages[ id ],
	getPagesById: ( state: TreeState ): Record< number, TreePage > =>
		state.pages,
	getLevel: ( state: TreeState, parent: number ): Level | undefined =>
		state.levels[ parent ],
	getLoadedParents: createSelector(
		( state: TreeState ): number[] =>
			Object.keys( state.levels ).map( Number ),
		( state: TreeState ) => [ state.levels ]
	),

	/**
	 * The loaded pages right inside a page, in order; null until the level loads.
	 */
	getChildren: createSelector(
		( state: TreeState, parent: number ): TreePage[] | null =>
			state.levels[ parent ]?.ids
				.map( ( id ) => state.pages[ id ] )
				.filter( ( page ) => page?.parent === parent ) ?? null,
		( state: TreeState, parent: number ) => [
			state.levels[ parent ],
			state.pages,
		]
	),

	/**
	 * A page and the pages it's inside, from the top; empty until it loads.
	 */
	getTrail: createSelector(
		( state: TreeState, id: number ): TreePage[] =>
			trailOf( id, state.pages ),
		( state: TreeState ) => [ state.pages ]
	),

	hasTrail: ( state: TreeState, id: number ): boolean =>
		trailOf( id, state.pages )[ 0 ]?.parent === 0,
};

/**
 * Loads a level of the tree the first time it's asked for.
 */
const levelResolver = Object.assign(
	( parent: number ) =>
		async ( { dispatch, select, resolveSelect }: ThunkArgs ) => {
			await resolveSelect.getGeneration();
			if ( ! select.getLevel( parent ) ) {
				await dispatch.loadLevels( [ parent ] );
			}
		},
	{
		isFulfilled: ( state: TreeState, parent: number ) =>
			parent in state.levels,
	}
);

const resolvers = {
	getGeneration: Object.assign(
		() =>
			async ( { dispatch }: ThunkArgs ) => {
				const tree = await apiFetch< TreeResponse >( {
					path: openPath( config.pageId ),
				} );

				dispatch( actions.receiveTree( tree, 'replace' ) );
			},
		{
			isFulfilled: ( state: TreeState ) => state.generation !== null,
		}
	),

	getLevel: levelResolver,
	getChildren: levelResolver,

	getTrail: Object.assign(
		( id: number ) =>
			async ( { dispatch, select, resolveSelect }: ThunkArgs ) => {
				await resolveSelect.getGeneration();
				if ( ! select.hasTrail( id ) ) {
					await dispatch.loadLevels( [], { pages: [ id ] } );
				}
			},
		{
			isFulfilled: ( state: TreeState, id: number ) =>
				! id || selectors.hasTrail( state, id ),
		}
	),
};

export const store = createReduxStore( 'tinta/workspace', {
	reducer,
	actions,
	selectors,
	resolvers,
} );

register( store );
