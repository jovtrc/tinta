/**
 * Imports Markdown files, or zips of them, as pages: under a page, or at the
 * top level.
 */
import apiFetch from '@wordpress/api-fetch';
import {
	Button,
	DropZone,
	FormFileUpload,
	Modal,
	Notice,
} from '@wordpress/components';
import { useDispatch } from '@wordpress/data';
import { useState } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { __, _n, sprintf } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';

import { store as workspaceStore, type TreePage } from '../store';

interface ImportDialogProps {
	parent?: TreePage;
	onOpen: ( pageId: number ) => void;
	onClose: () => void;
}

/**
 * Renders the dialog.
 *
 * @param props         Props.
 * @param props.parent  Page the new ones go under; none for the top level.
 * @param props.onOpen  Opens a page.
 * @param props.onClose Closes the dialog.
 */
export function ImportDialog( { parent, onOpen, onClose }: ImportDialogProps ) {
	const [ isImporting, setIsImporting ] = useState( false );
	const [ error, setError ] = useState( '' );
	const { refreshPages } = useDispatch( workspaceStore );
	const { createSuccessNotice } = useDispatch( noticesStore );

	const importFiles = async ( files: File[] ) => {
		if ( ! files.length ) {
			return;
		}

		const body = new FormData();
		body.append( 'parent', String( parent?.id ?? 0 ) );
		files.forEach( ( file ) => body.append( 'files[]', file ) );

		setError( '' );
		setIsImporting( true );
		try {
			const { ids } = await apiFetch< { ids: number[] } >( {
				path: '/tinta/v1/import',
				method: 'POST',
				body,
			} );

			refreshPages();
			onClose();
			onOpen( ids[ 0 ] );
			createSuccessNotice(
				sprintf(
					/* translators: %d: number of pages. */
					_n(
						'%d page imported.',
						'%d pages imported.',
						ids.length,
						'tinta'
					),
					ids.length
				),
				{ type: 'snackbar' }
			);
		} catch ( failure ) {
			setError(
				( failure as Error ).message ||
					__( 'The files could not be imported.', 'tinta' )
			);
			setIsImporting( false );
		}
	};

	return (
		<Modal
			title={ __( 'Import Markdown', 'tinta' ) }
			onRequestClose={ onClose }
			size="small"
		>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			<p className="tinta-dialog__note">
				{ parent
					? sprintf(
							/* translators: %s: page title. */
							__( 'The new pages go under “%s”.', 'tinta' ),
							decodeEntities( parent.title ) ||
								__( 'Untitled', 'tinta' )
						)
					: __( 'The new pages go at the top level.', 'tinta' ) }
			</p>
			<div className="tinta-import">
				<DropZone onFilesDrop={ importFiles } />
				<p>
					{ __(
						'Each .md file becomes a page. In a .zip, folders become pages with subpages.',
						'tinta'
					) }
				</p>
				<FormFileUpload
					accept=".md,.markdown,.zip"
					multiple
					onChange={ ( event ) =>
						importFiles(
							Array.from( event.currentTarget.files ?? [] )
						)
					}
					render={ ( { openFileDialog } ) => (
						<Button
							__next40pxDefaultSize
							variant="primary"
							isBusy={ isImporting }
							disabled={ isImporting }
							accessibleWhenDisabled
							onClick={ openFileDialog }
						>
							{ isImporting
								? __( 'Importing…', 'tinta' )
								: __( 'Choose files', 'tinta' ) }
						</Button>
					) }
				/>
			</div>
		</Modal>
	);
}
