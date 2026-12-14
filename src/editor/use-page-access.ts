/**
 * Whether the user edits a page (holding its lock) or only reads it.
 * The lock request doubles as the permission check: users who can't edit get a 403.
 */
import apiFetch from '@wordpress/api-fetch';
import { useRegistry } from '@wordpress/data';
import { useEffect, useState } from '@wordpress/element';

import { loadOutsideChanges } from './outside-changes';

export interface PageLock {
	isLocked: boolean;
	user?: { name: string; avatar: string } | null;
	activePostLock?: string | null;
	modified?: string;
	postLockUtils?: { nonce: string; unlockNonce: string; ajaxUrl: string };
}

export type PageAccess =
	| { mode: 'loading' }
	| { mode: 'read-only' }
	| { mode: 'edit'; lock: PageLock };

/**
 * Takes the page's lock while the page is open and releases it on leaving.
 * Editing starts from the latest version: the lock's answer says when the page
 * last changed, and nobody else changes it from then on.
 *
 * @param pageId Page ID.
 */
export function usePageAccess( pageId: number ): PageAccess {
	const registry = useRegistry();
	const [ access, setAccess ] = useState< PageAccess >( { mode: 'loading' } );

	useEffect( () => {
		const path = `/tinta/v1/docs/${ pageId }/lock`;
		let isOpen = true;

		apiFetch< PageLock >( { path, method: 'POST' } )
			.then( async ( lock ) => {
				await loadOutsideChanges( registry, pageId, lock.modified );

				if ( isOpen ) {
					setAccess( { mode: 'edit', lock } );
				}
			} )
			.catch( ( error ) => {
				if ( isOpen ) {
					setAccess(
						error?.data?.status === 403
							? { mode: 'read-only' }
							: { mode: 'edit', lock: { isLocked: false } }
					);
				}
			} );

		return () => {
			isOpen = false;
			apiFetch( { path, method: 'DELETE' } ).catch( () => undefined );
		};
	}, [ pageId, registry ] );

	return access;
}
