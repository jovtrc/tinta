/**
 * Confirms turning a database back into a page: its pages show in the
 * sidebar again, as subpages, and its properties go. The values stay in
 * each page, unseen.
 */
import { Button, Modal } from '@wordpress/components';
import { useInstanceId } from '@wordpress/compose';
import { useDispatch } from '@wordpress/data';
import { useState } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { __, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';

import { store as workspaceStore, type TreePage } from '../app/store';

/**
 * Renders the dialog.
 *
 * @param props         Props.
 * @param props.page    Database page.
 * @param props.onClose Closes the dialog.
 */
export function TurnIntoPage( {
	page,
	onClose,
}: {
	page: TreePage;
	onClose: () => void;
} ) {
	const { setDatabase } = useDispatch( workspaceStore );
	const { createErrorNotice } = useDispatch( noticesStore );
	const [ isBusy, setBusy ] = useState( false );
	const messageId = useInstanceId( TurnIntoPage, 'tinta-turn-into-page' );

	const confirm = async () => {
		setBusy( true );
		try {
			await setDatabase( page.id, false );
		} catch {
			createErrorNotice(
				__( 'The database could not be turned into a page.', 'tinta' ),
				{ type: 'snackbar' }
			);
		}
		onClose();
	};

	return (
		<Modal
			title={ __( 'Turn into a page?', 'tinta' ) }
			onRequestClose={ onClose }
			size="small"
			aria={ { describedby: messageId } }
		>
			<p id={ messageId }>
				{ sprintf(
					/* translators: %s: database title. */
					__(
						'The pages in “%s” show in the sidebar again, as its subpages, and its properties are removed.',
						'tinta'
					),
					decodeEntities( page.title ) || __( 'Untitled', 'tinta' )
				) }
			</p>
			<div className="tinta-dialog__actions">
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Cancel', 'tinta' ) }
				</Button>
				<Button
					variant="primary"
					isBusy={ isBusy }
					disabled={ isBusy }
					accessibleWhenDisabled
					onClick={ confirm }
				>
					{ __( 'Turn into page', 'tinta' ) }
				</Button>
			</div>
		</Modal>
	);
}
