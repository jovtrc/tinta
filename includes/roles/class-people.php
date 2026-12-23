<?php
/**
 * The people who edit pages.
 *
 * @package Tinta
 */

namespace Tinta\Roles;

defined( 'ABSPATH' ) || exit;

/**
 * Who can edit pages: the people notes mention and people properties name.
 */
final class People {

	private const MAX = 200;

	/**
	 * People whose role can edit pages, by name; nobody when no role can (an
	 * empty role list would match everyone).
	 *
	 * @return list<array{id: int, name: string}>
	 */
	public static function editors(): array {
		$roles = array_keys(
			array_filter(
				wp_roles()->roles,
				static fn( array $role ): bool => ! empty( $role['capabilities']['edit_tinta_docs'] )
			)
		);

		$users = $roles ? get_users(
			array(
				'role__in' => $roles,
				'orderby'  => 'display_name',
				'number'   => self::MAX,
				'fields'   => array( 'ID', 'display_name' ),
			)
		) : array();

		return array_map(
			static fn( object $user ): array => array(
				'id'   => (int) $user->ID,
				'name' => (string) $user->display_name,
			),
			$users
		);
	}
}
