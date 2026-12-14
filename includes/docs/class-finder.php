<?php
/**
 * Finding pages.
 *
 * @package Tinta
 */

namespace Tinta\Docs;

use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Finds pages by text, by the page they're in and by when they changed.
 * Callers check capabilities.
 */
final class Finder {

	/**
	 * Most pages found at once.
	 */
	public const MAX_RESULTS = 50;

	/**
	 * Sets the tree that says what's inside a page.
	 *
	 * @param Tree $tree Page tree.
	 */
	public function __construct( private Tree $tree ) {}

	/**
	 * Finds pages.
	 *
	 * @param array{search: string, inside: int, changed_since: string, order_by: string, limit: int, offset: int} $filters Filters; empty ones don't apply.
	 * @return array{ids: int[], total: int}
	 */
	public function find( array $filters ): array {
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
			$inside           = array_diff( $this->tree->subtree( $filters['inside'] ), array( $filters['inside'] ) );
			$args['post__in'] = $inside ? $inside : array( 0 );
		}

		if ( $filters['changed_since'] ) {
			$args['date_query'] = array(
				array(
					'column'    => 'post_modified_gmt',
					'after'     => gmdate( 'Y-m-d H:i:s', (int) rest_parse_date( $filters['changed_since'] ) ),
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
}
