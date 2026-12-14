<?php
/**
 * Tests for editing a page as Markdown.
 *
 * @package Tinta
 */

namespace Tinta\Tests\Markdown;

use Tinta\Markdown\Converter;
use WP_UnitTestCase;

/**
 * What Markdown can't say (notes, colors, sizes) survives when a page's Markdown is edited.
 *
 * @covers \Tinta\Markdown\Merger
 * @covers \Tinta\Markdown\Converter
 */
final class Merger_Test extends WP_UnitTestCase {

	private const COLORED = "<!-- wp:paragraph {\"textColor\":\"vivid-red\"} -->\n<p class=\"has-vivid-red-color has-text-color\">Red</p>\n<!-- /wp:paragraph -->";

	private const NOTED = "<!-- wp:paragraph {\"metadata\":{\"noteId\":7}} -->\n<p>Noted</p>\n<!-- /wp:paragraph -->";

	private const PLAIN = "<!-- wp:paragraph -->\n<p>Plain</p>\n<!-- /wp:paragraph -->";

	/**
	 * Nothing changes when the Markdown didn't.
	 */
	public function test_same_markdown_keeps_everything(): void {
		$content = self::COLORED . "\n\n" . self::NOTED . "\n\n" . self::PLAIN;

		$this->assertSame( $content, $this->edit( $content, "Red\n\nNoted\n\nPlain" ) );
	}

	/**
	 * Blocks around an edit stay as they were.
	 */
	public function test_keeps_blocks_around_an_edit(): void {
		$this->assertSame(
			self::COLORED . "\n\n<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">New</h2>\n<!-- /wp:heading -->\n\n" . self::NOTED,
			$this->edit( self::COLORED . "\n\n" . self::PLAIN . "\n\n" . self::NOTED, "Red\n\n## New\n\nNoted" )
		);
	}

	/**
	 * A note stays on its block when the block's text changes.
	 */
	public function test_keeps_notes_on_edited_blocks(): void {
		$this->assertSame(
			self::PLAIN . "\n\n" . str_replace( 'Noted', 'Reworded', self::NOTED ),
			$this->edit( self::PLAIN . "\n\n" . self::NOTED, "Plain\n\nReworded" )
		);
	}

	/**
	 * A note inside a container stays when something else in it changes.
	 */
	public function test_keeps_notes_inside_containers(): void {
		$quote = static fn( string $content ): string => "<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\">{$content}</blockquote>\n<!-- /wp:quote -->";

		$this->assertSame(
			$quote( self::NOTED . "\n\n" . str_replace( 'Plain', 'Changed', self::PLAIN ) ),
			$this->edit( $quote( self::NOTED . "\n\n" . self::PLAIN ), "> Noted\n>\n> Changed" )
		);
	}

	/**
	 * Blocks that only changed places keep their styles and notes.
	 */
	public function test_keeps_moved_blocks(): void {
		$this->assertSame(
			self::NOTED . "\n\n" . self::PLAIN . "\n\n" . self::COLORED,
			$this->edit( self::COLORED . "\n\n" . self::NOTED . "\n\n" . self::PLAIN, "Noted\n\nPlain\n\nRed" )
		);
	}

	/**
	 * A removed block takes its note with it, instead of passing it to another kind of block.
	 */
	public function test_does_not_pass_notes_to_other_blocks(): void {
		$this->assertStringNotContainsString( 'noteId', $this->edit( self::PLAIN . "\n\n" . self::NOTED, "Plain\n\n## Title" ) );
	}

	/**
	 * Saves new Markdown over a page's content.
	 *
	 * @param string $content  Block markup.
	 * @param string $markdown New Markdown.
	 */
	private function edit( string $content, string $markdown ): string {
		return ( new Converter() )->merge( $content, $markdown );
	}
}
