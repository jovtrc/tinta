/**
 * The page tree: nested links, collapsible (expanded branches are saved per
 * user, the open page's ancestors included), hover actions (the page menu and
 * add a subpage), the page menu on right click, and drag and drop to move
 * pages. Each level loads when it's first shown, a hundred pages at a time.
 * A database doesn't open here: its page lists its pages.
 */
import {
	DndContext,
	DragOverlay,
	pointerWithin,
	useDraggable,
	useDroppable,
} from '@dnd-kit/core';
import { Button, Spinner } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import {
	createContext,
	useContext,
	useEffect,
	useMemo,
	useState,
} from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { __, _n, sprintf } from '@wordpress/i18n';
import { chevronDown, chevronRight } from '@wordpress/icons';
import type { MouseEvent, MutableRefObject } from 'react';

import { config, pageUrl } from '../config';
import { PageIcon } from '../page-icon';
import { store as workspaceStore, type TreePage } from '../store';
import { store as prefsStore } from '../store/prefs';
import { store as uiStore } from '../store/ui';
import { useCreatePage } from '../use-create-page';
import { PageActions } from './page-actions';
import { menuPosition } from './page-menu';
import { useTreeDrag, type DropTarget } from './use-tree-drag';

interface TreeState {
	expanded: Set< number >;
	toggle: ( pageId: number ) => void;
	currentId: number;
	onOpen: ( pageId: number ) => void;
	onAddSubpage: ( parent: TreePage ) => void;
	draggedId: number;
	target: DropTarget | null;
	justDropped: MutableRefObject< boolean >;
}

const TreeContext = createContext< TreeState | null >( null );

interface PageTreeProps {
	currentId: number;
	onOpen: ( pageId: number ) => void;
}

/**
 * Renders the whole tree.
 *
 * @param props           Props.
 * @param props.currentId Open page.
 * @param props.onOpen    Opens a page.
 */
export function PageTree( { currentId, onOpen }: PageTreeProps ) {
	const { isLoaded, ancestors } = useSelect(
		( select ) => {
			const { getChildren, getTrail } = select( workspaceStore );

			return {
				isLoaded: !! getChildren( 0 ),
				ancestors: getTrail( currentId )
					.slice( 0, -1 )
					.filter( ( { database } ) => ! database )
					.map( ( { id } ) => id )
					.join( ',' ),
			};
		},
		[ currentId ]
	);
	const prefs = useSelect(
		( select ) => select( prefsStore ).getPrefs(),
		[]
	);
	const { setExpanded } = useDispatch( prefsStore );
	const expanded = useMemo( () => new Set( prefs.expanded ), [ prefs ] );
	const createPage = useCreatePage( onOpen );
	const expand = ( pageId: number ) => setExpanded( [ pageId ], true );
	const drag = useTreeDrag( expand );
	const draggedPage = useSelect(
		( select ) => select( workspaceStore ).getPage( drag.draggedId ),
		[ drag.draggedId ]
	);

	useEffect( () => {
		if ( ancestors ) {
			setExpanded( ancestors.split( ',' ).map( Number ), true );
		}
	}, [ ancestors, setExpanded ] );

	if ( ! isLoaded ) {
		return <Spinner />;
	}

	const toggle = ( pageId: number ) =>
		setExpanded( [ pageId ], ! expanded.has( pageId ) );

	const onAddSubpage = ( parent: TreePage ) => {
		if ( ! parent.database ) {
			expand( parent.id );
		}
		createPage( parent.id );
	};

	return (
		<TreeContext.Provider
			value={ {
				expanded,
				toggle,
				currentId,
				onOpen,
				onAddSubpage,
				draggedId: drag.draggedId,
				target: drag.target,
				justDropped: drag.justDropped,
			} }
		>
			<DndContext
				sensors={ drag.sensors }
				collisionDetection={ pointerWithin }
				{ ...drag.handlers }
			>
				<TreeLevel parent={ 0 } depth={ 0 } />
				<DragOverlay dropAnimation={ null }>
					{ draggedPage && (
						<div className="tinta-tree__drag-preview">
							{ decodeEntities( draggedPage.title ) ||
								__( 'Untitled', 'tinta' ) }
						</div>
					) }
				</DragOverlay>
			</DndContext>
		</TreeContext.Provider>
	);
}

/**
 * The pages right inside one page, loaded when first shown, then the rest
 * a part at a time.
 *
 * @param props        Props.
 * @param props.parent Parent page ID.
 * @param props.depth  Nesting depth.
 */
function TreeLevel( { parent, depth }: { parent: number; depth: number } ) {
	const { pages, level } = useSelect(
		( select ) => ( {
			pages: select( workspaceStore ).getChildren( parent ),
			level: select( workspaceStore ).getLevel( parent ),
		} ),
		[ parent ]
	);
	const { loadMore } = useDispatch( workspaceStore );
	const [ isLoading, setLoading ] = useState( false );
	const rest = level ? level.total - level.ids.length : 0;

	const showMore = () => {
		setLoading( true );
		loadMore( parent ).finally( () => setLoading( false ) );
	};

	return (
		<ul
			className="tinta-tree"
			role={ depth ? 'group' : undefined }
			aria-label={ depth ? undefined : __( 'Pages', 'tinta' ) }
			aria-busy={ ! pages || isLoading }
		>
			{ pages?.map( ( page ) => (
				<TreeItem key={ page.id } page={ page } depth={ depth } />
			) ) }
			{ ! pages && (
				<li
					className="tinta-tree__more"
					style={ { paddingInlineStart: depth * 12 } }
				>
					<Spinner />
				</li>
			) }
			{ rest > 0 && (
				<li
					className="tinta-tree__more"
					style={ { paddingInlineStart: depth * 12 } }
				>
					<Button
						variant="link"
						isBusy={ isLoading }
						disabled={ isLoading }
						accessibleWhenDisabled
						onClick={ showMore }
					>
						{ sprintf(
							/* translators: %d: number of pages not shown yet. */
							_n(
								'Show %d more page',
								'Show %d more pages',
								rest,
								'tinta'
							),
							rest
						) }
					</Button>
				</li>
			) }
		</ul>
	);
}

/**
 * One page: expand button, icon and title link, actions, then its children when expanded.
 *
 * @param props       Props.
 * @param props.page  Page.
 * @param props.depth Nesting depth.
 */
function TreeItem( { page, depth }: { page: TreePage; depth: number } ) {
	const {
		expanded,
		toggle,
		currentId,
		onOpen,
		onAddSubpage,
		draggedId,
		target,
		justDropped,
	} = useContext( TreeContext )!;
	const draggable = useDraggable( {
		id: page.id,
		disabled: ! config.canCreate,
	} );
	const droppable = useDroppable( { id: page.id } );
	const { openContextMenu } = useDispatch( uiStore );
	const isMenuOpen = useSelect(
		( select ) => select( uiStore ).getContextMenu()?.pageId === page.id,
		[ page.id ]
	);
	const hasChildren = page.subpages > 0 && ! page.database;
	const isExpanded = expanded.has( page.id );
	const title = decodeEntities( page.title ) || __( 'Untitled', 'tinta' );

	const rowClass = [
		'tinta-tree__row',
		draggedId === page.id && 'is-dragging',
		target?.id === page.id && `is-drop-${ target.zone }`,
		isMenuOpen && 'is-menu-open',
	]
		.filter( Boolean )
		.join( ' ' );

	const open = ( event: MouseEvent ) => {
		if ( justDropped.current ) {
			event.preventDefault();
		} else if ( ! isModifiedClick( event ) ) {
			event.preventDefault();
			onOpen( page.id );
		}
	};

	return (
		<li>
			<div
				ref={ ( node ) => {
					draggable.setNodeRef( node );
					droppable.setNodeRef( node );
				} }
				className={ rowClass }
				style={ { paddingInlineStart: depth * 12 } }
				{ ...draggable.listeners }
				onContextMenu={ ( event ) => {
					event.preventDefault();
					openContextMenu( page.id, ...menuPosition( event ) );
				} }
			>
				{ hasChildren ? (
					<Button
						className="tinta-tree__toggle"
						size="small"
						icon={ isExpanded ? chevronDown : chevronRight }
						label={
							isExpanded
								? sprintf(
										/* translators: %s: page title. */
										__( 'Collapse “%s”', 'tinta' ),
										title
									)
								: sprintf(
										/* translators: %s: page title. */
										__( 'Expand “%s”', 'tinta' ),
										title
									)
						}
						aria-expanded={ isExpanded }
						onClick={ () => toggle( page.id ) }
					/>
				) : (
					<span className="tinta-tree__toggle" />
				) }
				<a
					className="tinta-tree__link"
					href={ pageUrl( page.id ) }
					aria-current={ page.id === currentId ? 'page' : undefined }
					onClick={ open }
				>
					<span className="tinta-tree__icon" aria-hidden="true">
						<PageIcon page={ page } />
					</span>
					<span className="tinta-tree__title">{ title }</span>
				</a>
				<PageActions
					pageId={ page.id }
					title={ title }
					level={ depth + 1 }
					onAddSubpage={ () => onAddSubpage( page ) }
				/>
			</div>
			{ hasChildren && isExpanded && (
				<TreeLevel parent={ page.id } depth={ depth + 1 } />
			) }
		</li>
	);
}

/**
 * Whether the click should keep the browser's own behaviour (new tab, new window).
 *
 * @param event Click event.
 */
function isModifiedClick( event: MouseEvent ): boolean {
	return (
		event.button !== 0 ||
		event.metaKey ||
		event.ctrlKey ||
		event.shiftKey ||
		event.altKey
	);
}
