<?php
/**
 * Full-text search index.
 *
 * @package Tinta
 */

namespace Tinta\Search;

use Tinta\Docs\Post_Type;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * A `{prefix}tinta_search` table with each page's title and text and a
 * FULLTEXT index, so searching thousands of pages doesn't read every page's
 * content with `LIKE`. Core has no full-text search, and its own search
 * can't use an index.
 *
 * The table is derived: rebuilt from the pages, never the source of truth.
 * Each site has its own. Searches use it once it's filled; until then, and
 * where it can't answer (SQLite, short words, stopwords, scripts written
 * without spaces), callers search with `LIKE` as before.
 *
 * @phpstan-type Filters array{inside: int[]|null, changed_since: string, order_by: string, limit: int, offset: int}
 */
final class Search_Index {

	public const TABLE        = 'tinta_search';
	public const STATE_OPTION = 'tinta_search_index';
	public const FILL_HOOK    = 'tinta_fill_search_index';

	/**
	 * Version of the table's contents: a new one rebuilds it.
	 */
	private const VERSION = 1;

	/**
	 * Pages read at once while filling the table.
	 */
	private const BATCH = 200;

	/**
	 * Longest a WP-Cron run spends filling the table.
	 */
	private const CRON_SECONDS = 20;

	/**
	 * InnoDB's default stopwords, the same on MySQL and MariaDB: the index
	 * leaves them out, so a search that needs one can't use it.
	 */
	private const STOPWORDS = array( 'a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how', 'i', 'in', 'is', 'it', 'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'was', 'what', 'when', 'where', 'who', 'will', 'with', 'und', 'www' );

	/**
	 * Hooks keeping the table up to date.
	 */
	public function register(): void {
		add_action( 'save_post_' . Post_Type::NAME, array( $this, 'save_page' ), 10, 2 );
		add_action( 'deleted_post', array( $this, 'delete_page' ), 10, 2 );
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
	 * Creates the table on this site and fills it when it's new or out of
	 * date. Where the database can't search it (SQLite), there's no table.
	 */
	public static function install(): void {
		global $wpdb;

		if ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ) {
			delete_option( self::STATE_OPTION );
			return;
		}

		$table = self::table();

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta(
			"CREATE TABLE {$table} (
				post_id bigint(20) unsigned NOT NULL,
				title text NOT NULL,
				body longtext NOT NULL,
				PRIMARY KEY  (post_id),
				FULLTEXT KEY title (title),
				FULLTEXT KEY content (title,body)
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
	 * Empties the table and fills it again from the pages: a first batch now,
	 * the rest in WP-Cron. Searches don't use it until it's full.
	 */
	public static function rebuild(): void {
		global $wpdb;

		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tinta's own table, derived from the pages.
		$wpdb->query( "DELETE FROM {$table}" );

		update_option(
			self::STATE_OPTION,
			array(
				'version'  => self::VERSION,
				'cursor'   => 0,
				'ready'    => false,
				'min_word' => self::min_word(),
			),
			true
		);

		if ( self::fill_batch() ) {
			self::schedule_fill();
		}
	}

	/**
	 * Drops the table and its state on this site.
	 */
	public static function uninstall(): void {
		global $wpdb;

		$table = self::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Removes Tinta's own table when the plugin is deleted.
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
		delete_option( self::STATE_OPTION );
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
	 * Fills the table for a while in WP-Cron, and comes back for the rest.
	 */
	public function fill(): void {
		$until = time() + self::CRON_SECONDS;

		do {
			$more = self::fill_batch();
		} while ( $more && time() < $until );

		if ( $more ) {
			self::schedule_fill();
		}
	}

	/**
	 * Whether the table is full and searches can use it.
	 */
	public static function is_ready(): bool {
		return ! empty( self::state()['ready'] );
	}

	/**
	 * Keeps a saved page's row up to date, or drops it once the page isn't
	 * private (trash, drafts).
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Saved post.
	 */
	public function save_page( int $post_id, WP_Post $post ): void {
		if ( ! self::state() ) {
			return;
		}

		if ( 'private' !== $post->post_status ) {
			$this->forget_page( $post_id );
			return;
		}

		self::write( array( $post ) );
	}

	/**
	 * Drops a deleted page's row.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Deleted post.
	 */
	public function delete_page( int $post_id, WP_Post $post ): void {
		if ( Post_Type::NAME === $post->post_type ) {
			$this->forget_page( $post_id );
		}
	}

	/**
	 * Drops a page's row.
	 *
	 * @param int $post_id Post ID.
	 */
	public function forget_page( int $post_id ): void {
		global $wpdb;

		if ( self::state() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Tinta's own table, derived from the pages.
			$wpdb->delete( self::table(), array( 'post_id' => $post_id ), array( '%d' ) );
		}
	}

	/**
	 * The search as a boolean-mode query: every word required, each one also
	 * as the start of a longer word, phrases as written. Empty when the table
	 * can't answer it, so the caller uses `LIKE`.
	 *
	 * @param string $search Text typed.
	 */
	public static function boolean_query( string $search ): string {
		$state = self::state();

		if ( empty( $state['ready'] ) || preg_match( '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}]/u', $search ) ) {
			return '';
		}

		preg_match_all( '/"([^"]+)"|[^\s"]+/u', $search, $terms, PREG_SET_ORDER );
		$parts = array();

		foreach ( $terms as $term ) {
			$is_phrase = isset( $term[1] );
			$words     = preg_split( '/[^\p{L}\p{N}_]+/u', mb_strtolower( $is_phrase ? $term[1] : $term[0] ), -1, PREG_SPLIT_NO_EMPTY );

			foreach ( (array) $words as $word ) {
				if ( mb_strlen( $word ) < $state['min_word'] || in_array( $word, self::STOPWORDS, true ) ) {
					return '';
				}
			}

			if ( $words ) {
				$parts[] = $is_phrase ? '+"' . implode( ' ', $words ) . '"' : '+' . implode( '* +', $words ) . '*';
			}
		}

		return implode( ' ', $parts );
	}

	/**
	 * Pages whose title has every word, those starting with the search first.
	 *
	 * @param string $query   Boolean query from `boolean_query()`.
	 * @param string $search  Text typed.
	 * @param int    $limit   Most pages to return.
	 * @param int[]  $exclude Page IDs to leave out.
	 * @return int[]|null Null when the table couldn't be searched.
	 */
	public function title_ids( string $query, string $search, int $limit, array $exclude = array() ): ?array {
		global $wpdb;

		$table   = self::table();
		$exclude = array_filter( array_map( 'intval', $exclude ) );
		$not_in  = $exclude ? ' AND p.ID NOT IN (' . implode( ',', $exclude ) . ')' : '';
		$quiet   = $wpdb->suppress_errors();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Searched as people type; $table is Tinta's, $not_in holds integers.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$table} s
				JOIN {$wpdb->posts} p ON p.ID = s.post_id
				WHERE MATCH (s.title) AGAINST (%s IN BOOLEAN MODE) AND p.post_type = %s AND p.post_status = 'private'{$not_in}
				ORDER BY CASE WHEN p.post_title LIKE %s THEN 0 ELSE 1 END, p.post_title, p.ID
				LIMIT %d",
				$query,
				Post_Type::NAME,
				$wpdb->esc_like( trim( $search ) ) . '%',
				$limit
			)
		);
		// phpcs:enable

		$wpdb->suppress_errors( $quiet );

		return self::failed() ? null : array_map( 'intval', $ids );
	}

	/**
	 * Pages with every word in their title or text.
	 *
	 * @param string $query   Boolean query from `boolean_query()`.
	 * @param array  $filters Filters; `inside` lists the pages to look in, or null for all.
	 * @phpstan-param Filters $filters
	 * @return array{ids: int[], total: int}|null Null when the table couldn't be searched.
	 */
	public function find( string $query, array $filters ): ?array {
		global $wpdb;

		if ( null !== $filters['inside'] && ! $filters['inside'] ) {
			return array(
				'ids'   => array(),
				'total' => 0,
			);
		}

		$table  = self::table();
		$where  = $wpdb->prepare( "MATCH (s.title, s.body) AGAINST (%s IN BOOLEAN MODE) AND p.post_type = %s AND p.post_status = 'private'", $query, Post_Type::NAME );
		$where .= null === $filters['inside'] ? '' : ' AND p.ID IN (' . implode( ',', array_map( 'intval', $filters['inside'] ) ) . ')';
		$where .= $filters['changed_since'] ? $wpdb->prepare( ' AND p.post_modified_gmt >= %s', $filters['changed_since'] ) : '';
		$orders = array(
			'relevance' => $wpdb->prepare( 'MATCH (s.title) AGAINST (%s IN BOOLEAN MODE) DESC, MATCH (s.title, s.body) AGAINST (%s IN BOOLEAN MODE) DESC, p.post_modified_gmt DESC', $query, $query ),
			'modified'  => 'p.post_modified_gmt DESC',
			'title'     => 'p.post_title ASC',
		);

		$quiet = $wpdb->suppress_errors();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $where and the order were prepared above; $table is Tinta's.
		$ids   = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$table} s JOIN {$wpdb->posts} p ON p.ID = s.post_id
				WHERE {$where} ORDER BY {$orders[ $filters['order_by'] ]}, p.ID DESC LIMIT %d, %d",
				$filters['offset'],
				$filters['limit']
			)
		);
		$total = '' === $wpdb->last_error ? $wpdb->get_var( "SELECT COUNT(*) FROM {$table} s JOIN {$wpdb->posts} p ON p.ID = s.post_id WHERE {$where}" ) : 0;
		// phpcs:enable

		$wpdb->suppress_errors( $quiet );

		if ( self::failed() ) {
			return null;
		}

		return array(
			'ids'   => array_map( 'intval', $ids ),
			'total' => (int) $total,
		);
	}

	/**
	 * A page's content as plain text: no markup, entities decoded, blocks
	 * and table cells kept apart by spaces.
	 *
	 * @param string $content Content as saved.
	 */
	public static function plain_text( string $content ): string {
		$content = (string) preg_replace( '#</(?:td|th|li|p|h[1-6]|div|figcaption|summary|pre)>|<br#', ' $0', $content );
		$text    = html_entity_decode( wp_strip_all_tags( $content ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Adds the next pages to the table.
	 *
	 * @return bool Whether pages are left.
	 */
	private static function fill_batch(): bool {
		global $wpdb;

		$state = self::state();
		if ( ! $state || $state['ready'] ) {
			return false;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads pages in ID order to fill the table.
		$pages = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_title, post_content FROM {$wpdb->posts}
				WHERE post_type = %s AND post_status = 'private' AND ID > %d
				ORDER BY ID LIMIT %d",
				Post_Type::NAME,
				$state['cursor'],
				self::BATCH
			)
		);
		// phpcs:enable

		self::write( $pages );

		$state['cursor'] = $pages ? (int) end( $pages )->ID : $state['cursor'];
		$state['ready']  = count( $pages ) < self::BATCH;
		update_option( self::STATE_OPTION, $state, true );

		return ! $state['ready'];
	}

	/**
	 * Writes pages' rows, replacing what was there.
	 *
	 * @param array<int, WP_Post|object> $pages Pages with ID, post_title and post_content.
	 */
	private static function write( array $pages ): void {
		global $wpdb;

		if ( ! $pages ) {
			return;
		}

		$values = array();
		foreach ( $pages as $page ) {
			array_push( $values, (int) $page->ID, html_entity_decode( $page->post_title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), self::plain_text( $page->post_content ) );
		}

		$table = self::table();
		$rows  = implode( ',', array_fill( 0, count( $pages ), '(%d, %s, %s)' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Tinta's own table; one placeholder group per page.
		$wpdb->query( $wpdb->prepare( "REPLACE INTO {$table} (post_id, title, body) VALUES {$rows}", $values ) );
	}

	/**
	 * Whether the last search failed. The table may have been lost (a site
	 * copied without it, say): it's created and filled again, and searches
	 * use `LIKE` until it's full.
	 */
	private static function failed(): bool {
		global $wpdb;

		if ( '' === $wpdb->last_error ) {
			return false;
		}

		delete_option( self::STATE_OPTION );
		self::install();

		return true;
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
	 * Shortest word the database indexes.
	 */
	private static function min_word(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read once, when the table is rebuilt.
		$size = (int) $wpdb->get_var( 'SELECT @@innodb_ft_min_token_size' );

		return max( 1, $size ? $size : 3 );
	}

	/**
	 * The table's state on this site, or an empty array where there's none.
	 *
	 * @return array{version?: int, cursor: int, ready: bool, min_word: int}|array{}
	 */
	private static function state(): array {
		$state = get_option( self::STATE_OPTION );

		return is_array( $state ) ? $state : array();
	}
}
