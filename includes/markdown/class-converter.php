<?php
/**
 * Pages as Markdown.
 *
 * @package Tinta
 */

namespace Tinta\Markdown;

defined( 'ABSPATH' ) || exit;

/**
 * Converts a page's content to Markdown and back. WordPress has no converter
 * of its own on the server, in either direction.
 */
final class Converter {

	/**
	 * Blocks to Markdown.
	 *
	 * @var Block_Writer
	 */
	private Block_Writer $writer;

	/**
	 * Markdown to blocks.
	 *
	 * @var Block_Reader
	 */
	private Block_Reader $reader;

	/**
	 * Edited Markdown back into a page.
	 *
	 * @var Merger
	 */
	private Merger $merger;

	/**
	 * Sets up both directions.
	 */
	public function __construct() {
		$this->writer = new Block_Writer( new Inline_Writer( new Inline_Reader() ) );
		$this->reader = new Block_Reader( new Inline_Reader() );
		$this->merger = new Merger( $this->writer );
	}

	/**
	 * A page's content as Markdown.
	 *
	 * @param string $content Block markup.
	 */
	public function to_markdown( string $content ): string {
		return $this->writer->write( self::parse( $content ) );
	}

	/**
	 * Markdown as a page's content. It may come from anywhere, so its HTML is
	 * limited to what WordPress allows in posts, whoever saves it.
	 *
	 * @param string $markdown Markdown.
	 */
	public function to_blocks( string $markdown ): string {
		return wp_kses_post( serialize_blocks( $this->reader->read( wp_scrub_utf8( $markdown ) ) ) );
	}

	/**
	 * A page's content after its Markdown was edited, keeping what Markdown can't say.
	 *
	 * @param string $content  Current block markup.
	 * @param string $markdown New Markdown for the whole page.
	 */
	public function merge( string $content, string $markdown ): string {
		return serialize_blocks( $this->merger->merge( self::parse( $content ), self::parse( $this->to_blocks( $markdown ) ) ) );
	}

	/**
	 * Blocks of some markup, without the empty ones the parser finds between them.
	 *
	 * @param string $content Block markup.
	 * @return list<array<string, mixed>>
	 */
	private static function parse( string $content ): array {
		return array_values( array_filter( parse_blocks( $content ), static fn( array $block ): bool => null !== $block['blockName'] || '' !== trim( $block['innerHTML'] ) ) );
	}
}
