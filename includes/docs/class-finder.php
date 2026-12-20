<?php
/**
 * Finding pages.
 *
 * @package Tinta
 */

namespace Tinta\Docs;

use Tinta\Search\Search_Index;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Finds pages by text, by the page they're in and by when they changed, and
 * by title as people type. Text goes through the search index when it can
 * answer, and through core's `LIKE` search otherwise. Callers check
 * capabilities.
 */
final class Finder {

	/**
	 * Most pages found at once.
	 */
	public const MAX_RESULTS = 50;

	/**
	 * Sets the tree that says what's inside a page, and the search index.
	 *
	 * @param Tree         $tree  Page tree.
	 * @param Search_Index $index Search index.
	 */
	public function __construct( private Tree $tree, private Search_Index $index ) {}

	/**
	 * Finds pages.
	 *
	 * @param array{search: string, inside: int, changed_since: string, order_by: string, limit: int, offset: int} $filters Filters; empty ones don't apply.
	 * @return array{ids: int[], total: int}
	 */
	public function find( array $filters ): array {
		$since = $filters['changed_since'] ? gmdate( 'Y-m-d H:i:s', (int) rest_parse_date( $filters['changed_since'] ) ) : '';
		$query = '' === $filters['search'] ? '' : Search_Index::boolean_query( $filters['search'] );

		$found = '' === $query ? null : $this->index->find(
			$query,
			array(
				'inside'        => $filters['inside'] ? $this->inside( $filters['inside'] ) : null,
				'changed_since' => $since,
				'order_by'      => $filters['order_by'],
				'limit'         => min( self::MAX_RESULTS, $filters['limit'] ),
				'offset'        => $filters['offset'],
			)
		);

		if ( null !== $found ) {
			return $found;
		}

		$orders = array(
			'relevance' => '' === $filters['search'] ? array( 'modified' => 'DESC' ) : 'relevance',
			'modified'  => array( 'modified' => 'DESC' ),
			'title'     => array( 'title' => 'ASC' ),
		);
		$args   = array(
			'post_type'              => Post_Type::NAME,
			'post_status'            => 'private',
			's'                      => $filters['search'],
			'orderby'                => $orders[ $filters['order_by'] ],
			'posts_per_page'         => min( self::MAX_RESULTS, $filters['limit'] ),
			'offset'                 => $filters['offset'],
			'fields'                 => 'ids',
			'update_post_term_cache' => false,
		);

		if ( $filters['inside'] ) {
			$inside           = $this->inside( $filters['inside'] );
			$args['post__in'] = $inside ? $inside : array( 0 );
		}

		if ( $since ) {
			$args['date_query'] = array(
				array(
					'column'    => 'post_modified_gmt',
					'after'     => $since,
					'inclusive' => true,
				),
			);
		}

		$query = new WP_Query( $args );

		return array(
			'ids'   => array_map( 'intval', $query->posts ),
			'total' => (int) $query->found_posts,
		);
	}

	/**
	 * Pages whose title has the text typed, those starting with it first.
	 * Through the index, each word matches the start of a word in the title.
	 *
	 * @param string $search  Text typed.
	 * @param int    $limit   Most pages to return.
	 * @param int[]  $exclude Page IDs to leave out.
	 * @return list<array{id: int, parent: int, title: string, icon: string}>
	 */
	public function titles( string $search, int $limit, array $exclude = array() ): array {
		$query = Search_Index::boolean_query( $search );
		$ids   = '' === $query ? null : $this->index->title_ids( $query, $search, $limit, $exclude );

		if ( null === $ids ) {
			return $this->tree->find( $search, $limit, $exclude );
		}

		$pages = $this->tree->get( $ids );

		return array_values(
			array_map(
				static fn( int $id ): array => array_diff_key( $pages[ $id ], array( 'subpages' => true ) ),
				array_filter( $ids, static fn( int $id ): bool => isset( $pages[ $id ] ) )
			)
		);
	}

	/**
	 * The pages inside a page, at any level.
	 *
	 * @param int $page_id Page ID.
	 * @return int[]
	 */
	private function inside( int $page_id ): array {
		return array_values( array_diff( $this->tree->subtree( $page_id ), array( $page_id ) ) );
	}
}
