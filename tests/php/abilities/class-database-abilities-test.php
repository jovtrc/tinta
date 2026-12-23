<?php
/**
 * Tests for Tinta's abilities on databases.
 *
 * @package Tinta
 */

namespace Tinta\Tests\Abilities;

use Tinta\Databases\Schema;
use Tinta\Databases\Values;
use Tinta\Roles\Roles;
use WP_Error;
use WP_UnitTestCase;

/**
 * Clients read a database's properties, and find, add and change its pages by
 * their values, with the names people see.
 *
 * @covers \Tinta\Abilities\Database_Data
 * @covers \Tinta\Abilities\Page_Data
 * @covers \Tinta\Abilities\Read_Abilities
 * @covers \Tinta\Abilities\Write_Abilities
 * @covers \Tinta\Docs\Finder
 * @covers \Tinta\Docs\Pages
 */
final class Database_Abilities_Test extends WP_UnitTestCase {

	/**
	 * Database page.
	 *
	 * @var int
	 */
	private int $database_id;

	/**
	 * A Member called Ana.
	 *
	 * @var int
	 */
	private int $ana;

	/**
	 * Signs in a Member and creates a task list.
	 */
	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/post.php';

		$this->ana         = self::factory()->user->create(
			array(
				'role'         => Roles::MEMBER,
				'display_name' => 'Ana',
			)
		);
		$this->database_id = self::factory()->post->create(
			array(
				'post_type'   => 'tinta_doc',
				'post_status' => 'private',
				'post_title'  => 'Tasks',
			)
		);
		$this->sign_in( Roles::MEMBER );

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
					'name' => 'Owner',
					'type' => 'person',
				),
				array(
					'name' => 'Due date',
					'type' => 'date',
				),
			)
		);
	}

	/**
	 * A database comes with its properties, their options and the people it can name.
	 */
	public function test_gets_a_database(): void {
		$page = $this->run_ability( 'get-page', array( 'id' => $this->database_id ) );

		$this->assertTrue( $page['database'] );
		$this->assertArrayNotHasKey( 'values', $page );
		$this->assertSame(
			array(
				'id'      => 'status',
				'name'    => 'Status',
				'type'    => 'status',
				'options' => array(
					array(
						'id'    => 1,
						'name'  => 'Not started',
						'group' => 'to_do',
					),
					array(
						'id'    => 2,
						'name'  => 'In progress',
						'group' => 'in_progress',
					),
					array(
						'id'    => 3,
						'name'  => 'Done',
						'group' => 'done',
					),
				),
			),
			$page['properties'][0]
		);
		$this->assertSame( array( 'status', 'tags', 'owner', 'due_date' ), array_column( $page['properties'], 'id' ) );
		$this->assertContains(
			array(
				'id'   => $this->ana,
				'name' => 'Ana',
			),
			$page['people']
		);
		$this->assertStringNotContainsString( '@', (string) wp_json_encode( $page['people'] ) );
	}

	/**
	 * Other pages come without properties, people or values.
	 */
	public function test_gets_other_pages_as_before(): void {
		$page = $this->run_ability( 'get-page', array( 'id' => $this->run_ability( 'create-page', array( 'title' => 'Handbook' ) )['id'] ) );

		$this->assertFalse( $page['database'] );
		$this->assertSame( array(), array_intersect( array( 'properties', 'people', 'values' ), array_keys( $page ) ) );
	}

	/**
	 * A page goes into a database with its values, and reads with their names.
	 */
	public function test_creates_a_page_with_values(): void {
		$task = $this->create_task(
			'Fix the login',
			array(
				'status'   => 'in progress',
				'tags'     => array( 'API', 'Docs' ),
				'owner'    => array( $this->ana ),
				'due_date' => '2026-12-31',
			)
		);

		$expected = array(
			'status'   => 'In progress',
			'tags'     => array( 'API', 'Docs' ),
			'owner'    => array(
				array(
					'id'   => $this->ana,
					'name' => 'Ana',
				),
			),
			'due_date' => '2026-12-31',
		);
		$this->assertEquals( (object) $expected, $task['values'] );
		$this->assertEquals( (object) $expected, $this->run_ability( 'get-page', array( 'id' => $task['id'] ) )['values'] );
		$this->assertSame( 2, Values::read( $task['id'] )['status'] );
	}

	/**
	 * Changing one value leaves the others, the title and the content; null clears one.
	 */
	public function test_updates_values(): void {
		$task = $this->create_task(
			'Fix the login',
			array(
				'status'   => 'Not started',
				'due_date' => '2026-12-31',
			)
		);

		$updated = $this->update_values( $task['id'], array( 'status' => 'Done' ) );
		$this->assertSame( 'Fix the login', $updated['title'] );
		$this->assertEquals(
			(object) array(
				'status'   => 'Done',
				'due_date' => '2026-12-31',
			),
			$updated['values']
		);

		$cleared = $this->update_values(
			$task['id'],
			array(
				'status'   => null,
				'due_date' => null,
			)
		);
		$this->assertEquals( new \stdClass(), $cleared['values'] );
	}

	/**
	 * The names of people who left the workspace stay out, as they do in it.
	 */
	public function test_hides_people_who_left(): void {
		$task = $this->create_task( 'Fix the login', array( 'owner' => $this->ana ) );
		get_userdata( $this->ana )->set_role( 'subscriber' );

		$this->assertSame(
			array(
				array(
					'id'   => $this->ana,
					'name' => 'Someone',
				),
			),
			$this->run_ability( 'get-page', array( 'id' => $task['id'] ) )['values']->owner
		);
	}

	/**
	 * Pages are found by their values, sorted by a property, with the total.
	 */
	public function test_finds_pages_by_values(): void {
		$this->create_task(
			'Late',
			array(
				'status'   => 'In progress',
				'due_date' => '2026-12-31',
			)
		);
		$this->create_task(
			'Soon',
			array(
				'status'   => 'Not started',
				'due_date' => '2026-12-24',
			)
		);
		$this->create_task(
			'Shipped',
			array(
				'status'   => 'Done',
				'due_date' => '2026-12-01',
			)
		);
		$this->create_task( 'Someday' );
		$open = array(
			'inside'  => $this->database_id,
			'where'   => array( self::condition( 'status', 'is_not', 'Done' ) ),
			'sort_by' => 'due_date',
		);

		$found = $this->run_ability( 'find-pages', array( 'limit' => 2 ) + $open );
		$this->assertSame( 3, $found['total'] );
		$this->assertSame( array( 'Soon', 'Late' ), array_column( $found['pages'], 'title' ) );
		$this->assertSame( '2026-12-24', $found['pages'][0]['values']->due_date );

		$this->assertSame( array( 'Someday' ), $this->find_titles( array( 'offset' => 2 ) + $open ) );
		$this->assertSame( array( 'Late', 'Soon', 'Someday' ), $this->find_titles( array( 'descending' => true ) + $open ) );
		$this->assertSame( array( 'Late' ), $this->find_titles( array( 'search' => 'late' ) + $open ) );
		$this->assertSame(
			array( 'Late' ),
			$this->find_titles(
				array(
					'where' => array(
						self::condition( 'status', 'is_not', 'Done' ),
						self::condition( 'due_date', 'on_or_after', '2026-12-28' ),
						self::condition( 'due_date', 'on_or_before', '2027-01-03' ),
					),
				) + $open
			)
		);
	}

	/**
	 * Only a database's own pages have its values: the ones inside them don't.
	 */
	public function test_finds_only_the_databases_own_pages(): void {
		$task = $this->create_task( 'Fix the login' );
		$this->run_ability(
			'create-page',
			array(
				'title'  => 'Notes',
				'parent' => $task['id'],
			)
		);

		$this->assertSame(
			array( 'Fix the login' ),
			$this->find_titles(
				array(
					'inside' => $this->database_id,
					'where'  => array( self::condition( 'status', 'is_empty' ) ),
				)
			)
		);
	}

	/**
	 * Describing pages with people takes the same queries for two as for ten.
	 */
	public function test_finds_values_without_a_query_per_page(): void {
		global $wpdb;

		for ( $i = 0; $i < 10; $i++ ) {
			$this->create_task( "Task {$i}", array( 'owner' => self::factory()->user->create( array( 'role' => Roles::MEMBER ) ) ) );
		}

		$queries = array();
		foreach ( array( 2, 10 ) as $limit ) {
			wp_cache_flush();
			$before = $wpdb->num_queries;
			$input  = array(
				'inside'  => $this->database_id,
				'sort_by' => 'status',
				'limit'   => $limit,
			);
			$this->assertCount( $limit, $this->find_titles( $input ) );
			$queries[] = $wpdb->num_queries - $before;
		}

		$this->assertSame( $queries[0], $queries[1] );
	}

	/**
	 * The tree counts a database's pages, and lists them when asked inside it.
	 */
	public function test_tree_leaves_rows_to_the_database(): void {
		$this->create_task( 'Fix the login' );

		$tree = $this->run_ability( 'get-tree' );
		$this->assertSame( array( 'Tasks' ), array_column( $tree['pages'], 'title' ) );
		$this->assertTrue( $tree['pages'][0]['database'] );
		$this->assertSame( 1, $tree['pages'][0]['subpages'] );

		$inside = $this->run_ability( 'get-tree', array( 'inside' => $this->database_id ) );
		$this->assertSame( array( 'Fix the login' ), array_column( $inside['pages'], 'title' ) );
	}

	/**
	 * Viewers read and find values; Members and administrators also set them;
	 * nobody else does either.
	 *
	 * @dataProvider roles
	 *
	 * @param string $role      Role, or an empty string for logged-out visitors.
	 * @param bool   $can_read  Whether it reads.
	 * @param bool   $can_write Whether it writes.
	 */
	public function test_checks_roles( string $role, bool $can_read, bool $can_write ): void {
		$task = $this->create_task( 'Fix the login', array( 'status' => 'Done' ) );
		$this->sign_in( $role );

		$reads  = array(
			'get-page'   => array( 'id' => $this->database_id ),
			'find-pages' => array(
				'inside' => $this->database_id,
				'where'  => array( self::condition( 'status', 'is', 'Done' ) ),
			),
		);
		$writes = array(
			'create-page' => array(
				'title'  => 'New',
				'parent' => $this->database_id,
				'values' => array( 'status' => 'Done' ),
			),
			'update-page' => array(
				'id'     => $task['id'],
				'values' => array( 'status' => 'In progress' ),
			),
		);

		foreach ( $reads + $writes as $name => $input ) {
			$result = wp_get_ability( "tinta/{$name}" )->execute( $input );

			$this->assertSame( isset( $reads[ $name ] ) ? $can_read : $can_write, ! is_wp_error( $result ), $name );
		}

		$this->assertSame( $can_write ? 2 : 3, Values::read( $task['id'] )['status'] );
	}

	/**
	 * Roles and what they can do.
	 *
	 * @return array<string, array{string, bool, bool}>
	 */
	public static function roles(): array {
		return Abilities_Test::roles();
	}

	/**
	 * A mistake is refused with what's valid, and nothing is saved.
	 *
	 * @dataProvider mistakes
	 *
	 * @param array<string, mixed> $values  Values.
	 * @param string               $message Part of the message.
	 */
	public function test_refuses_values_that_do_not_fit( array $values, string $message ): void {
		$task   = $this->create_task( 'Fix the login', array( 'status' => 'Done' ) );
		$schema = Schema::get( $this->database_id );
		$inputs = array(
			'create-page' => array(
				'title'  => 'New',
				'parent' => $this->database_id,
			),
			'update-page' => array(
				'id'    => $task['id'],
				'title' => 'Changed',
			),
		);

		foreach ( $inputs as $name => $input ) {
			$result = wp_get_ability( "tinta/{$name}" )->execute( $input + array( 'values' => $values ) );

			$this->assertInstanceOf( WP_Error::class, $result, $name );
			$this->assertStringContainsString( $message, $result->get_error_message(), $name );
		}

		$this->assertSame( $schema, Schema::get( $this->database_id ) );
		$this->assertSame( array( 'Fix the login' ), $this->find_titles( array( 'inside' => $this->database_id ) ) );
		$this->assertSame( array( 'status' => 3 ), Values::read( $task['id'] ) );
	}

	/**
	 * Values and what their messages say.
	 *
	 * @return array<string, array{array<string, mixed>, string}>
	 */
	public static function mistakes(): array {
		return array(
			'a typo in an option' => array( array( 'status' => 'Dnoe' ), 'Not started, In progress, Done' ),
			'text in a date'      => array( array( 'due_date' => 'Friday' ), '2026-12-31' ),
			'unknown property'    => array( array( 'priority' => 'High' ), 'due_date (Due date)' ),
			'a name for a person' => array( array( 'owner' => array( 'Ana' ) ), 'IDs of people' ),
			'one of two values'   => array(
				array(
					'status' => 'In progress',
					'tags'   => array( 'UI' ),
				),
				'Docs, API',
			),
		);
	}

	/**
	 * Values, conditions and property sorts belong to databases.
	 */
	public function test_refuses_values_outside_databases(): void {
		$page_id = $this->run_ability( 'create-page', array( 'title' => 'Handbook' ) )['id'];
		$inputs  = array(
			array( 'tinta_not_in_database', 'create-page', array( 'title' => 'New' ) + array( 'values' => array( 'status' => 'Done' ) ) ),
			array( 'tinta_not_in_database', 'update-page', array( 'id' => $page_id ) + array( 'values' => array( 'status' => 'Done' ) ) ),
			array( 'tinta_not_a_database', 'find-pages', array( 'where' => array( self::condition( 'status', 'is', 'Done' ) ) ) ),
			array( 'tinta_not_a_database', 'find-pages', array( 'inside' => $page_id ) + array( 'sort_by' => 'status' ) ),
			array( 'tinta_invalid_property', 'find-pages', array( 'inside' => $this->database_id ) + array( 'sort_by' => 'priority' ) ),
			array( 'tinta_invalid_value', 'find-pages', array( 'inside' => $this->database_id ) + array( 'where' => array( self::condition( 'status', 'is', 'Open' ) ) ) ),
		);

		foreach ( $inputs as list( $code, $name, $input ) ) {
			$result = wp_get_ability( "tinta/{$name}" )->execute( $input );

			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( $code, $result->get_error_code() );
		}
	}

	/**
	 * Values stay while someone else has the page open for editing.
	 */
	public function test_respects_locks(): void {
		$task = $this->create_task( 'Fix the login', array( 'status' => 'Not started' ) );
		wp_set_post_lock( $task['id'] );
		$this->sign_in( Roles::MEMBER );

		$result = wp_get_ability( 'tinta/update-page' )->execute(
			array(
				'id'     => $task['id'],
				'values' => array( 'status' => 'Done' ),
			)
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'tinta_page_locked', $result->get_error_code() );
		$this->assertSame( 1, Values::read( $task['id'] )['status'] );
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
	 * Adds a page to the database.
	 *
	 * @param string               $title  Title.
	 * @param array<string, mixed> $values Values.
	 * @return array<string, mixed>
	 */
	private function create_task( string $title, array $values = array() ): array {
		return $this->run_ability(
			'create-page',
			array(
				'title'  => $title,
				'parent' => $this->database_id,
				'values' => $values,
			)
		);
	}

	/**
	 * Changes a page's values.
	 *
	 * @param int                  $page_id Page ID.
	 * @param array<string, mixed> $values  Values.
	 * @return array<string, mixed>
	 */
	private function update_values( int $page_id, array $values ): array {
		return $this->run_ability(
			'update-page',
			array(
				'id'     => $page_id,
				'values' => $values,
			)
		);
	}

	/**
	 * Titles of the pages found.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return string[]
	 */
	private function find_titles( array $input ): array {
		return array_column( $this->run_ability( 'find-pages', $input )['pages'], 'title' );
	}

	/**
	 * A condition on a property.
	 *
	 * @param string $property Property id.
	 * @param string $operator Operator.
	 * @param mixed  $value    Value.
	 * @return array<string, mixed>
	 */
	private static function condition( string $property, string $operator, mixed $value = '' ): array {
		return array(
			'property' => $property,
			'operator' => $operator,
			'value'    => $value,
		);
	}

	/**
	 * Runs an ability that should work.
	 *
	 * @param string               $name  Ability.
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>
	 */
	private function run_ability( string $name, array $input = array() ): array {
		$result = wp_get_ability( "tinta/{$name}" )->execute( $input );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );

		return $result;
	}
}
