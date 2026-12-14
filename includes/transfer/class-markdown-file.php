<?php
/**
 * A page as a Markdown file.
 *
 * @package Tinta
 */

namespace Tinta\Transfer;

use Tinta\Markdown\Converter;
use Tinta\Markdown\Emoji;

defined( 'ABSPATH' ) || exit;

/**
 * A page's file starts with its icon and title as a heading, then its content.
 * Files from other tools may have the title in front matter or only in the name.
 */
final class Markdown_File {

	/**
	 * Sets the converter titles go through.
	 *
	 * @param Converter $converter Converts Markdown.
	 */
	public function __construct( private Converter $converter ) {}

	/**
	 * Writes a file.
	 *
	 * @param string $title Title.
	 * @param string $icon  Emoji, or an empty string.
	 * @param string $body  Content as Markdown.
	 */
	public function write( string $title, string $icon, string $body ): string {
		$heading = trim( $icon . ' ' . $this->converter->text_to_markdown( $title ) );

		return trim( ( '' === $heading ? '' : "# {$heading}\n\n" ) . $body, "\n" ) . "\n";
	}

	/**
	 * Reads a file.
	 *
	 * @param string $name     File name, without folders or extension.
	 * @param string $markdown Markdown.
	 * @return array{title: string, icon: string, body: string}
	 */
	public function read( string $name, string $markdown ): array {
		$markdown = str_replace( array( "\xEF\xBB\xBF", "\r\n", "\r" ), array( '', "\n", "\n" ), $markdown );
		$fields   = array();

		if ( preg_match( '/^---\n(.*?)\n(?:---|\.\.\.)(?:\n|$)/s', $markdown, $front_matter ) ) {
			$fields   = $this->fields( $front_matter[1] );
			$markdown = substr( $markdown, strlen( $front_matter[0] ) );
		}

		$heading = preg_match( '/^\s*#[ \t]+(\S.*?)(?:[ \t]+#+)?[ \t]*(?:\n|$)/', $markdown, $found ) ? $this->converter->to_text( $found[1] ) : '';
		$emoji   = Emoji::leading( $heading );
		$title   = trim( substr( $heading, strlen( $emoji ) ) );

		if ( '' !== $heading && in_array( $fields['title'] ?? $title, array( $title, $heading ), true ) ) {
			$markdown = substr( $markdown, strlen( $found[0] ) );
		} else {
			$title = $fields['title'] ?? self::title_from_name( $name );
		}

		return array(
			'title' => $title,
			'icon'  => $emoji ? $emoji : Emoji::leading( $fields['icon'] ?? '' ),
			'body'  => trim( $markdown, "\n" ),
		);
	}

	/**
	 * A title from a file's or folder's name, without the ID Notion adds.
	 *
	 * @param string $name Name.
	 */
	public static function title_from_name( string $name ): string {
		return trim( (string) preg_replace( '/ [0-9a-f]{32}$/', '', $name ) );
	}

	/**
	 * Simple `name: value` lines of front matter; lists and nested values are left out.
	 *
	 * @param string $yaml Front matter.
	 * @return array<string, string>
	 */
	private function fields( string $yaml ): array {
		preg_match_all( '/^([A-Za-z][\w-]*):[ \t]+(\S.*?)[ \t]*$/m', $yaml, $lines, PREG_SET_ORDER );

		return array_map(
			static fn( string $value ): string => (string) preg_replace( '/^(["\'])(.*)\1$/', '$2', $value ),
			array_change_key_case( array_column( $lines, 2, 1 ) )
		);
	}
}
