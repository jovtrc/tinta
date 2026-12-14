/**
 * Downloads a page as Markdown: one file, or a zip with its subpages.
 */
import apiFetch from '@wordpress/api-fetch';
import { downloadBlob } from '@wordpress/blob';
import { useDispatch } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';

/**
 * A function that exports a page.
 */
export function useExportPage() {
	const { createErrorNotice } = useDispatch( noticesStore );

	return async ( pageId: number ) => {
		try {
			const response = await apiFetch< Response, false >( {
				path: `/tinta/v1/docs/${ pageId }/export`,
				parse: false,
			} );

			downloadBlob(
				fileName( response ),
				await response.blob(),
				response.headers.get( 'Content-Type' ) ?? ''
			);
		} catch {
			createErrorNotice(
				__( 'The page could not be exported.', 'tinta' ),
				{ type: 'snackbar' }
			);
		}
	};
}

/**
 * The name the server gave the file.
 *
 * @param response Response with the file.
 */
function fileName( response: Response ): string {
	const [ , name = 'page.md' ] =
		response.headers
			.get( 'Content-Disposition' )
			?.match( /filename\*=UTF-8''(.+)$/ ) ?? [];

	return decodeURIComponent( name );
}
