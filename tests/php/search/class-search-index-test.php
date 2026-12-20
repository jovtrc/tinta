<?php
/**
 * Tests for the full-text search index.
 *
 * @package Tinta
 */

namespace Tinta\Tests\Search;

use Tinta\Docs\Finder;
use Tinta\Docs\Tree;
use Tinta\Search\Search_Index;
use WP_UnitTestCase;

/**
 * The search table: filled from the pages, kept up to date, and searched
 * through its FULLTEXT index where it can answer. FULLTEXT only sees
 * committed rows, so these tests commit and clean up after themselves.
 *
 * @covers \Tinta\Search\Search_Index
 * @covers \Tinta\Docs\Finder
 */
final class Search_Index_Test extends WP_UnitTestCase {

	/**
	 * Pages created by the test, deleted after it.
	 *
	 * @var int[]
	 */
	private array $page_ids = array();

	/**
	 * Finder under test.
	 *
	 * @var Finder
	 */
	private Finder $finder;

	/**
	 * Sets up the finder.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->finder = new Finder( new Tree(), new Search_Index() );
	}

	/**
	 * Deletes what the test committed.
	 */
	public function tear_down(): void {
		global $wpdb;

		foreach ( $this->page_ids as $page_id ) {
			wp_delete_post( $page_id, true );
		}

		$table = Search_Index::table();
		$wpdb->query( "DELETE FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Test cleanup.
		delete_option( Search_Index::STATE_OPTION );
		wp_clear_scheduled_hook( Search_Index::FILL_HOOK );
		self::commit_transaction();

		parent::tear_down();
	}

	/**
	 * Words in the title or text find a page, also as the start of a longer
	 * word, and phrases as written; markup and the trash don't count.
	 */
	public function test_finds_pages_by_their_text(): void {
		$budget = $this->create_page( 'Budget for 2027', '<!-- wp:paragraph --><p>The Kubernetes migration plan &amp; costs.</p><!-- /wp:paragraph -->' );
		$this->create_page( 'Onboarding', '<p class="kubernetes-note">Welcome aboard.</p>' );
		$this->create_page( 'Old budget', '<p>Kubernetes, again.</p>', 'trash' );
		$this->index();

		$this->assertSame( array( $budget ), $this->find( 'kubernetes' )['ids'] );
		$this->assertSame( array( $budget ), $this->find( 'KUBER costs' )['ids'] );
		$this->assertSame( array( $budget ), $this->find( '"migration plan"' )['ids'] );
		$this->assertSame( array(), $this->find( '"plan migration"' )['ids'] );
		$this->assertSame( array(), $this->find( 'bernetes' )['ids'], 'Searches through the index, which matches words from their start.' );
		$this->assertSame( 1, $this->find( 'budget' )['total'] );
	}

	/**
	 * Accents and case don't matter, as with the database's own collation.
	 */
	public function test_ignores_accents(): void {
		$budget = $this->create_page( 'Orçamento anual', '<p>Previsão de gastos.</p>' );
		$this->index();

		$this->assertSame( array( $budget ), $this->find( 'orcamento' )['ids'] );
		$this->assertSame( array( $budget ), $this->find( 'PREVISAO' )['ids'] );
	}

	/**
	 * The order, the page they're in and when they changed narrow the search.
	 */
	public function test_orders_and_filters_what_it_finds(): void {
		$handbook = $this->create_page( 'Handbook', '<p>How we plan releases.</p>' );
		$releases = $this->create_page( 'Releases', '<p>Each release has a plan.</p>', 'private', $handbook );
		$planning = $this->create_page( 'Planning', '<p>Nothing else.</p>' );
		$this->index();

		$this->assertSame( $planning, $this->find( 'plan' )['ids'][0], 'Title matches come first.' );
		$this->assertSame( array( $handbook, $planning, $releases ), $this->find( 'plan', array( 'order_by' => 'title' ) )['ids'] );
		$this->assertSame( array( $releases ), $this->find( 'plan', array( 'inside' => $handbook ) )['ids'] );
		$this->assertSame( array(), $this->find( 'plan', array( 'inside' => $planning ) )['ids'] );
		$this->assertSame( 0, $this->find( 'plan', array( 'changed_since' => gmdate( 'c', time() + DAY_IN_SECONDS ) ) )['total'] );
		$this->assertSame(
			array( $releases ),
			$this->find(
				'plan',
				array(
					'limit'    => 1,
					'offset'   => 2,
					'order_by' => 'title',
				)
			)['ids']
		);
	}

	/**
	 * Titles are found as people type, those starting with the text first.
	 */
	public function test_finds_titles(): void {
		$handbook = $this->create_page( 'Team handbook' );
		$hand     = $this->create_page( 'Handover notes' );
		$this->create_page( 'Roadmap', '<p>Handover in May.</p>' );
		$this->index();

		$this->assertSame( array( $hand, $handbook ), array_column( $this->finder->titles( 'hand', 10 ), 'id' ) );
		$this->assertSame( array( $handbook ), array_column( $this->finder->titles( 'hand', 10, array( $hand ) ), 'id' ) );
		$this->assertSame( array( 'id', 'parent', 'title', 'icon' ), array_keys( $this->finder->titles( 'team', 10 )[0] ) );
	}

	/**
	 * Saving, trashing, restoring and deleting a page update its row.
	 */
	public function test_keeps_up_with_changes(): void {
		$page_id = $this->create_page( 'Roadmap', '<p>Quarterly goals.</p>' );
		$this->index();

		wp_update_post(
			array(
				'ID'           => $page_id,
				'post_content' => '<p>Yearly milestones.</p>',
			)
		);
		self::commit_transaction();
		$this->assertSame( array( $page_id ), $this->find( 'milestones' )['ids'] );
		$this->assertSame( array(), $this->find( 'quarterly' )['ids'] );

		wp_trash_post( $page_id );
		$this->assertFalse( $this->has_row( $page_id ) );

		wp_untrash_post( $page_id );
		$this->assertTrue( $this->has_row( $page_id ) );

		wp_delete_post( $page_id, true );
		$this->assertFalse( $this->has_row( $page_id ) );
	}

	/**
	 * Searches the index can't answer go through `LIKE`: short words,
	 * stopwords, scripts written without spaces, and a table not yet full.
	 */
	public function test_leaves_some_searches_to_like(): void {
		$page_id = $this->create_page( 'UX review', '<p>会議の記録</p>' );
		$this->index();

		$this->assertSame( '+review* +notes*', Search_Index::boolean_query( 'review notes' ) );
		$this->assertSame( '+"release plan" +draft*', Search_Index::boolean_query( '"Release plan" draft' ) );
		$this->assertSame( '', Search_Index::boolean_query( 'ux' ) );
		$this->assertSame( '', Search_Index::boolean_query( 'the plan' ) );
		$this->assertSame( '', Search_Index::boolean_query( 'wp-env' ) );
		$this->assertSame( '', Search_Index::boolean_query( '会議' ) );
		$this->assertSame( array( $page_id ), $this->find( 'ux' )['ids'] );
		$this->assertSame( array( $page_id ), $this->find( '会議' )['ids'] );
		$this->assertSame( array( $page_id ), array_column( $this->finder->titles( 'ux', 10 ), 'id' ) );

		update_option( Search_Index::STATE_OPTION, array( 'ready' => false ) + get_option( Search_Index::STATE_OPTION ) );
		$this->assertSame( '', Search_Index::boolean_query( 'review' ) );
	}

	/**
	 * When the table can't be searched (lost in a site copy, say), searches
	 * use `LIKE` and the table is filled again.
	 */
	public function test_recovers_from_a_lost_table(): void {
		$page_id = $this->create_page( 'Roadmap', '<p>Kubernetes migration.</p>' );
		$this->index();

		$lose_table = static fn( string $sql ): string => str_contains( $sql, 'MATCH (' ) ? str_replace( Search_Index::table(), Search_Index::table() . '_lost', $sql ) : $sql;
		add_filter( 'query', $lose_table );
		$found      = $this->find( 'bernetes' );
		$titles     = $this->finder->titles( 'road', 10 );
		remove_filter( 'query', $lose_table );

		$this->assertSame( array( $page_id ), $found['ids'], 'Searches with LIKE, which matches inside words.' );
		$this->assertSame( array( $page_id ), array_column( $titles, 'id' ) );
		$this->assertTrue( Search_Index::is_ready() );
		$this->assertTrue( $this->has_row( $page_id ) );
	}

	/**
	 * A rebuild fills a first batch at once and the rest in WP-Cron; searches
	 * wait for it to finish.
	 */
	public function test_fills_in_batches(): void {
		for ( $i = 0; $i <= 200; $i++ ) {
			$this->create_page( "Note {$i}" );
		}

		Search_Index::rebuild();

		$this->assertFalse( Search_Index::is_ready() );
		$this->assertNotFalse( wp_next_scheduled( Search_Index::FILL_HOOK ) );

		wp_clear_scheduled_hook( Search_Index::FILL_HOOK );
		do_action( 'tinta_fill_search_index' );

		$this->assertTrue( Search_Index::is_ready() );
		$this->assertSame( 201, $this->count_rows() );
	}

	/**
	 * Installing creates the table and fills it; a deleted site's table goes
	 * with it; uninstalling forgets the state.
	 */
	public function test_installs_and_uninstalls(): void {
		$page_id = $this->create_page( 'Handbook' );

		Search_Index::install();

		$this->assertTrue( Search_Index::is_ready() );
		$this->assertTrue( $this->has_row( $page_id ) );
		$this->assertContains( $GLOBALS['wpdb']->get_blog_prefix( 7 ) . 'tinta_search', apply_filters( 'wpmu_drop_tables', array(), 7 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Runs core's hook.

		Search_Index::uninstall();

		$this->assertFalse( get_option( Search_Index::STATE_OPTION ) );
	}

	/**
	 * Creates a page and remembers it for cleanup.
	 *
	 * @param string $title   Title.
	 * @param string $content Content.
	 * @param string $status  Status.
	 * @param int    $parent_id Parent page ID.
	 */
	private function create_page( string $title, string $content = '', string $status = 'private', int $parent_id = 0 ): int {
		$page_id          = self::factory()->post->create(
			array(
				'post_type'    => 'tinta_doc',
				'post_status'  => $status,
				'post_title'   => $title,
				'post_content' => $content,
				'post_parent'  => $parent_id,
			)
		);
		$this->page_ids[] = $page_id;

		return $page_id;
	}

	/**
	 * Fills the table from the pages and commits, so FULLTEXT sees the rows.
	 */
	private function index(): void {
		Search_Index::rebuild();
		$this->assertTrue( Search_Index::is_ready() );
		self::commit_transaction();
	}

	/**
	 * Finds pages by text.
	 *
	 * @param string               $search  Text.
	 * @param array<string, mixed> $filters Other filters.
	 * @return array{ids: int[], total: int}
	 */
	private function find( string $search, array $filters = array() ): array {
		return $this->finder->find(
			$filters + array(
				'search'        => $search,
				'inside'        => 0,
				'changed_since' => '',
				'order_by'      => 'relevance',
				'limit'         => 20,
				'offset'        => 0,
			)
		);
	}

	/**
	 * Whether a page has a row in the table.
	 *
	 * @param int $page_id Page ID.
	 */
	private function has_row( int $page_id ): bool {
		global $wpdb;

		$table = Search_Index::table();

		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE post_id = %d", $page_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Reads the table under test.
	}

	/**
	 * Rows in the table.
	 */
	private function count_rows(): int {
		global $wpdb;

		$table = Search_Index::table();

		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Reads the table under test.
	}
}
