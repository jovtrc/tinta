/**
 * A database page: its icon and title, its own properties when it's a row of
 * another database, the text it had before it was one, and its pages (the
 * rows) with their properties, as the open view shows them. People who edit
 * pages change the icon and the properties, save views, and add pages.
 */
import { Button, Dropdown, Spinner } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { RawHTML } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { __ } from '@wordpress/i18n';
import { store as noticesStore } from '@wordpress/notices';

import { config } from '../app/config';
import { PageMenu } from '../app/sidebar/page-menu';
import { SidebarToggle } from '../app/sidebar/sidebar-toggle';
import { store as workspaceStore, type TreePage } from '../app/store';
import { store as prefsStore } from '../app/store/prefs';
import { store as uiStore } from '../app/store/ui';
import { useCreatePage } from '../app/use-create-page';
import { navigateTo } from '../app/use-page-route';
import { Breadcrumbs } from '../editor/breadcrumbs';
import { EmojiPicker } from '../editor/emoji-picker';
import { LoadingPage } from '../editor/page-message';
import { ICON_META } from '../editor/page-header';
import { DatabaseBoard } from './database-board';
import { DatabaseTable } from './database-table';
import { SavedRowFields } from './row-fields';
import type { Property } from './schema';
import { useContent, useDefinition } from './use-definition';
import { useView } from './use-view';
import { ViewBar } from './view-bar';

/**
 * Renders the database page.
 *
 * @param props        Props.
 * @param props.pageId Database page ID.
 */
export function DatabaseView( { pageId }: { pageId: number } ) {
	const page = useSelect(
		( select ) => select( workspaceStore ).getPage( pageId ),
		[ pageId ]
	);
	const definition = useDefinition( pageId );
	const content = useContent( pageId );
	const { openDialog } = useDispatch( uiStore );

	if ( ! page ) {
		return <LoadingPage />;
	}

	const title = decodeEntities( page.title ) || __( 'Untitled', 'tinta' );
	const hasNoProperties = definition?.properties.length === 0;

	return (
		<div className="tinta-editor">
			<div className="tinta-editor__header">
				<SidebarToggle />
				<Breadcrumbs pageId={ pageId } />
				<div className="tinta-editor__spacer" />
				{ config.canCreate && (
					<Button
						size="compact"
						variant="secondary"
						onClick={ () => openDialog( 'properties', pageId ) }
					>
						{ __( 'Properties', 'tinta' ) }
					</Button>
				) }
				<PageMenu
					pageId={ pageId }
					label={ __( 'Page actions', 'tinta' ) }
					size="compact"
				/>
			</div>
			<div className="tinta-reader">
				<div className="tinta-reader__page tinta-database">
					<DatabaseIcon page={ page } />
					<h1 className="tinta-reader__title">{ title }</h1>
					<SavedRowFields
						pageId={ pageId }
						parentId={ page.parent }
					/>
					{ content && (
						<RawHTML className="tinta-reader__content">
							{ content }
						</RawHTML>
					) }
					{ hasNoProperties && config.canCreate && (
						<p className="tinta-database__properties">
							{ __(
								'No properties yet. Add some, like a status or a date, and each page here gets them.',
								'tinta'
							) }
						</p>
					) }
					{ definition ? (
						<DatabasePages
							key={ pageId }
							pageId={ pageId }
							title={ title }
							properties={ definition.properties }
						/>
					) : (
						<Spinner />
					) }
				</div>
			</div>
		</div>
	);
}

/**
 * The database's pages, as the open view shows them.
 *
 * @param props            Props.
 * @param props.pageId     Database page ID.
 * @param props.title      Database title.
 * @param props.properties The database's properties.
 */
function DatabasePages( {
	pageId,
	title,
	properties,
}: {
	pageId: number;
	title: string;
	properties: Property[];
} ) {
	const current = useView( pageId, properties );
	const createPage = useCreatePage( navigateTo );
	const groupedBy = properties.find(
		( { id } ) => id === current.view.group_by
	);

	return (
		<>
			<ViewBar
				current={ current }
				properties={ properties }
				onNewPage={ () => createPage( pageId ) }
			/>
			{ groupedBy ? (
				<DatabaseBoard
					key={ `${ current.id }/${ groupedBy.id }` }
					pageId={ pageId }
					title={ title }
					properties={ properties }
					view={ current.view }
					groupedBy={ groupedBy }
				/>
			) : (
				<DatabaseTable
					pageId={ pageId }
					title={ title }
					properties={ properties }
					current={ current }
				/>
			) }
		</>
	);
}

/**
 * The database's icon: a picker for people who edit pages.
 *
 * @param props      Props.
 * @param props.page Database page.
 */
function DatabaseIcon( { page }: { page: TreePage } ) {
	const recent = useSelect(
		( select ) => select( prefsStore ).getPrefs().emojis,
		[]
	);
	const { savePage } = useDispatch( workspaceStore );
	const { rememberEmoji } = useDispatch( prefsStore );
	const { createErrorNotice } = useDispatch( noticesStore );

	if ( ! config.canCreate ) {
		return page.icon ? (
			<div className="tinta-reader__icon" aria-hidden="true">
				{ page.icon }
			</div>
		) : null;
	}

	const setIcon = ( icon: string ) =>
		savePage( page.id, { icon }, { meta: { [ ICON_META ]: icon } } ).catch(
			() =>
				createErrorNotice(
					__( 'The icon could not be saved.', 'tinta' ),
					{
						type: 'snackbar',
					}
				)
		);

	return (
		<Dropdown
			popoverProps={ { placement: 'bottom-start' } }
			renderToggle={ ( { isOpen, onToggle } ) => (
				<Button
					className={
						page.icon
							? 'tinta-database__icon'
							: 'tinta-database__add-icon'
					}
					aria-expanded={ isOpen }
					label={
						page.icon ? __( 'Change icon', 'tinta' ) : undefined
					}
					onClick={ onToggle }
				>
					{ page.icon || __( 'Add icon', 'tinta' ) }
				</Button>
			) }
			renderContent={ ( { onClose } ) => (
				<EmojiPicker
					recent={ recent }
					selected={ page.icon }
					hasIcon={ !! page.icon }
					onSelect={ ( emoji ) => {
						setIcon( emoji );
						rememberEmoji( emoji );
						onClose();
					} }
					onRemove={ () => {
						setIcon( '' );
						onClose();
					} }
				/>
			) }
		/>
	);
}
