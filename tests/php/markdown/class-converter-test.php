<?php
/**
 * Tests for the Markdown converter.
 *
 * @package Tinta
 */

namespace Tinta\Tests\Markdown;

use Tinta\Docs\Post_Type;
use Tinta\Markdown\Converter;
use Tinta\Roles\Roles;
use Tinta\Workspace\Screen;
use WP_UnitTestCase;

/**
 * Pages become Markdown and come back the same; Markdown from anywhere becomes the editor's own blocks.
 *
 * @covers \Tinta\Markdown\Converter
 * @covers \Tinta\Markdown\Block_Reader
 * @covers \Tinta\Markdown\Block_Writer
 * @covers \Tinta\Markdown\Block_Factory
 * @covers \Tinta\Markdown\Inline_Reader
 * @covers \Tinta\Markdown\Inline_Writer
 * @covers \Tinta\Markdown\Alerts
 * @covers \Tinta\Markdown\Emoji
 */
final class Converter_Test extends WP_UnitTestCase {

	/**
	 * Converts both ways.
	 *
	 * @var Converter
	 */
	private Converter $converter;

	/**
	 * Signs in a member.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->converter = new Converter();
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MEMBER ) ) );
	}

	/**
	 * Each block's Markdown reads back as exactly the same block.
	 *
	 * @dataProvider blocks_with_markdown
	 *
	 * @param string $blocks   Block markup, as the editor saves it.
	 * @param string $markdown Its Markdown.
	 */
	public function test_round_trips( string $blocks, string $markdown ): void {
		$this->assertSame( $markdown, $this->converter->to_markdown( $blocks ) );
		$this->assertSameBlocks( $blocks, $this->converter->to_blocks( $markdown ) );
	}

	/**
	 * Blocks and their Markdown.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function blocks_with_markdown(): array {
		return array(
			'formats'                   => array(
				self::paragraph( 'A <strong>bold</strong>, <em>italic</em>, <s>struck</s> and <code>code</code> text with a <a href="https://example.org/a">link</a>.' ),
				'A **bold**, *italic*, ~~struck~~ and `code` text with a [link](https://example.org/a).',
			),
			'formats without Markdown'  => array(
				self::paragraph( 'Press <kbd>Ctrl</kbd>, H<sub>2</sub>O and <mark style="background-color:#ff0" class="has-inline-color">this</mark>' ),
				'Press <kbd>Ctrl</kbd>, H<sub>2</sub>O and <mark style="background-color:#ff0" class="has-inline-color">this</mark>',
			),
			'formats inside words'      => array(
				self::paragraph( 'un<strong>believ</strong>able, a<strong>"b"</strong>c' ),
				'un<strong>believ</strong>able, a<strong>"b"</strong>c',
			),
			'syntax that is only text'  => array(
				self::paragraph( '2 * 3 * 4, *args, snake_case_name, __init__, `tick, [x](y), &lt;div&gt; &amp;amp; a \ b' ),
				'2 * 3 * 4, \*args, snake_case_name, \_\_init\_\_, \`tick, \[x](y), \<div> \&amp; a \\\\ b',
			),
			'paragraphs like blocks'    => array(
				self::paragraph( '# Not a heading' ) . self::paragraph( '- Not a list' ) . self::paragraph( '1. Not a list' ) . self::paragraph( '&gt; Not a quote' ) . self::paragraph( '---' ) . self::paragraph( '[!NOTE]' ),
				"\\# Not a heading\n\n\\- Not a list\n\n1\\. Not a list\n\n\\> Not a quote\n\n\\---\n\n\\[!NOTE]",
			),
			'line breaks'               => array( self::paragraph( 'One<br>Two' ), "One\\\nTwo" ),
			'bare URL'                  => array( self::paragraph( 'See <a href="https://example.org/?a=1&amp;b=2">https://example.org/?a=1&amp;b=2</a>' ), 'See <https://example.org/?a=1&b=2>' ),
			'exclamation before a link' => array( self::paragraph( 'Look!<a href="https://example.org/a">here</a>' ), 'Look\![here](https://example.org/a)' ),
			'headings'                  => array(
				"<!-- wp:heading {\"level\":1} -->\n<h1 class=\"wp-block-heading\">One</h1>\n<!-- /wp:heading -->\n\n<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Two <em>2</em></h2>\n<!-- /wp:heading -->",
				"# One\n\n## Two *2*",
			),
			'nested lists'              => array(
				"<!-- wp:list -->\n<ul class=\"wp-block-list\"><!-- wp:list-item -->\n<li>One<!-- wp:list {\"ordered\":true,\"start\":3} -->\n<ol start=\"3\" class=\"wp-block-list\"><!-- wp:list-item -->\n<li>Three</li>\n<!-- /wp:list-item -->\n\n<!-- wp:list-item -->\n<li>Four</li>\n<!-- /wp:list-item --></ol>\n<!-- /wp:list --></li>\n<!-- /wp:list-item -->\n\n<!-- wp:list-item -->\n<li>Two</li>\n<!-- /wp:list-item --></ul>\n<!-- /wp:list -->",
				"- One\n\n  3. Three\n  4. Four\n- Two",
			),
			'tasks'                     => array(
				"<!-- wp:list -->\n<ul class=\"wp-block-list\"><!-- wp:list-item -->\n<li>☐ To do</li>\n<!-- /wp:list-item -->\n\n<!-- wp:list-item -->\n<li>☑ Done</li>\n<!-- /wp:list-item --></ul>\n<!-- /wp:list -->",
				"- [ ] To do\n- [x] Done",
			),
			'two lists in a row'        => array(
				"<!-- wp:list -->\n<ul class=\"wp-block-list\"><!-- wp:list-item -->\n<li>One</li>\n<!-- /wp:list-item --></ul>\n<!-- /wp:list -->\n\n<!-- wp:list -->\n<ul class=\"wp-block-list\"><!-- wp:list-item -->\n<li>Two</li>\n<!-- /wp:list-item --></ul>\n<!-- /wp:list -->",
				"- One\n\n<!-- -->\n\n- Two",
			),
			'quote'                     => array(
				"<!-- wp:quote -->\n<blockquote class=\"wp-block-quote\">" . self::paragraph( 'One' ) . "\n\n" . self::paragraph( 'Two' ) . "</blockquote>\n<!-- /wp:quote -->",
				"> One\n>\n> Two",
			),
			'callouts'                  => array(
				"<!-- wp:tinta/callout -->\n<div class=\"wp-block-tinta-callout\"><span class=\"wp-block-tinta-callout__emoji\" aria-hidden=\"true\">💡</span><div class=\"wp-block-tinta-callout__content\">" . self::paragraph( 'Tip' ) . "</div></div>\n<!-- /wp:tinta/callout -->\n\n<!-- wp:tinta/callout {\"emoji\":\"🎉\"} -->\n<div class=\"wp-block-tinta-callout\"><span class=\"wp-block-tinta-callout__emoji\" aria-hidden=\"true\">🎉</span><div class=\"wp-block-tinta-callout__content\">" . self::paragraph( 'Party' ) . "</div></div>\n<!-- /wp:tinta/callout -->",
				"> [!TIP]\n> Tip\n\n> [!NOTE] 🎉\n> Party",
			),
			'code'                      => array(
				"<!-- wp:code {\"className\":\"language-php\"} -->\n<pre class=\"wp-block-code language-php\"><code>  if ( \$a &lt; \$b ) {\n\techo \$c&#91;0];\n  }\n</code></pre>\n<!-- /wp:code -->",
				"```php\n  if ( \$a < \$b ) {\n\techo \$c[0];\n  }\n\n```",
			),
			'code with fences'          => array(
				"<!-- wp:code -->\n<pre class=\"wp-block-code\"><code>```js\n1\n```</code></pre>\n<!-- /wp:code -->",
				"````\n```js\n1\n```\n````",
			),
			'preformatted'              => array( "<!-- wp:preformatted -->\n<pre class=\"wp-block-preformatted\">a\n  b</pre>\n<!-- /wp:preformatted -->", "```text\na\n  b\n```" ),
			'separator'                 => array( "<!-- wp:separator -->\n<hr class=\"wp-block-separator has-alpha-channel-opacity\"/>\n<!-- /wp:separator -->", '---' ),
			'image'                     => array(
				"<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"https://example.org/a.png\" alt=\"A [cat]\"/><figcaption class=\"wp-element-caption\">A caption</figcaption></figure>\n<!-- /wp:image -->",
				'![A \[cat\]](https://example.org/a.png "A caption")',
			),
			'table'                     => array(
				"<!-- wp:table -->\n<figure class=\"wp-block-table\"><table class=\"has-fixed-layout\"><thead><tr><th>Name</th><th class=\"has-text-align-right\" data-align=\"right\">Total</th></tr></thead><tbody><tr><td><strong>A</strong>|B</td><td class=\"has-text-align-right\" data-align=\"right\">1<br>2</td></tr></tbody></table></figure>\n<!-- /wp:table -->",
				"| Name | Total |\n| --- | --: |\n| **A**\|B | 1<br>2 |",
			),
			'table without a header'    => array(
				"<!-- wp:table -->\n<figure class=\"wp-block-table\"><table class=\"has-fixed-layout\"><tbody><tr><td>A</td><td>B</td></tr></tbody></table></figure>\n<!-- /wp:table -->",
				"|  |  |\n| --- | --- |\n| A | B |",
			),
			'toggle'                    => array(
				"<!-- wp:details {\"showContent\":true} -->\n<details class=\"wp-block-details\" open><summary>More <em>here</em></summary>" . self::paragraph( 'Inside' ) . "</details>\n<!-- /wp:details -->",
				"<details open>\n<summary>More <em>here</em></summary>\n\nInside\n\n</details>",
			),
			'blocks without Markdown'   => array(
				"<!-- wp:columns -->\n<div class=\"wp-block-columns\"><!-- wp:column -->\n<div class=\"wp-block-column\">" . self::paragraph( 'Left' ) . "</div>\n<!-- /wp:column --></div>\n<!-- /wp:columns -->\n\n<!-- wp:embed {\"url\":\"https://www.youtube.com/watch?v=1\",\"type\":\"video\",\"providerNameSlug\":\"youtube\"} -->\n<figure class=\"wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube\"><div class=\"wp-block-embed__wrapper\">\nhttps://www.youtube.com/watch?v=1\n</div></figure>\n<!-- /wp:embed -->",
				"<!-- wp:columns -->\n<div class=\"wp-block-columns\"><!-- wp:column -->\n<div class=\"wp-block-column\">" . self::paragraph( 'Left' ) . "</div>\n<!-- /wp:column --></div>\n<!-- /wp:columns -->\n\n<!-- wp:embed {\"url\":\"https://www.youtube.com/watch?v=1\",\"type\":\"video\",\"providerNameSlug\":\"youtube\"} -->\n<figure class=\"wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube\"><div class=\"wp-block-embed__wrapper\">\nhttps://www.youtube.com/watch?v=1\n</div></figure>\n<!-- /wp:embed -->",
			),
		);
	}

	/**
	 * Markdown other tools write becomes the same blocks as Tinta's own.
	 *
	 * @dataProvider markdown_variants
	 *
	 * @param string $variant Markdown from elsewhere.
	 * @param string $own     The way Tinta writes it.
	 */
	public function test_reads_other_styles( string $variant, string $own ): void {
		$this->assertSame( $own, $this->converter->to_markdown( $this->converter->to_blocks( $variant ) ) );
	}

	/**
	 * Markdown from elsewhere, and how Tinta writes it.
	 *
	 * @return array<string, array{string, string}>
	 */
	public static function markdown_variants(): array {
		return array(
			'underlined headings'       => array( "Title\n=====\n\nPart\n---", "# Title\n\n## Part" ),
			'other markers'             => array( "* __One__\n+ _Two_\n\n2) Three", "- **One**\n\n<!-- -->\n\n- *Two*\n\n<!-- -->\n\n2. Three" ),
			'windows line ends'         => array( "# One\r\n\r\nTwo\r\nlines", "# One\n\nTwo lines" ),
			'tabs in lists'             => array( "-\tOne\n\t-\tTwo", "- One\n  - Two" ),
			'tabs in code'              => array( "- One\n  ```\n  \tif\n  ```\n\n> ```\n> \tfi\n> ```", "- One\n\n```\n\tif\n```\n\n> ```\n> \tfi\n> ```" ),
			'references'                => array( "See [the docs][Docs].\n\n[docs]: https://example.org/docs 'Docs'", 'See [the docs](https://example.org/docs "Docs").' ),
			'bare links'                => array( 'Go to https://example.org/a_b_c. Or www.example.org (now)', 'Go to <https://example.org/a_b_c>. Or [www.example.org](https://www.example.org) (now)' ),
			'code in a list'            => array( "1. Run:\n\n   ```sh\n   ls\n   ```\n\n2. Done", "1. Run:\n\n```sh\nls\n```\n\n2. Done" ),
			'paragraphs in a list item' => array( "- One\n\n  More\n- Two", "- One\n\n  More\n- Two" ),
			'other alerts'              => array( "> [!warning] Careful\n> Text", "> [!WARNING]\n> **Careful**\n>\n> Text" ),
			'tags that are not HTML'    => array( 'A List<String> and <T>', 'A List\<String> and \<T>' ),
			'comments'                  => array( "One <!-- note --> two\n\n<!-- a\n\nb -->\n\nThree", "One  two\n\nThree" ),
			'broken HTML'               => array( 'One <b>two', 'One **two**' ),
		);
	}

	/**
	 * Markdown can come from anywhere: scripts, handlers and unsafe links don't get in,
	 * even for administrators.
	 */
	public function test_removes_unsafe_html(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$blocks = $this->converter->to_blocks( "<script>alert(1)</script>\n\n[a](javascript:alert(2)) <img src=x onerror=alert(3)> <a href=\"java&#115;cript:alert(4)\">b</a>\n\n<iframe src=\"https://example.org\"></iframe>\n\n<div onclick=\"alert(5)\">c</div>" );

		$this->assertDoesNotMatchRegularExpression( '/<script|javascript:|onerror|<iframe|onclick/i', $blocks );
	}

	/**
	 * Shortcodes in code stay code.
	 */
	public function test_escapes_shortcodes_in_code(): void {
		$this->assertStringContainsString( '&#91;gallery]', $this->converter->to_blocks( "```\n[gallery]\n```" ) );
	}

	/**
	 * A link to a page, alone in a paragraph, is a Page link with the page's current title and icon.
	 */
	public function test_page_links(): void {
		$page_id = self::factory()->post->create(
			array(
				'post_type'   => Post_Type::NAME,
				'post_status' => 'private',
				'post_title'  => 'Road_map & *plans*',
				'meta_input'  => array( Post_Type::ICON_META => '🗺️' ),
			)
		);
		$block   = "<!-- wp:tinta/page-link {\"pageId\":{$page_id}} /-->";

		$markdown = $this->converter->to_markdown( $block );

		$this->assertSame( '[🗺️ Road_map & \*plans\*](' . Screen::url( $page_id ) . ')', $markdown );
		$this->assertSame( $block, $this->converter->to_blocks( $markdown ) );
	}

	/**
	 * A link to a page the reader can't open keeps its ID and says nothing else.
	 */
	public function test_hides_titles_of_unreadable_pages(): void {
		$page_id = self::factory()->post->create(
			array(
				'post_type'   => Post_Type::NAME,
				'post_status' => 'private',
				'post_title'  => 'Secret',
			)
		);
		wp_set_current_user( 0 );

		$this->assertSame( "<!-- wp:tinta/page-link {\"pageId\":{$page_id}} /-->", $this->converter->to_markdown( "<!-- wp:tinta/page-link {\"pageId\":{$page_id}} /-->" ) );
	}

	/**
	 * An image from the media library keeps its ID.
	 */
	public function test_finds_media_library_images(): void {
		$id  = self::factory()->attachment->create_object( 'cat.png', 0, array( 'post_mime_type' => 'image/png' ) );
		$url = wp_get_attachment_url( $id );

		$block = parse_blocks( $this->converter->to_blocks( "![Cat]({$url})" ) )[0];

		$this->assertSame( $id, $block['attrs']['id'] );
		$this->assertStringContainsString( "wp-image-{$id}", $block['innerHTML'] );
	}

	/**
	 * Very deep nesting stops instead of using up memory.
	 */
	public function test_limits_nesting(): void {
		$blocks = $this->converter->to_blocks( str_repeat( '> ', 500 ) . 'deep' );

		$this->assertStringContainsString( 'deep', $blocks );
		$this->assertLessThan( 30, substr_count( $blocks, '<!-- wp:quote' ) );
	}

	/**
	 * A paragraph block.
	 *
	 * @param string $html Inline HTML.
	 */
	private static function paragraph( string $html ): string {
		return "<!-- wp:paragraph -->\n<p>{$html}</p>\n<!-- /wp:paragraph -->";
	}

	/**
	 * Asserts two texts hold the same blocks: the same names, attributes and HTML,
	 * whatever the spaces between blocks and the order of HTML attributes.
	 *
	 * @param string $expected Block markup.
	 * @param string $actual   Block markup.
	 */
	private function assertSameBlocks( string $expected, string $actual ): void {
		$this->assertSame( self::simplify( $expected ), self::simplify( $actual ) );
	}

	/**
	 * Blocks as nested name, attributes and normalized HTML.
	 *
	 * @param string $content Block markup.
	 * @return list<mixed>
	 */
	private static function simplify( string $content ): array {
		$walk = static function ( array $blocks ) use ( &$walk ): array {
			$list = array();
			foreach ( $blocks as $block ) {
				if ( null !== $block['blockName'] || '' !== trim( $block['innerHTML'] ) ) {
					$list[] = array( $block['blockName'], $block['attrs'], build_visual_html_tree( trim( $block['innerHTML'] ), '<body>' ), $walk( $block['innerBlocks'] ) );
				}
			}
			return $list;
		};

		return $walk( parse_blocks( $content ) );
	}
}
