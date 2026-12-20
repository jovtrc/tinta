/**
 * "Move to…": the keyboard way to move a page. Pick a new parent, or the top
 * level; the page goes last among its new siblings. Parents are found on the
 * server as you type; it leaves out pages inside the page itself and pages
 * that would push it past level 5.
 */
import { Button, ComboboxControl, Modal } from '@wordpress/components';
import { useDispatch } from '@wordpress/data';
import { useState } from '@wordpress/element';
import type { KeyboardEvent } from 'react';
import { __, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';

import { store as workspaceStore, type TreePage } from '../store';
import { pathLabel, titleOf, usePageSearch } from '../use-page-search';

const TOP_LEVEL = '0';

interface Option {
	value: string;
	label: string;
}

interface MoveDialogProps {
	page: TreePage;
	onClose: () => void;
}

/**
 * Renders the dialog.
 *
 * @param props         Props.
 * @param props.page    Page to move.
 * @param props.onClose Closes the dialog.
 */
export function MoveDialog( { page, onClose }: MoveDialogProps ) {
	const { movePage } = useDispatch( workspaceStore );
	const { createErrorNotice } = useDispatch( noticesStore );
	const [ search, setSearch ] = useState( '' );
	const [ chosen, setChosen ] = useState< Option | null >( null );
	const { pages } = usePageSearch( search, { moving: page.id } );

	const found = pages.map( ( item ) => ( {
		value: String( item.id ),
		label: pathLabel( item ),
	} ) );
	const options = [
		{ value: TOP_LEVEL, label: __( 'Top level', 'tinta' ) },
		...( chosen ? [ chosen ] : [] ),
		...found.filter( ( option ) => option.value !== chosen?.value ),
	].filter( ( option ) => option.value !== String( page.parent ) );

	const choose = ( value?: string | null ) =>
		setChosen(
			options.find( ( option ) => option.value === value ) ?? null
		);

	const move = async () => {
		onClose();
		try {
			await movePage( page.id, Number( chosen?.value ) );
		} catch {
			createErrorNotice( __( 'The page could not be moved.', 'tinta' ), {
				type: 'snackbar',
			} );
		}
	};

	return (
		<Modal
			title={ sprintf(
				/* translators: %s: page title. */
				__( 'Move “%s”', 'tinta' ),
				titleOf( page )
			) }
			onRequestClose={ onClose }
			size="medium"
			focusOnMount="firstContentElement"
		>
			<div onKeyDownCapture={ closeOnEscape( onClose ) }>
				<ComboboxControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Move inside', 'tinta' ) }
					value={ chosen?.value ?? null }
					options={ options }
					expandOnFocus={ false }
					onFilterValueChange={ setSearch }
					onChange={ choose }
				/>
			</div>
			<div className="tinta-dialog__actions">
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Cancel', 'tinta' ) }
				</Button>
				<Button
					variant="primary"
					disabled={ ! chosen }
					onClick={ move }
				>
					{ __( 'Move', 'tinta' ) }
				</Button>
			</div>
		</Modal>
	);
}

/**
 * Escape closes the dialog once the field's suggestions are closed: core's
 * ComboboxControl keeps Escape for itself, so the Modal never sees it.
 *
 * @param onClose Closes the dialog.
 */
function closeOnEscape( onClose: () => void ) {
	return ( event: KeyboardEvent ) => {
		const field = event.target as HTMLElement;

		if (
			event.key === 'Escape' &&
			field.getAttribute( 'aria-expanded' ) !== 'true'
		) {
			event.stopPropagation();
			onClose();
		}
	};
}
