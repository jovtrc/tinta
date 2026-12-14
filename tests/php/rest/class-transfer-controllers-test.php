<?php
/**
 * Tests for Export_Controller and Import_Controller.
 *
 * @package Tinta
 */

namespace Tinta\Tests\Rest;

use Tinta\Docs\Post_Type;
use Tinta\Roles\Roles;
use Tinta\Transfer\Archive;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Who can export and import, and what goes over the wire.
 *
 * @covers \Tinta\Rest\Export_Controller
 * @covers \Tinta\Rest\Import_Controller
 */
final class Transfer_Controllers_Test extends WP_UnitTestCase {

	/**
	 * Temporary files to delete.
	 *
	 * @var string[]
	 */
	private array $temporary = array();

	/**
	 * Deletes the temporary files.
	 */
	public function tear_down(): void {
		array_map( 'wp_delete_file', $this->temporary );
		parent::tear_down();
	}

	/**
	 * A page alone is a Markdown file; with subpages, a zip. Viewers can export.
	 */
	public function test_exports(): void {
		$page_id = $this->create_page( 'Olá' );
		$this->sign_in( Roles::VIEWER );

		$file = $this->export( $page_id );
		$this->assertSame( "# Olá\n", $file->get_data() );
		$this->assertSame( 'text/markdown; charset=UTF-8', $file->get_headers()['Content-Type'] );
		$this->assertSame( "attachment; filename*=UTF-8''Ol%C3%A1.md", $file->get_headers()['Content-Disposition'] );

		$this->create_page( 'Sub', $page_id );
		$zip = $this->export( $page_id );
		$this->assertSame( 'application/zip', $zip->get_headers()['Content-Type'] );
		$this->assertSame( array( 'Olá.md', 'Olá/Sub.md' ), array_keys( Archive::unpack( $this->temporary_file( $zip->get_data() ) ) ) );
	}

	/**
	 * The file is sent as it is, not as JSON.
	 */
	public function test_serves_the_file(): void {
		$page_id = $this->create_page( 'Plan' );
		$this->sign_in( Roles::VIEWER );
		$request  = new WP_REST_Request( 'GET', "/tinta/v1/docs/{$page_id}/export" );
		$response = rest_do_request( $request );

		ob_start();
		$is_served = apply_filters( 'rest_pre_serve_request', false, $response, $request, rest_get_server() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.

		$this->assertSame( "# Plan\n", ob_get_clean() );
		$this->assertTrue( $is_served );
	}

	/**
	 * People without a Tinta role can't export; only those who write pages import.
	 */
	public function test_checks_roles(): void {
		$page_id = $this->create_page( 'Plan' );

		foreach ( array( '', 'subscriber', 'editor' ) as $role ) {
			$this->sign_in( $role );
			$this->assertContains( $this->export( $page_id )->get_status(), array( 401, 403 ) );
			$this->assertContains( $this->import( array( 'a.md' => 'A' ) )->get_status(), array( 401, 403 ) );
		}

		$this->sign_in( Roles::VIEWER );
		$this->assertSame( 403, $this->import( array( 'a.md' => 'A' ) )->get_status() );
		$this->assertSame( 404, $this->export( self::factory()->post->create() )->get_status() );
	}

	/**
	 * Markdown files and zips import together, under the page asked for.
	 */
	public function test_imports(): void {
		$this->sign_in( Roles::MEMBER );
		$parent_id = $this->create_page( 'Parent' );

		$response = $this->import(
			array(
				'One.md'    => 'Text',
				'more.zip'  => Archive::pack( array( 'Two/Three.md' => 'Text' ) ),
				'photo.png' => 'x',
			),
			$parent_id
		);

		$this->assertSame( 201, $response->get_status() );
		$ids = $response->get_data()['ids'];
		$this->assertSame( array( 'One', 'Two', 'Three' ), array_map( 'get_the_title', $ids ) );
		$this->assertSame( array( $parent_id, $parent_id, $ids[1] ), array_map( 'wp_get_post_parent_id', $ids ) );
	}

	/**
	 * Refusals say why.
	 */
	public function test_refuses_bad_files(): void {
		$this->sign_in( Roles::MEMBER );

		$this->assertSame( 'tinta_nothing_to_import', $this->import( array( 'a.png' => 'x' ) )->get_data()['code'] );
		$this->assertSame( 'tinta_invalid_zip', $this->import( array( 'a.zip' => 'not a zip' ) )->get_data()['code'] );
		$this->assertSame( 'tinta_upload_failed', $this->import( array( 'a.md' => 'x' ), 0, UPLOAD_ERR_INI_SIZE )->get_data()['code'] );
		$this->assertSame( 'tinta_invalid_parent', $this->import( array( 'a.md' => 'x' ), self::factory()->post->create() )->get_data()['code'] );
	}

	/**
	 * Signs in someone with a role; nobody for an empty one.
	 *
	 * @param string $role Role.
	 */
	private function sign_in( string $role ): void {
		wp_set_current_user( $role ? self::factory()->user->create( array( 'role' => $role ) ) : 0 );
	}

	/**
	 * Creates a page.
	 *
	 * @param string $title     Title.
	 * @param int    $parent_id Parent page.
	 */
	private function create_page( string $title, int $parent_id = 0 ): int {
		return self::factory()->post->create(
			array(
				'post_type'    => Post_Type::NAME,
				'post_status'  => 'private',
				'post_title'   => $title,
				'post_content' => '',
				'post_parent'  => $parent_id,
			)
		);
	}

	/**
	 * Exports a page.
	 *
	 * @param int $page_id Page ID.
	 */
	private function export( int $page_id ): WP_REST_Response {
		return rest_do_request( new WP_REST_Request( 'GET', "/tinta/v1/docs/{$page_id}/export" ) );
	}

	/**
	 * Imports files.
	 *
	 * @param array<string, string> $files     Contents by name.
	 * @param int                   $parent_id Parent page.
	 * @param int                   $error     Upload error.
	 */
	private function import( array $files, int $parent_id = 0, int $error = UPLOAD_ERR_OK ): WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/tinta/v1/import' );
		$request->set_body_params( array( 'parent' => $parent_id ) );
		$request->set_file_params(
			array(
				'files' => array(
					'name'     => array_keys( $files ),
					'tmp_name' => array_map( array( $this, 'temporary_file' ), array_values( $files ) ),
					'error'    => array_fill( 0, count( $files ), $error ),
				),
			)
		);

		return rest_do_request( $request );
	}

	/**
	 * Writes a temporary file.
	 *
	 * @param string $content Content.
	 */
	private function temporary_file( string $content ): string {
		$path = wp_tempnam( 'tinta-test' );
		file_put_contents( $path, $content ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A temporary file.
		$this->temporary[] = $path;

		return $path;
	}
}
