<?php
/**
 * Tests for Tree_Controller.
 *
 * @package Tinta
 */

namespace Tinta\Tests\Rest;

use Tinta\Databases\Schema;
use Tinta\Rest\User_Prefs_Field;
use Tinta\Roles\Roles;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * `GET tinta/v1/tree` serves levels of the tree and the pages the sidebar
 * shows first, to workspace users only.
 *
 * @covers \Tinta\Rest\Tree_Controller
 */
final class Tree_Controller_Test extends WP_UnitTestCase {

	/**
	 * Top-level page.
	 *
	 * @var int
	 */
	private int $handbook;

	/**
	 * Creates a page.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->handbook = $this->create_page( 'Handbook' );
	}

	/**
	 * Workspace roles get the tree.
	 *
	 * @dataProvider workspace_roles
	 *
	 * @param string $role Role name.
	 */
	public function test_workspace_roles_get_the_tree( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );

		$response = $this->get( array( 'parents' => array( 0 ) ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Handbook', $response->get_data()['pages'][0]['title'] );
		$this->assertIsInt( $response->get_data()['generation'] );
	}

	/**
	 * A level lists its pages in order, a part at a time, with how many there are.
	 */
	public function test_lists_levels(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::VIEWER ) ) );
		$people   = $this->create_page( 'People', $this->handbook, 1 );
		$holidays = $this->create_page( 'Holidays', $people );
		$guides   = $this->create_page( 'Guides', $this->handbook, 0 );

		$data = $this->get(
			array(
				'parents' => array( $this->handbook ),
				'offset'  => 1,
			)
		)->get_data();

		$this->assertSame(
			array(
				array(
					'parent' => $this->handbook,
					'pages'  => array( $people ),
					'total'  => 2,
				),
			),
			$data['levels']
		);
		$this->assertSame( array( $people, $this->handbook ), array_column( $data['pages'], 'id' ) );
		$this->assertSame( 1, $data['pages'][0]['subpages'] );
		$this->assertNotContains( $holidays, array_column( $data['pages'], 'id' ) );
		$this->assertNotContains( $guides, array_column( $data['pages'], 'id' ) );
	}

	/**
	 * Opening the workspace lists the top level, the branches the user expanded
	 * or that lead to the opened page, and the pages they pinned or opened;
	 * levels asked for besides come after them, once each.
	 */
	public function test_opens_what_the_sidebar_shows_first(): void {
		$user_id = self::factory()->user->create( array( 'role' => Roles::MEMBER ) );
		wp_set_current_user( $user_id );
		$people   = $this->create_page( 'People', $this->handbook );
		$holidays = $this->create_page( 'Holidays', $people );
		$roadmap  = $this->create_page( 'Roadmap' );
		$q1       = $this->create_page( 'Q1', $roadmap );
		$archive  = $this->create_page( 'Archive' );
		$old      = $this->create_page( 'Old', $archive );
		$pinned   = $this->create_page( 'Pinned', $old );
		update_user_option(
			$user_id,
			User_Prefs_Field::NAME,
			array(
				'expanded' => array( $roadmap ),
				'pinned'   => array( $pinned ),
			)
		);

		$data = $this->get(
			array(
				'open'    => true,
				'pages'   => array( $holidays ),
				'parents' => array( $archive, $roadmap ),
			)
		)->get_data();

		$this->assertSame( array( 0, $this->handbook, $roadmap, $people, $archive ), array_column( $data['levels'], 'parent' ) );
		$this->assertSame( array( $old ), $data['levels'][4]['pages'] );
		$this->assertSame( array( $archive, $this->handbook, $roadmap ), $data['levels'][0]['pages'] );
		$this->assertSame( array( $q1 ), $data['levels'][2]['pages'] );
		$this->assertEqualsCanonicalizing(
			array( $this->handbook, $roadmap, $archive, $people, $q1, $holidays, $pinned, $old ),
			array_column( $data['pages'], 'id' )
		);
	}

	/**
	 * A database's rows stay out of what the sidebar shows first, even when
	 * the database was expanded before it became one.
	 */
	public function test_leaves_database_rows_closed(): void {
		$user_id = self::factory()->user->create( array( 'role' => Roles::MEMBER ) );
		wp_set_current_user( $user_id );
		$tasks = $this->create_page( 'Tasks' );
		$this->create_page( 'Fix the login', $tasks );
		update_user_option( $user_id, User_Prefs_Field::NAME, array( 'expanded' => array( $tasks ) ) );
		Schema::save( $tasks, array() );

		$data = $this->get( array( 'open' => true ) )->get_data();

		$this->assertSame( array( 0 ), array_column( $data['levels'], 'parent' ) );
		$this->assertTrue( array_column( $data['pages'], 'database', 'id' )[ $tasks ] );
	}

	/**
	 * A page's subtree comes as how deep it goes and how many pages it holds.
	 */
	public function test_measures_a_subtree(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::VIEWER ) ) );
		$people = $this->create_page( 'People', $this->handbook );
		$this->create_page( 'Holidays', $people );
		$this->create_page( 'Guides', $this->handbook );

		$data = rest_get_server()->dispatch( new WP_REST_Request( 'GET', "/tinta/v1/tree/{$this->handbook}" ) )->get_data();

		$this->assertSame(
			array(
				'id'     => $this->handbook,
				'height' => 3,
				'inside' => 3,
			),
			$data
		);
		$this->assertSame( 404, rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/tinta/v1/tree/999999' ) )->get_status() );
	}

	/**
	 * Everyone gets the pages administrators pinned for everyone, in order.
	 */
	public function test_lists_pages_pinned_for_everyone(): void {
		update_option( 'tinta_settings', array( 'pinned' => array( 12, 7 ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::VIEWER ) ) );

		$response = $this->get( array() );

		$this->assertSame( array( 12, 7 ), $response->get_data()['pinned'] );
	}

	/**
	 * Roles that belong to the workspace.
	 *
	 * @return array<string, array{string}>
	 */
	public function workspace_roles(): array {
		return array(
			'administrator' => array( 'administrator' ),
			'member'        => array( Roles::MEMBER ),
			'viewer'        => array( Roles::VIEWER ),
		);
	}

	/**
	 * Visitors and other roles are refused.
	 *
	 * @dataProvider refused_users
	 *
	 * @param string $role   Role name, or empty for a visitor.
	 * @param int    $status Expected status.
	 */
	public function test_others_are_refused( string $role, int $status ): void {
		wp_set_current_user( $role ? self::factory()->user->create( array( 'role' => $role ) ) : 0 );

		$this->assertSame( $status, $this->get( array() )->get_status() );
		$this->assertSame( $status, rest_get_server()->dispatch( new WP_REST_Request( 'GET', "/tinta/v1/tree/{$this->handbook}" ) )->get_status() );
	}

	/**
	 * Users without workspace access, and the status they get.
	 *
	 * @return array<string, array{string, int}>
	 */
	public function refused_users(): array {
		return array(
			'visitor'    => array( '', 401 ),
			'editor'     => array( 'editor', 403 ),
			'subscriber' => array( 'subscriber', 403 ),
		);
	}

	/**
	 * Sends a tree request.
	 *
	 * @param array<string, mixed> $params Query parameters.
	 */
	private function get( array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/tinta/v1/tree' );
		$request->set_query_params( $params );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Creates a private page.
	 *
	 * @param string $title     Title.
	 * @param int    $parent_id Parent page ID.
	 * @param int    $order     Position number.
	 */
	private function create_page( string $title, int $parent_id = 0, int $order = 0 ): int {
		return self::factory()->post->create(
			array(
				'post_type'   => 'tinta_doc',
				'post_status' => 'private',
				'post_title'  => $title,
				'post_parent' => $parent_id,
				'menu_order'  => $order,
			)
		);
	}
}
