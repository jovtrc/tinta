<?php
/**
 * REST route for exporting pages.
 *
 * @package Tinta
 */

namespace Tinta\Rest;

use Tinta\Docs\Post_Type;
use Tinta\Transfer\Archive;
use Tinta\Transfer\Exporter;
use WP_Error;
use WP_HTTP_Response;
use WP_REST_Controller;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * `GET tinta/v1/docs/{id}/export`: the page as a Markdown file, or a zip of
 * files when it has subpages.
 */
final class Export_Controller extends WP_REST_Controller {

	/**
	 * Sets the route and the exporter.
	 *
	 * @param Exporter $exporter Writes pages as files.
	 */
	public function __construct( private Exporter $exporter ) {
		$this->namespace = 'tinta/v1';
		$this->rest_base = 'docs/(?P<id>[\d]+)/export';
	}

	/**
	 * Hooks route registration and the file output.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_pre_serve_request', array( $this, 'serve_file' ), 10, 2 );
	}

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				'args' => array(
					'id' => array(
						'description' => __( 'Page ID.', 'tinta' ),
						'type'        => 'integer',
					),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
				),
			)
		);
	}

	/**
	 * The user must be able to read the page.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		$page_id = (int) $request['id'];

		if ( Post_Type::NAME !== get_post_type( $page_id ) || 'trash' === get_post_status( $page_id ) ) {
			return new WP_Error( 'rest_post_invalid_id', __( 'Invalid page ID.', 'tinta' ), array( 'status' => 404 ) );
		}

		if ( ! current_user_can( 'read_post', $page_id ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Sorry, you are not allowed to read this page.', 'tinta' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		return true;
	}

	/**
	 * The file's bytes, with its type and name in the headers.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$files   = $this->exporter->files( (int) $request['id'] );
		$name    = (string) array_key_first( $files );
		$is_zip  = count( $files ) > 1;
		$content = $is_zip ? Archive::pack( $files ) : (string) reset( $files );

		if ( is_wp_error( $content ) ) {
			return $content;
		}

		$name = $is_zip ? (string) preg_replace( '/\.md$/', '.zip', $name ) : $name;

		return new WP_REST_Response(
			$content,
			200,
			array(
				'Content-Type'        => $is_zip ? 'application/zip' : 'text/markdown; charset=UTF-8',
				'Content-Disposition' => "attachment; filename*=UTF-8''" . rawurlencode( $name ),
			)
		);
	}

	/**
	 * Sends the file as it is, where REST would send JSON.
	 *
	 * @param bool             $is_served Whether the response was already sent.
	 * @param WP_HTTP_Response $result    Response.
	 */
	public function serve_file( bool $is_served, WP_HTTP_Response $result ): bool {
		$is_file = ! $is_served && $result instanceof WP_REST_Response && '/' . $this->namespace . '/' . $this->rest_base === $result->get_matched_route() && 200 === $result->get_status();

		if ( ! $is_file ) {
			return $is_served;
		}

		echo $result->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- A file download: Markdown or zip bytes, sent with their own content type as an attachment.

		return true;
	}
}
