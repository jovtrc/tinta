/**
 * Finds pages by title on the server (`tinta/v1/pages/search`), with the
 * titles of the pages each one is inside, a moment after typing stops.
 */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { __ } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';

export interface FoundPage {
	id: number;
	parent: number;
	title: string;
	icon: string;
	path: string[];
}

interface SearchOptions {
	moving?: number;
	perPage?: number;
	enabled?: boolean;
}

const DELAY = 200;

/**
 * Pages found for the text typed.
 *
 * @param search          Text typed; empty lists the top level.
 * @param options         Options.
 * @param options.moving  Page being moved: leaves out where it can't go.
 * @param options.perPage Most pages to return.
 * @param options.enabled Whether to search at all.
 */
export function usePageSearch(
	search: string,
	{ moving = 0, perPage = 20, enabled = true }: SearchOptions = {}
) {
	const [ found, setFound ] = useState< {
		path: string;
		pages: FoundPage[];
	} | null >( null );
	const path = addQueryArgs( '/tinta/v1/pages/search', {
		search: search.trim() || undefined,
		moving: moving || undefined,
		per_page: perPage,
	} );

	useEffect( () => {
		if ( ! enabled ) {
			return;
		}

		const controller = new AbortController();
		const timer = window.setTimeout( () => {
			apiFetch< FoundPage[] >( { path, signal: controller.signal } )
				.then( ( pages ) => setFound( { path, pages } ) )
				.catch( () => undefined );
		}, DELAY );

		return () => {
			window.clearTimeout( timer );
			controller.abort();
		};
	}, [ path, enabled ] );

	return {
		pages: enabled && found?.path === path ? found.pages : [],
		isLoading: enabled && found?.path !== path,
	};
}

/**
 * A page's title as text, or "Untitled".
 *
 * @param page       Page.
 * @param page.title Raw title.
 */
export function titleOf( page: { title: string } ): string {
	return decodeEntities( page.title ) || __( 'Untitled', 'tinta' );
}

/**
 * "Parent › Page", so pages with the same title can be told apart.
 *
 * @param page Page found.
 */
export function pathLabel( page: FoundPage ): string {
	return [
		...page.path.map( ( title ) => titleOf( { title } ) ),
		titleOf( page ),
	].join( ' › ' );
}
