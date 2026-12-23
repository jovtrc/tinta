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
	TEST_PASSWORD,
} from './utils';

interface DatabaseMeta {
	_tinta_database: { properties: Array< { id: string; name: string } > };
	_tinta_values: Record< string, unknown >;
	_tinta_views: Record< string, { name: string } >;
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

test( 'filters a database and saves the filters as a view', async ( {
	admin,
	page,
	requestUtils,
} ) => {
	const tasks = await createDatabase(
		requestUtils,
		'Tasks',
		[
			{ name: 'Status', type: 'status' },
			{ name: 'Due', type: 'date' },
			{ name: 'Notes', type: 'text' },
		],
		[
			{
				title: 'Fix the login',
				values: { status: 'Done', due: '2020-01-01' },
			},
			{
				title: 'Write the docs',
				values: { status: 'In progress', due: '2020-01-02' },
			},
			{ title: 'Plan the launch', values: { notes: 'Ask the team' } },
		]
	);
	await admin.visitAdminPage( 'admin.php', `page=tinta&doc=${ tasks }` );

	const rows = page
		.getByRole( 'table', { name: 'Pages in “Tasks”' } )
		.getByRole( 'rowheader' );
	const views = page.getByRole( 'group', { name: 'Views' } );
	const addFilter = async ( property: string ) => {
		await page
			.getByRole( 'button', { name: 'Filter', exact: true } )
			.click();
		await page.getByRole( 'menuitem', { name: property } ).click();
	};
	await expect( rows ).toHaveCount( 3 );

	await addFilter( 'Status' );
	await expect( rows ).toHaveCount( 3 );
	await page
		.getByRole( 'combobox', { name: 'Status' } )
		.selectOption( 'is_not' );
	await page.getByRole( 'checkbox', { name: 'Done' } ).check();
	await expect( rows ).toHaveText( [ 'Write the docs', 'Plan the launch' ] );
	await page.keyboard.press( 'Escape' );

	await addFilter( 'Due' );
	await expect(
		page.getByText( 'No pages match the filters.' )
	).toBeVisible();
	await page
		.getByRole( 'combobox', { name: 'Due' } )
		.selectOption( 'before' );
	await expect( rows ).toHaveText( [ 'Write the docs' ] );
	await page.keyboard.press( 'Escape' );

	await views.getByRole( 'button', { name: 'New view' } ).click();
	await page.getByRole( 'textbox', { name: 'Name' } ).fill( 'Late' );
	await page.getByRole( 'button', { name: 'Create' } ).click();
	await expect(
		views.getByRole( 'button', { name: 'Late' } )
	).toHaveAttribute( 'aria-current', 'true' );
	await expect( page.getByRole( 'button', { name: 'Reset' } ) ).toBeHidden();

	await views.getByRole( 'button', { name: 'All pages' } ).click();
	await expect( rows ).toHaveCount( 3 );

	await views.getByRole( 'button', { name: 'Late' } ).click();
	const { meta } = await getPage( requestUtils, tasks );
	const [ late ] = Object.keys(
		( meta as unknown as DatabaseMeta )._tinta_views
	);
	await expect
		.poll( async () => {
			const user = await requestUtils.rest< {
				tinta_prefs: { views: Record< number, string > };
			} >( { path: '/wp/v2/users/me', params: { context: 'edit' } } );

			return user.tinta_prefs.views[ tasks ];
		} )
		.toBe( late );
	await page.reload();
	await expect( rows ).toHaveText( [ 'Write the docs' ] );
	await expect(
		page.getByRole( 'list', { name: 'Filters' } ).getByRole( 'listitem' )
	).toHaveText( [ 'Status is not Done', 'Due is before Today' ] );
} );

test( 'keeps changes to a view until they are saved or reset', async ( {
	admin,
	page,
	requestUtils,
} ) => {
	const tasks = await createDatabase(
		requestUtils,
		'Tasks',
		[ { name: 'Notes', type: 'text' } ],
		[
			{ title: 'Fix the login', values: { notes: 'Ask Ana' } },
			{ title: 'Write the docs', values: { notes: 'Ask the <b>team' } },
		]
	);
	await admin.visitAdminPage( 'admin.php', `page=tinta&doc=${ tasks }` );
	await expect( page.getByText( 'Ask the <b>team' ) ).toBeVisible();

	const rows = page
		.getByRole( 'table', { name: 'Pages in “Tasks”' } )
		.getByRole( 'rowheader' );
	const reset = page.getByRole( 'button', { name: 'Reset' } );
	const chip = page.getByRole( 'button', {
		name: 'Notes contains ana',
		exact: true,
	} );
	await page.getByRole( 'button', { name: 'Filter', exact: true } ).click();
	await page.getByRole( 'menuitem', { name: 'Notes' } ).click();
	await page.getByRole( 'textbox', { name: 'Text' } ).fill( 'ana' );
	await expect( rows ).toHaveText( [ 'Fix the login' ] );
	await page.keyboard.press( 'Escape' );

	await rows.getByRole( 'link', { name: 'Fix the login' } ).click();
	await page
		.getByRole( 'navigation', { name: 'Breadcrumbs' } )
		.getByRole( 'link', { name: 'Tasks' } )
		.click();
	await expect( chip ).toBeVisible();
	await expect( rows ).toHaveText( [ 'Fix the login' ] );

	await reset.click();
	await expect( chip ).toBeHidden();
	await expect( rows ).toHaveCount( 2 );

	const title = page.getByRole( 'columnheader', { name: 'Title' } );
	await title.getByRole( 'button' ).click();
	await title.getByRole( 'button' ).click();
	await expect( rows ).toHaveText( [ 'Write the docs', 'Fix the login' ] );
	await page.getByRole( 'button', { name: 'Save for everyone' } ).click();
	await expect( reset ).toBeHidden();
	await page.reload();
	await expect( title ).toHaveAttribute( 'aria-sort', 'descending' );
	await expect( rows ).toHaveText( [ 'Write the docs', 'Fix the login' ] );
} );

test( 'renames and deletes a view', async ( { admin, page, requestUtils } ) => {
	const tasks = await createDatabase(
		requestUtils,
		'Tasks',
		[],
		[ { title: 'Fix the login' } ]
	);
	await requestUtils.rest( {
		method: 'POST',
		path: `/wp/v2/tinta-docs/${ tasks }`,
		data: { meta: { _tinta_views: { v1: { name: 'Mine' } } } },
	} );
	await admin.visitAdminPage( 'admin.php', `page=tinta&doc=${ tasks }` );

	const views = page.getByRole( 'group', { name: 'Views' } );
	const options = views.getByRole( 'button', { name: 'View options' } );
	await options.click();
	await expect(
		page.getByRole( 'menuitem', { name: 'Delete view' } )
	).toBeHidden();
	await page.keyboard.press( 'Escape' );

	await views.getByRole( 'button', { name: 'Mine' } ).click();
	await options.click();
	await page.getByRole( 'menuitem', { name: 'Edit view' } ).click();
	await page.getByRole( 'textbox', { name: 'Name' } ).fill( 'Ours' );
	await page.getByRole( 'button', { name: 'Save', exact: true } ).click();
	const ours = views.getByRole( 'button', { name: 'Ours' } );
	await expect( ours ).toHaveAttribute( 'aria-current', 'true' );

	await options.click();
	await page.getByRole( 'menuitem', { name: 'Delete view' } ).click();
	await expect( ours ).toBeHidden();
	await expect(
		views.getByRole( 'button', { name: 'All pages' } )
	).toHaveAttribute( 'aria-current', 'true' );
	await page.getByRole( 'button', { name: 'Undo' } ).click();
	await expect( ours ).toHaveAttribute( 'aria-current', 'true' );
} );

test( 'lets viewers filter without saving', async ( {
	browser,
	requestUtils,
} ) => {
	await requestUtils.deleteAllUsers();
	await requestUtils.createUser( {
		username: 'vera',
		email: 'vera@example.com',
		password: TEST_PASSWORD,
		roles: [ 'tinta_viewer' ],
	} );
	const tasks = await createDatabase(
		requestUtils,
		'Tasks',
		[ { name: 'Urgent', type: 'checkbox' } ],
		[
			{ title: 'Fix the login', values: { urgent: true } },
			{ title: 'Write the docs' },
		]
	);
	const context = await browser.newContext( {
		baseURL: requestUtils.baseURL,
	} );
	await context.request.post( '/wp-login.php', {
		failOnStatusCode: true,
		form: { log: 'vera', pwd: TEST_PASSWORD },
	} );
	const page = await context.newPage();
	await page.goto( `/wp-admin/admin.php?page=tinta&doc=${ tasks }` );

	await page.getByRole( 'button', { name: 'Filter', exact: true } ).click();
	await page.getByRole( 'menuitem', { name: 'Urgent' } ).click();

	await expect(
		page
			.getByRole( 'table', { name: 'Pages in “Tasks”' } )
			.getByRole( 'rowheader' )
	).toHaveText( [ 'Fix the login' ] );
	await expect( page.getByRole( 'button', { name: 'Reset' } ) ).toBeVisible();
	await expect(
		page.getByRole( 'button', { name: 'Save for everyone' } )
	).toHaveCount( 0 );
	await expect(
		page.getByRole( 'button', { name: 'New view' } )
	).toHaveCount( 0 );
	await context.close();
} );

test( 'moves cards between the columns of a board', async ( {
	admin,
	page,
	requestUtils,
} ) => {
	const tasks = await createDatabase(
		requestUtils,
		'Tasks',
		[
			{ name: 'Status', type: 'status' },
			{ name: 'Estimate', type: 'number' },
		],
		[
			{ title: 'Fix the login', values: { estimate: 3 } },
			{ title: 'Write the docs', values: { status: 'Not started' } },
			{ title: 'Plan the launch', values: { status: 'Done' } },
		]
	);
	await admin.visitAdminPage( 'admin.php', `page=tinta&doc=${ tasks }` );

	await page.getByRole( 'button', { name: 'New view' } ).click();
	await page.getByRole( 'textbox', { name: 'Name' } ).fill( 'Board' );
	await page
		.getByRole( 'combobox', { name: 'Layout' } )
		.selectOption( 'board' );
	await page.getByRole( 'button', { name: 'Create' } ).click();

	const column = ( name: string ) =>
		page
			.getByRole( 'group', { name: 'Pages in “Tasks”' } )
			.getByRole( 'region', { name } );
	const cards = ( name: string ) => column( name ).getByRole( 'link' );
	const values = async () => {
		const rows = await requestUtils.rest<
			Array< { title: { raw: string }; meta: DatabaseMeta } >
		>( {
			path: '/wp/v2/tinta-docs',
			params: { parent: tasks, status: 'private', context: 'edit' },
		} );

		return Object.fromEntries(
			rows.map( ( { title, meta } ) => [
				title.raw,
				meta._tinta_values.status ?? null,
			] )
		);
	};
	await expect( cards( 'No Status' ) ).toHaveText( [ 'Fix the login' ] );
	await expect( cards( 'Not started' ) ).toHaveText( [ 'Write the docs' ] );
	await expect( cards( 'In progress' ) ).toHaveCount( 0 );
	await column( 'Done' ).scrollIntoViewIfNeeded();
	await expect( cards( 'Done' ) ).toHaveText( [ 'Plan the launch' ] );

	await page.getByRole( 'button', { name: 'Move “Fix the login”' } ).click();
	await page.getByRole( 'menuitemradio', { name: 'In progress' } ).click();
	await expect( cards( 'In progress' ) ).toHaveText( [ 'Fix the login' ] );
	await expect( cards( 'In progress' ) ).toBeFocused();
	await expect( cards( 'No Status' ) ).toHaveCount( 0 );
	await expect( column( 'In progress' ).getByRole( 'heading' ) ).toHaveText(
		'In progress1'
	);

	const from = ( await cards( 'Not started' ).boundingBox() )!;
	const to = ( await column( 'In progress' ).boundingBox() )!;
	await page.mouse.move( from.x + 20, from.y + 10 );
	await page.mouse.down();
	await page.mouse.move( from.x + 40, from.y + 20, { steps: 5 } );
	await page.mouse.move( to.x + 100, to.y + 100, { steps: 10 } );
	await page.mouse.up();
	await expect( cards( 'Not started' ) ).toHaveCount( 0 );
	await expect( cards( 'In progress' ) ).toHaveText( [
		'Fix the login',
		'Write the docs',
	] );
	await expect.poll( values ).toEqual( {
		'Fix the login': 2,
		'Write the docs': 2,
		'Plan the launch': 3,
	} );

	const login = Number(
		new URL(
			( await cards( 'In progress' ).first().getAttribute( 'href' ) )!,
			page.url()
		).searchParams.get( 'doc' )
	);
	await requestUtils.rest( {
		method: 'POST',
		path: `/wp/v2/tinta-docs/${ login }`,
		data: { meta: { _tinta_values: { status: 'Not started' } } },
	} );
	await page.getByRole( 'button', { name: 'Move “Write the docs”' } ).click();
	await page.getByRole( 'menuitemradio', { name: 'Not started' } ).click();
	await expect( cards( 'In progress' ) ).toHaveCount( 0 );
	await expect( cards( 'Not started' ) ).toHaveText( [
		'Fix the login',
		'Write the docs',
	] );

	await page.getByRole( 'button', { name: 'Sort', exact: true } ).click();
	await page.getByRole( 'menuitemradio', { name: 'Title' } ).click();
	await page.getByRole( 'menuitemradio', { name: 'Descending' } ).click();
	await expect( cards( 'Not started' ) ).toHaveText( [
		'Write the docs',
		'Fix the login',
	] );
} );

test( 'loads the cards of a column a part at a time', async ( {
	admin,
	page,
	requestUtils,
} ) => {
	const titles = Array.from(
		{ length: 21 },
		( _, index ) => `Task ${ String( index + 1 ).padStart( 2, '0' ) }`
	);
	const tasks = await createDatabase(
		requestUtils,
		'Tasks',
		[ { name: 'Status', type: 'status' } ],
		titles.map( ( title ) => ( { title } ) )
	);
	await requestUtils.rest( {
		method: 'POST',
		path: `/wp/v2/tinta-docs/${ tasks }`,
		data: {
			meta: {
				_tinta_views: {
					default: {
						name: 'All pages',
						layout: 'board',
						group_by: 'status',
					},
				},
			},
		},
	} );
	await admin.visitAdminPage( 'admin.php', `page=tinta&doc=${ tasks }` );

	const cards = page
		.getByRole( 'region', { name: 'No Status' } )
		.getByRole( 'link' );
	await expect( cards ).toHaveText( titles.slice( 0, 20 ) );
	await page.getByRole( 'button', { name: 'Show 1 more page' } ).click();
	await expect( cards ).toHaveText( titles );
} );
