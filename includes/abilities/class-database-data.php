<?php
/**
 * Databases as abilities describe them.
 *
 * @package Tinta
 */

namespace Tinta\Abilities;

use Tinta\Databases\Schema;
use Tinta\Databases\Values;
use Tinta\Roles\People;

defined( 'ABSPATH' ) || exit;

/**
 * What abilities return about a database's properties and its pages' values,
 * with names where the workspace shows them, and the schemas for both.
 *
 * @phpstan-import-type Property from Schema
 */
final class Database_Data {

	/**
	 * A database's properties, and the people they can name when one takes
	 * people. Nothing for other pages.
	 *
	 * @param int $page_id Page ID.
	 * @return array{properties?: list<array<string, mixed>>, people?: list<array{id: int, name: string}>}
	 */
	public static function definition( int $page_id ): array {
		$schema = Schema::get( $page_id );

		if ( ! $schema ) {
			return array();
		}

		$definition = array( 'properties' => array_map( array( self::class, 'property' ), $schema['properties'] ) );

		if ( in_array( 'person', array_column( $schema['properties'], 'type' ), true ) ) {
			$definition['people'] = People::editors();
		}

		return $definition;
	}

	/**
	 * Schema of `definition()`.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function definition_schema(): array {
		return array(
			'properties' => array(
				'type'        => 'array',
				'description' => __( 'For a database: the properties each of its pages has.', 'tinta' ),
				'items'       => array(
					'type'       => 'object',
					'properties' => array(
						'id'      => array( 'type' => 'string' ),
						'name'    => array( 'type' => 'string' ),
						'type'    => array(
							'type' => 'string',
							'enum' => Schema::TYPES,
						),
						'options' => array(
							'type'        => 'array',
							'description' => __( 'Options of a status, select or multi_select. Those of a status are in a group: to_do, in_progress or done.', 'tinta' ),
							'items'       => array(
								'type'       => 'object',
								'properties' => array(
									'id'    => array( 'type' => 'integer' ),
									'name'  => array( 'type' => 'string' ),
									'group' => array(
										'type' => 'string',
										'enum' => Schema::GROUPS,
									),
								),
							),
						),
					),
				),
			),
			'people'     => array(
				'type'        => 'array',
				'description' => __( 'For a database with a person property: the people it can name.', 'tinta' ),
				'items'       => self::person_schema(),
			),
		);
	}

	/**
	 * The values of a page in a database. Nothing for other pages.
	 *
	 * @param int $page_id Page ID.
	 * @return array{values?: object}
	 */
	public static function values( int $page_id ): array {
		$schema = Schema::get( (int) wp_get_post_parent_id( $page_id ) );

		if ( ! $schema ) {
			return array();
		}

		$properties = Schema::by_id( $schema );
		$values     = Values::read( $page_id );

		foreach ( $values as $id => $value ) {
			$values[ $id ] = self::value( $properties[ $id ], $value );
		}

		return array( 'values' => (object) $values );
	}

	/**
	 * Schema of `values()`.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function values_schema(): array {
		return array(
			'values' => array(
				'type'                 => 'object',
				'description'          => __( 'For a page in a database: its values by property id, with the names of options and people. Properties without a value are left out.', 'tinta' ),
				'additionalProperties' => array(
					'type'  => array( 'string', 'number', 'boolean', 'array' ),
					'items' => array( 'type' => array( 'string', 'object' ) ),
				),
			),
		);
	}

	/**
	 * Schema of the values an ability takes. WordPress converts each one to
	 * the first type that fits: text like "42" stays text, and an ID an integer.
	 *
	 * @return array<string, mixed>
	 */
	public static function input_schema(): array {
		return array(
			'type'                 => 'object',
			'description'          => __( 'For a page in a database: values by property id. Get the database’s properties first, with tinta/get-page. Options go by name, people as a list of ids, dates like 2026-12-31 or 2026-12-31T14:30. Properties left out stay as they are; null clears one.', 'tinta' ),
			'additionalProperties' => array(
				'type'  => array( 'string', 'integer', 'number', 'boolean', 'array', 'null' ),
				'items' => array( 'type' => array( 'string', 'integer' ) ),
			),
		);
	}

	/**
	 * Loads the people some pages' values name into the cache, in one query.
	 *
	 * @param int[] $page_ids Page IDs.
	 */
	public static function prime_people( array $page_ids ): void {
		$people = array();

		foreach ( $page_ids as $page_id ) {
			$schema = Schema::get( (int) wp_get_post_parent_id( $page_id ) );
			$types  = $schema ? array_column( $schema['properties'], 'type', 'id' ) : array();
			$named  = array_intersect_key( in_array( 'person', $types, true ) ? Values::read( $page_id ) : array(), array_intersect( $types, array( 'person' ) ) );

			array_push( $people, ...array_merge( ...array_values( $named ) ) );
		}

		cache_users( array_unique( $people ) );
	}

	/**
	 * A property, without what only the workspace uses.
	 *
	 * @param array $property Property.
	 * @phpstan-param Property $property
	 * @return array<string, mixed>
	 */
	private static function property( array $property ): array {
		$shown = array_intersect_key( $property, array_flip( array( 'id', 'name', 'type' ) ) );

		if ( isset( $property['options'] ) ) {
			$shown['options'] = array_map( static fn( array $option ): array => array_diff_key( $option, array( 'color' => true ) ), $property['options'] );
		}

		return $shown;
	}

	/**
	 * A value with names instead of ids; people keep theirs too, since that's
	 * how they're set.
	 *
	 * @param array $property Property.
	 * @phpstan-param Property $property
	 * @param mixed $value    Value.
	 */
	private static function value( array $property, mixed $value ): mixed {
		$options = array_column( $property['options'] ?? array(), 'name', 'id' );

		return match ( $property['type'] ) {
			'status', 'select' => $options[ $value ],
			'multi_select'     => array_map( static fn( int $id ): string => $options[ $id ], $value ),
			'person'           => array_map( array( self::class, 'person' ), $value ),
			default            => $value,
		};
	}

	/**
	 * A person's id and name; the name is "Someone" for people who can't edit
	 * pages anymore, as in the workspace.
	 *
	 * @param int $user_id User ID.
	 * @return array{id: int, name: string}
	 */
	private static function person( int $user_id ): array {
		$user = get_userdata( $user_id );

		return array(
			'id'   => $user_id,
			'name' => $user && user_can( $user, 'edit_tinta_docs' ) ? $user->display_name : __( 'Someone', 'tinta' ),
		);
	}

	/**
	 * Schema of a person.
	 *
	 * @return array<string, mixed>
	 */
	private static function person_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'id'   => array( 'type' => 'integer' ),
				'name' => array( 'type' => 'string' ),
			),
		);
	}
}
