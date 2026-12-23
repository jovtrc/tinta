<?php
/**
 * Index of the rows' values.
 *
 * @package Tinta
 */

namespace Tinta\Databases;

use Tinta\Docs\Post_Type;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * A `{prefix}tinta_values` table with one row per value of every row in a
 * database, so filtering, sorting and counting a database's rows reads an
 * index instead of each row's meta. Core can't do it fast enough: on 20,000
 * rows, filters and counts took 50–86 ms with a meta per property and
 * `meta_query` (700 ms sorted by date) and 16–40 ms with taxonomies, which
 * can't sort by value; this table takes 1–6 ms.
 *
 * The table is derived from `_tinta_values` and `_tinta_database`, never the
 * source of truth. It holds private rows only. Property 0 marks that a page
 * is a row of the database, with its position. Each site has its own.
 *
 * @phpstan-import-type Definition from Schema
 * @phpstan-type Index_Row array{0: int, 1: int, 2: int, 3: int|null, 4: float|null, 5: string|null}
 */
final class Values_Index {

	public const TABLE        = 'tinta_values';
	public const STATE_OPTION = 'tinta_values_index';
	public const FILL_HOOK    = 'tinta_fill_values_index';

	/**
	 * Version of the table's contents: a new one rebuilds it.
	 */
	private const VERSION = 2;

	/**
	 * Rows read at once while filling the table.
	 */
	private const BATCH = 1000;

	/**
	 * Longest a WP-Cron run spends filling the table.
	 */
	private const CRON_SECONDS = 20;

	/**
	 * Option that keeps two WP-Cron runs from filling at once.
	 */
	private const LOCK_OPTION = 'tinta_values_index_lock';

	private const LOCK_SECONDS = 300;

	/**
	 * Subpages core moves up a level, into a database, when their page is
	 * deleted for good, by the deleted page's ID.
	 *
	 * @var array<int, int[]>
	 */
	private array $orphans = array();

	/**
	 * Hooks keeping the table up to date.
	 */
	public function register(): void {
		add_action( 'added_post_meta', array( $this, 'meta_changed' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'meta_changed' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'meta_changed' ), 10, 3 );
		add_action( 'wp_after_insert_post', array( $this, 'page_saved' ), 10, 4 );
		add_action( 'tinta_moved_page', array( $this, 'page_moved' ) );
		add_action( 'tinta_renumbered_pages', array( $this, 'pages_renumbered' ), 10, 2 );
		add_action( 'before_delete_post', array( $this, 'remember_orphans' ), 20, 2 );
		add_action( 'deleted_post', array( $this, 'page_deleted' ), 10, 2 );
		add_action( self::FILL_HOOK, array( $this, 'fill' ) );
		add_filter( 'wpmu_drop_tables', array( $this, 'drop_with_site' ), 10, 2 );
	}

	/**
	 * The current site's table.
	 */
	public static function table(): string {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Creates the table on this site and fills it when it's new or out of date.
	 */
	public static function install(): void {
		global $wpdb;

		$table = self::table();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			"CREATE TABLE {$table} (
				post_id bigint(20) unsigned NOT NULL,
				database_id bigint(20) unsigned NOT NULL,
				property smallint(5) unsigned NOT NULL,
				value_int bigint(20) DEFAULT NULL,
				value_num double DEFAULT NULL,
				value_text varchar(2000) DEFAULT NULL,
				KEY row_property (post_id,property),
				KEY by_int (database_id,property,value_int,post_id),
				KEY by_num (database_id,property,value_num,post_id),
				KEY by_text (database_id,property,value_text(32),post_id)
			) {$wpdb->get_charset_collate()};"
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Checks the table was created, once per install.
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
			delete_option( self::STATE_OPTION );
			return;
		}

		if ( self::VERSION !== ( self::state()['version'] ?? 0 ) ) {
			self::rebuild();
		}
	}

	/**
	 * Empties the table and fills it again from every database's rows: a
	 * first batch now, the rest in WP-Cron.
	 */
	public static function rebuild(): void {
		global $wpdb;

		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tinta's own table, derived from the rows' meta.
		$wpdb->query( "DELETE FROM {$table}" );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Finds every database once, to fill the table.
		$databases = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = %s
				WHERE p.post_type = %s AND p.post_status = 'private'",
				Schema::META,
				Post_Type::NAME
			)
		);
		// phpcs:enable

		update_option(
			self::STATE_OPTION,
			array(
				'version' => self::VERSION,
				'pending' => array_fill_keys( array_map( 'intval', $databases ), 0 ),
			),
			true
		);

		self::continue_filling();
	}

	/**
	 * Fills a database's part of the table again: a first batch now, the rest
	 * in WP-Cron. Queries on it wait until it's done.
	 *
	 * @param int $database_id Database page ID.
	 */
	public static function reindex( int $database_id ): void {
		global $wpdb;

		$state = self::state();
		if ( ! $state ) {
			return;
		}

		$state['pending'][ $database_id ] = 0;
		update_option( self::STATE_OPTION, $state, true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Tinta's own table, derived from the rows' meta.
		$wpdb->delete( self::table(), array( 'database_id' => $database_id ), array( '%d' ) );

		self::continue_filling( $database_id );
	}

	/**
	 * Whether this site has the table. A site whose database user can't
	 * create tables works without it.
	 */
	public static function exists(): bool {
		return (bool) self::state();
	}

	/**
	 * Whether a database's rows are all in the table, so queries can use it.
	 *
	 * @param int $database_id Database page ID.
	 */
	public static function is_ready( int $database_id ): bool {
		$state = self::state();

		return $state && ! isset( $state['pending'][ $database_id ] );
	}

	/**
	 * Drops the table and its state on this site. The values stay in the
	 * rows' meta.
	 */
	public static function uninstall(): void {
		global $wpdb;

		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Removes Tinta's own table when the plugin is deleted.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		delete_option( self::STATE_OPTION );
		delete_option( self::LOCK_OPTION );
		wp_clear_scheduled_hook( self::FILL_HOOK );
	}

	/**
	 * Drops a site's table along with the site.
	 *
	 * @param string[] $tables  Tables to drop.
	 * @param int      $site_id Site being deleted.
	 * @return string[]
	 */
	public function drop_with_site( array $tables, int $site_id ): array {
		global $wpdb;

		$tables[] = $wpdb->get_blog_prefix( $site_id ) . self::TABLE;

		return $tables;
	}

	/**
	 * Indexes a row again when its values change, and a database's rows when
	 * its properties do.
	 *
	 * @param int|int[] $meta_id   Meta ID, or IDs when deleted.
	 * @param int       $object_id Post ID.
	 * @param string    $meta_key  Meta key.
	 */
	public function meta_changed( $meta_id, int $object_id, string $meta_key ): void {
		if ( Values::META === $meta_key ) {
			self::refresh_row( $object_id );
		} elseif ( Schema::META === $meta_key ) {
			self::reindex( $object_id );
		}
	}

	/**
	 * Indexes a page again when it's created, or when its database, status or
	 * position changes (moves, trash, restore).
	 *
	 * @param int          $post_id     Post ID.
	 * @param WP_Post      $post        Saved post.
	 * @param bool         $update      Whether it existed.
	 * @param WP_Post|null $post_before Post before the save.
	 */
	public function page_saved( int $post_id, WP_Post $post, bool $update, ?WP_Post $post_before ): void {
		if ( Post_Type::NAME !== $post->post_type || ( ! $post_before && ! Schema::is_database( $post->post_parent ) ) ) {
			return;
		}

		$changed = ! $post_before
			|| $post->post_parent !== $post_before->post_parent
			|| $post->post_status !== $post_before->post_status
			|| $post->menu_order !== $post_before->menu_order;

		if ( $changed ) {
			self::refresh_row( $post_id );
		}
	}

	/**
	 * Indexes a page again after the tree moved it.
	 *
	 * @param int $page_id Moved page.
	 */
	public function page_moved( int $page_id ): void {
		self::refresh_row( $page_id );
	}

	/**
	 * Updates the rows' positions after the tree spread a database's rows out.
	 *
	 * @param int             $parent_id Parent whose pages were renumbered.
	 * @param array<int, int> $orders    New position of each page, by ID.
	 */
	public function pages_renumbered( int $parent_id, array $orders ): void {
		global $wpdb;

		if ( ! self::state() || ! Schema::is_database( $parent_id ) ) {
			return;
		}

		$table = self::table();

		foreach ( array_chunk( $orders, 500, true ) as $batch ) {
			$cases = '';
			foreach ( $batch as $id => $order ) {
				$cases .= sprintf( ' WHEN %d THEN %d', $id, $order );
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tinta's own table; built from integers only.
			$wpdb->query( "UPDATE {$table} SET value_num = CASE post_id{$cases} END WHERE property = 0 AND post_id IN (" . implode( ',', array_keys( $batch ) ) . ')' );
		}
	}

	/**
	 * Notes the private subpages core will move into a database when their
	 * page is deleted for good, so they're indexed as its rows.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post being deleted.
	 */
	public function remember_orphans( int $post_id, WP_Post $post ): void {
		global $wpdb;

		if ( Post_Type::NAME !== $post->post_type || ! self::state() || ! Schema::is_database( $post->post_parent ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- IDs only, when a page is deleted for good.
		$this->orphans[ $post_id ] = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = %s AND post_status = 'private'", $post_id, Post_Type::NAME ) ) );
	}

	/**
	 * Drops a deleted page's rows and a deleted database's, and indexes the
	 * subpages core moved into a database.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Deleted post.
	 */
	public function page_deleted( int $post_id, WP_Post $post ): void {
		global $wpdb;

		if ( Post_Type::NAME !== $post->post_type || ! self::state() ) {
			return;
		}

		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tinta's own table, derived from the rows' meta.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE post_id = %d OR database_id = %d", $post_id, $post_id ) );

		foreach ( $this->orphans[ $post_id ] ?? array() as $orphan_id ) {
			clean_post_cache( $orphan_id );
			self::refresh_row( $orphan_id );
		}
		unset( $this->orphans[ $post_id ] );
	}

	/**
	 * Fills the table for a while in WP-Cron, and comes back for the rest.
	 */
	public function fill(): void {
		if ( ! self::lock() ) {
			return;
		}

		$until = time() + self::CRON_SECONDS;

		do {
			$more = self::fill_batch();
		} while ( $more && time() < $until );

		delete_option( self::LOCK_OPTION );

		if ( $more ) {
			self::schedule_fill();
		}
	}

	/**
	 * The index rows of one database row: property 0 with its position, and
	 * one per value that fits the properties as they are now (one per option
	 * or person for lists; checkboxes only when checked).
	 *
	 * @param int                  $post_id     Row page ID.
	 * @param int                  $database_id Database page ID.
	 * @param int                  $position    Row position (`menu_order`).
	 * @param array<string, mixed> $stored      Stored values.
	 * @param array                $schema      Database schema.
	 * @phpstan-param Definition $schema
	 * @return list<Index_Row>
	 */
	public static function index_rows( int $post_id, int $database_id, int $position, array $stored, array $schema ): array {
		$rows   = array( array( $post_id, $database_id, 0, null, (float) $position, null ) );
		$values = Values::fitting( $stored, $schema );

		foreach ( $schema['properties'] as $property ) {
			foreach ( self::columns( $property['type'], $values[ $property['id'] ] ?? null ) as $columns ) {
				$rows[] = array( $post_id, $database_id, $property['key'], ...$columns );
			}
		}

		return $rows;
	}

	/**
	 * A value as the index's columns: an integer, a number or text.
	 *
	 * @param string $type  Property type.
	 * @param mixed  $value Canonical value, or null.
	 * @return list<array{0: int|null, 1: float|null, 2: string|null}>
	 */
	private static function columns( string $type, mixed $value ): array {
		if ( null === $value || false === $value ) {
			return array();
		}

		return match ( $type ) {
			'status', 'select', 'checkbox' => array( array( (int) $value, null, null ) ),
			'multi_select', 'person'       => array_map( static fn( int $id ): array => array( $id, null, null ), (array) $value ),
			'date'                         => array( array( null, self::date_range( (string) $value )[0], null ) ),
			'number'                       => array( array( null, (float) $value, null ) ),
			default                        => array( array( null, null, (string) $value ) ),
		};
	}

	/**
	 * The first and last numbers a date covers in the index, which sort like
	 * dates: 2026-12-31T14:30 is only 202612311430, and 2026-12-31 the whole
	 * day, from 202612310000 to 202612312359.
	 *
	 * @param string $date Date, with or without a time.
	 * @return array{0: float, 1: float}
	 */
	public static function date_range( string $date ): array {
		$has_time = strlen( $date ) > 10;

		return array_map(
			static fn( string $time ): float => (float) str_replace( array( '-', 'T', ':' ), '', $has_time ? $date : $date . $time ),
			array( 'T00:00', 'T23:59' )
		);
	}

	/**
	 * Writes a page's index rows again, or drops them when it isn't a private
	 * row of a database.
	 *
	 * @param int $post_id Page ID.
	 */
	private static function refresh_row( int $post_id ): void {
		if ( ! self::state() ) {
			return;
		}

		$page   = get_post( $post_id );
		$schema = $page && Post_Type::NAME === $page->post_type && 'private' === $page->post_status ? Schema::get( $page->post_parent ) : null;
		$rows   = $schema ? self::index_rows( $post_id, $page->post_parent, $page->menu_order, self::stored( $post_id ), $schema ) : array();

		self::write( array( $post_id ), $rows );
	}

	/**
	 * Adds the next rows of a database waiting to be indexed.
	 *
	 * @param int $database_id Database to fill; the first one waiting when 0.
	 * @return bool Whether rows are left, in any database.
	 */
	private static function fill_batch( int $database_id = 0 ): bool {
		global $wpdb;

		$state = self::state();
		if ( ! $state || ! $state['pending'] ) {
			return false;
		}

		$database_id = $database_id ? $database_id : (int) array_key_first( $state['pending'] );
		$cursor      = (int) ( $state['pending'][ $database_id ] ?? 0 );
		$schema      = Schema::get( $database_id );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads a database's rows in ID order to fill the table.
		$pages = $schema ? $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, menu_order FROM {$wpdb->posts}
				WHERE post_parent = %d AND post_type = %s AND post_status = 'private' AND ID > %d
				ORDER BY ID LIMIT %d",
				$database_id,
				Post_Type::NAME,
				$cursor,
				self::BATCH
			)
		) : array();
		// phpcs:enable

		$ids = array_map( static fn( object $page ): int => (int) $page->ID, $pages );
		update_meta_cache( 'post', $ids );

		$rows = array();
		foreach ( $pages as $page ) {
			array_push( $rows, ...self::index_rows( (int) $page->ID, $database_id, (int) $page->menu_order, self::stored( (int) $page->ID ), (array) $schema ) );
		}

		self::write( $ids, $rows );

		$state = self::state();
		if ( count( $pages ) < self::BATCH ) {
			unset( $state['pending'][ $database_id ] );
			wp_cache_set_posts_last_changed();
		} else {
			$state['pending'][ $database_id ] = (int) end( $ids );
		}
		update_option( self::STATE_OPTION, $state, true );

		return (bool) $state['pending'];
	}

	/**
	 * Fills a batch now, and schedules the rest.
	 *
	 * @param int $database_id Database to start with; the first one waiting when 0.
	 */
	private static function continue_filling( int $database_id = 0 ): void {
		if ( self::fill_batch( $database_id ) ) {
			self::schedule_fill();
		}
	}

	/**
	 * Replaces pages' index rows.
	 *
	 * @param int[] $post_ids Pages whose rows go.
	 * @param array $rows     Rows to add.
	 * @phpstan-param list<Index_Row> $rows
	 */
	private static function write( array $post_ids, array $rows ): void {
		global $wpdb;

		$table = self::table();

		if ( $post_ids ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tinta's own table; the IDs are integers.
			$wpdb->query( "DELETE FROM {$table} WHERE post_id IN (" . implode( ',', array_map( 'intval', $post_ids ) ) . ')' );
		}

		foreach ( array_chunk( $rows, 500 ) as $chunk ) {
			$values = implode( ',', array_map( array( self::class, 'sql_row' ), $chunk ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Tinta's own table; sql_row() escapes every value.
			$wpdb->query( "INSERT INTO {$table} (post_id, database_id, property, value_int, value_num, value_text) VALUES {$values}" );
		}
	}

	/**
	 * One index row as SQL values, with NULL for empty columns.
	 *
	 * @param array $row Index row.
	 * @phpstan-param Index_Row $row
	 */
	private static function sql_row( array $row ): string {
		global $wpdb;

		return sprintf(
			'(%d, %d, %d, %s, %s, %s)',
			$row[0],
			$row[1],
			$row[2],
			null === $row[3] ? 'NULL' : (string) (int) $row[3],
			null === $row[4] ? 'NULL' : (string) wp_json_encode( (float) $row[4] ),
			null === $row[5] ? 'NULL' : $wpdb->prepare( '%s', $row[5] )
		);
	}

	/**
	 * Takes the fill lock, or a stale one.
	 */
	private static function lock(): bool {
		if ( add_option( self::LOCK_OPTION, time() + self::LOCK_SECONDS, '', false ) ) {
			return true;
		}

		if ( (int) get_option( self::LOCK_OPTION ) > time() ) {
			return false;
		}

		delete_option( self::LOCK_OPTION );

		return add_option( self::LOCK_OPTION, time() + self::LOCK_SECONDS, '', false );
	}

	/**
	 * Schedules the next fill, unless one is waiting.
	 */
	private static function schedule_fill(): void {
		if ( ! wp_next_scheduled( self::FILL_HOOK ) ) {
			wp_schedule_single_event( time(), self::FILL_HOOK );
		}
	}

	/**
	 * A row's stored values.
	 *
	 * @param int $post_id Page ID.
	 * @return array<string, mixed>
	 */
	private static function stored( int $post_id ): array {
		$values = get_post_meta( $post_id, Values::META, true );

		return is_array( $values ) ? $values : array();
	}

	/**
	 * The table's state on this site, or an empty array where there's none.
	 *
	 * @return array{version: int, pending: array<int, int>}|array{}
	 */
	private static function state(): array {
		$state = get_option( self::STATE_OPTION );

		return is_array( $state ) ? $state : array();
	}
}
