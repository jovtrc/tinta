<?php
/**
 * Writing pages on the server.
 *
 * @package Tinta
 */

namespace Tinta\Docs;

use Tinta\Databases\Values;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and changes pages outside the editor, for imports and abilities.
 * The same rules as in the workspace: pages are private, go last among their
 * siblings, and one that someone is editing isn't touched. Values are checked
 * before anything is saved. Callers check capabilities.
 */
final class Pages {

	/**
	 * Sets what the rules come from.
	 *
	 * @param Tree      $tree      Page tree.
	 * @param Post_Type $post_type Checks where a page can go.
	 */
	public function __construct( private Tree $tree, private Post_Type $post_type ) {}

	/**
	 * Creates a page.
	 *
	 * @param array{title: string, content?: string, icon?: string, parent?: int, order?: int, values?: array<string, mixed>} $page Page; its content is block markup, and its values go by property id.
	 * @return int|WP_Error Page ID.
	 */
	public function create( array $page ) {
		$parent_id = $page['parent'] ?? 0;
		$error     = $parent_id ? $this->post_type->parent_error( 0, $parent_id ) : null;
		$values    = $error ?? Values::check( $parent_id, $page['values'] ?? array() );

		return is_wp_error( $values ) ? $values : wp_insert_post(
			wp_slash(
				array(
					'post_type'    => Post_Type::NAME,
					'post_status'  => 'private',
					'post_title'   => $page['title'],
					'post_content' => $page['content'] ?? '',
					'post_parent'  => $parent_id,
					'menu_order'   => $page['order'] ?? $this->tree->next_order( $parent_id ),
					'meta_input'   => array_filter(
						array(
							Post_Type::ICON_META => $page['icon'] ?? '',
							Values::META         => Values::merged( $values ),
						)
					),
				)
			),
			true
		);
	}

	/**
	 * Changes a page. The versions before and after both stay in its revisions,
	 * since pages otherwise keep one per author every few minutes.
	 *
	 * @param int                                                                                   $page_id Page ID.
	 * @param array{title?: string, content?: string, icon?: string, values?: array<string, mixed>} $changes What changes; content is block markup, and null clears a value.
	 * @return true|WP_Error
	 */
	public function update( int $page_id, array $changes ) {
		$values = $this->lock_error( $page_id ) ?? Values::check( (int) wp_get_post_parent_id( $page_id ), $changes['values'] ?? array() );

		if ( is_wp_error( $values ) ) {
			return $values;
		}

		Revisions::snapshot( $page_id );

		$updated = wp_update_post(
			wp_slash(
				array(
					'ID'           => $page_id,
					'post_title'   => $changes['title'] ?? get_post_field( 'post_title', $page_id, 'raw' ),
					'post_content' => $changes['content'] ?? get_post_field( 'post_content', $page_id, 'raw' ),
				)
			),
			true
		);

		if ( is_wp_error( $updated ) ) {
			return $updated;
		}

		if ( isset( $changes['icon'] ) ) {
			update_post_meta( $page_id, Post_Type::ICON_META, wp_slash( $changes['icon'] ) );
		}

		if ( $values ) {
			update_post_meta( $page_id, Values::META, wp_slash( Values::merged( $values, $page_id ) ) );
		}

		Revisions::snapshot( $page_id );

		return true;
	}

	/**
	 * Why a page can't be changed now: someone else has it open for editing.
	 *
	 * @param int $page_id Page ID.
	 */
	public function lock_error( int $page_id ): ?WP_Error {
		require_once ABSPATH . 'wp-admin/includes/post.php';

		$holder = get_userdata( (int) wp_check_post_lock( $page_id ) );

		return $holder ? new WP_Error(
			'tinta_page_locked',
			/* translators: %s: person's name. */
			sprintf( __( '%s is editing this page. Try again when they leave it.', 'tinta' ), $holder->display_name ),
			array( 'status' => 423 )
		) : null;
	}
}
