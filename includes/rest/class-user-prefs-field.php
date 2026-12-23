<?php
/**
 * Workspace preferences per user.
 *
 * @package Tinta
 */

namespace Tinta\Rest;

use Tinta\Databases\Views;
use Tinta\Docs\Post_Type;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * The `tinta_prefs` field on users: pinned and recent pages, expanded tree
 * branches, recently used emoji, the view last open on each database and
 * fullscreen mode. One user option per site, so each site of a network keeps
 * its own. Users read and change only their own.
 * Saving drops pages that are gone or in the trash from the page lists.
 */
final class User_Prefs_Field {

	public const NAME = 'tinta_prefs';

	/**
	 * Most items each list keeps.
	 */
	private const LIMITS = array(
		'pinned'   => 50,
		'recent'   => 10,
		'expanded' => 500,
		'emojis'   => 16,
	);

	private const MAX_VIEWS = 100;

	/**
	 * Settings that are on or off, and off by default.
	 */
	private const FLAGS = array( 'fullscreen' );

	/**
	 * Hooks the field registration.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_field' ) );
	}

	/**
	 * Registers the field.
	 */
	public function register_field(): void {
		$ids = static fn( int $max ): array => array(
			'type'     => 'array',
			'items'    => array( 'type' => 'integer' ),
			'maxItems' => $max,
		);

		register_rest_field(
			'user',
			self::NAME,
			array(
				'get_callback'    => array( $this, 'get_prefs' ),
				'update_callback' => array( $this, 'update_prefs' ),
				'schema'          => array(
					'description'          => __( 'Workspace preferences on this site.', 'tinta' ),
					'type'                 => 'object',
					'context'              => array( 'edit' ),
					'additionalProperties' => false,
					'properties'           => array(
						'pinned'     => $ids( self::LIMITS['pinned'] ),
						'recent'     => $ids( self::LIMITS['recent'] ),
						'expanded'   => $ids( self::LIMITS['expanded'] ),
						'emojis'     => array(
							'type'     => 'array',
							'items'    => array(
								'type'      => 'string',
								'maxLength' => 16,
							),
							'maxItems' => self::LIMITS['emojis'],
						),
						'views'      => array(
							'type'                 => 'object',
							'additionalProperties' => array(
								'type'    => 'string',
								'pattern' => Views::ID_PATTERN,
							),
						),
						'fullscreen' => array( 'type' => 'boolean' ),
					),
				),
			)
		);
	}

	/**
	 * The current user's own preferences; nobody else's.
	 *
	 * @param array<string, mixed> $user User as prepared for the response.
	 * @return array<string, array<array-key, int|string>|bool>|null
	 */
	public function get_prefs( array $user ): ?array {
		return get_current_user_id() === (int) $user['id'] ? self::read( (int) $user['id'] ) : null;
	}

	/**
	 * Saves what was sent; the rest stays as it is.
	 *
	 * @param mixed   $value Lists to save.
	 * @param WP_User $user  User being updated.
	 * @return true|WP_Error
	 */
	public function update_prefs( $value, WP_User $user ) {
		if ( get_current_user_id() !== $user->ID ) {
			return new WP_Error( 'rest_forbidden', __( 'Sorry, you can only change your own preferences.', 'tinta' ), array( 'status' => 403 ) );
		}

		$prefs = array_merge( self::read( $user->ID ), array_intersect_key( (array) $value, self::LIMITS + array( 'views' => true ) + array_flip( self::FLAGS ) ) );
		update_user_option( $user->ID, self::NAME, self::without_gone_pages( self::clean( $prefs ) ) );

		return true;
	}

	/**
	 * A user's preferences on the current site, every one present.
	 *
	 * @param int $user_id User ID.
	 * @return array<string, array<array-key, int|string>|bool>
	 */
	public static function read( int $user_id ): array {
		$stored = get_user_option( self::NAME, $user_id );

		return self::clean( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Drops pages that are gone or in the trash from the page lists.
	 *
	 * @param array<string, array<array-key, int|string>|bool> $prefs Clean preferences.
	 * @return array<string, array<array-key, int|string>|bool>
	 */
	private static function without_gone_pages( array $prefs ): array {
		global $wpdb;

		$lists = array( 'pinned', 'recent', 'expanded' );
		$ids   = array_unique( array_merge( ...array_map( static fn( string $name ): array => (array) $prefs[ $name ], $lists ) ) );

		if ( ! $ids ) {
			return $prefs;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- IDs only, on save; $in holds integers.
		$in    = implode( ',', array_map( 'intval', $ids ) );
		$pages = array_flip(
			array_map(
				'intval',
				$wpdb->get_col(
					$wpdb->prepare(
						"SELECT ID FROM {$wpdb->posts} WHERE ID IN ({$in}) AND post_type = %s AND post_status = 'private'",
						Post_Type::NAME
					)
				)
			)
		);
		// phpcs:enable

		foreach ( $lists as $list ) {
			$prefs[ $list ] = array_values( array_filter( (array) $prefs[ $list ], static fn( $id ): bool => isset( $pages[ $id ] ) ) );
		}

		return $prefs;
	}

	/**
	 * Keeps known lists, unique values, within their limits, the last views
	 * chosen, and known flags.
	 *
	 * @param array<string, mixed> $prefs Raw preferences.
	 * @return array<string, array<array-key, int|string>|bool>
	 */
	private static function clean( array $prefs ): array {
		$clean = array();

		foreach ( self::LIMITS as $list => $limit ) {
			$values         = array_values( (array) ( $prefs[ $list ] ?? array() ) );
			$values         = 'emojis' === $list ? array_map( 'sanitize_text_field', $values ) : array_filter( array_map( 'absint', $values ) );
			$clean[ $list ] = array_slice( array_values( array_unique( $values ) ), 0, $limit );
		}

		$clean['views'] = array_slice( array_filter( (array) ( $prefs['views'] ?? array() ), 'is_string' ), -self::MAX_VIEWS, null, true );

		foreach ( self::FLAGS as $flag ) {
			$clean[ $flag ] = (bool) ( $prefs[ $flag ] ?? false );
		}

		return $clean;
	}
}
