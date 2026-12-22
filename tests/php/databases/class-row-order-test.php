<?php
/**
 * Tests for the order of a database's rows.
 *
 * @package Tinta
 */

namespace Tinta\Tests\Databases;

use Tinta\Databases\Schema;
use Tinta\Databases\Values;
use Tinta\Databases\Values_Index;
use Tinta\Roles\Roles;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * `wp/v2/tinta-docs` sorts a database's rows by title, position or property,
 * a page at a time, for workspace users only.
 *
 * @covers \Tinta\Databases\Row_Order
 */
final class Row_Order_Test extends WP_UnitTestCase {

	/**
	 * Database page.
	 *
	 * @var int
	 */
	private int $database_id;

	/**
	 * Signs in an administrator and creates a database with four rows, the
	 * last one without values.
	 */
	public function set_up(): void {
		parent::set_up();

		$ana  = $this->create_member( 'Ana' );
		$zeca = $this->create_member( 'Zeca' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->database_id = $this->create_page( 'Tasks' );
		Schema::save(
			$this->database_id,
			array(
				array(
					'name'    => 'Status',
					'type'    => 'status',
					'options' => array(
						array(
							'name'  => 'Shipped',
							'group' => 'done',
						),
						array(
							'name'  => 'Doing',
							'group' => 'in_progress',
						),
						array(
							'name'  => 'Backlog',
							'group' => 'to_do',
						),
					),
				),
				array(
					'name'    => 'Tags',
					'type'    => 'multi_select',
					'options' => array( array( 'name' => 'Urgent' ), array( 'name' => 'Docs' ), array( 'name' => 'API' ) ),
				),
				array(
					'name' => 'Owner',
					'type' => 'person',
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
					'name' => 'Reviewed',
					'type' => 'checkbox',
				),
				array(
					'name' => 'Notes',
					'type' => 'text',
				),
			)
		);

		$this->create_row(
			'Bravo',
			0,
			array(
				'status'   => 'Doing',
				'tags'     => array( 'API', 'Docs' ),
				'owner'    => array( $zeca ),
				'due'      => '2026-12-31',
				'estimate' => 10,
				'notes'    => 'pear',
			)
		);
		$this->create_row(
			'Alpha',
			1,
			array(
				'status'   => 'Shipped',
				'tags'     => array( 'API' ),
				'owner'    => array( $zeca, $ana ),
				'due'      => '2026-12-31T09:00',
				'estimate' => 9,
				'reviewed' => true,
				'notes'    => 'Apple',
			)
		);
		$this->create_row(
			'Delta',
			2,
			array(
				'status'   => 'Backlog',
				'tags'     => array( 'Urgent' ),
				'due'      => '2025-01-01',
				'estimate' => -1.5,
				'notes'    => 'zebra',
			)
		);
		$this->create_row( 'Charlie', 3 );
	}

	/**
	 * Rows sort by each type of property, both ways, those without a value last.
	 *
	 * @dataProvider sorts
	 *
	 * @param string   $property Property id.
	 * @param string   $order    Direction.
	 * @param string[] $expected Titles, in order.
	 */
	public function test_sorts_by_property( string $property, string $order, array $expected ): void {
		$response = $this->rows(
			array(
				'tinta_sort' => $property,
				'order'      => $order,
			)
		);

		$this->assertSame( $expected, $this->titles( $response ) );
		$this->assertSame( 4, $response->get_headers()['X-WP-Total'] );
	}

	/**
	 * Property, direction and the titles expected.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string[]}>
	 */
	public function sorts(): array {
		return array(
			'status, by group'     => array( 'status', 'asc', array( 'Delta', 'Bravo', 'Alpha', 'Charlie' ) ),
			'status, last first'   => array( 'status', 'desc', array( 'Alpha', 'Bravo', 'Delta', 'Charlie' ) ),
			'options, by place'    => array( 'tags', 'asc', array( 'Delta', 'Bravo', 'Alpha', 'Charlie' ) ),
			'people, by name'      => array( 'owner', 'asc', array( 'Alpha', 'Bravo', 'Delta', 'Charlie' ) ),
			'people, last first'   => array( 'owner', 'desc', array( 'Bravo', 'Alpha', 'Delta', 'Charlie' ) ),
			'dates, oldest first'  => array( 'due', 'asc', array( 'Delta', 'Bravo', 'Alpha', 'Charlie' ) ),
			'dates, newest first'  => array( 'due', 'desc', array( 'Alpha', 'Bravo', 'Delta', 'Charlie' ) ),
			'numbers'              => array( 'estimate', 'asc', array( 'Delta', 'Alpha', 'Bravo', 'Charlie' ) ),
			'checkbox'             => array( 'reviewed', 'asc', array( 'Bravo', 'Delta', 'Charlie', 'Alpha' ) ),
			'checkbox, checked up' => array( 'reviewed', 'desc', array( 'Alpha', 'Bravo', 'Delta', 'Charlie' ) ),
			'text, in any case'    => array( 'notes', 'asc', array( 'Alpha', 'Bravo', 'Delta', 'Charlie' ) ),
		);
	}

	/**
	 * Without a property, rows go by position or title.
	 */
	public function test_sorts_by_position_and_title(): void {
		$this->assertSame( array( 'Bravo', 'Alpha', 'Delta', 'Charlie' ), $this->titles( $this->rows() ) );

		$by_title = array(
			'orderby' => 'title',
			'order'   => 'desc',
		);
		$this->assertSame( array( 'Delta', 'Charlie', 'Bravo', 'Alpha' ), $this->titles( $this->rows( $by_title ) ) );
	}

	/**
	 * Pages of rows that tie never repeat or skip one.
	 */
	public function test_pages_keep_ties_in_order(): void {
		for ( $i = 0; $i < 6; $i++ ) {
			$this->create_row( 'Same', 9, array( 'estimate' => 5 ) );
		}

		foreach ( array( array(), array( 'orderby' => 'title' ), array( 'tinta_sort' => 'estimate' ) ) as $sort ) {
			$ids = array();
			for ( $page = 1; $page <= 5; $page++ ) {
				$response = $this->rows(
					$sort + array(
						'per_page' => 2,
						'page'     => $page,
					)
				);
				array_push( $ids, ...array_column( $response->get_data(), 'id' ) );
			}

			$this->assertCount( 10, array_unique( $ids ) );
			$this->assertSame( 5, $response->get_headers()['X-WP-TotalPages'] );
		}
	}

	/**
	 * Rows the index doesn't have yet stay in the list, after the others.
	 */
	public function test_keeps_rows_the_index_lacks(): void {
		global $wpdb;

		$wpdb->delete( Values_Index::table(), array( 'post_id' => $this->id_of( 'Delta' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Drops a row from the index under test.

		$this->assertSame( array( 'Alpha', 'Bravo', 'Delta', 'Charlie' ), $this->titles( $this->rows( array( 'tinta_sort' => 'estimate' ) ) ) );
	}

	/**
	 * A property the database doesn't have is refused, and so is a sort
	 * without a single database.
	 */
	public function test_refuses_unknown_properties(): void {
		$this->assertSame( 400, $this->rows( array( 'tinta_sort' => 'priority' ) )->get_status() );

		$two_parents = array(
			'tinta_sort' => 'due',
			'parent'     => array( $this->database_id, 1 ),
		);
		$this->assertSame( 400, $this->rows( $two_parents )->get_status() );
	}

	/**
	 * Viewers and Members sort rows and read their values.
	 *
	 * @dataProvider workspace_roles
	 *
	 * @param string $role    Role.
	 * @param string $context REST context.
	 */
	public function test_workspace_roles_read_rows( string $role, string $context ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );

		$response = $this->rows(
			array(
				'tinta_sort' => 'estimate',
				'context'    => $context,
				'_fields'    => 'id,title,meta',
			)
		);

		$this->assertSame( array( 'Delta', 'Alpha', 'Bravo', 'Charlie' ), $this->titles( $response ) );
		$this->assertSame( -1.5, ( (array) $response->get_data()[0]['meta'][ Values::META ] )['estimate'] );
	}

	/**
	 * Workspace roles, with the context the workspace reads rows in.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public function workspace_roles(): array {
		return array(
			'Viewer' => array( Roles::VIEWER, 'view' ),
			'Member' => array( Roles::MEMBER, 'edit' ),
		);
	}

	/**
	 * Everyone else gets the same answer whether or not the property exists.
	 */
	public function test_tells_outsiders_nothing(): void {
		foreach ( array( 0, self::factory()->user->create( array( 'role' => 'author' ) ) ) as $user_id ) {
			wp_set_current_user( $user_id );

			foreach ( array( 'private', 'publish' ) as $status ) {
				$known   = $this->rows( array( 'tinta_sort' => 'due' ) + array( 'status' => $status ) );
				$unknown = $this->rows( array( 'tinta_sort' => 'priority' ) + array( 'status' => $status ) );

				$this->assertSame( $known->get_status(), $unknown->get_status() );
				$this->assertSame( $known->get_data(), $unknown->get_data() );
				$this->assertStringNotContainsString( 'Bravo', (string) wp_json_encode( $known->get_data() ) );
			}
		}
	}

	/**
	 * Asks for the database's rows.
	 *
	 * @param array<string, mixed> $params Parameters over the defaults.
	 */
	private function rows( array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/wp/v2/tinta-docs' );
		$request->set_query_params(
			$params + array(
				'parent'  => $this->database_id,
				'status'  => 'private',
				'orderby' => 'menu_order',
				'order'   => 'asc',
			)
		);

		return rest_do_request( $request );
	}

	/**
	 * Titles in a response, in order.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return string[]
	 */
	private function titles( WP_REST_Response $response ): array {
		return array_map( static fn( array $row ): string => $row['title']['rendered'], $response->get_data() );
	}

	/**
	 * ID of the row with a title.
	 *
	 * @param string $title Title.
	 */
	private function id_of( string $title ): int {
		return (int) array_column( $this->rows()->get_data(), 'id' )[ array_search( $title, $this->titles( $this->rows() ), true ) ];
	}

	/**
	 * Creates a Member.
	 *
	 * @param string $name Display name.
	 */
	private function create_member( string $name ): int {
		return self::factory()->user->create(
			array(
				'role'         => Roles::MEMBER,
				'display_name' => $name,
			)
		);
	}

	/**
	 * Creates a row with values.
	 *
	 * @param string               $title    Title.
	 * @param int                  $position Position.
	 * @param array<string, mixed> $values   Values.
	 */
	private function create_row( string $title, int $position, array $values = array() ): void {
		$row_id = $this->create_page( $title, $this->database_id, $position );

		$this->assertIsArray( Values::update( $row_id, $values ) );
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
