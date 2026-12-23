<?php
/**
 * Abilities that write pages.
 *
 * @package Tinta
 */

namespace Tinta\Abilities;

use Tinta\Docs\Mover;
use Tinta\Docs\Pages;
use Tinta\Docs\Post_Type;
use Tinta\Markdown\Converter;
use Tinta\Markdown\Emoji;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Creating, changing and moving pages, for Members and administrators. A page
 * someone else is editing isn't changed.
 */
final class Write_Abilities {

	/**
	 * Sets what writes the pages.
	 *
	 * @param Post_Type $post_type Checks where a page can go.
	 * @param Pages     $pages     Creates and changes pages.
	 * @param Mover     $mover     Moves pages.
	 * @param Converter $converter Converts Markdown to content.
	 * @param Page_Data $data      Describes pages.
	 */
	public function __construct( private Post_Type $post_type, private Pages $pages, private Mover $mover, private Converter $converter, private Page_Data $data ) {}

	/**
	 * The abilities, by name.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function definitions(): array {
		$common = array(
			'permission_callback'   => array( $this, 'can_write' ),
			'required_capabilities' => array( 'tinta_access', 'edit_tinta_docs' ),
			'output_schema'         => array(
				'type'       => 'object',
				'properties' => Page_Data::summary_schema(),
			),
		);

		return array(
			'create-page'    => $this->create_page_definition() + $common,
			'append-to-page' => $this->append_to_page_definition() + $common,
			'update-page'    => $this->update_page_definition() + $common,
			'move-page'      => $this->move_page_definition() + $common,
		);
	}

	/**
	 * Whether the person can write pages, and change the ones in the input.
	 *
	 * @param array<string, mixed>|null $input Input.
	 */
	public function can_write( $input = null ): bool {
		$page_ids = array_filter( array( (int) ( $input['id'] ?? 0 ), (int) ( $input['parent'] ?? 0 ) ), array( Post_Type::class, 'is_page' ) );
		$refused  = array_filter( $page_ids, static fn( int $page_id ): bool => ! current_user_can( 'edit_post', $page_id ) );

		return current_user_can( 'tinta_access' ) && current_user_can( 'edit_tinta_docs' ) && ! $refused;
	}

	/**
	 * Creates a page.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function create_page( array $input ) {
		$parent_id = $input['parent'] ?? 0;
		$error     = self::input_error( $input );

		if ( $error ) {
			return $error;
		}

		$page_id = $this->pages->create(
			array(
				'title'   => trim( $input['title'] ),
				'icon'    => $input['icon'] ?? '',
				'parent'  => $parent_id,
				'content' => $this->converter->to_blocks( $input['content'] ?? '' ),
				'values'  => $input['values'] ?? array(),
			)
		);

		if ( ! is_wp_error( $page_id ) && isset( $input['position'] ) ) {
			$this->mover->move( $page_id, $parent_id, $input['position'] );
		}

		return is_wp_error( $page_id ) ? $page_id : $this->data->summary( $page_id );
	}

	/**
	 * Adds Markdown at the end of a page.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function append_to_page( array $input ) {
		if ( ! Post_Type::is_page( $input['id'] ) ) {
			return Page_Data::not_found();
		}

		$content = rtrim( (string) get_post_field( 'post_content', $input['id'], 'raw' ) );

		return $this->save( $input['id'], array( 'content' => ltrim( $content . "\n\n" . $this->converter->to_blocks( $input['content'] ) ) ) );
	}

	/**
	 * Replaces a page's title, icon or content, and some of its values.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function update_page( array $input ) {
		$error = Post_Type::is_page( $input['id'] ) ? self::input_error( $input ) : Page_Data::not_found();

		if ( $error ) {
			return $error;
		}

		$changes = array_intersect_key(
			$input,
			array(
				'title'  => true,
				'icon'   => true,
				'values' => true,
			)
		);

		if ( isset( $input['content'] ) ) {
			$changes['content'] = $this->converter->merge( (string) get_post_field( 'post_content', $input['id'], 'raw' ), $input['content'] );
		}

		return $this->save( $input['id'], $changes );
	}

	/**
	 * Moves a page.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function move_page( array $input ) {
		$page_id   = $input['id'];
		$parent_id = $input['parent'];

		if ( ! Post_Type::is_page( $page_id ) ) {
			return Page_Data::not_found();
		}

		$error = $parent_id ? $this->post_type->parent_error( $page_id, $parent_id ) : null;
		$error = $error ?? $this->pages->lock_error( $page_id );
		$moved = $error ?? $this->mover->move( $page_id, $parent_id, $input['position'] ?? PHP_INT_MAX );

		return is_wp_error( $moved ) ? $moved : $this->data->summary( $page_id );
	}

	/**
	 * Saves changes to a page.
	 *
	 * @param int                                                                                   $page_id Page ID.
	 * @param array{title?: string, content?: string, icon?: string, values?: array<string, mixed>} $changes Changes.
	 * @return array<string, mixed>|WP_Error
	 */
	private function save( int $page_id, array $changes ) {
		$saved = $this->pages->update( $page_id, $changes );

		return is_wp_error( $saved ) ? $saved : $this->data->summary( $page_id );
	}

	/**
	 * What's wrong with a title or icon.
	 *
	 * @param array<string, mixed> $input Input.
	 */
	private static function input_error( array $input ): ?WP_Error {
		if ( isset( $input['title'] ) && '' === trim( $input['title'] ) ) {
			return new WP_Error( 'tinta_missing_title', __( 'The page needs a title.', 'tinta' ), array( 'status' => 400 ) );
		}

		if ( ! empty( $input['icon'] ) && Emoji::leading( $input['icon'] ) !== $input['icon'] ) {
			return new WP_Error( 'tinta_invalid_icon', __( 'A page’s icon is one emoji.', 'tinta' ), array( 'status' => 400 ) );
		}

		return null;
	}

	/**
	 * Definition of `tinta/create-page`.
	 *
	 * @return array<string, mixed>
	 */
	private function create_page_definition(): array {
		return array(
			'label'            => __( 'Create a page', 'tinta' ),
			'description'      => __( 'Creates a page in the Tinta workspace (the team’s wiki), from Markdown. Look at tinta/get-tree or tinta/find-pages first, to find the right place and avoid a page that already exists. To add to a database, like a task to a task list, give its ID as parent and the page’s values.', 'tinta' ),
			'execute_callback' => array( $this, 'create_page' ),
			'annotations'      => self::annotations( false, false ),
			'input_schema'     => self::input_schema(
				array( 'title' ),
				array(
					'title'    => self::title_schema(),
					'icon'     => self::icon_schema(),
					'parent'   => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'default'     => 0,
						'description' => __( 'ID of the page it goes inside, or 0 for the top level. Pages nest up to five levels.', 'tinta' ),
					),
					'position' => self::position_schema(),
					'content'  => self::content_schema(),
					'values'   => Database_Data::input_schema(),
				)
			),
		);
	}

	/**
	 * Definition of `tinta/append-to-page`.
	 *
	 * @return array<string, mixed>
	 */
	private function append_to_page_definition(): array {
		return array(
			'label'            => __( 'Add to a page', 'tinta' ),
			'description'      => __( 'Adds Markdown at the end of a page, leaving the rest as it is. Best for logs, decisions and notes that grow over time.', 'tinta' ),
			'execute_callback' => array( $this, 'append_to_page' ),
			'annotations'      => self::annotations( false, false ),
			'input_schema'     => self::input_schema(
				array( 'id', 'content' ),
				array(
					'id'      => self::id_schema(),
					'content' => array( 'minLength' => 1 ) + self::content_schema(),
				)
			),
		);
	}

	/**
	 * Definition of `tinta/update-page`. It isn't marked idempotent, though it
	 * is: WordPress would then take it over REST as a DELETE, with the whole
	 * content in the URL.
	 *
	 * @return array<string, mixed>
	 */
	private function update_page_definition(): array {
		return array(
			'label'            => __( 'Change a page', 'tinta' ),
			'description'      => __( 'Replaces a page’s title, icon or content, or changes some of its values in a database, like moving a task to another status; what you leave out stays. New content replaces all of the page’s content, so read the page first with tinta/get-page and send it whole, with your changes. The previous version stays in the page’s revisions.', 'tinta' ),
			'execute_callback' => array( $this, 'update_page' ),
			'annotations'      => self::annotations( true, false ),
			'input_schema'     => array( 'minProperties' => 2 ) + self::input_schema(
				array( 'id' ),
				array(
					'id'      => self::id_schema(),
					'title'   => self::title_schema(),
					'icon'    => self::icon_schema(),
					'content' => self::content_schema(),
					'values'  => Database_Data::input_schema(),
				)
			),
		);
	}

	/**
	 * Definition of `tinta/move-page`.
	 *
	 * @return array<string, mixed>
	 */
	private function move_page_definition(): array {
		return array(
			'label'            => __( 'Move a page', 'tinta' ),
			'description'      => __( 'Moves a page, with its subpages, inside another page or to the top level.', 'tinta' ),
			'execute_callback' => array( $this, 'move_page' ),
			'annotations'      => self::annotations( false, true ),
			'input_schema'     => self::input_schema(
				array( 'id', 'parent' ),
				array(
					'id'       => self::id_schema(),
					'parent'   => array(
						'type'        => 'integer',
						'minimum'     => 0,
						'description' => __( 'ID of the page it goes inside, or 0 for the top level. Pages nest up to five levels.', 'tinta' ),
					),
					'position' => self::position_schema(),
				)
			),
		);
	}

	/**
	 * Annotations of an ability that writes.
	 *
	 * @param bool $is_destructive Whether it replaces what was there.
	 * @param bool $is_idempotent  Whether doing it twice is the same as once.
	 * @return array<string, bool>
	 */
	private static function annotations( bool $is_destructive, bool $is_idempotent ): array {
		return array(
			'readonly'    => false,
			'destructive' => $is_destructive,
			'idempotent'  => $is_idempotent,
		);
	}

	/**
	 * Schema of an ability's input.
	 *
	 * @param string[]                            $required   Required properties.
	 * @param array<string, array<string, mixed>> $properties Properties.
	 * @return array<string, mixed>
	 */
	private static function input_schema( array $required, array $properties ): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => $required,
			'properties'           => $properties,
		);
	}

	/**
	 * Schema of a page's ID.
	 *
	 * @return array<string, string>
	 */
	private static function id_schema(): array {
		return array(
			'type'        => 'integer',
			'description' => __( 'Page ID.', 'tinta' ),
		);
	}

	/**
	 * Schema of a title.
	 *
	 * @return array<string, string>
	 */
	private static function title_schema(): array {
		return array(
			'type'        => 'string',
			'description' => __( 'Title, as plain text.', 'tinta' ),
		);
	}

	/**
	 * Schema of an icon.
	 *
	 * @return array<string, string>
	 */
	private static function icon_schema(): array {
		return array(
			'type'        => 'string',
			'description' => __( 'One emoji, or an empty string for none.', 'tinta' ),
		);
	}

	/**
	 * Schema of a position.
	 *
	 * @return array<string, mixed>
	 */
	private static function position_schema(): array {
		return array(
			'type'        => 'integer',
			'minimum'     => 0,
			'description' => __( 'Place among its siblings, from 0. Last when left out.', 'tinta' ),
		);
	}

	/**
	 * Schema of Markdown content.
	 *
	 * @return array<string, mixed>
	 */
	private static function content_schema(): array {
		return array(
			'type'        => 'string',
			'description' => __( 'Markdown (GitHub-flavored), without the title: start at ## for headings. "> [!TIP]" makes a callout, also with NOTE, IMPORTANT, WARNING and CAUTION. A link alone on its line to a page’s url links to that page. WordPress block markup works too.', 'tinta' ),
		);
	}
}
