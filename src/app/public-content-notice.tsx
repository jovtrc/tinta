/**
 * A warning beside the workspace mode toggle when the site already publishes
 * posts or pages: with workspace mode on, only people who log in see them.
 */
import { Notice } from '@wordpress/components';
import { _n, sprintf } from '@wordpress/i18n';

import { config } from './config';

/**
 * Renders the warning, or nothing.
 *
 * @param props               Props.
 * @param props.workspaceMode Whether the toggle is on.
 */
export function PublicContentNotice( {
	workspaceMode,
}: {
	workspaceMode: boolean;
} ) {
	const count = config.setup?.publicContent ?? 0;

	if ( ! workspaceMode || ! count ) {
		return null;
	}

	return (
		<Notice status="warning" isDismissible={ false }>
			{ sprintf(
				/* translators: %d: number of published posts and pages. */
				_n(
					'%d post or page on this site is public. With workspace mode on, only people who log in can see it.',
					'%d posts and pages on this site are public. With workspace mode on, only people who log in can see them.',
					count,
					'tinta'
				),
				count
			) }
		</Notice>
	);
}
