<?php
/**
 * Tests for Tinta's abilities.
 *
 * @package Tinta
 */

namespace Tinta\Tests\Abilities;

use Tinta\Docs\Post_Type;
use Tinta\Docs\Tree;
use Tinta\Roles\Roles;
use Tinta\Workspace\Screen;
use Tinta\Workspace\Settings;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Abilities as clients run them: who can, what they do and what they answer.
 *
 * @covers \Tinta\Abilities\Registry
 * @covers \Tinta\Abilities\Read_Abilities
 * @covers \Tinta\Abilities\Write_Abilities
 * @covers \Tinta\Abilities\Page_Data
 * @covers \Tinta\Docs\Finder
 */
final class Abilities_Test extends WP_UnitTestCase {

	private const READ = array( 'get-tree', 'find-pages', 'get-page' );

	private const WRITE = array( 'create-page', 'append-to-page', 'update-page', 'move-page' );

	/**
	 * Loads what locks need.
	 */
	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/post.php';
	}

	/**
	 * Every ability is public, in Tinta's category, and says what it does.
	 */
	public function test_registers_abilities(): void {
		$expected = array(
			'get-tree'       => array( true, false, true ),
			'find-pages'     => array( true, false, true ),
			'get-page'       => array( true, false, true ),
			'create-page'    => array( false, false, false ),
			'append-to-page' => array( false, false, false ),
			'update-page'    => array( false, true, false ),
			'move-page'      => array( false, false, true ),
		);

		foreach ( $expected as $name => list( $is_readonly, $is_destructive, $is_idempotent ) ) {
			$ability = wp_get_ability( "tinta/{$name}" );

			$this->assertSame( 'tinta', $ability->get_category() );
			$this->assertTrue( $ability->get_meta_item( 'show_in_rest' ) );
			$this->assertEquals(
				array(
					'readonly'    => $is_readonly,
					'destructive' => $is_destructive,
					'idempotent'  => $is_idempotent,
					'open_world'  => false,
				),
				$ability->get_meta_item( 'annotations' )
			);
		}
	}

	/**
	 * Viewers read; Members and administrators also write; nobody else does either.
	 *
	 * @dataProvider roles
	 *
	 * @param string $role      Role, or an empty string for logged-out visitors.
	 * @param bool   $can_read  Whether it reads.
	 * @param bool   $can_write Whether it writes.
	 */
	public function test_checks_roles( string $role, bool $can_read, bool $can_write ): void {
		$page_id = $this->create( 'Plan' );
		$this->sign_in( $role );
		$inputs = array(
			'get-tree'       => array(),
			'find-pages'     => array(),
			'get-page'       => array( 'id' => $page_id ),
			'create-page'    => array( 'title' => 'New' ),
			'append-to-page' => array(
				'id'      => $page_id,
				'content' => 'More',
			),
			'update-page'    => array(
				'id'    => $page_id,
				'title' => 'Plan 2',
			),
			'move-page'      => array(
				'id'     => $page_id,
				'parent' => 0,
			),
		);

		foreach ( $inputs as $name => $input ) {
			$is_allowed = in_array( $name, self::READ, true ) ? $can_read : $can_write;
			$result     = wp_get_ability( "tinta/{$name}" )->execute( $input );

			$this->assertSame( $is_allowed, ! is_wp_error( $result ), $name );

			if ( ! $is_allowed ) {
				$this->assertSame( 'ability_invalid_permissions', $result->get_error_code() );
			}
		}
	}

	/**
	 * Roles and what they can do.
	 *
	 * @return array<string, array{string, bool, bool}>
	 */
	public static function roles(): array {
		return array(
			'logged out'    => array( '', false, false ),
			'subscriber'    => array( 'subscriber', false, false ),
			'editor'        => array( 'editor', false, false ),
			'viewer'        => array( Roles::VIEWER, true, false ),
			'member'        => array( Roles::MEMBER, true, true ),
			'administrator' => array( 'administrator', true, true ),
		);
	}

	/**
	 * The tree has every page in order, and the ones pinned for everyone.
	 */
	public function test_gets_the_tree(): void {
		$this->sign_in( Roles::MEMBER );
		$handbook = $this->create( 'Q&A', 0, '📖' );
		$first    = $this->create( 'First', $handbook );
		$second   = $this->create( 'Second', $handbook );
		update_option( Settings::OPTION, array( 'pinned' => array( $second ) ) + Settings::get() );

		$tree = $this->run_ability( 'get-tree' );

		$this->assertSame( array( $second ), $tree['pinned_for_everyone'] );
		$this->assertEquals(
			array(
				array(
					'id'       => $handbook,
					'title'    => 'Q&A',
					'icon'     => '📖',
					'parent'   => 0,
					'position' => 0,
					'subpages' => 2,
					'database' => false,
				),
				array(
					'id'       => $first,
					'title'    => 'First',
					'icon'     => '',
					'parent'   => $handbook,
					'position' => 0,
					'subpages' => 0,
					'database' => false,
				),
				array(
					'id'       => $second,
					'title'    => 'Second',
					'icon'     => '',
					'parent'   => $handbook,
					'position' => 1,
					'subpages' => 0,
					'database' => false,
				),
			),
			$tree['pages']
		);
	}

	/**
	 * A page with many subpages lists the first 50 and says how many there are.
	 */
	public function test_gets_a_page_with_many_subpages(): void {
		$this->sign_in( Roles::MEMBER );
		$page_id  = $this->create( 'Tasks' );
		$subpages = array();

		for ( $i = 0; $i < 51; $i++ ) {
			$subpages[] = $this->create( "Task $i", $page_id );
		}

		$page = $this->run_ability( 'get-page', array( 'id' => $page_id ) );

		$this->assertSame( array_slice( $subpages, 0, 50 ), array_column( $page['subpages'], 'id' ) );
		$this->assertSame( 51, $page['subpages_total'] );
	}

	/**
	 * A large tree comes in parts: inside a page, some levels, some pages.
	 */
	public function test_gets_part_of_the_tree(): void {
		$this->sign_in( Roles::MEMBER );
		$handbook = $this->create( 'Handbook' );
		$people   = $this->create( 'People', $handbook );
		$holidays = $this->create( 'Holidays', $people );
		$roadmap  = $this->create( 'Roadmap' );
		$expected = array(
			array( array( 'levels' => 1 ), array( $handbook, $roadmap ), 2 ),
			array( array( 'inside' => $handbook ), array( $people, $holidays ), 2 ),
			array(
				array(
					'inside' => $handbook,
					'levels' => 1,
				),
				array( $people ),
				1,
			),
			array(
				array(
					'limit'  => 2,
					'offset' => 1,
				),
				array( $people, $holidays ),
				4,
			),
		);

		foreach ( $expected as list( $input, $ids, $total ) ) {
			$tree = $this->run_ability( 'get-tree', $input );

			$this->assertSame( $ids, array_column( $tree['pages'], 'id' ) );
			$this->assertSame( $total, $tree['total'] );
		}
	}

	/**
	 * Pages are found by text, place and date, with their path and an excerpt.
	 */
	public function test_finds_pages(): void {
		$this->sign_in( Roles::MEMBER );
		$handbook = $this->create( 'Handbook' );
		$people   = $this->create( 'People', $handbook );
		$holidays = $this->create( 'Holidays', $people, '', str_repeat( 'Some words before it. ', 20 ) . "\n\nAsk for **vacation** days early." );
		$other    = $this->create( 'Vacation photos' );
		self::factory()->post->create( array( 'post_title' => 'Vacation post' ) );

		$found = $this->run_ability( 'find-pages', array( 'search' => 'vacation' ) );
		$this->assertSame( 2, $found['total'] );
		$this->assertEqualsCanonicalizing( array( $holidays, $other ), array_column( $found['pages'], 'id' ) );

		$inside = $this->run_ability(
			'find-pages',
			array(
				'search' => 'vacation',
				'inside' => $handbook,
			)
		);
		$this->assertSame( array( $holidays ), array_column( $inside['pages'], 'id' ) );
		$this->assertSame( 'Handbook / People / Holidays', $inside['pages'][0]['path'] );
		$this->assertStringStartsWith( '…', $inside['pages'][0]['excerpt'] );
		$this->assertStringContainsString( 'Ask for vacation days early.', $inside['pages'][0]['excerpt'] );

		$this->assertSame( 0, $this->run_ability( 'find-pages', array( 'inside' => $other ) )['total'] );
		$this->assertSame(
			array( $handbook, $holidays ),
			$this->find_ids(
				array(
					'order_by' => 'title',
					'limit'    => 2,
				) 
			) 
		);
		$this->assertSame(
			array( $people, $other ),
			$this->find_ids(
				array(
					'order_by' => 'title',
					'offset'   => 2,
				) 
			) 
		);
	}

	/**
	 * An excerpt keeps what looks like a tag in a page's text, and is only cut
	 * when the text is longer than it.
	 */
	public function test_excerpts_keep_text_that_looks_like_a_tag(): void {
		$this->sign_in( Roles::MEMBER );
		$this->create( 'Folders', 0, '', 'Videos go to `Videos/<channel>/<type>` when 1 < 2 & 3' );
		$this->create( 'Long', 0, '', str_repeat( 'é`<b>` ', 60 ) );

		$pages    = $this->run_ability( 'find-pages', array( 'order_by' => 'title' ) )['pages'];
		$excerpts = array_column( $pages, 'excerpt', 'title' );

		$this->assertSame( 'Videos go to Videos/<channel>/<type> when 1 < 2 & 3', $excerpts['Folders'] );
		$this->assertSame( trim( str_repeat( 'é<b> ', 48 ) ) . '…', $excerpts['Long'] );
	}

	/**
	 * Describing what's found takes the same queries for five pages as for twenty.
	 */
	public function test_finds_pages_without_a_query_per_page(): void {
		global $wpdb;

		$this->sign_in( Roles::MEMBER );
		$notes = $this->create( 'Notes' );
		for ( $i = 1; $i <= 20; $i++ ) {
			$this->create( "Meeting {$i}", $notes, '📝', 'Agenda and decisions.' );
		}

		$queries = array();
		foreach ( array( 5, 20 ) as $limit ) {
			wp_cache_flush();
			$before = $wpdb->num_queries;
			$this->assertCount(
				$limit,
				$this->find_ids(
					array(
						'search' => 'meeting',
						'limit'  => $limit,
					)
				)
			);
			$queries[] = $wpdb->num_queries - $before;
		}

		$this->assertSame( $queries[0], $queries[1] );
	}

	/**
	 * Dates are compared in UTC, whatever the site's time zone.
	 */
	public function test_finds_pages_changed_since(): void {
		global $wpdb;

		update_option( 'timezone_string', 'America/Sao_Paulo' );
		$this->sign_in( Roles::MEMBER );
		$old = $this->create( 'Old' );
		$new = $this->create( 'New' );
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => '2026-01-10 12:00:00' ), array( 'ID' => $old ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress sets this date itself.
		$wpdb->update( $wpdb->posts, array( 'post_modified_gmt' => '2026-01-10 14:00:00' ), array( 'ID' => $new ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress sets this date itself.

		$this->assertSame( array( $new ), $this->find_ids( array( 'changed_since' => '2026-01-10T13:00:00Z' ) ) );
		$this->assertSame( array( $new ), $this->find_ids( array( 'changed_since' => '2026-01-10T10:00:00-03:00' ) ) );
		$this->assertCount( 2, $this->find_ids( array( 'changed_since' => '2026-01-10T12:00:00Z' ) ) );
	}

	/**
	 * A page comes as Markdown, or as blocks, with where it is.
	 */
	public function test_gets_a_page(): void {
		$this->sign_in( Roles::MEMBER );
		$parent_id = $this->create( 'Handbook' );
		$page_id   = $this->create( 'Plan', $parent_id, '🎯', '## Goals' );
		$subpage   = $this->create( 'Details', $page_id );

		$page = $this->run_ability( 'get-page', array( 'id' => $page_id ) );

		$this->assertSame( array( 'Plan', '🎯', 'Handbook / Plan', $parent_id ), array( $page['title'], $page['icon'], $page['path'], $page['parent'] ) );
		$this->assertSame( '## Goals', trim( $page['content'] ) );
		$this->assertSame( array( $subpage ), array_column( $page['subpages'], 'id' ) );
		$this->assertSame( 1, $page['subpages_total'] );
		$this->assertSame( wp_get_current_user()->display_name, $page['last_editor'] );
		$this->assertSame( Screen::url( $page_id ), $page['url'] );
		$this->assertArrayNotHasKey( 'notes', $page );

		$blocks = $this->run_ability(
			'get-page',
			array(
				'id'     => $page_id,
				'format' => 'blocks',
			)
		);
		$this->assertSame( get_post( $page_id )->post_content, $blocks['content'] );
	}

	/**
	 * Open notes come with their block and replies, for people who can edit.
	 */
	public function test_gets_open_notes(): void {
		$this->sign_in( Roles::MEMBER );
		$page_id  = $this->create( 'Plan' );
		$note     = array(
			'comment_post_ID'  => $page_id,
			'comment_type'     => 'note',
			'comment_approved' => 0,
			'comment_author'   => 'Ana',
			'comment_content'  => 'Is this <span class="wp-note-mention user-1">@João</span>&#039;s?',
		);
		$note_id  = self::factory()->comment->create( $note );
		$resolved = self::factory()->comment->create( array( 'comment_approved' => 1 ) + $note );
		self::factory()->comment->create(
			array(
				'comment_parent'  => $note_id,
				'comment_content' => 'Yes',
			) + $note
		);
		wp_update_post(
			array(
				'ID'           => $page_id,
				'post_content' => "<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\"><!-- wp:paragraph {\"metadata\":{\"noteId\":[{$resolved},{$note_id}]}} -->\n<p>A <strong>goal</strong></p>\n<!-- /wp:paragraph --></blockquote>\n<!-- /wp:quote -->",
			)
		);
		$input = array(
			'id'            => $page_id,
			'include_notes' => true,
		);

		$notes = $this->run_ability( 'get-page', $input )['notes'];

		$this->assertCount( 1, $notes );
		$this->assertSame( array( 'Ana', "Is this @João's?", 'A **goal**' ), array( $notes[0]['author'], $notes[0]['text'], trim( $notes[0]['about'] ) ) );
		$this->assertSame( array( 'Yes' ), array_column( $notes[0]['replies'], 'text' ) );

		$this->sign_in( Roles::VIEWER );
		$this->assertArrayNotHasKey( 'notes', $this->run_ability( 'get-page', $input ) );
	}

	/**
	 * A new page is private, where it was asked to go.
	 */
	public function test_creates_a_page(): void {
		$this->sign_in( Roles::MEMBER );
		$parent_id = $this->create( 'Handbook' );
		$second    = $this->create( 'Second', $parent_id );

		$created = $this->run_ability(
			'create-page',
			array(
				'title'    => 'First & best',
				'icon'     => '🚀',
				'parent'   => $parent_id,
				'position' => 0,
				'content'  => '- One',
			)
		);

		$this->assertSame( array( 'First & best', '🚀', 'Handbook / First & best' ), array( $created['title'], $created['icon'], $created['path'] ) );
		$this->assertSame( 'private', get_post_status( $created['id'] ) );
		$this->assertStringContainsString( '<li>One</li>', get_post( $created['id'] )->post_content );
		$this->assertSame( array( $created['id'], $second ), array_column( ( new Tree() )->children( $parent_id )['pages'], 'id' ) );
	}

	/**
	 * Adding to a page leaves what it had.
	 */
	public function test_appends_to_a_page(): void {
		$this->sign_in( Roles::MEMBER );
		$page_id = $this->create( 'Log' );

		foreach ( array( 'One', 'Two' ) as $content ) {
			$this->run_ability(
				'append-to-page',
				array(
					'id'      => $page_id,
					'content' => $content,
				)
			);
		}

		$this->assertSame(
			"<!-- wp:paragraph -->\n<p>One</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:paragraph -->\n<p>Two</p>\n<!-- /wp:paragraph -->",
			get_post( $page_id )->post_content
		);
	}

	/**
	 * Changing a page keeps what wasn't sent, and the version before.
	 */
	public function test_updates_a_page(): void {
		$this->sign_in( Roles::MEMBER );
		$page_id = $this->create( 'Plan', 0, '🎯', "One\n\nTwo" );
		$before  = get_post( $page_id )->post_content;

		$updated = $this->run_ability(
			'update-page',
			array(
				'id'      => $page_id,
				'icon'    => '',
				'content' => "One\n\nTwo and a half",
			)
		);

		$this->assertSame( array( 'Plan', '' ), array( $updated['title'], $updated['icon'] ) );
		$this->assertStringContainsString( '<p>Two and a half</p>', get_post( $page_id )->post_content );
		$this->assertContains( $before, wp_list_pluck( wp_get_post_revisions( $page_id ), 'post_content' ) );
	}

	/**
	 * A page moves to a place, or last.
	 */
	public function test_moves_a_page(): void {
		$this->sign_in( Roles::MEMBER );
		$handbook = $this->create( 'Handbook' );
		$first    = $this->create( 'First', $handbook );
		$moved    = $this->create( 'Moved' );

		$result = $this->run_ability(
			'move-page',
			array(
				'id'     => $moved,
				'parent' => $handbook,
			)
		);

		$this->assertSame( 'Handbook / Moved', $result['path'] );
		$this->assertSame( array( $first, $moved ), array_column( ( new Tree() )->children( $handbook )['pages'], 'id' ) );
	}

	/**
	 * Errors say what's wrong.
	 *
	 * @dataProvider mistakes
	 *
	 * @param string               $name  Ability.
	 * @param array<string, mixed> $input Input; "post", "page" and "subpage" stand for IDs.
	 * @param string               $code  Error code.
	 */
	public function test_refuses_mistakes( string $name, array $input, string $code ): void {
		$this->sign_in( Roles::MEMBER );
		$page = $this->create( 'Page' );
		$ids  = array(
			'post'    => self::factory()->post->create(),
			'page'    => $page,
			'subpage' => $this->create( 'Subpage', $page ),
		);

		foreach ( array_intersect( array( 'id', 'parent', 'inside' ), array_keys( $input ) ) as $key ) {
			$input[ $key ] = $ids[ $input[ $key ] ] ?? $input[ $key ];
		}

		$result = wp_get_ability( "tinta/{$name}" )->execute( $input );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
	}

	/**
	 * Mistakes clients can make.
	 *
	 * @return array<string, array{string, array<string, mixed>, string}>
	 */
	public static function mistakes(): array {
		return array(
			'read something else'    => array( 'get-page', array( 'id' => 'post' ), 'tinta_invalid_page' ),
			'read nothing'           => array( 'get-page', array( 'id' => 999999 ), 'tinta_invalid_page' ),
			'list inside nothing'    => array( 'get-tree', array( 'inside' => 999999 ), 'tinta_invalid_page' ),
			'find inside nothing'    => array( 'find-pages', array( 'inside' => 999999 ), 'tinta_invalid_page' ),
			'unknown input'          => array( 'find-pages', array( 'query' => 'x' ), 'ability_invalid_input' ),
			'no title'               => array( 'create-page', array( 'content' => 'x' ), 'ability_invalid_input' ),
			'empty title'            => array( 'create-page', array( 'title' => ' ' ), 'tinta_missing_title' ),
			'words as an icon'       => array(
				'create-page',
				array(
					'title' => 'x',
					'icon'  => 'rocket',
				),
				'tinta_invalid_icon',
			),
			'create under a post'    => array(
				'create-page',
				array(
					'title'  => 'x',
					'parent' => 'post',
				),
				'tinta_invalid_parent',
			),
			'append to a post'       => array(
				'append-to-page',
				array(
					'id'      => 'post',
					'content' => 'x',
				),
				'tinta_invalid_page',
			),
			'update a post'          => array(
				'update-page',
				array(
					'id'    => 'post',
					'title' => 'x',
				),
				'tinta_invalid_page',
			),
			'update without changes' => array( 'update-page', array( 'id' => 'page' ), 'ability_invalid_input' ),
			'erase a title'          => array(
				'update-page',
				array(
					'id'    => 'page',
					'title' => '',
				),
				'tinta_missing_title',
			),
			'move under a post'      => array(
				'move-page',
				array(
					'id'     => 'page',
					'parent' => 'post',
				),
				'tinta_invalid_parent',
			),
			'move inside itself'     => array(
				'move-page',
				array(
					'id'     => 'page',
					'parent' => 'subpage',
				),
				'tinta_move_cycle',
			),
		);
	}

	/**
	 * Nothing changes on a page someone else is editing.
	 */
	public function test_respects_locks(): void {
		$this->sign_in( Roles::MEMBER );
		$page_id = $this->create( 'Plan', 0, '', 'One' );
		wp_set_post_lock( $page_id );
		$before = get_post( $page_id );
		$this->sign_in( Roles::MEMBER );

		foreach ( array(
			'append-to-page' => array( 'content' => 'x' ),
			'update-page'    => array( 'title' => 'x' ),
			'move-page'      => array( 'parent' => $this->create( 'Other' ) ),
		) as $name => $input ) {
			$result = wp_get_ability( "tinta/{$name}" )->execute( $input + array( 'id' => $page_id ) );

			$this->assertInstanceOf( WP_Error::class, $result, $name );
			$this->assertSame( 'tinta_page_locked', $result->get_error_code(), $name );
		}

		$after = get_post( $page_id );
		$this->assertSame( array( $before->post_title, $before->post_content, $before->post_parent ), array( $after->post_title, $after->post_content, $after->post_parent ) );
	}

	/**
	 * Over REST, long content goes in the request's body.
	 */
	public function test_updates_over_rest(): void {
		$this->sign_in( Roles::MEMBER );
		$page_id = $this->create( 'Plan' );
		$request = new WP_REST_Request( 'POST', '/wp-abilities/v1/abilities/tinta/update-page/run' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			wp_json_encode(
				array(
					'input' => array(
						'id'      => $page_id,
						'content' => str_repeat( "Word\n\n", 2000 ),
					),
				)
			)
		);

		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$this->assertSame( 2000, substr_count( get_post( $page_id )->post_content, '<p>Word</p>' ) );
	}

	/**
	 * Signs in someone new with a role; nobody for an empty one.
	 *
	 * @param string $role Role.
	 */
	private function sign_in( string $role ): void {
		wp_set_current_user( $role ? self::factory()->user->create( array( 'role' => $role ) ) : 0 );
	}

	/**
	 * Creates a page.
	 *
	 * @param string $title     Title.
	 * @param int    $parent_id Parent page.
	 * @param string $icon      Emoji.
	 * @param string $markdown  Content.
	 */
	private function create( string $title, int $parent_id = 0, string $icon = '', string $markdown = '' ): int {
		$pages     = new \Tinta\Docs\Pages( new \Tinta\Docs\Tree(), new Post_Type( new \Tinta\Docs\Tree() ) );
		$converter = new \Tinta\Markdown\Converter();

		return $pages->create(
			array(
				'title'   => $title,
				'parent'  => $parent_id,
				'icon'    => $icon,
				'content' => $converter->to_blocks( $markdown ),
			)
		);
	}

	/**
	 * Runs an ability that should work.
	 *
	 * @param string                    $name  Ability.
	 * @param array<string, mixed>|null $input Input.
	 * @return array<string, mixed>
	 */
	private function run_ability( string $name, ?array $input = null ): array {
		$result = wp_get_ability( "tinta/{$name}" )->execute( $input );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );

		return $result;
	}

	/**
	 * IDs of the pages found.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return int[]
	 */
	private function find_ids( array $input ): array {
		return array_column( $this->run_ability( 'find-pages', $input )['pages'], 'id' );
	}
}
