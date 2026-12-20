<?php
/**
 * Cleanup when the plugin is deleted.
 *
 * @package Tinta
 */

namespace Tinta\Setup;

use Tinta\Databases\Values_Index;
use Tinta\Docs\Tree;
use Tinta\Rest\User_Prefs_Field;
use Tinta\Roles\Roles;
use Tinta\Search\Search_Index;
use Tinta\Workspace\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Removes Tinta's roles, capabilities, settings, search and values tables and
 * people's preferences from every site.
 *
 * Pages stay: they are the team's content, not plugin settings. People who
 * were Members or Viewers keep that role name, with no capabilities, until
 * Tinta comes back.
 */
final class Uninstaller {

	/**
	 * Cleans up the current site, or every site on a network.
	 */
	public static function uninstall(): void {
		if ( ! is_multisite() ) {
			self::uninstall_site();
			return;
		}

		$site_ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);

		foreach ( $site_ids as $site_id ) {
			switch_to_blog( $site_id ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.switch_to_blog_switch_to_blog -- Only roles, options and Tinta's table change; no other site's hooks are needed.
			self::uninstall_site();
			restore_current_blog();
		}
	}

	/**
	 * Cleans up the current site.
	 */
	private static function uninstall_site(): void {
		global $wpdb;

		if ( in_array( get_option( 'default_role' ), array( Roles::MEMBER, Roles::VIEWER ), true ) ) {
			update_option( 'default_role', 'subscriber' );
		}

		Roles::uninstall();
		delete_transient( Tree::LEGACY_CACHE_KEY );
		Search_Index::uninstall();
		Values_Index::uninstall();
		delete_option( Tree::GENERATION_OPTION );
		delete_option( Settings::OPTION );
		delete_option( Installer::VERSION_OPTION );
		delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . User_Prefs_Field::NAME, '', true );
	}
}
