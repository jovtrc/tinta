<?php
/**
 * Tests for Screen.
 *
 * @package Tinta
 */

namespace Tinta\Tests\Workspace;

use Tinta\Cache\Cache;
use Tinta\Docs\Tree;
use Tinta\Rest\User_Prefs_Field;
use Tinta\Workspace\Screen;
use WP_Block_Editor_Context;
use WP_Theme_JSON_Data;
use WP_UnitTestCase;

/**
 * Core's edit links for pages lead into the workspace.
 *
 * @covers \Tinta\Workspace\Screen
 */
final class Screen_Test extends WP_UnitTestCase {

	/**
	 * Signs in an administrator, who can edit everything.
	 */
	public function set_up(): void {
		parent::set_up();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Resets theme.json data, which a test may have left without styles.
	 */
	public function tear_down(): void {
		wp_clean_theme_json_cache();

		parent::tear_down();
	}

	/**
	 * The editor leaves out the theme's styles, like a dark background, and keeps its palette.
	 */
	public function test_editor_leaves_out_the_theme_styles(): void {
		add_filter(
			'wp_theme_json_data_theme',
			static fn( WP_Theme_JSON_Data $data ): WP_Theme_JSON_Data => $data->update_with(
				array(
					'version'  => 3,
					'settings' => array(
						'color' => array(
							'palette' => array(
								array(
									'slug'  => 'forest',
									'name'  => 'Forest',
									'color' => '#173f2e',
								),
							),
						),
					),
					'styles'   => array( 'color' => array( 'background' => '#173f2e' ) ),
				)
			)
		);
		wp_clean_theme_json_cache();
		$this->assertStringContainsString( 'background-color: #173f2e', $this->editor_css() );

		Screen::leave_out_theme_styles();
		$css = $this->editor_css();

		$this->assertStringNotContainsString( 'background-color: #173f2e', $css );
		$this->assertStringContainsString( '--wp--preset--color--forest: #173f2e', $css );
	}

	/**
	 * Core's block styles (quote, code, table borders) take the theme's place.
	 */
	public function test_editor_gets_core_block_styles(): void {
		Screen::leave_out_theme_styles();

		$settings = get_block_editor_settings( array(), new WP_Block_Editor_Context( array( 'name' => 'tinta/workspace' ) ) );

		$this->assertStringContainsString( 'block-library/theme', $settings['__unstableResolvedAssets']['styles'] );
	}

	/**
	 * CSS the workspace's editor gets.
	 */
	private function editor_css(): string {
		$settings = get_block_editor_settings( array(), new WP_Block_Editor_Context( array( 'name' => 'tinta/workspace' ) ) );

		return implode( "\n", array_column( $settings['styles'], 'css' ) );
	}

	/**
	 * The screen loads in fullscreen mode for people who turned it on.
	 */
	public function test_body_class_follows_fullscreen_mode(): void {
		$screen = new Screen( new Tree( new Cache() ) );
		$this->assertStringNotContainsString( 'tinta-fullscreen', $screen->body_class( '' ) );

		update_user_option( get_current_user_id(), User_Prefs_Field::NAME, array( 'fullscreen' => true ) );

		$this->assertSame( ' tinta-workspace-screen tinta-fullscreen', $screen->body_class( '' ) );
	}

	/**
	 * A page's edit link opens it in the workspace.
	 */
	public function test_page_edit_links_open_the_workspace(): void {
		$page_id = self::factory()->post->create(
			array(
				'post_type'   => 'tinta_doc',
				'post_status' => 'private',
			)
		);

		$this->assertSame( admin_url( 'admin.php?page=tinta&doc=' . $page_id ), get_edit_post_link( $page_id, 'raw' ) );
		$this->assertSame( admin_url( 'admin.php?page=tinta&#038;doc=' . $page_id ), get_edit_post_link( $page_id ) );
	}

	/**
	 * Core's page list, new-page and edit screens lead to the workspace; take-over and other posts don't.
	 */
	public function test_core_page_screens_redirect_to_the_workspace(): void {
		$page_id = self::factory()->post->create(
			array(
				'post_type'   => 'tinta_doc',
				'post_status' => 'private',
			)
		);
		$post_id = self::factory()->post->create();

		$this->assertSame( Screen::url(), Screen::core_screen_redirect( 'edit.php', array( 'post_type' => 'tinta_doc' ) ) );
		$this->assertSame( Screen::url(), Screen::core_screen_redirect( 'post-new.php', array( 'post_type' => 'tinta_doc' ) ) );
		$this->assertSame(
			Screen::url( $page_id ),
			Screen::core_screen_redirect(
				'post.php',
				array(
					'post'   => (string) $page_id,
					'action' => 'edit',
				)
			)
		);

		$take_over = array(
			'post'          => (string) $page_id,
			'action'        => 'edit',
			'get-post-lock' => '1',
		);
		$this->assertNull( Screen::core_screen_redirect( 'post.php', $take_over ) );
		$this->assertNull(
			Screen::core_screen_redirect(
				'post.php',
				array(
					'post'   => (string) $post_id,
					'action' => 'edit',
				)
			)
		);
		$this->assertNull( Screen::core_screen_redirect( 'edit.php', array() ) );
	}

	/**
	 * Page previews open the workspace.
	 */
	public function test_page_previews_open_the_workspace(): void {
		$page_id = self::factory()->post->create(
			array(
				'post_type'   => 'tinta_doc',
				'post_status' => 'private',
			)
		);

		$this->assertSame( Screen::url( $page_id ), get_preview_post_link( $page_id ) );
	}

	/**
	 * Other posts keep core's edit link.
	 */
	public function test_other_edit_links_are_unchanged(): void {
		$post_id = self::factory()->post->create();

		$this->assertSame( admin_url( 'post.php?post=' . $post_id . '&action=edit' ), get_edit_post_link( $post_id, 'raw' ) );
	}
}
