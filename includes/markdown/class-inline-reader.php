<?php
/**
 * Inline Markdown to HTML.
 *
 * @package Tinta
 */

namespace Tinta\Markdown;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a paragraph's Markdown into the HTML the editor saves: emphasis,
 * strikethrough, code, links, images, line breaks and bare URLs, by
 * CommonMark's rules. Inline HTML passes through; `Converter` sanitizes it.
 *
 * The text becomes a list of HTML pieces. `*`, `_`, `~` and `[` are kept as
 * pending pieces until something closes them; the ones left over are text.
 */
final class Inline_Reader {

	private const PUNCTUATION = '!-\/:-@\[-`{-~';

	/**
	 * HTML tags text may have. Any other tag is text: `List<String>` isn't HTML.
	 */
	private const HTML_NAMES = '(?:abbr|a|bdo|br|b|cite|code|del|dfn|em|img|ins|i|kbd|mark|q|small|span|strike|strong|sub|sup|s|time|u|var)';

	private const HTML_TAG = '<(?:' . self::HTML_NAMES . '(?:\s+[a-z_:][\w.:-]*(?:\s*=\s*(?:[^\s"\'=<>`]+|\'[^\']*\'|"[^"]*"))?)*\s*\/?|\/' . self::HTML_NAMES . '\s*)>';

	private const LINK_TARGET = '(?:<((?:[^<>\n\\\\]|\\\\.)*)>|(?!<)((?:[^\s()\\\\\x00-\x1f]|\\\\.|\((?:[^\s()\\\\]|\\\\.|\((?:[^\s()\\\\]|\\\\.)*\))*\))*))';

	private const LINK_TITLE = '("(?:[^"\\\\]|\\\\.)*"|\'(?:[^\'\\\\]|\\\\.)*\'|\((?:[^()\\\\]|\\\\.)*\))';

	/**
	 * HTML tags of each delimiter, by how many characters are used.
	 */
	private const TAGS = array(
		'*' => array(
			1 => 'em',
			2 => 'strong',
		),
		'_' => array(
			1 => 'em',
			2 => 'strong',
		),
		'~' => array( 2 => 's' ),
	);

	/**
	 * Links defined elsewhere in the document, by normalized label.
	 *
	 * @var array<string, array{url: string, title: string}>
	 */
	private array $references = array();

	/**
	 * Text being read.
	 *
	 * @var string
	 */
	private string $text = '';

	/**
	 * Position in the text.
	 *
	 * @var int
	 */
	private int $at = 0;

	/**
	 * HTML pieces read so far.
	 *
	 * @var string[]
	 */
	private array $pieces = array();

	/**
	 * Runs of `*`, `_` or `~` that may open or close something.
	 *
	 * @var list<array{piece: int, char: string, count: int, size: int, opens: bool, closes: bool, before: string, after: string}>
	 */
	private array $runs = array();

	/**
	 * Brackets that may start a link or an image.
	 *
	 * @var list<array{piece: int, at: int, runs: int, is_image: bool, is_active: bool}>
	 */
	private array $brackets = array();

	/**
	 * Whether the text has HTML tags of its own.
	 *
	 * @var bool
	 */
	private bool $has_html = false;

	/**
	 * Sets the link definitions references look up.
	 *
	 * @param array<string, array{url: string, title: string}> $references Definitions by normalized label.
	 */
	public function set_references( array $references ): void {
		$this->references = $references;
	}

	/**
	 * Converts the Markdown of one paragraph, heading or table cell.
	 *
	 * @param string $text Markdown.
	 */
	public function read( string $text ): string {
		$this->text     = trim( $text );
		$this->at       = 0;
		$this->pieces   = array();
		$this->runs     = array();
		$this->brackets = array();
		$this->has_html = false;
		$length         = strlen( $this->text );

		while ( $this->at < $length ) {
			$this->read_piece();
		}

		$this->pair_runs( 0 );
		$html = implode( '', $this->pieces );

		return $this->has_html ? self::balance( $html ) : $html;
	}

	/**
	 * Closes the tags HTML left open and removes the ones it didn't open, since
	 * a block with broken HTML doesn't open in the editor.
	 *
	 * @param string $html Inline HTML.
	 */
	public static function balance( string $html ): string {
		return force_balance_tags( $html );
	}

	/**
	 * A link label, as references compare them.
	 *
	 * @param string $label Label.
	 */
	public static function normalize_label( string $label ): string {
		return strtolower( trim( (string) preg_replace( '/\s+/', ' ', $label ) ) );
	}

	/**
	 * Resolves backslash escapes and HTML entities.
	 *
	 * @param string $text Markdown text.
	 */
	public static function unescape( string $text ): string {
		return (string) preg_replace_callback(
			'/\\\\([' . self::PUNCTUATION . '])|&(?:#\d{1,7}|#x[0-9a-f]{1,6}|[a-z][a-z0-9]{1,31});/i',
			static fn( array $found ): string => $found[1] ?? html_entity_decode( $found[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			$text
		);
	}

	/**
	 * Escapes text the way the editor saves it.
	 *
	 * @param string $text Plain text.
	 */
	public static function escape( string $text ): string {
		return htmlspecialchars( $text, ENT_NOQUOTES, 'UTF-8' );
	}

	/**
	 * Reads the next piece.
	 */
	private function read_piece(): void {
		$char = $this->text[ $this->at ];

		$is_read = match ( $char ) {
			'\\'          => $this->read_escape(),
			'`'           => $this->read_code(),
			'<'           => $this->read_angle(),
			'&'           => $this->read_entity(),
			'*', '_', '~' => $this->read_run( $char ),
			'!', '['      => $this->read_bracket( $char ),
			']'           => $this->read_closing_bracket(),
			"\n", ' '     => $this->read_line_break(),
			'h', 'w', 'H' => $this->read_url(),
			default       => false,
		};

		if ( ! $is_read ) {
			$this->read_text();
		}
	}

	/**
	 * Matches a pattern at the current position and moves past it.
	 *
	 * @param string $pattern Pattern, without delimiters.
	 * @return string[]|null Match, or null.
	 */
	private function take( string $pattern ): ?array {
		if ( ! preg_match( '/\G(?:' . $pattern . ')/is', $this->text, $found, 0, $this->at ) || '' === $found[0] ) {
			return null;
		}

		$this->at += strlen( $found[0] );

		return $found;
	}

	/**
	 * Plain text, up to the next character that may mean something.
	 */
	private function read_text(): void {
		$found = $this->take( '.[^\\\\`<&*_~!\[\]\nhwH ]*' );

		$this->pieces[] = self::escape( $found[0] ?? '' );
	}

	/**
	 * A backslash: an escaped character, or a line break at the end of a line.
	 */
	private function read_escape(): bool {
		if ( $this->take( '\\\\\n *' ) ) {
			$this->pieces[] = '<br>';
			return true;
		}

		$found = $this->take( '\\\\([' . self::PUNCTUATION . '])' );

		if ( $found ) {
			$this->pieces[] = self::escape( $found[1] );
		}

		return (bool) $found;
	}

	/**
	 * A code span, closed by as many backticks as it opened with.
	 */
	private function read_code(): bool {
		$found = $this->take( '(`+)(?!`)(.*?)(?<!`)\1(?!`)' );

		if ( ! $found ) {
			$this->pieces[] = $this->take( '`+' )[0] ?? '';
			return true;
		}

		$code = str_replace( "\n", ' ', $found[2] );
		if ( '' !== trim( $code, ' ' ) && str_starts_with( $code, ' ' ) && str_ends_with( $code, ' ' ) ) {
			$code = substr( $code, 1, -1 );
		}

		$this->pieces[] = '<code>' . self::escape( $code ) . '</code>';

		return true;
	}

	/**
	 * `<`: a URL or email in angle brackets, an HTML tag, or a comment, which is left out.
	 */
	private function read_angle(): bool {
		$link = $this->take( '<((?:' . implode( '|', wp_allowed_protocols() ) . '):[^\s<>]*)>' );
		if ( $link ) {
			$this->pieces[] = $this->link_tag( $link[1] ) . self::escape( $link[1] ) . '</a>';
			return true;
		}

		$email = $this->take( '<([a-z0-9.!#$%&\'*+\/=?^_`{|}~-]+@[a-z0-9-]+(?:\.[a-z0-9-]+)*)>' );
		if ( $email ) {
			$this->pieces[] = $this->link_tag( 'mailto:' . $email[1] ) . self::escape( $email[1] ) . '</a>';
			return true;
		}

		$tag = $this->take( self::HTML_TAG );
		if ( $tag ) {
			$this->pieces[] = $tag[0];
			$this->has_html = true;
			return true;
		}

		return (bool) $this->take( '<!--.*?-->' );
	}

	/**
	 * An HTML entity, as the character it stands for.
	 */
	private function read_entity(): bool {
		$found = $this->take( '&(?:#\d{1,7}|#x[0-9a-f]{1,6}|[a-z][a-z0-9]{1,31});' );

		if ( $found ) {
			$this->pieces[] = self::escape( self::unescape( $found[0] ) );
		}

		return (bool) $found;
	}

	/**
	 * Spaces and line ends: two spaces before the end of a line break it,
	 * any other line end is a space.
	 */
	private function read_line_break(): bool {
		$found = $this->take( '( *)\n *' );

		if ( $found ) {
			$this->pieces[] = strlen( $found[1] ) > 1 ? '<br>' : ' ';
		}

		return (bool) $found;
	}

	/**
	 * A bare URL, outside of links; its last punctuation is left out.
	 */
	private function read_url(): bool {
		$before = $this->at ? $this->text[ $this->at - 1 ] : ' ';

		if ( $this->brackets || ! preg_match( '/[\s*_~(]/', $before ) || ! preg_match( '/\G(?:https?:\/\/|www\.)[^\s<]+/i', $this->text, $found, 0, $this->at ) ) {
			return false;
		}

		$url = $found[0];
		do {
			$before = $url;
			$url    = (string) preg_replace( '/(?:[?!.,:;*_~\'"]|&[a-z0-9]+;)$/i', '', $url );
			if ( str_ends_with( $url, ')' ) && substr_count( $url, ')' ) > substr_count( $url, '(' ) ) {
				$url = substr( $url, 0, -1 );
			}
		} while ( $url !== $before );

		if ( ! preg_match( '/^(?:https?:\/\/|www\.)[^\s.\/][^\s]*/i', $url ) ) {
			return false;
		}

		$this->at      += strlen( $url );
		$this->pieces[] = $this->link_tag( str_starts_with( strtolower( $url ), 'www.' ) ? 'https://' . $url : $url ) . self::escape( $url ) . '</a>';

		return true;
	}

	/**
	 * A run of `*`, `_` or `~`, which opens or closes depending on what's around it.
	 *
	 * @param string $char Delimiter.
	 */
	private function read_run( string $char ): bool {
		$start  = $this->at;
		$run    = $this->take( preg_quote( $char, '/' ) . '+' )[0] ?? $char;
		$before = $start ? mb_substr( substr( $this->text, max( 0, $start - 4 ), min( 4, $start ) ), -1 ) : ' ';
		$after  = $this->at < strlen( $this->text ) ? mb_substr( substr( $this->text, $this->at, 4 ), 0, 1 ) : ' ';

		$is_space = static fn( string $near ): bool => (bool) preg_match( '/^[\s\p{Z}]$/u', $near );
		$is_mark  = static fn( string $near ): bool => (bool) preg_match( '/^[\p{P}\p{S}]$/u', $near );

		$opens  = ! $is_space( $after ) && ( ! $is_mark( $after ) || $is_space( $before ) || $is_mark( $before ) );
		$closes = ! $is_space( $before ) && ( ! $is_mark( $before ) || $is_space( $after ) || $is_mark( $after ) );

		$this->runs[]   = array(
			'piece'  => count( $this->pieces ),
			'char'   => $char,
			'count'  => strlen( $run ),
			'size'   => strlen( $run ),
			'opens'  => $opens && ( '_' !== $char || ! $closes || $is_mark( $before ) ),
			'closes' => $closes && ( '_' !== $char || ! $opens || $is_mark( $after ) ),
			'before' => '',
			'after'  => '',
		);
		$this->pieces[] = $run;

		return true;
	}

	/**
	 * `[` or `![`, which may start a link or an image.
	 *
	 * @param string $char First character.
	 */
	private function read_bracket( string $char ): bool {
		$found = $this->take( '!?\[' );

		if ( $found ) {
			$this->brackets[] = array(
				'piece'     => count( $this->pieces ),
				'at'        => $this->at,
				'runs'      => count( $this->runs ),
				'is_image'  => '!' === $char,
				'is_active' => true,
			);
			$this->pieces[]   = $found[0];
		}

		return (bool) $found;
	}

	/**
	 * `]`: closes a link or an image when a target follows it, or a reference matches.
	 */
	private function read_closing_bracket(): bool {
		$bracket = array_pop( $this->brackets );
		$label   = $bracket ? substr( $this->text, $bracket['at'], $this->at - $bracket['at'] ) : '';

		++$this->at;

		$target = $bracket && $bracket['is_active'] ? $this->read_target( $label ) : null;

		if ( ! $bracket || ! $target ) {
			$this->pieces[] = ']';
			return true;
		}

		$this->pair_runs( $bracket['runs'] );
		$inner = implode( '', array_splice( $this->pieces, $bracket['piece'] + 1 ) );

		if ( $bracket['is_image'] ) {
			$this->pieces[ $bracket['piece'] ] = $this->image_tag( $target['url'], $inner, $target['title'] );
			return true;
		}

		$this->pieces[ $bracket['piece'] ] = $this->link_tag( $target['url'], $target['title'] ) . $inner . '</a>';

		foreach ( $this->brackets as $index => $outer ) {
			$this->brackets[ $index ]['is_active'] = $outer['is_image'];
		}

		return true;
	}

	/**
	 * Where a link goes: `(url "title")`, `[label]`, or the link's own text as label.
	 *
	 * @param string $text Text between the link's brackets.
	 * @return array{url: string, title: string}|null
	 */
	private function read_target( string $text ): ?array {
		$inline = $this->take( '\(\s*' . self::LINK_TARGET . '(?:\s+' . self::LINK_TITLE . ')?\s*\)' );

		if ( $inline ) {
			return array(
				'url'   => self::unescape( ( $inline[1] ?? '' ) . ( $inline[2] ?? '' ) ),
				'title' => self::unescape( substr( $inline[3] ?? '', 1, -1 ) ),
			);
		}

		$start  = $this->at;
		$label  = $this->take( '\[((?:[^\[\]\\\\]|\\\\.)*)\]' );
		$target = $this->references[ self::normalize_label( empty( $label[1] ) ? $text : $label[1] ) ] ?? null;

		if ( ! $target ) {
			$this->at = $start;
		}

		return $target;
	}

	/**
	 * Opening tag of a link.
	 *
	 * @param string $url   URL.
	 * @param string $title Title attribute.
	 */
	private function link_tag( string $url, string $title = '' ): string {
		return sprintf( '<a href="%s"%s>', self::attribute_url( $url ), '' === $title ? '' : ' title="' . esc_attr( $title ) . '"' );
	}

	/**
	 * An image. Its title, in Markdown, is the caption.
	 *
	 * @param string $url     URL.
	 * @param string $inner   HTML between the brackets, whose text is the alternative text.
	 * @param string $caption Caption.
	 */
	private function image_tag( string $url, string $inner, string $caption ): string {
		$alt = html_entity_decode( (string) preg_replace( array( '/<img[^>]* alt="([^"]*)"[^>]*>/', '/<[^>]*>/' ), array( '$1', '' ), $inner ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return sprintf( '<img src="%s" alt="%s"%s/>', self::attribute_url( $url ), esc_attr( $alt ), '' === $caption ? '' : ' title="' . esc_attr( $caption ) . '"' );
	}

	/**
	 * A URL ready for an attribute, with spaces encoded and unsafe protocols removed.
	 *
	 * @param string $url URL.
	 */
	private static function attribute_url( string $url ): string {
		return esc_attr( wp_kses_bad_protocol( str_replace( ' ', '%20', $url ), wp_allowed_protocols() ) );
	}

	/**
	 * Pairs runs that open with runs that close, from the inside out, and writes
	 * the tags and leftover characters into their pieces.
	 *
	 * @param int $from First run to pair; earlier ones belong to outer text.
	 */
	private function pair_runs( int $from ): void {
		$runs = array_splice( $this->runs, $from );

		for ( $closer = 0; $closer < count( $runs ); $closer++ ) { // phpcs:ignore Generic.CodeAnalysis.ForLoopWithTestFunctionCall.NotAllowed, Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- Runs between a pair are removed as the loop goes.
			while ( $runs[ $closer ]['closes'] && $runs[ $closer ]['count'] ) {
				$opener = $this->opener_of( $runs, $closer );

				if ( null === $opener ) {
					break;
				}

				$used = min( 2, $runs[ $opener ]['count'], $runs[ $closer ]['count'] );
				$tag  = self::TAGS[ $runs[ $closer ]['char'] ][ $used ];

				$runs[ $opener ]['after']   = "<{$tag}>" . $runs[ $opener ]['after'];
				$runs[ $opener ]['count']  -= $used;
				$runs[ $closer ]['before'] .= "</{$tag}>";
				$runs[ $closer ]['count']  -= $used;

				foreach ( array_splice( $runs, $opener + 1, $closer - $opener - 1 ) as $unpaired ) {
					$this->write_run( $unpaired );
				}
				$closer = $opener + 1;
			}
		}

		foreach ( $runs as $run ) {
			$this->write_run( $run );
		}
	}

	/**
	 * The nearest earlier run a closing run can pair with.
	 *
	 * @param array<int, array{piece: int, char: string, count: int, size: int, opens: bool, closes: bool, before: string, after: string}> $runs   Runs.
	 * @param int                                                                                                                          $closer Closing run.
	 */
	private function opener_of( array $runs, int $closer ): ?int {
		$close = $runs[ $closer ];

		for ( $index = $closer - 1; $index >= 0; $index-- ) {
			$open = $runs[ $index ];

			if ( $open['char'] !== $close['char'] || ! $open['opens'] || ! $open['count'] ) {
				continue;
			}

			if ( '~' === $close['char'] ) {
				if ( 2 === $open['count'] && 2 === $close['count'] ) {
					return $index;
				}
				continue;
			}

			$is_ambiguous = ( $open['closes'] || $close['opens'] ) && 0 === ( $open['size'] + $close['size'] ) % 3 && ( $open['size'] % 3 || $close['size'] % 3 );

			if ( ! $is_ambiguous ) {
				return $index;
			}
		}

		return null;
	}

	/**
	 * Writes a run's tags, and the characters it didn't use, into its piece.
	 *
	 * @param array{piece: int, char: string, count: int, size: int, opens: bool, closes: bool, before: string, after: string} $run Run.
	 */
	private function write_run( array $run ): void {
		$this->pieces[ $run['piece'] ] = $run['before'] . str_repeat( $run['char'], $run['count'] ) . $run['after'];
	}
}
