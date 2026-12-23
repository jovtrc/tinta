<?php
/**
 * Plain text in databases.
 *
 * @package Tinta
 */

namespace Tinta\Databases;

defined( 'ABSPATH' ) || exit;

/**
 * Text people type in a database: the names of properties, options and views,
 * and the values of text properties. It's kept as typed and escaped where it's
 * shown. Core's `sanitize_text_field()` and `sanitize_textarea_field()` don't
 * fit it, as they're for text that may be HTML: `<channel>` and the `%20` of a
 * link would be lost, and `a < b` would become `a &lt; b`.
 */
final class Plain_Text {

	/**
	 * Text in one or more lines.
	 *
	 * @param string $text Text.
	 */
	public static function lines( string $text ): string {
		return trim( wp_check_invalid_utf8( $text ) );
	}

	/**
	 * Text in one line, like a name.
	 *
	 * @param string $text Text.
	 */
	public static function line( string $text ): string {
		return self::lines( (string) preg_replace( '/[\r\n\t ]+/', ' ', $text ) );
	}
}
