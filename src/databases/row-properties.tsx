/**
 * A row's properties, under its title: each one's name and value. With
 * `onChange`, values change in place: checkboxes, numbers and text right
 * there, the others from a dropdown. In the editor this renders inside the
 * canvas, an iframe without wp-components styles, so the toggles and fields
 * are plain elements; the dropdowns open outside it.
 */
import {
	Button,
	DatePicker,
	Dropdown,
	MenuGroup,
	MenuItem,
	NavigableMenu,
} from '@wordpress/components';
import { getSettings } from '@wordpress/date';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { check } from '@wordpress/icons';

import {
	COLOR_BACKGROUNDS,
	groupOptions,
	type Definition,
	type Property,
	type PropertyOption,
	type Value,
	type Values,
} from './schema';
import { usePeople, type Person } from './use-people';

interface RowPropertiesProps {
	definition: Definition;
	values: Values;
	onChange?: ( id: string, value: Value ) => void;
}

interface ValueProps {
	property: Property;
	value: Value;
	people: Person[];
	onChange?: ( value: Value ) => void;
}

/**
 * Renders the properties, if the database has any.
 *
 * @param props            Props.
 * @param props.definition The database's properties.
 * @param props.values     The row's values.
 * @param props.onChange   Changes a value; leave it out to only show them.
 */
export function RowProperties( {
	definition,
	values,
	onChange,
}: RowPropertiesProps ) {
	const people = usePeople(
		definition.properties.some( ( { type } ) => type === 'person' )
	);

	if ( ! definition.properties.length ) {
		return null;
	}

	return (
		<dl className="tinta-properties">
			{ definition.properties.map( ( property ) => {
				const id = property.id ?? '';

				return (
					<div key={ id } className="tinta-properties__row">
						<dt className="tinta-properties__name">
							{ property.name }
						</dt>
						<dd className="tinta-properties__value">
							<PropertyValue
								property={ property }
								value={ values[ id ] ?? null }
								people={ people }
								onChange={
									onChange &&
									( ( value ) => onChange( id, value ) )
								}
							/>
						</dd>
					</div>
				);
			} ) }
		</dl>
	);
}

/**
 * One value: shown, or a control that changes it.
 *
 * @param props          Props.
 * @param props.property Property.
 * @param props.value    Value.
 * @param props.people   People a person property can name.
 * @param props.onChange Changes the value.
 */
export function PropertyValue( {
	property,
	value,
	people,
	onChange,
}: ValueProps ) {
	if ( property.type === 'checkbox' ) {
		return (
			<input
				type="checkbox"
				className="tinta-properties__checkbox"
				aria-label={ property.name }
				checked={ value === true }
				disabled={ ! onChange }
				onChange={ ( event ) =>
					onChange?.( event.target.checked || null )
				}
			/>
		);
	}

	if (
		onChange &&
		( property.type === 'number' || property.type === 'text' )
	) {
		return (
			<TextValue
				property={ property }
				value={ value }
				onChange={ onChange }
			/>
		);
	}

	const shown = (
		<ShownValue property={ property } value={ value } people={ people } />
	);

	if ( ! onChange ) {
		return shown;
	}

	return (
		<Dropdown
			popoverProps={ { placement: 'bottom-start' } }
			renderToggle={ ( { isOpen, onToggle } ) => (
				<button
					type="button"
					className="tinta-properties__toggle"
					aria-expanded={ isOpen }
					aria-label={ sprintf(
						/* translators: 1: property name, 2: its value. */
						__( '%1$s: %2$s', 'tinta' ),
						property.name,
						valueText( property, value, people )
					) }
					onClick={ onToggle }
				>
					{ shown }
				</button>
			) }
			renderContent={ ( { onClose } ) => (
				<ValueEditor
					property={ property }
					value={ value }
					people={ people }
					onChange={ onChange }
					onClose={ onClose }
				/>
			) }
		/>
	);
}

/**
 * A number or text, typed in place and saved on leaving the field.
 *
 * @param props          Props.
 * @param props.property Property.
 * @param props.value    Value.
 * @param props.onChange Changes the value.
 */
function TextValue( {
	property,
	value,
	onChange,
}: Omit< ValueProps, 'people' > & { onChange: ( value: Value ) => void } ) {
	const stored = value === null ? '' : String( value );
	const [ draft, setDraft ] = useState( stored );

	useEffect( () => setDraft( stored ), [ stored ] );

	const commit = () => {
		const number = Number( draft );
		let next: Value = draft.trim() === '' ? null : draft;

		if ( next !== null && property.type === 'number' ) {
			next = Number.isFinite( number ) ? number : value;
		}

		if ( next !== value ) {
			onChange( next );
		}

		setDraft( next === null ? '' : String( next ) );
	};

	const fieldProps = {
		className: 'tinta-properties__input',
		'aria-label': property.name,
		placeholder: __( 'Empty', 'tinta' ),
		value: draft,
		onBlur: commit,
	};

	return property.type === 'number' ? (
		<input
			type="number"
			step="any"
			{ ...fieldProps }
			onChange={ ( event ) => setDraft( event.target.value ) }
			onKeyDown={ ( event ) =>
				event.key === 'Enter' && event.currentTarget.blur()
			}
		/>
	) : (
		<textarea
			rows={ 1 }
			maxLength={ 2000 }
			{ ...fieldProps }
			onChange={ ( event ) => setDraft( event.target.value ) }
		/>
	);
}

/**
 * A value as it shows: option pills, people, a date, or "Empty".
 *
 * @param props          Props.
 * @param props.property Property.
 * @param props.value    Value.
 * @param props.people   People a person property can name.
 */
function ShownValue( {
	property,
	value,
	people,
}: Omit< ValueProps, 'onChange' > ) {
	if ( value === null || ( Array.isArray( value ) && ! value.length ) ) {
		return (
			<span className="tinta-properties__empty">
				{ __( 'Empty', 'tinta' ) }
			</span>
		);
	}

	switch ( property.type ) {
		case 'status':
		case 'select':
		case 'multi_select':
			return (
				<span className="tinta-properties__list">
					{ chosen( property, value ).map( ( option ) => (
						<OptionPill key={ option.id } option={ option } />
					) ) }
				</span>
			);
		case 'person':
			return (
				<span className="tinta-properties__list">
					{ ( value as number[] ).map( ( id ) => (
						<PersonName
							key={ id }
							person={ people.find(
								( person ) => person.id === id
							) }
						/>
					) ) }
				</span>
			);
	}

	return (
		<span className="tinta-properties__text">
			{ valueText( property, value, people ) }
		</span>
	);
}

/**
 * The dropdown that changes an option, people or a date.
 *
 * @param props          Props.
 * @param props.property Property.
 * @param props.value    Value.
 * @param props.people   People a person property can name.
 * @param props.onChange Changes the value.
 * @param props.onClose  Closes the dropdown.
 */
function ValueEditor( {
	property,
	value,
	people,
	onChange,
	onClose,
}: ValueProps & { onChange: ( value: Value ) => void; onClose: () => void } ) {
	const list = Array.isArray( value ) ? value : [];
	const toggle = ( id: number ) =>
		onChange(
			list.includes( id )
				? list.filter( ( item ) => item !== id )
				: [ ...list, id ]
		);
	const clear = value !== null && (
		<MenuGroup>
			<MenuItem
				onClick={ () => {
					onChange( null );
					onClose();
				} }
			>
				{ __( 'Clear', 'tinta' ) }
			</MenuItem>
		</MenuGroup>
	);

	if ( property.type === 'date' ) {
		return (
			<div className="tinta-date-value">
				<DatePicker
					currentDate={
						typeof value === 'string'
							? localDate( value )
							: undefined
					}
					onChange={ ( date ) => {
						const day = date.slice( 0, 10 );
						onChange(
							typeof value === 'string' && value.length > 10
								? day + value.slice( 10 )
								: day
						);
						onClose();
					} }
				/>
				{ value !== null && (
					<Button
						variant="tertiary"
						onClick={ () => {
							onChange( null );
							onClose();
						} }
					>
						{ __( 'Clear', 'tinta' ) }
					</Button>
				) }
			</div>
		);
	}

	if ( property.type === 'person' ) {
		return (
			<NavigableMenu role="menu" aria-label={ property.name }>
				<MenuGroup>
					{ people.map( ( person ) => (
						<MenuItem
							key={ person.id }
							role="menuitemcheckbox"
							isSelected={ list.includes( person.id ) }
							icon={
								list.includes( person.id ) ? check : undefined
							}
							onClick={ () => toggle( person.id ) }
						>
							<PersonName person={ person } />
						</MenuItem>
					) ) }
				</MenuGroup>
				{ clear }
			</NavigableMenu>
		);
	}

	const options = property.options ?? [];
	const groups =
		property.type === 'status'
			? groupOptions().map( ( { value: group, label } ) => ( {
					label,
					options: options.filter(
						( option ) => option.group === group
					),
				} ) )
			: [ { label: undefined, options } ];

	return (
		<NavigableMenu role="menu" aria-label={ property.name }>
			{ groups.map( ( group ) => (
				<MenuGroup key={ group.label ?? '' } label={ group.label }>
					{ group.options.map( ( option ) => {
						const id = option.id ?? 0;
						const isSelected =
							property.type === 'multi_select'
								? list.includes( id )
								: value === id;

						return (
							<MenuItem
								key={ id }
								role={
									property.type === 'multi_select'
										? 'menuitemcheckbox'
										: 'menuitemradio'
								}
								isSelected={ isSelected }
								icon={ isSelected ? check : undefined }
								onClick={ () => {
									if ( property.type === 'multi_select' ) {
										toggle( id );
									} else {
										onChange( id );
										onClose();
									}
								} }
							>
								<OptionPill option={ option } />
							</MenuItem>
						);
					} ) }
				</MenuGroup>
			) ) }
			{ clear }
		</NavigableMenu>
	);
}

/**
 * An option's name on its color.
 *
 * @param props        Props.
 * @param props.option Option.
 */
export function OptionPill( { option }: { option: PropertyOption } ) {
	return (
		<span
			className="tinta-option"
			style={ {
				background:
					COLOR_BACKGROUNDS[ option.color ] ??
					COLOR_BACKGROUNDS.default,
			} }
		>
			{ option.name }
		</span>
	);
}

/**
 * A person's avatar and name.
 *
 * @param props        Props.
 * @param props.person Person; unknown when they can no longer edit pages.
 */
function PersonName( { person }: { person?: Person } ) {
	return (
		<span className="tinta-properties__person">
			{ person?.avatar && (
				<img
					className="tinta-properties__avatar"
					src={ person.avatar }
					alt=""
					width={ 20 }
					height={ 20 }
				/>
			) }
			{ person?.name ?? __( 'Someone', 'tinta' ) }
		</span>
	);
}

/**
 * The options a value picks, in the property's order.
 *
 * @param property Property.
 * @param value    Option ID, or IDs.
 */
function chosen( property: Property, value: Value ): PropertyOption[] {
	const ids = Array.isArray( value ) ? value : [ value ];

	return ( property.options ?? [] ).filter( ( option ) =>
		ids.includes( option.id ?? 0 )
	);
}

/**
 * A value as words, for labels and plain text.
 *
 * @param property Property.
 * @param value    Value.
 * @param people   People a person property can name.
 */
export function valueText(
	property: Property,
	value: Value,
	people: Person[]
): string {
	if ( value === null || ( Array.isArray( value ) && ! value.length ) ) {
		return __( 'Empty', 'tinta' );
	}

	switch ( property.type ) {
		case 'status':
		case 'select':
		case 'multi_select':
			return chosen( property, value )
				.map( ( option ) => option.name )
				.join( ', ' );
		case 'person':
			return ( value as number[] )
				.map(
					( id ) =>
						people.find( ( person ) => person.id === id )?.name ??
						__( 'Someone', 'tinta' )
				)
				.join( ', ' );
		case 'date':
			return formatDate( String( value ) );
		case 'checkbox':
			return value ? __( 'Yes', 'tinta' ) : __( 'No', 'tinta' );
	}

	return String( value );
}

/**
 * A `YYYY-MM-DD` date, with `Thh:mm` when it has a time, read as local time
 * so it shows the day it names in any timezone.
 *
 * @param value Date.
 */
export function localDate( value: string ): Date {
	const [ year, month, day, hour, minute ] = value
		.split( /[-T:]/ )
		.map( Number );

	return new Date( year, month - 1, day, hour || 0, minute || 0 );
}

/**
 * A date in the site's language.
 *
 * @param value Date, `YYYY-MM-DD` or `YYYY-MM-DDThh:mm`.
 */
function formatDate( value: string ): string {
	const locale = getSettings().l10n.locale.replace( '_', '-' );
	const options: Intl.DateTimeFormatOptions =
		value.length > 10
			? { dateStyle: 'medium', timeStyle: 'short' }
			: { dateStyle: 'medium' };

	try {
		return new Intl.DateTimeFormat( locale, options ).format(
			localDate( value )
		);
	} catch {
		return value;
	}
}
