<?php
/**
 * Blocks to Markdown.
 *
 * @package Tinta
 */

namespace Tinta\Markdown;

use Tinta\Docs\Post_Type;
use Tinta\Workspace\Screen;
use WP_HTML_Tag_Processor;

defined( 'ABSPATH' ) || exit;

/**
 * Writes a page's blocks as Markdown. Blocks with no Markdown form (columns,
 * embeds, files, galleries, videos) are written as their own markup, which is
 * HTML, so nothing is dropped and `Block_Reader` reads them back unchanged.
 */
final class Block_Writer {

	/**
	 * Characters that stand for a task's checkbox, since lists have none.
	 */
	public const OPEN_TASK = '☐';

	public const DONE_TASK = '☑';

	/**
	 * Sets the writer of text inside blocks.
	 *
	 * @param Inline_Writer $inline Inline Markdown writer.
	 */
	public function __construct( private Inline_Writer $inline ) {}

	/**
	 * Writes blocks, a blank line apart.
	 *
	 * @param array<int, array<string, mixed>> $blocks Blocks.
	 */
	public function write( array $blocks ): string {
		$parts    = array();
		$previous = null;

		foreach ( $blocks as $block ) {
			$markdown = $this->block( $block );

			if ( '' === $markdown ) {
				continue;
			}

			if ( 'core/list' === $previous && 'core/list' === $block['blockName'] ) {
				$parts[] = '<!-- -->';
			}

			$parts[]  = $markdown;
			$previous = $block['blockName'];
		}

		return implode( "\n\n", $parts );
	}

	/**
	 * Writes a block, as its own markup when it has no Markdown form.
	 *
	 * @param array<string, mixed> $block Block.
	 */
	private function block( array $block ): string {
		return match ( $block['blockName'] ) {
			null                => trim( $block['innerHTML'] ),
			'core/paragraph'    => $this->paragraph( $block ),
			'core/heading'      => $this->heading( $block ),
			'core/list'         => $this->list( $block ),
			'core/quote'        => $this->quote( $block ),
			'core/code'         => $this->code( $block ),
			'core/preformatted' => self::fence( $this->plain_text( self::inner_html( $block['innerHTML'], 'pre' ) ), 'text' ),
			'core/image'        => $this->image( $block ),
			'core/separator'    => '---',
			'core/table'        => $this->table( $block ),
			'core/details'      => $this->details( $block ),
			'tinta/callout'     => $this->callout( $block ),
			'tinta/page-link'   => $this->page_link( $block ),
			default             => null,
		} ?? trim( serialize_block( $block ) );
	}

	/**
	 * A paragraph.
	 *
	 * @param array<string, mixed> $block Block.
	 */
	private function paragraph( array $block ): string {
		return self::escape_lines( $this->inline->write( self::inner_html( $block['innerHTML'], 'p' ) ) );
	}

	/**
	 * A heading, on one line.
	 *
	 * @param array<string, mixed> $block Block.
	 */
	private function heading( array $block ): string {
		$level = (int) ( $block['attrs']['level'] ?? 2 );
		$text  = self::one_line( $this->inline->write( self::inner_html( $block['innerHTML'], 'h' . $level ) ) );

		return '' === $text ? '' : str_repeat( '#', $level ) . ' ' . preg_replace( '/(?<=\s)(#+)$/', '\\\\$1', $text );
	}

	/**
	 * A list and the lists inside it; null when its items aren't blocks.
	 *
	 * @param array<string, mixed> $block Block.
	 */
	private function list( array $block ): ?string {
		if ( ! $block['innerBlocks'] ) {
			return null;
		}

		$is_ordered = ! empty( $block['attrs']['ordered'] );
		$number     = (int) ( $block['attrs']['start'] ?? 1 );
		$items      = array();

		foreach ( $block['innerBlocks'] as $item ) {
			$marker = $is_ordered ? max( 0, $number++ ) . '. ' : '- ';
			$lines  = array( str_replace( "\\\n\\\n", "\n\n", $this->list_item( $item ) ) );

			foreach ( $item['innerBlocks'] as $nested ) {
				$needs_space = '' !== $lines[0] && 1 !== (int) ( $nested['attrs']['start'] ?? 1 );
				$lines[]     = ( $needs_space ? "\n" : '' ) . $this->block( $nested );
			}

			$items[] = $marker . self::indent( implode( "\n", $lines ), str_repeat( ' ', strlen( $marker ) ) );
		}

		return implode( "\n", $items );
	}

	/**
	 * A list item's text, with its checkbox when it's a task.
	 *
	 * @param array<string, mixed> $item List item.
	 */
	private function list_item( array $item ): string {
		$text = self::escape_lines( $this->inline->write( self::inner_html( $item['innerHTML'], 'li' ) ) );

		if ( preg_match( '/^(?:' . self::OPEN_TASK . '|' . self::DONE_TASK . ')\s+(.*)$/su', $text, $task ) ) {
			return ( str_starts_with( $text, self::DONE_TASK ) ? '[x] ' : '[ ] ' ) . $task[1];
		}

		return (string) preg_replace( '/^\[(?=[ x]\]\s)/i', '\\[', $text );
	}

	/**
	 * A quote, with its citation as the last line.
	 *
	 * @param array<string, mixed> $block Block.
	 */
	private function quote( array $block ): string {
		$text     = $this->write( $block['innerBlocks'] );
		$citation = $this->inline->write( self::inner_html( $block['innerHTML'], 'cite' ) );

		if ( '' !== $citation ) {
			$text = trim( "{$text}\n\n— {$citation}" );
		}

		return '' === $text ? '' : self::quoted( $text );
	}

	/**
	 * A callout, as an alert.
	 *
	 * @param array<string, mixed> $block Block.
	 */
	private function callout( array $block ): string {
		return self::quoted( trim( Alerts::marker( (string) ( $block['attrs']['emoji'] ?? Alerts::DEFAULT_EMOJI ) ) . "\n" . $this->write( $block['innerBlocks'] ) ) );
	}

	/**
	 * Code, with the language its class names.
	 *
	 * @param array<string, mixed> $block Block.
	 */
	private function code( array $block ): string {
		preg_match( '/(?:^|\s)language-(\S+)/', (string) ( $block['attrs']['className'] ?? '' ), $language );

		return self::fence( $this->plain_text( self::inner_html( $block['innerHTML'], 'code' ) ), $language[1] ?? '' );
	}

	/**
	 * Text between fences longer than any run of backticks in it.
	 *
	 * @param string $text     Text.
	 * @param string $language Language.
	 */
	private static function fence( string $text, string $language ): string {
		$fence = str_repeat( '`', max( 3, Inline_Writer::longest_run( $text ) + 1 ) );

		return "{$fence}{$language}\n{$text}\n{$fence}";
	}

	/**
	 * An image, with its caption as the title and its link around it; null
	 * when the block has no image yet.
	 *
	 * @param array<string, mixed> $block Block.
	 */
	private function image( array $block ): ?string {
		$processor = new WP_HTML_Tag_Processor( $block['innerHTML'] );
		$href      = '';

		while ( $processor->next_tag() && 'IMG' !== $processor->get_tag() ) {
			$href = 'A' === $processor->get_tag() ? (string) $processor->get_attribute( 'href' ) : $href;
		}

		if ( 'IMG' !== $processor->get_tag() || ! $processor->get_attribute( 'src' ) ) {
			return null;
		}

		$image = Inline_Writer::image_markdown(
			(string) $processor->get_attribute( 'src' ),
			(string) $processor->get_attribute( 'alt' ),
			$this->plain_text( self::inner_html( $block['innerHTML'], 'figcaption' ) )
		);

		return $href ? "[{$image}](<{$href}>)" : $image;
	}

	/**
	 * A table, with its caption below it.
	 *
	 * @param array<string, mixed> $block Block.
	 */
	private function table( array $block ): string {
		$has_head = str_contains( $block['innerHTML'], '<thead' );
		$aligns   = array();
		$rows     = array();

		preg_match_all( '/<tr[^>]*>(.*?)<\/tr>/s', $block['innerHTML'], $table_rows );

		foreach ( $table_rows[1] as $row ) {
			preg_match_all( '/<(t[hd])([^>]*)>(.*?)<\/\1>/s', $row, $cells, PREG_SET_ORDER );

			$aligns = $aligns ? $aligns : array_map( static fn( array $cell ): string => preg_match( '/data-align="(\w+)"/', $cell[2], $align ) ? $align[1] : '', $cells );
			$rows[] = array_map( fn( array $cell ): string => str_replace( '|', '\|', self::one_line( $this->inline->write( $cell[3] ) ) ), $cells );
		}

		$columns = $rows ? max( array_map( 'count', $rows ) ) : 0;

		if ( ! $columns ) {
			return '';
		}

		$head = $has_head ? array_shift( $rows ) : array();
		$rule = array_map(
			static fn( string $align ): string => match ( $align ) {
				'center' => ':-:',
				'right'  => '--:',
				'left'   => ':--',
				default  => '---',
			},
			array_pad( $aligns, $columns, '' )
		);

		$lines   = array_map(
			static fn( array $cells ): string => '| ' . implode( ' | ', array_pad( $cells, $columns, '' ) ) . ' |',
			array( $head, $rule, ...$rows )
		);
		$caption = $this->inline->write( self::inner_html( $block['innerHTML'], 'figcaption' ) );

		return implode( "\n", $lines ) . ( '' === $caption ? '' : "\n\n{$caption}" );
	}

	/**
	 * A toggle, with its content as Markdown.
	 *
	 * @param array<string, mixed> $block Block.
	 */
	private function details( array $block ): string {
		$summary = trim( self::inner_html( $block['innerHTML'], 'summary' ) );
		$opening = empty( $block['attrs']['showContent'] ) ? '<details>' : '<details open>';
		$content = $this->write( $block['innerBlocks'] );

		return "{$opening}\n<summary>{$summary}</summary>\n\n" . ( '' === $content ? '' : "{$content}\n\n" ) . '</details>';
	}

	/**
	 * A link to a page, with its icon and title; null when the page is gone or
	 * the reader can't open it.
	 *
	 * @param array<string, mixed> $block Block.
	 */
	private function page_link( array $block ): ?string {
		$page = get_post( (int) ( $block['attrs']['pageId'] ?? 0 ) );

		if ( ! $page || Post_Type::NAME !== $page->post_type || 'trash' === $page->post_status || ! current_user_can( 'read_post', $page->ID ) ) {
			return null;
		}

		$icon  = (string) get_post_meta( $page->ID, Post_Type::ICON_META, true );
		$title = '' === $page->post_title ? __( 'Untitled', 'tinta' ) : $page->post_title;

		return sprintf( '[%s](%s)', trim( $icon . ' ' . $this->inline->write( esc_html( $title ) ) ), Screen::url( $page->ID ) );
	}

	/**
	 * HTML inside the first element with a tag, or an empty string.
	 *
	 * @param string $html HTML.
	 * @param string $tag  Tag.
	 */
	private static function inner_html( string $html, string $tag ): string {
		return preg_match( "/<{$tag}(?:\s[^>]*)?>(.*)<\/{$tag}>/s", $html, $found ) ? $found[1] : '';
	}

	/**
	 * Text of code or a caption: tags removed, entities decoded, line breaks kept.
	 *
	 * @param string $html HTML.
	 */
	private function plain_text( string $html ): string {
		$text = (string) preg_replace( array( '/<br\s*\/?>/i', '/<[^>]*>/' ), array( "\n", '' ), $html );

		return html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Puts text with line breaks on one line.
	 *
	 * @param string $text Markdown.
	 */
	private static function one_line( string $text ): string {
		return str_replace( "\\\n", '<br>', $text );
	}

	/**
	 * Escapes what Markdown would read as a block at the start of a line.
	 *
	 * @param string $text Markdown of a paragraph.
	 */
	private static function escape_lines( string $text ): string {
		$patterns = array(
			'/^(#{1,6}(?:\s|$)|>|[-+*](?:\s|$)|[=-]+\s*$|([-_*])(?:\s*\2){2,}\s*$|~{3,}|\|?[ :|-]*-[ :|-]*$)/m' => '\\\\$1',
			'/^(\d{1,9})([.)])(?=\s|$)/m'      => '$1\\\\$2',
			'/^\[(?=(?:![a-z]+|[^\]]+\]:))/im' => '\\[',
		);

		return (string) preg_replace( array_keys( $patterns ), array_values( $patterns ), $text );
	}

	/**
	 * Indents every line but the first.
	 *
	 * @param string $text   Markdown.
	 * @param string $indent Indentation.
	 */
	private static function indent( string $text, string $indent ): string {
		return (string) preg_replace( '/\n(?!\n|$)/', "\n{$indent}", $text );
	}

	/**
	 * Marks every line as quoted.
	 *
	 * @param string $text Markdown.
	 */
	private static function quoted( string $text ): string {
		return implode( "\n", array_map( static fn( string $line ): string => rtrim( "> {$line}" ), explode( "\n", $text ) ) );
	}
}
