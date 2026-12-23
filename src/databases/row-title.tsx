/**
 * A database row's icon and title, a link that opens its page.
 */
import { decodeEntities } from '@wordpress/html-entities';
import { __ } from '@wordpress/i18n';
import type { MouseEvent, RefObject } from 'react';

import { pageUrl } from '../app/config';
import { PageIcon } from '../app/page-icon';
import { navigateTo } from '../app/use-page-route';
import { ICON_META } from '../editor/page-header';
import { definitionOf } from './schema';
import type { Row } from './use-rows';

/**
 * A row's title as text.
 *
 * @param row The row.
 */
export function rowTitle( row: Row ): string {
	return (
		decodeEntities( row.title.raw ?? row.title.rendered ) ||
		__( 'Untitled', 'tinta' )
	);
}

/**
 * Renders the link.
 *
 * @param props             Props.
 * @param props.row         The row.
 * @param props.justDropped Whether it was dragged just now, so the click that
 *                          ends the drag opens nothing.
 */
export function RowTitle( {
	row,
	justDropped,
}: {
	row: Row;
	justDropped?: RefObject< boolean >;
} ) {
	const open = ( event: MouseEvent ) => {
		if ( justDropped?.current ) {
			event.preventDefault();
		} else if ( event.button === 0 && ! event.metaKey && ! event.ctrlKey ) {
			event.preventDefault();
			navigateTo( row.id );
		}
	};

	return (
		<a
			className="tinta-table__title"
			href={ pageUrl( row.id ) }
			draggable={ false }
			onClick={ open }
		>
			<span className="tinta-table__icon" aria-hidden="true">
				<PageIcon
					page={ {
						icon: String( row.meta[ ICON_META ] ?? '' ),
						database: !! definitionOf( row.meta ),
					} }
				/>
			</span>
			<span>{ rowTitle( row ) }</span>
		</a>
	);
}
