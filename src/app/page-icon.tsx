/**
 * A page's icon in lists and breadcrumbs: its emoji, or a page or table
 * outline for a page or database without one.
 */
import { Icon, page as pageIcon, table } from '@wordpress/icons';

import type { TreePage } from './store';

/**
 * Renders the icon.
 *
 * @param props      Props.
 * @param props.page Page.
 * @param props.size Outline size, in pixels.
 */
export function PageIcon( {
	page,
	size = 18,
}: {
	page: Pick< TreePage, 'icon' | 'database' >;
	size?: number;
} ) {
	return page.icon ? (
		<>{ page.icon }</>
	) : (
		<Icon icon={ page.database ? table : pageIcon } size={ size } />
	);
}
