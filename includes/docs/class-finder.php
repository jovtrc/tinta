<?php
/**
 * Finding pages.
 *
 * @package Tinta
 */

namespace Tinta\Docs;

use Tinta\Databases\Row_Filter;
use Tinta\Databases\Row_Order;
use Tinta\Databases\Schema;
use Tinta\Databases\Values;
use Tinta\Search\Search_Index;
use WP_Error;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Finds pages by text, by the page they're in, by when they changed and, in
 * a database, by their values. Text goes through the search index when it can
 * answer, and through core's `LIKE` search otherwise: also with values, which
 * leave few pages to look in. Callers check capabilities.
 *
 * @phpstan-type Filters array{search: string, inside: int, changed_since: string, order_by: string, limit: int, offset: int, where?: list<array<string, mixed>>, sort_by?: string, descending?: bool}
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
	 * @param array $filters Filters; empty ones don't apply. With `where` or `sort_by`, `inside` is a database, and only its own pages are found.
	 * @phpstan-param Filters $filters
	 * @return array{ids: int[], total: int}|WP_Error
	 */
	public function find( array $filters ): array|WP_Error {
		$row_args = self::row_args( $filters );

		if ( is_wp_error( $row_args ) ) {
			return $row_args;
		}

		$since = $filters['changed_since'] ? gmdate( 'Y-m-d H:i:s', (int) rest_parse_date( $filters['changed_since'] ) ) : '';
		$query = '' === $filters['search'] || $row_args ? '' : Search_Index::boolean_query( $filters['search'] );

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
		$args   = $row_args + array(
			'post_type'              => Post_Type::NAME,
			'post_status'            => 'private',
			's'                      => $filters['search'],
			'orderby'                => $orders[ $filters['order_by'] ],
			'posts_per_page'         => min( self::MAX_RESULTS, $filters['limit'] ),
			'offset'                 => $filters['offset'],
			'fields'                 => 'ids',
			'update_post_term_cache' => false,
		);

		if ( $filters['inside'] && ! $row_args ) {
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
	 * The `WP_Query` arguments that find a database's pages by their values
	 * and sort them by a property; none without either.
	 *
	 * @param array $filters Filters.
	 * @phpstan-param Filters $filters
	 * @return array<string, mixed>|WP_Error
	 */
	private static function row_args( array $filters ): array|WP_Error {
		$where   = $filters['where'] ?? array();
		$sort_by = $filters['sort_by'] ?? '';

		if ( ! $where && '' === $sort_by ) {
			return array();
		}

		$schema = Schema::get( $filters['inside'] );

		if ( ! $schema ) {
			return new WP_Error( 'tinta_not_a_database', __( 'Only a database’s pages have values to find and sort them by. Put a database’s ID in inside.', 'tinta' ), array( 'status' => 400 ) );
		}

		$properties = Schema::by_id( $schema );

		if ( '' !== $sort_by && ! isset( $properties[ $sort_by ] ) ) {
			return Values::unknown_property( $sort_by, $properties );
		}

		$filter = Row_Filter::query_args( $filters['inside'], $where );
		$order  = '' === $sort_by ? array() : Row_Order::query_args( $filters['inside'], $properties[ $sort_by ], empty( $filters['descending'] ) ? 'ASC' : 'DESC' );

		return is_wp_error( $filter ) ? $filter : $filter + $order + array( 'post_parent' => $filters['inside'] );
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
