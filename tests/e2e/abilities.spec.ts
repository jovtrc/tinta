/**
 * Abilities, as AI clients run them, and the editor showing what they change.
 */
import {
	expect,
	type RequestUtils,
	test,
} from '@wordpress/e2e-test-utils-playwright';

import {
	createPage,
	deleteAllPages,
	getPage,
	setSetupDone,
	sidebarLink,
} from './utils';

interface PageSummary {
	id: number;
	path: string;
}

test.beforeEach( async ( { requestUtils } ) => {
	await setSetupDone( requestUtils, true );
	await deleteAllPages( requestUtils );
} );

test( 'finds, reads, creates, changes and moves pages', async ( {
	requestUtils,
} ) => {
	const handbook = await createPage( requestUtils, 'Handbook' );
	const created = await runAbility< PageSummary >(
		requestUtils,
		'create-page',
		{ title: 'Decisions', icon: '🧭', content: '## Today\n\n- We ship' }
	);
	await runAbility( requestUtils, 'append-to-page', {
		id: created.id,
		content: 'Agreed by **everyone**',
	} );
	const moved = await runAbility< PageSummary >( requestUtils, 'move-page', {
		id: created.id,
		parent: handbook,
	} );
	expect( moved.path ).toBe( 'Handbook / Decisions' );

	const found = await readAbility< { pages: PageSummary[] } >(
		requestUtils,
		'find-pages',
		{ search: 'everyone', inside: handbook }
	);
	expect( found.pages.map( ( { id } ) => id ) ).toEqual( [ created.id ] );

	const page = await readAbility< { content: string } >(
		requestUtils,
		'get-page',
		{ id: created.id }
	);
	expect( page.content.trim() ).toBe(
		'## Today\n\n- We ship\n\nAgreed by **everyone**'
	);
} );

test( 'opens the latest version of a page changed while you were on another', async ( {
	admin,
	editor,
	page,
	requestUtils,
} ) => {
	const plan = await createPage( requestUtils, 'Plan' );
	await runAbility( requestUtils, 'update-page', {
		id: plan,
		content: 'First version',
	} );
	await createPage( requestUtils, 'Other' );
	await admin.visitAdminPage( 'admin.php', `page=tinta&doc=${ plan }` );
	await expect( editor.canvas.getByText( 'First version' ) ).toBeVisible();

	await sidebarLink( page, 'Other' ).click();
	await expect( editor.canvas.getByText( 'First version' ) ).toBeHidden();
	await runAbility( requestUtils, 'update-page', {
		id: plan,
		content: 'Second version',
	} );
	await sidebarLink( page, 'Plan' ).click();

	await editor.canvas.getByText( 'Second version' ).click();
	await page.keyboard.press( 'End' );
	await page.keyboard.type( ', edited' );
	await expect
		.poll( async () => ( await getPage( requestUtils, plan ) ).content.raw )
		.toContain( '<p>Second version, edited</p>' );
} );

test( 'shows what your AI client changes on the open page', async ( {
	admin,
	editor,
	page,
	requestUtils,
} ) => {
	const log = await createPage( requestUtils, 'Log' );
	await admin.visitAdminPage( 'admin.php', `page=tinta&doc=${ log }` );
	await expect(
		editor.canvas.getByRole( 'textbox', { name: 'Untitled' } )
	).toBeVisible();

	await runAbility( requestUtils, 'append-to-page', {
		id: log,
		content: 'Added from outside',
	} );
	await page.evaluate( () =>
		(
			window as unknown as {
				wp: { heartbeat: { connectNow: () => void } };
			}
		 ).wp.heartbeat.connectNow()
	);

	await editor.canvas.getByText( 'Added from outside' ).click();
	await page.keyboard.press( 'End' );
	await page.keyboard.type( ', then here' );
	await expect
		.poll( async () => ( await getPage( requestUtils, log ) ).content.raw )
		.toContain( '<p>Added from outside, then here</p>' );
} );

/**
 * Runs an ability that writes.
 *
 * @param requestUtils REST helpers.
 * @param name         Ability, without "tinta/".
 * @param input        Input.
 */
function runAbility< Result >(
	requestUtils: RequestUtils,
	name: string,
	input: object
) {
	return requestUtils.rest< Result >( {
		method: 'POST',
		path: `/wp-abilities/v1/abilities/tinta/${ name }/run`,
		data: { input },
	} );
}

/**
 * Runs an ability that reads; its input goes in the URL.
 *
 * @param requestUtils REST helpers.
 * @param name         Ability, without "tinta/".
 * @param input        Input.
 */
function readAbility< Result >(
	requestUtils: RequestUtils,
	name: string,
	input: Record< string, string | number >
) {
	return requestUtils.rest< Result >( {
		path: `/wp-abilities/v1/abilities/tinta/${ name }/run`,
		params: Object.fromEntries(
			Object.entries( input ).map( ( [ key, value ] ) => [
				`input[${ key }]`,
				value,
			] )
		),
	} );
}
