/**
 * A database page: its icon and title, its own properties when it's a row of
 * another database, the text it had before it was one, and a table of its
 * pages (the rows) with their properties. People who edit pages change the
 * icon and the properties, and add pages.
 */
import { Button, Dropdown } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { RawHTML } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { __ } from '@wordpress/i18n';
import { plus } from '@wordpress/icons';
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
import { DatabaseTable } from './database-table';
import { SavedRowFields } from './row-fields';
import { useContent, useDefinition } from './use-definition';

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
	const createPage = useCreatePage( navigateTo );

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
					<div className="tinta-database__toolbar">
						<h2 className="tinta-database__heading">
							{ __( 'Pages', 'tinta' ) }
						</h2>
						{ config.canCreate && (
							<Button
								size="compact"
								variant="secondary"
								icon={ plus }
								onClick={ () => createPage( pageId ) }
							>
								{ __( 'New page', 'tinta' ) }
							</Button>
						) }
					</div>
					<DatabaseTable
						key={ pageId }
						pageId={ pageId }
						title={ title }
						properties={ definition?.properties ?? [] }
					/>
				</div>
			</div>
		</div>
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
