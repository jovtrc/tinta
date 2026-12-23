/**
 * A database's pages as cards, in a column for each option of a status or
 * select property. Dragging a card to another column, or choosing the column
 * in its menu, changes the property. Columns filter and sort on the server,
 * like the table, and load once they're first on screen.
 */
import {
	DndContext,
	DragOverlay,
	pointerWithin,
	PointerSensor,
	useDraggable,
	useDroppable,
	useSensor,
	useSensors,
	type DragEndEvent,
} from '@dnd-kit/core';
import {
	Button,
	DropdownMenu,
	MenuGroup,
	MenuItem,
	Spinner,
} from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { check, moreVertical } from '@wordpress/icons';
import type { RefObject } from 'react';

import { config } from '../app/config';
import { OptionPill, PropertyValue } from './row-properties';
import { RowTitle, rowTitle } from './row-title';
import { valuesOf, type Property, type PropertyOption } from './schema';
import { useCardMoves, type CardMoves } from './use-card-moves';
import { usePeople, type Person } from './use-people';
import { useRows, type Row } from './use-rows';
import type { View } from './views';

/**
 * A column: the option its cards have, or null for the cards without one.
 */
interface Column {
	value: number | null;
	name: string;
	option?: PropertyOption;
}

interface BoardProps {
	pageId: number;
	title: string;
	properties: Property[];
	view: View;
}

/**
 * Renders the board.
 *
 * @param props            Props.
 * @param props.pageId     Database page ID.
 * @param props.title      Database title.
 * @param props.properties The database's properties.
 * @param props.view       The open view.
 * @param props.groupedBy  Property the columns come from.
 */
export function DatabaseBoard( {
	pageId,
	title,
	properties,
	view,
	groupedBy,
}: BoardProps & { groupedBy: Property } ) {
	const moves = useCardMoves( groupedBy );
	const justDropped = useRef( false );
	const [ dragged, setDragged ] = useState< Row | null >( null );
	const sensors = useSensors(
		useSensor( PointerSensor, { activationConstraint: { distance: 6 } } )
	);
	const shown = properties.filter( ( { id } ) => id !== groupedBy.id );
	const people = usePeople( shown.some( ( { type } ) => type === 'person' ) );
	const columns = columnsOf( groupedBy );

	const drop = ( { active, over }: DragEndEvent ) => {
		const column = over?.data.current as Column | undefined;

		setDragged( null );
		justDropped.current = true;
		setTimeout( () => ( justDropped.current = false ) );
		if ( column ) {
			moves.move( active.data.current as Row, column );
		}
	};

	return (
		<DndContext
			sensors={ sensors }
			collisionDetection={ pointerWithin }
			onDragStart={ ( { active } ) =>
				setDragged( active.data.current as Row )
			}
			onDragEnd={ drop }
			onDragCancel={ () => setDragged( null ) }
		>
			<div
				className="tinta-board"
				role="group"
				aria-label={ sprintf(
					/* translators: %s: database title. */
					__( 'Pages in “%s”', 'tinta' ),
					title
				) }
			>
				{ columns.map( ( column ) => (
					<BoardColumn
						key={ column.value ?? 0 }
						pageId={ pageId }
						view={ view }
						groupedBy={ groupedBy }
						column={ column }
						columns={ columns }
						properties={ shown }
						people={ people }
						moves={ moves }
						justDropped={ justDropped }
					/>
				) ) }
			</div>
			<DragOverlay dropAnimation={ null }>
				{ dragged && (
					<div className="tinta-card is-dragged">
						<RowTitle row={ dragged } />
						<CardValues
							row={ dragged }
							properties={ shown }
							people={ people }
						/>
					</div>
				) }
			</DragOverlay>
		</DndContext>
	);
}

/**
 * The columns a property gives: the pages without a value, then its options.
 *
 * @param property Property.
 */
function columnsOf( property: Property ): Column[] {
	return [
		{
			value: null,
			name: sprintf(
				/* translators: %s: property name. The column of pages without a value for it. */
				__( 'No %s', 'tinta' ),
				property.name
			),
		},
		...( property.options ?? [] ).map( ( option ) => ( {
			value: option.id ?? 0,
			name: option.name,
			option,
		} ) ),
	];
}

/**
 * A column: its name, how many pages it has, and their cards.
 *
 * @param props             Props.
 * @param props.pageId      Database page ID.
 * @param props.view        The open view.
 * @param props.groupedBy   Property the columns come from.
 * @param props.column      The column.
 * @param props.columns     Every column, for the cards' menus.
 * @param props.properties  Properties the cards show.
 * @param props.people      People a person property can name.
 * @param props.moves       Cards moved on this screen, and what moves them.
 * @param props.justDropped Whether a card was dropped just now.
 */
function BoardColumn( {
	pageId,
	view,
	groupedBy,
	column,
	columns,
	properties,
	people,
	moves,
	justDropped,
}: {
	pageId: number;
	view: View;
	groupedBy: Property;
	column: Column;
	columns: Column[];
	properties: Property[];
	people: Person[];
	moves: CardMoves;
	justDropped: RefObject< boolean >;
} ) {
	const element = useRef< HTMLElement | null >( null );
	const isSeen = useSeen( element );
	const [ pages, setPages ] = useState( 1 );
	const { setNodeRef, isOver } = useDroppable( {
		id: `column-${ column.value ?? 0 }`,
		data: column,
	} );
	const { shown, isLoading, hasFailed } = useRows(
		pageId,
		{
			sort: view.sort,
			filters: [
				...view.filters,
				{
					property: groupedBy.id ?? '',
					operator: column.value === null ? 'is_empty' : 'is',
					value: column.value === null ? [] : [ column.value ],
				},
			],
		},
		isSeen
			? Array.from( { length: pages }, ( _, index ) => index + 1 )
			: [],
		CARDS_PER_PAGE
	);
	const { cardsIn, settle } = moves;
	const cards = cardsIn( column.value, shown?.rows ?? [] );
	const rest = shown ? shown.total - shown.rows.length : 0;

	useEffect( () => {
		settle( column.value, shown?.rows ?? [] );
	}, [ settle, column.value, shown ] );

	return (
		<section
			ref={ ( node ) => {
				element.current = node;
				setNodeRef( node );
			} }
			className={ `tinta-board__column${ isOver ? ' is-over' : '' }` }
			aria-label={ column.name }
			aria-busy={ isLoading }
		>
			<h2 className="tinta-board__heading">
				{ column.option ? (
					<OptionPill option={ column.option } />
				) : (
					column.name
				) }
				{ shown && (
					<span className="tinta-board__count">{ shown.total }</span>
				) }
			</h2>
			{ hasFailed && (
				<p className="tinta-database__empty">
					{ __(
						'The pages could not be loaded. Try again in a minute.',
						'tinta'
					) }
				</p>
			) }
			<ul className="tinta-board__cards">
				{ cards.map( ( row ) => (
					<Card
						key={ row.id }
						row={ row }
						column={ column }
						columns={ columns }
						properties={ properties }
						people={ people }
						moves={ moves }
						justDropped={ justDropped }
					/>
				) ) }
			</ul>
			{ isSeen && isLoading && ! hasFailed && <Spinner /> }
			{ rest > 0 && ! isLoading && (
				<Button
					size="compact"
					variant="tertiary"
					onClick={ () => setPages( pages + 1 ) }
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
			) }
		</section>
	);
}

const CARDS_PER_PAGE = 20;

/**
 * Whether an element has been on screen yet.
 *
 * @param element The element.
 */
function useSeen( element: RefObject< HTMLElement | null > ): boolean {
	const [ isSeen, setSeen ] = useState( false );

	useEffect( () => {
		if ( isSeen || ! element.current ) {
			return;
		}

		const observer = new IntersectionObserver( ( entries ) =>
			setSeen( entries.some( ( { isIntersecting } ) => isIntersecting ) )
		);
		observer.observe( element.current );

		return () => observer.disconnect();
	}, [ element, isSeen ] );

	return isSeen;
}

/**
 * A page of the database as a card, with the menu that moves it.
 *
 * @param props             Props.
 * @param props.row         The page.
 * @param props.column      The column it's in.
 * @param props.columns     Every column.
 * @param props.properties  Properties it shows.
 * @param props.people      People a person property can name.
 * @param props.moves       What moves it.
 * @param props.justDropped Whether a card was dropped just now.
 */
function Card( {
	row,
	column,
	columns,
	properties,
	people,
	moves,
	justDropped,
}: {
	row: Row;
	column: Column;
	columns: Column[];
	properties: Property[];
	people: Person[];
	moves: CardMoves;
	justDropped: RefObject< boolean >;
} ) {
	const card = useRef< HTMLLIElement | null >( null );
	const { setNodeRef, listeners, isDragging } = useDraggable( {
		id: row.id,
		data: row,
		disabled: ! config.canCreate,
	} );
	const takesFocus = moves.focusedId === row.id;

	useEffect( () => {
		if ( takesFocus ) {
			card.current?.querySelector( 'a' )?.focus();
		}
	}, [ takesFocus ] );

	return (
		<li
			ref={ ( node ) => {
				card.current = node;
				setNodeRef( node );
			} }
			className={ `tinta-card${ isDragging ? ' is-dragging' : '' }` }
			{ ...listeners }
		>
			<RowTitle row={ row } justDropped={ justDropped } />
			<CardValues
				row={ row }
				properties={ properties }
				people={ people }
			/>
			{ config.canCreate && (
				<DropdownMenu
					className="tinta-card__menu"
					icon={ moreVertical }
					label={ sprintf(
						/* translators: %s: page title. */
						__( 'Move “%s”', 'tinta' ),
						rowTitle( row )
					) }
					toggleProps={ { size: 'small' } }
				>
					{ ( { onClose } ) => (
						<MenuGroup label={ __( 'Move to', 'tinta' ) }>
							{ columns.map( ( item ) => (
								<MenuItem
									key={ item.value ?? 0 }
									role="menuitemradio"
									isSelected={ item.value === column.value }
									icon={
										item.value === column.value
											? check
											: undefined
									}
									onClick={ () => {
										onClose();
										moves.move( row, item, true );
									} }
								>
									{ item.name }
								</MenuItem>
							) ) }
						</MenuGroup>
					) }
				</DropdownMenu>
			) }
		</li>
	);
}

/**
 * The values a card shows: the ones the page has. Numbers and checkboxes say
 * little alone, so they come with their property's name.
 *
 * @param props            Props.
 * @param props.row        The page.
 * @param props.properties Properties to show.
 * @param props.people     People a person property can name.
 */
function CardValues( {
	row,
	properties,
	people,
}: {
	row: Row;
	properties: Property[];
	people: Person[];
} ) {
	const values = valuesOf( row.meta );
	const filled = properties.filter( ( { id = '' } ) => values[ id ] );

	if ( ! filled.length ) {
		return null;
	}

	return (
		<dl className="tinta-card__values">
			{ filled.map( ( property ) => (
				<div key={ property.id } className={ `is-${ property.type }` }>
					<dt
						className={
							[ 'number', 'checkbox' ].includes( property.type )
								? undefined
								: 'screen-reader-text'
						}
					>
						{ property.name }
					</dt>
					<dd>
						<PropertyValue
							property={ property }
							value={ values[ property.id ?? '' ] }
							people={ people }
						/>
					</dd>
				</div>
			) ) }
		</dl>
	);
}
