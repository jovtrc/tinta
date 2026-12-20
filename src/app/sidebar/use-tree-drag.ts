/**
 * Drag and drop in the page tree, like Notion: drop on the top or bottom
 * quarter of a page to go above or below it, in the middle to go inside it.
 * Targets that would put a page inside itself, or past level 5, are skipped;
 * how deep the dragged page's subtree goes is asked of the server when the
 * drag starts, since the browser may not have loaded it.
 */
import {
	PointerSensor,
	useSensor,
	useSensors,
	type DragEndEvent,
	type DragMoveEvent,
	type DragStartEvent,
} from '@dnd-kit/core';
import { useDispatch, useSelect } from '@wordpress/data';
import { useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';

import { MAX_DEPTH } from '../config';
import { store as workspaceStore, type Level, type TreePage } from '../store';
import { trailOf } from '../store/tree-state';
import { measureSubtree } from '../use-subtree';

export type DropZone = 'before' | 'after' | 'inside';

export interface DropTarget {
	id: number;
	zone: DropZone;
}

interface Dragged {
	id: number;
	height: number;
}

/**
 * Drag state and handlers for the tree's DndContext.
 *
 * @param onExpand Expands a page, after dropping inside it.
 */
export function useTreeDrag( onExpand: ( pageId: number ) => void ) {
	const [ dragged, setDragged ] = useState< Dragged | null >( null );
	const [ target, setTarget ] = useState< DropTarget | null >( null );
	const justDropped = useRef( false );
	const sensors = useSensors(
		useSensor( PointerSensor, { activationConstraint: { distance: 6 } } )
	);
	const pages = useSelect(
		( select ) => select( workspaceStore ).getPagesById(),
		[]
	);
	const { getLevel } = useSelect( workspaceStore );
	const { movePage } = useDispatch( workspaceStore );
	const { createErrorNotice } = useDispatch( noticesStore );

	const reset = () => {
		setDragged( null );
		setTarget( null );
	};

	const onDragStart = ( event: DragStartEvent ) => {
		const id = Number( event.active.id );
		setDragged( { id, height: 1 } );

		if ( pages[ id ]?.subpages ) {
			measureSubtree( id )
				.then( ( { height } ) =>
					setDragged( ( current ) =>
						current?.id === id ? { id, height } : current
					)
				)
				.catch( () => undefined );
		}
	};

	const onDragEnd = async ( event: DragEndEvent ) => {
		const drop = dragged && findTarget( event, dragged, pages );
		reset();
		justDropped.current = true;
		setTimeout( () => ( justDropped.current = false ) );

		if ( ! drop ) {
			return;
		}

		const pageId = Number( event.active.id );
		const { parent, position } = placement( pageId, drop, pages, getLevel );
		if ( drop.zone === 'inside' ) {
			onExpand( drop.id );
		}

		try {
			await movePage( pageId, parent, position );
		} catch {
			createErrorNotice( __( 'The page could not be moved.', 'tinta' ), {
				type: 'snackbar',
			} );
		}
	};

	return {
		sensors,
		draggedId: dragged?.id ?? 0,
		target,
		justDropped,
		handlers: {
			onDragStart,
			onDragMove: ( event: DragMoveEvent ) =>
				setTarget( dragged && findTarget( event, dragged, pages ) ),
			onDragEnd,
			onDragCancel: reset,
		},
	};
}

/**
 * Where the pointer would drop the dragged page, if it may go there.
 *
 * @param event   Drag event.
 * @param dragged Dragged page and how deep its subtree goes.
 * @param pages   Known pages.
 */
function findTarget(
	event: DragMoveEvent | DragEndEvent,
	dragged: Dragged,
	pages: Record< number, TreePage >
): DropTarget | null {
	const { over, activatorEvent, delta } = event;
	const overPage = pages[ Number( over?.id ) ];
	const trail = overPage ? trailOf( overPage.id, pages ) : [];

	if (
		! over ||
		! overPage ||
		trail.some( ( { id } ) => id === dragged.id )
	) {
		return null;
	}

	const pointerY = ( activatorEvent as PointerEvent ).clientY + delta.y;
	const ratio = ( pointerY - over.rect.top ) / over.rect.height;
	const zone: DropZone =
		( ratio < 0.25 && 'before' ) || ( ratio > 0.75 && 'after' ) || 'inside';
	const parentLevel = zone === 'inside' ? trail.length : trail.length - 1;

	if ( parentLevel + dragged.height > MAX_DEPTH ) {
		return null;
	}

	return { id: overPage.id, zone };
}

/**
 * New parent and position for a drop; inside a page, it goes last.
 *
 * @param pageId Dragged page.
 * @param drop   Drop target.
 * @param pages  Known pages.
 * @param levels Reads a loaded level.
 */
function placement(
	pageId: number,
	drop: DropTarget,
	pages: Record< number, TreePage >,
	levels: ( parent: number ) => Level | undefined
): { parent: number; position?: number } {
	const over = pages[ drop.id ];

	if ( drop.zone === 'inside' ) {
		return { parent: over.id };
	}

	const siblings = ( levels( over.parent )?.ids ?? [] ).filter(
		( id ) => id !== pageId
	);
	const index = siblings.indexOf( over.id );

	return {
		parent: over.parent,
		position: drop.zone === 'before' ? index : index + 1,
	};
}
