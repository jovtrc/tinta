<?php
/**
 * Tests for a database's properties.
 *
 * @package Tinta
 */

namespace Tinta\Tests\Databases;

use Tinta\Databases\Schema;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Properties get stable ids and keys, options keep theirs, and what doesn't
 * make sense is refused with what would.
 *
 * @covers \Tinta\Databases\Schema
 */
final class Schema_Test extends WP_UnitTestCase {

	/**
	 * Signs in an administrator.
	 */
	public function set_up(): void {
		parent::set_up();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * New properties get ids from their names and the next keys; a status
	 * starts with Not started, In progress and Done.
	 */
	public function test_saves_properties(): void {
		$page_id = $this->create_page();

		$this->assertFalse( Schema::is_database( $page_id ) );

		$schema = $this->save(
			$page_id,
			array(
				array(
					'name' => 'Status',
					'type' => 'status',
				),
				array(
					'name' => 'Due date',
					'type' => 'date',
				),
				array(
					'name'    => 'Tags',
					'type'    => 'multi_select',
					'options' => array(
						array(
							'name'  => 'Docs',
							'color' => 'blue',
						),
						array( 'name' => 'Bug' ),
					),
				),
				array(
					'name'    => 'Ação',
					'type'    => 'text',
					'options' => array( array( 'name' => 'Ignored' ) ),
				),
				array(
					'name' => 'Title',
					'type' => 'text',
				),
				array(
					'name' => '日本',
					'type' => 'number',
				),
				array(
					'name' => '2026',
					'type' => 'checkbox',
				),
			)
		);

		$this->assertTrue( Schema::is_database( $page_id ) );
		$this->assertSame( array( 'status', 'due_date', 'tags', 'acao', 'title_2', 'property', 'property_2026' ), array_column( $schema['properties'], 'id' ) );
		$this->assertSame( array( 1, 2, 3, 4, 5, 6, 7 ), array_column( $schema['properties'], 'key' ) );
		$this->assertSame(
			array(
				array(
					'id'    => 1,
					'name'  => 'Not started',
					'color' => 'gray',
					'group' => 'to_do',
				),
				array(
					'id'    => 2,
					'name'  => 'In progress',
					'color' => 'blue',
					'group' => 'in_progress',
				),
				array(
					'id'    => 3,
					'name'  => 'Done',
					'color' => 'green',
					'group' => 'done',
				),
			),
			$schema['properties'][0]['options']
		);
		$this->assertSame(
			array(
				array(
					'id'    => 4,
					'name'  => 'Docs',
					'color' => 'blue',
				),
				array(
					'id'    => 5,
					'name'  => 'Bug',
					'color' => 'default',
				),
			),
			$schema['properties'][2]['options']
		);
		$this->assertArrayNotHasKey( 'options', $schema['properties'][3] );
		$this->assertSame( $schema, Schema::get( $page_id ) );
	}

	/**
	 * Properties and options sent with their ids keep them; removed ids are
	 * never given out again, since rows keep their values.
	 */
	public function test_keeps_ids_and_keys(): void {
		$page_id = $this->create_page();
		$schema  = $this->save(
			$page_id,
			array(
				array(
					'name' => 'Status',
					'type' => 'status',
				),
				array(
					'name' => 'Owner',
					'type' => 'person',
				),
			)
		);
		$status  = $schema['properties'][0];

		$schema = $this->save(
			$page_id,
			array(
				array(
					'name' => 'Owner',
					'type' => 'person',
				),
				array(
					'id'      => 'status',
					'name'    => 'Stage',
					'type'    => 'select',
					'options' => array(
						$status['options'][2],
						array( 'name' => 'Blocked' ),
					),
				),
			)
		);

		$this->assertSame( array( 'owner_2', 'status' ), array_column( $schema['properties'], 'id' ) );
		$this->assertSame( array( 3, 1 ), array_column( $schema['properties'], 'key' ) );
		$this->assertSame( 'Stage', $schema['properties'][1]['name'] );
		$this->assertSame(
			array(
				array(
					'id'    => 3,
					'name'  => 'Done',
					'color' => 'green',
				),
				array(
					'id'    => 4,
					'name'  => 'Blocked',
					'color' => 'default',
				),
			),
			$schema['properties'][1]['options']
		);
		$this->assertSame( array( 'owner' ), $schema['retired'] );
	}

	/**
	 * What can't be saved is refused, says why, and changes nothing.
	 *
	 * @dataProvider invalid_schemas
	 *
	 * @param array<int, array<string, mixed>> $properties Properties sent.
	 * @param string                           $message    Part of the message.
	 */
	public function test_refuses_invalid_schemas( array $properties, string $message ): void {
		$page_id = $this->create_page();
		$this->save(
			$page_id,
			array(
				array(
					'name'    => 'Kind',
					'type'    => 'select',
					'options' => array( array( 'name' => 'Idea' ) ),
				),
			)
		);
		$before = Schema::get( $page_id );

		$result = Schema::save( $page_id, $properties );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'tinta_invalid_schema', $result->get_error_code() );
		$this->assertStringContainsString( $message, $result->get_error_message() );
		$this->assertSame( $before, Schema::get( $page_id ) );
	}

	/**
	 * Schemas that can't be saved, and what the message says.
	 *
	 * @return array<string, array{0: array<int, array<string, mixed>>, 1: string}>
	 */
	public static function invalid_schemas(): array {
		$text = array(
			'name' => 'Notes',
			'type' => 'text',
		);

		return array(
			'no name'               => array( array( array( 'type' => 'text' ) ), 'needs a name' ),
			'unknown type'          => array(
				array(
					array(
						'name' => 'Size',
						'type' => 'rating',
					),
				),
				'status, select, multi_select, person, date, number, checkbox, text',
			),
			'unknown id'            => array(
				array(
					array(
						'id'   => 'nope',
						'name' => 'Size',
						'type' => 'number',
					),
				),
				'There’s no property “nope”',
			),
			'same id twice'         => array(
				array(
					array(
						'id'   => 'kind',
						'name' => 'Kind',
						'type' => 'text',
					),
					array(
						'id'   => 'kind',
						'name' => 'Other',
						'type' => 'text',
					),
				),
				'There’s no property “kind”',
			),
			'same name twice'       => array( array( $text, array( 'name' => 'notes' ) + $text ), 'Two properties are called “Notes”' ),
			'too many'              => array( array_fill( 0, 51, $text ), 'up to 50 properties' ),
			'status without option' => array(
				array(
					array(
						'name'    => 'Stage',
						'type'    => 'status',
						'options' => array(),
					),
				),
				'needs at least one option',
			),
			'option of another'     => array(
				array(
					array(
						'name'    => 'Size',
						'type'    => 'select',
						'options' => array(
							array(
								'id'   => 1,
								'name' => 'Idea',
							),
						),
					),
				),
				'only options it already has keep their id',
			),
			'same option twice'     => array(
				array(
					array(
						'id'      => 'kind',
						'name'    => 'Kind',
						'type'    => 'select',
						'options' => array( array( 'name' => 'Idea' ), array( 'name' => 'IDEA' ) ),
					),
				),
				'Two options of “Kind” are called “Idea”',
			),
		);
	}

	/**
	 * Core's REST routes show the properties but don't change them.
	 */
	public function test_is_read_only_through_rest(): void {
		$page_id = $this->create_page();
		$schema  = $this->save(
			$page_id,
			array(
				array(
					'name' => 'Due',
					'type' => 'date',
				),
			)
		);

		$read = rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp/v2/tinta-docs/' . $page_id ) );
		$this->assertSame( 'due', $read->get_data()['meta'][ Schema::META ]['properties'][0]['id'] );

		$request = new WP_REST_Request( 'POST', '/wp/v2/tinta-docs/' . $page_id );
		$request->set_body_params( array( 'meta' => array( Schema::META => array( 'properties' => array() ) ) ) );
		$write = rest_get_server()->dispatch( $request );

		$this->assertSame( 'rest_cannot_update', $write->get_data()['code'] );
		$this->assertSame( $schema, Schema::get( $page_id ) );
	}

	/**
	 * Saves properties that should be valid.
	 *
	 * @param int                              $page_id    Page ID.
	 * @param array<int, array<string, mixed>> $properties Properties.
	 * @return array<string, mixed>
	 */
	private function save( int $page_id, array $properties ): array {
		$schema = Schema::save( $page_id, $properties );
		$this->assertIsArray( $schema, is_wp_error( $schema ) ? $schema->get_error_message() : '' );

		return $schema;
	}

	/**
	 * Creates a page.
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
