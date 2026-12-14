<?php
/**
 * Tinta's abilities.
 *
 * @package Tinta
 */

namespace Tinta\Abilities;

use WP_Ability;

defined( 'ABSPATH' ) || exit;

/**
 * Registers Tinta's abilities with WordPress, so AI clients can read and write
 * pages as the person they're signed in as, through the MCP Adapter plugin.
 */
final class Registry {

	private const CATEGORY = 'tinta';

	/**
	 * Sets the abilities.
	 *
	 * @param Read_Abilities  $read  Abilities that read pages.
	 * @param Write_Abilities $write Abilities that write pages.
	 */
	public function __construct( private Read_Abilities $read, private Write_Abilities $write ) {}

	/**
	 * Hooks registration.
	 */
	public function register(): void {
		add_action( 'wp_abilities_api_categories_init', array( $this, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( $this, 'register_abilities' ) );
	}

	/**
	 * Registers the category.
	 */
	public function register_category(): void {
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Tinta workspace', 'tinta' ),
				'description' => __( 'Reading and writing pages of the team’s wiki.', 'tinta' ),
			)
		);
	}

	/**
	 * Registers the abilities.
	 */
	public function register_abilities(): void {
		foreach ( array_merge( $this->read->definitions(), $this->write->definitions() ) as $name => $ability ) {
			$ability['category'] = self::CATEGORY;
			$ability['meta']     = array(
				'public'      => true,
				'annotations' => $ability['annotations'] + array( 'open_world' => false ),
			);
			unset( $ability['annotations'] );

			// WordPress 7.1 doesn't know it; the permission callbacks check the same.
			if ( ! property_exists( WP_Ability::class, 'required_capabilities' ) ) {
				unset( $ability['required_capabilities'] );
			}

			wp_register_ability( self::CATEGORY . "/{$name}", $ability );
		}
	}
}
