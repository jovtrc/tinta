<?php
/**
 * Tests for Page_Pulse.
 *
 * @package Tinta
 */

namespace Tinta\Tests\Docs;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Applies core's Heartbeat filter, as Heartbeat does.

use Tinta\Docs\Post_Type;
use Tinta\Roles\Roles;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Heartbeat tells editors when their open page last changed.
 *
 * @covers \Tinta\Docs\Page_Pulse
 */
final class Page_Pulse_Test extends WP_UnitTestCase {

	/**
	 * The date is written like the one the editor has, so they compare as text.
	 */
	public function test_sends_when_the_page_changed(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MEMBER ) ) );
		$page_id = $this->create_page();
		$request = new WP_REST_Request( 'GET', "/wp/v2/tinta-docs/{$page_id}" );

		$this->assertSame(
			array(
				'id'       => $page_id,
				'modified' => rest_do_request( $request )->get_data()['modified_gmt'],
			),
			$this->tick( array( 'tinta_page' => $page_id ) )['tinta_page']
		);
	}

	/**
	 * Nothing is sent to people who can't edit the page, or for other posts.
	 */
	public function test_sends_nothing_otherwise(): void {
		$page_id = $this->create_page();
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::VIEWER ) ) );
		$this->assertSame( array(), $this->tick( array( 'tinta_page' => $page_id ) ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( array(), $this->tick( array() ) );
		$this->assertSame( array(), $this->tick( array( 'tinta_page' => self::factory()->post->create() ) ) );
	}

	/**
	 * Creates a page.
	 */
	private function create_page(): int {
		return self::factory()->post->create(
			array(
				'post_type'   => Post_Type::NAME,
				'post_status' => 'private',
			)
		);
	}

	/**
	 * Runs a Heartbeat tick.
	 *
	 * @param array<string, mixed> $data Data the browser sends.
	 * @return array<string, mixed>
	 */
	private function tick( array $data ): array {
		return apply_filters( 'heartbeat_received', array(), $data, 'toplevel_page_tinta' );
	}
}
