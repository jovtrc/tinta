/**
 * The workspace screen: creating, saving and switching pages.
 */
import {
	expect,
	RequestUtils,
	test,
} from '@wordpress/e2e-test-utils-playwright';

import {
	ADMIN,
	createPage,
	createPages,
	deleteAllPages,
	deletePost,
	getPage,
	type PageRecord,
	publishPost,
	setSetupDone,
	sidebarLink,
	TEST_PASSWORD,
} from './utils';

/**
 * The setup wizard opens on an administrator's first visit; tests other than
 * its own start with setup done.
 */
test.beforeEach( async ( { requestUtils } ) => {
	await setSetupDone( requestUtils, true );
} );

test.describe( 'Workspace', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await deleteAllPages( requestUtils );
		await requestUtils.deleteAllUsers();
	} );

	test( 'creates a private page and saves it while typing', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=tinta' );
		await page
			.getByRole( 'button', { name: 'Create the first page' } )
			.click();
		await editor.canvas
			.getByRole( 'textbox', { name: 'Untitled' } )
			.fill( 'Roadmap' );

		await expect( sidebarLink( page, 'Roadmap' ) ).toBeVisible();

		const pageId = Number(
			new URL( page.url() ).searchParams.get( 'doc' )
		);

		await expect
			.poll(
				async () => ( await getPage( requestUtils, pageId ) ).title.raw
			)
			.toBe( 'Roadmap' );
		expect( ( await getPage( requestUtils, pageId ) ).status ).toBe(
			'private'
		);
		await expect(
			page.getByText( 'Saved', { exact: true } )
		).toBeVisible();
	} );

	test( 'opens pages in place, with back and forward', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const handbook = await createPage( requestUtils, 'Handbook' );
		const roadmap = await createPage( requestUtils, 'Roadmap' );
		const title = editor.canvas.getByRole( 'textbox', {
			name: 'Untitled',
		} );

		await admin.visitAdminPage(
			'admin.php',
			`page=tinta&doc=${ handbook }`
		);
		await expect( title ).toHaveText( 'Handbook' );
		await page.evaluate( () => {
			( window as unknown as Record< string, boolean > ).tintaLoaded =
				true;
		} );

		await sidebarLink( page, 'Roadmap' ).click();
		await expect( page ).toHaveURL( new RegExp( `doc=${ roadmap }` ) );
		await expect( title ).toHaveText( 'Roadmap' );

		await page.goBack();
		await expect( title ).toHaveText( 'Handbook' );

		const isSameDocument = await page.evaluate(
			() => ( window as unknown as Record< string, boolean > ).tintaLoaded
		);
		expect( isSameDocument ).toBe( true );
	} );

	test( 'shows where the page sits, and opens its parents', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const handbook = await createPage( requestUtils, 'Handbook' );
		const onboarding = await createPage(
			requestUtils,
			'Onboarding',
			handbook
		);
		await admin.visitAdminPage(
			'admin.php',
			`page=tinta&doc=${ onboarding }`
		);

		const breadcrumbs = page.getByRole( 'navigation', {
			name: 'Breadcrumbs',
		} );
		await expect( breadcrumbs.getByRole( 'listitem' ) ).toHaveText( [
			'Handbook',
			'Onboarding',
		] );
		await breadcrumbs.getByRole( 'link', { name: 'Handbook' } ).click();

		await expect( page ).toHaveURL( new RegExp( `doc=${ handbook }` ) );
		await expect(
			editor.canvas.getByRole( 'textbox', { name: 'Untitled' } )
		).toHaveText( 'Handbook' );
	} );

	test( 'loads each branch when it opens, a hundred pages at a time', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const archive = await createPage( requestUtils, 'Archive' );
		await createPages(
			requestUtils,
			Array.from(
				{ length: 102 },
				( _, index ) =>
					`Note ${ String( index + 1 ).padStart( 3, '0' ) }`
			),
			archive
		);
		await admin.visitAdminPage( 'admin.php', 'page=tinta' );
		await expect( sidebarLink( page, 'Archive' ) ).toBeVisible();
		await expect( sidebarLink( page, 'Note 001' ) ).toHaveCount( 0 );

		await page.getByRole( 'button', { name: 'Expand “Archive”' } ).click();
		await expect( sidebarLink( page, 'Note 100' ) ).toBeVisible();
		await expect( sidebarLink( page, 'Note 101' ) ).toHaveCount( 0 );

		await page.getByRole( 'button', { name: 'Show 2 more pages' } ).click();
		await expect( sidebarLink( page, 'Note 102' ) ).toBeVisible();
		await expect(
			page.getByRole( 'button', { name: /more page/ } )
		).toHaveCount( 0 );
	} );

	test( 'shows pages other people create, on the next Heartbeat', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await createPage( requestUtils, 'Handbook' );
		await admin.visitAdminPage( 'admin.php', 'page=tinta' );
		await expect( sidebarLink( page, 'Handbook' ) ).toBeVisible();

		await createPage( requestUtils, 'Created elsewhere' );
		await page.evaluate( () =>
			(
				window as unknown as {
					wp: { heartbeat: { connectNow: () => void } };
				}
			 ).wp.heartbeat.connectNow()
		);

		await expect( sidebarLink( page, 'Created elsewhere' ) ).toBeVisible();
	} );

	test( 'finds and opens pages from the command palette', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const handbook = await createPage( requestUtils, 'Handbook' );
		const onboarding = await createPage(
			requestUtils,
			'Onboarding',
			handbook
		);
		await admin.visitAdminPage(
			'admin.php',
			`page=tinta&doc=${ handbook }`
		);

		await page.keyboard.press( 'ControlOrMeta+k' );
		await page.keyboard.type( 'onboard' );
		await page
			.getByRole( 'option', { name: 'Onboarding (Handbook)' } )
			.click();

		await expect( page ).toHaveURL( new RegExp( `doc=${ onboarding }` ) );
		await expect(
			editor.canvas.getByRole( 'textbox', { name: 'Untitled' } )
		).toHaveText( 'Onboarding' );
	} );

	test( 'sets a page icon from the list or any emoji', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const handbook = await createPage( requestUtils, 'Handbook' );
		const icon = async () =>
			( await getPage( requestUtils, handbook ) ).meta._tinta_icon;
		await admin.visitAdminPage(
			'admin.php',
			`page=tinta&doc=${ handbook }`
		);

		await editor.canvas.getByRole( 'button', { name: 'Add icon' } ).click();
		await page
			.getByRole( 'searchbox', { name: 'Filter emoji' } )
			.fill( 'rocket' );
		await page.getByRole( 'option', { name: 'rocket launch' } ).click();
		await expect.poll( icon ).toBe( '🚀' );

		await editor.canvas
			.getByRole( 'button', { name: 'Change icon' } )
			.click();
		await page
			.getByRole( 'searchbox', { name: 'Filter emoji' } )
			.fill( '🦄' );
		await page.getByRole( 'button', { name: 'Use 🦄' } ).click();
		await expect.poll( icon ).toBe( '🦄' );
	} );

	test( 'keeps edits made right before switching pages', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const handbook = await createPage( requestUtils, 'Handbook' );
		await createPage( requestUtils, 'Roadmap' );

		await admin.visitAdminPage(
			'admin.php',
			`page=tinta&doc=${ handbook }`
		);
		await editor.canvas
			.getByRole( 'textbox', { name: 'Untitled' } )
			.fill( 'Team handbook' );
		await sidebarLink( page, 'Roadmap' ).click();

		await expect
			.poll(
				async () =>
					( await getPage( requestUtils, handbook ) ).title.raw
			)
			.toBe( 'Team handbook' );
	} );

	test( 'keeps edits made while the login expired', async ( {
		admin,
		context,
		editor,
		page,
		requestUtils,
	} ) => {
		const handbook = await createPage( requestUtils, 'Handbook' );
		const content = async () =>
			( await getPage( requestUtils, handbook ) ).content.raw;

		await admin.visitAdminPage(
			'admin.php',
			`page=tinta&doc=${ handbook }`
		);
		await startTyping( editor );
		await page.keyboard.type( 'Written before.' );
		await expect.poll( content ).toContain( 'Written before.' );

		await context.clearCookies();
		await page.keyboard.type( ' Written while logged out.' );
		await page.evaluate( () =>
			(
				window as unknown as {
					wp: { heartbeat: { connectNow: () => void } };
				}
			 ).wp.heartbeat.connectNow()
		);

		const login = page.frameLocator( '#wp-auth-check-form iframe' );
		await login
			.getByRole( 'textbox', { name: 'Username or Email Address' } )
			.fill( ADMIN.username );
		await login
			.getByLabel( 'Password', { exact: true } )
			.fill( ADMIN.password );
		await login.getByRole( 'button', { name: 'Log In' } ).click();

		await expect( page.locator( '#wp-auth-check-wrap' ) ).toBeHidden();
		await expect
			.poll( content, { timeout: 35_000 } )
			.toContain( 'Written before. Written while logged out.' );
	} );
} );

test.describe( 'Page actions and trash', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await deleteAllPages( requestUtils );
	} );

	test( 'adds a page inside another', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const handbook = await createPage( requestUtils, 'Handbook' );
		await admin.visitAdminPage(
			'admin.php',
			`page=tinta&doc=${ handbook }`
		);

		await sidebarLink( page, 'Handbook' ).hover();
		await page
			.getByRole( 'button', { name: 'Add a page inside “Handbook”' } )
			.click();

		await expect( page ).not.toHaveURL( new RegExp( `doc=${ handbook }` ) );
		const pageId = Number(
			new URL( page.url() ).searchParams.get( 'doc' )
		);
		expect( ( await getPage( requestUtils, pageId ) ).parent ).toBe(
			handbook
		);
	} );

	test( 'renames and pins pages from their menu', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const handbook = await createPage( requestUtils, 'Handbook' );
		await admin.visitAdminPage(
			'admin.php',
			`page=tinta&doc=${ handbook }`
		);

		await sidebarLink( page, 'Handbook' ).click( { button: 'right' } );
		await page.getByRole( 'menuitem', { name: 'Rename' } ).click();
		await page
			.getByRole( 'textbox', { name: 'Title' } )
			.fill( 'Team handbook' );
		await page.keyboard.press( 'Enter' );

		await expect( sidebarLink( page, 'Team handbook' ) ).toBeVisible();
		await expect(
			editor.canvas.getByRole( 'textbox', { name: 'Untitled' } )
		).toHaveText( 'Team handbook' );
		await expect
			.poll(
				async () =>
					( await getPage( requestUtils, handbook ) ).title.raw
			)
			.toBe( 'Team handbook' );

		await page.getByRole( 'button', { name: 'Page actions' } ).click();
		await page
			.getByRole( 'menuitem', { name: 'Pin', exact: true } )
			.click();
		await expect(
			page
				.getByRole( 'list', { name: 'Pinned' } )
				.getByRole( 'link', { name: 'Team handbook' } )
		).toBeVisible();
	} );

	test( 'hides and shows the sidebar', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const handbook = await createPage( requestUtils, 'Handbook' );
		await admin.visitAdminPage(
			'admin.php',
			`page=tinta&doc=${ handbook }`
		);

		await page.getByRole( 'button', { name: 'Close sidebar' } ).click();
		await expect( sidebarLink( page, 'Handbook' ) ).toBeHidden();
		await page.getByRole( 'button', { name: 'Open sidebar' } ).click();
		await expect( sidebarLink( page, 'Handbook' ) ).toBeVisible();
	} );

	test( 'moves a page and its subpages to the trash, and restores them', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const handbook = await createPage( requestUtils, 'Handbook' );
		const onboarding = await createPage(
			requestUtils,
			'Onboarding',
			handbook
		);
		await createPage( requestUtils, 'Roadmap' );
		await admin.visitAdminPage(
			'admin.php',
			`page=tinta&doc=${ handbook }`
		);

		await sidebarLink( page, 'Handbook' ).hover();
		await page
			.getByRole( 'button', {
				name: 'Actions for “Handbook”',
				exact: true,
			} )
			.click();
		await page.getByRole( 'menuitem', { name: 'Move to trash' } ).click();
		await expect(
			page.getByText( '“Handbook” and its 1 subpage go to the trash.' )
		).toBeVisible();
		await page
			.getByRole( 'dialog' )
			.getByRole( 'button', { name: 'Move to trash' } )
			.click();

		await expect( sidebarLink( page, 'Handbook' ) ).toHaveCount( 0 );
		await expect( sidebarLink( page, 'Roadmap' ) ).toHaveAttribute(
			'aria-current',
			'page'
		);
		expect( ( await getPage( requestUtils, onboarding ) ).status ).toBe(
			'trash'
		);

		await page
			.getByRole( 'button', { name: 'Trash', exact: true } )
			.click();
		await page.getByRole( 'button', { name: 'Restore' } ).click();
		await expect( page.getByText( 'The trash is empty.' ) ).toBeVisible();
		await page.getByRole( 'button', { name: 'Close' } ).click();
		await expect( sidebarLink( page, 'Handbook' ) ).toBeVisible();
		expect( ( await getPage( requestUtils, onboarding ) ).status ).toBe(
			'private'
		);
	} );
} );

test.describe( 'Moving pages', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await deleteAllPages( requestUtils );
	} );

	test( 'moves pages by dragging them', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const handbook = await createPage( requestUtils, 'Handbook' );
		const roadmap = await createPage( requestUtils, 'Roadmap' );
		const ideas = await createPage( requestUtils, 'Ideas' );
		await admin.visitAdminPage( 'admin.php', `page=tinta&doc=${ ideas }` );

		await dragOnto( page, 'Roadmap', 'Handbook', 'inside' );
		await expect
			.poll(
				async () => ( await getPage( requestUtils, roadmap ) ).parent
			)
			.toBe( handbook );

		await dragOnto( page, 'Ideas', 'Handbook', 'before' );
		await expect
			.poll( () => topLevelTitles( requestUtils ) )
			.toEqual( [ 'Ideas', 'Handbook' ] );
	} );

	test( 'moves pages up and down from the menu', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const handbook = await createPage( requestUtils, 'Handbook' );
		await createPage( requestUtils, 'Roadmap' );
		await createPage( requestUtils, 'Ideas' );
		const [ first, second, last ] = await topLevelTitles( requestUtils );
		const actions = ( title: string ) =>
			page.getByRole( 'button', {
				name: `Actions for “${ title }”`,
				exact: true,
			} );
		await admin.visitAdminPage(
			'admin.php',
			`page=tinta&doc=${ handbook }`
		);

		await sidebarLink( page, first ).hover();
		await actions( first ).click();
		await expect(
			page.getByRole( 'menuitem', { name: 'Move up' } )
		).toHaveCount( 0 );
		await page.keyboard.press( 'Escape' );

		await sidebarLink( page, last ).focus();
		await page.keyboard.press( 'Tab' );
		await expect( actions( last ) ).toBeFocused();
		await page.keyboard.press( 'Enter' );
		await page
			.getByRole( 'menuitem', { name: 'Move up', exact: true } )
			.press( 'Enter' );

		await expect
			.poll( () => topLevelTitles( requestUtils ) )
			.toEqual( [ first, last, second ] );
	} );
} );

/**
 * Titles of the top-level pages, in order.
 *
 * @param requestUtils REST helpers.
 */
async function topLevelTitles( requestUtils: RequestUtils ) {
	const tree = await requestUtils.rest< {
		levels: { pages: number[] }[];
		pages: { id: number; title: string }[];
	} >( { path: '/tinta/v1/tree', params: { parents: 0 } } );

	const titles = new Map(
		tree.pages.map( ( { id, title } ) => [ id, title ] )
	);

	return tree.levels[ 0 ].pages.map( ( id ) => titles.get( id ) ?? '' );
}

/**
 * Drags a sidebar page onto another one, inside it or above it.
 *
 * @param page  Playwright page.
 * @param from  Title of the page to drag.
 * @param onto  Title of the target page.
 * @param where Drop inside the target, or above it.
 */
async function dragOnto(
	page: import( '@playwright/test' ).Page,
	from: string,
	onto: string,
	where: 'inside' | 'before'
) {
	const start = ( await sidebarLink( page, from ).boundingBox() )!;
	const end = ( await sidebarLink( page, onto ).boundingBox() )!;
	const startX = start.x + start.width / 2;
	const startY = start.y + start.height / 2;

	await page.mouse.move( startX, startY );
	await page.mouse.down();
	await page.mouse.move( startX, startY + 10, { steps: 5 } );
	await page.mouse.move(
		end.x + end.width / 2,
		where === 'inside' ? end.y + end.height / 2 : end.y + 2,
		{ steps: 10 }
	);
	await page.mouse.up();
}

test( 'moves a page with "Move to…"', async ( {
	admin,
	page,
	requestUtils,
} ) => {
	await deleteAllPages( requestUtils );
	const handbook = await createPage( requestUtils, 'Handbook' );
	const roadmap = await createPage( requestUtils, 'Roadmap' );
	await admin.visitAdminPage( 'admin.php', `page=tinta&doc=${ roadmap }` );

	await sidebarLink( page, 'Roadmap' ).hover();
	await page
		.getByRole( 'button', { name: 'Actions for “Roadmap”', exact: true } )
		.click();
	await page.getByRole( 'menuitem', { name: 'Move to…' } ).click();
	await page.getByRole( 'combobox', { name: 'Move inside' } ).fill( 'Hand' );
	await page.getByRole( 'option', { name: 'Handbook' } ).click();
	await page.getByRole( 'button', { name: 'Move', exact: true } ).click();

	await expect
		.poll( async () => ( await getPage( requestUtils, roadmap ) ).parent )
		.toBe( handbook );
} );

test.describe( 'Pinned, recent and expanded', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await deleteAllPages( requestUtils );
		await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/users/me',
			data: {
				tinta_prefs: {
					pinned: [],
					recent: [],
					expanded: [],
					emojis: [],
				},
			},
		} );
	} );

	test( 'reorders pinned pages by dragging them', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const handbook = await createPage( requestUtils, 'Handbook' );
		const roadmap = await createPage( requestUtils, 'Roadmap' );
		await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/users/me',
			data: { tinta_prefs: { pinned: [ handbook, roadmap ] } },
		} );
		await admin.visitAdminPage(
			'admin.php',
			`page=tinta&doc=${ handbook }`
		);

		const pinned = page.getByRole( 'list', { name: 'Pinned' } );
		await expect( pinned.getByRole( 'link' ) ).toHaveCount( 2 );
		const start = ( await pinned
			.getByRole( 'link', { name: 'Roadmap' } )
			.boundingBox() )!;
		const end = ( await pinned
			.getByRole( 'link', { name: 'Handbook' } )
			.boundingBox() )!;
		await page.mouse.move( start.x + 20, start.y + start.height / 2 );
		await page.mouse.down();
		await page.mouse.move( start.x + 20, start.y, { steps: 5 } );
		await page.mouse.move( end.x + 20, end.y + 2, { steps: 10 } );
		await page.mouse.up();

		await expect( pinned.getByRole( 'link' ) ).toHaveText( [
			'Roadmap',
			'Handbook',
		] );
		await expect( page ).toHaveURL( new RegExp( `doc=${ handbook }` ) );
		await expect
			.poll( async () => {
				const { tinta_prefs: prefs } = await requestUtils.rest< {
					tinta_prefs: { pinned: number[] };
				} >( {
					path: '/wp/v2/users/me',
					params: { context: 'edit' },
				} );
				return prefs.pinned;
			} )
			.toEqual( [ roadmap, handbook ] );
	} );

	test( 'reorders pinned pages from the menu', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const handbook = await createPage( requestUtils, 'Handbook' );
		const roadmap = await createPage( requestUtils, 'Roadmap' );
		await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/users/me',
			data: { tinta_prefs: { pinned: [ handbook, roadmap ] } },
		} );
		await admin.visitAdminPage(
			'admin.php',
			`page=tinta&doc=${ handbook }`
		);

		const pinned = page.getByRole( 'list', { name: 'Pinned' } );
		await pinned.getByRole( 'link', { name: 'Roadmap' } ).hover();
		await page
			.getByRole( 'button', { name: 'Actions for “Roadmap” in Pinned' } )
			.click();
		await expect(
			page.getByRole( 'menuitem', { name: 'Move down in Pinned' } )
		).toHaveCount( 0 );
		await page
			.getByRole( 'menuitem', { name: 'Move up in Pinned' } )
			.click();

		await expect( pinned.getByRole( 'link' ) ).toHaveText( [
			'Roadmap',
			'Handbook',
		] );
		await expect
			.poll( async () => {
				const { tinta_prefs: prefs } = await requestUtils.rest< {
					tinta_prefs: { pinned: number[] };
				} >( {
					path: '/wp/v2/users/me',
					params: { context: 'edit' },
				} );
				return prefs.pinned;
			} )
			.toEqual( [ roadmap, handbook ] );
	} );

	test( 'keeps pins, recent pages and expanded branches per user', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const handbook = await createPage( requestUtils, 'Handbook' );
		await createPage( requestUtils, 'Onboarding', handbook );
		const roadmap = await createPage( requestUtils, 'Roadmap' );
		await admin.visitAdminPage(
			'admin.php',
			`page=tinta&doc=${ roadmap }`
		);

		await sidebarLink( page, 'Handbook' ).click();
		const recent = page.getByRole( 'list', { name: 'Recent' } );
		await expect( recent.getByRole( 'link' ) ).toHaveText( [ 'Roadmap' ] );

		await sidebarLink( page, 'Roadmap' ).hover();
		await page
			.getByRole( 'button', {
				name: 'Actions for “Roadmap”',
				exact: true,
			} )
			.click();
		await page
			.getByRole( 'menuitem', { name: 'Pin', exact: true } )
			.click();
		await expect(
			page.getByRole( 'list', { name: 'Pinned' } ).getByRole( 'link' )
		).toHaveText( [ 'Roadmap' ] );
		await expect( recent ).toHaveCount( 0 );
		await page.getByRole( 'button', { name: 'Expand' } ).click();
		await expect( sidebarLink( page, 'Onboarding' ) ).toBeVisible();
		await expect
			.poll( async () => {
				const { tinta_prefs: prefs } = await requestUtils.rest< {
					tinta_prefs: { pinned: number[]; expanded: number[] };
				} >( {
					path: '/wp/v2/users/me',
					params: { context: 'edit' },
				} );
				return [ prefs.pinned, prefs.expanded ];
			} )
			.toEqual( [ [ roadmap ], [ handbook ] ] );

		await page.reload();
		await expect(
			page.getByRole( 'list', { name: 'Pinned' } ).getByRole( 'link' )
		).toHaveText( [ 'Roadmap' ] );
		await expect( sidebarLink( page, 'Onboarding' ) ).toBeVisible();
	} );
} );

test.describe( 'Pinned for everyone', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await deleteAllPages( requestUtils );
		await requestUtils.deleteAllUsers();
		await setPinnedForEveryone( requestUtils, [] );
	} );

	test.afterEach( async ( { requestUtils } ) => {
		await setPinnedForEveryone( requestUtils, [] );
	} );

	test( 'administrators pin pages for everyone', async ( {
		admin,
		browser,
		page,
		requestUtils,
	} ) => {
		await createPage( requestUtils, 'Handbook' );
		await createPage( requestUtils, 'Roadmap' );
		await requestUtils.createUser( {
			username: 'maria',
			email: 'maria@example.com',
			password: TEST_PASSWORD,
			roles: [ 'tinta_member' ],
		} );
		const shared = page.getByRole( 'list', {
			name: 'Pinned for everyone',
		} );

		await admin.visitAdminPage( 'admin.php', 'page=tinta' );
		await page
			.getByRole( 'button', {
				name: 'Actions for “Handbook”',
				exact: true,
			} )
			.click();
		await page
			.getByRole( 'menuitem', { name: 'Pin for everyone' } )
			.click();
		await expect(
			shared.getByRole( 'link', { name: 'Handbook' } )
		).toBeVisible();

		const context = await browser.newContext( {
			baseURL: requestUtils.baseURL,
		} );
		await context.request.post( '/wp-login.php', {
			failOnStatusCode: true,
			form: { log: 'maria', pwd: TEST_PASSWORD },
		} );
		const mariaPage = await context.newPage();
		await mariaPage.goto( '/wp-admin/admin.php?page=tinta' );
		await expect(
			mariaPage
				.getByRole( 'list', { name: 'Pinned for everyone' } )
				.getByRole( 'link', { name: 'Handbook' } )
		).toBeVisible();
		await mariaPage
			.getByRole( 'button', {
				name: 'Actions for “Handbook” in Pinned for everyone',
			} )
			.click();
		await expect(
			mariaPage.getByRole( 'menuitem', { name: 'Pin', exact: true } )
		).toBeVisible();
		await expect(
			mariaPage.getByRole( 'menuitem', { name: /for everyone/ } )
		).toHaveCount( 0 );
		await context.close();

		await page
			.getByRole( 'button', {
				name: 'Actions for “Handbook” in Pinned for everyone',
			} )
			.click();
		await page
			.getByRole( 'menuitem', { name: 'Unpin for everyone' } )
			.click();
		await expect( shared ).toHaveCount( 0 );
	} );
} );

test.describe( 'Blocks', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await deleteAllPages( requestUtils );
	} );

	test( 'writes in a callout, and leaves it with Enter on an empty line', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const pageId = await createPage( requestUtils, 'Notes' );
		await admin.visitAdminPage( 'admin.php', `page=tinta&doc=${ pageId }` );

		await startTyping( editor );
		await page.keyboard.type( '/callout' );
		await expect(
			page.getByRole( 'option', { name: 'Callout' } )
		).toHaveAttribute( 'aria-selected', 'true' );
		await page.keyboard.press( 'Enter' );
		await page.keyboard.type( 'Remember the handbook.' );
		await page.keyboard.press( 'Enter' );
		await page.keyboard.press( 'Enter' );
		await page.keyboard.type( 'After the callout.' );

		await expect
			.poll(
				async () =>
					( await getPage( requestUtils, pageId ) ).content.raw
			)
			.toMatch(
				/Remember the handbook\.[\s\S]*\/wp:tinta\/callout -->\s*<!-- wp:paragraph -->\s*<p>After the callout\./
			);
	} );

	test( 'keeps writing below a page link with a click', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const pageId = await createPage( requestUtils, 'Links' );
		await admin.visitAdminPage( 'admin.php', `page=tinta&doc=${ pageId }` );

		await startTyping( editor );
		await page.keyboard.type( '/page link' );
		await expect(
			page.getByRole( 'option', { name: 'Page link' } )
		).toHaveAttribute( 'aria-selected', 'true' );
		await page.keyboard.press( 'Enter' );

		const blocks = await editor.canvas
			.locator( '.is-root-container' )
			.boundingBox();
		await page.mouse.click(
			blocks!.x + 20,
			blocks!.y + blocks!.height + 40
		);
		await page.keyboard.type( 'Below the link.' );

		await expect
			.poll(
				async () =>
					( await getPage( requestUtils, pageId ) ).content.raw
			)
			.toMatch( /wp:tinta\/page-link[\s\S]*<p>Below the link\./ );
	} );

	test( 'adds blocks from the Blocks panel', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const pageId = await createPage( requestUtils, 'Panel' );
		await admin.visitAdminPage( 'admin.php', `page=tinta&doc=${ pageId }` );

		await startTyping( editor );
		const paragraph = editor.canvas.locator(
			'[data-type="core/paragraph"]'
		);
		await paragraph.hover( { position: { x: 4, y: 4 } } );
		await paragraph.hover( { position: { x: 40, y: 8 } } );
		await page.getByRole( 'button', { name: 'Add block' } ).click();
		await page.getByRole( 'button', { name: /^Browse all/ } ).click();

		const panel = page.getByRole( 'complementary', { name: 'Blocks' } );
		await expect( panel ).toBeVisible();
		await panel
			.getByRole( 'searchbox', { name: 'Search blocks' } )
			.fill( 'callout' );
		await page.keyboard.press( 'Enter' );

		await expect( panel ).toBeHidden();
		await expect
			.poll(
				async () =>
					( await getPage( requestUtils, pageId ) ).content.raw
			)
			.toMatch( /^<!-- wp:tinta\/callout/ );
	} );

	test( 'links to a page and opens it', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const handbook = await createPage( requestUtils, 'Handbook' );
		const roadmap = await createPage( requestUtils, 'Roadmap' );
		await admin.visitAdminPage(
			'admin.php',
			`page=tinta&doc=${ roadmap }`
		);

		await startTyping( editor );
		await page.keyboard.type( '/page link' );
		await expect(
			page.getByRole( 'option', { name: 'Page link' } )
		).toHaveAttribute( 'aria-selected', 'true' );
		await page.keyboard.press( 'Enter' );
		await editor.canvas
			.getByRole( 'combobox', { name: 'Page' } )
			.fill( 'Hand' );
		await editor.canvas.getByRole( 'option', { name: 'Handbook' } ).click();

		await expect
			.poll(
				async () =>
					( await getPage( requestUtils, roadmap ) ).content.raw
			)
			.toContain( `"pageId":${ handbook }` );

		await editor.showBlockToolbar();
		await page.getByRole( 'button', { name: 'Open', exact: true } ).click();
		await expect( page ).toHaveURL( new RegExp( `doc=${ handbook }` ) );
	} );

	test( 'moves blocks with the drag handle', async ( {
		admin,
		editor,
		requestUtils,
	} ) => {
		const pageId = await createPage( requestUtils, 'Order' );
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/tinta-docs/${ pageId }`,
			data: {
				content: [ 'One', 'Two', 'Three' ]
					.map(
						( text ) =>
							`<!-- wp:paragraph --><p>${ text }</p><!-- /wp:paragraph -->`
					)
					.join( '' ),
			},
		} );
		await admin.visitAdminPage( 'admin.php', `page=tinta&doc=${ pageId }` );

		const three = editor.canvas.getByText( 'Three' );
		await three.hover( { position: { x: 4, y: 4 } } );
		await three.hover( { position: { x: 20, y: 8 } } );
		await editor.canvas
			.getByRole( 'button', { name: 'Drag to move' } )
			.dragTo( editor.canvas.getByText( 'One' ), {
				targetPosition: { x: 10, y: 2 },
			} );

		await expect
			.poll( async () =>
				( await getPage( requestUtils, pageId ) ).content.raw.replace(
					/<[^>]+>|\s/g,
					''
				)
			)
			.toBe( 'ThreeOneTwo' );
	} );

	test( 'offers only the allowed blocks', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const pageId = await createPage( requestUtils, 'Notes' );
		await admin.visitAdminPage( 'admin.php', `page=tinta&doc=${ pageId }` );

		await startTyping( editor );
		await page.keyboard.type( '/columns' );
		await expect(
			page.getByRole( 'option', { name: 'Columns' } )
		).toBeVisible();

		await page.keyboard.press( 'Shift+Home' );
		await page.keyboard.type( '/buttons' );
		await expect(
			page.getByRole( 'option', { name: 'Columns' } )
		).toHaveCount( 0 );
		await expect(
			page.getByRole( 'option', { name: 'Buttons' } )
		).toHaveCount( 0 );
	} );
} );

/**
 * Puts the cursor in a new page's first block. WordPress 7.1 shows a button
 * there and 7.2 an empty paragraph, both labeled "Add default block".
 *
 * @param editor Editor helpers.
 */
async function startTyping(
	editor: import( '@wordpress/e2e-test-utils-playwright' ).Editor
) {
	await editor.canvas
		.getByLabel( 'Add default block', { exact: true } )
		.click();
}

test.describe( 'Notes', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await deleteAllPages( requestUtils );
	} );

	test( 'marks blocks with open notes, and opens them', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const pageId = await createPage( requestUtils, 'Setup' );
		const note = ( content: string, parent = 0 ) =>
			requestUtils.rest< { id: number } >( {
				method: 'POST',
				path: '/wp/v2/comments',
				data: {
					post: pageId,
					content,
					parent,
					type: 'note',
					status: 'hold',
				},
			} );
		const root = await note( 'Check the Node version.' );
		await note( 'Done.', root.id );
		await requestUtils.rest( {
			method: 'POST',
			path: `/wp/v2/tinta-docs/${ pageId }`,
			data: {
				content: `<!-- wp:paragraph {"metadata":{"noteId":[${ root.id }]}} --><p>Install Node.</p><!-- /wp:paragraph -->`,
			},
		} );

		await admin.visitAdminPage( 'admin.php', `page=tinta&doc=${ pageId }` );
		await editor.canvas
			.getByRole( 'button', { name: '2 notes on this block' } )
			.click();

		await expect(
			page
				.getByRole( 'complementary', { name: 'Notes' } )
				.getByText( 'Check the Node version.' )
		).toBeVisible();
	} );

	test( 'adds a note with a mention, replies and resolves it', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const { id: pageId } = await requestUtils.rest< PageRecord >( {
			method: 'POST',
			path: '/wp/v2/tinta-docs',
			data: {
				title: 'Handbook',
				status: 'private',
				content:
					'<!-- wp:paragraph --><p>VPN steps</p><!-- /wp:paragraph -->',
			},
		} );
		const notes = () =>
			requestUtils.rest< { status: string; content: { raw: string } }[] >(
				{
					path: '/wp/v2/comments',
					params: {
						post: pageId,
						type: 'note',
						status: 'all',
						context: 'edit',
						parent: 0,
					},
				}
			);
		await admin.visitAdminPage( 'admin.php', `page=tinta&doc=${ pageId }` );

		await editor.canvas.getByText( 'VPN steps' ).click();
		await editor.showBlockToolbar();
		await page.getByRole( 'button', { name: 'Add note' } ).click();
		await page.keyboard.type( 'Please check, @adm' );
		await expect(
			page.getByRole( 'list', { name: 'People to mention' } )
		).toBeVisible();
		await page.keyboard.press( 'Enter' );
		await page.keyboard.type( 'thanks' );
		await page.keyboard.press( 'ControlOrMeta+Enter' );

		await expect
			.poll( async () => ( await notes() )[ 0 ]?.content.raw )
			.toContain( 'class="wp-note-mention user-1"' );

		const panel = page.getByRole( 'complementary', { name: 'Notes' } );
		await panel
			.getByRole( 'button', { name: 'Reply', exact: true } )
			.click();
		await page.keyboard.type( 'Done.' );
		await page.keyboard.press( 'ControlOrMeta+Enter' );
		await expect( panel.getByText( 'Done.' ) ).toBeVisible();

		await panel
			.getByRole( 'button', { name: 'Resolve', exact: true } )
			.click();
		await expect( panel.getByText( /No open notes/ ) ).toBeVisible();
		await expect
			.poll( async () => ( await notes() )[ 0 ]?.status )
			.toBe( 'approved' );
	} );
} );

test.describe( 'Settings', () => {
	test.afterEach( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/settings',
			data: { tinta_settings: { workspace_mode: false } },
		} );
	} );

	test( 'turns workspace mode on from the settings', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await deleteAllPages( requestUtils );
		await createPage( requestUtils, 'Handbook' );
		await admin.visitAdminPage( 'admin.php', 'page=tinta' );
		await expect( page.locator( '#adminmenuwrap' ) ).toBeVisible();

		await page
			.getByRole( 'button', { name: 'Settings', exact: true } )
			.click();
		await page.getByRole( 'checkbox', { name: 'Workspace mode' } ).check();
		await page.getByRole( 'button', { name: 'Save', exact: true } ).click();

		await expect( page.locator( '#adminmenuwrap' ) ).toBeHidden();
		await page.getByRole( 'button', { name: 'Your account' } ).click();
		await expect(
			page.getByRole( 'menuitem', { name: 'WP Admin' } )
		).toBeVisible();
	} );

	test( 'warns that workspace mode hides public posts', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const post = await publishPost( requestUtils, 'Our news' );
		try {
			await admin.visitAdminPage( 'admin.php', 'page=tinta' );
			await page
				.getByRole( 'button', { name: 'Settings', exact: true } )
				.click();
			const general = page.getByRole( 'tabpanel', { name: 'General' } );
			const toggle = general.getByRole( 'checkbox', {
				name: 'Workspace mode',
			} );
			const warning = general.getByText(
				'1 post or page on this site is public.'
			);

			await expect( toggle ).not.toBeChecked();
			await expect( warning ).toBeHidden();
			await toggle.check();
			await expect( warning ).toBeVisible();
		} finally {
			await deletePost( requestUtils, post );
		}
	} );

	test( 'invites people from Settings', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await requestUtils.deleteAllUsers();
		await deleteAllPages( requestUtils );
		await admin.visitAdminPage( 'admin.php', 'page=tinta' );
		const dialog = page.getByRole( 'dialog', { name: 'Settings' } );

		await page
			.getByRole( 'button', { name: 'Settings', exact: true } )
			.click();
		await dialog.getByRole( 'tab', { name: 'People' } ).click();
		await dialog
			.getByRole( 'textbox', { name: 'Name' } )
			.fill( 'Maria Souza' );
		await dialog
			.getByRole( 'textbox', { name: 'Email' } )
			.fill( 'maria@example.com' );
		await dialog
			.getByRole( 'combobox', { name: 'Role' } )
			.selectOption( 'tinta_viewer' );
		await dialog.getByRole( 'button', { name: 'Send invite' } ).click();

		await expect( dialog.getByRole( 'status' ) ).toContainText(
			'Invite sent. Maria Souza gets an email'
		);
		await expect(
			dialog.getByRole( 'listitem' ).filter( { hasText: 'Maria Souza' } )
		).toContainText( 'Viewer' );
	} );

	test( 'edits your profile from Settings', async ( {
		browser,
		requestUtils,
	} ) => {
		await requestUtils.deleteAllUsers();
		await deleteAllPages( requestUtils );
		await requestUtils.createUser( {
			username: 'maria',
			email: 'maria@example.com',
			firstName: 'Maria',
			lastName: 'Souza',
			password: TEST_PASSWORD,
			roles: [ 'tinta_member' ],
		} );
		const context = await browser.newContext( {
			baseURL: requestUtils.baseURL,
		} );
		await context.request.post( '/wp-login.php', {
			failOnStatusCode: true,
			form: { log: 'maria', pwd: TEST_PASSWORD },
		} );
		const page = await context.newPage();
		await page.goto( '/wp-admin/admin.php?page=tinta' );
		const dialog = page.getByRole( 'dialog', { name: 'Settings' } );

		await page.getByRole( 'button', { name: 'Your account' } ).click();
		await page.getByRole( 'menuitem', { name: 'Your profile' } ).click();
		await expect(
			dialog.getByRole( 'tab', { name: 'General' } )
		).toHaveCount( 0 );
		await dialog
			.getByRole( 'textbox', { name: 'Name' } )
			.fill( 'Maria S.' );
		await dialog.getByRole( 'radio', { name: 'Midnight' } ).check();
		await dialog
			.getByRole( 'button', { name: 'Save', exact: true } )
			.click();

		await expect(
			page.getByRole( 'button', { name: 'Maria S.' } )
		).toBeVisible();
		await expect( page.locator( 'body' ) ).toHaveClass(
			/admin-color-midnight/
		);

		await page
			.getByRole( 'button', { name: 'Settings', exact: true } )
			.click();
		await dialog
			.getByRole( 'textbox', { name: 'Email' } )
			.fill( 'maria.souza@example.com' );
		await dialog.getByRole( 'button', { name: 'Change email' } ).click();
		await expect(
			dialog.getByText(
				'Waiting for you to confirm maria.souza@example.com'
			)
		).toBeVisible();
		await dialog.getByRole( 'button', { name: 'Cancel change' } ).click();
		await expect(
			dialog.getByText( 'Waiting for you to confirm' )
		).toHaveCount( 0 );

		await context.close();
	} );

	test( 'keeps only Tinta’s commands in workspace mode', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		await deleteAllPages( requestUtils );
		const handbook = await createPage( requestUtils, 'Handbook' );
		const palette = async () => {
			await admin.visitAdminPage(
				'admin.php',
				`page=tinta&doc=${ handbook }`
			);
			await page.keyboard.press( 'ControlOrMeta+k' );
			await page.keyboard.type( 'code editor' );
		};

		await palette();
		await expect(
			page.getByRole( 'option', { name: 'Open code editor' } )
		).toBeVisible();

		await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/settings',
			data: { tinta_settings: { workspace_mode: true } },
		} );
		await palette();
		await expect( page.getByRole( 'option' ) ).toHaveCount( 0 );
		await page.keyboard.press( 'ControlOrMeta+a' );
		await page.keyboard.type( 'hand' );
		await expect(
			page.getByRole( 'option', { name: 'Handbook' } )
		).toBeVisible();
	} );
} );

test.describe( 'Fullscreen mode', () => {
	test.afterEach( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/users/me',
			data: { tinta_prefs: { fullscreen: false } },
		} );
	} );

	test( 'hides the admin menu and toolbar, and stays on', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const adminMenu = page.locator( '#adminmenuwrap' );
		const isSaved = async () =>
			(
				await requestUtils.rest< {
					tinta_prefs: { fullscreen: boolean };
				} >( {
					path: '/wp/v2/users/me',
					params: { context: 'edit', _fields: 'tinta_prefs' },
				} )
			).tinta_prefs.fullscreen;

		await admin.visitAdminPage( 'admin.php', 'page=tinta' );
		await expect( adminMenu ).toBeVisible();

		await page.getByRole( 'button', { name: 'Your account' } ).click();
		await page
			.getByRole( 'menuitemcheckbox', { name: 'Fullscreen mode' } )
			.click();
		await expect( adminMenu ).toBeHidden();
		await expect( page.locator( '#wpadminbar' ) ).toBeHidden();
		await expect.poll( isSaved ).toBe( true );

		await page.reload();
		await expect(
			page.getByRole( 'button', { name: 'Your account' } )
		).toBeVisible();
		await expect( adminMenu ).toBeHidden();

		await page.keyboard.press( 'ControlOrMeta+Shift+Alt+F' );
		await expect( adminMenu ).toBeVisible();
		await expect.poll( isSaved ).toBe( false );
	} );
} );

test.describe( 'Mobile', () => {
	test.use( { viewport: { width: 390, height: 844 } } );

	test.beforeEach( async ( { requestUtils } ) => {
		await deleteAllPages( requestUtils );
	} );

	test( 'opens the sidebar as a drawer', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		const handbook = await createPage( requestUtils, 'Handbook' );
		await createPage( requestUtils, 'Roadmap' );
		const drawer = page.getByRole( 'dialog', { name: 'Sidebar' } );
		const menuButton = page.getByRole( 'button', { name: 'Open sidebar' } );

		await admin.visitAdminPage(
			'admin.php',
			`page=tinta&doc=${ handbook }`
		);
		await expect( menuButton ).toBeVisible();
		await expect( sidebarLink( page, 'Roadmap' ) ).toBeHidden();

		await menuButton.click();
		await expect( drawer ).toBeVisible();
		await page.keyboard.press( 'Escape' );
		await expect( drawer ).toBeHidden();
		await expect( menuButton ).toBeFocused();

		await menuButton.click();
		await sidebarLink( page, 'Roadmap' ).click();
		await expect( drawer ).toBeHidden();
		await expect(
			editor.canvas.getByRole( 'textbox', { name: 'Untitled' } )
		).toHaveText( 'Roadmap' );
	} );
} );

test.describe( 'Setup', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await deleteAllPages( requestUtils );
		await setSetupDone( requestUtils, false );
	} );

	test.afterEach( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/wp/v2/settings',
			data: { title: 'My WordPress Website', default_role: 'subscriber' },
		} );
	} );

	test( 'sets up the workspace with sample pages', async ( {
		admin,
		editor,
		page,
		requestUtils,
	} ) => {
		await admin.visitAdminPage( 'admin.php', 'page=tinta' );
		const wizard = page.getByRole( 'dialog', {
			name: 'Set up your workspace',
		} );

		await wizard.getByRole( 'button', { name: 'Get started' } ).click();
		await wizard
			.getByRole( 'textbox', { name: 'Workspace name' } )
			.fill( 'Acme' );
		await wizard.getByRole( 'button', { name: 'Continue' } ).click();
		await expect(
			wizard.getByRole( 'combobox', { name: 'New people join as' } )
		).toHaveValue( 'tinta_member' );
		await wizard.getByRole( 'button', { name: 'Continue' } ).click();
		await expect(
			wizard.getByRole( 'checkbox', { name: 'Add sample pages' } )
		).toBeChecked();
		await wizard.getByRole( 'button', { name: 'Continue' } ).click();
		await wizard.getByRole( 'button', { name: 'Finish' } ).click();
		await page.waitForURL( /[?&]doc=\d+/ );

		await expect(
			editor.canvas.getByRole( 'textbox', { name: 'Untitled' } )
		).toHaveText( 'Welcome' );
		await expect( sidebarLink( page, 'Welcome' ) ).toBeVisible();
		await expect(
			editor.canvas.locator( '.wp-block-tinta-page-link' )
		).toContainText( 'Getting started' );
		await expect( wizard ).toBeHidden();

		const settings = await requestUtils.rest< {
			title: string;
			default_role: string;
			tinta_settings: { setup_done: boolean };
		} >( { path: '/wp/v2/settings' } );
		expect( settings.title ).toBe( 'Acme' );
		expect( settings.default_role ).toBe( 'tinta_member' );
		expect( settings.tinta_settings.setup_done ).toBe( true );
	} );

	test( 'warns that workspace mode hides public posts', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const post = await publishPost( requestUtils, 'Our news' );
		try {
			await admin.visitAdminPage( 'admin.php', 'page=tinta' );
			const wizard = page.getByRole( 'dialog', {
				name: 'Set up your workspace',
			} );
			const next = wizard.getByRole( 'button', { name: 'Continue' } );
			const toggle = wizard.getByRole( 'checkbox', {
				name: 'Workspace mode',
			} );
			const warning = wizard.getByText(
				'1 post or page on this site is public.'
			);

			await wizard.getByRole( 'button', { name: 'Get started' } ).click();
			await next.click();
			await next.click();
			await next.click();
			await expect( toggle ).not.toBeChecked();
			await expect( warning ).toBeHidden();
			await toggle.check();
			await expect( warning ).toBeVisible();
		} finally {
			await deletePost( requestUtils, post );
		}
	} );

	test( 'can be skipped', async ( { admin, page, requestUtils } ) => {
		await admin.visitAdminPage( 'admin.php', 'page=tinta' );
		await page.getByRole( 'button', { name: 'Skip for now' } ).click();

		await expect
			.poll(
				async () =>
					(
						await requestUtils.rest< {
							tinta_settings: { setup_done: boolean };
						} >( { path: '/wp/v2/settings' } )
					).tinta_settings.setup_done
			)
			.toBe( true );
		await page.reload();
		await expect(
			page.getByRole( 'button', { name: 'Create the first page' } )
		).toBeVisible();
		await expect(
			page.getByRole( 'dialog', { name: 'Set up your workspace' } )
		).toHaveCount( 0 );
	} );

	test( 'opens when the plugin is activated', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const setPluginStatus = ( status: string ) =>
			requestUtils.rest( {
				method: 'PUT',
				path: '/wp/v2/plugins/tinta/tinta',
				data: { status },
			} );

		await setPluginStatus( 'inactive' );
		try {
			await admin.visitAdminPage( 'plugins.php' );
			await page
				.getByRole( 'link', { name: 'Activate Tinta – Team Wiki' } )
				.click();

			await expect( page ).toHaveURL( /[?&]page=tinta/ );
			await expect(
				page.getByRole( 'dialog', { name: 'Set up your workspace' } )
			).toBeVisible();
		} finally {
			await setPluginStatus( 'active' );
		}
	} );
} );

test.describe( 'Locks and roles', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await deleteAllPages( requestUtils );
		await requestUtils.deleteAllUsers();
	} );

	test( 'tells you who is editing a page', async ( {
		admin,
		page,
		requestUtils,
	} ) => {
		const handbook = await createPage( requestUtils, 'Handbook' );
		await requestUtils.createUser( {
			username: 'maria',
			email: 'maria@example.com',
			firstName: 'Maria',
			lastName: 'Souza',
			password: TEST_PASSWORD,
			roles: [ 'tinta_member' ],
		} );
		const asMaria = await RequestUtils.setup( {
			user: { username: 'maria', password: TEST_PASSWORD },
			baseURL: requestUtils.baseURL,
		} );
		await asMaria.rest( {
			method: 'POST',
			path: `/tinta/v1/docs/${ handbook }/lock`,
		} );

		await admin.visitAdminPage(
			'admin.php',
			`page=tinta&doc=${ handbook }`
		);

		const dialog = page.getByRole( 'dialog', {
			name: 'This post is already being edited',
		} );
		await expect( dialog ).toBeVisible();
		await expect(
			dialog.getByRole( 'link', { name: 'Take over' } )
		).toBeVisible();
	} );

	test( 'shows pages read-only to viewers', async ( {
		browser,
		requestUtils,
	} ) => {
		const handbook = await createPage( requestUtils, 'Handbook' );
		await requestUtils.createUser( {
			username: 'vera',
			email: 'vera@example.com',
			password: TEST_PASSWORD,
			roles: [ 'tinta_viewer' ],
		} );
		const context = await browser.newContext( {
			baseURL: requestUtils.baseURL,
		} );
		await context.request.post( '/wp-login.php', {
			failOnStatusCode: true,
			form: { log: 'vera', pwd: TEST_PASSWORD },
		} );
		const page = await context.newPage();

		await page.goto( `/wp-admin/admin.php?page=tinta&doc=${ handbook }` );

		await expect( page.getByText( 'View only' ) ).toBeVisible();
		await expect(
			page.getByRole( 'button', { name: 'New page' } )
		).toHaveCount( 0 );

		await context.close();
	} );
} );

/**
 * Sets the pages pinned for everyone.
 *
 * @param requestUtils REST helpers.
 * @param pinned       Page IDs.
 */
async function setPinnedForEveryone(
	requestUtils: RequestUtils,
	pinned: number[]
) {
	await requestUtils.rest( {
		method: 'POST',
		path: '/wp/v2/settings',
		data: { tinta_settings: { pinned } },
	} );
}
