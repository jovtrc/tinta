<?php
/**
 * Tests for User_Prefs_Field.
 *
 * @package Tinta
 */

namespace Tinta\Tests\Rest;

use Tinta\Roles\Roles;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Users keep their own workspace preferences, per site.
 *
 * @covers \Tinta\Rest\User_Prefs_Field
 */
final class User_Prefs_Field_Test extends WP_UnitTestCase {

	/**
	 * Signed-in viewer.
	 *
	 * @var int
	 */
	private int $user_id;

	/**
	 * Signs in a viewer: preferences need no editing rights.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->user_id = self::factory()->user->create( array( 'role' => Roles::VIEWER ) );
		wp_set_current_user( $this->user_id );
	}

	/**
	 * Lists sent are saved, the others kept; values are cleaned.
	 */
	public function test_saves_the_lists_sent(): void {
		list( $a, $b, $c, $d ) = array( $this->page(), $this->page(), $this->page(), $this->page() );
		$this->update( array( 'pinned' => array( $a, $b ) ) );
		$this->update( array( 'recent' => array( $c, $c, $d, 0 ) ) );

		$prefs = $this->request( 'GET', '/wp/v2/users/me' )->get_data()['tinta_prefs'];

		$this->assertSame( array( $a, $b ), $prefs['pinned'] );
		$this->assertSame( array( $c, $d ), $prefs['recent'] );
		$this->assertSame( array(), $prefs['emojis'] );
	}

	/**
	 * Saving drops pages that are gone or in the trash.
	 */
	public function test_saving_drops_gone_pages(): void {
		$kept    = $this->page();
		$trashed = $this->page();
		wp_trash_post( $trashed );

		$this->update(
			array(
				'pinned'   => array( 999999, $kept ),
				'expanded' => array( $trashed, $kept ),
			)
		);

		$prefs = \Tinta\Rest\User_Prefs_Field::read( $this->user_id );
		$this->assertSame( array( $kept ), $prefs['pinned'] );
		$this->assertSame( array( $kept ), $prefs['expanded'] );
	}

	/**
	 * Fullscreen mode is off until the person turns it on, and stays on with other changes.
	 */
	public function test_saves_fullscreen_mode(): void {
		$this->assertFalse( \Tinta\Rest\User_Prefs_Field::read( $this->user_id )['fullscreen'] );

		$page_id = $this->page();
		$this->update( array( 'fullscreen' => true ) );
		$this->update( array( 'pinned' => array( $page_id ) ) );

		$prefs = $this->request( 'GET', '/wp/v2/users/me' )->get_data()['tinta_prefs'];

		$this->assertTrue( $prefs['fullscreen'] );
		$this->assertSame( array( $page_id ), $prefs['pinned'] );
	}

	/**
	 * Keeps the view last open on each database, the latest hundred.
	 */
	public function test_saves_the_last_views(): void {
		$views = array_fill_keys( range( 1, 101 ), 'default' );
		$this->update( array( 'views' => $views ) );
		$this->update( array( 'views' => array( 5 => 'v1a2b' ) + $views ) );

		$saved = \Tinta\Rest\User_Prefs_Field::read( $this->user_id )['views'];
		$this->assertCount( 100, $saved );
		$this->assertArrayHasKey( 101, $saved );
		$this->assertSame( 'default', $saved[7] );
	}

	/**
	 * Nobody reads or changes someone else's preferences.
	 */
	public function test_other_users_preferences_stay_private(): void {
		$this->update( array( 'pinned' => array( $this->page() ) ) );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );

		$read = $this->request( 'GET', "/wp/v2/users/{$this->user_id}" )->get_data();
		$this->assertNull( $read['tinta_prefs'] ?? null );

		$write = $this->request( 'POST', "/wp/v2/users/{$this->user_id}", array( 'tinta_prefs' => array( 'pinned' => array( 1 ) ) ) );
		$this->assertSame( 403, $write->get_status() );
	}

	/**
	 * Each site of a network keeps its own preferences.
	 */
	public function test_each_site_keeps_its_own(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		$this->update( array( 'pinned' => array( $this->page() ) ) );
		switch_to_blog( self::factory()->blog->create() ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- Reads another site's option.

		$this->assertSame( array(), \Tinta\Rest\User_Prefs_Field::read( $this->user_id )['pinned'] );

		restore_current_blog();
	}

	/**
	 * Creates a private page.
	 */
	private function page(): int {
		return self::factory()->post->create(
			array(
				'post_type'   => 'tinta_doc',
				'post_status' => 'private',
			)
		);
	}

	/**
	 * Updates the current user's preferences.
	 *
	 * @param array<string, int[]|bool> $prefs Preferences to save.
	 */
	private function update( array $prefs ): void {
		$response = $this->request( 'POST', '/wp/v2/users/me', array( 'tinta_prefs' => $prefs ) );

		$this->assertSame( 200, $response->get_status() );
	}

	/**
	 * Dispatches a REST request in the edit context.
	 *
	 * @param string               $method HTTP method.
	 * @param string               $route  Route.
	 * @param array<string, mixed> $body   Body parameters.
	 */
	private function request( string $method, string $route, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		$request->set_query_params( array( 'context' => 'edit' ) );
		$request->set_body_params( $body );

		return rest_get_server()->dispatch( $request );
	}
}
