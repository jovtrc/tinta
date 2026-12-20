<?php
/**
 * Tests for counting public content.
 *
 * @package Tinta
 */

namespace Tinta\Tests\Workspace;

use Tinta\Docs\Post_Type;
use Tinta\Workspace\Public_Content;
use WP_UnitTestCase;

/**
 * Counts what logged-out visitors can see now.
 *
 * @covers \Tinta\Workspace\Public_Content
 */
final class Public_Content_Test extends WP_UnitTestCase {

	/**
	 * Starts as a new WordPress site, with its sample post and page.
	 */
	public function set_up(): void {
		parent::set_up();
		self::add_samples();
	}

	/**
	 * Adds the post and the page WordPress adds on install, as it adds them.
	 */
	public static function add_samples(): void {
		$samples = array(
			1 => 'post',
			2 => 'page',
		);

		foreach ( $samples as $id => $type ) {
			self::factory()->post->create(
				array(
					'import_id' => $id,
					'post_type' => $type,
					'post_date' => '2026-01-01 00:00:00',
				)
			);
		}
	}

	/**
	 * Published posts and pages count; drafts, private posts and Tinta's pages don't.
	 */
	public function test_counts_published_posts_and_pages(): void {
		self::factory()->post->create();
		self::factory()->post->create( array( 'post_type' => 'page' ) );
		self::factory()->post->create( array( 'post_status' => 'draft' ) );
		self::factory()->post->create( array( 'post_status' => 'private' ) );
		self::factory()->post->create(
			array(
				'post_type'   => Post_Type::NAME,
				'post_status' => 'private',
			)
		);

		$this->assertSame( 2, Public_Content::count() );
	}

	/**
	 * WordPress's sample post and page don't count until someone edits them.
	 */
	public function test_leaves_out_unedited_samples(): void {
		$this->assertSame( 0, Public_Content::count() );
	}

	/**
	 * An edited sample post is the site's own content.
	 */
	public function test_counts_edited_samples(): void {
		wp_update_post(
			array(
				'ID'           => 1,
				'post_content' => 'Our news.',
			)
		);

		$this->assertSame( 1, Public_Content::count() );
	}
}
