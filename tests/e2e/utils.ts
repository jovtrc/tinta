/**
 * Helpers shared by the e2e tests: pages and settings through the REST API.
 */
import type { RequestUtils } from '@wordpress/e2e-test-utils-playwright';

/**
 * Password for the users these tests create on the disposable Playground site.
 */
export const TEST_PASSWORD = 'tinta-e2e-password';

/**
 * The disposable Playground site's administrator, whom the e2e test utils log
 * in as.
 */
export const ADMIN = { username: 'admin', password: 'password' };

export interface PageRecord {
	id: number;
	parent: number;
	status: string;
	meta: { _tinta_icon: string };
	content: { raw: string };
	title: { raw: string };
}

/**
 * Reads a page through the REST API.
 *
 * @param requestUtils REST helpers.
 * @param pageId       Page ID.
 */
export function getPage( requestUtils: RequestUtils, pageId: number ) {
	return requestUtils.rest< PageRecord >( {
		path: `/wp/v2/tinta-docs/${ pageId }`,
		params: { context: 'edit' },
	} );
}

/**
 * A page link in the sidebar's page tree.
 *
 * @param page  Playwright page.
 * @param title Page title.
 */
export function sidebarLink(
	page: import( '@playwright/test' ).Page,
	title: string
) {
	return page
		.getByRole( 'list', { name: 'Pages' } )
		.getByRole( 'link', { name: title } );
}

/**
 * Creates a private page through the REST API.
 *
 * @param requestUtils REST helpers.
 * @param title        Page title.
 * @param parent       Parent page ID.
 * @return The page ID.
 */
export async function createPage(
	requestUtils: RequestUtils,
	title: string,
	parent = 0
): Promise< number > {
	const record = await requestUtils.rest< PageRecord >( {
		method: 'POST',
		path: '/wp/v2/tinta-docs',
		data: { title, status: 'private', parent },
	} );

	return record.id;
}

/**
 * Creates a database with rows, in the order given.
 *
 * @param requestUtils REST helpers.
 * @param title        Database title.
 * @param properties   Its properties.
 * @param rows         Each row's title and values.
 * @return The database's page ID.
 */
export async function createDatabase(
	requestUtils: RequestUtils,
	title: string,
	properties: object[],
	rows: Array< { title: string; values?: object } > = []
): Promise< number > {
	const id = await createPage( requestUtils, title );

	await requestUtils.rest( {
		method: 'POST',
		path: `/wp/v2/tinta-docs/${ id }`,
		data: { meta: { _tinta_database: { properties } } },
	} );
	await requestUtils.batchRest(
		rows.map( ( row, index ) => ( {
			method: 'POST',
			path: '/wp/v2/tinta-docs',
			body: {
				title: row.title,
				status: 'private',
				parent: id,
				menu_order: index,
				meta: { _tinta_values: row.values ?? {} },
			},
		} ) )
	);

	return id;
}

/**
 * Deletes every page, trashed ones included.
 *
 * @param requestUtils REST helpers.
 */
export async function deleteAllPages( requestUtils: RequestUtils ) {
	for (;;) {
		const pages = await requestUtils.rest< PageRecord[] >( {
			path: '/wp/v2/tinta-docs',
			params: { status: 'private,trash', per_page: 100, context: 'edit' },
		} );

		if ( ! pages.length ) {
			return;
		}

		await Promise.all(
			pages.map( ( { id } ) =>
				requestUtils.rest( {
					method: 'DELETE',
					path: `/wp/v2/tinta-docs/${ id }`,
					params: { force: true },
				} )
			)
		);
	}
}

/**
 * Creates many private pages inside a page, in batches, in the order given.
 *
 * @param requestUtils REST helpers.
 * @param titles       Page titles.
 * @param parent       Parent page ID.
 */
export async function createPages(
	requestUtils: RequestUtils,
	titles: string[],
	parent: number
) {
	await requestUtils.batchRest(
		titles.map( ( title, index ) => ( {
			method: 'POST',
			path: '/wp/v2/tinta-docs',
			body: { title, status: 'private', parent, menu_order: index },
		} ) )
	);
}

/**
 * Marks the setup wizard as done, or not yet done.
 *
 * @param requestUtils REST helpers.
 * @param done         Whether setup is done.
 */
export async function setSetupDone(
	requestUtils: RequestUtils,
	done: boolean
) {
	await requestUtils.rest( {
		method: 'POST',
		path: '/wp/v2/settings',
		data: { tinta_settings: { setup_done: done } },
	} );
}

/**
 * Publishes a post anyone can see.
 *
 * @param requestUtils REST helpers.
 * @param title        Post title.
 * @return The post's ID.
 */
export async function publishPost( requestUtils: RequestUtils, title: string ) {
	const post = await requestUtils.rest< { id: number } >( {
		method: 'POST',
		path: '/wp/v2/posts',
		data: { title, status: 'publish' },
	} );

	return post.id;
}

/**
 * Deletes a post for good.
 *
 * @param requestUtils REST helpers.
 * @param id           Post ID.
 */
export async function deletePost( requestUtils: RequestUtils, id: number ) {
	await requestUtils.rest( {
		method: 'DELETE',
		path: `/wp/v2/posts/${ id }`,
		params: { force: true },
	} );
}
