<?php
/**
 * Callouts in Markdown.
 *
 * @package Tinta
 */

namespace Tinta\Markdown;

defined( 'ABSPATH' ) || exit;

/**
 * Callouts are written as GitHub alerts (`> [!NOTE]`). Each kind of alert has
 * its emoji; a callout with another emoji writes it after the marker.
 */
final class Alerts {

	/**
	 * The callout block's default emoji.
	 */
	public const DEFAULT_EMOJI = '💡';

	/**
	 * GitHub's alerts first, then the other names note-taking apps use.
	 */
	private const EMOJIS = array(
		'TIP'       => self::DEFAULT_EMOJI,
		'NOTE'      => 'ℹ️',
		'IMPORTANT' => '❗',
		'WARNING'   => '⚠️',
		'CAUTION'   => '🛑',
		'INFO'      => 'ℹ️',
		'SUCCESS'   => '✅',
		'QUESTION'  => '❓',
		'DANGER'    => '🛑',
		'BUG'       => '🐛',
	);

	/**
	 * The alert's first line for a callout's emoji.
	 *
	 * @param string $emoji Emoji.
	 */
	public static function marker( string $emoji ): string {
		$kind = array_search( $emoji, array_slice( self::EMOJIS, 0, 5 ), true );

		return $kind ? "[!{$kind}]" : "[!NOTE] {$emoji}";
	}

	/**
	 * Reads an alert's first line.
	 *
	 * @param string $line First line of a quote.
	 * @return array{emoji: string, title: string}|null Null when it isn't an alert.
	 */
	public static function parse( string $line ): ?array {
		if ( ! preg_match( '/^\[!([a-z]+)\][-+]?\s*(.*)$/iu', trim( $line ), $found ) ) {
			return null;
		}

		$emoji = Emoji::leading( $found[2] );

		return array(
			'emoji' => $emoji ? $emoji : ( self::EMOJIS[ strtoupper( $found[1] ) ] ?? self::DEFAULT_EMOJI ),
			'title' => trim( substr( $found[2], strlen( $emoji ) ) ),
		);
	}
}
