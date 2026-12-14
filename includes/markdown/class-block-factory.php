<?php
/**
 * Blocks built in PHP.
 *
 * @package Tinta
 */

namespace Tinta\Markdown;

defined( 'ABSPATH' ) || exit;

/**
 * Builds blocks, in the shape `parse_blocks()` returns, with exactly the markup
 * the editor saves, so the editor opens them as its own.
 */
final class Block_Factory {

	/**
	 * A paragraph.
	 *
	 * @param string $html Inline HTML.
	 * @return array<string, mixed>
	 */
	public static function paragraph( string $html ): array {
		return self::block( 'core/paragraph', array(), "<p>{$html}</p>" );
	}

	/**
	 * A heading. Level 2 is the block's default, so it isn't an attribute.
	 *
	 * @param int    $level Level, from 1 to 6.
	 * @param string $html  Inline HTML.
	 * @return array<string, mixed>
	 */
	public static function heading( int $level, string $html ): array {
		return self::block( 'core/heading', 2 === $level ? array() : array( 'level' => $level ), "<h{$level} class=\"wp-block-heading\">{$html}</h{$level}>" );
	}

	/**
	 * A list.
	 *
	 * @param array<int, array<string, mixed>> $items      List items.
	 * @param bool                             $is_ordered Whether it's numbered.
	 * @param int                              $start      First number.
	 * @return array<string, mixed>
	 */
	public static function list( array $items, bool $is_ordered, int $start = 1 ): array {
		$has_start = $is_ordered && 1 !== $start;
		$tag       = $is_ordered ? 'ol' : 'ul';
		$attrs     = array_filter(
			array(
				'ordered' => $is_ordered,
				'start'   => $has_start ? $start : null,
			),
			static fn( $value ): bool => null !== $value && false !== $value
		);

		return self::container( 'core/list', $attrs, "<{$tag}" . ( $has_start ? " start=\"{$start}\"" : '' ) . ' class="wp-block-list">', $items, "</{$tag}>" );
	}

	/**
	 * A list item, with the lists inside it.
	 *
	 * @param string                           $html  Inline HTML.
	 * @param array<int, array<string, mixed>> $lists Nested lists.
	 * @return array<string, mixed>
	 */
	public static function list_item( string $html, array $lists = array() ): array {
		return self::container( 'core/list-item', array(), "<li>{$html}", $lists, '</li>' );
	}

	/**
	 * A quote.
	 *
	 * @param array<int, array<string, mixed>> $blocks Content.
	 * @return array<string, mixed>
	 */
	public static function quote( array $blocks ): array {
		return self::container( 'core/quote', array(), '<blockquote class="wp-block-quote">', $blocks, '</blockquote>' );
	}

	/**
	 * A callout.
	 *
	 * @param string                           $emoji  Emoji.
	 * @param array<int, array<string, mixed>> $blocks Content.
	 * @return array<string, mixed>
	 */
	public static function callout( string $emoji, array $blocks ): array {
		return self::container(
			'tinta/callout',
			Alerts::DEFAULT_EMOJI === $emoji ? array() : array( 'emoji' => $emoji ),
			'<div class="wp-block-tinta-callout"><span class="wp-block-tinta-callout__emoji" aria-hidden="true">' . esc_html( $emoji ) . '</span><div class="wp-block-tinta-callout__content">',
			$blocks,
			'</div></div>'
		);
	}

	/**
	 * A toggle.
	 *
	 * @param string                           $summary Inline HTML of the line that always shows.
	 * @param array<int, array<string, mixed>> $blocks  Content.
	 * @param bool                             $is_open Whether it starts open.
	 * @return array<string, mixed>
	 */
	public static function details( string $summary, array $blocks, bool $is_open ): array {
		return self::container(
			'core/details',
			$is_open ? array( 'showContent' => true ) : array(),
			'<details class="wp-block-details"' . ( $is_open ? ' open' : '' ) . "><summary>{$summary}</summary>",
			$blocks,
			'</details>'
		);
	}

	/**
	 * Code. The language, which the block has no setting for, is a class, as
	 * syntax highlighters expect. Square brackets are escaped, as the editor
	 * does, so WordPress doesn't run shortcodes in code.
	 *
	 * @param string $code     Code.
	 * @param string $language Language, if known.
	 * @return array<string, mixed>
	 */
	public static function code( string $code, string $language = '' ): array {
		$language = sanitize_html_class( $language );
		$class    = $language ? "language-{$language}" : '';

		return self::block(
			'core/code',
			$class ? array( 'className' => $class ) : array(),
			'<pre class="' . trim( "wp-block-code {$class}" ) . '"><code>' . self::escape_code( $code ) . '</code></pre>'
		);
	}

	/**
	 * Preformatted text.
	 *
	 * @param string $text Text.
	 * @return array<string, mixed>
	 */
	public static function preformatted( string $text ): array {
		return self::block( 'core/preformatted', array(), '<pre class="wp-block-preformatted">' . self::escape_code( $text ) . '</pre>' );
	}

	/**
	 * A separator.
	 *
	 * @return array<string, mixed>
	 */
	public static function separator(): array {
		return self::block( 'core/separator', array(), '<hr class="wp-block-separator has-alpha-channel-opacity"/>' );
	}

	/**
	 * An image; one from the media library keeps its ID.
	 *
	 * @param string $url     Escaped URL.
	 * @param string $alt     Escaped alternative text.
	 * @param string $caption Escaped caption.
	 * @param string $href    Escaped URL it links to.
	 * @return array<string, mixed>
	 */
	public static function image( string $url, string $alt, string $caption = '', string $href = '' ): array {
		$id    = self::attachment_id( html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$image = "<img src=\"{$url}\" alt=\"{$alt}\"" . ( $id ? " class=\"wp-image-{$id}\"" : '' ) . '/>';
		$attrs = array_filter(
			array(
				'id'              => $id,
				'sizeSlug'        => $id ? 'full' : '',
				'linkDestination' => $href ? 'custom' : '',
			)
		);

		return self::block(
			'core/image',
			$attrs,
			'<figure class="wp-block-image' . ( $id ? ' size-full' : '' ) . '">'
				. ( $href ? "<a href=\"{$href}\">{$image}</a>" : $image )
				. ( '' === $caption ? '' : "<figcaption class=\"wp-element-caption\">{$caption}</figcaption>" )
				. '</figure>'
		);
	}

	/**
	 * A table.
	 *
	 * @param array<int, string>       $head   Header cells' inline HTML; empty for no header.
	 * @param array<int, list<string>> $body   Rows of cells' inline HTML.
	 * @param array<int, string>       $aligns Each column's alignment, or an empty string.
	 * @return array<string, mixed>
	 */
	public static function table( array $head, array $body, array $aligns ): array {
		$row = static function ( array $cells, string $tag ) use ( $aligns ): string {
			$html = '';
			foreach ( $cells as $column => $cell ) {
				$align = $aligns[ $column ] ?? '';
				$html .= "<{$tag}" . ( $align ? " class=\"has-text-align-{$align}\" data-align=\"{$align}\"" : '' ) . ">{$cell}</{$tag}>";
			}
			return "<tr>{$html}</tr>";
		};

		return self::block(
			'core/table',
			array(),
			'<figure class="wp-block-table"><table class="has-fixed-layout">'
				. ( $head ? '<thead>' . $row( $head, 'th' ) . '</thead>' : '' )
				. ( $body ? '<tbody>' . implode( '', array_map( static fn( array $cells ): string => $row( $cells, 'td' ), $body ) ) . '</tbody>' : '' )
				. '</table></figure>'
		);
	}

	/**
	 * A link to another page, which shows its current icon and title.
	 *
	 * @param int $page_id Page ID.
	 * @return array<string, mixed>
	 */
	public static function page_link( int $page_id ): array {
		return array(
			'blockName'    => 'tinta/page-link',
			'attrs'        => array( 'pageId' => $page_id ),
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);
	}

	/**
	 * HTML with no block of its own.
	 *
	 * @param string $html HTML.
	 * @return array<string, mixed>
	 */
	public static function html( string $html ): array {
		return self::block( 'core/html', array(), $html );
	}

	/**
	 * A block without blocks inside.
	 *
	 * @param string               $name  Block name.
	 * @param array<string, mixed> $attrs Attributes.
	 * @param string               $html  Markup.
	 * @return array<string, mixed>
	 */
	private static function block( string $name, array $attrs, string $html ): array {
		return self::container( $name, $attrs, $html, array(), '' );
	}

	/**
	 * A block with blocks inside.
	 *
	 * @param string                           $name   Block name.
	 * @param array<string, mixed>             $attrs  Attributes.
	 * @param string                           $before Markup before the inner blocks.
	 * @param array<int, array<string, mixed>> $blocks Inner blocks.
	 * @param string                           $after  Markup after them.
	 * @return array<string, mixed>
	 */
	private static function container( string $name, array $attrs, string $before, array $blocks, string $after ): array {
		$content = array( "\n{$before}" );

		foreach ( $blocks as $index => $block ) {
			if ( $index ) {
				$content[] = "\n\n";
			}
			$content[] = null;
		}
		$content[] = "{$after}\n";

		return array(
			'blockName'    => $name,
			'attrs'        => $attrs,
			'innerBlocks'  => $blocks,
			'innerHTML'    => implode( '', $content ),
			'innerContent' => $content,
		);
	}

	/**
	 * Escapes code as the editor does.
	 *
	 * @param string $code Code.
	 */
	private static function escape_code( string $code ): string {
		return str_replace( '[', '&#91;', Inline_Reader::escape( $code ) );
	}

	/**
	 * The media library item a URL points to, or 0. Only uploads are looked up.
	 *
	 * @param string $url URL.
	 */
	private static function attachment_id( string $url ): int {
		$uploads = wp_get_upload_dir();

		return str_starts_with( $url, $uploads['baseurl'] ) ? attachment_url_to_postid( $url ) : 0; // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.attachment_url_to_postid_attachment_url_to_postid, WordPress.WP.DiscouragedFunctions -- The cached version exists only on VIP; this runs once per image when Markdown is saved.
	}
}
