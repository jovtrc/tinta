<?php
/**
 * REST routes for the page tree.
 *
 * @package Tinta
 */

namespace Tinta\Rest;

use Tinta\Docs\Post_Type;
use Tinta\Docs\Tree;
use Tinta\Workspace\Settings;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `GET tinta/v1/tree`: levels of the tree (the pages right inside some pages,
 * a hundred at a time), pages with every page they're inside, and the tree
 * generation. With `open`, also what the sidebar shows first: the top level,
 * the branches the person expanded, and the pages they pinned or opened.
 * `GET tinta/v1/tree/{id}`: how deep a page's subtree goes and how many pages it holds.
 */
final class Tree_Controller extends WP_REST_Controller {

	/**
	 * Most levels or pages one request asks for.
	 */
	private const MAX_ITEMS = 500;

	/**
	 * Sets the route and the tree it serves.
	 *
	 * @param Tree $tree Page tree.
	 */
	public function __construct( private Tree $tree ) {
		$this->namespace = 'tinta/v1';
		$this->rest_base = 'tree';
	}

	/**
	 * Hooks route registration.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$ids = array(
			'type'     => 'array',
			'items'    => array(
				'type'    => 'integer',
				'minimum' => 0,
			),
			'maxItems' => self::MAX_ITEMS,
			'default'  => array(),
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => array(
						'parents' => array( 'description' => __( 'Pages whose subpages to list; 0 for the top level.', 'tinta' ) ) + $ids,
						'offset'  => array(
							'description' => __( 'Subpages to skip in each level, to list more of it.', 'tinta' ),
							'type'        => 'integer',
							'minimum'     => 0,
							'default'     => 0,
						),
						'pages'   => array( 'description' => __( 'Pages to return, with every page they’re inside.', 'tinta' ) ) + $ids,
						'open'    => array(
							'description' => __( 'Also return what the sidebar shows first: the top level, the branches you expanded or that hold the pages asked for, and the pages you pinned or opened.', 'tinta' ),
							'type'        => 'boolean',
							'default'     => false,
						),
					),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => array(
						'id' => array(
							'description' => __( 'Page ID.', 'tinta' ),
							'type'        => 'integer',
						),
					),
				),
			)
		);
	}

	/**
	 * Only workspace users read the tree.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		if ( current_user_can( 'tinta_access' ) ) {
			return true;
		}

		return new WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to see this workspace.', 'tinta' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Workspace users who can read the page.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		$page_id = (int) $request['id'];
		$allowed = $this->get_items_permissions_check( $request );

		if ( true !== $allowed ) {
			return $allowed;
		}

		return Post_Type::is_page( $page_id ) && current_user_can( 'read_post', $page_id )
			? true
			: new WP_Error( 'rest_post_invalid_id', __( 'Invalid page ID.', 'tinta' ), array( 'status' => 404 ) );
	}

	/**
	 * Returns levels and pages.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_items( $request ) {
		$page_ids = array_map( 'intval', $request['pages'] );
		$pages    = $this->tree->with_ancestors( $page_ids );
		$levels   = array();
		$also     = array();

		if ( $request['open'] ) {
			$prefs    = User_Prefs_Field::read( get_current_user_id() );
			$expanded = $prefs['expanded'];

			foreach ( $page_ids as $page_id ) {
				array_push( $expanded, ...Tree::ancestors( $page_id, $pages ) );
			}

			$levels = $this->open_levels( array_flip( $expanded ) );
			$also   = array_merge( Settings::get()['pinned'], (array) $prefs['pinned'], (array) $prefs['recent'] );
		}

		foreach ( array_diff( array_unique( array_map( 'intval', $request['parents'] ) ), array_column( $levels, 'parent' ) ) as $parent ) {
			$levels[] = array( 'parent' => $parent ) + $this->tree->children( $parent, (int) $request['offset'] );
		}

		foreach ( $levels as $level ) {
			$pages += array_column( $level['pages'], null, 'id' );
		}

		$pages += $this->tree->with_ancestors( array_diff( $also, array_keys( $pages ) ) );
		$pages += $this->tree->with_ancestors( array_diff( array_column( $pages, 'parent' ), array( 0 ), array_keys( $pages ) ) );

		return rest_ensure_response(
			array(
				'generation' => $this->tree->generation(),
				'pinned'     => Settings::get()['pinned'],
				'levels'     => array_map(
					static fn( array $level ): array => array(
						'parent' => $level['parent'],
						'pages'  => array_column( $level['pages'], 'id' ),
						'total'  => $level['total'],
					),
					$levels
				),
				'pages'      => array_values( $pages ),
			)
		);
	}

	/**
	 * How deep a page's subtree goes and how many pages are inside it.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_item( $request ) {
		$page_id = (int) $request['id'];
		$subtree = $this->tree->subtree( $page_id );

		return rest_ensure_response(
			array(
				'id'     => $page_id,
				'height' => $this->tree->height( $page_id ),
				'inside' => count( $subtree ) - 1,
			)
		);
	}

	/**
	 * The top level, then the subpages of each expanded page whose parents are
	 * all expanded, a level at a time. A database's rows aren't listed.
	 *
	 * @param array<int, int> $expanded Expanded page IDs, as keys.
	 * @return list<array{parent: int, pages: list<array<string, mixed>>, total: int}>
	 */
	private function open_levels( array $expanded ): array {
		$levels  = array();
		$parents = array( 0 );

		for ( $depth = 0; $parents && $depth < Post_Type::MAX_DEPTH; $depth++ ) {
			$next = array();

			foreach ( $parents as $parent ) {
				$level    = array( 'parent' => $parent ) + $this->tree->children( $parent );
				$levels[] = $level;

				foreach ( $level['pages'] as $page ) {
					if ( $page['subpages'] && ! $page['database'] && isset( $expanded[ $page['id'] ] ) ) {
						$next[] = $page['id'];
					}
				}
			}

			$parents = $next;
		}

		return $levels;
	}

	/**
	 * Response schema.
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema() {
		if ( ! $this->schema ) {
			$this->schema = array(
				'$schema'    => 'http://json-schema.org/draft-04/schema#',
				'title'      => 'tinta-tree',
				'type'       => 'object',
				'properties' => array(
					'generation' => array(
						'description' => __( 'Bumped on every tree change.', 'tinta' ),
						'type'        => 'integer',
						'readonly'    => true,
					),
					'pinned'     => array(
						'description' => __( 'Pages administrators pinned for everyone, in order.', 'tinta' ),
						'type'        => 'array',
						'readonly'    => true,
						'items'       => array( 'type' => 'integer' ),
					),
					'levels'     => array(
						'description' => __( 'Subpages of the pages asked for, in order, and how many each has in all.', 'tinta' ),
						'type'        => 'array',
						'readonly'    => true,
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'parent' => array( 'type' => 'integer' ),
								'pages'  => array(
									'type'  => 'array',
									'items' => array( 'type' => 'integer' ),
								),
								'total'  => array( 'type' => 'integer' ),
							),
						),
					),
					'pages'      => array(
						'description' => __( 'Every page the levels list, the pages asked for, and every page they’re inside.', 'tinta' ),
						'type'        => 'array',
						'readonly'    => true,
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'id'       => array( 'type' => 'integer' ),
								'parent'   => array( 'type' => 'integer' ),
								'title'    => array( 'type' => 'string' ),
								'icon'     => array( 'type' => 'string' ),
								'subpages' => array( 'type' => 'integer' ),
								'database' => array(
									'description' => __( 'Whether the page is a database, whose subpages are its rows.', 'tinta' ),
									'type'        => 'boolean',
								),
							),
						),
					),
				),
			);
		}

		return $this->add_additional_fields_schema( $this->schema );
	}
}
