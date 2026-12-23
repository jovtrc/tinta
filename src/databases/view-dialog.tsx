/**
 * Creates a view, or changes one's name and layout.
 */
import {
	Button,
	Modal,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import type { FormEvent } from 'react';

import type { Property } from './schema';
import type { ViewSettings } from './use-view';
import { groupingProperties, type Layout } from './views';

/**
 * Renders the dialog.
 *
 * @param props            Props.
 * @param props.view       The view to change; none for a new one.
 * @param props.properties The database's properties.
 * @param props.onSave     Saves the view.
 * @param props.onClose    Closes the dialog.
 */
export function ViewDialog( {
	view,
	properties,
	onSave,
	onClose,
}: {
	view?: ViewSettings;
	properties: Property[];
	onSave: ( settings: ViewSettings ) => void;
	onClose: () => void;
} ) {
	const grouping = groupingProperties( properties );
	const [ name, setName ] = useState( view?.name ?? '' );
	const [ layout, setLayout ] = useState( view?.layout ?? 'table' );
	const [ groupBy, setGroupBy ] = useState(
		view?.group_by ?? grouping[ 0 ]?.id
	);

	const save = ( event: FormEvent ) => {
		event.preventDefault();
		onClose();
		onSave( {
			name: name.trim(),
			layout,
			group_by: layout === 'board' ? groupBy : undefined,
		} );
	};

	return (
		<Modal
			title={
				view ? __( 'Edit view', 'tinta' ) : __( 'New view', 'tinta' )
			}
			onRequestClose={ onClose }
			focusOnMount="firstContentElement"
			size="small"
		>
			<form className="tinta-view-dialog" onSubmit={ save }>
				<TextControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Name', 'tinta' ) }
					value={ name }
					maxLength={ 100 }
					onChange={ setName }
				/>
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ __( 'Layout', 'tinta' ) }
					help={
						grouping.length
							? undefined
							: __(
									'Boards need a status or a select property.',
									'tinta'
								)
					}
					value={ layout }
					options={ [
						{ value: 'table', label: __( 'Table', 'tinta' ) },
						{
							value: 'board',
							label: __( 'Board', 'tinta' ),
							disabled: ! grouping.length,
						},
					] }
					onChange={ ( chosen ) => setLayout( chosen as Layout ) }
				/>
				{ layout === 'board' && (
					<SelectControl
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'Columns from', 'tinta' ) }
						value={ groupBy }
						options={ grouping.map( ( property ) => ( {
							value: property.id ?? '',
							label: property.name,
						} ) ) }
						onChange={ setGroupBy }
					/>
				) }
				{ ! view && (
					<p className="tinta-view-dialog__hint">
						{ __(
							'It keeps the filters and the order on screen, for everyone in the workspace.',
							'tinta'
						) }
					</p>
				) }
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
						{ view
							? __( 'Save', 'tinta' )
							: __( 'Create', 'tinta' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}
