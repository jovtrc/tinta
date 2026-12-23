/**
 * Moves a board's cards between columns: each move changes the property the
 * columns come from. A moved card shows in its new column at once, and goes
 * back if it can't be saved. Once the server lists it there, the server says
 * where it is again.
 */
import { speak } from '@wordpress/a11y';
import { store as coreStore } from '@wordpress/core-data';
import { useDispatch } from '@wordpress/data';
import { useCallback, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';

import { POST_TYPE } from '../app/config';
import { valuesOf, VALUES_META, type Property } from './schema';
import type { Row } from './use-rows';

interface Move {
	row: Row;
	to: number | null;
}

export interface CardMoves {
	focusedId: number;
	cardsIn: ( value: number | null, rows: Row[] ) => Row[];
	settle: ( value: number | null, rows: Row[] ) => void;
	move: (
		row: Row,
		column: { value: number | null; name: string },
		takesFocus?: boolean
	) => void;
}

/**
 * The moves made since the board opened, and the function that makes them.
 *
 * @param property Property the columns come from.
 */
export function useCardMoves( property: Property ): CardMoves {
	const id = property.id ?? '';
	const [ moves, setMoves ] = useState< Record< number, Move > >( {} );
	const [ focusedId, setFocusedId ] = useState( 0 );
	const { saveEntityRecord } = useDispatch( coreStore );
	const { createErrorNotice } = useDispatch( noticesStore );

	const columnOf = ( row: Row ) =>
		row.id in moves ? moves[ row.id ].to : savedColumn( row, id );

	const settle = useCallback(
		( value: number | null, rows: Row[] ) =>
			setMoves( ( all ) => {
				const arrived = rows.filter(
					( row ) =>
						all[ row.id ]?.to === value &&
						savedColumn( row, id ) === value
				);

				return arrived.length
					? without(
							all,
							arrived.map( ( row ) => row.id )
						)
					: all;
			} ),
		[ id ]
	);

	return {
		focusedId,

		/**
		 * Forgets the moves to a column that the server lists there.
		 *
		 * @param value Option the column is for.
		 * @param rows  Rows the server lists in it.
		 */
		settle,

		/**
		 * A column's cards: the ones moved there that the server hasn't listed
		 * yet, then its rows but the ones moved away.
		 *
		 * @param value Option the column is for.
		 * @param rows  Rows the server lists in it.
		 */
		cardsIn: ( value, rows ) => {
			const listed = new Set( rows.map( ( row ) => row.id ) );
			const moved = Object.values( moves ).filter(
				( { row, to } ) => to === value && ! listed.has( row.id )
			);

			return [
				...moved.map( ( { row } ) => row ),
				...rows.filter( ( row ) => columnOf( row ) === value ),
			];
		},

		/**
		 * Moves a card and saves it.
		 *
		 * @param row        The page.
		 * @param column     Column it goes to.
		 * @param takesFocus Whether focus follows it, for moves from its menu.
		 */
		move: ( row, column, takesFocus = false ) => {
			const before = moves[ row.id ];

			setFocusedId( takesFocus ? row.id : 0 );
			if ( column.value === columnOf( row ) ) {
				return;
			}

			setMoves( ( all ) => ( {
				...all,
				[ row.id ]: { row, to: column.value },
			} ) );
			saveEntityRecord(
				'postType',
				POST_TYPE,
				{
					id: row.id,
					meta: { [ VALUES_META ]: { [ id ]: column.value } },
				},
				{ throwOnError: true }
			).then(
				() =>
					speak(
						sprintf(
							/* translators: %s: name of the column a card moved to. */
							__( 'Moved to “%s”.', 'tinta' ),
							column.name
						)
					),
				( error: { message?: string } ) => {
					setMoves( ( all ) =>
						before
							? { ...all, [ row.id ]: before }
							: without( all, [ row.id ] )
					);
					createErrorNotice(
						error?.message ||
							__( 'The page could not be moved.', 'tinta' ),
						{ type: 'snackbar' }
					);
				}
			);
		},
	};
}

/**
 * The column a row's saved value puts it in.
 *
 * @param row The row.
 * @param id  Property the columns come from.
 */
function savedColumn( row: Row, id: string ): number | null {
	return ( valuesOf( row.meta )[ id ] as number | undefined ) ?? null;
}

/**
 * The moves but some rows'.
 *
 * @param moves  Moves by row.
 * @param rowIds Rows to leave out.
 */
function without(
	moves: Record< number, Move >,
	rowIds: number[]
): Record< number, Move > {
	return Object.fromEntries(
		Object.entries( moves ).filter(
			( [ rowId ] ) => ! rowIds.includes( Number( rowId ) )
		)
	);
}
