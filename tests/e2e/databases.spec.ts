/**
 * Databases: a page whose subpages are its rows, with properties they fill in.
 */
import { expect, test } from '@wordpress/e2e-test-utils-playwright';

import {
	createDatabase,
	createPage,
	deleteAllPages,
	getPage,
	setSetupDone,
	sidebarLink,
} from './utils';

interface DatabaseMeta {
	_tinta_database: { properties: Array< { id: string; name: string } > };
	_tinta_values: Record< string, unknown >;
}

test.beforeEach( async ( { requestUtils } ) => {
	await setSetupDone( requestUtils, true );
	await deleteAllPages( requestUtils );
} );

test( 'turns a page into a database whose pages fill in its properties', async ( {
	admin,
	editor,
	page,
	requestUtils,
} ) => {
	const tasks = await createPage( requestUtils, 'Tasks' );
	const login = await createPage( requestUtils, 'Fix the login', tasks );
	await admin.visitAdminPage( 'admin.php', `page=tinta&doc=${ tasks }` );

	await expect(
		page.getByRole( 'button', { name: 'Expand “Tasks”' } )
	).toBeVisible();
	await sidebarLink( page, 'Tasks' ).click( { button: 'right' } );
	await page.getByRole( 'menuitem', { name: 'Turn into database' } ).click();

	const rows = page.getByRole( 'table', { name: 'Pages in “Tasks”' } );
	await expect( rows.getByRole( 'link' ) ).toHaveText( [ 'Fix the login' ] );
	await expect(
		page.getByRole( 'button', { name: 'Expand “Tasks”' } )
	).toBeHidden();

	await page
		.getByRole( 'button', { name: 'Properties', exact: true } )
		.click();
	const dialog = page.getByRole( 'dialog', {
		name: 'Properties of “Tasks”',
	} );
	await dialog.getByRole( 'button', { name: 'Add property' } ).click();
	await dialog
		.getByRole( 'textbox', { name: 'Property name' } )
		.last()
		.fill( 'Status' );
	await dialog
		.getByRole( 'combobox', { name: 'Type' } )
		.last()
		.selectOption( 'status' );
	await dialog.getByRole( 'button', { name: 'Add property' } ).click();
	await dialog
		.getByRole( 'textbox', { name: 'Property name' } )
		.last()
		.fill( 'Estimate' );
	await dialog
		.getByRole( 'combobox', { name: 'Type' } )
		.last()
		.selectOption( 'number' );
	await dialog.getByRole( 'button', { name: 'Save' } ).click();

	await expect( dialog ).toBeHidden();
	await expect( rows.getByRole( 'columnheader' ) ).toHaveText( [
		'Title',
		'Status',
		'Estimate',
	] );
	const schema = (
		( await getPage( requestUtils, tasks ) ).meta as unknown as DatabaseMeta
	 )._tinta_database;
	expect( schema.properties.map( ( { id } ) => id ) ).toEqual( [
		'status',
		'estimate',
	] );

	await rows.getByRole( 'link', { name: 'Fix the login' } ).click();
	await editor.canvas
		.getByRole( 'button', { name: 'Status: Empty' } )
		.click();
	await page.getByRole( 'menuitemradio', { name: 'In progress' } ).click();
	await expect(
		editor.canvas.getByRole( 'button', { name: 'Status: In progress' } )
	).toBeVisible();
	await editor.canvas
		.getByRole( 'spinbutton', { name: 'Estimate' } )
		.fill( '3' );
	await editor.canvas
		.getByRole( 'spinbutton', { name: 'Estimate' } )
		.press( 'Enter' );

	await expect
		.poll(
			async () =>
				(
					( await getPage( requestUtils, login ) )
						.meta as unknown as DatabaseMeta
				 )._tinta_values
		)
		.toEqual( { status: 2, estimate: 3 } );

	await page
		.getByRole( 'navigation', { name: 'Breadcrumbs' } )
		.getByRole( 'link', { name: 'Tasks' } )
		.click();
	await expect( rows.getByRole( 'cell' ) ).toHaveText( [
		'In progress',
		'3',
	] );
	await page
		.locator( 'main' )
		.getByRole( 'button', { name: 'New page' } )
		.click();
	await expect( page ).not.toHaveURL( new RegExp( `doc=${ tasks }` ) );
	await editor.canvas
		.getByRole( 'textbox', { name: 'Untitled' } )
		.fill( 'Write the docs' );
	await expect
		.poll( async () => {
			const id = Number(
				new URL( page.url() ).searchParams.get( 'doc' )
			);
			const row = await getPage( requestUtils, id );

			return [ row.parent, row.title.raw ];
		} )
		.toEqual( [ tasks, 'Write the docs' ] );
	await expect(
		editor.canvas.getByRole( 'button', { name: 'Status: Empty' } )
	).toBeVisible();
} );

test( 'turns a database back into a page', async ( {
	admin,
	editor,
	page,
	requestUtils,
} ) => {
	const tasks = await createPage( requestUtils, 'Tasks' );
	await createPage( requestUtils, 'Fix the login', tasks );
	await requestUtils.rest( {
		method: 'POST',
		path: `/wp/v2/tinta-docs/${ tasks }`,
		data: { meta: { _tinta_database: { properties: [] } } },
	} );
	await admin.visitAdminPage( 'admin.php', `page=tinta&doc=${ tasks }` );

	await expect(
		page.getByRole( 'table', { name: 'Pages in “Tasks”' } )
	).toBeVisible();
	await page.getByRole( 'button', { name: 'Page actions' } ).click();
	await page.getByRole( 'menuitem', { name: 'Turn into page' } ).click();
	await page
		.getByRole( 'dialog', { name: 'Turn into a page?' } )
		.getByRole( 'button', { name: 'Turn into page' } )
		.click();

	await expect(
		editor.canvas.getByRole( 'textbox', { name: 'Untitled' } )
	).toHaveText( 'Tasks' );
	await page.getByRole( 'button', { name: 'Expand “Tasks”' } ).click();
	await expect( sidebarLink( page, 'Fix the login' ) ).toBeVisible();
	expect(
		(
			( await getPage( requestUtils, tasks ) )
				.meta as unknown as DatabaseMeta
		 )._tinta_database.properties
	).toBeUndefined();
} );

test( 'fills in the properties of a database inside another', async ( {
	admin,
	page,
	requestUtils,
} ) => {
	const projects = await createPage( requestUtils, 'Projects' );
	const website = await createPage( requestUtils, 'Website', projects );
	const save = ( id: number, properties: object[] ) =>
		requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/tinta-docs/${ id }`,
			data: { meta: { _tinta_database: { properties } } },
		} );
	await save( projects, [ { name: 'Status', type: 'status' } ] );
	await save( website, [] );
	await admin.visitAdminPage( 'admin.php', `page=tinta&doc=${ website }` );

	await page.getByRole( 'button', { name: 'Status: Empty' } ).click();
	await page.getByRole( 'menuitemradio', { name: 'Done' } ).click();

	await expect(
		page.getByRole( 'button', { name: 'Status: Done' } )
	).toBeVisible();
	const { meta } = await getPage( requestUtils, website );
	expect( ( meta as unknown as DatabaseMeta )._tinta_values ).toEqual( {
		status: 3,
	} );
} );

test( 'sorts a database by its columns, a page at a time', async ( {
	admin,
	page,
	requestUtils,
} ) => {
	const titles = Array.from(
		{ length: 51 },
		( _, index ) => `Task ${ String( index + 1 ).padStart( 2, '0' ) }`
	);
	const tasks = await createDatabase(
		requestUtils,
		'Tasks',
		[ { name: 'Estimate', type: 'number' } ],
		titles.map( ( title, index ) => ( {
			title,
			values: index < 50 ? { estimate: 50 - index } : {},
		} ) )
	);
	await admin.visitAdminPage( 'admin.php', `page=tinta&doc=${ tasks }` );

	const table = page.getByRole( 'table', { name: 'Pages in “Tasks”' } );
	const rows = table.getByRole( 'rowheader' );
	const next = page.getByRole( 'button', { name: 'Next page' } );
	await expect( rows ).toHaveText( titles.slice( 0, 50 ) );
	await expect( page.getByText( '1–50 of 51' ) ).toBeVisible();
	await next.click();
	await expect( rows ).toHaveText( [ 'Task 51' ] );

	const estimate = table.getByRole( 'columnheader', { name: 'Estimate' } );
	await estimate.getByRole( 'button' ).click();
	await expect( rows ).toHaveText( titles.slice( 0, 50 ).reverse() );
	await expect( estimate ).toHaveAttribute( 'aria-sort', 'ascending' );
	await next.click();
	await expect( rows ).toHaveText( [ 'Task 51' ] );

	await estimate.getByRole( 'button' ).click();
	await expect( rows.first() ).toHaveText( 'Task 01' );
	await expect( estimate ).toHaveAttribute( 'aria-sort', 'descending' );

	const title = table.getByRole( 'columnheader', { name: 'Title' } );
	await title.getByRole( 'button' ).click();
	await title.getByRole( 'button' ).click();
	await expect( rows.first() ).toHaveText( 'Task 51' );
	await title.getByRole( 'button' ).click();
	await expect( rows.first() ).toHaveText( 'Task 01' );
	await expect( title ).toHaveAttribute( 'aria-sort', 'none' );
} );

test( 'drops a row moved out of its database', async ( {
	admin,
	page,
	requestUtils,
} ) => {
	const tasks = await createDatabase(
		requestUtils,
		'Tasks',
		[],
		[ { title: 'Fix the login' }, { title: 'Write the docs' } ]
	);
	await createPage( requestUtils, 'Handbook' );
	await admin.visitAdminPage( 'admin.php', `page=tinta&doc=${ tasks }` );

	const rows = page
		.getByRole( 'table', { name: 'Pages in “Tasks”' } )
		.getByRole( 'rowheader' );
	await expect( rows ).toHaveText( [ 'Fix the login', 'Write the docs' ] );
	await rows.getByRole( 'link', { name: 'Fix the login' } ).click();
	await page.getByRole( 'button', { name: 'Page actions' } ).click();
	await page.getByRole( 'menuitem', { name: 'Move to…' } ).click();
	await page
		.getByRole( 'combobox', { name: 'Move inside' } )
		.fill( 'Handbook' );
	await page.getByRole( 'option', { name: 'Handbook' } ).click();
	await page
		.getByRole( 'dialog' )
		.getByRole( 'button', { name: 'Move', exact: true } )
		.click();
	await expect( page.getByRole( 'dialog' ) ).toBeHidden();

	await sidebarLink( page, 'Tasks' ).click();
	await expect( rows ).toHaveText( [ 'Write the docs' ] );
} );
