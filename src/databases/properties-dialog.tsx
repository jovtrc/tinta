/**
 * Edits a database's properties: their names, types and order, and the
 * options of status and select properties, with colors and, for a status,
 * groups. Saves them together through core's REST route; the server keeps
 * each property's id, so rows keep their values, and refuses what doesn't
 * fit with what would.
 */
import {
	Button,
	Modal,
	Notice,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { store as coreStore } from '@wordpress/core-data';
import { useDispatch } from '@wordpress/data';
import { useState } from '@wordpress/element';
import { decodeEntities } from '@wordpress/html-entities';
import { __, sprintf } from '@wordpress/i18n';
import { chevronDown, chevronUp, closeSmall, plus } from '@wordpress/icons';
import type { FormEvent } from 'react';

import { POST_TYPE } from '../app/config';
import type { TreePage } from '../app/store';
import {
	colorOptions,
	DATABASE_META,
	groupOptions,
	typeOptions,
	WITH_OPTIONS,
	type Property,
	type PropertyOption,
	type PropertyType,
} from './schema';
import { useDefinition } from './use-definition';

interface Draft extends Property {
	uid: number;
}

interface PropertiesDialogProps {
	page: TreePage;
	onClose: () => void;
}

let lastUid = 0;

/**
 * A property with a key for the list.
 *
 * @param property Property.
 */
function draftOf( property: Property ): Draft {
	return { ...property, uid: ++lastUid };
}

/**
 * A property as the server takes it. A new property sent without options
 * gets the defaults, as a status does.
 *
 * @param draft Property.
 */
function toSave( draft: Draft ): Property {
	const { uid, ...property } = draft;

	return property.id || property.options?.length
		? property
		: { ...property, options: undefined };
}

/**
 * Renders the dialog once the properties load.
 *
 * @param props         Props.
 * @param props.page    Database page.
 * @param props.onClose Closes the dialog.
 */
export function PropertiesDialog( { page, onClose }: PropertiesDialogProps ) {
	const definition = useDefinition( page.id );

	return (
		<Modal
			title={ sprintf(
				/* translators: %s: database title. */
				__( 'Properties of “%s”', 'tinta' ),
				decodeEntities( page.title ) || __( 'Untitled', 'tinta' )
			) }
			onRequestClose={ onClose }
			size="medium"
		>
			{ definition && (
				<PropertiesForm
					pageId={ page.id }
					properties={ definition.properties }
					onClose={ onClose }
				/>
			) }
		</Modal>
	);
}

/**
 * The properties, as a form.
 *
 * @param props            Props.
 * @param props.pageId     Database page ID.
 * @param props.properties Properties saved.
 * @param props.onClose    Closes the dialog.
 */
function PropertiesForm( {
	pageId,
	properties,
	onClose,
}: {
	pageId: number;
	properties: Property[];
	onClose: () => void;
} ) {
	const [ drafts, setDrafts ] = useState( () => properties.map( draftOf ) );
	const [ error, setError ] = useState( '' );
	const [ isSaving, setSaving ] = useState( false );
	const { saveEntityRecord } = useDispatch( coreStore );

	const change = ( uid: number, changes: Partial< Property > ) =>
		setDrafts( ( list ) =>
			list.map( ( draft ) =>
				draft.uid === uid ? { ...draft, ...changes } : draft
			)
		);

	const move = ( index: number, by: number ) =>
		setDrafts( ( list ) => {
			const next = [ ...list ];
			next.splice( index + by, 0, ...next.splice( index, 1 ) );

			return next;
		} );

	const save = async ( event: FormEvent ) => {
		event.preventDefault();
		setSaving( true );
		setError( '' );
		try {
			await saveEntityRecord(
				'postType',
				POST_TYPE,
				{
					id: pageId,
					meta: {
						[ DATABASE_META ]: {
							properties: drafts.map( toSave ),
						},
					},
				},
				{ throwOnError: true }
			);
			onClose();
		} catch ( caught ) {
			setError(
				( caught as { message?: string } )?.message ||
					__( 'The properties could not be saved.', 'tinta' )
			);
			setSaving( false );
		}
	};

	return (
		<form className="tinta-properties-editor" onSubmit={ save }>
			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }
			{ ! drafts.length && (
				<p className="tinta-properties-editor__empty">
					{ __(
						'Properties give every page in the database a status, a date, people or other values.',
						'tinta'
					) }
				</p>
			) }
			<ol className="tinta-properties-editor__list">
				{ drafts.map( ( draft, index ) => (
					<li
						key={ draft.uid }
						className="tinta-properties-editor__property"
					>
						<PropertyFields
							draft={ draft }
							onChange={ ( changes ) =>
								change( draft.uid, changes )
							}
						/>
						<div className="tinta-properties-editor__actions">
							<Button
								size="small"
								icon={ chevronUp }
								label={ __( 'Move up', 'tinta' ) }
								disabled={ ! index }
								accessibleWhenDisabled
								onClick={ () => move( index, -1 ) }
							/>
							<Button
								size="small"
								icon={ chevronDown }
								label={ __( 'Move down', 'tinta' ) }
								disabled={ index === drafts.length - 1 }
								accessibleWhenDisabled
								onClick={ () => move( index, 1 ) }
							/>
							<Button
								size="small"
								icon={ closeSmall }
								label={ sprintf(
									/* translators: %s: property name. */
									__( 'Remove “%s”', 'tinta' ),
									draft.name || __( 'Untitled', 'tinta' )
								) }
								onClick={ () =>
									setDrafts( ( list ) =>
										list.filter(
											( item ) => item.uid !== draft.uid
										)
									)
								}
							/>
						</div>
					</li>
				) ) }
			</ol>
			<Button
				variant="secondary"
				icon={ plus }
				onClick={ () =>
					setDrafts( ( list ) => [
						...list,
						draftOf( { name: '', type: 'text' } ),
					] )
				}
			>
				{ __( 'Add property', 'tinta' ) }
			</Button>
			<div className="tinta-dialog__actions">
				<Button variant="tertiary" onClick={ onClose }>
					{ __( 'Cancel', 'tinta' ) }
				</Button>
				<Button
					variant="primary"
					type="submit"
					isBusy={ isSaving }
					disabled={ isSaving }
					accessibleWhenDisabled
				>
					{ __( 'Save', 'tinta' ) }
				</Button>
			</div>
		</form>
	);
}

/**
 * A property's name and type, and its options when it has them.
 *
 * @param props          Props.
 * @param props.draft    Property.
 * @param props.onChange Changes it.
 */
function PropertyFields( {
	draft,
	onChange,
}: {
	draft: Draft;
	onChange: ( changes: Partial< Property > ) => void;
} ) {
	const options = draft.options ?? [];
	const setOption = ( index: number, changes: Partial< PropertyOption > ) =>
		onChange( {
			options: options.map( ( option, i ) =>
				i === index ? { ...option, ...changes } : option
			),
		} );

	return (
		<div className="tinta-properties-editor__fields">
			<div className="tinta-properties-editor__row">
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Property name', 'tinta' ) }
					hideLabelFromVision
					placeholder={ __( 'Property name', 'tinta' ) }
					value={ draft.name }
					onChange={ ( name ) => onChange( { name } ) }
				/>
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Type', 'tinta' ) }
					hideLabelFromVision
					value={ draft.type }
					options={ typeOptions() }
					onChange={ ( type: PropertyType ) =>
						onChange( {
							type,
							options: WITH_OPTIONS.includes( type )
								? options
								: [],
						} )
					}
				/>
			</div>
			{ WITH_OPTIONS.includes( draft.type ) && (
				<div className="tinta-properties-editor__options">
					{ draft.type === 'status' &&
						! draft.id &&
						! options.length && (
							<p className="tinta-properties-editor__hint">
								{ __(
									'A new status starts with Not started, In progress and Done.',
									'tinta'
								) }
							</p>
						) }
					{ options.map( ( option, index ) => (
						<div
							key={ option.id ?? `new-${ index }` }
							className="tinta-properties-editor__row"
						>
							<TextControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={ __( 'Option', 'tinta' ) }
								hideLabelFromVision
								placeholder={ __( 'Option', 'tinta' ) }
								value={ option.name }
								onChange={ ( name ) =>
									setOption( index, { name } )
								}
							/>
							<SelectControl
								__next40pxDefaultSize
								__nextHasNoMarginBottom
								label={ __( 'Color', 'tinta' ) }
								hideLabelFromVision
								value={ option.color }
								options={ colorOptions() }
								onChange={ ( color ) =>
									setOption( index, { color } )
								}
							/>
							{ draft.type === 'status' && (
								<SelectControl
									__next40pxDefaultSize
									__nextHasNoMarginBottom
									label={ __( 'Group', 'tinta' ) }
									hideLabelFromVision
									value={ option.group ?? 'to_do' }
									options={ groupOptions() }
									onChange={ ( group ) =>
										setOption( index, { group } )
									}
								/>
							) }
							<Button
								size="small"
								icon={ closeSmall }
								label={ sprintf(
									/* translators: %s: option name. */
									__( 'Remove “%s”', 'tinta' ),
									option.name || __( 'Untitled', 'tinta' )
								) }
								onClick={ () =>
									onChange( {
										options: options.filter(
											( _, i ) => i !== index
										),
									} )
								}
							/>
						</div>
					) ) }
					<Button
						variant="link"
						onClick={ () =>
							onChange( {
								options: [
									...options,
									{
										name: '',
										color: 'default',
										...( draft.type === 'status'
											? { group: 'to_do' }
											: {} ),
									},
								],
							} )
						}
					>
						{ __( 'Add option', 'tinta' ) }
					</Button>
				</div>
			) }
		</div>
	);
}
