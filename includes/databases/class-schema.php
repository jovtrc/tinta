<?php
/**
 * A database's properties.
 *
 * @package Tinta
 */

namespace Tinta\Databases;

use Tinta\Docs\Post_Type;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * The properties a database page defines for its rows, kept in the page's
 * `_tinta_database` meta. Each property has a stable `id` (used in the API
 * and in `_tinta_values`), a small integer `key` (used in the index), a name
 * and a type; status and select properties also have options, each with a
 * stable integer `id`. Core's REST routes read and write the meta: a write
 * sends the properties, and the definition is built from them as `save()`
 * builds it, keeping ids and keys stable and never giving a removed
 * property's id to a new one, since rows keep their values. Null turns the
 * database back into a page. A page at the deepest level can't become a
 * database: its rows would have nowhere to go.
 *
 * @phpstan-type Option array{id: int, name: string, color: string, group?: string}
 * @phpstan-type Property array{id: string, key: int, name: string, type: string, options?: list<Option>}
 * @phpstan-type Definition array{version: int, properties: list<Property>, next_key: int, next_option: int, retired: list<string>}
 */
final class Schema {

	public const META = '_tinta_database';

	public const TYPES = array( 'status', 'select', 'multi_select', 'person', 'date', 'number', 'checkbox', 'text' );

	public const COLORS = array( 'default', 'gray', 'brown', 'orange', 'yellow', 'green', 'blue', 'purple', 'pink', 'red' );

	public const GROUPS = array( 'to_do', 'in_progress', 'done' );

	public const MAX_PROPERTIES = 50;

	public const MAX_OPTIONS = 200;

	private const MAX_NAME = 100;

	private const WITH_OPTIONS = array( 'status', 'select', 'multi_select' );

	/**
	 * Ids the page itself uses, so no property takes them.
	 */
	private const RESERVED = array( 'id', 'title', 'content', 'parent', 'icon', 'created', 'created_by', 'modified', 'modified_by' );

	/**
	 * Hooks the meta registration.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_meta' ) );
		add_filter( 'rest_pre_insert_' . Post_Type::NAME, array( $this, 'check_request' ), 20, 2 );
	}

	/**
	 * Registers the meta in core's REST routes, for people who can edit the page.
	 */
	public function register_meta(): void {
		register_post_meta(
			Post_Type::NAME,
			self::META,
			array(
				'type'          => 'object',
				'single'        => true,
				'show_in_rest'  => array(
					'schema' => array(
						'type'                 => 'object',
						'additionalProperties' => true,
					),
				),
				'auth_callback' => static fn( $allowed, $meta_key, $post_id ) => current_user_can( 'edit_post', $post_id ),
			)
		);
	}

	/**
	 * Builds the definition a REST write sends properties for. The definition
	 * sent back as it reads changes nothing, nor does an empty one: an editor
	 * opened before the page became a database sends what it read then.
	 *
	 * @param \stdClass|WP_Error $prepared_post Page about to be saved through REST.
	 * @param WP_REST_Request    $request       Request.
	 * @return \stdClass|WP_Error
	 */
	public function check_request( $prepared_post, $request ) {
		$meta = $request['meta'];

		if ( is_wp_error( $prepared_post ) || ! is_array( $meta ) || ! isset( $meta[ self::META ] ) ) {
			return $prepared_post;
		}

		$current = self::get( (int) ( $prepared_post->ID ?? 0 ) ) ?? array();
		$sent    = (array) $meta[ self::META ];

		if ( ! isset( $sent['properties'] ) || self::same( $sent, $current ) ) {
			unset( $meta[ self::META ] );
			$request->set_param( 'meta', $meta );

			return $prepared_post;
		}

		$schema = $current ? null : self::room_error( $prepared_post );
		$schema = $schema ?? self::build( $current ? $current : self::blank(), (array) $sent['properties'] );

		if ( is_wp_error( $schema ) ) {
			return $schema;
		}

		$meta[ self::META ] = $schema;
		$request->set_param( 'meta', $meta );

		return $prepared_post;
	}

	/**
	 * A database's properties, or null when the page isn't a database.
	 *
	 * @param int $page_id Page ID.
	 * @return Definition|null
	 */
	public static function get( int $page_id ): ?array {
		$schema = $page_id ? get_post_meta( $page_id, self::META, true ) : null;

		return is_array( $schema ) && isset( $schema['properties'] ) ? $schema + self::blank() : null;
	}

	/**
	 * Whether a page is a database.
	 *
	 * @param int $page_id Page ID.
	 */
	public static function is_database( int $page_id ): bool {
		return null !== self::get( $page_id );
	}

	/**
	 * A database's properties by id.
	 *
	 * @param array $schema Database schema.
	 * @phpstan-param Definition $schema
	 * @return array<string, Property>
	 */
	public static function by_id( array $schema ): array {
		return array_column( $schema['properties'], null, 'id' );
	}

	/**
	 * Sets a database's properties, in order. A property or option sent with
	 * the `id` it already has keeps it, with its values; new ones get the next
	 * ones free. A page with no properties yet becomes a database.
	 *
	 * @param int                              $page_id    Page ID.
	 * @param array<int, array<string, mixed>> $properties Properties: `name`, `type`, and `id` for one that exists; `options` with `name`, `color`, `group` and `id`.
	 * @return Definition|WP_Error
	 */
	public static function save( int $page_id, array $properties ): array|WP_Error {
		$schema = self::build( self::get( $page_id ) ?? self::blank(), $properties );

		if ( ! is_wp_error( $schema ) ) {
			update_post_meta( $page_id, self::META, wp_slash( $schema ) );
		}

		return $schema;
	}

	/**
	 * Whether a definition sent is the one stored. JSON may turn whole numbers
	 * into floats, so values compare loosely.
	 *
	 * @param array<mixed> $sent   Definition sent.
	 * @param array<mixed> $stored Definition stored, or empty.
	 */
	private static function same( array $sent, array $stored ): bool {
		return $sent == $stored; // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- See above.
	}

	/**
	 * Why a page can't become a database: it sits at the deepest level, where
	 * it can't hold pages.
	 *
	 * @param \stdClass $prepared_post Page about to be saved.
	 */
	private static function room_error( \stdClass $prepared_post ): ?WP_Error {
		$page_id   = (int) ( $prepared_post->ID ?? 0 );
		$parent_id = isset( $prepared_post->post_parent ) ? (int) $prepared_post->post_parent : (int) ( $page_id ? wp_get_post_parent_id( $page_id ) : 0 );

		if ( ( $parent_id ? Post_Type::level( $parent_id ) + 1 : 1 ) < Post_Type::MAX_DEPTH ) {
			return null;
		}

		return new WP_Error(
			'tinta_too_deep',
			/* translators: %d: deepest level a database can be at. */
			sprintf( __( 'A database needs room for its pages, so it can be at most %d levels deep.', 'tinta' ), Post_Type::MAX_DEPTH - 1 ),
			array( 'status' => 400 )
		);
	}

	/**
	 * The schema of a database with no properties.
	 *
	 * @return Definition
	 */
	private static function blank(): array {
		return array(
			'version'     => 1,
			'properties'  => array(),
			'next_key'    => 1,
			'next_option' => 1,
			'retired'     => array(),
		);
	}

	/**
	 * Builds a schema from the properties sent, keeping what the current one
	 * already had.
	 *
	 * @param array                            $current    Current schema.
	 * @phpstan-param Definition $current
	 * @param array<int, array<string, mixed>> $properties Properties sent.
	 * @return Definition|WP_Error
	 */
	private static function build( array $current, array $properties ): array|WP_Error {
		if ( count( $properties ) > self::MAX_PROPERTIES ) {
			/* translators: %d: most properties a database can have. */
			return self::error( sprintf( __( 'A database can have up to %d properties.', 'tinta' ), self::MAX_PROPERTIES ) );
		}

		$schema = array( 'properties' => array() ) + $current;
		$known  = self::by_id( $current );

		foreach ( array_values( $properties ) as $input ) {
			$property = self::property( (array) $input, $known, $schema );

			if ( is_wp_error( $property ) ) {
				return $property;
			}

			$schema['properties'][] = $property;
		}

		$removed           = array_diff( array_keys( $known ), array_column( $schema['properties'], 'id' ) );
		$schema['retired'] = array_values( array_unique( array_merge( $current['retired'], $removed ) ) );

		return self::unique_names( $schema['properties'] ) ?? $schema;
	}

	/**
	 * One property, checked, with its id, key and options.
	 *
	 * @param array<string, mixed>    $input  Property sent.
	 * @param array<string, Property> $known  Current properties by id.
	 * @param array                   $schema Schema being built; its counters move on.
	 * @phpstan-param Definition $schema
	 * @return Property|WP_Error
	 */
	private static function property( array $input, array $known, array &$schema ): array|WP_Error {
		$name = self::name( $input['name'] ?? '' );
		$type = $input['type'] ?? '';
		$id   = isset( $input['id'] ) ? (string) $input['id'] : '';

		if ( '' === $name ) {
			return self::error( __( 'Every property needs a name.', 'tinta' ) );
		}

		if ( ! in_array( $type, self::TYPES, true ) ) {
			/* translators: 1: property name, 2: list of types. */
			return self::error( sprintf( __( '“%1$s” needs a type: %2$s.', 'tinta' ), $name, implode( ', ', self::TYPES ) ) );
		}

		if ( '' !== $id && ( ! isset( $known[ $id ] ) || in_array( $id, array_column( $schema['properties'], 'id' ), true ) ) ) {
			/* translators: %s: property id. */
			return self::error( sprintf( __( 'There’s no property “%s” to change here. Leave out the id to add one.', 'tinta' ), $id ) );
		}

		$property = array(
			'id'   => '' === $id ? self::new_id( $name, $known, $schema ) : $id,
			'key'  => '' === $id ? $schema['next_key']++ : $known[ $id ]['key'],
			'name' => $name,
			'type' => $type,
		);

		if ( ! in_array( $type, self::WITH_OPTIONS, true ) ) {
			return $property;
		}

		$options = self::options( $input, $property, '' === $id ? array() : ( $known[ $id ]['options'] ?? array() ), $schema );

		return is_wp_error( $options ) ? $options : $property + array( 'options' => $options );
	}

	/**
	 * A property's options, checked, with their ids. A new status property
	 * sent without options gets Not started, In progress and Done.
	 *
	 * @param array<string, mixed>              $input    Property sent.
	 * @param array{name: string, type: string} $property Property being built.
	 * @param array                             $current  Options it had.
	 * @phpstan-param list<Option> $current
	 * @param array                             $schema   Schema being built; its option counter moves on.
	 * @phpstan-param Definition $schema
	 * @return list<Option>|WP_Error
	 */
	private static function options( array $input, array $property, array $current, array &$schema ): array|WP_Error {
		$is_status = 'status' === $property['type'];
		$inputs    = isset( $input['options'] ) ? array_values( (array) $input['options'] ) : ( $is_status && ! $current ? self::default_statuses() : $current );
		$known     = array_column( $current, null, 'id' );
		$options   = array();

		if ( count( $inputs ) > self::MAX_OPTIONS ) {
			/* translators: 1: property name, 2: most options a property can have. */
			return self::error( sprintf( __( '“%1$s” can have up to %2$d options.', 'tinta' ), $property['name'], self::MAX_OPTIONS ) );
		}

		if ( $is_status && ! $inputs ) {
			/* translators: %s: property name. */
			return self::error( sprintf( __( '“%s” is a status, so it needs at least one option.', 'tinta' ), $property['name'] ) );
		}

		foreach ( $inputs as $option ) {
			$option = (array) $option;
			$name   = self::name( $option['name'] ?? '' );
			$id     = isset( $option['id'] ) ? (int) $option['id'] : 0;

			if ( '' === $name || ( $id && ( ! isset( $known[ $id ] ) || isset( $options[ $id ] ) ) ) ) {
				/* translators: %s: property name. */
				return self::error( sprintf( __( 'Every option of “%s” needs a name, and only options it already has keep their id.', 'tinta' ), $property['name'] ) );
			}

			$id             = $id ? $id : $schema['next_option']++;
			$options[ $id ] = array(
				'id'    => $id,
				'name'  => $name,
				'color' => in_array( $option['color'] ?? '', self::COLORS, true ) ? $option['color'] : 'default',
			) + ( $is_status ? array( 'group' => in_array( $option['group'] ?? '', self::GROUPS, true ) ? $option['group'] : 'to_do' ) : array() );
		}

		return self::unique_names( $options, $property['name'] ) ?? array_values( $options );
	}

	/**
	 * The options a new status property starts with.
	 *
	 * @return list<array{name: string, color: string, group: string}>
	 */
	private static function default_statuses(): array {
		return array(
			array(
				'name'  => __( 'Not started', 'tinta' ),
				'color' => 'gray',
				'group' => 'to_do',
			),
			array(
				'name'  => __( 'In progress', 'tinta' ),
				'color' => 'blue',
				'group' => 'in_progress',
			),
			array(
				'name'  => __( 'Done', 'tinta' ),
				'color' => 'green',
				'group' => 'done',
			),
		);
	}

	/**
	 * An id for a new property, from its name: lowercase words joined by
	 * underscores, never a number (JSON objects would turn into lists), never
	 * used before in the database.
	 *
	 * @param string                  $name   Property name.
	 * @param array<string, Property> $known  Current properties by id.
	 * @param array                   $schema Schema being built.
	 * @phpstan-param Definition $schema
	 */
	private static function new_id( string $name, array $known, array $schema ): string {
		$base  = trim( (string) preg_replace( '/[^a-z0-9]+/', '_', strtolower( remove_accents( $name ) ) ), '_' );
		$base  = trim( substr( $base, 0, 40 ), '_' );
		$base  = '' === $base || is_numeric( $base ) ? trim( "property_{$base}", '_' ) : $base;
		$taken = array_merge( self::RESERVED, array_keys( $known ), array_column( $schema['properties'], 'id' ), $schema['retired'] );
		$id    = $base;

		$n = 1;
		while ( in_array( $id, $taken, true ) ) {
			$id = $base . '_' . ( ++$n );
		}

		return $id;
	}

	/**
	 * A name as typed, without markup or extra spaces.
	 *
	 * @param mixed $name Name sent.
	 */
	private static function name( mixed $name ): string {
		return is_string( $name ) ? mb_substr( sanitize_text_field( $name ), 0, self::MAX_NAME ) : '';
	}

	/**
	 * The error for two properties, or two options of one, with one name.
	 *
	 * @param array<array-key, array{name: string}> $items    Properties or options.
	 * @param string                                $property Property the options belong to; empty for properties.
	 */
	private static function unique_names( array $items, string $property = '' ): ?WP_Error {
		$names = array_map( 'mb_strtolower', array_column( $items, 'name' ) );
		$twice = array_diff_assoc( $names, array_unique( $names ) );

		if ( ! $twice ) {
			return null;
		}

		$name = array_values( $items )[ (int) array_search( reset( $twice ), $names, true ) ]['name'];

		return self::error(
			'' === $property
				/* translators: %s: property name. */
				? sprintf( __( 'Two properties are called “%s”. Each needs its own name.', 'tinta' ), $name )
				/* translators: 1: option name, 2: property name. */
				: sprintf( __( 'Two options of “%2$s” are called “%1$s”. Each needs its own name.', 'tinta' ), $name, $property )
		);
	}

	/**
	 * A schema error.
	 *
	 * @param string $message What's wrong, and what would work.
	 */
	private static function error( string $message ): WP_Error {
		return new WP_Error( 'tinta_invalid_schema', $message, array( 'status' => 400 ) );
	}
}
