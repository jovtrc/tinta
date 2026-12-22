/**
 * The editor for one page, built from public editor components.
 */
import {
	BlockCanvas,
	BlockInspector,
	BlockList,
} from '@wordpress/block-editor';
import {
	EditorKeyboardShortcuts,
	EditorKeyboardShortcutsRegister,
	EditorProvider,
	store as editorStore,
	UnsavedChangesWarning,
} from '@wordpress/editor';
import { useDispatch, useSelect } from '@wordpress/data';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { InlineNotices } from '@wordpress/notices';
import type { ComponentType } from 'react';

import { config } from '../app/config';
import { NoteMarkers } from '../notes/note-markers';
import { NotesPanel } from '../notes/notes-panel';
import { store as notesStore } from '../notes/store';
import { BlockHandle } from './block-handle';
import { BlocksPanel } from './blocks-panel';
import { ClickBelowToWrite } from './click-below-to-write';
import { ContinuousSave } from './continuous-save';
import { EditorHeader } from './editor-header';
import { LockModal } from './lock-modal';
import { OutsideChanges } from './outside-changes';
import { PageHeader } from './page-header';
import { PageSync } from './page-sync';
import type { PageLock } from './use-page-access';
import type { PageRecord } from './use-page-record';

/**
 * Registers the editor's shortcuts (⌘S, undo…). Its published types wrongly return a DOM `Element`.
 */
const ShortcutsRegister =
	EditorKeyboardShortcutsRegister as unknown as ComponentType;

/**
 * Core's default editor styles (the theme's are left out on the server), then
 * page width, spacing and header inside the canvas (core's layout wrappers are private).
 */
const CANVAS_STYLES = [
	...( config.settings.defaultEditorStyles ?? [] ),
	...( config.settings.styles ?? [] ),
	{
		css: `.editor-styles-wrapper { padding: 48px 24px 160px; }
		@media (max-width: 600px) { .editor-styles-wrapper { padding: 24px 16px 120px; } }
		.editor-styles-wrapper .tinta-page-header,
		.editor-styles-wrapper .is-root-container { max-width: 720px; margin-inline: auto; }
		.tinta-page-icon, .tinta-page-icon__add { display: block; border: 0; background: none; cursor: pointer; font-family: inherit; }
		.tinta-page-icon { margin-inline-start: -6px; padding: 4px 6px; border-radius: 8px; font-size: 64px; line-height: 1.1; }
		.tinta-page-icon:hover { background: rgba(0, 0, 0, 0.05); }
		.tinta-page-icon__add { margin-inline-start: -6px; padding: 4px 6px; border-radius: 4px; font-size: 14px; color: #757575; opacity: 0; }
		.tinta-page-header:hover .tinta-page-icon__add, .tinta-page-icon__add:focus-visible, .tinta-page-icon__add[aria-expanded="true"] { opacity: 1; }
		.tinta-page-icon__add:hover { background: rgba(0, 0, 0, 0.05); }
		.tinta-page-meta { display: flex; align-items: center; gap: 8px; margin: 0 0 24px; font-size: 13px; color: #757575; }
		.tinta-page-meta__avatar { border-radius: 50%; }
		.editor-post-title { font-weight: 700; }
		.editor-styles-wrapper { position: relative; }
		.tinta-note-markers { position: absolute; inset: 0; pointer-events: none; }
		.tinta-note-marker { position: absolute; display: inline-flex; align-items: center; gap: 4px; height: 26px; padding: 0 8px; font: 500 12px/1 inherit; color: #1e1e1e; background: #fff; border: 1px solid #e0e0e0; border-radius: 13px; cursor: pointer; pointer-events: auto; }
		.tinta-note-marker:hover { border-color: #949494; }
		.tinta-note-marker svg { fill: currentColor; }
		.tinta-block-handles { position: absolute; inset: 0; pointer-events: none; }
		.tinta-block-handle { position: absolute; display: flex; align-items: center; justify-content: center; width: 24px; height: 28px; padding: 0; color: #949494; background: none; border: 0; border-radius: 4px; cursor: grab; pointer-events: auto; }
		.tinta-block-handle:hover { color: #1e1e1e; background: rgba(0, 0, 0, 0.05); }
		.tinta-block-handle svg { fill: currentColor; }
		.tinta-properties { display: grid; grid-template-columns: minmax(96px, 160px) 1fr; gap: 2px 12px; margin: 0 0 32px; font-size: 14px; line-height: 20px; }
		.tinta-properties__row { display: contents; }
		.tinta-properties__name { padding: 6px 0; color: #757575; }
		.tinta-properties__value { min-width: 0; margin: 0; }
		.tinta-properties__toggle, .tinta-properties__input { box-sizing: border-box; width: 100%; min-height: 32px; margin: 0; padding: 6px; font: inherit; color: inherit; text-align: start; background: none; border: 0; border-radius: 4px; }
		.tinta-properties__toggle { cursor: pointer; }
		.tinta-properties__input { display: block; resize: none; field-sizing: content; }
		.tinta-properties__toggle:hover, .tinta-properties__input:hover { background: rgba(0, 0, 0, 0.05); }
		.tinta-properties__input:focus { outline: 0; box-shadow: inset 0 0 0 1px var(--wp-admin-theme-color, #3858e9); }
		.tinta-properties__input::placeholder, .tinta-properties__empty { color: #949494; }
		.tinta-properties__checkbox { margin: 8px 6px; }
		.tinta-properties__list { display: flex; flex-wrap: wrap; gap: 4px 8px; }
		.tinta-properties__text { white-space: pre-wrap; }
		.tinta-option { display: inline-block; max-width: 100%; padding: 0 6px; overflow: hidden; font-size: 13px; border-radius: 4px; text-overflow: ellipsis; white-space: nowrap; }
		.tinta-properties__person { display: inline-flex; align-items: center; gap: 6px; }
		.tinta-properties__avatar { border-radius: 50%; }`,
	},
];

interface PageEditorProps {
	page: PageRecord;
	lock: PageLock;
}

/**
 * Renders the editor, with the page's lock in its settings.
 *
 * @param props      Props.
 * @param props.page Page record (edit context).
 * @param props.lock The page's lock.
 */
export function PageEditor( { page, lock }: PageEditorProps ) {
	const settings = useMemo(
		() => ( {
			...config.settings,
			postLock: {
				isLocked: lock.isLocked,
				user: lock.user ?? undefined,
				activePostLock: lock.activePostLock ?? undefined,
			},
			postLockUtils: lock.postLockUtils,
		} ),
		[ lock ]
	);

	return (
		<EditorProvider post={ page } settings={ settings }>
			<ShortcutsRegister />
			<EditorKeyboardShortcuts />
			<ContinuousSave pageId={ page.id } />
			<OutsideChanges pageId={ page.id } />
			<UnsavedChangesWarning />
			<PageSync pageId={ page.id } />
			<LockModal />
			<EditorLayout />
		</EditorProvider>
	);
}

/**
 * Header, canvas and one side panel at a time: Blocks, Notes or block
 * settings. It sits inside the provider, which gives each page its own
 * editor stores, so it reads the same ones the canvas writes to.
 */
function EditorLayout() {
	const [ isInspectorOpen, setInspectorOpen ] = useState( false );
	const isNotesOpen = useSelect(
		( select ) => select( notesStore ).isOpen(),
		[]
	);
	const isBlocksOpen = useSelect(
		( select ) => select( editorStore ).isInserterOpened(),
		[]
	);
	const { setOpen: setNotesOpen } = useDispatch( notesStore );
	const { setIsInserterOpened } = useDispatch( editorStore );

	useEffect( () => {
		if ( isBlocksOpen ) {
			setNotesOpen( false );
			setInspectorOpen( false );
		}
	}, [ isBlocksOpen, setNotesOpen ] );

	useEffect( () => {
		if ( isNotesOpen ) {
			setIsInserterOpened( false );
		}
	}, [ isNotesOpen, setIsInserterOpened ] );

	return (
		<div className="tinta-editor">
			<EditorHeader
				isInspectorOpen={ isInspectorOpen && ! isNotesOpen }
				onToggleInspector={ () => {
					setNotesOpen( false );
					setIsInserterOpened( false );
					setInspectorOpen( isNotesOpen || ! isInspectorOpen );
				} }
			/>
			<InlineNotices />
			<div className="tinta-editor__body">
				<div className="tinta-editor__canvas">
					<BlockCanvas height="100%" styles={ CANVAS_STYLES }>
						<PageHeader />
						<BlockList />
						<ClickBelowToWrite />
						<BlockHandle />
						<NoteMarkers />
					</BlockCanvas>
				</div>
				{ isBlocksOpen && <BlocksPanel /> }
				{ isNotesOpen && <NotesPanel /> }
				{ isInspectorOpen && ! isNotesOpen && ! isBlocksOpen && (
					<aside
						className="tinta-editor__inspector"
						aria-label={ __( 'Block settings', 'tinta' ) }
					>
						<BlockInspector />
					</aside>
				) }
			</div>
		</div>
	);
}
