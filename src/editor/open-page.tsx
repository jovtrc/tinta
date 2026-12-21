/**
 * The open page: a database's page, or the editor for users who can edit
 * the page and a reader for the rest. The app remounts it per page (`key`),
 * so every page starts fresh.
 */
import { useSelect } from '@wordpress/data';

import { store as workspaceStore } from '../app/store';
import { DatabaseView } from '../databases/database-view';
import { LoadingPage, MissingPage } from './page-message';
import { PageEditor } from './page-editor';
import { PageView } from './page-view';
import { usePageAccess } from './use-page-access';
import { usePageRecord } from './use-page-record';

/**
 * Waits for the tree to say whether the page is a database: a database's
 * page shows its rows and takes no lock. A page the tree doesn't have, or
 * couldn't load, opens as a page, which says what went wrong.
 *
 * @param props        Props.
 * @param props.pageId Page ID.
 */
export function OpenPage( { pageId }: { pageId: number } ) {
	const { isDatabase, isKnown } = useSelect(
		( select ) => {
			const {
				getPage,
				getTrail,
				hasFinishedResolution,
				hasResolutionFailed,
			} = select( workspaceStore );
			getTrail( pageId );
			const page = getPage( pageId );

			return {
				isDatabase: !! page?.database,
				isKnown:
					!! page ||
					hasFinishedResolution( 'getTrail', [ pageId ] ) ||
					hasResolutionFailed( 'getTrail', [ pageId ] ),
			};
		},
		[ pageId ]
	);

	if ( ! isKnown ) {
		return <LoadingPage />;
	}

	return isDatabase ? (
		<DatabaseView pageId={ pageId } />
	) : (
		<PageOpener pageId={ pageId } />
	);
}

/**
 * Picks the editor or the reader once the page's lock answers.
 * The editable record loads at the same time, so switching pages stays quick.
 *
 * @param props        Props.
 * @param props.pageId Page ID.
 */
function PageOpener( { pageId }: { pageId: number } ) {
	const access = usePageAccess( pageId );
	const { page, isMissing } = usePageRecord( pageId, 'edit' );

	if ( access.mode === 'read-only' ) {
		return <PageView pageId={ pageId } />;
	}

	if ( isMissing ) {
		return <MissingPage />;
	}

	if ( access.mode === 'loading' || ! page ) {
		return <LoadingPage />;
	}

	return <PageEditor page={ page } lock={ access.lock } />;
}
