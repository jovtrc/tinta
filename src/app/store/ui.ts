/**
 * `tinta/ui` store: the open workspace dialog, the page menu opened with a
 * right click, whether the sidebar shows (hidden on wide screens, open as a
 * drawer on small ones), the page just created, whose title gets focus, and
 * the unsaved changes to databases' views.
 */
import { createReduxStore, register } from '@wordpress/data';

import type { View } from '../../databases/views';
import type { PageList } from '../sidebar/use-order-moves';

export type DialogName =
	| 'import'
	| 'move'
	| 'move-to-trash'
	| 'profile'
	| 'properties'
	| 'rename'
	| 'settings'
	| 'setup'
	| 'trash'
	| 'turn-into-page';

export interface Dialog {
	name: DialogName;
	pageId: number;
}

export interface ContextMenu {
	pageId: number;
	x: number;
	y: number;
	list: PageList;
}

/**
 * What's different on screen from a saved view, and the page of rows.
 */
export interface ViewDraft {
	changes: Partial< View >;
	page: number;
}

interface State {
	dialog: Dialog | null;
	contextMenu: ContextMenu | null;
	isSidebarHidden: boolean;
	isDrawerOpen: boolean;
	newPageId: number;
	viewDrafts: Record< string, ViewDraft | null >;
}

type Action =
	| { type: 'OPEN_DIALOG'; dialog: Dialog | null }
	| { type: 'OPEN_CONTEXT_MENU'; contextMenu: ContextMenu | null }
	| { type: 'SET_SIDEBAR_HIDDEN'; isHidden: boolean }
	| { type: 'SET_DRAWER_OPEN'; isOpen: boolean }
	| { type: 'SET_NEW_PAGE'; pageId: number }
	| { type: 'SET_VIEW_DRAFT'; key: string; draft: ViewDraft | null };

const actions = {
	/**
	 * Opens a dialog, for a page when it acts on one.
	 *
	 * @param name   Dialog.
	 * @param pageId Page it acts on.
	 */
	openDialog: ( name: DialogName, pageId = 0 ): Action => ( {
		type: 'OPEN_DIALOG',
		dialog: { name, pageId },
	} ),

	closeDialog: (): Action => ( { type: 'OPEN_DIALOG', dialog: null } ),

	/**
	 * Opens a page's menu at the pointer.
	 *
	 * @param pageId Page ID.
	 * @param x      Pointer's distance from the window's left edge.
	 * @param y      Pointer's distance from the window's top edge.
	 * @param list   The sidebar list the page is in.
	 */
	openContextMenu: (
		pageId: number,
		x: number,
		y: number,
		list: PageList = 'tree'
	): Action => ( {
		type: 'OPEN_CONTEXT_MENU',
		contextMenu: { pageId, x, y, list },
	} ),

	closeContextMenu: (): Action => ( {
		type: 'OPEN_CONTEXT_MENU',
		contextMenu: null,
	} ),

	setSidebarHidden: ( isHidden: boolean ): Action => ( {
		type: 'SET_SIDEBAR_HIDDEN',
		isHidden,
	} ),

	setDrawerOpen: ( isOpen: boolean ): Action => ( {
		type: 'SET_DRAWER_OPEN',
		isOpen,
	} ),

	/**
	 * Marks the page just created, or clears the mark with 0.
	 *
	 * @param pageId Page ID.
	 */
	setNewPage: ( pageId: number ): Action => ( {
		type: 'SET_NEW_PAGE',
		pageId,
	} ),

	/**
	 * Keeps the unsaved changes to a view, or drops them with null.
	 *
	 * @param key   Database and view.
	 * @param draft Changes.
	 */
	setViewDraft: ( key: string, draft: ViewDraft | null ): Action => ( {
		type: 'SET_VIEW_DRAFT',
		key,
		draft,
	} ),
};

/**
 * Applies an action.
 *
 * @param state  Current state.
 * @param action Action.
 */
function reducer(
	state: State = {
		dialog: null,
		contextMenu: null,
		isSidebarHidden: false,
		isDrawerOpen: false,
		newPageId: 0,
		viewDrafts: {},
	},
	action: Action
): State {
	switch ( action.type ) {
		case 'OPEN_DIALOG':
			return { ...state, dialog: action.dialog };
		case 'OPEN_CONTEXT_MENU':
			return { ...state, contextMenu: action.contextMenu };
		case 'SET_SIDEBAR_HIDDEN':
			return { ...state, isSidebarHidden: action.isHidden };
		case 'SET_DRAWER_OPEN':
			return { ...state, isDrawerOpen: action.isOpen };
		case 'SET_NEW_PAGE':
			return { ...state, newPageId: action.pageId };
		case 'SET_VIEW_DRAFT':
			return {
				...state,
				viewDrafts: {
					...state.viewDrafts,
					[ action.key ]: action.draft,
				},
			};
	}

	return state;
}

const selectors = {
	getDialog: ( state: State ) => state.dialog,
	getContextMenu: ( state: State ) => state.contextMenu,
	isSidebarHidden: ( state: State ) => state.isSidebarHidden,
	isDrawerOpen: ( state: State ) => state.isDrawerOpen,
	getNewPageId: ( state: State ) => state.newPageId,
	getViewDraft: ( state: State, key: string ) =>
		state.viewDrafts[ key ] ?? null,
};

export const store = createReduxStore( 'tinta/ui', {
	reducer,
	actions,
	selectors,
} );

register( store );
