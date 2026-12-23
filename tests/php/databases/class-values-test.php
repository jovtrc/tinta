<?php
/**
 * Tests for a row's property values.
 *
 * @package Tinta
 */

namespace Tinta\Tests\Databases;

use Tinta\Databases\Schema;
use Tinta\Databases\Values;
use Tinta\Roles\Roles;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Values are checked against their property, kept in canonical form, and
 * read by the type their property has now.
 *
 * @covers \Tinta\Databases\Values
 */
final class Values_Test extends WP_UnitTestCase {

	/**
	 * Database page.
	 *
	 * @var int
	 */
	private int $database_id;

	/**
	 * Signs in an administrator and creates a database with every type.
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
					'name'    => 'Kind',
					'type'    => 'select',
					'options' => array( array( 'name' => 'Bug' ), array( 'name' => 'Idea' ) ),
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
	 * Each type takes its values in a few forms and keeps one.
	 */
	public function test_keeps_values_in_canonical_form(): void {
		$member = self::factory()->user->create( array( 'role' => Roles::MEMBER ) );

		$this->assertSame(
			array(
				'status'   => 2,
				'kind'     => 4,
				'tags'     => array( 7, 6 ),
				'owner'    => array( $member ),
				'due'      => '2026-12-31T14:30',
				'estimate' => 3.5,
				'urgent'   => false,
				'notes'    => "Ship\nit",
			),
			$this->check(
				array(
					'status'   => ' in PROGRESS ',
					'kind'     => 4,
					'tags'     => array( 'API', 6, 'docs' ),
					'owner'    => $member,
					'due'      => '2026-12-31T14:30',
					'estimate' => '3.5',
					'urgent'   => false,
					'notes'    => " Ship\nit ",
				)
			)
		);
		$this->assertSame(
			array(
				'tags'  => null,
				'due'   => '2027-02-28',
				'notes' => null,
			),
			$this->check(
				array(
					'tags'  => array(),
					'due'   => '2027-02-28',
					'notes' => '   ',
				)
			)
		);
	}

	/**
	 * Text stays as typed, through REST and through PHP: it isn't HTML, so
	 * what looks like a tag, an entity or an encoded character is just text.
	 *
	 * @dataProvider typed_text
	 *
	 * @param string $text Text typed.
	 */
	public function test_keeps_text_as_typed( string $text ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MEMBER ) ) );
		$row_id = $this->create_page( 'Row', $this->database_id );

		$response = $this->rest( 'POST', "/wp/v2/tinta-docs/{$row_id}", array( 'meta' => array( Values::META => array( 'notes' => $text ) ) ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $text, ( (array) $response->get_data()['meta'][ Values::META ] )['notes'] );
		$this->assertSame( $text, Values::read( $row_id )['notes'] );

		$this->assertNotWPError( Values::update( $row_id, array( 'notes' => null ) ) );
		$this->assertNotWPError( Values::update( $row_id, array( 'notes' => $text ) ) );
		$this->assertSame( $text, Values::read( $row_id )['notes'] );
	}

	/**
	 * Text that isn't HTML, though it may look like it.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function typed_text(): array {
		return array(
			'a placeholder'       => array( 'Videos/<channel>/<type>' ),
			'less than'           => array( 'a < b, and b <3' ),
			'markup'              => array( '<b>Ship</b> it <script>alert( 1 )</script>' ),
			'an entity'           => array( 'Q&amp;A &lt;live&gt;' ),
			'encoded characters'  => array( 'https://example.org/a%20b?c=%C3%A9' ),
			'backslashes, quotes' => array( 'C:\\new "it\'s"' ),
			'lines and spaces'    => array( "One  two\n\n\tthree" ),
			'a joined emoji'      => array( '👨‍👩‍👧 family' ),
		);
	}

	/**
	 * A value that doesn't fit is refused, and the message says what would.
	 *
	 * @dataProvider invalid_values
	 *
	 * @param array<string, mixed> $values  Values sent.
	 * @param string               $message Part of the message.
	 */
	public function test_refuses_values_that_dont_fit( array $values, string $message ): void {
		$result = Values::check( $this->database_id, $values );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertStringContainsString( $message, $result->get_error_message() );
		$this->assertSame( 400, $result->get_error_data()['status'] );
	}

	/**
	 * Values that don't fit, and what the message says.
	 *
	 * @return array<string, array{0: array<string, mixed>, 1: string}>
	 */
	public static function invalid_values(): array {
		return array(
			'unknown option'   => array( array( 'status' => 'Blocked' ), '“Blocked” isn’t an option of Status. Options: Not started, In progress, Done.' ),
			'option elsewhere' => array( array( 'kind' => 1 ), '“1” isn’t an option of Kind. Options: Bug, Idea.' ),
			'one bad tag'      => array( array( 'tags' => array( 'Docs', 'Typo' ) ), '“Typo” isn’t an option of Tags.' ),
			'unknown person'   => array( array( 'owner' => array( 999999 ) ), 'Owner takes the IDs of people who can edit pages, and 999999 isn’t one.' ),
			'person by email'  => array( array( 'owner' => 'someone@example.com' ), 'Owner takes the IDs of people who can edit pages' ),
			'other date'       => array( array( 'due' => '31/12/2026' ), 'Due takes a date like 2026-12-31' ),
			'no such day'      => array( array( 'due' => '2026-02-30' ), 'Due takes a date like 2026-12-31' ),
			'no such hour'     => array( array( 'due' => '2026-02-03T24:00' ), 'Due takes a date like 2026-12-31' ),
			'not a number'     => array( array( 'estimate' => 'three' ), 'Estimate takes a number.' ),
			'not a boolean'    => array( array( 'urgent' => 'yes' ), 'Urgent takes true or false.' ),
			'not text'         => array( array( 'notes' => array( 'a' ) ), 'Notes takes text.' ),
			'too much text'    => array( array( 'notes' => str_repeat( 'a', 2001 ) ), 'Notes takes up to 2000 characters.' ),
			'unknown property' => array( array( 'priority' => 1 ), 'This database has no property “priority”. Its properties: status (Status), kind (Kind),' ),
		);
	}

	/**
	 * Only people who can edit pages can be set: not Viewers, nor people
	 * without a Tinta role.
	 */
	public function test_takes_only_people_who_edit_pages(): void {
		$subscriber = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$viewer     = self::factory()->user->create( array( 'role' => Roles::VIEWER ) );
		$member     = self::factory()->user->create( array( 'role' => Roles::MEMBER ) );

		$this->assertInstanceOf( WP_Error::class, Values::check( $this->database_id, array( 'owner' => array( $subscriber ) ) ) );
		$this->assertInstanceOf( WP_Error::class, Values::check( $this->database_id, array( 'owner' => array( $viewer ) ) ) );
		$this->assertSame( array( 'owner' => array( $member ) ), Values::check( $this->database_id, array( 'owner' => array( $member ) ) ) );
	}

	/**
	 * Only pages in a database have values.
	 */
	public function test_needs_a_database(): void {
		$page_id = $this->create_page( 'Handbook' );

		$this->assertSame( 'tinta_not_in_database', Values::check( $page_id, array( 'status' => 1 ) )->get_error_code() );
		$this->assertSame( array(), Values::check( $page_id, array( 'status' => null ) ) );
	}

	/**
	 * Core's REST routes write values in canonical form and refuse those that
	 * don't fit, leaving the stored ones alone.
	 */
	public function test_reads_and_writes_through_rest(): void {
		$created = $this->rest(
			'POST',
			'/wp/v2/tinta-docs',
			array(
				'title'  => 'Fix the login',
				'status' => 'private',
				'parent' => $this->database_id,
				'meta'   => array(
					Values::META => array(
						'status' => 'Done',
						'due'    => '2026-12-31',
						'notes'  => '',
					),
				),
			)
		);
		$this->assertSame( 201, $created->get_status() );

		$row_id = $created->get_data()['id'];
		$this->assertSame(
			array(
				'status' => 3,
				'due'    => '2026-12-31',
			),
			get_post_meta( $row_id, Values::META, true )
		);

		$refused = $this->rest( 'POST', '/wp/v2/tinta-docs/' . $row_id, array( 'meta' => array( Values::META => array( 'due' => 'tomorrow' ) ) ) );
		$this->assertSame( 400, $refused->get_status() );
		$this->assertSame( 'tinta_invalid_value', $refused->get_data()['code'] );
		$this->assertSame( '2026-12-31', get_post_meta( $row_id, Values::META, true )['due'] );

		$read = $this->rest( 'GET', '/wp/v2/tinta-docs/' . $row_id );
		$this->assertEquals(
			(object) array(
				'status' => 3,
				'due'    => '2026-12-31',
			),
			$read->get_data()['meta'][ Values::META ]
		);

		$this->rest(
			'POST',
			'/wp/v2/tinta-docs/' . $row_id,
			array(
				'meta' => array(
					Values::META => array(
						'due'      => null,
						'estimate' => 2,
					),
				),
			)
		);
		$this->assertSame(
			array(
				'estimate' => 2,
				'status'   => 3,
			),
			get_post_meta( $row_id, Values::META, true )
		);

		$outside = $this->rest(
			'POST',
			'/wp/v2/tinta-docs',
			array(
				'title'  => 'Loose page',
				'status' => 'private',
				'meta'   => array( Values::META => array( 'status' => 'Done' ) ),
			)
		);
		$this->assertSame( 'tinta_not_in_database', $outside->get_data()['code'] );
	}

	/**
	 * A page read and sent back whole saves, as the editor sends it when
	 * another field changes, even with a value that no longer fits.
	 */
	public function test_saves_a_page_sent_back_whole(): void {
		$member = self::factory()->user->create( array( 'role' => Roles::MEMBER ) );
		$row_id = $this->create_page( 'Fix the login', $this->database_id );
		Values::update(
			$row_id,
			array(
				'owner'    => array( $member ),
				'estimate' => 2,
			)
		);
		( new \WP_User( $member ) )->set_role( 'subscriber' );

		$meta                 = $this->rest( 'GET', '/wp/v2/tinta-docs/' . $row_id )->get_data()['meta'];
		$meta['_tinta_icon']  = '🐛';
		$meta[ Values::META ] = json_decode( (string) wp_json_encode( $meta[ Values::META ] ), true );
		$meta[ Schema::META ] = json_decode( (string) wp_json_encode( $meta[ Schema::META ] ), true );
		$saved                = $this->rest( 'POST', '/wp/v2/tinta-docs/' . $row_id, array( 'meta' => $meta ) );

		$this->assertSame( 200, $saved->get_status(), (string) wp_json_encode( $saved->get_data() ) );
		$this->assertSame( '🐛', get_post_meta( $row_id, '_tinta_icon', true ) );
		$this->assertSame(
			array(
				'owner'    => array( $member ),
				'estimate' => 2,
			),
			get_post_meta( $row_id, Values::META, true )
		);
		$this->assertFalse( metadata_exists( 'post', $row_id, Schema::META ) );
	}

	/**
	 * Viewers can read values but not change them.
	 */
	public function test_viewers_cannot_write_values(): void {
		$row_id = $this->create_page( 'Fix the login', $this->database_id );
		Values::update( $row_id, array( 'status' => 'Done' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::VIEWER ) ) );

		$read = $this->rest( 'GET', '/wp/v2/tinta-docs/' . $row_id );
		$this->assertSame( 3, $read->get_data()['meta'][ Values::META ]->status );

		$write = $this->rest( 'POST', '/wp/v2/tinta-docs/' . $row_id, array( 'meta' => array( Values::META => array( 'status' => 'Not started' ) ) ) );
		$this->assertSame( 403, $write->get_status() );
		$this->assertSame( 3, get_post_meta( $row_id, Values::META, true )['status'] );
	}

	/**
	 * Some values change and the rest stay; null clears one.
	 */
	public function test_updates_some_values(): void {
		$row_id = $this->create_page( 'Fix the login', $this->database_id );

		Values::update(
			$row_id,
			array(
				'status' => 'In progress',
				'kind'   => 'Bug',
			)
		);
		$values = Values::update(
			$row_id,
			array(
				'kind'     => null,
				'estimate' => 2,
			)
		);

		$this->assertSame(
			array(
				'status'   => 2,
				'estimate' => 2,
			),
			$values
		);
		$this->assertInstanceOf( WP_Error::class, Values::update( $row_id, array( 'status' => 'Gone' ) ) );
		$this->assertSame( $values, Values::read( $row_id ) );
	}

	/**
	 * Changing a property's type keeps the values: one that doesn't fit the
	 * new type is left out when read, and comes back with the old type.
	 */
	public function test_type_changes_keep_values(): void {
		$row_id = $this->create_page( 'Fix the login', $this->database_id );
		Values::update( $row_id, array( 'estimate' => 5 ) );

		$this->change_type( 'estimate', 'text' );
		$this->assertArrayNotHasKey( 'estimate', Values::read( $row_id ) );
		$this->assertSame( 5, get_post_meta( $row_id, Values::META, true )['estimate'] );

		$read = $this->rest( 'GET', '/wp/v2/tinta-docs/' . $row_id );
		$this->assertEquals( (object) array(), $read->get_data()['meta'][ Values::META ] );

		$write = $this->rest( 'POST', '/wp/v2/tinta-docs/' . $row_id, array( 'meta' => array( Values::META => array( 'status' => 'Done' ) ) ) );
		$this->assertSame( 200, $write->get_status() );
		$this->assertSame( 5, get_post_meta( $row_id, Values::META, true )['estimate'] );

		$this->change_type( 'estimate', 'number' );
		$this->assertSame( 5, Values::read( $row_id )['estimate'] );
	}

	/**
	 * A list keeps its other options when one is removed from the property.
	 */
	public function test_lists_keep_the_options_left(): void {
		$row_id = $this->create_page( 'Fix the login', $this->database_id );
		Values::update( $row_id, array( 'tags' => array( 'Docs', 'API' ) ) );

		$properties = array_map(
			static function ( array $property ): array {
				if ( 'tags' === $property['id'] ) {
					$property['options'] = array_slice( $property['options'], 0, 1 );
				}
				return $property;
			},
			Schema::get( $this->database_id )['properties']
		);
		$this->assertIsArray( Schema::save( $this->database_id, $properties ) );

		$this->assertSame( array( 6 ), Values::read( $row_id )['tags'] );
		$this->assertInstanceOf( WP_Error::class, Values::update( $row_id, array( 'tags' => array( 6, 7 ) ) ) );
	}

	/**
	 * Changes a property's type, keeping the others.
	 *
	 * @param string $id   Property id.
	 * @param string $type New type.
	 */
	private function change_type( string $id, string $type ): void {
		$properties = array_map(
			static fn( array $property ): array => $id === $property['id'] ? array( 'type' => $type ) + $property : $property,
			Schema::get( $this->database_id )['properties']
		);

		$this->assertIsArray( Schema::save( $this->database_id, $properties ) );
	}

	/**
	 * Checks values that should fit.
	 *
	 * @param array<string, mixed> $values Values.
	 * @return array<string, mixed>
	 */
	private function check( array $values ): array {
		$checked = Values::check( $this->database_id, $values );
		$this->assertIsArray( $checked, is_wp_error( $checked ) ? $checked->get_error_message() : '' );

		return $checked;
	}

	/**
	 * Sends a REST request.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route.
	 * @param array<string, mixed> $body   Body.
	 */
	private function rest( string $method, string $route, array $body = array() ): \WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $body ) );

		return rest_get_server()->dispatch( $request );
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
