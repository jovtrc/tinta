<?php
/**
 * REST route for finding pages by title.
 *
 * @package Tinta
 */

namespace Tinta\Rest;

use Tinta\Docs\Finder;
use Tinta\Docs\Post_Type;
use Tinta\Docs\Tree;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `GET tinta/v1/pages/search`: pages whose title has some text, each with the
 * titles of the pages it's inside, for ⌘K and "Move to…". Core's search can't
 * return paths or leave out where a page can't move, so it would take a request
 * per result. With `moving`, leaves out that page's subtree and the pages it
 * can't go under; with no text, lists the top level.
 */
final class Page_Search_Controller extends WP_REST_Controller {

	/**
	 * Most matches read before paths and depth are checked.
	 */
	private const CANDIDATES = 100;

	/**
	 * Sets the route, the tree it reads paths from and the finder it searches with.
	 *
	 * @param Tree   $tree   Page tree.
	 * @param Finder $finder Finds pages by title.
	 */
	public function __construct( private Tree $tree, private Finder $finder ) {
		$this->namespace = 'tinta/v1';
		$this->rest_base = 'pages/search';
	}

	/**
	 * Hooks route registration.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => array(
						'search'   => array(
							'description' => __( 'Text the title has; leave it out to list the top level.', 'tinta' ),
							'type'        => 'string',
							'default'     => '',
						),
						'moving'   => array(
							'description' => __( 'Page being moved: leaves out the pages it can’t go under.', 'tinta' ),
							'type'        => 'integer',
							'minimum'     => 0,
							'default'     => 0,
						),
						'per_page' => array(
							'description' => __( 'Most pages to return.', 'tinta' ),
							'type'        => 'integer',
							'minimum'     => 1,
							'maximum'     => 50,
							'default'     => 20,
						),
					),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * Only workspace users search pages.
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
	 * Returns the pages found, with their paths.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_items( $request ) {
		$moving    = (int) $request['moving'];
		$exclude   = $moving ? $this->tree->subtree( $moving ) : array();
		$max_level = Post_Type::MAX_DEPTH - ( $moving ? $this->tree->height( $moving ) : 0 );
		$search    = trim( (string) $request['search'] );
		$found     = '' === $search
			? array_filter( $this->tree->children( 0, 0, self::CANDIDATES )['pages'], static fn( array $page ): bool => ! in_array( $page['id'], $exclude, true ) )
			: $this->finder->titles( $search, self::CANDIDATES, $exclude );
		$pages     = array_column( $found, null, 'id' ) + $this->tree->with_ancestors( array_column( $found, 'parent' ) );
		$results   = array();

		foreach ( $found as $page ) {
			$ancestors = Tree::ancestors( $page['id'], $pages );
			$top       = $ancestors ? $pages[ end( $ancestors ) ]['parent'] : $page['parent'];

			if ( 0 === $top && count( $ancestors ) < $max_level ) {
				$results[] = array(
					'id'     => $page['id'],
					'parent' => $page['parent'],
					'title'  => $page['title'],
					'icon'   => $page['icon'],
					'path'   => array_reverse( array_map( static fn( int $id ): string => $pages[ $id ]['title'], $ancestors ) ),
				);
			}
		}

		return rest_ensure_response( array_slice( $results, 0, (int) $request['per_page'] ) );
	}

	/**
	 * Schema of one page found.
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema() {
		if ( ! $this->schema ) {
			$this->schema = array(
				'$schema'    => 'http://json-schema.org/draft-04/schema#',
				'title'      => 'tinta-page-found',
				'type'       => 'object',
				'properties' => array(
					'id'     => array( 'type' => 'integer' ),
					'parent' => array( 'type' => 'integer' ),
					'title'  => array( 'type' => 'string' ),
					'icon'   => array( 'type' => 'string' ),
					'path'   => array(
						'description' => __( 'Titles of the pages it’s inside, from the top.', 'tinta' ),
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
					),
				),
			);
		}

		return $this->add_additional_fields_schema( $this->schema );
	}
}
