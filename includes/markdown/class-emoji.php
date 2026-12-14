<?php
/**
 * Emoji at the start of a text.
 *
 * @package Tinta
 */

namespace Tinta\Markdown;

defined( 'ABSPATH' ) || exit;

/**
 * Finds emoji, which Markdown has no syntax for: a page's icon before its
 * title, and a callout's before its text.
 */
final class Emoji {

	/**
	 * Characters that make a grapheme an emoji: pictographs, flags, symbols
	 * that have an emoji form, keycaps and the emoji variation selector.
	 */
	private const PATTERN = '/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{20E3}\x{FE0F}\x{231A}-\x{23FF}]/u';

	/**
	 * The emoji a text starts with, or an empty string.
	 *
	 * @param string $text Text.
	 */
	public static function leading( string $text ): string {
		return preg_match( '/^\X(?=\s|$)/u', $text, $first ) && preg_match( self::PATTERN, $first[0] ) ? $first[0] : '';
	}
}
