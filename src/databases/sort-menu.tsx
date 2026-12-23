/**
 * The button that sorts a board, whose columns have no headers to sort from:
 * a menu of what to sort by and which way.
 */
import {
	Button,
	Dropdown,
	MenuGroup,
	MenuItem,
	NavigableMenu,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { arrowDown, arrowUp, check } from '@wordpress/icons';

import type { Property } from './schema';
import { TITLE, type Sort } from './views';

/**
 * Renders the button.
 *
 * @param props            Props.
 * @param props.properties The database's properties.
 * @param props.sort       Current order, if not the tree's.
 * @param props.onChange   Changes the order.
 */
export function SortMenu( {
	properties,
	sort,
	onChange,
}: {
	properties: Property[];
	sort?: Sort;
	onChange: ( sort?: Sort ) => void;
} ) {
	const choices = [
		{ by: TITLE, name: __( 'Title', 'tinta' ) },
		...properties.map( ( { id = '', name } ) => ( { by: id, name } ) ),
	];
	const current = choices.find( ( { by } ) => by === sort?.by );
	const item = ( label: string, isSelected: boolean, next?: Sort ) => (
		<MenuItem
			key={ next?.by ?? '' }
			role="menuitemradio"
			isSelected={ isSelected }
			icon={ isSelected ? check : undefined }
			onClick={ () => onChange( next ) }
		>
			{ label }
		</MenuItem>
	);

	return (
		<Dropdown
			popoverProps={ { placement: 'bottom-end' } }
			renderToggle={ ( { isOpen, onToggle } ) => (
				<Button
					size="compact"
					variant="tertiary"
					icon={ sort?.order === 'desc' ? arrowDown : arrowUp }
					aria-expanded={ isOpen }
					aria-haspopup="menu"
					onClick={ onToggle }
				>
					{ current
						? sprintf(
								/* translators: %s: what the pages are sorted by, such as "Due". */
								__( 'Sort: %s', 'tinta' ),
								current.name
							)
						: __( 'Sort', 'tinta' ) }
				</Button>
			) }
			renderContent={ () => (
				<NavigableMenu
					role="menu"
					aria-label={ __( 'Sort by', 'tinta' ) }
				>
					<MenuGroup label={ __( 'Sort by', 'tinta' ) }>
						{ item( __( 'Page order', 'tinta' ), ! sort ) }
						{ choices.map( ( { by, name } ) =>
							item( name, by === sort?.by, {
								by,
								order: sort?.order ?? 'asc',
							} )
						) }
					</MenuGroup>
					{ sort && (
						<MenuGroup label={ __( 'Direction', 'tinta' ) }>
							{ [
								{
									order: 'asc' as const,
									label: __( 'Ascending', 'tinta' ),
								},
								{
									order: 'desc' as const,
									label: __( 'Descending', 'tinta' ),
								},
							].map( ( { order, label } ) => (
								<MenuItem
									key={ order }
									role="menuitemradio"
									isSelected={ sort.order === order }
									icon={
										sort.order === order ? check : undefined
									}
									onClick={ () =>
										onChange( { ...sort, order } )
									}
								>
									{ label }
								</MenuItem>
							) ) }
						</MenuGroup>
					) }
				</NavigableMenu>
			) }
		/>
	);
}
