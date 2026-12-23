/**
 * Above a database's pages: its views, the actions on the open one, the
 * filters, and the button that adds a page. Everyone filters and sorts for
 * themselves; people who edit pages save views for everyone.
 */
import {
	Button,
	DropdownMenu,
	Modal,
	TextControl,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { moreVertical, plus } from '@wordpress/icons';
import type { FormEvent } from 'react';

import { config } from '../app/config';
import { AddFilter, FilterChips } from './filters';
import type { Property } from './schema';
import type { OpenView } from './use-view';
import { DEFAULT_VIEW } from './views';

/**
 * Renders the bar.
 *
 * @param props            Props.
 * @param props.current    The open view and its actions.
 * @param props.properties The database's properties.
 * @param props.onNewPage  Adds a page to the database.
 */
export function ViewBar( {
	current,
	properties,
	onNewPage,
}: {
	current: OpenView;
	properties: Property[];
	onNewPage: () => void;
} ) {
	const { views, id, view, isChanged } = current;
	const [ openIndex, setOpenIndex ] = useState( -1 );
	const [ naming, setNaming ] = useState< 'create' | 'rename' | null >(
		null
	);

	return (
		<>
			<div className="tinta-views">
				<div
					className="tinta-views__list"
					role="group"
					aria-label={ __( 'Views', 'tinta' ) }
				>
					{ Object.entries( views ).map( ( [ viewId, { name } ] ) => (
						<Button
							key={ viewId }
							size="compact"
							className="tinta-views__view"
							aria-current={ viewId === id ? 'true' : undefined }
							onClick={ () => {
								setOpenIndex( -1 );
								current.open( viewId );
							} }
						>
							{ name }
						</Button>
					) ) }
					{ config.canCreate && (
						<>
							<DropdownMenu
								icon={ moreVertical }
								label={ __( 'View options', 'tinta' ) }
								toggleProps={ { size: 'compact' } }
								controls={ [
									{
										title: __( 'Rename view', 'tinta' ),
										onClick: () => setNaming( 'rename' ),
									},
									...( id === DEFAULT_VIEW
										? []
										: [
												{
													title: __(
														'Delete view',
														'tinta'
													),
													onClick: current.remove,
												},
											] ),
								] }
							/>
							<Button
								size="compact"
								icon={ plus }
								label={ __( 'New view', 'tinta' ) }
								onClick={ () => setNaming( 'create' ) }
							/>
						</>
					) }
				</div>
				<div className="tinta-views__actions">
					{ properties.length > 0 && (
						<AddFilter
							properties={ properties }
							onAdd={ ( condition ) => {
								setOpenIndex( view.filters.length );
								current.setFilters( [
									...view.filters,
									condition,
								] );
							} }
						/>
					) }
					{ config.canCreate && (
						<Button
							size="compact"
							variant="secondary"
							icon={ plus }
							onClick={ onNewPage }
						>
							{ __( 'New page', 'tinta' ) }
						</Button>
					) }
				</div>
			</div>
			{ ( view.filters.length > 0 || isChanged ) && (
				<div className="tinta-views__changes">
					<FilterChips
						key={ id }
						properties={ properties }
						filters={ view.filters }
						openIndex={ openIndex }
						onChange={ ( filters ) => {
							setOpenIndex( -1 );
							current.setFilters( filters );
						} }
					/>
					{ isChanged && (
						<div className="tinta-views__save">
							<Button
								size="small"
								variant="tertiary"
								onClick={ current.reset }
							>
								{ __( 'Reset', 'tinta' ) }
							</Button>
							{ config.canCreate && (
								<Button
									size="small"
									variant="tertiary"
									onClick={ current.save }
								>
									{ __( 'Save for everyone', 'tinta' ) }
								</Button>
							) }
						</div>
					) }
				</div>
			) }
			{ naming && (
				<ViewNameDialog
					initialName={ naming === 'rename' ? view.name : '' }
					isNew={ naming === 'create' }
					onSave={
						naming === 'rename' ? current.rename : current.create
					}
					onClose={ () => setNaming( null ) }
				/>
			) }
		</>
	);
}

/**
 * Asks for a view's name.
 *
 * @param props             Props.
 * @param props.initialName Name it has.
 * @param props.isNew       Whether it's a new view.
 * @param props.onSave      Saves it with a name.
 * @param props.onClose     Closes the dialog.
 */
function ViewNameDialog( {
	initialName,
	isNew,
	onSave,
	onClose,
}: {
	initialName: string;
	isNew: boolean;
	onSave: ( name: string ) => void;
	onClose: () => void;
} ) {
	const [ name, setName ] = useState( initialName );
	const save = ( event: FormEvent ) => {
		event.preventDefault();
		onClose();
		onSave( name.trim() );
	};

	return (
		<Modal
			title={
				isNew ? __( 'New view', 'tinta' ) : __( 'Rename view', 'tinta' )
			}
			onRequestClose={ onClose }
			focusOnMount="firstContentElement"
			size="small"
		>
			<form onSubmit={ save }>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Name', 'tinta' ) }
					help={
						isNew
							? __(
									'It keeps the filters and the order on screen, for everyone in the workspace.',
									'tinta'
								)
							: undefined
					}
					value={ name }
					maxLength={ 100 }
					onChange={ setName }
				/>
				<div className="tinta-dialog__actions">
					<Button variant="tertiary" onClick={ onClose }>
						{ __( 'Cancel', 'tinta' ) }
					</Button>
					<Button
						variant="primary"
						type="submit"
						disabled={ ! name.trim() }
						accessibleWhenDisabled
					>
						{ isNew
							? __( 'Create', 'tinta' )
							: __( 'Rename', 'tinta' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}
