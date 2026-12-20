<?php
/**
 * Moving pages in the tree.
 *
 * @package Tinta
 */

namespace Tinta\Docs;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Moves a page under a new parent, at a position among its siblings. Positions
 * leave room between them, so a move writes only the moved page; siblings are
 * renumbered only when there's no room left. Only `post_parent` and
 * `menu_order` change: moving a page isn't an edit, so its modified date stays.
 * Since core's save hooks don't run, `tinta_moved_page` and
 * `tinta_renumbered_pages` tell what changed.
 */
final class Mover {

	/**
	 * Siblings renumbered per query.
	 */
	private const RENUMBER_BATCH = 500;

	/**
	 * Sets the tree the move is checked against.
	 *
	 * @param Tree $tree Page tree.
	 */
	public function __construct( private Tree $tree ) {}

	/**
	 * Moves the page; refuses cycles and moves past the deepest level.
	 *
	 * @param int $page_id   Page to move.
	 * @param int $parent_id New parent, or 0 for the top level.
	 * @param int $position  Position among the new siblings, from 0; past the end puts it last.
	 * @return true|WP_Error
	 */
	public function move( int $page_id, int $parent_id, int $position ) {
		if ( ! Post_Type::is_page( $page_id ) || ( $parent_id && ! Post_Type::is_page( $parent_id ) ) ) {
			return new WP_Error( 'rest_post_invalid_id', __( 'Invalid page or parent.', 'tinta' ), array( 'status' => 404 ) );
		}

		$ancestors = $this->fresh_ancestors( $parent_id );

		if ( $parent_id === $page_id || in_array( $page_id, $ancestors, true ) ) {
			return new WP_Error( 'tinta_move_cycle', __( 'A page can’t go inside itself.', 'tinta' ), array( 'status' => 400 ) );
		}

		$level = $parent_id ? count( $ancestors ) + 1 : 0;

		if ( $level + $this->tree->height( $page_id ) > Post_Type::MAX_DEPTH ) {
			return new WP_Error(
				'tinta_too_deep',
				/* translators: %d: maximum number of levels. */
				sprintf( __( 'Pages can be nested up to %d levels.', 'tinta' ), Post_Type::MAX_DEPTH ),
				array( 'status' => 400 )
			);
		}

		$order = $this->order_at( $page_id, $parent_id, $position );

		if ( null === $order ) {
			$this->renumber( $page_id, $parent_id );
			$order = (int) $this->order_at( $page_id, $parent_id, $position );
		}

		$this->save( $page_id, $parent_id, $order );

		return true;
	}

	/**
	 * Writes the new parent and position, then clears caches.
	 *
	 * @param int $page_id   Moved page.
	 * @param int $parent_id New parent.
	 * @param int $order     New position number.
	 */
	private function save( int $page_id, int $parent_id, int $order ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Parent and order only; wp_update_post() would bump the modified date. Caches are cleaned below.
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_parent' => $parent_id,
				'menu_order'  => $order,
			),
			array( 'ID' => $page_id )
		);
		clean_post_cache( $page_id );
		$this->tree->bump();

		/**
		 * Fires after a page moved to a new parent or position.
		 *
		 * @param int $page_id Moved page.
		 */
		do_action( 'tinta_moved_page', $page_id );
	}

	/**
	 * Position number that puts a page at a position among its new siblings,
	 * or null when two siblings have no room left between them.
	 *
	 * @param int $page_id   Moved page.
	 * @param int $parent_id New parent.
	 * @param int $position  Position among the siblings, from 0.
	 */
	private function order_at( int $page_id, int $parent_id, int $position ): ?int {
		$around = $this->sibling_orders( $page_id, $parent_id, max( 0, $position - 1 ), 2 );

		if ( 0 === $position ) {
			return isset( $around[0] ) ? $around[0] - Tree::GAP : 0;
		}

		if ( count( $around ) < 2 ) {
			$last = $this->sibling_orders( $page_id, $parent_id, 0, 1, 'DESC' );

			return isset( $last[0] ) ? $last[0] + Tree::GAP : 0;
		}

		$middle = (int) floor( ( $around[0] + $around[1] ) / 2 );

		return $middle > $around[0] && $middle < $around[1] ? $middle : null;
	}

	/**
	 * Spreads a parent's pages out again, in their current order, leaving the moved page out.
	 *
	 * @param int $page_id   Moved page.
	 * @param int $parent_id Parent whose pages are renumbered.
	 */
	private function renumber( int $page_id, int $parent_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- IDs only, in tree order.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts}
				WHERE post_parent = %d AND post_type = %s AND post_status = 'private' AND ID != %d
				ORDER BY menu_order, post_title, ID",
				$parent_id,
				Post_Type::NAME,
				$page_id
			)
		);
		$ids = array_map( 'intval', $ids );

		$orders = array();

		foreach ( array_chunk( $ids, self::RENUMBER_BATCH, true ) as $batch ) {
			$cases = '';

			foreach ( $batch as $index => $id ) {
				$orders[ $id ] = ( $index + 1 ) * Tree::GAP;
				$cases        .= sprintf( ' WHEN %d THEN %d', $id, $orders[ $id ] );
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Built from integers only; one query per batch instead of one per page.
			$wpdb->query( "UPDATE {$wpdb->posts} SET menu_order = CASE ID{$cases} END WHERE ID IN (" . implode( ',', $batch ) . ')' );
		}

		wp_cache_delete_multiple( $ids, 'posts' );
		wp_cache_set_posts_last_changed();

		/**
		 * Fires after a parent's pages were spread out again.
		 *
		 * @param int             $parent_id Parent whose pages were renumbered.
		 * @param array<int, int> $orders    New position of each page, by ID.
		 */
		do_action( 'tinta_renumbered_pages', $parent_id, $orders );
	}

	/**
	 * Position numbers of a parent's pages, without the moved page.
	 *
	 * @param int    $page_id   Moved page.
	 * @param int    $parent_id Parent.
	 * @param int    $offset    Pages to skip.
	 * @param int    $limit     Most numbers to return.
	 * @param string $direction ASC, or DESC from the last page.
	 * @return list<int>
	 */
	private function sibling_orders( int $page_id, int $parent_id, int $offset, int $limit, string $direction = 'ASC' ): array {
		global $wpdb;

		$direction = 'DESC' === $direction ? 'DESC' : 'ASC';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Read fresh for each move; $direction is ASC or DESC.
		$orders = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT menu_order FROM {$wpdb->posts}
				WHERE post_parent = %d AND post_type = %s AND post_status = 'private' AND ID != %d
				ORDER BY menu_order {$direction}, post_title {$direction}, ID {$direction}
				LIMIT %d, %d",
				$parent_id,
				Post_Type::NAME,
				$page_id,
				$offset,
				$limit
			)
		);
		// phpcs:enable

		return array_map( 'intval', $orders );
	}

	/**
	 * The pages a page is inside, read fresh rather than from the cache, so
	 * two moves at once can't put two pages inside each other.
	 *
	 * @param int $page_id Page ID, or 0.
	 * @return int[]
	 */
	private function fresh_ancestors( int $page_id ): array {
		if ( ! $page_id ) {
			return array();
		}

		clean_post_cache( $page_id );

		return get_post_ancestors( $page_id );
	}
}
