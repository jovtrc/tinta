/**
 * ⌘K commands in core's command palette: find a page by title, create a page
 * or a subpage, import and export, pin the open page, open the trash or settings, show or
 * hide the sidebar, and enter or exit fullscreen mode (outside workspace mode). In workspace mode the palette keeps only these: core's
 * commands lead to admin screens and editor panels workspace mode hides.
 */
import {
	store as commandsStore,
	useCommand,
	useCommandLoader,
} from '@wordpress/commands';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useMemo } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { __ } from '@wordpress/i18n';
import {
	cog,
	download,
	drawerLeft,
	fullscreen as fullscreenIcon,
	page as pageIcon,
	plus,
	starEmpty,
	starFilled,
	trash,
	upload,
} from '@wordpress/icons';

import { config, MAX_DEPTH } from './config';
import { useFullscreen } from './fullscreen-mode';
import { useSidebar } from './sidebar/use-sidebar';
import { store as workspaceStore, type TreePage } from './store';
import { store as prefsStore } from './store/prefs';
import { store as uiStore } from './store/ui';
import { ancestorsOf, levelOf } from './tree-utils';
import { useCreatePage } from './use-create-page';
import { useExportPage } from './use-export-page';
import { navigateTo } from './use-page-route';

const MAX_RESULTS = 10;

interface WorkspaceCommandsProps {
	currentId: number;
	onOpen: ( pageId: number ) => void;
}

/**
 * Registers the commands while the workspace is open.
 *
 * @param props           Props.
 * @param props.currentId Open page.
 * @param props.onOpen    Opens a page.
 */
export function WorkspaceCommands( {
	currentId,
	onOpen,
}: WorkspaceCommandsProps ) {
	const createPage = useCreatePage( onOpen );
	const exportPage = useExportPage();
	const sidebar = useSidebar();
	const fullscreen = useFullscreen();
	useOnlyTintaCommands( config.workspaceMode );
	const { openDialog } = useDispatch( uiStore );
	const { togglePin } = useDispatch( prefsStore );
	const { isPinned, level } = useSelect(
		( select ) => ( {
			isPinned: select( prefsStore )
				.getPrefs()
				.pinned.includes( currentId ),
			level: levelOf(
				currentId,
				select( workspaceStore ).getPages() ?? []
			),
		} ),
		[ currentId ]
	);

	useCommand( {
		name: 'tinta/new-page',
		label: __( 'New page', 'tinta' ),
		icon: plus,
		disabled: ! config.canCreate,
		callback: ( { close } ) => {
			close();
			createPage();
		},
	} );

	useCommand( {
		name: 'tinta/new-subpage',
		label: __( 'New subpage here', 'tinta' ),
		icon: plus,
		disabled: ! config.canCreate || ! level || level >= MAX_DEPTH,
		callback: ( { close } ) => {
			close();
			createPage( currentId );
		},
	} );

	useCommand( {
		name: 'tinta/toggle-pin',
		label: isPinned
			? __( 'Unpin this page', 'tinta' )
			: __( 'Pin this page', 'tinta' ),
		icon: isPinned ? starFilled : starEmpty,
		disabled: ! currentId,
		callback: ( { close } ) => {
			close();
			togglePin( currentId );
		},
	} );

	useCommand( {
		name: 'tinta/export',
		label: __( 'Export this page as Markdown', 'tinta' ),
		icon: download,
		disabled: ! currentId,
		callback: ( { close } ) => {
			close();
			exportPage( currentId );
		},
	} );

	useCommand( {
		name: 'tinta/import',
		label: __( 'Import Markdown files', 'tinta' ),
		icon: upload,
		disabled: ! config.canCreate,
		callback: ( { close } ) => {
			close();
			openDialog( 'import' );
		},
	} );

	useCommand( {
		name: 'tinta/open-trash',
		label: __( 'Open trash', 'tinta' ),
		icon: trash,
		disabled: ! config.canCreate,
		callback: ( { close } ) => {
			close();
			openDialog( 'trash' );
		},
	} );

	useCommand( {
		name: 'tinta/settings',
		label: __( 'Settings', 'tinta' ),
		keywords: [ __( 'workspace', 'tinta' ), __( 'profile', 'tinta' ) ],
		icon: cog,
		callback: ( { close } ) => {
			close();
			openDialog( 'settings' );
		},
	} );

	useCommand( {
		name: 'tinta/toggle-sidebar',
		label: __( 'Toggle sidebar', 'tinta' ),
		icon: drawerLeft,
		callback: ( { close } ) => {
			close();
			sidebar.setOpen( ! sidebar.isOpen );
		},
	} );

	useCommand( {
		name: 'tinta/toggle-fullscreen',
		label: fullscreen.isFullscreen
			? __( 'Exit fullscreen mode', 'tinta' )
			: __( 'Enter fullscreen mode', 'tinta' ),
		icon: fullscreenIcon,
		disabled: config.workspaceMode,
		callback: ( { close } ) => {
			close();
			fullscreen.toggle();
		},
	} );

	useCommandLoader( { name: 'tinta/pages', hook: usePageCommands } );

	return null;
}

/**
 * Pages whose title contains the search, with their path. Runs inside core's
 * palette, outside the workspace's React tree, so it opens pages by URL.
 *
 * @param props        Props.
 * @param props.search Text typed in the palette.
 */
function usePageCommands( { search }: { search: string } ) {
	const pages = useSelect(
		( select ) => select( workspaceStore ).getPages(),
		[]
	);

	const commands = useMemo( () => {
		const term = search.trim().toLowerCase();
		if ( ! pages || ! term ) {
			return [];
		}

		return pages
			.filter( ( page ) =>
				titleOf( page ).toLowerCase().includes( term )
			)
			.slice( 0, MAX_RESULTS )
			.map( ( page ) => {
				const path = ancestorsOf( page.id, pages )
					.reverse()
					.map( ( id ) =>
						titleOf( pages.find( ( item ) => item.id === id )! )
					)
					.join( ' › ' );
				const label = path
					? `${ titleOf( page ) } (${ path })`
					: titleOf( page );

				return {
					name: `tinta/page-${ page.id }`,
					label,
					searchLabel: label,
					icon: pageIcon,
					callback: ( { close }: { close: () => void } ) => {
						close();
						navigateTo( page.id );
					},
				};
			} );
	}, [ pages, search ] );

	return { commands, isLoading: ! pages };
}

/**
 * A page's title as text, or "Untitled".
 *
 * @param page Page.
 */
function titleOf( page: TreePage ): string {
	return decodeEntities( page.title ) || __( 'Untitled', 'tinta' );
}

/**
 * Removes other commands and command loaders from the palette, including ones
 * registered later, while `enabled`.
 *
 * @param enabled Whether to remove them.
 */
function useOnlyTintaCommands( enabled: boolean ) {
	const others = useSelect(
		( select ) => {
			if ( ! enabled ) {
				return '';
			}
			const { getCommands, getCommandLoaders } = select( commandsStore );
			const names = ( items: Array< { name: string } > ) =>
				items
					.map( ( { name } ) => name )
					.filter( ( name ) => ! name.startsWith( 'tinta/' ) );

			return JSON.stringify( [
				names( [ ...getCommands(), ...getCommands( true ) ] ),
				names( [
					...getCommandLoaders(),
					...getCommandLoaders( true ),
				] ),
			] );
		},
		[ enabled ]
	);
	const { unregisterCommand, unregisterCommandLoader } =
		useDispatch( commandsStore );

	useEffect( () => {
		if ( ! others ) {
			return;
		}
		const [ commands, loaders ]: string[][] = JSON.parse( others );
		commands.forEach( ( name ) => unregisterCommand( name ) );
		loaders.forEach( ( name ) => unregisterCommandLoader( name ) );
	}, [ others, unregisterCommand, unregisterCommandLoader ] );
}
