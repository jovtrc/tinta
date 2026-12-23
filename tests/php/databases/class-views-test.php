<?php
/**
 * Tests for a database's saved views.
 *
 * @package Tinta
 */

namespace Tinta\Tests\Databases;

use Tinta\Databases\Schema;
use Tinta\Databases\Views;
use Tinta\Roles\Roles;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Views are saved one by one through the database's page, checked, and read
 * by everyone in the workspace.
 *
 * @covers \Tinta\Databases\Views
 */
final class Views_Test extends WP_UnitTestCase {

	private const OPEN = array(
		'name'    => 'Open',
		'layout'  => 'table',
		'filters' => array(
			array(
				'property' => 'status',
				'operator' => 'is_not',
				'value'    => array( 3 ),
			),
			array(
				'property' => 'due',
				'operator' => 'on_or_before',
				'value'    => array( 'this_week' ),
			),
			array(
				'property' => 'owner',
				'operator' => 'is',
				'value'    => array( 'me' ),
			),
		),
		'sort'    => array(
			'by'    => 'due',
			'order' => 'asc',
		),
	);

	/**
	 * Database page.
	 *
	 * @var int
	 */
	private int $database_id;

	/**
	 * Signs in a Member and creates a database.
	 */
	public function set_up(): void {
		parent::set_up();

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MEMBER ) ) );
		$this->database_id = $this->create_page();
		Schema::save( $this->database_id, self::properties() );
	}

	/**
	 * A view reads as it was saved; one with a name alone shows every page.
	 */
	public function test_saves_views(): void {
		$response = $this->save( array( 'open' => self::OPEN ) );
		$this->assertSame( 200, $response->get_status() );

		$views = $this->views( $this->save( array( 'all' => array( 'name' => " Under <1h,\n 100%25 " ) ) ) );
		$this->assertSame( array( 'open', 'all' ), array_keys( $views ) );
		$this->assertSame( self::OPEN, $views['open'] );
		$this->assertSame(
			array(
				'name'    => 'Under <1h, 100%25',
				'layout'  => 'table',
				'filters' => array(),
			),
			$views['all']
		);
	}

	/**
	 * Options go by name too, and are kept by id.
	 */
	public function test_keeps_ids(): void {
		$view                        = self::OPEN;
		$view['filters'][0]['value'] = 'done';

		$this->assertSame( self::OPEN, $this->views( $this->save( array( 'open' => $view ) ) )['open'] );
	}

	/**
	 * A board keeps the property its columns come from; a table has none.
	 */
	public function test_saves_boards(): void {
		$board = array(
			'name'     => 'Board',
			'layout'   => 'board',
			'group_by' => 'status',
		);

		$views = $this->views(
			$this->save(
				array(
					'board' => $board,
					'table' => array( 'layout' => 'table' ) + $board,
				)
			)
		);
		$this->assertSame( $board + array( 'filters' => array() ), array_merge( $board, $views['board'] ) );
		$this->assertArrayNotHasKey( 'group_by', $views['table'] );
	}

	/**
	 * A write changes only the views it sends, and null deletes one.
	 */
	public function test_changes_one_view_at_a_time(): void {
		$this->save( array( 'open' => self::OPEN ) );
		$this->save( array( 'all' => array( 'name' => 'All' ) ) );

		$renamed = $this->views( $this->save( array( 'open' => array( 'name' => 'To do' ) + self::OPEN ) ) );
		$this->assertSame( array( 'To do', 'All' ), array_column( $renamed, 'name' ) );

		$this->assertSame( array( 'all' ), array_keys( $this->views( $this->save( array( 'open' => null ) ) ) ) );
	}

	/**
	 * Views stay as they are when the properties change, and don't get in the
	 * way of other changes to the page, even sent back whole.
	 */
	public function test_outlives_its_properties(): void {
		$this->save( array( 'open' => self::OPEN ) );
		Schema::save( $this->database_id, array() );

		$response = $this->request( 'POST', array( 'meta' => $this->request( 'GET' )->get_data()['meta'] ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 'open' => self::OPEN ), $this->views( $response ) );
	}

	/**
	 * Pages without views get an empty object, and saving one doesn't add the meta.
	 */
	public function test_leaves_other_pages_alone(): void {
		$page_id = $this->create_page();
		$request = new WP_REST_Request( 'POST', "/wp/v2/tinta-docs/{$page_id}" );
		$request->set_body_params( array( 'meta' => array( Views::META => array() ) ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( '{}', wp_json_encode( $response->get_data()['meta'][ Views::META ] ) );
		$this->assertFalse( metadata_exists( 'post', $page_id, Views::META ) );
	}

	/**
	 * What doesn't fit is refused, and nothing is saved.
	 *
	 * @dataProvider mistakes
	 *
	 * @param array<string, mixed> $changes Changes to a view that works.
	 * @param string               $id      View id.
	 */
	public function test_refuses_mistakes( array $changes, string $id = 'open' ): void {
		$response = $this->save( array( $id => $changes + self::OPEN ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( array(), Views::read( $this->database_id ) );
	}

	/**
	 * Changes that make a view wrong.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1?: string}>
	 */
	public static function mistakes(): array {
		$filter = static fn( string $property, mixed $value ): array => array(
			'filters' => array(
				array(
					'property' => $property,
					'operator' => 'is',
					'value'    => $value,
				),
			),
		);

		return array(
			'no name'            => array( array( 'name' => ' ' ) ),
			'unknown layout'     => array( array( 'layout' => 'gallery' ) ),
			'board of nothing'   => array( array( 'layout' => 'board' ) ),
			'board by a date'    => array(
				array(
					'layout'   => 'board',
					'group_by' => 'due',
				),
			),
			'unknown property'   => array( $filter( 'priority', 'High' ) ),
			'unknown option'     => array( $filter( 'status', 9 ) ),
			'no value'           => array( $filter( 'status', array() ) ),
			'sort by nothing'    => array(
				array(
					'sort' => array(
						'by'    => 'priority',
						'order' => 'asc',
					),
				),
			),
			'a number for an id' => array( array(), '12' ),
		);
	}

	/**
	 * Only databases have views.
	 */
	public function test_refuses_views_of_other_pages(): void {
		$this->database_id = $this->create_page();

		$this->assertSame( 400, $this->save( array( 'open' => self::OPEN ) )->get_status() );
	}

	/**
	 * Viewers read views and don't change them; nobody else does either.
	 */
	public function test_checks_roles(): void {
		$this->save( array( 'open' => self::OPEN ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::VIEWER ) ) );
		$this->assertSame( array( 'open' => self::OPEN ), $this->views( $this->request( 'GET' ) ) );
		$this->assertSame( 403, $this->save( array( 'open' => null ) )->get_status() );

		foreach ( array( 0, self::factory()->user->create( array( 'role' => 'editor' ) ) ) as $user_id ) {
			wp_set_current_user( $user_id );
			$this->assertGreaterThanOrEqual( 401, $this->request( 'GET' )->get_status() );
			$this->assertGreaterThanOrEqual( 401, $this->save( array( 'open' => null ) )->get_status() );
		}

		$this->assertSame( array( 'open' => self::OPEN ), Views::read( $this->database_id ) );
	}

	/**
	 * Saves views through the database's page.
	 *
	 * @param array<string, mixed> $views Views by id.
	 */
	private function save( array $views ): WP_REST_Response {
		return $this->request( 'POST', array( 'meta' => array( Views::META => $views ) ) );
	}

	/**
	 * Reads or changes the database's page.
	 *
	 * @param string               $method HTTP method.
	 * @param array<string, mixed> $body   Changes.
	 */
	private function request( string $method, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, "/wp/v2/tinta-docs/{$this->database_id}" );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );

		return rest_do_request( $request );
	}

	/**
	 * The views in a response.
	 *
	 * @param WP_REST_Response $response Response.
	 * @return array<string, mixed>
	 */
	private function views( WP_REST_Response $response ): array {
		return (array) $response->get_data()['meta'][ Views::META ];
	}

	/**
	 * The database's properties.
	 *
	 * @return array<int, array<string, string>>
	 */
	private static function properties(): array {
		return array(
			array(
				'name' => 'Status',
				'type' => 'status',
			),
			array(
				'name' => 'Owner',
				'type' => 'person',
			),
			array(
				'name' => 'Due',
				'type' => 'date',
			),
		);
	}

	/**
	 * Creates a private page.
	 */
	private function create_page(): int {
		return self::factory()->post->create(
			array(
				'post_type'   => 'tinta_doc',
				'post_status' => 'private',
			)
		);
	}
}
