<?php
/**
 * Inline HTML to Markdown.
 *
 * @package Tinta
 */

namespace Tinta\Markdown;

use WP_HTML_Tag_Processor;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the HTML inside a block into Markdown. Formats Markdown doesn't have
 * (keyboard keys, highlights, subscripts) stay as HTML tags, which Markdown allows.
 */
final class Inline_Writer {

	/**
	 * Formats with Markdown delimiters, and the tag they're read back as.
	 */
	private const FORMATS = array(
		'STRONG' => array( '**', 'strong' ),
		'B'      => array( '**', 'strong' ),
		'EM'     => array( '*', 'em' ),
		'I'      => array( '*', 'em' ),
		'S'      => array( '~~', 's' ),
		'DEL'    => array( '~~', 's' ),
		'STRIKE' => array( '~~', 's' ),
	);

	/**
	 * Whether formats are written as tags instead of delimiters.
	 *
	 * @var bool
	 */
	private bool $uses_tags = false;

	/**
	 * Sets the reader that checks what's written.
	 *
	 * @param Inline_Reader $reader Inline Markdown reader.
	 */
	public function __construct( private Inline_Reader $reader ) {}

	/**
	 * Converts inline HTML. Delimiters don't work everywhere (inside words next
	 * to punctuation, for one): when the Markdown wouldn't read back as the same
	 * text, formats are written as tags.
	 *
	 * @param string $html Inline HTML.
	 */
	public function write( string $html ): string {
		$this->uses_tags = false;
		$markdown        = $this->convert( $html );

		if ( self::signature( $this->reader->read( $markdown ) ) !== self::signature( $html ) ) {
			$this->uses_tags = true;
			$markdown        = $this->convert( $html );
		}

		return $markdown;
	}

	/**
	 * Converts HTML from its start.
	 *
	 * @param string $html Inline HTML.
	 */
	private function convert( string $html ): string {
		return trim( $this->read_element( new WP_HTML_Tag_Processor( $html ), array() ) );
	}

	/**
	 * Writes what's inside an element, up to its closing tag or an outer one's.
	 *
	 * @param WP_HTML_Tag_Processor $processor Processor, after the element's opening tag.
	 * @param string[]              $open      Tags of the element and those around it.
	 */
	private function read_element( WP_HTML_Tag_Processor $processor, array $open ): string {
		$markdown = '';

		while ( $processor->next_token() ) {
			$tag = (string) $processor->get_tag();

			if ( '#text' === $processor->get_token_type() ) {
				$markdown .= $this->text( $processor->get_modifiable_text(), $open );
			} elseif ( '#tag' !== $processor->get_token_type() ) {
				continue;
			} elseif ( 'BR' === $tag ) {
				$markdown .= "\\\n";
			} elseif ( 'IMG' === $tag ) {
				$markdown .= $this->image( $processor );
			} elseif ( $processor->is_tag_closer() ) {
				if ( in_array( $tag, $open, true ) ) {
					break;
				}
			} else {
				$attrs     = self::attributes( $processor );
				$text      = $this->read_element( $processor, array( ...$open, $tag ) );
				$text      = in_array( 'CODE', $open, true ) ? $text : $this->wrap( $tag, $attrs, $text );
				$markdown  = str_starts_with( $text, '[' ) ? (string) preg_replace( '/!$/', '\\!', $markdown ) : $markdown;
				$markdown .= $text;

				if ( $tag !== $processor->get_tag() ) {
					break;
				}
			}
		}

		return $markdown;
	}

	/**
	 * Attributes of the tag a processor is at.
	 *
	 * @param WP_HTML_Tag_Processor $processor Processor.
	 * @return array<string, string|true>
	 */
	private static function attributes( WP_HTML_Tag_Processor $processor ): array {
		$attrs = array();

		foreach ( $processor->get_attribute_names_with_prefix( '' ) ?? array() as $name ) {
			$attrs[ $name ] = $processor->get_attribute( $name ) ?? '';
		}

		return $attrs;
	}

	/**
	 * Writes an element around its text.
	 *
	 * @param string                     $tag   Tag.
	 * @param array<string, string|true> $attrs Attributes.
	 * @param string                     $text  Markdown inside it.
	 */
	private function wrap( string $tag, array $attrs, string $text ): string {
		if ( 'CODE' === $tag ) {
			return self::code( $text );
		}

		if ( 'A' === $tag ) {
			return self::link( (string) ( $attrs['href'] ?? '' ), $text, (string) ( $attrs['title'] ?? '' ) );
		}

		if ( isset( self::FORMATS[ $tag ] ) ) {
			list( $mark, $name ) = self::FORMATS[ $tag ];

			return $this->uses_tags ? "<{$name}>{$text}</{$name}>" : self::delimit( $mark, $text );
		}

		if ( ! $attrs && in_array( $tag, array( 'SPAN', 'P' ), true ) ) {
			return $text;
		}

		$html = '';
		foreach ( $attrs as $name => $value ) {
			$html .= true === $value ? " {$name}" : sprintf( ' %s="%s"', $name, esc_attr( $value ) );
		}
		$tag = strtolower( $tag );

		return "<{$tag}{$html}>{$text}</{$tag}>";
	}

	/**
	 * Puts delimiters around text, with the spaces at its ends outside them.
	 *
	 * @param string $mark Delimiter.
	 * @param string $text Markdown.
	 */
	private static function delimit( string $mark, string $text ): string {
		preg_match( '/^((?:[\s\p{Z}]|\\\\\n)*)(.*?)((?:[\s\p{Z}]|\\\\\n)*)$/su', $text, $parts );

		return '' === ( $parts[2] ?? '' ) ? $text : $parts[1] . $mark . $parts[2] . $mark . $parts[3];
	}

	/**
	 * A code span, in as many backticks as its text needs.
	 *
	 * @param string $code Code.
	 */
	private static function code( string $code ): string {
		if ( '' === trim( $code ) ) {
			return $code;
		}

		$fence = str_repeat( '`', self::longest_run( $code ) + 1 );
		$space = preg_match( '/^`|`$|^ .* $/s', $code ) ? ' ' : '';

		return $fence . $space . $code . $space . $fence;
	}

	/**
	 * A link; one whose text is its URL goes in angle brackets.
	 *
	 * @param string $url   URL.
	 * @param string $text  Markdown of its text.
	 * @param string $title Title attribute.
	 */
	private static function link( string $url, string $text, string $title ): string {
		if ( '' === $url || '' === trim( $text ) ) {
			return $text;
		}

		if ( '' === $title && preg_match( '/^https?:\/\/[^\s<>]+$/i', $url ) && Inline_Reader::unescape( $text ) === $url ) {
			return "<{$url}>";
		}

		return sprintf( '[%s](%s)', $text, self::target( $url, $title ) );
	}

	/**
	 * An image inside text.
	 *
	 * @param WP_HTML_Tag_Processor $image Processor at the image.
	 */
	private function image( WP_HTML_Tag_Processor $image ): string {
		return self::image_markdown( (string) $image->get_attribute( 'src' ), (string) $image->get_attribute( 'alt' ), (string) $image->get_attribute( 'title' ) );
	}

	/**
	 * An image's Markdown.
	 *
	 * @param string $url     URL.
	 * @param string $alt     Alternative text.
	 * @param string $caption Caption, written as the image's title.
	 */
	public static function image_markdown( string $url, string $alt, string $caption = '' ): string {
		return sprintf( '![%s](%s)', preg_replace( '/[\\\\`*_\[\]<]/', '\\\\$0', self::collapse( $alt ) ), self::target( $url, $caption ) );
	}

	/**
	 * What goes between a link's parentheses: its URL, in angle brackets when it
	 * has spaces or parentheses, and its title.
	 *
	 * @param string $url   URL.
	 * @param string $title Title.
	 */
	private static function target( string $url, string $title ): string {
		if ( '' === $url || preg_match( '/[\s()<>\\\\]/', $url ) ) {
			$url = '<' . addcslashes( str_replace( "\n", '', $url ), '<>\\' ) . '>';
		}

		return $url . ( '' === $title ? '' : ' "' . addcslashes( self::collapse( $title ), '"\\' ) . '"' );
	}

	/**
	 * Text, with the characters Markdown would read as syntax escaped.
	 *
	 * @param string   $text Plain text.
	 * @param string[] $tags Tags around it.
	 */
	private function text( string $text, array $tags ): string {
		$text = self::collapse( $text );

		if ( in_array( 'CODE', $tags, true ) ) {
			return $text;
		}

		$escapes = array(
			'/[\\\\`]/'                               => '\\\\$0',
			'/(?<!\s)\*|\*(?!\s)/'                    => '\\\\*',
			'/(?<![\p{L}\p{N}])_|_(?![\p{L}\p{N}])/u' => '\\\\_',
			'/~~/'                                    => '\\~\\~',
			'/<(?=[a-z\/!?])/i'                       => '\\<',
			'/&(?=#?[a-z0-9]+;)/i'                    => '\\&',
			in_array( 'A', $tags, true ) ? '/[\[\]]/' : '/\[(?=[^\]]*\]\()/' => '\\\\$0',
		);

		return (string) preg_replace( array_keys( $escapes ), array_values( $escapes ), $text );
	}

	/**
	 * Turns line ends and tabs into a space, as HTML does.
	 *
	 * @param string $text Text.
	 */
	private static function collapse( string $text ): string {
		return (string) preg_replace( '/ *[\t\r\n\f][ \t\r\n\f]*/', ' ', $text );
	}

	/**
	 * Length of the longest run of backticks in a text.
	 *
	 * @param string $text Text.
	 */
	public static function longest_run( string $text ): int {
		preg_match_all( '/`+/', $text, $runs );

		return max( array( 0, ...array_map( 'strlen', $runs[0] ) ) );
	}

	/**
	 * Text and formats of some HTML, to tell whether two pieces say the same:
	 * tag names that mean the same are one, attributes are left out, and spaces
	 * at a format's ends count as outside it.
	 *
	 * @param string $html Inline HTML.
	 */
	private static function signature( string $html ): string {
		$processor = new WP_HTML_Tag_Processor( $html );
		$signature = '';

		while ( $processor->next_token() ) {
			$tag = (string) $processor->get_tag();

			if ( '#text' === $processor->get_token_type() ) {
				$signature .= str_replace( array( '<', '>' ), array( '‹', '›' ), self::collapse( $processor->get_modifiable_text() ) );
			} elseif ( '#tag' === $processor->get_token_type() && 'SPAN' !== $tag ) {
				$signature .= ( $processor->is_tag_closer() ? '</' : '<' ) . ( self::FORMATS[ $tag ][1] ?? strtolower( $tag ) ) . '>';
			}
		}

		do {
			$before    = $signature;
			$signature = (string) preg_replace( array( '/((?:<\/[a-z0-9]+>|<[a-z0-9]+>)) +(?=<\/)/', '/ +((?:<\/[a-z0-9]+>)+)/', '/((?:<(?!br>|img>)[a-z0-9]+>)+) +/', '/<([a-z0-9]+)><\/\1>/' ), array( '$1', '$1 ', ' $1', '' ), $signature );
			$signature = (string) preg_replace( array( '/ +/', '/ ?<br> ?/' ), array( ' ', '<br>' ), $signature );
		} while ( $signature !== $before );

		return trim( $signature );
	}
}
