<?php
/**
 * Page freshness over Heartbeat.
 *
 * @package Tinta
 */

namespace Tinta\Docs;

defined( 'ABSPATH' ) || exit;

/**
 * Tells an open editor when its page last changed, so it loads what an AI
 * client changed under the same person's lock.
 */
final class Page_Pulse {

	/**
	 * Hooks Heartbeat.
	 */
	public function register(): void {
		add_filter( 'heartbeat_received', array( $this, 'send_modified' ), 10, 2 );
	}

	/**
	 * Adds when the page the workspace has open last changed.
	 *
	 * @param array<string, mixed> $response Heartbeat response.
	 * @param array<string, mixed> $data     Data the browser sent.
	 * @return array<string, mixed>
	 */
	public function send_modified( array $response, array $data ): array {
		$page_id = absint( $data['tinta_page'] ?? 0 );

		if ( Post_Type::is_page( $page_id ) && current_user_can( 'edit_post', $page_id ) ) {
			$response['tinta_page'] = array(
				'id'       => $page_id,
				'modified' => self::modified( $page_id ),
			);
		}

		return $response;
	}

	/**
	 * When a page last changed, written like `modified_gmt` in core's REST API.
	 *
	 * @param int $page_id Page ID.
	 */
	public static function modified( int $page_id ): string {
		return (string) mysql_to_rfc3339( get_post_field( 'post_modified_gmt', $page_id, 'raw' ) );
	}
}
