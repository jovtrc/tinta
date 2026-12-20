<?php
/**
 * Tests for Page_Search_Controller.
 *
 * @package Tinta
 */

namespace Tinta\Tests\Rest;

use Tinta\Roles\Roles;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * `GET tinta/v1/pages/search` finds pages by title, with their paths, and
 * leaves out where a page being moved can't go.
 *
 * @covers \Tinta\Rest\Page_Search_Controller
 */
final class Page_Search_Controller_Test extends WP_UnitTestCase {

	/**
	 * Signs in a viewer.
	 */
	public function set_up(): void {
		parent::set_up();

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::VIEWER ) ) );
	}

	/**
	 * Pages come with the titles of the pages they're inside, from the top.
	 */
	public function test_finds_pages_with_their_paths(): void {
		$handbook = $this->create_page( 'Handbook' );
		$people   = $this->create_page( 'People', $handbook );
		$holidays = $this->create_page( 'Holiday plans', $people );
		$this->create_page( 'Roadmap' );

		$this->assertSame(
			array(
				array(
					'id'     => $holidays,
					'parent' => $people,
					'title'  => 'Holiday plans',
					'icon'   => '',
					'path'   => array( 'Handbook', 'People' ),
				),
			),
			$this->search( array( 'search' => 'plan' ) )->get_data()
		);
	}

	/**
	 * Without text, the top level comes, as many as asked for.
	 */
	public function test_lists_the_top_level_without_text(): void {
		$handbook = $this->create_page( 'Handbook' );
		$this->create_page( 'People', $handbook );
		$this->create_page( 'Roadmap' );
		$archive = $this->create_page( 'Archive' );

		$found = $this->search( array( 'per_page' => 2 ) )->get_data();

		$this->assertSame( array( $archive, $handbook ), array_column( $found, 'id' ) );
	}

	/**
	 * A page being moved can't go inside itself or past the deepest level.
	 */
	public function test_leaves_out_where_a_page_cant_move(): void {
		$parent_id = 0;
		$levels    = array();
		for ( $level = 1; $level <= 4; $level++ ) {
			$parent_id = $this->create_page( "Level {$level}", $parent_id );
			$levels[]  = $parent_id;
		}
		$branch = $this->create_page( 'Level branch' );
		$this->create_page( 'Level leaf', $branch );

		$found = $this->search(
			array(
				'search' => 'level',
				'moving' => $branch,
			)
		)->get_data();

		$this->assertSame( array_slice( $levels, 0, 3 ), array_column( $found, 'id' ) );
	}

	/**
	 * Pages left inside a page in the trash aren't found.
	 */
	public function test_leaves_out_pages_cut_off_from_the_tree(): void {
		$archive = $this->create_page( 'Archive' );
		$this->create_page( 'Old plan', $archive );
		wp_update_post(
			array(
				'ID'          => $archive,
				'post_status' => 'trash',
			)
		);

		$this->assertSame( array(), $this->search( array( 'search' => 'plan' ) )->get_data() );
	}

	/**
	 * People outside the workspace are refused.
	 */
	public function test_others_are_refused(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 403, $this->search( array() )->get_status() );
	}

	/**
	 * Sends a search request.
	 *
	 * @param array<string, mixed> $params Query parameters.
	 */
	private function search( array $params ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/tinta/v1/pages/search' );
		$request->set_query_params( $params );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Creates a private page.
	 *
	 * @param string $title     Title.
	 * @param int    $parent_id Parent page ID.
	 */
	private function create_page( string $title, int $parent_id = 0 ): int {
		return self::factory()->post->create(
			array(
				'post_type'   => 'tinta_doc',
				'post_status' => 'private',
				'post_title'  => $title,
				'post_parent' => $parent_id,
			)
		);
	}
}
