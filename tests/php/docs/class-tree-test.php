<?php
/**
 * Tests for Tree.
 *
 * @package Tinta
 */

namespace Tinta\Tests\Docs;

use Tinta\Databases\Schema;
use Tinta\Docs\Tree;
use Tinta\Workspace\Settings;
use WP_UnitTestCase;

/**
 * The tree reads pages a level at a time, finds them by title, and bumps its
 * generation only when the tree changes.
 *
 * @covers \Tinta\Docs\Tree
 */
final class Tree_Test extends WP_UnitTestCase {

	/**
	 * Reads the tree.
	 *
	 * @var Tree
	 */
	private Tree $tree;

	/**
	 * Creates the reader.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->tree = new Tree();
	}

	/**
	 * A level comes in order, with icons and subpage counts; trashed pages are left out.
	 */
	public function test_lists_a_level_in_order(): void {
		$second = $this->create_page( 'Roadmap', array( 'menu_order' => 1 ) );
		$first  = $this->create_page( 'Handbook' );
		$this->create_page( 'Onboarding', array( 'post_parent' => $first ) );
		$this->create_page( 'Old notes', array( 'post_status' => 'trash' ) );
		$this->create_page(
			'Old subpage',
			array(
				'post_parent' => $second,
				'post_status' => 'trash',
			) 
		);
		update_post_meta( $first, '_tinta_icon', '📘' );

		$this->assertSame(
			array(
				'pages' => array(
					$this->entry( $first, 0, 'Handbook', '📘', 1 ),
					$this->entry( $second, 0, 'Roadmap', '', 0 ),
				),
				'total' => 2,
			),
			$this->tree->children( 0 )
		);
		$this->assertSame( $first, $this->tree->first_page_id() );
	}

	/**
	 * A long level comes in parts, with the number of pages in all.
	 */
	public function test_lists_a_long_level_in_parts(): void {
		$parent_id = $this->create_page( 'Tasks' );
		$ids       = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$ids[] = $this->create_page(
				"Task {$i}",
				array(
					'post_parent' => $parent_id,
					'menu_order'  => $i,
				) 
			);
		}

		$level = $this->tree->children( $parent_id, 2, 2 );

		$this->assertSame( array_slice( $ids, 2, 2 ), array_column( $level['pages'], 'id' ) );
		$this->assertSame( 5, $level['total'] );
	}

	/**
	 * Pages come with every page they're inside, so paths can be shown.
	 */
	public function test_reads_pages_with_their_ancestors(): void {
		$handbook = $this->create_page( 'Handbook' );
		$people   = $this->create_page( 'People', array( 'post_parent' => $handbook ) );
		$holidays = $this->create_page( 'Holidays', array( 'post_parent' => $people ) );
		$roadmap  = $this->create_page( 'Roadmap' );
		$pages    = $this->tree->with_ancestors( array( $holidays, $roadmap, 999999 ) );

		$this->assertEqualsCanonicalizing( array( $handbook, $people, $holidays, $roadmap ), array_keys( $pages ) );
		$this->assertSame( array( $people, $handbook ), Tree::ancestors( $holidays, $pages ) );
		$this->assertSame( 1, $pages[ $people ]['subpages'] );
	}

	/**
	 * A subtree is a page and everything inside it, at any level, and has a height.
	 */
	public function test_lists_a_subtree(): void {
		$page_id    = $this->create_page( 'Handbook' );
		$child      = $this->create_page( 'People', array( 'post_parent' => $page_id ) );
		$grandchild = $this->create_page( 'Holidays', array( 'post_parent' => $child ) );
		$this->create_page( 'Roadmap' );

		$this->assertSame( array( $page_id, $child, $grandchild ), $this->tree->subtree( $page_id ) );
		$this->assertSame( array( $grandchild ), $this->tree->subtree( $grandchild ) );
		$this->assertSame( 3, $this->tree->height( $page_id ) );
		$this->assertSame( 1, $this->tree->height( $grandchild ) );
	}

	/**
	 * A branch groups the pages inside a page by parent, down to some levels.
	 */
	public function test_reads_a_branch_by_parent(): void {
		$handbook = $this->create_page( 'Handbook' );
		$people   = $this->create_page( 'People', array( 'post_parent' => $handbook ) );
		$holidays = $this->create_page( 'Holidays', array( 'post_parent' => $people ) );

		$this->assertSame( array( $people, $holidays ), array_column( array_merge( ...array_values( $this->tree->branch( $handbook ) ) ), 'id' ) );
		$this->assertSame( array( $handbook ), array_keys( $this->tree->branch( $handbook, 1 ) ) );
	}

	/**
	 * Titles are found anywhere in the tree, those starting with the text first.
	 */
	public function test_finds_pages_by_title(): void {
		$handbook = $this->create_page( 'Team handbook' );
		$hand     = $this->create_page( 'Handover notes', array( 'post_parent' => $handbook ) );
		$this->create_page( 'Roadmap' );
		$this->create_page( 'Handbook draft', array( 'post_status' => 'trash' ) );

		$this->assertSame( array( $hand, $handbook ), array_column( $this->tree->find( 'hand', 10 ), 'id' ) );
		$this->assertSame( array( $handbook ), array_column( $this->tree->find( 'hand', 10, array( $hand ) ), 'id' ) );
		$this->assertSame( array( $handbook ), array_column( $this->tree->find( 'book', 10 ), 'id' ), 'Finds text inside words.' );
		$this->assertSame( array(), $this->tree->find( '%', 10 ) );
	}

	/**
	 * New pages go after their siblings, with room left between positions.
	 */
	public function test_puts_new_pages_last(): void {
		$parent_id = $this->create_page( 'Handbook' );

		$this->assertSame( 0, $this->tree->next_order( $parent_id ) );

		$this->create_page(
			'People',
			array(
				'post_parent' => $parent_id,
				'menu_order'  => 7,
			) 
		);

		$this->assertSame( 7 + Tree::GAP, $this->tree->next_order( $parent_id ) );
	}

	/**
	 * Tree changes bump the generation.
	 */
	public function test_tree_changes_bump_the_generation(): void {
		$page_id = $this->create_page( 'Handbook' );

		$this->assert_generation_bumps( fn() => $this->create_page( 'Roadmap' ) );
		$this->assert_generation_bumps(
			fn() => wp_update_post(
				array(
					'ID'         => $page_id,
					'menu_order' => 3,
				)
			)
		);
		$this->assert_generation_bumps( fn() => update_post_meta( $page_id, '_tinta_icon', '🚀' ) );
		$this->assert_generation_bumps( fn() => wp_trash_post( $page_id ) );
		$this->assert_generation_bumps( fn() => wp_delete_post( $page_id, true ) );
	}

	/**
	 * A database shows as one, with its rows counted; becoming a database or
	 * a page again bumps the generation, changing its properties doesn't.
	 */
	public function test_marks_databases(): void {
		$tasks = $this->create_page( 'Tasks' );
		$this->create_page( 'Fix the login', array( 'post_parent' => $tasks ) );

		$this->assert_generation_bumps( fn() => Schema::save( $tasks, array() ) );
		$this->assertSame( array( $this->entry( $tasks, 0, 'Tasks', '', 1, true ) ), $this->tree->children( 0 )['pages'] );
		$this->assertSame( array( $tasks => $this->entry( $tasks, 0, 'Tasks', '', 1, true ) ), $this->tree->get( array( $tasks ) ) );

		$generation = $this->tree->generation();
		Schema::save(
			$tasks,
			array(
				array(
					'name' => 'Due',
					'type' => 'date',
				),
			)
		);
		$this->assertSame( $generation, $this->tree->generation() );

		$this->assert_generation_bumps( fn() => delete_post_meta( $tasks, Schema::META ) );
		$this->assertFalse( $this->tree->children( 0 )['pages'][0]['database'] );
	}

	/**
	 * Saving only the content leaves the tree alone.
	 */
	public function test_content_saves_keep_the_generation(): void {
		$page_id    = $this->create_page( 'Handbook' );
		$generation = $this->tree->generation();

		wp_update_post(
			array(
				'ID'           => $page_id,
				'post_content' => '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->',
			)
		);

		$this->assertSame( $generation, $this->tree->generation() );
	}

	/**
	 * Pinning pages for everyone bumps the generation, so open workspaces get
	 * the pins; other settings don't.
	 */
	public function test_pins_for_everyone_bump_the_generation(): void {
		$this->assert_generation_bumps( static fn() => update_option( Settings::OPTION, array( 'pinned' => array( 5 ) ) ) );
		$this->assert_generation_bumps( static fn() => update_option( Settings::OPTION, array( 'pinned' => array( 6, 5 ) ) ) );

		$before = $this->tree->generation();
		update_option( Settings::OPTION, array( 'revisions' => 3 ) );

		$this->assertSame( $before, $this->tree->generation() );
	}

	/**
	 * Asserts that a change bumps the tree generation.
	 *
	 * @param callable $change Change to run.
	 */
	private function assert_generation_bumps( callable $change ): void {
		$before = $this->tree->generation();
		$change();
		$this->assertGreaterThan( $before, $this->tree->generation() );
	}

	/**
	 * Creates a private page.
	 *
	 * @param string               $title Title.
	 * @param array<string, mixed> $args  Extra post fields.
	 */
	private function create_page( string $title, array $args = array() ): int {
		return self::factory()->post->create(
			array_merge(
				array(
					'post_type'   => 'tinta_doc',
					'post_status' => 'private',
					'post_title'  => $title,
				),
				$args
			)
		);
	}

	/**
	 * A page as the tree lists it.
	 *
	 * @param int    $id        Page ID.
	 * @param int    $parent_id Parent ID.
	 * @param string $title     Title.
	 * @param string $icon      Emoji.
	 * @param int    $subpages  Pages right inside it.
	 * @param bool   $database  Whether it's a database.
	 * @return array{id: int, parent: int, title: string, icon: string, subpages: int, database: bool}
	 */
	private function entry( int $id, int $parent_id, string $title, string $icon, int $subpages, bool $database = false ): array {
		return array(
			'id'       => $id,
			'parent'   => $parent_id,
			'title'    => $title,
			'icon'     => $icon,
			'subpages' => $subpages,
			'database' => $database,
		);
	}
}
