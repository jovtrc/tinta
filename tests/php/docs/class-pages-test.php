<?php
/**
 * Tests for Pages.
 *
 * @package Tinta
 */

namespace Tinta\Tests\Docs;

use Tinta\Cache\Cache;
use Tinta\Docs\Pages;
use Tinta\Docs\Post_Type;
use Tinta\Docs\Tree;
use Tinta\Roles\Roles;
use WP_Error;
use WP_UnitTestCase;

/**
 * Pages written on the server follow the workspace's rules.
 *
 * @covers \Tinta\Docs\Pages
 * @covers \Tinta\Docs\Revisions
 */
final class Pages_Test extends WP_UnitTestCase {

	private const CONTENT = "<!-- wp:paragraph -->\n<p>A \\ \"b\"</p>\n<!-- /wp:paragraph -->";

	/**
	 * Writes pages.
	 *
	 * @var Pages
	 */
	private Pages $pages;

	/**
	 * Signs in a member.
	 */
	public function set_up(): void {
		parent::set_up();

		$tree = new Tree( new Cache() );

		$this->pages = new Pages( $tree, new Post_Type( $tree ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MEMBER ) ) );
	}

	/**
	 * A new page is private, keeps its text and goes last.
	 */
	public function test_creates_last(): void {
		$parent_id = $this->pages->create( array( 'title' => 'Handbook' ) );
		$this->pages->create(
			array(
				'title'  => 'First',
				'parent' => $parent_id,
				'order'  => 4,
			)
		);

		$page = get_post(
			$this->pages->create(
				array(
					'title'   => 'C:\\temp',
					'icon'    => '🚀',
					'content' => self::CONTENT,
					'parent'  => $parent_id,
				)
			)
		);

		$this->assertSame( 'private', $page->post_status );
		$this->assertSame( 'C:\\temp', $page->post_title );
		$this->assertSame( self::CONTENT, $page->post_content );
		$this->assertSame( '🚀', get_post_meta( $page->ID, Post_Type::ICON_META, true ) );
		$this->assertSame( $parent_id, $page->post_parent );
		$this->assertSame( 5, $page->menu_order );
	}

	/**
	 * A page doesn't go under something that isn't a page.
	 */
	public function test_refuses_invalid_parents(): void {
		$result = $this->pages->create(
			array(
				'title'  => 'Lost',
				'parent' => self::factory()->post->create(),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'tinta_invalid_parent', $result->get_error_code() );
	}

	/**
	 * Only what's given changes, and the versions before and after are both kept,
	 * even right after another revision.
	 */
	public function test_updates_and_keeps_versions(): void {
		$page_id = $this->pages->create(
			array(
				'title'   => 'Plan',
				'content' => self::CONTENT,
			)
		);

		$this->assertTrue( $this->pages->update( $page_id, array( 'content' => 'Second' ) ) );
		$this->assertTrue(
			$this->pages->update(
				$page_id,
				array(
					'content' => 'Third',
					'icon'    => '🎯',
				)
			)
		);

		$page = get_post( $page_id );
		$this->assertSame( array( 'Plan', 'Third' ), array( $page->post_title, $page->post_content ) );
		$this->assertSame( '🎯', get_post_meta( $page_id, Post_Type::ICON_META, true ) );
		$this->assertSame( array( 'Third', 'Second', self::CONTENT ), array_values( wp_list_pluck( wp_get_post_revisions( $page_id ), 'post_content' ) ) );
	}

	/**
	 * A page someone else is editing stays as it is; the user's own lock doesn't count.
	 */
	public function test_respects_locks(): void {
		require_once ABSPATH . 'wp-admin/includes/post.php';

		$page_id = $this->pages->create( array( 'title' => 'Plan' ) );
		wp_set_post_lock( $page_id );
		$this->assertTrue( $this->pages->update( $page_id, array( 'title' => 'Mine' ) ) );

		wp_set_current_user(
			self::factory()->user->create(
				array(
					'role'         => Roles::MEMBER,
					'display_name' => 'Ana',
				)
			)
		);
		wp_set_post_lock( $page_id );
		update_post_meta( $page_id, '_edit_lock', time() . ':' . get_current_user_id() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MEMBER ) ) );

		$result = $this->pages->update( $page_id, array( 'title' => 'Theirs' ) );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'tinta_page_locked', $result->get_error_code() );
		$this->assertStringContainsString( 'Ana', $result->get_error_message() );
		$this->assertSame( 'Mine', get_post( $page_id )->post_title );
	}
}
