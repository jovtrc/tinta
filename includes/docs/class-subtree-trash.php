<?php
/**
 * Trash for whole subtrees.
 *
 * @package Tinta
 */

namespace Tinta\Docs;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Trashing a page trashes its subpages; restoring it brings them back; deleting
 * it deletes them. Only administrators delete pages for good (core still empties
 * the trash after 30 days). A big subtree goes to the trash, or comes back, a
 * step at a time: the first step runs right away and cron does the rest.
 */
final class Subtree_Trash {

	public const TRASHED_WITH_META = '_tinta_trashed_with';

	/**
	 * Cron hook that carries on a cascade too big for one request.
	 */
	public const CONTINUE_HOOK = 'tinta_continue_subtree_trash';

	/**
	 * Subpages trashed or restored per step.
	 */
	public const STEP = 100;

	/**
	 * Seconds a cron run keeps taking steps.
	 */
	private const CRON_SECONDS = 20;

	private const BATCH = 100;

	/**
	 * Whether a cascade is running, so the pages it moves don't start their own.
	 *
	 * @var bool
	 */
	private bool $cascading = false;

	/**
	 * Subpages another plugin kept from moving, so the cascade doesn't retry them.
	 *
	 * @var int[]
	 */
	private array $skipped = array();

	/**
	 * Sets the tree the subpages come from.
	 *
	 * @param Tree $tree Page tree.
	 */
	public function __construct( private Tree $tree ) {}

	/**
	 * Hooks trash, restore, delete and the cron step.
	 */
	public function register(): void {
		add_action( 'trashed_post', array( $this, 'trash_subpages' ) );
		add_action( 'untrashed_post', array( $this, 'restore_subpages' ) );
		add_action( 'before_delete_post', array( $this, 'delete_subpages' ), 10, 2 );
		add_filter( 'pre_delete_post', array( $this, 'allow_delete' ), 10, 2 );
		add_action( self::CONTINUE_HOOK, array( $this, 'continue_cascade' ), 10, 2 );
	}

	/**
	 * Trashes the subpages of a page the user trashed, marked with that page.
	 *
	 * @param int $post_id Trashed post ID.
	 */
	public function trash_subpages( int $post_id ): void {
		if ( ! $this->cascading && Post_Type::NAME === get_post_type( $post_id ) ) {
			$this->cascade( 'trash', $post_id, 0 );
		}
	}

	/**
	 * Restores the subpages trashed along with a page. Subpages trashed on their
	 * own earlier stay in the trash. A page the user restores whose parent is
	 * gone or still in the trash goes back to the top level.
	 *
	 * @param int $post_id Restored post ID.
	 */
	public function restore_subpages( int $post_id ): void {
		if ( Post_Type::NAME !== get_post_type( $post_id ) ) {
			return;
		}

		delete_post_meta( $post_id, self::TRASHED_WITH_META );

		if ( ! $this->cascading ) {
			$this->move_to_top_if_orphaned( $post_id );
			$this->cascade( 'restore', $post_id, 0 );
		}
	}

	/**
	 * Carries on a cascade from cron, for as many steps as fit in a run.
	 *
	 * @param string $action  `trash` or `restore`.
	 * @param int    $page_id Page the user trashed or restored.
	 */
	public function continue_cascade( string $action, int $page_id ): void {
		$this->cascade( $action, $page_id, time() + self::CRON_SECONDS );
	}

	/**
	 * Deletes the subpages trashed along with a page deleted for good, before core
	 * would move them up a level.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post being deleted.
	 */
	public function delete_subpages( int $post_id, WP_Post $post ): void {
		if ( Post_Type::NAME !== $post->post_type ) {
			return;
		}

		$done = array();

		do {
			$subpages = array_diff( $this->trashed_subpages( $post_id ), $done );

			foreach ( $subpages as $subpage_id ) {
				wp_delete_post( $subpage_id, true );
				$done[] = $subpage_id;
			}
		} while ( $subpages );
	}

	/**
	 * Lets only administrators delete pages for good. Requests without a user
	 * (core's daily trash emptying, WP-CLI) may delete.
	 *
	 * @param bool|null $delete Short-circuit value; null to go on.
	 * @param WP_Post   $post   Post being deleted.
	 * @return bool|null
	 */
	public function allow_delete( ?bool $delete, WP_Post $post ): ?bool {
		$is_refused = Post_Type::NAME === $post->post_type
			&& is_user_logged_in()
			&& ! current_user_can( 'tinta_manage' );

		return $is_refused ? false : $delete;
	}

	/**
	 * Trashes or restores a page's subpages a step at a time, until none are
	 * left or this run's share is done, then leaves the rest to cron.
	 *
	 * @param string $action  `trash` or `restore`.
	 * @param int    $page_id Page the user trashed or restored.
	 * @param int    $until   Timestamp to stop at; 0 to stop after one step's worth of pages.
	 */
	private function cascade( string $action, int $page_id, int $until ): void {
		$this->cascading = true;
		$count           = 0;

		do {
			$ids    = 'trash' === $action ? $this->next_to_trash( $page_id ) : $this->next_to_restore( $page_id );
			$moved  = $ids && ( 'trash' === $action ? $this->trash( $ids, $page_id ) : $this->restore( $ids ) );
			$count += count( $ids );
		} while ( $moved && ( $until ? time() < $until : $count < self::STEP ) );

		$this->cascading = false;
		$this->skipped   = array();

		if ( $moved && ! wp_next_scheduled( self::CONTINUE_HOOK, array( $action, $page_id ) ) ) {
			wp_schedule_single_event( time(), self::CONTINUE_HOOK, array( $action, $page_id ) );
		}
	}

	/**
	 * The next subpages to trash, deepest first, so the ones left stay connected to the page.
	 *
	 * @param int $page_id Trashed page.
	 * @return int[]
	 */
	private function next_to_trash( int $page_id ): array {
		$ids = array_diff( array_reverse( $this->tree->subtree( $page_id ) ), array( $page_id ), $this->skipped );

		return array_slice( array_values( $ids ), 0, self::STEP );
	}

	/**
	 * The next subpages to restore: those trashed with an ancestor, right inside a restored page.
	 *
	 * @param int $page_id Restored page.
	 * @return int[]
	 */
	private function next_to_restore( int $page_id ): array {
		$ids = $this->query_ids(
			array(
				'post_parent__in' => $this->tree->subtree( $page_id ),
				'post_status'     => 'trash',
				'meta_key'        => self::TRASHED_WITH_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Narrowed by post_parent; restore only.
				'posts_per_page'  => self::STEP + count( $this->skipped ),
			)
		);

		return array_slice( array_values( array_diff( $ids, $this->skipped ) ), 0, self::STEP );
	}

	/**
	 * Trashes subpages, marked with the page the user trashed.
	 *
	 * @param int[] $ids     Subpage IDs.
	 * @param int   $root_id Page the user trashed.
	 * @return bool Whether any went to the trash.
	 */
	private function trash( array $ids, int $root_id ): bool {
		$trashed = false;

		foreach ( $ids as $id ) {
			update_post_meta( $id, self::TRASHED_WITH_META, $root_id );

			if ( wp_trash_post( $id ) ) {
				$trashed = true;
			} else {
				delete_post_meta( $id, self::TRASHED_WITH_META );
				$this->skipped[] = $id;
			}
		}

		return $trashed;
	}

	/**
	 * Restores subpages.
	 *
	 * @param int[] $ids Subpage IDs.
	 * @return bool Whether any came back.
	 */
	private function restore( array $ids ): bool {
		$restored = false;

		foreach ( $ids as $id ) {
			if ( wp_untrash_post( $id ) ) {
				$restored = true;
			} else {
				$this->skipped[] = $id;
			}
		}

		return $restored;
	}

	/**
	 * Moves a restored page to the top level when its parent isn't a private page.
	 *
	 * @param int $post_id Restored page ID.
	 */
	private function move_to_top_if_orphaned( int $post_id ): void {
		$parent_id = (int) wp_get_post_parent_id( $post_id );

		if ( $parent_id && 'private' !== get_post_status( $parent_id ) ) {
			wp_update_post(
				array(
					'ID'          => $post_id,
					'post_parent' => 0,
				)
			);
		}
	}

	/**
	 * Children of a page that were trashed along with an ancestor.
	 *
	 * @param int $post_id Page ID.
	 * @return int[]
	 */
	private function trashed_subpages( int $post_id ): array {
		return $this->query_ids(
			array(
				'post_parent' => $post_id,
				'post_status' => 'trash',
				'meta_key'    => self::TRASHED_WITH_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Narrowed by post_parent; restore and delete only.
			)
		);
	}

	/**
	 * Up to 100 page IDs matching the query.
	 *
	 * @param array<string, mixed> $query Extra WP_Query arguments.
	 * @return int[]
	 */
	private function query_ids( array $query ): array {
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.get_posts_get_posts -- suppress_filters is false below.
		return get_posts(
			array_merge(
				array(
					'post_type'        => Post_Type::NAME,
					'fields'           => 'ids',
					'posts_per_page'   => self::BATCH,
					'no_found_rows'    => true,
					'orderby'          => 'ID',
					'order'            => 'ASC',
					'suppress_filters' => false,
				),
				$query
			)
		);
	}
}
