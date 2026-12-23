<?php
/**
 * A row's property values.
 *
 * @package Tinta
 */

namespace Tinta\Databases;

use Tinta\Docs\Post_Type;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * The values of a page in a database, kept in its `_tinta_values` meta: one
 * object keyed by property id, so a row's values are written at once and
 * changing a property's type doesn't rewrite them (they're read by the type
 * they have now, and kept if they don't fit it). Core's REST routes read and
 * write the meta: reads show the values that fit the properties now, and
 * writes change only the values sent (null clears one). A value that doesn't
 * fit its property is refused, with what would.
 *
 * Canonical values: an option id for status and select, a list of option
 * ids for multi-select, a list of user IDs for person, `YYYY-MM-DD` or
 * `YYYY-MM-DDThh:mm` for date, a number, a boolean for checkbox, and a
 * string for text.
 *
 * @phpstan-import-type Property from Schema
 * @phpstan-import-type Definition from Schema
 */
final class Values {

	public const META = '_tinta_values';

	private const MAX_TEXT = 2000;

	private const DATE = '/^(\d{4})-(\d{2})-(\d{2})(?:T(\d{2}):(\d{2}))?$/';

	/**
	 * Hooks the meta registration, REST reads and the check on REST writes.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_meta' ) );
		add_filter( 'rest_pre_insert_' . Post_Type::NAME, array( $this, 'check_request' ), 20, 2 );
		add_filter( 'rest_prepare_' . Post_Type::NAME, array( $this, 'show_values' ), 10, 2 );
	}

	/**
	 * Registers the meta for core's REST routes.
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
						'additionalProperties' => array(
							'type'  => array( 'string', 'integer', 'number', 'boolean', 'array', 'null' ),
							'items' => array( 'type' => array( 'string', 'integer' ) ),
						),
					),
				),
				'auth_callback' => static fn( $allowed, $meta_key, $post_id ) => current_user_can( 'edit_post', $post_id ),
			)
		);
	}

	/**
	 * Shows a page's values in REST as they fit its database's properties now.
	 *
	 * @param WP_REST_Response $response Response.
	 * @param WP_Post          $post     Page.
	 */
	public function show_values( WP_REST_Response $response, WP_Post $post ): WP_REST_Response {
		$data = $response->get_data();

		if ( is_array( $data ) && isset( $data['meta'] ) && is_array( $data['meta'] ) && array_key_exists( self::META, $data['meta'] ) ) {
			$data['meta'][ self::META ] = (object) ( $data['meta'][ self::META ] ? self::read( $post->ID ) : array() );
			$response->set_data( $data );
		}

		return $response;
	}

	/**
	 * Checks the values a REST write sends against the database the page is
	 * in, and merges them in canonical form with the ones it has.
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

		$page_id   = (int) ( $prepared_post->ID ?? 0 );
		$parent_id = isset( $prepared_post->post_parent ) ? (int) $prepared_post->post_parent : self::parent_of( $page_id );
		$values    = self::check( $parent_id, self::changed( (array) $meta[ self::META ], $page_id ) );

		if ( is_wp_error( $values ) ) {
			return $values;
		}

		$meta[ self::META ] = self::merged( $values, $page_id );
		$request->set_param( 'meta', $meta );

		return $prepared_post;
	}

	/**
	 * The values sent that differ from the ones the page shows, so a page
	 * read and sent back whole saves even when a value no longer fits (a
	 * person who left, say).
	 *
	 * @param array<string, mixed> $sent    Values sent, by property id.
	 * @param int                  $page_id Page ID; 0 for a new page.
	 * @return array<string, mixed>
	 */
	private static function changed( array $sent, int $page_id ): array {
		$shown = $page_id ? self::read( $page_id ) : array();

		return array_filter(
			$sent,
			static fn( $value, $id ): bool => ! array_key_exists( $id, $shown ) || $shown[ $id ] != $value, // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual -- JSON may turn whole numbers into floats.
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * Changes some of a row's values, leaving the others as they are; null
	 * clears one.
	 *
	 * @param int                  $page_id Page ID.
	 * @param array<string, mixed> $changes Values by property id.
	 * @return array<string, mixed>|WP_Error The row's values.
	 */
	public static function update( int $page_id, array $changes ): array|WP_Error {
		$changes = self::check( self::parent_of( $page_id ), $changes );

		if ( is_wp_error( $changes ) ) {
			return $changes;
		}

		update_post_meta( $page_id, self::META, wp_slash( self::merged( $changes, $page_id ) ) );

		return self::read( $page_id );
	}

	/**
	 * A row's values that fit its database's properties as they are now.
	 *
	 * @param int $page_id Page ID.
	 * @return array<string, mixed> Values by property id.
	 */
	public static function read( int $page_id ): array {
		$schema = Schema::get( self::parent_of( $page_id ) );

		return $schema ? self::fitting( self::stored( $page_id ), $schema ) : array();
	}

	/**
	 * The stored values that fit the properties as they are now.
	 *
	 * @param array<string, mixed> $stored Stored values.
	 * @param array                $schema Database schema.
	 * @phpstan-param Definition $schema
	 * @return array<string, mixed> Values by property id.
	 */
	public static function fitting( array $stored, array $schema ): array {
		$values = array();

		foreach ( Schema::by_id( $schema ) as $id => $property ) {
			$value = isset( $stored[ $id ] ) ? self::canonical( $property, $stored[ $id ] ) : null;

			if ( null !== $value && ! is_wp_error( $value ) ) {
				$values[ $id ] = $value;
			}
		}

		return $values;
	}

	/**
	 * Values checked against the database a page is in, in canonical form;
	 * null and empty values become null.
	 *
	 * @param int                  $database_id Database the page is in.
	 * @param array<string, mixed> $values      Values by property id.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function check( int $database_id, array $values ): array|WP_Error {
		$schema = Schema::get( $database_id );

		if ( ! $schema ) {
			return array_filter( $values, static fn( $value ): bool => null !== $value ) ? self::error( 'tinta_not_in_database', __( 'Only pages in a database have properties.', 'tinta' ) ) : array();
		}

		$properties = Schema::by_id( $schema );
		$checked    = array();

		foreach ( $values as $id => $value ) {
			if ( ! isset( $properties[ $id ] ) ) {
				return self::unknown_property( (string) $id, $properties );
			}

			$value = null === $value ? null : self::canonical( $properties[ $id ], $value, true );

			if ( is_wp_error( $value ) ) {
				return $value;
			}

			$checked[ $id ] = $value;
		}

		return $checked;
	}

	/**
	 * A value in canonical form for its property, null when it's empty, or
	 * the error that says what would fit.
	 *
	 * @param array $property Property.
	 * @phpstan-param Property $property
	 * @param mixed $value    Value.
	 * @param bool  $strict   Whether it's a write: people must be in the workspace, and a list with an item that doesn't fit is refused instead of shortened.
	 */
	public static function canonical( array $property, mixed $value, bool $strict = false ): mixed {
		if ( '' === $value || array() === $value ) {
			return null;
		}

		return match ( $property['type'] ) {
			'status', 'select' => self::option( $property, $value ),
			'multi_select'     => self::each( $value, static fn( $item ) => self::option( $property, $item ), $strict ),
			'person'           => self::each( $value, static fn( $item ) => self::person( $property, $item, $strict ), $strict ),
			'date'             => self::date( $property, $value ),
			'number'           => self::number( $property, $value ),
			'checkbox'         => is_bool( $value ) ? $value : self::invalid( $property, __( 'true or false', 'tinta' ) ),
			default            => self::text( $property, $value ),
		};
	}

	/**
	 * An option's id, from its id or its name.
	 *
	 * @param array $property Property.
	 * @phpstan-param Property $property
	 * @param mixed $value    Option id or name.
	 */
	private static function option( array $property, mixed $value ): int|WP_Error {
		foreach ( $property['options'] ?? array() as $option ) {
			if ( $value === $option['id'] || ( is_string( $value ) && 0 === strcasecmp( trim( $value ), $option['name'] ) ) ) {
				return $option['id'];
			}
		}

		$names = array_column( $property['options'] ?? array(), 'name' );

		return self::error(
			'tinta_invalid_value',
			$names
				/* translators: 1: value sent, 2: property name, 3: list of options. */
				? sprintf( __( '“%1$s” isn’t an option of %2$s. Options: %3$s.', 'tinta' ), self::shown( $value ), $property['name'], implode( ', ', $names ) )
				/* translators: %s: property name. */
				: sprintf( __( '%s has no options yet.', 'tinta' ), $property['name'] )
		);
	}

	/**
	 * A user who can open the workspace.
	 *
	 * @param array $property Property.
	 * @phpstan-param Property $property
	 * @param mixed $value    User ID.
	 * @param bool  $strict   Whether the user must be in the workspace.
	 */
	private static function person( array $property, mixed $value, bool $strict ): int|WP_Error {
		$user_id = is_int( $value ) && $value > 0 ? $value : 0;

		if ( $user_id && ( ! $strict || user_can( $user_id, 'edit_tinta_docs' ) ) ) {
			return $user_id;
		}

		/* translators: 1: value sent, 2: property name. */
		return self::error( 'tinta_invalid_value', sprintf( __( '%2$s takes the IDs of people who can edit pages, and %1$s isn’t one.', 'tinta' ), self::shown( $value ), $property['name'] ) );
	}

	/**
	 * A date, with a time if it has one.
	 *
	 * @param array $property Property.
	 * @phpstan-param Property $property
	 * @param mixed $value    Date.
	 */
	private static function date( array $property, mixed $value ): string|WP_Error {
		$valid = is_string( $value ) && preg_match( self::DATE, $value, $parts )
			&& checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] )
			&& (int) ( $parts[4] ?? 0 ) < 24 && (int) ( $parts[5] ?? 0 ) < 60;

		return $valid ? $value : self::invalid( $property, __( 'a date like 2026-12-31, or 2026-12-31T14:30 with a time', 'tinta' ) );
	}

	/**
	 * A number.
	 *
	 * @param array $property Property.
	 * @phpstan-param Property $property
	 * @param mixed $value    Number.
	 */
	private static function number( array $property, mixed $value ): int|float|WP_Error {
		$number = is_string( $value ) && is_numeric( $value ) ? $value + 0 : $value;

		return ( is_int( $number ) || is_float( $number ) ) && is_finite( $number ) ? $number : self::invalid( $property, __( 'a number', 'tinta' ) );
	}

	/**
	 * Plain text, as typed.
	 *
	 * @param array $property Property.
	 * @phpstan-param Property $property
	 * @param mixed $value    Text.
	 */
	private static function text( array $property, mixed $value ): string|WP_Error|null {
		if ( ! is_string( $value ) ) {
			return self::invalid( $property, __( 'text', 'tinta' ) );
		}

		$text = Plain_Text::lines( $value );

		if ( mb_strlen( $text ) > self::MAX_TEXT ) {
			/* translators: 1: property name, 2: most characters. */
			return self::error( 'tinta_invalid_value', sprintf( __( '%1$s takes up to %2$d characters.', 'tinta' ), $property['name'], self::MAX_TEXT ) );
		}

		return '' === $text ? null : $text;
	}

	/**
	 * A list of values, each checked, without repeats; one value is a list of
	 * one. On reads, items that no longer fit (a removed option) are left out.
	 *
	 * @param mixed    $value  Value or list.
	 * @param callable $check  Checks one item.
	 * @param bool     $strict Whether an item that doesn't fit refuses the list.
	 * @return list<int>|WP_Error|null
	 */
	private static function each( mixed $value, callable $check, bool $strict ): array|WP_Error|null {
		$items = array();

		foreach ( is_array( $value ) ? $value : array( $value ) as $item ) {
			$item = $check( $item );

			if ( is_wp_error( $item ) && $strict ) {
				return $item;
			}

			if ( ! is_wp_error( $item ) ) {
				$items[] = $item;
			}
		}

		return $items ? array_values( array_unique( $items ) ) : null;
	}

	/**
	 * The error for a property the database doesn't have, with the ones it has.
	 *
	 * @param string                  $id         Property id sent.
	 * @param array<string, Property> $properties Properties by id.
	 */
	public static function unknown_property( string $id, array $properties ): WP_Error {
		$valid = array_map( static fn( array $property ): string => "{$property['id']} ({$property['name']})", $properties );

		return self::error(
			'tinta_invalid_property',
			$valid
				/* translators: 1: property id sent, 2: list of property ids and names. */
				? sprintf( __( 'This database has no property “%1$s”. Its properties: %2$s.', 'tinta' ), $id, implode( ', ', $valid ) )
				/* translators: %s: property id sent. */
				: sprintf( __( 'This database has no property “%s”, nor any other yet.', 'tinta' ), $id )
		);
	}

	/**
	 * The error for a value of the wrong kind.
	 *
	 * @param array  $property Property.
	 * @phpstan-param Property $property
	 * @param string $expected What it takes.
	 */
	private static function invalid( array $property, string $expected ): WP_Error {
		/* translators: 1: property name, 2: what it takes, such as "a number". */
		return self::error( 'tinta_invalid_value', sprintf( __( '%1$s takes %2$s.', 'tinta' ), $property['name'], $expected ) );
	}

	/**
	 * A value as text, for messages.
	 *
	 * @param mixed $value Value.
	 */
	private static function shown( mixed $value ): string {
		return is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value );
	}

	/**
	 * The page a page is in; 0 for a new one, whatever the global post is.
	 *
	 * @param int $page_id Page ID.
	 */
	private static function parent_of( int $page_id ): int {
		return $page_id ? (int) wp_get_post_parent_id( $page_id ) : 0;
	}

	/**
	 * Checked values over the stored ones, without the ones cleared: what a
	 * page keeps in its meta.
	 *
	 * @param array<string, mixed> $changes Checked values by property id; null clears one.
	 * @param int                  $page_id Page ID, or 0 for a new page.
	 * @return array<string, mixed>
	 */
	public static function merged( array $changes, int $page_id = 0 ): array {
		$stored = $page_id ? self::stored( $page_id ) : array();

		return array_filter( $changes + $stored, static fn( $value ): bool => null !== $value );
	}

	/**
	 * The stored values.
	 *
	 * @param int $page_id Page ID.
	 * @return array<string, mixed>
	 */
	private static function stored( int $page_id ): array {
		$values = get_post_meta( $page_id, self::META, true );

		return is_array( $values ) ? $values : array();
	}

	/**
	 * A value error, for REST and abilities.
	 *
	 * @param string $code    Error code.
	 * @param string $message What's wrong, and what would fit.
	 */
	private static function error( string $code, string $message ): WP_Error {
		return new WP_Error( $code, $message, array( 'status' => 400 ) );
	}
}
