/**
 * The people a person property can name: who can edit pages
 * (`tinta/v1/people`), loaded once per screen.
 */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';

export interface Person {
	id: number;
	name: string;
	avatar: string;
}

let request: Promise< Person[] > | null = null;

/**
 * The people, by name; empty until they load or if they can't.
 *
 * @param isNeeded Whether to load them.
 */
export function usePeople( isNeeded = true ): Person[] {
	const [ people, setPeople ] = useState< Person[] >( [] );

	useEffect( () => {
		if ( ! isNeeded ) {
			return;
		}

		let isMounted = true;

		request ??= apiFetch< Person[] >( { path: '/tinta/v1/people' } ).catch(
			() => {
				request = null;

				return [];
			}
		);
		request.then( ( list ) => isMounted && setPeople( list ) );

		return () => {
			isMounted = false;
		};
	}, [ isNeeded ] );

	return people;
}
