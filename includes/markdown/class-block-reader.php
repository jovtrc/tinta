<?php
/**
 * Markdown to blocks.
 *
 * @package Tinta
 */

namespace Tinta\Markdown;

use Tinta\Docs\Post_Type;
use Tinta\Workspace\Screen;

defined( 'ABSPATH' ) || exit;

/**
 * Reads CommonMark, with GitHub's tables, task lists and alerts, into blocks.
 *
 * Each construct has a method that gets the lines and a position, and returns
 * its blocks and the position after it, or null when the construct isn't there.
 * Quotes, list items and toggles read their own lines the same way.
 */
final class Block_Reader {

	private const FENCE = '/^( {0,3})(`{3,}(?!.*`)|~{3,})\s*(.*)$/';

	private const HEADING = '/^ {0,3}(#{1,6})(?:\s+(.*?))??(?:\s+#+)?\s*$/';

	private const SEPARATOR = '/^ {0,3}([-_*])(?:\s*\1){2,}\s*$/';

	private const QUOTE = '/^ {0,3}> ?(.*)$/';

	private const LIST_ITEM = '/^( {0,3})([-+*]|\d{1,9}[.)])(?:( +)(.*))?$/';

	private const TABLE_RULE = '/^ {0,3}\|?\s*:?-+:?\s*(?:\|\s*:?-+:?\s*)*\|?\s*$/';

	/**
	 * A link definition, whose URL and title may each be on the next line.
	 */
	private const DEFINITION = '/^ {0,3}\[(?!\^|\s*\])((?:[^\[\]\\\\]|\\\\.)+)\]:[ \t]*\n?[ \t]*(?:<([^<>\n]*)>|([^\s<]\S*))(?:(?:[ \t]+|[ \t]*\n[ \t]*)("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|\((?:[^()\\\\]|\\\\.)*\)))?[ \t]*(?:\n|$)/';

	/**
	 * Tags that start an HTML block, which ends at a blank line.
	 */
	private const HTML_BLOCK = '/^ {0,3}<\/?(?:address|article|aside|audio|base|basefont|blockquote|body|caption|center|col|colgroup|dd|details|dialog|dir|div|dl|dt|fieldset|figcaption|figure|footer|form|frame|frameset|h[1-6]|head|header|hr|html|iframe|legend|li|link|main|menu|menuitem|nav|noframes|object|ol|optgroup|option|p|param|picture|search|section|summary|table|tbody|td|tfoot|th|thead|title|tr|track|ul|video)(?:\s|\/?>|$)/i';

	/**
	 * A line with a single tag and nothing else, which also starts an HTML block.
	 */
	private const LONE_TAG = '/^ {0,3}(?:<[a-z][a-z0-9-]*(?:\s+[a-z_:][\w.:-]*(?:\s*=\s*(?:[^\s"\'=<>`]+|\'[^\']*\'|"[^"]*"))?)*\s*\/?>|<\/[a-z][a-z0-9-]*\s*>)\s*$/i';

	/**
	 * Elements that keep blank lines, up to their closing tag.
	 */
	private const RAW_ELEMENT = '/^ {0,3}<(script|pre|style|textarea)(?:\s|>|$)/i';

	/**
	 * Deepest nesting of quotes, lists and toggles read; deeper text is a paragraph.
	 */
	private const MAX_NESTING = 20;

	/**
	 * Containers being read.
	 *
	 * @var int
	 */
	private int $nesting = 0;

	/**
	 * Whether a list item is being read: its paragraphs become its text.
	 *
	 * @var bool
	 */
	private bool $is_in_item = false;

	/**
	 * Sets the reader of text inside blocks.
	 *
	 * @param Inline_Reader $inline Inline Markdown reader.
	 */
	public function __construct( private Inline_Reader $inline ) {}

	/**
	 * Reads a document.
	 *
	 * @param string $markdown Markdown.
	 * @return list<array<string, mixed>>
	 */
	public function read( string $markdown ): array {
		$this->nesting    = 0;
		$this->is_in_item = false;

		$lines = explode( "\n", str_replace( array( "\r\n", "\r", "\0" ), array( "\n", "\n", '' ), $markdown ) );

		return $this->blocks( $this->take_definitions( $lines ) );
	}

	/**
	 * Reads lines into blocks.
	 *
	 * @param array<int, string> $lines Lines.
	 * @return list<array<string, mixed>>
	 */
	private function blocks( array $lines ): array {
		$blocks = array();
		$count  = count( $lines );
		$at     = 0;

		while ( $at < $count ) {
			if ( '' === trim( $lines[ $at ] ) ) {
				++$at;
				continue;
			}

			$lines[ $at ]       = self::expand_tabs( $lines[ $at ] );
			list( $found, $at ) = $this->markup( $lines, $at )
				?? $this->indented_code( $lines, $at )
				?? $this->fenced_code( $lines, $at )
				?? $this->heading( $lines, $at )
				?? $this->separator( $lines, $at )
				?? $this->quote( $lines, $at )
				?? $this->list( $lines, $at )
				?? $this->details( $lines, $at )
				?? $this->html( $lines, $at )
				?? $this->table( $lines, $at )
				?? $this->paragraph( $lines, $at );

			array_push( $blocks, ...$found );
		}

		return $blocks;
	}

	/**
	 * Reads the lines of a container, unless it's nested too deep.
	 *
	 * @param array<int, string> $lines      Lines.
	 * @param bool               $is_in_item Whether the container is a list item.
	 * @return list<array<string, mixed>>
	 */
	private function nested_blocks( array $lines, bool $is_in_item = false ): array {
		if ( $this->nesting >= self::MAX_NESTING ) {
			return array( Block_Factory::paragraph( Inline_Reader::escape( trim( implode( ' ', $lines ) ) ) ) );
		}

		$was_in_item      = $this->is_in_item;
		$this->is_in_item = $is_in_item;
		++$this->nesting;

		$blocks = $this->blocks( $lines );

		--$this->nesting;
		$this->is_in_item = $was_in_item;

		return $blocks;
	}

	/**
	 * Replaces tabs at the start of a line with spaces, to columns of four.
	 *
	 * @param string $line Line.
	 */
	private static function expand_tabs( string $line ): string {
		while ( preg_match( '/^( *(?:(?:[-+*>]|\d{1,9}[.)]) *)?)\t/', $line, $found ) ) {
			$width = strlen( $found[1] );
			$line  = $found[1] . str_repeat( ' ', 4 - $width % 4 ) . substr( $line, $width + 1 );
		}

		return $line;
	}

	/**
	 * Takes the indentation of a container off one of its lines. The tabs after
	 * it stay when they can, since code may have them.
	 *
	 * @param string $line   Line.
	 * @param int    $indent Columns to take off.
	 * @return string|null Null when the line has less indentation.
	 */
	private static function unindent( string $line, int $indent ): ?string {
		$line = str_starts_with( $line, str_repeat( ' ', $indent ) ) ? $line : self::expand_tabs( $line );

		return strspn( $line, ' ' ) >= $indent ? substr( $line, $indent ) : null;
	}

	/**
	 * Takes link definitions (`[label]: url "title"`) out of the document and
	 * gives them to the inline reader.
	 *
	 * @param array<int, string> $lines Lines.
	 * @return array<int, string> The lines, with those of definitions blank.
	 */
	private function take_definitions( array $lines ): array {
		$definitions = array();
		$fence       = '';
		$previous    = '';
		$count       = count( $lines );

		for ( $at = 0; $at < $count; $at++ ) {
			$line = $lines[ $at ];

			if ( preg_match( self::FENCE, $line, $found ) && ( '' === $fence || ( str_starts_with( $found[2], $fence ) && '' === $found[3] ) ) ) {
				$fence = '' === $fence ? $found[2] : '';
			} elseif ( '' === $fence && ( '' === trim( $previous ) || preg_match( self::HEADING, $previous ) ) && preg_match( self::DEFINITION, implode( "\n", array_slice( $lines, $at, 4 ) ), $found ) ) {
				$definitions += array(
					Inline_Reader::normalize_label( $found[1] ) => array(
						'url'   => Inline_Reader::unescape( $found[2] . ( $found[3] ?? '' ) ),
						'title' => Inline_Reader::unescape( substr( $found[4] ?? '', 1, -1 ) ),
					),
				);

				$used  = max( 1, substr_count( $found[0], "\n" ) );
				$lines = array_replace( $lines, array_fill( $at, $used, '' ) );
				$at   += $used - 1;
				$line  = '';
			}

			$previous = $line;
		}

		$this->inline->set_references( $definitions );

		return $lines;
	}

	/**
	 * Block markup, kept as it is: `<!-- wp:name -->` up to the matching
	 * `<!-- /wp:name -->`. Blocks without a Markdown form are written this way.
	 *
	 * @param array<int, string> $lines Lines.
	 * @param int                $at    Position.
	 * @return array{0: list<array<string, mixed>>, 1: int}|null
	 */
	private function markup( array $lines, int $at ): ?array {
		if ( ! preg_match( '/^ {0,3}<!-- wp:([a-z][a-z0-9_-]*(?:\/[a-z][a-z0-9_-]*)?)\s/', $lines[ $at ], $found ) ) {
			return null;
		}

		$text  = implode( "\n", array_slice( $lines, $at ) );
		$depth = 0;

		preg_match_all( '/<!--\s+(\/)?wp:' . preg_quote( $found[1], '/' ) . '\s(?:(?!-->).)*?(\/)?-->/s', $text, $tags, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );

		foreach ( $tags as $tag ) {
			$is_closer = '' !== ( $tag[1][0] ?? '' );
			$is_void   = '' !== ( $tag[2][0] ?? '' );
			$depth    += $is_closer ? -1 : ( $is_void ? 0 : 1 );

			if ( $depth <= 0 ) {
				$markup = substr( $text, 0, $tag[0][1] + strlen( $tag[0][0] ) );
				$blocks = array_filter( parse_blocks( trim( $markup ) ), static fn( array $block ): bool => null !== $block['blockName'] );

				return array( array_values( $blocks ), $at + substr_count( $markup, "\n" ) + 1 );
			}
		}

		return null;
	}

	/**
	 * Code indented by four spaces.
	 *
	 * @param array<int, string> $lines Lines.
	 * @param int                $at    Position.
	 * @return array{0: list<array<string, mixed>>, 1: int}|null
	 */
	private function indented_code( array $lines, int $at ): ?array {
		$code = array();

		while ( isset( $lines[ $at ] ) && ( '' === trim( $lines[ $at ] ) || null !== self::unindent( $lines[ $at ], 4 ) ) ) {
			$code[] = self::unindent( $lines[ $at++ ], 4 ) ?? '';
		}

		return $code ? array( array( Block_Factory::code( rtrim( implode( "\n", $code ) ) ) ), $at ) : null;
	}

	/**
	 * Code between fences. `text` marks preformatted text.
	 *
	 * @param array<int, string> $lines Lines.
	 * @param int                $at    Position.
	 * @return array{0: list<array<string, mixed>>, 1: int}|null
	 */
	private function fenced_code( array $lines, int $at ): ?array {
		if ( ! preg_match( self::FENCE, $lines[ $at ], $fence ) ) {
			return null;
		}

		$code  = array();
		$count = count( $lines );
		$close = '/^ {0,3}' . preg_quote( $fence[2][0], '/' ) . '{' . strlen( $fence[2] ) . ',}\s*$/';
		$next  = $at + 1;

		while ( $next < $count && ! preg_match( $close, $lines[ $next ] ) ) {
			$code[] = preg_replace( '/^ {0,' . strlen( $fence[1] ) . '}/', '', $lines[ $next++ ] );
		}

		$language = strtolower( strtok( Inline_Reader::unescape( $fence[3] ), " \t{" ) ?: '' ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- strtok() returns false for an empty string.
		$code     = implode( "\n", $code );

		return array(
			array( 'text' === $language ? Block_Factory::preformatted( $code ) : Block_Factory::code( $code, $language ) ),
			min( $count, $next + 1 ),
		);
	}

	/**
	 * A heading that starts with `#`.
	 *
	 * @param array<int, string> $lines Lines.
	 * @param int                $at    Position.
	 * @return array{0: list<array<string, mixed>>, 1: int}|null
	 */
	private function heading( array $lines, int $at ): ?array {
		return preg_match( self::HEADING, $lines[ $at ], $found )
			? array( array( Block_Factory::heading( strlen( $found[1] ), $this->inline->read( $found[2] ?? '' ) ) ), $at + 1 )
			: null;
	}

	/**
	 * A separator: three or more `-`, `*` or `_`.
	 *
	 * @param array<int, string> $lines Lines.
	 * @param int                $at    Position.
	 * @return array{0: list<array<string, mixed>>, 1: int}|null
	 */
	private function separator( array $lines, int $at ): ?array {
		return preg_match( self::SEPARATOR, $lines[ $at ] ) ? array( array( Block_Factory::separator() ), $at + 1 ) : null;
	}

	/**
	 * A quote, or a callout when it starts with an alert's marker.
	 *
	 * @param array<int, string> $lines Lines.
	 * @param int                $at    Position.
	 * @return array{0: list<array<string, mixed>>, 1: int}|null
	 */
	private function quote( array $lines, int $at ): ?array {
		$inner = array();

		for ( $next = $at; isset( $lines[ $next ] ); $next++ ) {
			if ( preg_match( self::QUOTE, (string) preg_replace( '/^( {0,3}>)\t/', '$1   ', $lines[ $next ] ), $found ) ) {
				$inner[] = $found[1];
			} elseif ( $inner && $this->continues_paragraph( $lines[ $next ], $inner ) ) {
				$inner[] = ltrim( $lines[ $next ] );
			} else {
				break;
			}
		}

		if ( ! $inner ) {
			return null;
		}

		$alert = Alerts::parse( $inner[0] );

		if ( ! $alert ) {
			return array( array( Block_Factory::quote( $this->nested_blocks( $inner ) ) ), $next );
		}

		$inner[0] = '' === $alert['title'] ? '' : "**{$alert['title']}**\n";
		$blocks   = $this->nested_blocks( explode( "\n", implode( "\n", $inner ) ) );

		return array( array( Block_Factory::callout( $alert['emoji'], $blocks ) ), $next );
	}

	/**
	 * A list. List blocks hold only text and other lists, so anything else in
	 * an item goes after it, and the list goes on below with the next number.
	 *
	 * @param array<int, string> $lines Lines.
	 * @param int                $at    Position.
	 * @return array{0: list<array<string, mixed>>, 1: int}|null
	 */
	private function list( array $lines, int $at ): ?array {
		if ( ! preg_match( self::LIST_ITEM, $lines[ $at ], $found ) ) {
			return null;
		}

		$kind       = substr( $found[2], -1 );
		$is_ordered = strlen( $found[2] ) > 1;
		$number     = (int) $found[2];
		$start      = $number;
		$blocks     = array();
		$items      = array();

		while ( isset( $lines[ $at ] ) && $this->is_item( self::expand_tabs( $lines[ $at ] ), $kind ) ) {
			list( $inner, $at )            = $this->item_lines( $lines, $at );
			list( $text, $nested, $after ) = $this->item( $inner );

			$items[] = Block_Factory::list_item( $text, $nested );
			++$number;

			if ( $after ) {
				array_push( $blocks, Block_Factory::list( $items, $is_ordered, $start ), ...$after );
				$items = array();
				$start = $number;
			}
		}

		if ( $items ) {
			$blocks[] = Block_Factory::list( $items, $is_ordered, $start );
		}

		return array( $blocks, $at );
	}

	/**
	 * Whether a line starts an item of the list being read.
	 *
	 * @param string $line Line.
	 * @param string $kind Last character of the list's marker.
	 */
	private function is_item( string $line, string $kind ): bool {
		return preg_match( self::LIST_ITEM, $line, $found ) && substr( $found[2], -1 ) === $kind && ! preg_match( self::SEPARATOR, $line );
	}

	/**
	 * The lines of a list item, without their indentation, and where the next item would be.
	 *
	 * @param array<int, string> $lines Lines.
	 * @param int                $at    Position of the item.
	 * @return array{0: list<string>, 1: int}
	 */
	private function item_lines( array $lines, int $at ): array {
		preg_match( self::LIST_ITEM, self::expand_tabs( $lines[ $at ] ), $found );

		$text   = $found[4] ?? '';
		$spaces = strlen( $found[3] ?? '' );
		$marker = strlen( $found[1] . $found[2] );
		$indent = $marker + ( '' === trim( $text ) || $spaces > 4 ? 1 : $spaces );
		$inner  = array( $spaces > 4 ? str_repeat( ' ', $spaces - 1 ) . $text : $text );
		$blanks = 0;

		for ( $next = $at + 1; isset( $lines[ $next ] ); $next++ ) {
			$line = $lines[ $next ];

			if ( '' === trim( $line ) ) {
				if ( '' === trim( implode( '', $inner ) ) ) {
					break;
				}
				++$blanks;
				$inner[] = '';
				continue;
			}

			$unindented = self::unindent( $line, $indent );

			if ( null !== $unindented ) {
				$inner[] = $unindented;
			} elseif ( ! $blanks && $this->continues_paragraph( $line, $inner ) ) {
				$inner[] = ltrim( $line );
			} else {
				break;
			}

			$blanks = 0;
		}

		while ( isset( $lines[ $next ] ) && '' === trim( $lines[ $next ] ) ) {
			++$next;
		}

		return array( array_slice( $inner, 0, count( $inner ) - $blanks ), $next );
	}

	/**
	 * A list item's text, the lists inside it, and the blocks an item can't hold.
	 * A task's checkbox becomes a character, since lists have none.
	 *
	 * @param array<int, string> $lines Lines.
	 * @return array{0: string, 1: list<array<string, mixed>>, 2: list<array<string, mixed>>}
	 */
	private function item( array $lines ): array {
		$lines[0] = (string) preg_replace( array( '/^\[ \]\s/', '/^\[x\]\s/i' ), array( Block_Writer::OPEN_TASK . ' ', Block_Writer::DONE_TASK . ' ' ), $lines[0] );

		$blocks = $this->nested_blocks( $lines, true );
		$text   = array();
		$nested = array();

		while ( $blocks && 'core/paragraph' === $blocks[0]['blockName'] && array() === $blocks[0]['attrs'] ) {
			$text[] = substr( trim( array_shift( $blocks )['innerHTML'] ), 3, -4 );
		}

		while ( $blocks && 'core/list' === $blocks[0]['blockName'] ) {
			$nested[] = array_shift( $blocks );
		}

		return array( implode( '<br><br>', $text ), $nested, $blocks );
	}

	/**
	 * A toggle: `<details>`, with Markdown inside, up to its closing tag.
	 *
	 * @param array<int, string> $lines Lines.
	 * @param int                $at    Position.
	 * @return array{0: list<array<string, mixed>>, 1: int}|null
	 */
	private function details( array $lines, int $at ): ?array {
		if ( ! preg_match( '/^ {0,3}<details(\s[^>]*)?>/i', $lines[ $at ], $opening ) ) {
			return null;
		}

		$depth = 0;

		for ( $next = $at; isset( $lines[ $next ] ); $next++ ) {
			$depth += preg_match_all( '/<details[\s>]/i', $lines[ $next ] ) - preg_match_all( '/<\/details>/i', $lines[ $next ] );

			if ( $depth <= 0 ) {
				break;
			}
		}

		$html = implode( "\n", array_slice( $lines, $at, $next - $at + 1 ) );

		if ( $depth > 0 || ! preg_match( '/^\s*<details[^>]*>\s*(?:<summary[^>]*>(.*?)<\/summary>)?(.*)<\/details>\s*$/is', $html, $found ) ) {
			return null;
		}

		$block = Block_Factory::details(
			Inline_Reader::balance( trim( (string) preg_replace( '/\s+/', ' ', $found[1] ) ) ),
			$this->nested_blocks( explode( "\n", $found[2] ) ),
			(bool) preg_match( '/\sopen\b/i', $opening[1] ?? '' )
		);

		return array( array( $block ), $next + 1 );
	}

	/**
	 * HTML on its own lines. Comments aren't content, so they're left out.
	 *
	 * @param array<int, string> $lines Lines.
	 * @param int                $at    Position.
	 * @return array{0: list<array<string, mixed>>, 1: int}|null
	 */
	private function html( array $lines, int $at ): ?array {
		$line = $lines[ $at ];

		$end = match ( true ) {
			(bool) preg_match( '/^ {0,3}<!--/', $line )             => '/-->/',
			(bool) preg_match( self::RAW_ELEMENT, $line, $element ) => "/<\/{$element[1]}>/i",
			preg_match( self::HTML_BLOCK, $line ) || preg_match( self::LONE_TAG, $line ) => '/^\s*$/',
			default                                                 => null,
		};

		if ( null === $end ) {
			return null;
		}

		$last = count( $lines ) - 1;
		$next = $at;

		while ( $next < $last && ! preg_match( $end, $lines[ $next ] ) ) {
			++$next;
		}

		$html = trim( implode( "\n", array_slice( $lines, $at, $next - $at + 1 ) ) );
		$html = trim( (string) preg_replace( '/<!--.*?(?:-->|$)/s', '', $html ) );

		return array( '' === $html ? array() : array( Block_Factory::html( $html ) ), $next + 1 );
	}

	/**
	 * A table: a header, a line of dashes that sets each column's alignment,
	 * and rows up to a blank line. A header with nothing in it is left out.
	 *
	 * @param array<int, string> $lines Lines.
	 * @param int                $at    Position.
	 * @return array{0: list<array<string, mixed>>, 1: int}|null
	 */
	private function table( array $lines, int $at ): ?array {
		$rule = $lines[ $at + 1 ] ?? '';

		if ( ! str_contains( $lines[ $at ], '|' ) || ! str_contains( $rule, '-' ) || ! preg_match( self::TABLE_RULE, $rule ) ) {
			return null;
		}

		$head   = $this->cells( $lines[ $at ] );
		$aligns = array_map(
			static fn( string $cell ): string => match ( array( str_starts_with( $cell, ':' ), str_ends_with( $cell, ':' ) ) ) {
				array( true, true )   => 'center',
				array( false, true )  => 'right',
				array( true, false )  => 'left',
				array( false, false ) => '',
			},
			$this->cells( $rule )
		);

		if ( count( $head ) !== count( $aligns ) ) {
			return null;
		}

		$rows = array();
		$next = $at + 2;

		while ( isset( $lines[ $next ] ) && '' !== trim( $lines[ $next ] ) && ! $this->starts_block( $lines[ $next ] ) ) {
			$cells  = array_slice( array_pad( $this->cells( $lines[ $next++ ] ), count( $head ), '' ), 0, count( $head ) );
			$rows[] = array_map( $this->inline->read( ... ), $cells );
		}

		$has_head = '' !== implode( '', $head ) || ! $rows;

		return array(
			array( Block_Factory::table( $has_head ? array_map( $this->inline->read( ... ), $head ) : array(), $rows, $aligns ) ),
			$next,
		);
	}

	/**
	 * Splits a table row at the pipes that aren't escaped.
	 *
	 * @param string $line Line.
	 * @return list<string>
	 */
	private function cells( string $line ): array {
		$line  = (string) preg_replace( array( '/^\|/', '/(?<!\\\\)\|$/' ), '', trim( $line ) );
		$cells = preg_split( '/(?<!\\\\)\|/', $line );

		return array_map( static fn( string $cell ): string => trim( str_replace( '\|', '|', $cell ) ), $cells ? $cells : array() );
	}

	/**
	 * A paragraph, or a heading when a line of `=` or `-` underlines it.
	 *
	 * @param array<int, string> $lines Lines.
	 * @param int                $at    Position.
	 * @return array{0: list<array<string, mixed>>, 1: int}
	 */
	private function paragraph( array $lines, int $at ): array {
		$text = array( ltrim( $lines[ $at ] ) );
		$next = $at + 1;

		while ( isset( $lines[ $next ] ) && '' !== trim( $lines[ $next ] ) ) {
			if ( preg_match( '/^ {0,3}(=+|-+)\s*$/', $lines[ $next ], $underline ) ) {
				return array(
					array( Block_Factory::heading( '=' === $underline[1][0] ? 1 : 2, $this->inline->read( implode( "\n", $text ) ) ) ),
					$next + 1,
				);
			}

			if ( $this->starts_block( $lines[ $next ] ) || $this->table( $lines, $next ) ) {
				break;
			}

			$text[] = ltrim( $lines[ $next++ ] );
		}

		return array( array( $this->paragraph_block( $this->inline->read( implode( "\n", $text ) ) ) ), $next );
	}

	/**
	 * The block for a paragraph: an image on its own is an Image block, and a
	 * link to a page on its own is a Page link. List items keep them as text.
	 *
	 * @param string $html Inline HTML.
	 * @return array<string, mixed>
	 */
	private function paragraph_block( string $html ): array {
		if ( $this->is_in_item ) {
			return Block_Factory::paragraph( $html );
		}

		if ( preg_match( '/^(?:<a href="([^"]*)"[^>]*>)?<img src="([^"]*)" alt="([^"]*)"(?: title="([^"]*)")?\/>(?:<\/a>)?$/', $html, $image ) ) {
			return Block_Factory::image( $image[2], $image[3], $image[4] ?? '', $image[1] );
		}

		if ( preg_match( '/^<a href="([^"]*)">[^<]*<\/a>$/', $html, $link ) ) {
			$page_id = self::linked_page( html_entity_decode( $link[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

			return $page_id ? Block_Factory::page_link( $page_id ) : Block_Factory::paragraph( $html );
		}

		return Block_Factory::paragraph( $html );
	}

	/**
	 * The page a workspace URL opens, or 0.
	 *
	 * @param string $url URL.
	 */
	private static function linked_page( string $url ): int {
		if ( ! str_starts_with( $url, Screen::url() ) ) {
			return 0;
		}

		$query = array();
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$page_id = absint( $query['doc'] ?? 0 );

		return Post_Type::NAME === get_post_type( $page_id ) ? $page_id : 0;
	}

	/**
	 * Whether a line without a container's marker still belongs to the paragraph
	 * that ends its lines so far.
	 *
	 * @param string             $line  Line.
	 * @param array<int, string> $inner The container's lines so far.
	 */
	private function continues_paragraph( string $line, array $inner ): bool {
		$last = end( $inner );
		$line = self::expand_tabs( $line );

		if ( '' === trim( $line ) || '' === trim( (string) $last ) || $this->starts_block( $line ) || preg_match( self::LIST_ITEM, $line ) ) {
			return false;
		}

		$fences = count( preg_grep( self::FENCE, $inner ) ?: array() ); // phpcs:ignore Universal.Operators.DisallowShortTernary.Found -- preg_grep() returns false on failure.

		return 0 === $fences % 2 && ! preg_match( self::FENCE, (string) $last ) && ! preg_match( self::HEADING, (string) $last ) && ! preg_match( self::SEPARATOR, (string) $last );
	}

	/**
	 * Whether a line starts a block that ends the paragraph above it.
	 *
	 * @param string $line Line.
	 */
	private function starts_block( string $line ): bool {
		$line = self::expand_tabs( $line );

		return preg_match( self::FENCE, $line )
			|| preg_match( self::HEADING, $line )
			|| preg_match( self::SEPARATOR, $line )
			|| preg_match( self::QUOTE, $line )
			|| preg_match( self::HTML_BLOCK, $line )
			|| preg_match( self::RAW_ELEMENT, $line )
			|| preg_match( '/^ {0,3}<!--/', $line )
			|| preg_match( '/^ {0,3}(?:[-+*]|1[.)]) +\S/', $line );
	}
}
