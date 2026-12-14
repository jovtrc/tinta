<?php
/**
 * Writing pages on the server.
 *
 * @package Tinta
 */

namespace Tinta\Docs;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and changes pages outside the editor, for imports and abilities.
 * The same rules as in the workspace: pages are private, go last among their
 * siblings, and one that someone is editing isn't touched. Callers check
 * capabilities.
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
	 * @param array{title: string, content?: string, icon?: string, parent?: int, order?: int} $page Page; its content is block markup.
	 * @return int|WP_Error Page ID.
	 */
	public function create( array $page ) {
		$parent_id = $page['parent'] ?? 0;
		$error     = $parent_id ? $this->post_type->parent_error( 0, $parent_id ) : null;

		return $error ?? wp_insert_post(
			wp_slash(
				array(
					'post_type'    => Post_Type::NAME,
					'post_status'  => 'private',
					'post_title'   => $page['title'],
					'post_content' => $page['content'] ?? '',
					'post_parent'  => $parent_id,
					'menu_order'   => $page['order'] ?? $this->next_order( $parent_id ),
					'meta_input'   => array_filter( array( Post_Type::ICON_META => $page['icon'] ?? '' ) ),
				)
			),
			true
		);
	}

	/**
	 * Changes a page. The versions before and after both stay in its revisions,
	 * since pages otherwise keep one per author every few minutes.
	 *
	 * @param int                                                    $page_id Page ID.
	 * @param array{title?: string, content?: string, icon?: string} $changes What changes; content is block markup.
	 * @return true|WP_Error
	 */
	public function update( int $page_id, array $changes ) {
		$error = $this->lock_error( $page_id );

		if ( $error ) {
			return $error;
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

		Revisions::snapshot( $page_id );

		return true;
	}

	/**
	 * Why a page can't be changed now: someone else has it open for editing.
	 *
	 * @param int $page_id Page ID.
	 */
	private function lock_error( int $page_id ): ?WP_Error {
		require_once ABSPATH . 'wp-admin/includes/post.php';

		$holder = get_userdata( (int) wp_check_post_lock( $page_id ) );

		return $holder ? new WP_Error(
			'tinta_page_locked',
			/* translators: %s: person's name. */
			sprintf( __( '%s is editing this page. Try again when they leave it.', 'tinta' ), $holder->display_name ),
			array( 'status' => 423 )
		) : null;
	}

	/**
	 * Order that puts a page after its siblings.
	 *
	 * @param int $parent_id Parent page, or 0 for the top level.
	 */
	private function next_order( int $parent_id ): int {
		$siblings = array_filter( $this->tree->pages(), static fn( array $page ): bool => $page['parent'] === $parent_id );

		return 1 + max( array( -1, ...array_column( $siblings, 'order' ) ) );
	}
}
