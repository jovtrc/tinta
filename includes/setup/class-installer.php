<?php
/**
 * Per-site install and upgrades.
 *
 * @package Tinta
 */

namespace Tinta\Setup;

use Tinta\Databases\Values_Index;
use Tinta\Docs\Tree;
use Tinta\Roles\Roles;
use Tinta\Search\Search_Index;
use Tinta\Workspace\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Sets a site up when its stored version differs from the plugin's.
 *
 * Checking on every request covers activation, network activation, sites
 * created later on a network, and upgrades.
 */
final class Installer {

	public const VERSION_OPTION = 'tinta_version';

	/**
	 * Hooks the version check.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'maybe_install' ), 1 );
	}

	/**
	 * Installs when this site runs an older version, or none.
	 */
	public function maybe_install(): void {
		if ( TINTA_VERSION !== get_option( self::VERSION_OPTION ) ) {
			self::install();
		}
	}

	/**
	 * Adds roles and capabilities and the search and values tables, then
	 * records the version. A site's first install also picks whether
	 * workspace mode starts on; an update drops the whole-tree cache older
	 * versions kept.
	 */
	public static function install(): void {
		if ( false === get_option( self::VERSION_OPTION ) ) {
			Settings::install();
		}

		delete_transient( Tree::LEGACY_CACHE_KEY );
		Roles::install();
		Search_Index::install();
		Values_Index::install();
		update_option( self::VERSION_OPTION, TINTA_VERSION, true );
	}
}
