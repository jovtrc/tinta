<?php
/**
 * Tests for the filters on a database's rows.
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
 * `wp/v2/tinta-docs` finds a database's rows by their values, with the total,
 * for workspace users only.
 *
 * @covers \Tinta\Databases\Row_Filter
 */
final class Row_Filter_Test extends WP_UnitTestCase {

	/**
	 * Database page.
	 *
	 * @var int
	 */
	private int $database_id;

	/**
	 * People, by name.
	 *
	 * @var array<string, int>
	 */
	private array $people;

	/**
	 * Signs in an administrator and creates a database with four rows, the
	 * last one without values.
	 */
	public function set_up(): void {
		parent::set_up();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->people = array(
			'Ana'  => self::factory()->user->create( array( 'role' => Roles::MEMBER ) ),
			'Zeca' => self::factory()->user->create( array( 'role' => Roles::MEMBER ) ),
		);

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
			'Alpha',
			array(
				'status'   => 'Not started',
				'tags'     => array( 'Urgent', 'API' ),
				'owner'    => array( $this->people['Ana'] ),
				'due'      => '2026-12-30',
				'estimate' => 0.1,
				'notes'    => str_repeat( 'Lorem ipsum ', 100 ) . '100% sure',
			)
		);
		$this->create_row(
			'Bravo',
			array(
				'status'   => 'In progress',
				'tags'     => array( 'API' ),
				'owner'    => array( $this->people['Ana'], $this->people['Zeca'] ),
				'due'      => '2026-12-31T14:30',
				'estimate' => 3,
				'reviewed' => true,
				'notes'    => 'Ask Ana <in%20person>',
			)
		);
		$this->create_row(
			'Charlie',
			array(
				'status'   => 'Done',
				'due'      => '2027-01-01',
				'estimate' => -2,
				'notes'    => '42',
			)
		);
		$this->create_row( 'Delta' );
	}

	/**
	 * Each operator finds its rows, and counts them.
	 *
	 * @dataProvider filters
	 *
	 * @param array<int, array{0: string, 1: string, 2?: mixed}> $conditions Property, operator and value of each condition; people by name.
	 * @param string[]                                           $expected   Titles expected.
	 */
	public function test_filters( array $conditions, array $expected ): void {
		$response = $this->rows( ...$conditions );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $expected, $this->titles( $response ) );
		$this->assertSame( count( $expected ), $response->get_headers()['X-WP-Total'] );
	}

	/**
	 * Conditions and the titles they find.
	 *
	 * @return array<string, array{0: array<int, array{0: string, 1: string, 2?: mixed}>, 1: string[]}>
	 */
	public static function filters(): array {
		return array(
			'an option by name'        => array( array( array( 'status', 'is', 'done' ) ), array( 'Charlie' ) ),
			'an option by id'          => array( array( array( 'status', 'is', '3' ) ), array( 'Charlie' ) ),
			'any of some options'      => array( array( array( 'status', 'is', array( 'Not started', 'In progress' ) ) ), array( 'Alpha', 'Bravo' ) ),
			'not an option, nor empty' => array( array( array( 'status', 'is_not', 'Done' ), array( 'status', 'is_not_empty' ) ), array( 'Alpha', 'Bravo' ) ),
			'not an option'            => array( array( array( 'status', 'is_not', 'Done' ) ), array( 'Alpha', 'Bravo', 'Delta' ) ),
			'one of a row’s options'   => array( array( array( 'tags', 'is', 'API' ) ), array( 'Alpha', 'Bravo' ) ),
			'all of some options'      => array( array( array( 'tags', 'is', 'API' ), array( 'tags', 'is', 'Urgent' ) ), array( 'Alpha' ) ),
			'none of a row’s options'  => array( array( array( 'tags', 'is_not', 'Urgent' ) ), array( 'Bravo', 'Charlie', 'Delta' ) ),
			'no options'               => array( array( array( 'tags', 'is_empty' ) ), array( 'Charlie', 'Delta' ) ),
			'a person'                 => array( array( array( 'owner', 'is', 'Zeca' ) ), array( 'Bravo' ) ),
			'not a person'             => array( array( array( 'owner', 'is_not', 'Ana' ) ), array( 'Charlie', 'Delta' ) ),
			'a day, at any time'       => array( array( array( 'due', 'is', '2026-12-31' ) ), array( 'Bravo' ) ),
			'a time'                   => array( array( array( 'due', 'is', '2026-12-31T14:00' ) ), array() ),
			'before a day'             => array( array( array( 'due', 'before', '2026-12-31' ) ), array( 'Alpha' ) ),
			'up to a day'              => array( array( array( 'due', 'on_or_before', '2026-12-31' ) ), array( 'Alpha', 'Bravo' ) ),
			'after a day'              => array( array( array( 'due', 'after', '2026-12-31' ) ), array( 'Charlie' ) ),
			'from a day'               => array( array( array( 'due', 'on_or_after', '2026-12-31' ) ), array( 'Bravo', 'Charlie' ) ),
			'between days'             => array( array( array( 'due', 'on_or_after', '2026-12-31' ), array( 'due', 'before', '2027-01-01' ) ), array( 'Bravo' ) ),
			'a number'                 => array( array( array( 'estimate', 'is', '0.1' ) ), array( 'Alpha' ) ),
			'less than a number'       => array( array( array( 'estimate', 'less_than', 0.1 ) ), array( 'Charlie' ) ),
			'a number at most'         => array( array( array( 'estimate', 'at_most', 0.1 ) ), array( 'Alpha', 'Charlie' ) ),
			'greater than a number'    => array( array( array( 'estimate', 'greater_than', -2 ) ), array( 'Alpha', 'Bravo' ) ),
			'a number at least'        => array( array( array( 'estimate', 'at_least', 3 ) ), array( 'Bravo' ) ),
			'checked'                  => array( array( array( 'reviewed', 'is', 'true' ) ), array( 'Bravo' ) ),
			'not checked'              => array( array( array( 'reviewed', 'is', false ) ), array( 'Alpha', 'Charlie', 'Delta' ) ),
			'text'                     => array( array( array( 'notes', 'is', 'ask ana <in%20person>' ) ), array( 'Bravo' ) ),
			'what looks like a tag'    => array( array( array( 'notes', 'contains', '<in%20' ) ), array( 'Bravo' ) ),
			'text that is a number'    => array( array( array( 'notes', 'is', 42 ) ), array( 'Charlie' ) ),
			'text far into a long one' => array( array( array( 'notes', 'contains', '100%' ) ), array( 'Alpha' ) ),
			'a wildcard as it is'      => array( array( array( 'notes', 'contains', '0%' ) ), array( 'Alpha' ) ),
			'text without some text'   => array( array( array( 'notes', 'does_not_contain', 'ana' ) ), array( 'Alpha', 'Charlie', 'Delta' ) ),
			'conditions nothing meets' => array( array( array( 'status', 'is', 'Done' ), array( 'reviewed', 'is', true ) ), array() ),
		);
	}

	/**
	 * "Me" is whoever asks, so one filter works for everyone.
	 */
	public function test_filters_by_me(): void {
		foreach ( array(
			'Ana'  => array( 'Alpha', 'Bravo' ),
			'Zeca' => array( 'Bravo' ),
		) as $name => $titles ) {
			wp_set_current_user( $this->people[ $name ] );

			$response = $this->request( array( 'tinta_filter' => array( self::condition( 'owner', 'is', 'me' ) ) ) );
			$this->assertSame( $titles, $this->titles( $response ) );
		}
	}

	/**
	 * Relative dates count from today, on the site's calendar.
	 */
	public function test_filters_by_relative_dates(): void {
		update_option( 'timezone_string', 'Pacific/Auckland' );
		$rows = array_column( $this->request()->get_data(), 'id' );
		$day  = static fn( string $offset ): string => current_datetime()->modify( $offset )->format( 'Y-m-d' );
		Values::update( $rows[0], array( 'due' => $day( '-1 day' ) ) );
		Values::update( $rows[1], array( 'due' => $day( 'today' ) . 'T23:30' ) );
		Values::update( $rows[2], array( 'due' => $day( '+40 days' ) ) );

		$this->assertSame( array( 'Bravo' ), $this->titles( $this->rows( array( 'due', 'is', 'today' ) ) ) );
		$this->assertSame( array( 'Alpha' ), $this->titles( $this->rows( array( 'due', 'before', 'today' ) ) ) );
		$this->assertSame( array( 'Charlie' ), $this->titles( $this->rows( array( 'due', 'after', 'next_week' ) ) ) );
		$this->assertSame( array( 'Alpha', 'Bravo' ), $this->titles( $this->rows( array( 'due', 'on_or_before', 'this_week' ) ) ) );
	}

	/**
	 * A filter goes with a sort, a page at a time.
	 */
	public function test_filters_and_sorts(): void {
		$response = $this->request(
			array(
				'tinta_filter' => array( self::condition( 'status', 'is_not_empty' ) ),
				'tinta_sort'   => 'estimate',
				'per_page'     => 2,
			)
		);

		$this->assertSame( array( 'Charlie', 'Alpha' ), $this->titles( $response ) );
		$this->assertSame( 3, $response->get_headers()['X-WP-Total'] );
	}

	/**
	 * What a change leaves out of the filter goes at once.
	 */
	public function test_follows_changes(): void {
		$open = array( 'status', 'is_not', 'Done' );
		$this->assertContains( 'Alpha', $this->titles( $this->rows( $open ) ) );

		$rows = array_column( $this->request()->get_data(), 'id' );
		Values::update( $rows[0], array( 'status' => 'Done' ) );
		wp_trash_post( $rows[1] );

		$this->assertSame( array( 'Delta' ), $this->titles( $this->rows( $open ) ) );
	}

	/**
	 * Conditions that don't fit are refused, with what would.
	 *
	 * @dataProvider mistakes
	 *
	 * @param array<string, mixed> $condition Condition.
	 * @param string               $message   Part of the message.
	 */
	public function test_refuses_mistakes( array $condition, string $message ): void {
		$response = $this->request( array( 'tinta_filter' => array( $condition ) ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertStringContainsString( $message, $response->get_data()['data']['params']['tinta_filter'] );
	}

	/**
	 * Conditions and what their messages say.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public static function mistakes(): array {
		return array(
			'unknown property'      => array( self::condition( 'priority', 'is', 'High' ), 'status (Status)' ),
			'unknown option'        => array( self::condition( 'status', 'is', 'Finished' ), 'Not started, In progress, Done' ),
			'one unknown in a list' => array( self::condition( 'tags', 'is', array( 'API', 'UI' ) ), 'Urgent, Docs, API' ),
			'operator of another'   => array( self::condition( 'status', 'before', 'Done' ), 'is, is_not, is_empty, is_not_empty' ),
			'unknown operator'      => array( self::condition( 'status', 'like', 'Done' ), 'operator' ),
			'text in a date'        => array( self::condition( 'due', 'before', 'soon' ), '2026-12-31' ),
			'text in a number'      => array( self::condition( 'estimate', 'is', 'lots' ), 'a number' ),
			'a name for a person'   => array( self::condition( 'owner', 'is', 'Maria' ), 'IDs of people' ),
			'text in a checkbox'    => array( self::condition( 'reviewed', 'is', 'maybe' ), 'true or false' ),
			'no value'              => array( self::condition( 'due', 'before' ), 'needs a value' ),
			'an empty value'        => array( self::condition( 'status', 'is', '' ), 'needs a value' ),
			'no operator'           => array( array( 'property' => 'status' ), 'operator' ),
		);
	}

	/**
	 * A filter needs a single database whose rows are all in the index.
	 */
	public function test_needs_a_ready_database(): void {
		$filter = array( 'tinta_filter' => array( self::condition( 'status', 'is', 'Done' ) ) );

		$this->assertSame( 400, $this->request( $filter + array( 'parent' => array( $this->database_id, 1 ) ) )->get_status() );
		$this->assertSame( 400, $this->request( $filter + array( 'parent' => $this->create_page( 'Handbook' ) ) )->get_status() );

		$state            = get_option( Values_Index::STATE_OPTION );
		$state['pending'] = array( $this->database_id => 0 );
		update_option( Values_Index::STATE_OPTION, $state );

		$response = $this->request( $filter );
		$this->assertSame( 400, $response->get_status() );
		$this->assertStringContainsString( 'still being built', $response->get_data()['data']['params']['tinta_filter'] );
	}

	/**
	 * Viewers filter rows too; everyone else gets the same answer whether or
	 * not the property exists.
	 */
	public function test_checks_roles(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::VIEWER ) ) );
		$this->assertSame( array( 'Charlie' ), $this->titles( $this->rows( array( 'status', 'is', 'Done' ) ) ) );

		foreach ( array( 0, self::factory()->user->create( array( 'role' => 'author' ) ) ) as $user_id ) {
			wp_set_current_user( $user_id );

			foreach ( array( 'private', 'publish' ) as $status ) {
				$known   = $this->request(
					array(
						'status'       => $status,
						'tinta_filter' => array( self::condition( 'status', 'is', 'Done' ) ),
					)
				);
				$unknown = $this->request(
					array(
						'status'       => $status,
						'tinta_filter' => array( self::condition( 'priority', 'is', 'Done' ) ),
					)
				);

				$this->assertSame( $known->get_status(), $unknown->get_status() );
				$this->assertSame( $known->get_data(), $unknown->get_data() );
				$this->assertStringNotContainsString( 'Charlie', (string) wp_json_encode( $known->get_data() ) );
			}
		}
	}

	/**
	 * Asks for the rows meeting some conditions.
	 *
	 * @param array{0: string, 1: string, 2?: mixed} ...$conditions Property, operator and value; people by name.
	 */
	private function rows( array ...$conditions ): WP_REST_Response {
		return $this->request(
			array(
				'tinta_filter' => array_map(
					fn( array $condition ): array => self::condition( $condition[0], $condition[1], 'owner' === $condition[0] ? $this->people[ $condition[2] ] : ( $condition[2] ?? null ) ),
					$conditions
				),
			)
		);
	}

	/**
	 * Asks for the database's rows.
	 *
	 * @param array<string, mixed> $params Parameters over the defaults.
	 */
	private function request( array $params = array() ): WP_REST_Response {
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
	 * A condition, as REST takes it.
	 *
	 * @param string $property Property id.
	 * @param string $operator Operator.
	 * @param mixed  $value    Value; null leaves it out.
	 * @return array<string, mixed>
	 */
	private static function condition( string $property, string $operator, mixed $value = null ): array {
		$condition = array(
			'property' => $property,
			'operator' => $operator,
		);

		return null === $value ? $condition : $condition + array( 'value' => $value );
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
	 * Creates a row with values.
	 *
	 * @param string               $title  Title.
	 * @param array<string, mixed> $values Values.
	 */
	private function create_row( string $title, array $values = array() ): void {
		$this->assertIsArray( Values::update( $this->create_page( $title, $this->database_id ), $values ) );
	}

	/**
	 * Creates a page.
	 *
	 * @param string $title     Title.
	 * @param int    $parent_id Parent page.
	 */
	private function create_page( string $title, int $parent_id = 0 ): int {
		return self::factory()->post->create(
			array(
				'post_type'   => 'tinta_doc',
				'post_status' => 'private',
				'post_title'  => $title,
				'post_parent' => $parent_id,
			)
		);
	}
}
