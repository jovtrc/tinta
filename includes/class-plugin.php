<?php
/**
 * Plugin bootstrap.
 *
 * @package Tinta
 */

namespace Tinta;

defined( 'ABSPATH' ) || exit;

/**
 * Wires every module to WordPress.
 */
final class Plugin {

	/**
	 * Registers the hooks of every module.
	 */
	public static function boot(): void {
		$tree      = new Docs\Tree();
		$post_type = new Docs\Post_Type( $tree );
		$pages     = new Docs\Pages( $tree, $post_type );
		$mover     = new Docs\Mover( $tree );
		$converter = new Markdown\Converter();
		$page_data = new Abilities\Page_Data( $tree, $converter );
		$index     = new Search\Search_Index();
		$finder    = new Docs\Finder( $tree, $index );

		( new Setup\Installer() )->register();
		( new Setup\Setup_Redirect() )->register();
		( new Roles\Roles() )->register();
		$post_type->register();
		( new Docs\Private_Status() )->register();
		( new Docs\Revisions() )->register();
		( new Docs\Subtree_Trash( $tree ) )->register();
		( new Docs\Last_Editor() )->register();
		( new Docs\Notes_Access() )->register();
		( new Docs\Read_Access() )->register();
		( new Docs\Other_Roles() )->register();
		$tree->register();
		$index->register();
		( new Databases\Schema() )->register();
		( new Databases\Values() )->register();
		( new Databases\Values_Index() )->register();
		( new Databases\Row_Order() )->register();
		( new Databases\Row_Filter() )->register();
		( new Databases\Views() )->register();
		( new Cache\Tree_Pulse( $tree ) )->register();
		( new Docs\Page_Pulse() )->register();
		( new Rest\Tree_Controller( $tree ) )->register();
		( new Rest\Page_Search_Controller( $tree ) )->register();
		( new Rest\Lock_Controller() )->register();
		( new Rest\Restore_Controller() )->register();
		( new Rest\Move_Controller( $mover ) )->register();
		( new Rest\Export_Controller( new Transfer\Exporter( $tree, $converter ) ) )->register();
		( new Rest\Import_Controller( new Transfer\Importer( $pages, $converter ) ) )->register();
		( new Rest\User_Prefs_Field() )->register();
		( new Rest\Profile_Fields() )->register();
		( new Rest\People_Controller() )->register();
		( new Workspace\Screen( $tree ) )->register();
		( new Workspace\Settings() )->register();
		( new Workspace\Mode() )->register();
		( new Workspace\Private_Site() )->register();
		( new Workspace\Color_Scheme() )->register();
		( new Blocks\Registry() )->register();
		( new Blocks\Allowlist() )->register();
		( new Abilities\Registry(
			new Abilities\Read_Abilities( $tree, $finder, $converter, $page_data ),
			new Abilities\Write_Abilities( $post_type, $pages, $mover, $converter, $page_data )
		) )->register();
	}
}
