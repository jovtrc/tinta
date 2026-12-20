<?php
/**
 * Tests for the per-site install.
 *
 * @package Tinta
 */

namespace Tinta\Tests\Setup;

use Tinta\Docs\Tree;
use Tinta\Setup\Installer;
use Tinta\Tests\Workspace\Public_Content_Test;
use Tinta\Workspace\Settings;
use WP_UnitTestCase;

/**
 * A site's first install keeps what it already publishes public.
 *
 * @covers \Tinta\Setup\Installer
 * @covers \Tinta\Workspace\Settings::install
 */
final class Installer_Test extends WP_UnitTestCase {

	/**
	 * Starts as a new WordPress site that never ran Tinta.
	 */
	public function set_up(): void {
		parent::set_up();
		delete_option( Settings::OPTION );
		delete_option( Installer::VERSION_OPTION );
		Public_Content_Test::add_samples();
	}

	/**
	 * Restores roles from the rolled-back database.
	 */
	public function tear_down(): void {
		parent::tear_down();
		wp_cache_flush();
		wp_roles()->for_site();
	}

	/**
	 * A site with only WordPress's samples starts in workspace mode.
	 */
	public function test_new_site_starts_in_workspace_mode(): void {
		Installer::install();

		$this->assertTrue( Settings::is_workspace_mode() );
		$this->assertNull( get_option( Settings::OPTION, null ) );
	}

	/**
	 * A site that publishes posts starts with workspace mode off.
	 */
	public function test_site_with_public_content_starts_with_workspace_mode_off(): void {
		self::factory()->post->create();

		Installer::install();

		$this->assertFalse( Settings::is_workspace_mode() );
		$this->assertFalse( Settings::get()['setup_done'] );
	}

	/**
	 * Settings saved before, from an earlier install, stay.
	 */
	public function test_keeps_saved_settings(): void {
		self::factory()->post->create();
		update_option(
			Settings::OPTION,
			array(
				'workspace_mode' => true,
				'setup_done'     => true,
			)
		);

		Installer::install();

		$this->assertTrue( Settings::is_workspace_mode() );
	}

	/**
	 * Upgrades leave workspace mode as it was.
	 */
	public function test_upgrade_keeps_workspace_mode(): void {
		self::factory()->post->create();
		update_option( Installer::VERSION_OPTION, '0.3.0' );

		Installer::install();

		$this->assertTrue( Settings::is_workspace_mode() );
		$this->assertSame( TINTA_VERSION, get_option( Installer::VERSION_OPTION ) );
	}

	/**
	 * Updating drops the whole-tree cache older versions kept.
	 */
	public function test_upgrade_drops_the_old_tree_cache(): void {
		update_option( Installer::VERSION_OPTION, '0.3.1' );
		set_transient( Tree::LEGACY_CACHE_KEY, array( 'pages' => array() ) );

		Installer::install();

		$this->assertFalse( get_transient( Tree::LEGACY_CACHE_KEY ) );
	}
}
