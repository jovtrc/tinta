/**
 * The view open on a database: which one, what's changed on screen since it
 * was saved, and the actions on it. Changes are the person's own until saved
 * for everyone; they last until the screen reloads, so opening a page and
 * coming back finds the database as it was left.
 */
import { store as coreStore } from '@wordpress/core-data';
import { useDispatch, useSelect } from '@wordpress/data';
import { useMemo } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';

import { POST_TYPE } from '../app/config';
import { store as prefsStore } from '../app/store/prefs';
import { store as uiStore } from '../app/store/ui';
import type { Property } from './schema';
import { recordArgs } from './use-definition';
import {
	complete,
	DEFAULT_VIEW,
	fitting,
	viewsOf,
	VIEWS_META,
	type Condition,
	type Sort,
	type View,
} from './views';

/**
 * What a view is besides its filters and sort.
 */
export type ViewSettings = Pick< View, 'name' | 'layout' | 'group_by' >;

export interface OpenView {
	views: Record< string, View >;
	id: string;
	view: View;
	page: number;
	isChanged: boolean;
	open: ( id: string ) => void;
	setFilters: ( filters: Condition[] ) => void;
	setSort: ( sort?: Sort ) => void;
	setPage: ( page: number ) => void;
	reset: () => void;
	save: () => Promise< void >;
	create: ( settings: ViewSettings ) => Promise< void >;
	edit: ( settings: ViewSettings ) => Promise< void >;
	remove: () => Promise< void >;
}

/**
 * The open view and its actions.
 *
 * @param databaseId Database page ID.
 * @param properties The database's properties.
 */
export function useView(
	databaseId: number,
	properties: Property[]
): OpenView {
	const meta = useSelect(
		( select ) =>
			(
				select( coreStore ).getEntityRecord(
					...recordArgs( databaseId )
				) as { meta?: object } | undefined
			 )?.meta,
		[ databaseId ]
	);
	const lastId = useSelect(
		( select ) => select( prefsStore ).getPrefs().views[ databaseId ],
		[ databaseId ]
	);
	const views = useMemo( () => viewsOf( meta ), [ meta ] );
	const id = views[ lastId ] ? lastId : DEFAULT_VIEW;
	const draftKey = `${ databaseId }/${ id }`;
	const draft = useSelect(
		( select ) => select( uiStore ).getViewDraft( draftKey ),
		[ draftKey ]
	);
	const { setViewDraft } = useDispatch( uiStore );
	const { openView } = useDispatch( prefsStore );
	const { saveEntityRecord } = useDispatch( coreStore );
	const { createErrorNotice, createSuccessNotice } =
		useDispatch( noticesStore );

	const saved = useMemo(
		() => fitting( views[ id ], properties ),
		[ views, id, properties ]
	);
	const view = useMemo(
		() => fitting( { ...saved, ...draft?.changes }, properties ),
		[ saved, draft, properties ]
	);

	const change = ( changes: Partial< View > ) =>
		setViewDraft( draftKey, {
			page: 1,
			changes: { ...draft?.changes, ...changes },
		} );

	const write = ( viewId: string, changed: View | null ) =>
		saveEntityRecord(
			'postType',
			POST_TYPE,
			{
				id: databaseId,
				meta: { [ VIEWS_META ]: { [ viewId ]: changed } },
			},
			{ throwOnError: true }
		);

	const attempt = async ( action: () => Promise< unknown > ) => {
		try {
			await action();
		} catch ( error ) {
			createErrorNotice(
				( error as { message?: string } )?.message ||
					__( 'The view could not be saved.', 'tinta' ),
				{ type: 'snackbar' }
			);
		}
	};

	const onScreen = { ...view, filters: complete( view.filters ) };

	return {
		views,
		id,
		view,
		page: draft?.page ?? 1,
		isChanged: ! isSame( onScreen, saved ),
		open: ( viewId ) => openView( databaseId, viewId ),
		setFilters: ( filters ) => change( { filters } ),
		setSort: ( sort ) => change( { sort } ),
		setPage: ( page ) =>
			setViewDraft( draftKey, { changes: {}, ...draft, page } ),
		reset: () => setViewDraft( draftKey, null ),
		save: () =>
			attempt( async () => {
				await write( id, onScreen );
				setViewDraft( draftKey, null );
			} ),
		create: ( settings ) =>
			attempt( async () => {
				const newId = `v${ Math.random().toString( 36 ).slice( 2, 12 ) }`;
				await write( newId, { ...onScreen, ...settings } );
				setViewDraft( draftKey, null );
				openView( databaseId, newId );
			} ),
		edit: ( settings ) =>
			attempt( () =>
				write( id, {
					...saved,
					filters: complete( saved.filters ),
					...settings,
				} )
			),
		remove: () =>
			attempt( async () => {
				await write( id, null );
				openView( databaseId, DEFAULT_VIEW );
				createSuccessNotice( __( 'View deleted.', 'tinta' ), {
					type: 'snackbar',
					actions: [
						{
							label: __( 'Undo', 'tinta' ),
							onClick: () =>
								attempt( async () => {
									await write( id, {
										...saved,
										filters: complete( saved.filters ),
									} );
									openView( databaseId, id );
								} ),
						},
					],
				} );
			} ),
	};
}

/**
 * Whether two views show the same pages in the same order.
 *
 * @param one     A view.
 * @param another Another.
 */
function isSame( one: View, another: View ): boolean {
	const parts = ( { filters, sort }: View ) =>
		JSON.stringify( [
			complete( filters ).map( ( { property, operator, value } ) => [
				property,
				operator,
				value,
			] ),
			sort?.by,
			sort?.order,
		] );

	return parts( one ) === parts( another );
}
