<?php
/**
 * REST route for importing Markdown files.
 *
 * @package Tinta
 */

namespace Tinta\Rest;

use Tinta\Docs\Post_Type;
use Tinta\Transfer\Archive;
use Tinta\Transfer\Importer;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `POST tinta/v1/import`: Markdown files, or zips of them, as pages.
 */
final class Import_Controller extends WP_REST_Controller {

	/**
	 * Sets the route and the importer.
	 *
	 * @param Importer $importer Creates pages from files.
	 */
	public function __construct( private Importer $importer ) {
		$this->namespace = 'tinta/v1';
		$this->rest_base = 'import';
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
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => array(
						'parent' => array(
							'description' => __( 'Page the new pages go under, or 0 for the top level.', 'tinta' ),
							'type'        => 'integer',
							'minimum'     => 0,
							'default'     => 0,
						),
					),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * The user must be able to create pages, and to edit the one they go under.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function create_item_permissions_check( $request ) {
		$parent_id = (int) $request['parent'];

		if ( $parent_id && Post_Type::NAME !== get_post_type( $parent_id ) ) {
			return new WP_Error( 'tinta_invalid_parent', __( 'A page can only go under another page.', 'tinta' ), array( 'status' => 404 ) );
		}

		if ( ! current_user_can( 'edit_tinta_docs' ) || ( $parent_id && ! current_user_can( 'edit_post', $parent_id ) ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Sorry, you are not allowed to create pages here.', 'tinta' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		return true;
	}

	/**
	 * Creates the pages.
	 *
	 * @param \WP_REST_Request $request Request, with the files in `files`.
	 * @return \WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		$files = $this->read_files( $request->get_file_params()['files'] ?? array() );

		if ( is_wp_error( $files ) ) {
			return $files;
		}

		$ids = $this->importer->import( $files, (int) $request['parent'] );

		if ( is_wp_error( $ids ) ) {
			return $ids;
		}

		$response = rest_ensure_response( array( 'ids' => $ids ) );
		$response->set_status( 201 );

		return $response;
	}

	/**
	 * Markdown of the uploaded files, with what's inside the zips.
	 *
	 * @param array<string, mixed> $uploads PHP's list of uploaded files.
	 * @return array<string, string>|WP_Error Markdown by path.
	 */
	private function read_files( array $uploads ) {
		$files = array();

		foreach ( (array) ( $uploads['name'] ?? array() ) as $index => $name ) {
			$name = (string) $name;
			$path = (string) ( (array) $uploads['tmp_name'] )[ $index ];

			if ( UPLOAD_ERR_OK !== (int) ( (array) $uploads['error'] )[ $index ] ) {
				return new WP_Error(
					'tinta_upload_failed',
					/* translators: 1: file name, 2: size, like "2 MB". */
					sprintf( __( '%1$s couldn’t be uploaded. This site accepts files up to %2$s.', 'tinta' ), $name, size_format( wp_max_upload_size() ) ),
					array( 'status' => 400 )
				);
			}

			$found = match ( strtolower( pathinfo( $name, PATHINFO_EXTENSION ) ) ) {
				'zip'            => Archive::unpack( $path ),
				'md', 'markdown' => array( basename( $name ) => (string) file_get_contents( $path ) ), // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- The uploaded file.
				default          => array(),
			};

			if ( is_wp_error( $found ) ) {
				return $found;
			}

			$files += $found;
		}

		return $files;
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
				'title'      => 'tinta-import',
				'type'       => 'object',
				'properties' => array(
					'ids' => array(
						'description' => __( 'Pages created; the first is at the top.', 'tinta' ),
						'type'        => 'array',
						'items'       => array( 'type' => 'integer' ),
						'readonly'    => true,
					),
				),
			);
		}

		return $this->add_additional_fields_schema( $this->schema );
	}
}
