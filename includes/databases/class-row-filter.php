<?php
/**
 * Filters for a database's rows.
 *
 * @package Tinta
 */

namespace Tinta\Databases;

use Tinta\Docs\Post_Type;
use WP_Error;
use WP_Query;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Finds a database's rows by their values, in core's `wp/v2/tinta-docs`
 * (`tinta_filter`, with the database alone in `parent`) and wherever PHP
 * queries rows. A filter is a list of conditions that all have to hold; one
 * with several values holds for any of them. Rows without a value match
 * `is_not`, as they aren't that value. People can be `me`, whoever asks, and
 * dates can be relative (`Relative_Date`), so saved filters work for everyone
 * and don't go out of date.
 *
 * The values come from the index, so a database the index is still filling
 * can't be filtered yet: rows would be missing without a word.
 *
 * @phpstan-import-type Property from Schema
 * @phpstan-type Condition array{property: Property, operator: string, values: list<int|float|bool|string>}
 */
final class Row_Filter {

	public const PARAM = 'tinta_filter';

	/**
	 * Operators each type of property takes.
	 */
	public const OPERATORS = array(
		'status'       => array( 'is', 'is_not', 'is_empty', 'is_not_empty' ),
		'select'       => array( 'is', 'is_not', 'is_empty', 'is_not_empty' ),
		'multi_select' => array( 'is', 'is_not', 'is_empty', 'is_not_empty' ),
		'person'       => array( 'is', 'is_not', 'is_empty', 'is_not_empty' ),
		'date'         => array( 'is', 'is_not', 'before', 'after', 'on_or_before', 'on_or_after', 'is_empty', 'is_not_empty' ),
		'number'       => array( 'is', 'is_not', 'less_than', 'greater_than', 'at_most', 'at_least', 'is_empty', 'is_not_empty' ),
		'checkbox'     => array( 'is' ),
		'text'         => array( 'is', 'is_not', 'contains', 'does_not_contain', 'is_empty', 'is_not_empty' ),
	);

	/**
	 * Whoever asks, in a filter on people.
	 */
	public const ME = 'me';

	private const MAX_CONDITIONS = 20;

	/**
	 * Operators that hold for the rows their values don't match.
	 */
	private const NEGATIVE = array( 'is_not', 'does_not_contain', 'is_empty' );

	private const WITHOUT_VALUE = array( 'is_empty', 'is_not_empty' );

	/**
	 * Hooks the REST parameter and the query.
	 */
	public function register(): void {
		add_filter( 'rest_' . Post_Type::NAME . '_collection_params', array( $this, 'add_param' ) );
		add_filter( 'rest_' . Post_Type::NAME . '_query', array( $this, 'filter_query' ), 10, 2 );
		add_filter( 'posts_clauses', array( $this, 'filter_clauses' ), 10, 2 );
	}

	/**
	 * Schema of a filter, for REST and abilities. Values also come as text,
	 * since GET requests send them in the URL.
	 *
	 * @return array<string, mixed>
	 */
	public static function schema(): array {
		$types = array( 'string', 'integer', 'number', 'boolean' );

		return array(
			'type'     => 'array',
			'maxItems' => self::MAX_CONDITIONS,
			'items'    => array(
				'type'                 => 'object',
				'required'             => array( 'property', 'operator' ),
				'additionalProperties' => false,
				'properties'           => array(
					'property' => array(
						'type'        => 'string',
						'description' => __( 'Property id.', 'tinta' ),
					),
					'operator' => array(
						'type'        => 'string',
						'enum'        => array_values( array_unique( array_merge( ...array_values( self::OPERATORS ) ) ) ),
						'description' => __( 'Every type but checkbox takes is, is_not, is_empty and is_not_empty; checkboxes take is. Dates also take before, after, on_or_before and on_or_after; numbers less_than, greater_than, at_most and at_least; text contains and does_not_contain.', 'tinta' ),
					),
					'value'    => array(
						'type'        => array( ...$types, 'array' ),
						'items'       => array( 'type' => $types ),
						'description' => __( 'What to compare with, or a list to match any of them: options by name or id, people by id or “me”, dates like 2026-12-31 or today, yesterday, tomorrow, this_week, last_week, next_week, this_month, last_month and next_month. Not needed for is_empty and is_not_empty.', 'tinta' ),
					),
				),
			),
		);
	}

	/**
	 * Adds the parameter to the pages' collection.
	 *
	 * @param array<string, array<string, mixed>> $params Collection parameters.
	 * @return array<string, array<string, mixed>>
	 */
	public function add_param( array $params ): array {
		$params[ self::PARAM ] = array(
			'description'       => __( 'Only a database’s pages whose values meet every condition. The database goes in “parent”, on its own.', 'tinta' ),
			'validate_callback' => array( $this, 'check_param' ),
		) + self::schema();

		return $params;
	}

	/**
	 * Refuses conditions that don't fit the database. Core validates
	 * parameters before it checks who's asking, so people outside the
	 * workspace get no hint of what the database has.
	 *
	 * @param mixed           $value   Conditions.
	 * @param WP_REST_Request $request Request.
	 * @param string          $param   Parameter name.
	 * @return true|WP_Error
	 */
	public function check_param( $value, WP_REST_Request $request, string $param ) {
		$valid = rest_validate_request_arg( $value, $request, $param );

		if ( true !== $valid || ! current_user_can( 'tinta_access' ) ) {
			return $valid;
		}

		$args = self::query_args( Row_Order::database_id( $request ), (array) $value );

		return is_wp_error( $args ) ? $args : true;
	}

	/**
	 * Notes the conditions for `filter_clauses()`.
	 *
	 * @param array<string, mixed> $args    `WP_Query` arguments.
	 * @param WP_REST_Request      $request Request.
	 * @return array<string, mixed>
	 */
	public function filter_query( array $args, WP_REST_Request $request ): array {
		$filter = $request[ self::PARAM ] ? self::query_args( Row_Order::database_id( $request ), (array) $request[ self::PARAM ] ) : array();

		return is_wp_error( $filter ) ? array( 'post__in' => array( 0 ) ) + $args : $filter + $args;
	}

	/**
	 * The `WP_Query` arguments that keep the rows meeting every condition, or
	 * what's wrong with the conditions.
	 *
	 * @param int                     $database_id Database page ID.
	 * @param array<array-key, mixed> $conditions  Conditions, as in `schema()`.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function query_args( int $database_id, array $conditions ): array|WP_Error {
		$schema = Schema::get( $database_id );

		if ( ! $conditions ) {
			return array();
		}

		if ( ! $schema ) {
			return self::error( __( 'Only a database’s pages can be filtered by their values, and this page isn’t a database.', 'tinta' ) );
		}

		if ( ! Values_Index::is_ready( $database_id ) ) {
			return new WP_Error( 'tinta_index_not_ready', __( 'This database’s index is still being built. Try again in a minute.', 'tinta' ), array( 'status' => 503 ) );
		}

		$checked = self::conditions( Schema::by_id( $schema ), $conditions );

		return is_wp_error( $checked ) ? $checked : array( self::PARAM => array( $database_id, $checked ) );
	}

	/**
	 * Conditions checked against a database's properties, or what's wrong
	 * with one of them.
	 *
	 * @param array<string, Property> $properties Properties by id.
	 * @param array<array-key, mixed> $sent       Conditions, as in `schema()`.
	 * @return list<Condition>|WP_Error
	 */
	public static function conditions( array $properties, array $sent ): array|WP_Error {
		$conditions = array();

		foreach ( $sent as $condition ) {
			$condition = self::condition( $properties, (array) $condition );

			if ( is_wp_error( $condition ) ) {
				return $condition;
			}

			$conditions[] = $condition;
		}

		return $conditions;
	}

	/**
	 * Keeps the rows that meet every condition.
	 *
	 * @param array<string, string> $clauses SQL clauses.
	 * @param WP_Query              $query   Query.
	 * @return array<string, string>
	 */
	public function filter_clauses( array $clauses, WP_Query $query ): array {
		$filter = $query->get( self::PARAM );

		if ( is_array( $filter ) ) {
			list( $database_id, $conditions ) = $filter;

			foreach ( $conditions as $condition ) {
				$clauses['where'] .= self::condition_sql( $database_id, $condition );
			}
		}

		return $clauses;
	}

	/**
	 * One condition, checked against the properties.
	 *
	 * @param array<string, Property> $properties Properties by id.
	 * @param array<string, mixed>    $sent       Condition sent.
	 * @return Condition|WP_Error
	 */
	private static function condition( array $properties, array $sent ): array|WP_Error {
		$property = $properties[ $sent['property'] ] ?? null;
		$operator = $sent['operator'];

		if ( ! $property ) {
			return Values::unknown_property( $sent['property'], $properties );
		}

		if ( ! in_array( $operator, self::OPERATORS[ $property['type'] ], true ) ) {
			/* translators: 1: property name, 2: list of operators. */
			return self::error( sprintf( __( '%1$s can be filtered with: %2$s.', 'tinta' ), $property['name'], implode( ', ', self::OPERATORS[ $property['type'] ] ) ) );
		}

		$values = in_array( $operator, self::WITHOUT_VALUE, true ) ? array() : self::values( $property, (array) ( $sent['value'] ?? '' ) );

		return is_wp_error( $values ) ? $values : array(
			'property' => $property,
			'operator' => $operator,
			'values'   => $values,
		);
	}

	/**
	 * The values a condition compares with, checked.
	 *
	 * @param array                   $property Property.
	 * @phpstan-param Property $property
	 * @param array<array-key, mixed> $sent     Values sent.
	 * @return non-empty-list<int|float|bool|string>|WP_Error
	 */
	private static function values( array $property, array $sent ): array|WP_Error {
		$values = array();

		foreach ( $sent as $value ) {
			$value = self::value( $property, $value );

			if ( is_wp_error( $value ) ) {
				return $value;
			}

			if ( null !== $value ) {
				$values[] = $value;
			}
		}

		/* translators: %s: property name. */
		return $values ? $values : self::error( sprintf( __( 'The filter on %s needs a value to compare with.', 'tinta' ), $property['name'] ) );
	}

	/**
	 * One value in the form its property keeps, `me` or a relative date; null
	 * when it's empty. Ids and checkboxes also come as text. People who left
	 * the workspace are fine: rows may still name them.
	 *
	 * @param array $property Property.
	 * @phpstan-param Property $property
	 * @param mixed $value    Value sent.
	 */
	private static function value( array $property, mixed $value ): mixed {
		$id = is_numeric( $value ) ? (int) $value : 0;

		switch ( $property['type'] ) {
			case 'status':
			case 'select':
			case 'multi_select':
				$one    = array( 'type' => 'select' ) + $property;
				$option = Values::canonical( $one, $value );

				return is_wp_error( $option ) && $id ? Values::canonical( $one, $id ) : $option;
			case 'person':
				$known = self::ME === $value ? $value : $id;

				return $known ? $known : Values::canonical( $property, $value, true );
			case 'date':
				return in_array( $value, Relative_Date::NAMES, true ) ? $value : Values::canonical( $property, $value );
			case 'checkbox':
				return Values::canonical( $property, is_string( $value ) && rest_is_boolean( $value ) ? rest_sanitize_boolean( $value ) : $value );
			case 'text':
				return Values::canonical( $property, is_scalar( $value ) ? (string) $value : $value );
		}

		return Values::canonical( $property, $value );
	}

	/**
	 * A condition as SQL.
	 *
	 * @param int   $database_id Database page ID.
	 * @param array $condition   Condition.
	 * @phpstan-param Condition $condition
	 */
	private static function condition_sql( int $database_id, array $condition ): string {
		global $wpdb;

		$property = $condition['property'];
		$operator = $condition['operator'];
		$values   = $condition['values'];

		if ( 'checkbox' === $property['type'] ) {
			$operator = $values[0] ? 'is_not_empty' : 'is_empty';
			$values   = array();
		}

		$matches = array_map( static fn( $value ): string => self::match_sql( $property['type'], $operator, $value ), $values );

		return sprintf(
			" AND {$wpdb->posts}.ID %s (SELECT post_id FROM %s WHERE database_id = %d AND property = %d%s)",
			in_array( $operator, self::NEGATIVE, true ) ? 'NOT IN' : 'IN',
			Values_Index::table(),
			$database_id,
			$property['key'],
			$matches ? ' AND (' . implode( ' OR ', $matches ) . ')' : ''
		);
	}

	/**
	 * SQL that finds a value in the index. The negative operators look for
	 * the same values as the others: `condition_sql()` leaves those rows out.
	 *
	 * @param string                $type     Property type.
	 * @param string                $operator Operator.
	 * @param int|float|bool|string $value    Value.
	 */
	private static function match_sql( string $type, string $operator, int|float|bool|string $value ): string {
		global $wpdb;

		if ( 'text' === $type ) {
			return in_array( $operator, array( 'contains', 'does_not_contain' ), true )
				? $wpdb->prepare( 'value_text LIKE %s', '%' . $wpdb->esc_like( (string) $value ) . '%' )
				: $wpdb->prepare( 'value_text = %s', $value );
		}

		if ( 'date' !== $type && 'number' !== $type ) {
			return sprintf( 'value_int = %d', self::ME === $value ? get_current_user_id() : $value );
		}

		list( $from, $to ) = array_map( 'wp_json_encode', 'date' === $type ? self::date_numbers( (string) $value ) : array( (float) $value, (float) $value ) );

		return match ( $operator ) {
			'before', 'less_than'     => "value_num < {$from}",
			'after', 'greater_than'   => "value_num > {$to}",
			'on_or_before', 'at_most' => "value_num <= {$to}",
			'on_or_after', 'at_least' => "value_num >= {$from}",
			default                   => "value_num BETWEEN {$from} AND {$to}",
		};
	}

	/**
	 * The first and last numbers a date covers in the index.
	 *
	 * @param string $date Date, or a relative one.
	 * @return array{0: float, 1: float}
	 */
	private static function date_numbers( string $date ): array {
		list( $first, $last ) = in_array( $date, Relative_Date::NAMES, true ) ? Relative_Date::days( $date ) : array( $date, $date );

		return array( Values_Index::date_range( $first )[0], Values_Index::date_range( $last )[1] );
	}

	/**
	 * A filter error.
	 *
	 * @param string $message What's wrong, and what would work.
	 */
	private static function error( string $message ): WP_Error {
		return new WP_Error( 'tinta_invalid_filter', $message, array( 'status' => 400 ) );
	}
}
