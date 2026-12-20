<?php
/**
 * Content anyone can see.
 *
 * @package Tinta
 */

namespace Tinta\Workspace;

defined( 'ABSPATH' ) || exit;

/**
 * Counts what a site already publishes, which workspace mode would hide from
 * logged-out visitors.
 */
final class Public_Content {

	/**
	 * The post and the page WordPress adds when it installs a site.
	 */
	private const SAMPLES = array(
		1 => 'post',
		2 => 'page',
	);

	/**
	 * Published posts, pages and items of other public post types, leaving out
	 * WordPress's sample post and page while they're unedited.
	 */
	public static function count(): int {
		$count = 0;

		foreach ( get_post_types( array( 'public' => true ) ) as $type ) {
			if ( 'attachment' !== $type ) {
				$count += (int) wp_count_posts( $type )->publish;
			}
		}

		return max( 0, $count - self::unedited_samples() );
	}

	/**
	 * How many of WordPress's sample post and page are still published as installed.
	 */
	private static function unedited_samples(): int {
		$samples = 0;

		foreach ( self::SAMPLES as $id => $type ) {
			$post = get_post( $id );

			if ( $post && $type === $post->post_type && 'publish' === $post->post_status && $post->post_modified_gmt === $post->post_date_gmt ) {
				++$samples;
			}
		}

		return $samples;
	}
}
