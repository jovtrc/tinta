/**
 * A database page: its icon and title, its own properties when it's a row of
 * another database, the text it had before it was one, the names of its
 * properties, and its pages (the rows), a hundred at a time, in the tree's
 * order. People who edit pages change the icon and the properties, and add
 * pages. Each row shows its values when it opens.
 */
import { Button, Dropdown, Spinner } from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import { RawHTML, useState } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { __, _n, sprintf } from '@wordpress/i18n';
import { plus } from '@wordpress/icons';
import { store as noticesStore } from '@wordpress/notices';
import type { MouseEvent } from 'react';

import { config, pageUrl } from '../app/config';
import { PageIcon } from '../app/page-icon';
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
	const names = definition?.properties.map( ( { name } ) => name ) ?? [];
	const emptyNote =
		definition && config.canCreate
			? __(
					'No properties yet. Add some, like a status or a date, and each page here gets them.',
					'tinta'
				)
			: '';
	const note = names.length ? names.join( ' · ' ) : emptyNote;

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
					{ note && (
						<p className="tinta-database__properties">{ note }</p>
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
					<RowList pageId={ pageId } title={ title } />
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

/**
 * The database's pages, loaded a hundred at a time.
 *
 * @param props        Props.
 * @param props.pageId Database page ID.
 * @param props.title  Database title.
 */
function RowList( { pageId, title }: { pageId: number; title: string } ) {
	const { rows, rest } = useSelect(
		( select ) => {
			const { getChildren, getLevel } = select( workspaceStore );
			const children = getChildren( pageId );
			const level = children && getLevel( pageId );

			return {
				rows: children,
				rest: level ? level.total - level.ids.length : 0,
			};
		},
		[ pageId ]
	);
	const { loadMore } = useDispatch( workspaceStore );
	const [ isLoading, setLoading ] = useState( false );

	if ( ! rows ) {
		return <Spinner />;
	}

	if ( ! rows.length ) {
		return (
			<p className="tinta-database__empty">
				{ __( 'No pages yet.', 'tinta' ) }
			</p>
		);
	}

	const open = ( event: MouseEvent, id: number ) => {
		if ( event.button === 0 && ! event.metaKey && ! event.ctrlKey ) {
			event.preventDefault();
			navigateTo( id );
		}
	};

	return (
		<>
			<ul
				className="tinta-database__rows"
				aria-label={ sprintf(
					/* translators: %s: database title. */
					__( 'Pages in “%s”', 'tinta' ),
					title
				) }
			>
				{ rows.map( ( row ) => (
					<li key={ row.id }>
						<a
							className="tinta-database__row"
							href={ pageUrl( row.id ) }
							onClick={ ( event ) => open( event, row.id ) }
						>
							<span
								className="tinta-database__row-icon"
								aria-hidden="true"
							>
								<PageIcon page={ row } />
							</span>
							<span>
								{ decodeEntities( row.title ) ||
									__( 'Untitled', 'tinta' ) }
							</span>
						</a>
					</li>
				) ) }
			</ul>
			{ rest > 0 && (
				<Button
					variant="link"
					isBusy={ isLoading }
					disabled={ isLoading }
					accessibleWhenDisabled
					onClick={ () => {
						setLoading( true );
						loadMore( pageId ).finally( () => setLoading( false ) );
					} }
				>
					{ sprintf(
						/* translators: %d: number of pages not shown yet. */
						_n(
							'Show %d more page',
							'Show %d more pages',
							rest,
							'tinta'
						),
						rest
					) }
				</Button>
			) }
		</>
	);
}
