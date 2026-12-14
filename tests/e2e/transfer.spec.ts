/**
 * Importing Markdown files as pages, and exporting pages as Markdown.
 */
import { expect, test } from '@wordpress/e2e-test-utils-playwright';

import {
	createPage,
	deleteAllPages,
	getPage,
	setSetupDone,
	sidebarLink,
} from './utils';

const FILES = 'tests/e2e/files';

test.beforeEach( async ( { requestUtils } ) => {
	await setSetupDone( requestUtils, true );
	await deleteAllPages( requestUtils );
} );

test( 'imports Markdown files as pages the editor accepts', async ( {
	admin,
	editor,
	page,
	requestUtils,
} ) => {
	const handbook = await createPage( requestUtils, 'Handbook' );
	await admin.visitAdminPage( 'admin.php', `page=tinta&doc=${ handbook }` );

	await sidebarLink( page, 'Handbook' ).click( { button: 'right' } );
	await page.getByRole( 'menuitem', { name: 'Import here…' } ).click();
	const dialog = page.getByRole( 'dialog', { name: 'Import Markdown' } );
	await expect( dialog ).toContainText( 'under “Handbook”' );

	const chooser = page.waitForEvent( 'filechooser' );
	await dialog.getByRole( 'button', { name: 'Choose files' } ).click();
	await (
		await chooser
	).setFiles( [ `${ FILES }/guide.md`, `${ FILES }/Meeting notes.md` ] );

	await expect( dialog ).toBeHidden();
	await expect( editor.canvas.getByText( 'Nested' ) ).toBeVisible();
	await expect( sidebarLink( page, 'Team guide' ) ).toBeVisible();
	await expect( sidebarLink( page, 'Meeting notes' ) ).toBeVisible();

	const pageId = openPageId( page.url() );
	const record = await getPage( requestUtils, pageId );
	expect( record.parent ).toBe( handbook );
	expect( record.meta._tinta_icon ).toBe( '🚀' );
	expect( await asTheEditorSaves( page, record.content.raw ) ).toEqual( {
		invalid: [],
		// WordPress's own HTML filter adds the space.
		content: record.content.raw.replaceAll( '" />', '"/>' ),
	} );
} );

test( 'says why files can’t be imported', async ( { admin, page } ) => {
	await admin.visitAdminPage( 'admin.php', 'page=tinta' );
	await page.getByRole( 'button', { name: 'Import pages' } ).click();

	const dialog = page.getByRole( 'dialog', { name: 'Import Markdown' } );
	const chooser = page.waitForEvent( 'filechooser' );
	await dialog.getByRole( 'button', { name: 'Choose files' } ).click();
	await ( await chooser ).setFiles( `${ FILES }/plain.txt` );

	await expect( dialog ).toContainText( 'no Markdown files' );
	await expect(
		dialog.getByRole( 'button', { name: 'Choose files' } )
	).toBeEnabled();
} );

test( 'exports a page as Markdown, and with subpages as a zip', async ( {
	admin,
	page,
	requestUtils,
} ) => {
	const handbook = await createPage( requestUtils, 'Olá, time' );
	const onboarding = await createPage( requestUtils, 'Onboarding', handbook );
	await admin.visitAdminPage( 'admin.php', `page=tinta&doc=${ handbook }` );

	const exportFrom = async ( title: string ) => {
		await sidebarLink( page, title ).click( { button: 'right' } );
		const download = page.waitForEvent( 'download' );
		await page
			.getByRole( 'menuitem', { name: 'Export as Markdown' } )
			.click();

		return download;
	};

	expect( ( await exportFrom( 'Olá, time' ) ).suggestedFilename() ).toBe(
		'Olá, time.zip'
	);

	await page
		.getByRole( 'button', { name: 'Expand “Olá, time”' } )
		.or( sidebarLink( page, 'Onboarding' ) )
		.first()
		.click();
	expect( ( await exportFrom( 'Onboarding' ) ).suggestedFilename() ).toBe(
		'Onboarding.md'
	);
	expect(
		await page.evaluate( async ( path ) => {
			const { apiFetch } = (
				window as unknown as {
					wp: {
						apiFetch: ( options: object ) => Promise< Response >;
					};
				}
			 ).wp;

			return ( await apiFetch( { path, parse: false } ) ).text();
		}, `/tinta/v1/docs/${ onboarding }/export` )
	).toBe( '# Onboarding\n' );
} );

/**
 * ID of the page in a workspace URL.
 *
 * @param url URL.
 */
function openPageId( url: string ): number {
	return Number( new URL( url ).searchParams.get( 'doc' ) );
}

/**
 * Reads block markup with the editor's own parser: the blocks it finds
 * invalid, and the markup it would save for all of them.
 *
 * @param page    Playwright page, in the workspace.
 * @param content Block markup.
 */
function asTheEditorSaves(
	page: import( '@playwright/test' ).Page,
	content: string
) {
	return page.evaluate( ( markup ) => {
		interface Block {
			name: string;
			isValid: boolean;
			innerBlocks: Block[];
		}
		const { blocks } = (
			window as unknown as {
				wp: {
					blocks: {
						parse: ( text: string ) => Block[];
						serialize: ( list: Block[] ) => string;
						createBlock: (
							name: string,
							attributes: object,
							inner: Block[]
						) => Block;
					};
				};
			}
		 ).wp;
		const flatten = ( list: Block[] ): Block[] =>
			list.flatMap( ( block ) => [
				block,
				...flatten( block.innerBlocks ),
			] );
		const parsed = blocks.parse( markup );

		return {
			invalid: flatten( parsed )
				.filter( ( block ) => ! block.isValid )
				.map( ( block ) => block.name ),
			content: blocks.serialize( parsed ),
		};
	}, content );
}
