<?php
/**
 * Order of a database's rows.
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
 * Sorts a database's rows by a property in core's `wp/v2/tinta-docs`, which
 * already pages and counts them: `tinta_sort` takes the property's id, with
 * the database alone in `parent`, and core's `order` the direction. Rows
 * without a value go last either way, except for checkboxes, where that means
 * not checked. Ties keep the rows' own order, so pages never repeat a row.
 *
 * The values come from the index, joined to the pages: a row the index
 * doesn't have yet sorts as one without a value, and is never left out.
 *
 * @phpstan-import-type Property from Schema
 */
final class Row_Order {

	public const PARAM = 'tinta_sort';

	/**
	 * The rows' own order, as the tree has it.
	 */
	private const POSITION = array(
		'menu_order' => 'ASC',
		'title'      => 'ASC',
		'ID'         => 'ASC',
	);

	/**
	 * Hooks the REST parameter and the query.
	 */
	public function register(): void {
		add_filter( 'rest_' . Post_Type::NAME . '_collection_params', array( $this, 'add_param' ) );
		add_filter( 'rest_' . Post_Type::NAME . '_query', array( $this, 'order_query' ), 10, 2 );
		add_filter( 'posts_clauses', array( $this, 'order_clauses' ), 10, 2 );
	}

	/**
	 * Adds the parameter to the pages' collection.
	 *
	 * @param array<string, array<string, mixed>> $params Collection parameters.
	 * @return array<string, array<string, mixed>>
	 */
	public function add_param( array $params ): array {
		$params[ self::PARAM ] = array(
			'description'       => __( 'Sort a database’s pages by one of its properties, by id. The database goes in “parent”, on its own.', 'tinta' ),
			'type'              => 'string',
			'validate_callback' => array( $this, 'check_param' ),
		);

		return $params;
	}

	/**
	 * Refuses a property the database doesn't have. Core validates parameters
	 * before it checks who's asking, so people outside the workspace get no
	 * hint of which properties exist: core shows them no pages anyway.
	 *
	 * @param mixed           $value   Property id.
	 * @param WP_REST_Request $request Request.
	 * @param string          $param   Parameter name.
	 * @return true|WP_Error
	 */
	public function check_param( $value, WP_REST_Request $request, string $param ) {
		$valid = rest_validate_request_arg( $value, $request, $param );

		if ( true !== $valid || ! current_user_can( 'tinta_access' ) || self::property( $request ) ) {
			return $valid;
		}

		return new WP_Error(
			'rest_invalid_param',
			/* translators: %s: property id. */
			sprintf( __( 'There’s no property “%s” to sort by in this database.', 'tinta' ), $value )
		);
	}

	/**
	 * Settles ties in the orders the workspace asks for, and notes the
	 * property to sort by for `order_clauses()`.
	 *
	 * @param array<string, mixed> $args    `WP_Query` arguments.
	 * @param WP_REST_Request      $request Request.
	 * @return array<string, mixed>
	 */
	public function order_query( array $args, WP_REST_Request $request ): array {
		$direction = 'asc' === strtolower( (string) ( $args['order'] ?? '' ) ) ? 'ASC' : 'DESC';
		$property  = self::property( $request );
		$orderby   = $args['orderby'] ?? '';

		if ( $property && Values_Index::exists() ) {
			return self::query_args( self::database_id( $request ), $property, $direction ) + $args;
		}

		if ( 'menu_order' === $orderby || 'title' === $orderby ) {
			$args['orderby'] = array( $orderby => $direction ) + self::POSITION;
		}

		return $args;
	}

	/**
	 * The `WP_Query` arguments that sort a database's rows by a property.
	 *
	 * @param int    $database_id Database page ID.
	 * @param array  $property    Property.
	 * @phpstan-param Property $property
	 * @param string $direction   ASC or DESC.
	 * @return array<string, mixed>
	 */
	public static function query_args( int $database_id, array $property, string $direction ): array {
		return array(
			'orderby'   => self::POSITION,
			self::PARAM => array( $database_id, $property, $direction ),
		);
	}

	/**
	 * Puts the property's value before the rows' own order.
	 *
	 * @param array<string, string> $clauses SQL clauses.
	 * @param WP_Query              $query   Query.
	 * @return array<string, string>
	 */
	public function order_clauses( array $clauses, WP_Query $query ): array {
		global $wpdb;

		$sort = $query->get( self::PARAM );

		if ( ! is_array( $sort ) ) {
			return $clauses;
		}

		list( $database_id, $property, $direction ) = $sort;

		$value = 'checkbox' === $property['type'] ? 'COALESCE(tinta_sort.sort_value, 0)' : 'tinta_sort.sort_value IS NULL, tinta_sort.sort_value';

		$clauses['join']   .= ' LEFT JOIN (' . self::values_sql( $database_id, $property ) . ") tinta_sort ON tinta_sort.post_id = {$wpdb->posts}.ID";
		$clauses['orderby'] = "{$value} {$direction}, {$clauses['orderby']}";

		return $clauses;
	}

	/**
	 * The property a request sorts by, if its database has it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return Property|null
	 */
	private static function property( WP_REST_Request $request ): ?array {
		$id     = $request[ self::PARAM ];
		$schema = is_string( $id ) ? Schema::get( self::database_id( $request ) ) : null;

		return $schema ? Schema::by_id( $schema )[ $id ] ?? null : null;
	}

	/**
	 * The one page a request lists the subpages of, or 0.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function database_id( WP_REST_Request $request ): int {
		$parents = wp_parse_id_list( $request['parent'] ?? array() );

		return 1 === count( $parents ) ? $parents[0] : 0;
	}

	/**
	 * Each row's value to sort by. A row with several options or people sorts
	 * by the first of them.
	 *
	 * @param int   $database_id Database page ID.
	 * @param array $property    Property.
	 * @phpstan-param Property $property
	 */
	private static function values_sql( int $database_id, array $property ): string {
		$value = match ( $property['type'] ) {
			'status', 'select', 'multi_select' => self::place_sql( self::option_ids( $property ) ),
			'person'                           => self::place_sql( self::people_ids( $database_id, $property['key'] ) ),
			'date', 'number'                   => 'value_num',
			'checkbox'                         => 'value_int',
			default                            => 'SUBSTR(value_text, 1, 191)',
		};

		return sprintf(
			'SELECT post_id, MIN(%s) AS sort_value FROM %s WHERE database_id = %d AND property = %d GROUP BY post_id',
			$value,
			Values_Index::table(),
			$database_id,
			$property['key']
		);
	}

	/**
	 * An ID's place in a list, as SQL.
	 *
	 * @param int[] $ids IDs, in order.
	 */
	private static function place_sql( array $ids ): string {
		$places = '';

		foreach ( $ids as $place => $id ) {
			$places .= sprintf( ' WHEN %d THEN %d', $id, $place );
		}

		return $places ? "CASE value_int{$places} END" : 'value_int';
	}

	/**
	 * A property's options, in order. Statuses go by group first: to do, in
	 * progress, done, as the menus list them.
	 *
	 * @param array $property Property.
	 * @phpstan-param Property $property
	 * @return int[]
	 */
	private static function option_ids( array $property ): array {
		$options = $property['options'] ?? array();
		$group   = static fn( array $option ): int => (int) array_search( $option['group'] ?? '', Schema::GROUPS, true );

		usort( $options, static fn( array $a, array $b ): int => $group( $a ) <=> $group( $b ) );

		return array_column( $options, 'id' );
	}

	/**
	 * The people a property names in a database's rows, by name.
	 *
	 * @param int $database_id Database page ID.
	 * @param int $key         The property's key in the index.
	 * @return int[]
	 */
	private static function people_ids( int $database_id, int $key ): array {
		global $wpdb;

		$table = Values_Index::table();
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT value_int FROM {$table} WHERE database_id = %d AND property = %d", $database_id, $key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tinta's own table; changes with every edit.

		return $ids ? array_map(
			'intval',
			get_users(
				array(
					'include' => array_map( 'intval', $ids ),
					'orderby' => 'display_name',
					'fields'  => 'ID',
				)
			)
		) : array();
	}
}
