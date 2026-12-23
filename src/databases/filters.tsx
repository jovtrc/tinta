/**
 * The filters on a database: a button that adds one on a property, and a
 * chip for each, which opens its operator and value.
 */
import {
	Button,
	CheckboxControl,
	DatePicker,
	Dropdown,
	MenuGroup,
	MenuItem,
	NavigableMenu,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { closeSmall, funnel } from '@wordpress/icons';

import { localDate, OptionPill, valueText } from './row-properties';
import type { Property } from './schema';
import { usePeople, type Person } from './use-people';
import {
	ME,
	newCondition,
	operatorLabels,
	OPERATORS,
	relativeDates,
	takesValue,
	type Condition,
	type Operator,
} from './views';

interface FieldProps {
	property: Property;
	value: Condition[ 'value' ];
	people: Person[];
	onChange: ( value: Condition[ 'value' ] ) => void;
}

/**
 * The button that adds a filter: a menu of the database's properties.
 *
 * @param props            Props.
 * @param props.properties The database's properties.
 * @param props.onAdd      Adds a condition.
 */
export function AddFilter( {
	properties,
	onAdd,
}: {
	properties: Property[];
	onAdd: ( condition: Condition ) => void;
} ) {
	return (
		<Dropdown
			popoverProps={ { placement: 'bottom-end' } }
			renderToggle={ ( { isOpen, onToggle } ) => (
				<Button
					size="compact"
					variant="tertiary"
					icon={ funnel }
					aria-expanded={ isOpen }
					aria-haspopup="menu"
					onClick={ onToggle }
				>
					{ __( 'Filter', 'tinta' ) }
				</Button>
			) }
			renderContent={ ( { onClose } ) => (
				<NavigableMenu
					role="menu"
					aria-label={ __( 'Filter by', 'tinta' ) }
				>
					<MenuGroup label={ __( 'Filter by', 'tinta' ) }>
						{ properties.map( ( property ) => (
							<MenuItem
								key={ property.id }
								onClick={ () => {
									onClose();
									onAdd( newCondition( property ) );
								} }
							>
								{ property.name }
							</MenuItem>
						) ) }
					</MenuGroup>
				</NavigableMenu>
			) }
		/>
	);
}

/**
 * A chip for each condition.
 *
 * @param props            Props.
 * @param props.properties The database's properties.
 * @param props.filters    Conditions.
 * @param props.openIndex  The condition just added, whose editor opens itself; -1 for none.
 * @param props.onChange   Changes the conditions.
 */
export function FilterChips( {
	properties,
	filters,
	openIndex,
	onChange,
}: {
	properties: Property[];
	filters: Condition[];
	openIndex: number;
	onChange: ( filters: Condition[] ) => void;
} ) {
	const people = usePeople(
		filters.some( ( condition ) =>
			properties.some(
				( { id, type } ) =>
					id === condition.property && type === 'person'
			)
		)
	);

	if ( ! filters.length ) {
		return null;
	}

	return (
		<ul className="tinta-filters" aria-label={ __( 'Filters', 'tinta' ) }>
			{ filters.map( ( condition, index ) => {
				const property = properties.find(
					( { id } ) => id === condition.property
				);

				return (
					property && (
						<FilterChip
							key={ `${ index }-${ condition.property }` }
							property={ property }
							condition={ condition }
							people={ people }
							isNew={ index === openIndex }
							onChange={ ( changed ) =>
								onChange(
									filters.map( ( item, position ) =>
										position === index ? changed : item
									)
								)
							}
							onRemove={ () =>
								onChange(
									filters.filter(
										( _, position ) => position !== index
									)
								)
							}
						/>
					)
				);
			} ) }
		</ul>
	);
}

/**
 * A condition in words, which opens its editor, and a button that removes it.
 *
 * @param props           Props.
 * @param props.property  Property it's on.
 * @param props.condition Condition.
 * @param props.people    People a person property can name.
 * @param props.isNew     Whether its editor opens itself.
 * @param props.onChange  Changes the condition.
 * @param props.onRemove  Removes it.
 */
function FilterChip( {
	property,
	condition,
	people,
	isNew,
	onChange,
	onRemove,
}: {
	property: Property;
	condition: Condition;
	people: Person[];
	isNew: boolean;
	onChange: ( condition: Condition ) => void;
	onRemove: () => void;
} ) {
	const text = conditionText( property, condition, people );

	return (
		<li className="tinta-filters__chip">
			<Dropdown
				defaultOpen={ isNew }
				popoverProps={ { placement: 'bottom-start' } }
				renderToggle={ ( { isOpen, onToggle } ) => (
					<Button
						size="small"
						aria-expanded={ isOpen }
						onClick={ onToggle }
					>
						{ text }
					</Button>
				) }
				renderContent={ () => (
					<ConditionEditor
						property={ property }
						condition={ condition }
						people={ people }
						onChange={ onChange }
					/>
				) }
			/>
			<Button
				size="small"
				icon={ closeSmall }
				label={ sprintf(
					/* translators: %s: filter, such as "Status is Done". */
					__( 'Remove filter: %s', 'tinta' ),
					text
				) }
				onClick={ onRemove }
			/>
		</li>
	);
}

/**
 * A condition's operator, when there's a choice, and its value.
 *
 * @param props           Props.
 * @param props.property  Property it's on.
 * @param props.condition Condition.
 * @param props.people    People a person property can name.
 * @param props.onChange  Changes the condition.
 */
function ConditionEditor( {
	property,
	condition,
	people,
	onChange,
}: {
	property: Property;
	condition: Condition;
	people: Person[];
	onChange: ( condition: Condition ) => void;
} ) {
	const labels = operatorLabels();
	const operators = OPERATORS[ property.type ];
	const Field = FIELDS[ property.type ] ?? OptionsField;

	return (
		<div className="tinta-filter-editor">
			{ operators.length > 1 && (
				<SelectControl
					__next40pxDefaultSize
					__nextHasNoMarginBottom
					label={ property.name }
					value={ condition.operator }
					options={ operators.map( ( value ) => ( {
						value,
						label: labels[ value ],
					} ) ) }
					onChange={ ( operator ) =>
						onChange( {
							...condition,
							operator: operator as Operator,
						} )
					}
				/>
			) }
			{ takesValue( condition.operator ) && (
				<Field
					property={ property }
					value={ condition.value }
					people={ people }
					onChange={ ( value ) =>
						onChange( { ...condition, value } )
					}
				/>
			) }
		</div>
	);
}

/**
 * Options to match any of.
 *
 * @param props          Props.
 * @param props.property Property.
 * @param props.value    Option ids chosen.
 * @param props.onChange Changes them.
 */
function OptionsField( { property, value, onChange }: FieldProps ) {
	return (
		<Choices
			label={ property.name }
			choices={ ( property.options ?? [] ).map( ( option ) => ( {
				value: option.id ?? 0,
				label: <OptionPill option={ option } />,
			} ) ) }
			chosen={ value }
			onChange={ onChange }
		/>
	);
}

/**
 * People to match any of, whoever looks first.
 *
 * @param props          Props.
 * @param props.property Property.
 * @param props.value    User IDs chosen, or `ME`.
 * @param props.people   People to choose from.
 * @param props.onChange Changes them.
 */
function PeopleField( { property, value, people, onChange }: FieldProps ) {
	return (
		<Choices
			label={ property.name }
			choices={ [
				{ value: ME, label: __( 'Me', 'tinta' ) },
				...people.map( ( { id, name } ) => ( {
					value: id,
					label: name,
				} ) ),
			] }
			chosen={ value }
			onChange={ onChange }
		/>
	);
}

/**
 * A checkbox for each choice.
 *
 * @param props          Props.
 * @param props.label    What they choose.
 * @param props.choices  Values and labels.
 * @param props.chosen   Values chosen.
 * @param props.onChange Changes them.
 */
function Choices( {
	label,
	choices,
	chosen,
	onChange,
}: {
	label: string;
	choices: Array< { value: string | number; label: React.ReactNode } >;
	chosen: Condition[ 'value' ];
	onChange: ( chosen: Condition[ 'value' ] ) => void;
} ) {
	return (
		<fieldset className="tinta-filter-editor__choices">
			<legend className="screen-reader-text">{ label }</legend>
			{ choices.map( ( choice ) => (
				<CheckboxControl
					key={ choice.value }
					__nextHasNoMarginBottom
					// The type asks for a string; the control renders any node.
					label={ choice.label as string }
					checked={ chosen.includes( choice.value ) }
					onChange={ ( isChosen ) =>
						onChange(
							isChosen
								? [ ...chosen, choice.value ]
								: chosen.filter(
										( value ) => value !== choice.value
									)
						)
					}
				/>
			) ) }
		</fieldset>
	);
}

/**
 * A date that moves with the calendar, or a day.
 *
 * @param props          Props.
 * @param props.value    Date.
 * @param props.onChange Changes it.
 */
function DateField( { value, onChange }: FieldProps ) {
	const date = String( value[ 0 ] ?? '' );
	const isRelative = relativeDates().some( ( item ) => item.value === date );

	return (
		<>
			<SelectControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={ __( 'Date', 'tinta' ) }
				value={ isRelative ? date : EXACT }
				options={ [
					...relativeDates(),
					{ value: EXACT, label: __( 'Exact date', 'tinta' ) },
				] }
				onChange={ ( chosen ) =>
					onChange( [ chosen === EXACT ? today() : chosen ] )
				}
			/>
			{ ! isRelative && (
				<DatePicker
					currentDate={ date ? localDate( date ) : undefined }
					onChange={ ( chosen ) =>
						onChange( [ chosen.slice( 0, 10 ) ] )
					}
				/>
			) }
		</>
	);
}

const EXACT = 'exact';

/**
 * Today on the person's clock, `YYYY-MM-DD`: where the calendar starts.
 */
function today(): string {
	const now = new Date();
	const pad = ( number: number ) => String( number ).padStart( 2, '0' );

	return `${ now.getFullYear() }-${ pad( now.getMonth() + 1 ) }-${ pad(
		now.getDate()
	) }`;
}

/**
 * Checked or not.
 *
 * @param props          Props.
 * @param props.property Property.
 * @param props.value    Whether it's checked.
 * @param props.onChange Changes it.
 */
function CheckboxField( { property, value, onChange }: FieldProps ) {
	return (
		<SelectControl
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			label={ property.name }
			value={ value[ 0 ] === false ? 'false' : 'true' }
			options={ [
				{ value: 'true', label: __( 'Checked', 'tinta' ) },
				{ value: 'false', label: __( 'Not checked', 'tinta' ) },
			] }
			onChange={ ( chosen ) => onChange( [ chosen === 'true' ] ) }
		/>
	);
}

const TYPING_DELAY = 300;

/**
 * A number or some text, applied a moment after typing stops.
 *
 * @param props          Props.
 * @param props.property Property.
 * @param props.value    Number or text.
 * @param props.onChange Changes it.
 */
function TypedField( { property, value, onChange }: FieldProps ) {
	const isNumber = property.type === 'number';
	const applied = String( value[ 0 ] ?? '' );
	const [ typed, setTyped ] = useState( applied );

	const apply = () => {
		const text = typed.trim();

		if ( text !== applied ) {
			onChange( text ? [ isNumber ? Number( text ) : text ] : [] );
		}
	};

	useEffect( () => {
		const timer = window.setTimeout( apply, TYPING_DELAY );

		return () => window.clearTimeout( timer );
	} );

	return (
		<TextControl
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			type={ isNumber ? 'number' : 'text' }
			step={ isNumber ? 'any' : undefined }
			label={ isNumber ? __( 'Number', 'tinta' ) : __( 'Text', 'tinta' ) }
			value={ typed }
			onChange={ setTyped }
			onBlur={ apply }
		/>
	);
}

/**
 * The field for each type of property; the others choose from options.
 */
const FIELDS: Partial<
	Record< Property[ 'type' ], ( props: FieldProps ) => JSX.Element >
> = {
	person: PeopleField,
	date: DateField,
	checkbox: CheckboxField,
	number: TypedField,
	text: TypedField,
};

/**
 * A condition in words, like "Status is Done" or "Due is empty"; one that
 * still needs a value ends in an ellipsis.
 *
 * @param property           Property it's on.
 * @param condition          Condition.
 * @param condition.operator Its operator.
 * @param condition.value    Its values.
 * @param people             People a person property can name.
 */
function conditionText(
	property: Property,
	{ operator, value }: Condition,
	people: Person[]
): string {
	const operatorText = operatorLabels()[ operator ];

	if ( ! takesValue( operator ) ) {
		return sprintf(
			/* translators: 1: property name, 2: "is empty" or "is not empty". */
			__( '%1$s %2$s', 'tinta' ),
			property.name,
			operatorText
		);
	}

	return sprintf(
		/* translators: 1: property name, 2: operator, such as "is" or "is before", 3: value, or several. */
		__( '%1$s %2$s %3$s', 'tinta' ),
		property.name,
		operatorText,
		value
			.map( ( item ) => itemText( property, item, people ) )
			.join( ', ' ) || '…'
	);
}

/**
 * One of a condition's values in words.
 *
 * @param property Property the condition is on.
 * @param item     Value.
 * @param people   People a person property can name.
 */
function itemText(
	property: Property,
	item: Condition[ 'value' ][ number ],
	people: Person[]
): string {
	switch ( property.type ) {
		case 'checkbox':
			return item
				? __( 'checked', 'tinta' )
				: __( 'not checked', 'tinta' );
		case 'person':
			return item === ME
				? __( 'Me', 'tinta' )
				: valueText( property, [ Number( item ) ], people );
		case 'date':
			return (
				relativeDates().find( ( date ) => date.value === item )
					?.label ?? valueText( property, item, people )
			);
	}

	return valueText( property, item, people );
}
