<?php
/**
 * Tests for the index of the rows' values.
 *
 * @package Tinta
 */

namespace Tinta\Tests\Databases;

use Tinta\Databases\Schema;
use Tinta\Databases\Values;
use Tinta\Databases\Values_Index;
use Tinta\Docs\Tree;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * The index follows the rows' values, their database, status and position,
 * and the database's properties, and matches the meta after a rebuild.
 *
 * @covers \Tinta\Databases\Values_Index
 */
final class Values_Index_Test extends WP_UnitTestCase {

	/**
	 * Database page.
	 *
	 * @var int
	 */
	private int $database_id;

	/**
	 * Signs in an administrator and creates a database.
	 */
	public function set_up(): void {
		parent::set_up();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->database_id = $this->create_page( 'Tasks' );
		Schema::save(
			$this->database_id,
			array(
				array(
					'name' => 'Status',
					'type' => 'status',
				),
				array(
					'name'    => 'Tags',
					'type'    => 'multi_select',
					'options' => array( array( 'name' => 'Docs' ), array( 'name' => 'API' ) ),
				),
				array(
					'name' => 'Due',
					'type' => 'date',
				),
				array(
					'name' => 'Estimate',
					'type' => 'number',
				),
				array(
					'name' => 'Urgent',
					'type' => 'checkbox',
				),
				array(
					'name' => 'Notes',
					'type' => 'text',
				),
			)
		);
	}

	/**
	 * Each value becomes index rows by its type; property 0 holds the position.
	 */
	public function test_indexes_each_type(): void {
		$row_id = $this->create_page( 'Fix the login', $this->database_id, 2048 );
		Values::update(
			$row_id,
			array(
				'status'   => 'Done',
				'tags'     => array( 'API', 'Docs' ),
				'due'      => '2026-12-31T14:30',
				'estimate' => 3.5,
				'urgent'   => false,
				'notes'    => str_repeat( 'é', 200 ),
			)
		);

		$this->assertSame(
			array(
				array( 0, null, 2048.0, null ),
				array( 1, 3, null, null ),
				array( 2, 4, null, null ),
				array( 2, 5, null, null ),
				array( 3, null, 202612311430.0, null ),
				array( 4, null, 3.5, null ),
				array( 6, null, null, str_repeat( 'é', 191 ) ),
			),
			$this->index_of( $row_id )
		);

		Values::update(
			$row_id,
			array(
				'urgent' => true,
				'due'    => '2027-01-02',
				'notes'  => null,
			)
		);

		$rows = $this->index_of( $row_id );
		$this->assertContains( array( 3, null, 202701020000.0, null ), $rows );
		$this->assertContains( array( 5, 1, null, null ), $rows );
		$this->assertCount( 7, $rows );
	}

	/**
	 * A row leaves the index in the trash and when deleted, and comes back
	 * when restored; a page outside a database has no index rows.
	 */
	public function test_follows_trash_restore_and_delete(): void {
		$row_id = $this->create_page( 'Fix the login', $this->database_id );
		Values::update( $row_id, array( 'status' => 'Done' ) );

		wp_trash_post( $row_id );
		$this->assertSame( array(), $this->index_of( $row_id ) );

		wp_untrash_post( $row_id );
		$this->assertCount( 2, $this->index_of( $row_id ) );

		wp_delete_post( $row_id, true );
		$this->assertSame( array(), $this->index_of( $row_id ) );

		$this->assertSame( array(), $this->index_of( $this->create_page( 'Handbook' ) ) );
	}

	/**
	 * A row moved out of its database leaves the index with its values kept,
	 * and comes back with them; its position follows it.
	 */
	public function test_follows_moves(): void {
		$row_id  = $this->create_page( 'Fix the login', $this->database_id );
		$archive = $this->create_page( 'Archive' );
		Values::update( $row_id, array( 'estimate' => 2 ) );

		$this->move( $row_id, $archive );
		$this->assertSame( array(), $this->index_of( $row_id ) );
		$this->assertSame( 2, get_post_meta( $row_id, Values::META, true )['estimate'] );

		$this->move( $row_id, $this->database_id, 4096 );
		$this->assertSame(
			array(
				array( 0, null, 4096.0, null ),
				array( 4, null, 2.0, null ),
			),
			$this->index_of( $row_id )
		);
	}

	/**
	 * Moves in the tree, which skip core's save hooks, keep rows and their
	 * positions in step, also when the tree spreads a database's rows out.
	 */
	public function test_follows_the_tree(): void {
		$first   = $this->create_page( 'First', $this->database_id, 0 );
		$second  = $this->create_page( 'Second', $this->database_id, 1 );
		$archive = $this->create_page( 'Archive' );
		$moved   = $this->create_page( 'Moved', $archive );
		Values::update( $first, array( 'estimate' => 1 ) );

		$this->assertSame( array(), $this->index_of( $moved ) );

		$this->move_in_tree( $moved, $this->database_id, 1 );
		$this->assertSame( array( array( 0, null, 1.5 * Tree::GAP, null ) ), $this->index_of( $moved ) );
		$this->assertSame( array( 0, null, (float) Tree::GAP, null ), $this->index_of( $first )[0] );
		$this->assertSame( array( array( 0, null, 2.0 * Tree::GAP, null ) ), $this->index_of( $second ) );

		$this->move_in_tree( $first, $archive, 0 );
		$this->assertSame( array(), $this->index_of( $first ) );
	}

	/**
	 * Subpages core moves into a database when their page is deleted for
	 * good become its rows.
	 */
	public function test_indexes_subpages_moved_up_on_delete(): void {
		$row_id     = $this->create_page( 'Fix the login', $this->database_id );
		$subpage_id = $this->create_page( 'Notes', $row_id );

		wp_delete_post( $row_id, true );

		$this->assertSame( $this->database_id, wp_get_post_parent_id( $subpage_id ) );
		$this->assertCount( 1, $this->index_of( $subpage_id ) );
	}

	/**
	 * Changing the properties indexes the rows again by the new types; a page
	 * that becomes a database gets its subpages indexed, and loses them when
	 * it stops being one.
	 */
	public function test_follows_the_properties(): void {
		$row_id = $this->create_page( 'Fix the login', $this->database_id );
		Values::update( $row_id, array( 'estimate' => 2 ) );

		$properties = Schema::get( $this->database_id )['properties'];
		Schema::save(
			$this->database_id,
			array_map( static fn( array $property ): array => 'estimate' === $property['id'] ? array( 'type' => 'text' ) + $property : $property, $properties )
		);
		$this->assertSame( array( array( 0, null, 0.0, null ) ), $this->index_of( $row_id ) );
		$this->assertTrue( Values_Index::is_ready( $this->database_id ) );

		$page_id = $this->create_page( 'Reading list' );
		$book    = $this->create_page( 'A book', $page_id );
		$this->assertSame( array(), $this->index_of( $book ) );

		Schema::save( $page_id, array() );
		$this->assertCount( 1, $this->index_of( $book ) );

		delete_post_meta( $page_id, Schema::META );
		$this->assertSame( array(), $this->index_of( $book ) );
	}

	/**
	 * A rebuild leaves the index as the hooks kept it.
	 */
	public function test_rebuilds_from_the_meta(): void {
		foreach ( array( 'Done', 'In progress', 'Not started' ) as $i => $status ) {
			Values::update(
				$this->create_page( "Task {$i}", $this->database_id, $i ),
				array(
					'status' => $status,
					'tags'   => array( 'Docs' ),
				)
			);
		}
		$before = $this->whole_index();

		Values_Index::rebuild();

		$this->assertSame( $before, $this->whole_index() );
		$this->assertTrue( Values_Index::is_ready( $this->database_id ) );
	}

	/**
	 * A deleted database takes its index rows along, a deleted network site
	 * its table, and uninstalling the table's state.
	 */
	public function test_cleans_up(): void {
		$row_id = $this->create_page( 'Fix the login', $this->database_id );

		wp_delete_post( $this->database_id, true );
		$this->assertSame( array(), $this->index_of( $row_id ) );

		$this->assertContains( $GLOBALS['wpdb']->get_blog_prefix( 7 ) . 'tinta_values', apply_filters( 'wpmu_drop_tables', array(), 7 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Runs core's hook.

		Values_Index::uninstall();
		$this->assertFalse( get_option( Values_Index::STATE_OPTION ) );
		$this->assertFalse( Values_Index::is_ready( $this->database_id ) );
	}

	/**
	 * Moves a page the way the tree does.
	 *
	 * @param int $page_id   Page ID.
	 * @param int $parent_id New parent.
	 * @param int $position  Position among the new siblings.
	 */
	private function move_in_tree( int $page_id, int $parent_id, int $position ): void {
		$request = new WP_REST_Request( 'POST', "/tinta/v1/docs/{$page_id}/move" );
		$request->set_body_params(
			array(
				'parent'   => $parent_id,
				'position' => $position,
			)
		);

		$this->assertSame( 200, rest_get_server()->dispatch( $request )->get_status() );
	}

	/**
	 * Moves a page.
	 *
	 * @param int $page_id    Page ID.
	 * @param int $parent_id  New parent.
	 * @param int $menu_order New position.
	 */
	private function move( int $page_id, int $parent_id, int $menu_order = 0 ): void {
		wp_update_post(
			array(
				'ID'          => $page_id,
				'post_parent' => $parent_id,
				'menu_order'  => $menu_order,
			)
		);
	}

	/**
	 * A page's index rows: property, integer, number and text.
	 *
	 * @param int $page_id Page ID.
	 * @return list<array{0: int, 1: int|null, 2: float|null, 3: string|null}>
	 */
	private function index_of( int $page_id ): array {
		global $wpdb;

		$table = Values_Index::table();
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT property, value_int, value_num, value_text FROM {$table} WHERE post_id = %d ORDER BY property, value_int", $page_id ), ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Reads the table under test.

		return array_map(
			static fn( array $row ): array => array(
				(int) $row[0],
				null === $row[1] ? null : (int) $row[1],
				null === $row[2] ? null : (float) $row[2],
				$row[3],
			),
			$rows
		);
	}

	/**
	 * Every index row, sorted.
	 *
	 * @return list<list<string|null>>
	 */
	private function whole_index(): array {
		global $wpdb;

		$table = Values_Index::table();

		return $wpdb->get_results( "SELECT * FROM {$table} ORDER BY post_id, property, value_int", ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Reads the table under test.
	}

	/**
	 * Creates a page.
	 *
	 * @param string $title      Title.
	 * @param int    $parent_id  Parent page.
	 * @param int    $menu_order Position.
	 */
	private function create_page( string $title, int $parent_id = 0, int $menu_order = 0 ): int {
		return self::factory()->post->create(
			array(
				'post_type'   => 'tinta_doc',
				'post_status' => 'private',
				'post_title'  => $title,
				'post_parent' => $parent_id,
				'menu_order'  => $menu_order,
			)
		);
	}
}
