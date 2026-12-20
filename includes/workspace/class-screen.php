<?php
/**
 * The workspace admin screen.
 *
 * @package Tinta
 */

namespace Tinta\Workspace;

use Tinta\Docs\Post_Type;
use Tinta\Docs\Tree;
use Tinta\Rest\User_Prefs_Field;
use WP_Block_Editor_Context;
use WP_Post;
use WP_Theme_JSON_Data;

defined( 'ABSPATH' ) || exit;

/**
 * One admin screen with the page tree and the block editor (`admin.php?page=tinta&doc=ID`).
 * Opening another page swaps the editor in place, without a reload.
 */
final class Screen {

	public const SLUG = 'tinta';

	private const HANDLE = 'tinta-workspace';

	/**
	 * Tinta's mark, a nib drawn as a T. WordPress paints menu icons in each admin color scheme.
	 */
	private const MENU_ICON = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="47 47 162 162"><path fill="black" fill-rule="evenodd" d="M66 51H190A14 14 0 0 1 204 65V77A14 14 0 0 1 190 91H166Q156 91 156 101C156 141 142 177 128 205C114 177 100 141 100 101Q100 91 90 91H66A14 14 0 0 1 52 77V65A14 14 0 0 1 66 51ZM150 121A22 22 0 1 0 106 121A22 22 0 1 0 150 121Z"/></svg>';

	/**
	 * Sets the tree used to pick the first page.
	 *
	 * @param Tree $tree Page tree.
	 */
	public function __construct( private Tree $tree ) {}

	/**
	 * Hooks the menu item, edit and preview links, and redirects from core's page screens.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu_page' ) );
		add_filter( 'get_edit_post_link', array( $this, 'edit_link' ), 10, 3 );
		add_filter( 'preview_post_link', array( $this, 'preview_link' ), 10, 2 );

		foreach ( array( 'edit.php', 'post.php', 'post-new.php' ) as $core_screen ) {
			add_action( "load-{$core_screen}", array( $this, 'leave_core_screen' ) );
		}
	}

	/**
	 * URL of the workspace, opened on a page.
	 *
	 * @param int $page_id Page ID, or 0 for the first page.
	 */
	public static function url( int $page_id = 0 ): string {
		$url = admin_url( 'admin.php?page=' . self::SLUG );

		return $page_id ? add_query_arg( 'doc', $page_id, $url ) : $url;
	}

	/**
	 * Adds the "Workspace" menu item.
	 */
	public function add_menu_page(): void {
		$hook = add_menu_page(
			__( 'Workspace', 'tinta' ),
			__( 'Workspace', 'tinta' ),
			'tinta_access',
			self::SLUG,
			array( $this, 'render' ),
			'data:image/svg+xml;base64,' . base64_encode( self::MENU_ICON ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- WordPress expects SVG menu icons as base64 data URIs.
		);

		add_action( "load-{$hook}", array( $this, 'load' ) );
	}

	/**
	 * Marks the screen as a block editor, like core's post editor.
	 */
	public function load(): void {
		get_current_screen()?->is_block_editor( true );
		wp_set_up_cross_origin_isolation();
		self::leave_out_theme_styles();

		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );
	}

	/**
	 * Leaves the theme's styles out of the editor: they're the site's look (a
	 * dark theme would make every page dark), not the workspace's. The theme's
	 * palette, font sizes and layout widths stay, for blocks that use them, and
	 * core's own block styles (quote, code, table borders) take the theme's place.
	 */
	public static function leave_out_theme_styles(): void {
		add_filter( 'wp_theme_json_data_theme', static fn( WP_Theme_JSON_Data $data ): WP_Theme_JSON_Data => self::without_styles( $data, 'theme' ) );
		add_filter( 'wp_theme_json_data_user', static fn( WP_Theme_JSON_Data $data ): WP_Theme_JSON_Data => self::without_styles( $data, 'custom' ) );
		add_filter( 'wp_get_custom_css', '__return_empty_string' );
		add_action( 'enqueue_block_assets', static fn() => wp_enqueue_style( 'wp-block-library-theme' ) );
		remove_editor_styles();
		wp_clean_theme_json_cache();
	}

	/**
	 * Theme.json data with its settings and without its styles.
	 *
	 * @param WP_Theme_JSON_Data $data   Theme.json data.
	 * @param string             $origin Where it comes from: `theme` or `custom`.
	 */
	private static function without_styles( WP_Theme_JSON_Data $data, string $origin ): WP_Theme_JSON_Data {
		$json = $data->get_data();
		unset( $json['styles'] );

		return new WP_Theme_JSON_Data( $json, $origin );
	}

	/**
	 * Loads the editor, its settings and the workspace app.
	 */
	public function enqueue(): void {
		$page    = $this->opened_page();
		$context = new WP_Block_Editor_Context(
			array(
				'name' => 'tinta/workspace',
				'post' => $page,
			)
		);

		block_editor_rest_api_preload( $this->preload_paths( $page ), $context );

		wp_enqueue_script( 'heartbeat' );
		wp_enqueue_media();
		wp_add_inline_script(
			'wp-blocks',
			sprintf( 'wp.blocks.setCategories( %s );', wp_json_encode( get_block_categories( $context ) ) ),
			'after'
		);

		do_action( 'enqueue_block_editor_assets' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook, fired like core's editor does.

		$asset = require plugin_dir_path( TINTA_FILE ) . 'build/workspace.asset.php';

		wp_enqueue_script( self::HANDLE, plugins_url( 'build/workspace.js', TINTA_FILE ), array_merge( $asset['dependencies'], array( 'password-strength-meter' ) ), $asset['version'], true );
		wp_enqueue_style( self::HANDLE, plugins_url( 'build/workspace.css', TINTA_FILE ), array( 'wp-components', 'wp-block-editor', 'wp-editor', 'wp-format-library', 'wp-commands', 'wp-block-library', 'tinta-page-link-style', 'tinta-callout-style' ), $asset['version'] );
		wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
		wp_set_script_translations( self::HANDLE, 'tinta' );
		wp_add_inline_script(
			self::HANDLE,
			'window.tintaWorkspace = ' . wp_json_encode( $this->app_data( $page, $context ) ) . ';',
			'before'
		);
	}

	/**
	 * Prints the app's mount point. The `block-editor` class keeps core's editor CSS from hiding it.
	 */
	public function render(): void {
		echo '<div id="tinta-workspace" class="tinta-workspace block-editor"></div>';
	}

	/**
	 * Adds a body class for the workspace layout, and one for fullscreen mode
	 * if the person turned it on, so the screen loads without the admin menu.
	 *
	 * @param string $classes Admin body classes.
	 */
	public function body_class( string $classes ): string {
		$fullscreen = User_Prefs_Field::read( get_current_user_id() )['fullscreen'];

		return $classes . ' tinta-workspace-screen' . ( $fullscreen ? ' tinta-fullscreen' : '' );
	}

	/**
	 * Points page edit links at the workspace.
	 *
	 * @param string|null $link    Edit link.
	 * @param int         $post_id Post ID.
	 * @param string      $context "display" to escape the link for HTML.
	 */
	public function edit_link( ?string $link, int $post_id, string $context ): ?string {
		if ( Post_Type::NAME !== get_post_type( $post_id ) ) {
			return $link;
		}

		$url = self::url( $post_id );

		return 'display' === $context ? esc_url( $url ) : $url;
	}

	/**
	 * Points page previews (like the lock dialog's) at the workspace: pages have no public URL.
	 *
	 * @param string  $link Preview link.
	 * @param WP_Post $post Previewed post.
	 */
	public function preview_link( string $link, WP_Post $post ): string {
		return Post_Type::NAME === $post->post_type ? self::url( $post->ID ) : $link;
	}

	/**
	 * Sends core's page list and page editor to the workspace.
	 */
	public function leave_core_screen(): void {
		global $pagenow;

		$url = self::core_screen_redirect( (string) $pagenow, self::query_args( array( 'post', 'action', 'get-post-lock', 'post_type' ) ) );

		if ( $url ) {
			wp_safe_redirect( $url );
			exit;
		}
	}

	/**
	 * Query arguments a navigation redirect reads, each sanitized as a key.
	 *
	 * @param string[] $keys Arguments to read.
	 * @return array<string, string>
	 */
	public static function query_args( array $keys ): array {
		$args = array();

		foreach ( $keys as $key ) {
			if ( isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation.
				$args[ $key ] = sanitize_key( wp_unslash( $_GET[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation.
			}
		}

		return $args;
	}

	/**
	 * Where a core screen for pages should go instead, if anywhere.
	 * Core's lock take-over (`post.php?get-post-lock=1`) stays: core redirects back here after it.
	 *
	 * @param string               $core_screen Core admin file, like "post.php".
	 * @param array<string, mixed> $query       Query arguments.
	 */
	public static function core_screen_redirect( string $core_screen, array $query ): ?string {
		if ( 'post.php' === $core_screen ) {
			$page_id = absint( $query['post'] ?? 0 );
			$is_edit = 'edit' === ( $query['action'] ?? '' ) && empty( $query['get-post-lock'] );

			return $is_edit && Post_Type::NAME === get_post_type( $page_id ) ? self::url( $page_id ) : null;
		}

		return Post_Type::NAME === ( $query['post_type'] ?? '' ) ? self::url() : null;
	}

	/**
	 * The page in `?doc=`, if the user may read it; otherwise the first page.
	 */
	private function opened_page(): ?WP_Post {
		$page_id = isset( $_GET['doc'] ) ? absint( $_GET['doc'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation.
		$page    = $page_id ? get_post( $page_id ) : null;

		if ( $page && Post_Type::NAME === $page->post_type && current_user_can( 'read_post', $page->ID ) ) {
			return $page;
		}

		return get_post( $this->tree->first_page_id() );
	}

	/**
	 * REST responses the app needs first, printed into the page.
	 *
	 * @param WP_Post|null $page Opened page.
	 * @return array<int, string|string[]>
	 */
	private function preload_paths( ?WP_Post $page ): array {
		$paths = array(
			'/wp/v2/types?context=view',
			'/wp/v2/types/' . Post_Type::NAME . '?context=edit',
			'/wp/v2/users/me',
			self::tree_path( $page ),
			'/wp/v2/users/me?_fields=tinta_prefs&context=edit',
		);

		if ( $page ) {
			$paths[] = '/wp/v2/tinta-docs/' . $page->ID . '?context=edit';
			$paths[] = array( '/wp/v2/tinta-docs/' . $page->ID, 'OPTIONS' );
		}

		return $paths;
	}

	/**
	 * The tree request the app makes first: what the sidebar shows, with the opened page's branch.
	 * The app builds the same path, so the response comes preloaded.
	 *
	 * @param WP_Post|null $page Opened page.
	 */
	private static function tree_path( ?WP_Post $page ): string {
		return '/tinta/v1/tree?open=1' . ( $page ? '&pages=' . $page->ID : '' );
	}

	/**
	 * Data the app reads from `window.tintaWorkspace`.
	 *
	 * @param WP_Post|null            $page    Opened page.
	 * @param WP_Block_Editor_Context $context Editor context.
	 * @return array<string, mixed>
	 */
	private function app_data( ?WP_Post $page, WP_Block_Editor_Context $context ): array {
		return array(
			'pageId'         => $page ? $page->ID : 0,
			'url'            => self::url(),
			'siteName'       => get_bloginfo( 'name' ),
			'siteIcon'       => get_site_icon_url( 64 ),
			'canCreate'      => current_user_can( 'edit_tinta_docs' ),
			'canManage'      => current_user_can( 'tinta_manage' ),
			'canInvite'      => current_user_can( 'tinta_manage' ) && current_user_can( 'create_users' ),
			'multisite'      => is_multisite(),
			'workspaceRoles' => self::workspace_roles(),
			'workspaceMode'  => Settings::is_workspace_mode(),
			'roles'          => current_user_can( 'tinta_manage' ) ? array_map( 'translate_user_role', wp_roles()->get_names() ) : array(),
			'setup'          => current_user_can( 'tinta_manage' ) ? array(
				'done'             => Settings::get()['setup_done'],
				'conflicts'        => Conflicts::active(),
				'openRegistration' => Settings::is_registration_open(),
				'registrationUrl'  => is_multisite() ? network_admin_url( 'settings.php' ) : admin_url( 'options-general.php' ),
				'publicContent'    => Public_Content::count(),
			) : null,
			'userId'         => get_current_user_id(),
			'user'           => array(
				'name'   => wp_get_current_user()->display_name,
				'role'   => self::role_name(),
				'avatar' => get_avatar_url( get_current_user_id(), array( 'size' => 48 ) ),
			),
			'colorSchemes'   => self::color_schemes(),
			'links'          => array(
				'admin'   => admin_url(),
				'users'   => admin_url( 'users.php' ),
				'plugins' => admin_url( 'plugins.php' ),
				'logout'  => wp_logout_url(),
			),
			'settings'       => get_block_editor_settings(
				array(
					'titlePlaceholder' => __( 'Untitled', 'tinta' ),
					'bodyPlaceholder'  => __( 'Type / for commands', 'tinta' ),
					'autosaveInterval' => AUTOSAVE_INTERVAL,
				),
				$context
			),
		);
	}

	/**
	 * Roles on this site that can read pages: the people in the workspace.
	 *
	 * @return string[]
	 */
	private static function workspace_roles(): array {
		return array_keys(
			array_filter(
				wp_roles()->roles,
				static fn( array $role ): bool => ! empty( $role['capabilities']['read_private_tinta_docs'] )
			)
		);
	}

	/**
	 * Core's registered admin color schemes, Tinta Light included: ID, name and
	 * the colors core's profile screen shows for each.
	 *
	 * @return array<int, array{id: string, name: string, colors: string[]}>
	 */
	private static function color_schemes(): array {
		global $_wp_admin_css_colors;

		$schemes = array();
		foreach ( (array) $_wp_admin_css_colors as $id => $scheme ) {
			$schemes[] = array(
				'id'     => (string) $id,
				'name'   => (string) $scheme->name,
				'colors' => array_values( (array) $scheme->colors ),
			);
		}

		return $schemes;
	}

	/**
	 * The current user's role on this site, by its translated name.
	 */
	private static function role_name(): string {
		$role  = wp_get_current_user()->roles[0] ?? '';
		$names = wp_roles()->get_names();

		return isset( $names[ $role ] ) ? translate_user_role( $names[ $role ] ) : '';
	}
}
