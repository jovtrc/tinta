/**
 * Confirms moving a page, and its subpages, to the trash. The server counts
 * the subpages: the browser may not have loaded them.
 */
import { Button, Modal } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { useInstanceId } from '@wordpress/compose';
import { useState } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { __, _n, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';

import { store as workspaceStore, type TreePage } from '../store';
import { useSubtree } from '../use-subtree';

interface TrashConfirmProps {
	page: TreePage;
	currentId: number;
	onOpen: ( pageId: number ) => void;
	onClose: () => void;
}

/**
 * Renders the dialog. If the open page goes to the trash, opens its parent,
 * or the first page left.
 *
 * @param props           Props.
 * @param props.page      Page to trash.
 * @param props.currentId Open page.
 * @param props.onOpen    Opens a page.
 * @param props.onClose   Closes the dialog.
 */
export function TrashConfirm( {
	page,
	currentId,
	onOpen,
	onClose,
}: TrashConfirmProps ) {
	const { isOpenInside, next } = useSelect(
		( select ) => {
			const { getTrail, getChildren } = select( workspaceStore );

			return {
				isOpenInside: getTrail( currentId ).some(
					( { id } ) => id === page.id
				),
				next: getChildren( 0 )?.find( ( { id } ) => id !== page.id ),
			};
		},
		[ currentId, page.id ]
	);
	const { trashPage } = useDispatch( workspaceStore );
	const { createErrorNotice } = useDispatch( noticesStore );
	const [ isBusy, setBusy ] = useState( false );
	const subpages = useSubtree( page.id )?.inside ?? page.subpages;
	const messageId = useInstanceId( TrashConfirm, 'tinta-trash-confirm' );
	const title = decodeEntities( page.title ) || __( 'Untitled', 'tinta' );

	const confirm = async () => {
		setBusy( true );
		try {
			await trashPage( page.id );
			if ( isOpenInside ) {
				onOpen( page.parent || next?.id || 0 );
			}
		} catch {
			createErrorNotice(
				__( 'The page could not be moved to the trash.', 'tinta' ),
				{ type: 'snackbar' }
			);
		}
		onClose();
	};

	return (
		<Modal
			title={ __( 'Move to trash?', 'tinta' ) }
			onRequestClose={ onClose }
			size="small"
			aria={ { describedby: messageId } }
		>
			<p id={ messageId }>
				{ subpages
					? sprintf(
							/* translators: 1: page title, 2: number of subpages. */
							_n(
								'“%1$s” and its %2$d subpage go to the trash.',
								'“%1$s” and its %2$d subpages go to the trash.',
								subpages,
								'tinta'
							),
							title,
							subpages
						)
					: sprintf(
							/* translators: %s: page title. */
							__( '“%s” goes to the trash.', 'tinta' ),
							title
						) }
			</p>
			<div className="tinta-dialog__actions">
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Cancel', 'tinta' ) }
				</Button>
				<Button
					variant="primary"
					isDestructive
					isBusy={ isBusy }
					disabled={ isBusy }
					onClick={ confirm }
				>
					{ __( 'Move to trash', 'tinta' ) }
				</Button>
			</div>
		</Modal>
	);
}
