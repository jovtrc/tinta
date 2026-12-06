<?php
/**
 * Tests for Roles.
 *
 * @package Tinta
 */

namespace Tinta\Tests\Roles;

use Tinta\Roles\Roles;
use WP_UnitTestCase;

/**
 * Member and Viewer show in the site's language wherever WordPress names roles.
 *
 * @covers \Tinta\Roles\Roles
 */
final class Roles_Test extends WP_UnitTestCase {

	/**
	 * Stands in for Tinta's Brazilian Portuguese translations.
	 */
	public function set_up(): void {
		parent::set_up();

		add_filter(
			'gettext_tinta',
			static fn( string $translation, string $text ): string => array(
				'Member' => 'Membro',
				'Viewer' => 'Leitor',
			)[ $text ] ?? $translation,
			10,
			2
		);
	}

	/**
	 * Core's role names use Tinta's translations for Member and Viewer.
	 */
	public function test_role_names_use_tintas_translations(): void {
		$names = wp_roles()->get_names();

		$this->assertSame( 'Membro', translate_user_role( $names[ Roles::MEMBER ] ) );
		$this->assertSame( 'Leitor', translate_user_role( $names[ Roles::VIEWER ] ) );
	}

	/**
	 * Other roles, other contexts and core's own translations stay as they are.
	 */
	public function test_everything_else_is_left_alone(): void {
		$this->assertSame( 'Administrator', translate_user_role( 'Administrator' ) );
		$this->assertSame( 'Member', ( new Roles() )->translate_name( 'Member', 'Member', 'Membership level' ) );

		add_filter(
			'gettext_with_context_default',
			static fn( string $translation, string $text ): string => 'Member' === $text ? 'Sócio' : $translation,
			5,
			2
		);

		$this->assertSame( 'Sócio', translate_user_role( 'Member' ) );
	}
}
