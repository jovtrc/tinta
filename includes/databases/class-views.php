<?php
/**
 * A database's saved views.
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
 * The views people save on a database: a name, a table or a board grouped by
 * a property, the filters and the sort, for everyone who opens it. They're
 * kept in the page's `_tinta_views` meta, by id, which the client makes up.
 * Core's REST routes read and write them as they do a row's values: a write
 * changes only the views sent, and null deletes one, so two people saving at
 * once don't undo each other.
 *
 * Views are checked when saved. Changing the properties later doesn't rewrite
 * them: whoever shows a view leaves out what no longer fits.
 *
 * @phpstan-import-type Property from Schema
 * @phpstan-import-type Definition from Schema
 * @phpstan-type View array{name: string, layout: string, group_by?: string, filters: list<array{property: string, operator: string, value: list<int|float|bool|string>}>, sort?: array{by: string, order: string}}
 */
final class Views {

	public const META = '_tinta_views';

	/**
	 * What a view's id looks like. It starts with a letter because browsers
	 * put number-like keys of an object first, out of order.
	 */
	public const ID_PATTERN = '^[a-z][a-z0-9]{0,31}$';

	private const LAYOUTS = array( 'table', 'board' );

	/**
	 * Types of property a board can group pages by.
	 */
	private const GROUPING_TYPES = array( 'status', 'select' );

	private const MAX_VIEWS = 50;

	private const MAX_NAME = 100;

	/**
	 * Hooks the meta registration, REST reads and the check on REST writes.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_meta' ) );
		add_filter( 'rest_pre_insert_' . Post_Type::NAME, array( $this, 'check_request' ), 20, 2 );
		add_filter( 'rest_prepare_' . Post_Type::NAME, array( $this, 'show_views' ), 10, 2 );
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
				'show_in_rest'  => array( 'schema' => self::schema() ),
				'auth_callback' => static fn( $allowed, $meta_key, $post_id ) => current_user_can( 'edit_post', $post_id ),
			)
		);
	}

	/**
	 * Shows no views as an empty object, not a list.
	 *
	 * @param WP_REST_Response $response Response.
	 * @param WP_Post          $post     Page.
	 */
	public function show_views( WP_REST_Response $response, WP_Post $post ): WP_REST_Response {
		$data = $response->get_data();

		if ( is_array( $data ) && isset( $data['meta'] ) && is_array( $data['meta'] ) && array_key_exists( self::META, $data['meta'] ) ) {
			$data['meta'][ self::META ] = (object) self::read( $post->ID );
			$response->set_data( $data );
		}

		return $response;
	}

	/**
	 * Checks the views a REST write sends and merges them with the ones the
	 * database has. Views sent back as they read change nothing, even when
	 * one no longer fits the properties.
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

		$page_id = (int) ( $prepared_post->ID ?? 0 );
		$stored  = self::read( $page_id );
		$views   = self::merged( $page_id, $stored, (array) $meta[ self::META ] );

		if ( is_wp_error( $views ) ) {
			return $views;
		}

		$meta[ self::META ] = $views;

		if ( $views === $stored ) {
			unset( $meta[ self::META ] );
		}

		$request->set_param( 'meta', $meta );

		return $prepared_post;
	}

	/**
	 * A database's saved views, by id, in the order they were made.
	 *
	 * @param int $page_id Database page ID.
	 * @return array<string, View>
	 */
	public static function read( int $page_id ): array {
		$views = $page_id ? get_post_meta( $page_id, self::META, true ) : array();

		return is_array( $views ) ? $views : array();
	}

	/**
	 * The views with the changes sent, checked.
	 *
	 * @param int                  $page_id Database page ID.
	 * @param array                $views   Stored views.
	 * @phpstan-param array<string, View> $views
	 * @param array<string, mixed> $sent    Views sent, by id; null deletes one.
	 * @return array<string, View>|WP_Error
	 */
	private static function merged( int $page_id, array $views, array $sent ): array|WP_Error {
		foreach ( $sent as $id => $view ) {
			if ( null === $view ) {
				unset( $views[ $id ] );
				continue;
			}

			if ( isset( $views[ $id ] ) && $views[ $id ] == $view ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- JSON may turn whole numbers into floats.
				continue;
			}

			$view = self::view( $page_id, (array) $view );

			if ( is_wp_error( $view ) ) {
				return $view;
			}

			$views[ $id ] = $view;
		}

		/* translators: %d: most views a database can have. */
		return count( $views ) > self::MAX_VIEWS ? self::error( sprintf( __( 'A database can have up to %d views.', 'tinta' ), self::MAX_VIEWS ) ) : $views;
	}

	/**
	 * One view, checked against the database's properties.
	 *
	 * @param int                  $page_id Database page ID.
	 * @param array<string, mixed> $sent    View sent.
	 * @return View|WP_Error
	 */
	private static function view( int $page_id, array $sent ): array|WP_Error {
		$schema = Schema::get( $page_id );
		$name   = mb_substr( sanitize_text_field( $sent['name'] ), 0, self::MAX_NAME );

		if ( ! $schema ) {
			return self::error( __( 'Only databases have views.', 'tinta' ) );
		}

		if ( '' === $name ) {
			return self::error( __( 'Every view needs a name.', 'tinta' ) );
		}

		$properties = Schema::by_id( $schema );
		$conditions = Row_Filter::conditions( $properties, $sent['filters'] ?? array() );
		$sort       = $sent['sort'] ?? null;
		$is_board   = 'board' === ( $sent['layout'] ?? '' );
		$group_by   = $sent['group_by'] ?? '';

		if ( is_wp_error( $conditions ) ) {
			return $conditions;
		}

		if ( $is_board && ! in_array( $properties[ $group_by ]['type'] ?? '', self::GROUPING_TYPES, true ) ) {
			return self::error( __( 'A board groups pages by a status or a select property.', 'tinta' ) );
		}

		if ( $sort && 'title' !== $sort['by'] && ! isset( $properties[ $sort['by'] ] ) ) {
			return Values::unknown_property( $sort['by'], $properties );
		}

		$view = array(
			'name'    => $name,
			'layout'  => $sent['layout'] ?? 'table',
			'filters' => array_map(
				static fn( array $condition ): array => array(
					'property' => $condition['property']['id'],
					'operator' => $condition['operator'],
					'value'    => $condition['values'],
				),
				$conditions
			),
		);

		if ( $is_board ) {
			$view['group_by'] = $group_by;
		}

		if ( $sort ) {
			$view['sort'] = $sort;
		}

		return $view;
	}

	/**
	 * Schema of the meta: views by id, null to delete one.
	 *
	 * @return array<string, mixed>
	 */
	private static function schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'patternProperties'    => array(
				self::ID_PATTERN => array(
					'type'                 => array( 'object', 'null' ),
					'additionalProperties' => false,
					'properties'           => array(
						'name'     => array(
							'type'     => 'string',
							'required' => true,
						),
						'layout'   => array(
							'type' => 'string',
							'enum' => self::LAYOUTS,
						),
						'group_by' => array( 'type' => 'string' ),
						'filters'  => Row_Filter::schema(),
						'sort'     => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'properties'           => array(
								'by'    => array(
									'type'     => 'string',
									'required' => true,
								),
								'order' => array(
									'type'     => 'string',
									'enum'     => array( 'asc', 'desc' ),
									'required' => true,
								),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * An error about a view.
	 *
	 * @param string $message What's wrong.
	 */
	private static function error( string $message ): WP_Error {
		return new WP_Error( 'tinta_invalid_view', $message, array( 'status' => 400 ) );
	}
}
