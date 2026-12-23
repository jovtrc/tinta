<?php
/**
 * The page tree.
 *
 * @package Tinta
 */

namespace Tinta\Docs;

use Tinta\Databases\Schema;
use Tinta\Workspace\Settings;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Pages in the tree, read straight from `post_parent` a level at a time, so
 * nothing loads or caches the whole tree. A generation number goes up on every
 * change to a page's title, parent, order, status or icon, and when a page
 * becomes a database or stops being one, so open workspaces know when to read
 * again. A database's pages are its rows: the sidebar doesn't list them.
 *
 * @phpstan-type Page array{id: int, parent: int, title: string, icon: string, subpages: int, database: bool}
 */
final class Tree {

	public const GENERATION_OPTION = 'tinta_tree_generation';

	/**
	 * The whole-tree cache of Tinta 0.3, deleted on update and uninstall.
	 */
	public const LEGACY_CACHE_KEY = 'tinta_tree';

	/**
	 * Room left between neighbouring positions, so a move writes only the moved page.
	 */
	public const GAP = 1024;

	/**
	 * Most pages one level returns at a time.
	 */
	public const LEVEL_LIMIT = 100;

	/**
	 * Post fields the tree shows.
	 */
	private const TREE_FIELDS = array( 'post_title', 'post_parent', 'menu_order', 'post_status' );

	/**
	 * Hooks the generation.
	 */
	public function register(): void {
		add_action( 'wp_insert_post', array( $this, 'on_insert' ), 10, 3 );
		add_action( 'post_updated', array( $this, 'on_update' ), 10, 3 );
		add_action( 'deleted_post', array( $this, 'on_delete' ), 10, 2 );
		add_action( 'added_post_meta', array( $this, 'on_meta_change' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'on_meta_change' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'on_meta_change' ), 10, 3 );
		add_action( 'add_option_' . Settings::OPTION, array( $this, 'on_settings_add' ), 10, 2 );
		add_action( 'update_option_' . Settings::OPTION, array( $this, 'on_settings_update' ), 10, 2 );
	}

	/**
	 * Pages right inside a page, in order from an offset, and how many there are.
	 *
	 * @param int $parent_id Page ID, or 0 for the top level.
	 * @param int $offset    Pages to skip.
	 * @param int $limit     Most pages to return.
	 * @return array{pages: list<Page>, total: int}
	 */
	public function children( int $parent_id, int $offset = 0, int $limit = self::LEVEL_LIMIT ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One level of titles and icons; WP_Query would load every page's content.
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_parent, p.post_title, m.meta_value AS icon, d.meta_id AS database_meta
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} d ON d.post_id = p.ID AND d.meta_key = %s
				WHERE p.post_parent = %d AND p.post_type = %s AND p.post_status = 'private'
				ORDER BY p.menu_order, p.post_title, p.ID
				LIMIT %d, %d",
				Post_Type::ICON_META,
				Schema::META,
				$parent_id,
				Post_Type::NAME,
				$offset,
				$limit
			)
		);
		$total = 0 === $offset && count( $rows ) < $limit ? count( $rows ) : $this->count_children( $parent_id );

		return array(
			'pages' => $this->with_subpages( $rows ),
			'total' => $total,
		);
	}

	/**
	 * Pages by ID, with how many subpages each has. Pages not in the tree are left out.
	 *
	 * @param int[] $ids Page IDs.
	 * @return array<int, Page> Pages by ID.
	 */
	public function get( array $ids ): array {
		global $wpdb;

		$ids = self::ids( $ids );

		if ( ! $ids ) {
			return array();
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Titles and icons only; $in holds integers.
		$in   = implode( ',', $ids );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_parent, p.post_title, m.meta_value AS icon, d.meta_id AS database_meta
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} d ON d.post_id = p.ID AND d.meta_key = %s
				WHERE p.ID IN ({$in}) AND p.post_type = %s AND p.post_status = 'private'",
				Post_Type::ICON_META,
				Schema::META,
				Post_Type::NAME
			)
		);
		// phpcs:enable

		return array_column( $this->with_subpages( $rows ), null, 'id' );
	}

	/**
	 * Pages whose title has some text, those starting with it first.
	 *
	 * @param string $search  Text to look for.
	 * @param int    $limit   Most pages to return.
	 * @param int[]  $exclude Page IDs to leave out.
	 * @return list<array{id: int, parent: int, title: string, icon: string}>
	 */
	public function find( string $search, int $limit, array $exclude = array() ): array {
		global $wpdb;

		$exclude = self::ids( $exclude );
		$not_in  = $exclude ? ' AND p.ID NOT IN (' . implode( ',', $exclude ) . ')' : '';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Titles only, as people type; $not_in holds integers.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_parent, p.post_title, m.meta_value AS icon
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				WHERE p.post_title LIKE %s AND p.post_type = %s AND p.post_status = 'private'{$not_in}
				ORDER BY CASE WHEN p.post_title LIKE %s THEN 0 ELSE 1 END, p.post_title, p.ID
				LIMIT %d",
				Post_Type::ICON_META,
				'%' . $wpdb->esc_like( $search ) . '%',
				Post_Type::NAME,
				$wpdb->esc_like( $search ) . '%',
				$limit
			)
		);
		// phpcs:enable

		return array_map( array( self::class, 'row' ), $rows );
	}

	/**
	 * Pages and every page they're inside, so their paths can be shown.
	 *
	 * @param int[] $ids Page IDs.
	 * @return array<int, Page> Pages by ID.
	 */
	public function with_ancestors( array $ids ): array {
		$pages  = array();
		$wanted = self::ids( $ids );

		for ( $level = 0; $wanted && $level < 2 * Post_Type::MAX_DEPTH; $level++ ) {
			$found  = $this->get( $wanted );
			$pages += $found;
			$wanted = array_diff( array_column( $found, 'parent' ), array( 0 ), array_keys( $pages ) );
		}

		return $pages;
	}

	/**
	 * IDs of the pages a page is inside, nearest first.
	 *
	 * @param int              $page_id Page ID.
	 * @param array<int, Page> $pages   Pages by ID, with the page's ancestors.
	 * @return int[]
	 */
	public static function ancestors( int $page_id, array $pages ): array {
		$ancestors = array();
		$id        = $pages[ $page_id ]['parent'] ?? 0;

		while ( $id && isset( $pages[ $id ] ) && ! isset( $ancestors[ $id ] ) ) {
			$ancestors[ $id ] = $id;
			$id               = $pages[ $id ]['parent'];
		}

		return array_values( $ancestors );
	}

	/**
	 * Pages inside a page down to some levels, grouped by the page they're in,
	 * each group in order. Read a level at a time; pages already seen are
	 * skipped, so a loop in the data ends.
	 *
	 * @param int  $parent_id Page ID, or 0 for the top level.
	 * @param int  $levels    Levels to go down.
	 * @param bool $with_rows Whether to go into the databases inside; the page asked for always lists its own pages.
	 * @return array<int, list<array{id: int, parent: int, title: string, icon: string, database: bool}>>
	 */
	public function branch( int $parent_id, int $levels = Post_Type::MAX_DEPTH, bool $with_rows = true ): array {
		$groups = array();
		$seen   = array( $parent_id => true );
		$level  = array( $parent_id );

		for ( $depth = 0; $level && $depth < $levels; $depth++ ) {
			$next = array();

			foreach ( $this->rows_inside( $level ) as $page ) {
				if ( ! isset( $seen[ $page['id'] ] ) ) {
					$seen[ $page['id'] ]         = true;
					$groups[ $page['parent'] ][] = $page;

					if ( $with_rows || ! $page['database'] ) {
						$next[] = $page['id'];
					}
				}
			}

			$level = $next;
		}

		return $groups;
	}

	/**
	 * IDs of a page and everything inside it.
	 *
	 * @param int $page_id Page ID.
	 * @return int[]
	 */
	public function subtree( int $page_id ): array {
		return array_merge( ...$this->levels( $page_id ) );
	}

	/**
	 * Number of levels a page's subtree spans, 1 for a page without subpages.
	 *
	 * @param int $page_id Page ID; 0 counts as a page without subpages.
	 */
	public function height( int $page_id ): int {
		return $page_id ? count( $this->levels( $page_id ) ) : 1;
	}

	/**
	 * How many pages are right inside each page.
	 *
	 * @param int[] $ids Page IDs.
	 * @return array<int, int> Counts by page ID; pages without subpages are left out.
	 */
	public function subpage_counts( array $ids ): array {
		global $wpdb;

		$ids = self::ids( $ids );

		if ( ! $ids ) {
			return array();
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Counts only; $in holds integers.
		$in   = implode( ',', $ids );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT post_parent, COUNT(*) AS subpages FROM {$wpdb->posts}
				WHERE post_parent IN ({$in}) AND post_type = %s AND post_status = 'private'
				GROUP BY post_parent",
				Post_Type::NAME
			)
		);
		// phpcs:enable

		return array_map( 'intval', array_column( $rows, 'subpages', 'post_parent' ) );
	}

	/**
	 * The first top-level page, if any.
	 */
	public function first_page_id(): int {
		return $this->children( 0, 0, 1 )['pages'][0]['id'] ?? 0;
	}

	/**
	 * Position that puts a page after the others in a parent.
	 *
	 * @param int $parent_id Parent page, or 0 for the top level.
	 */
	public function next_order( int $parent_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A single number, read fresh so pages created in a row don't share it.
		$last = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT MAX(menu_order) FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = %s AND post_status = 'private'",
				$parent_id,
				Post_Type::NAME
			)
		);

		return null === $last ? 0 : (int) $last + self::GAP;
	}

	/**
	 * Number bumped on every tree change, so clients know when to read again.
	 */
	public function generation(): int {
		return (int) get_option( self::GENERATION_OPTION, 0 );
	}

	/**
	 * Bumps the generation.
	 */
	public function bump(): void {
		update_option( self::GENERATION_OPTION, $this->generation() + 1, true );
	}

	/**
	 * Bumps when the first saved settings pin pages for everyone.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Saved settings.
	 */
	public function on_settings_add( string $option, $value ): void {
		$this->on_settings_update( array(), $value );
	}

	/**
	 * Bumps when the pages pinned for everyone change, so open workspaces
	 * pick them up with the tree.
	 *
	 * @param mixed $before Settings before.
	 * @param mixed $after  Settings after.
	 */
	public function on_settings_update( $before, $after ): void {
		$was = ( (array) $before )['pinned'] ?? array();
		$is  = ( (array) $after )['pinned'] ?? array();

		if ( $was !== $is ) {
			$this->bump();
		}
	}

	/**
	 * Bumps when a page is created.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post.
	 * @param bool    $update  Whether this is an update.
	 */
	public function on_insert( int $post_id, WP_Post $post, bool $update ): void {
		if ( ! $update && Post_Type::NAME === $post->post_type ) {
			$this->bump();
		}
	}

	/**
	 * Bumps when a page's title, parent, order or status changes. Content-only saves don't.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $after   Post after the update.
	 * @param WP_Post $before  Post before the update.
	 */
	public function on_update( int $post_id, WP_Post $after, WP_Post $before ): void {
		if ( Post_Type::NAME !== $after->post_type ) {
			return;
		}

		foreach ( self::TREE_FIELDS as $field ) {
			if ( $after->$field !== $before->$field ) {
				$this->bump();
				return;
			}
		}
	}

	/**
	 * Bumps when a page is deleted.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Deleted post.
	 */
	public function on_delete( int $post_id, WP_Post $post ): void {
		if ( Post_Type::NAME === $post->post_type ) {
			$this->bump();
		}
	}

	/**
	 * Bumps when a page icon changes, and when a page becomes a database or
	 * stops being one (a change to its properties leaves the tree as it is).
	 *
	 * @param int|int[] $meta_id  Meta ID, or IDs when deleting.
	 * @param int       $post_id  Post ID.
	 * @param string    $meta_key Meta key.
	 */
	public function on_meta_change( int|array $meta_id, int $post_id, string $meta_key ): void {
		if ( Post_Type::ICON_META === $meta_key || ( Schema::META === $meta_key && 'updated_post_meta' !== current_action() ) ) {
			$this->bump();
		}
	}

	/**
	 * IDs in a page's subtree, level by level from the page itself. Pages
	 * already seen are skipped, so a loop in the data ends.
	 *
	 * @param int $page_id Page ID.
	 * @return non-empty-list<int[]>
	 */
	private function levels( int $page_id ): array {
		global $wpdb;

		$levels = array( array( $page_id ) );
		$seen   = array( $page_id => true );
		$level  = $levels[0];

		while ( $level ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- IDs only; $in holds integers.
			$in   = implode( ',', $level );
			$next = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts} WHERE post_parent IN ({$in}) AND post_type = %s AND post_status = 'private'",
					Post_Type::NAME
				)
			);
			// phpcs:enable
			$next = array_values( array_diff( array_map( 'intval', $next ), array_keys( $seen ) ) );
			$seen = $seen + array_fill_keys( $next, true );

			if ( $next ) {
				$levels[] = $next;
			}

			$level = $next;
		}

		return $levels;
	}

	/**
	 * Pages right inside any of some pages, grouped by parent in order.
	 *
	 * @param int[] $parent_ids Page IDs, 0 for the top level.
	 * @return list<array{id: int, parent: int, title: string, icon: string, database: bool}>
	 */
	private function rows_inside( array $parent_ids ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Titles and icons only; $in holds integers.
		$in   = implode( ',', array_map( 'intval', $parent_ids ) );
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_parent, p.post_title, m.meta_value AS icon, d.meta_id AS database_meta
				FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} d ON d.post_id = p.ID AND d.meta_key = %s
				WHERE p.post_parent IN ({$in}) AND p.post_type = %s AND p.post_status = 'private'
				ORDER BY p.post_parent, p.menu_order, p.post_title, p.ID",
				Post_Type::ICON_META,
				Schema::META,
				Post_Type::NAME
			)
		);
		// phpcs:enable

		return array_map( static fn( object $row ): array => self::row( $row ) + array( 'database' => ! empty( $row->database_meta ) ), $rows );
	}

	/**
	 * Pages from rows, with how many subpages each has and whether it's a database.
	 *
	 * @param object[] $rows Rows with ID, post_parent, post_title, icon and database_meta.
	 * @return list<Page>
	 */
	private function with_subpages( array $rows ): array {
		$counts = $this->subpage_counts( array_map( static fn( object $row ): int => (int) $row->ID, $rows ) );

		return array_map(
			static fn( object $row ): array => self::row( $row ) + array(
				'subpages' => $counts[ (int) $row->ID ] ?? 0,
				'database' => ! empty( $row->database_meta ),
			),
			array_values( $rows )
		);
	}

	/**
	 * How many pages are right inside a page.
	 *
	 * @param int $parent_id Page ID, or 0 for the top level.
	 */
	private function count_children( int $parent_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A count, read when a level has more pages than one response holds.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = %s AND post_status = 'private'",
				$parent_id,
				Post_Type::NAME
			)
		);
	}

	/**
	 * A page from a database row.
	 *
	 * @param object $row Row with ID, post_parent, post_title and icon.
	 * @return array{id: int, parent: int, title: string, icon: string}
	 */
	private static function row( object $row ): array {
		return array(
			'id'     => (int) $row->ID,
			'parent' => (int) $row->post_parent,
			'title'  => (string) $row->post_title,
			'icon'   => (string) $row->icon,
		);
	}

	/**
	 * Unique positive IDs.
	 *
	 * @param int[] $ids IDs.
	 * @return list<int>
	 */
	private static function ids( array $ids ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => $id > 0 ) ) );
	}
}
