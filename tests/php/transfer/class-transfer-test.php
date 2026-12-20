<?php
/**
 * Tests for exporting and importing pages.
 *
 * @package Tinta
 */

namespace Tinta\Tests\Transfer;

use Tinta\Docs\Pages;
use Tinta\Docs\Post_Type;
use Tinta\Docs\Tree;
use Tinta\Markdown\Converter;
use Tinta\Roles\Roles;
use Tinta\Transfer\Archive;
use Tinta\Transfer\Exporter;
use Tinta\Transfer\Importer;
use Tinta\Workspace\Screen;
use WP_Error;
use WP_UnitTestCase;

/**
 * Pages become files in folders and come back as the same pages.
 *
 * @covers \Tinta\Transfer\Exporter
 * @covers \Tinta\Transfer\Importer
 * @covers \Tinta\Transfer\Markdown_File
 * @covers \Tinta\Transfer\Archive
 */
final class Transfer_Test extends WP_UnitTestCase {

	/**
	 * Reads the tree.
	 *
	 * @var Tree
	 */
	private Tree $tree;

	/**
	 * Creates pages.
	 *
	 * @var Pages
	 */
	private Pages $pages;

	/**
	 * Writes files.
	 *
	 * @var Exporter
	 */
	private Exporter $exporter;

	/**
	 * Reads files.
	 *
	 * @var Importer
	 */
	private Importer $importer;

	/**
	 * Signs in a member.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->tree     = new Tree();
		$this->pages    = new Pages( $this->tree, new Post_Type( $this->tree ) );
		$this->exporter = new Exporter( $this->tree, new Converter() );
		$this->importer = new Importer( $this->pages, new Converter() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MEMBER ) ) );
	}

	/**
	 * Files follow the tree, with safe names, and links between them are relative.
	 */
	public function test_exports_a_page_and_its_subpages(): void {
		$handbook = $this->create( 'Handbook', 0, '📖' );
		$people   = $this->create( 'People & culture', $handbook );
		$remote   = $this->create( 'Remote: yes/no?', $people, '', "<!-- wp:paragraph -->\n<p>Back to <a href=\"" . Screen::url( $handbook ) . "\">the top</a></p>\n<!-- /wp:paragraph -->" );
		$this->create( 'remote- yes-no-', $people );
		$outside = $this->create( 'Outside' );
		wp_update_post(
			array(
				'ID'           => $handbook,
				'post_content' => "<!-- wp:tinta/page-link {\"pageId\":{$remote}} /-->\n\n<!-- wp:tinta/page-link {\"pageId\":{$outside}} /-->",
			)
		);

		$this->assertSame(
			array(
				'Handbook.md'                  => "# 📖 Handbook\n\n[Remote: yes/no?](Handbook/People%20%26%20culture/Remote-%20yes-no-.md)\n\n[Outside](" . Screen::url( $outside ) . ")\n",
				'Handbook/People & culture.md' => "# People & culture\n",
				'Handbook/People & culture/Remote- yes-no-.md' => "# Remote: yes/no?\n\nBack to [the top](../../Handbook.md)\n",
				'Handbook/People & culture/remote- yes-no- 2.md' => "# remote- yes-no-\n",
			),
			$this->exporter->files( $handbook )
		);
	}

	/**
	 * Exported files import as the same pages, links included, through a zip.
	 */
	public function test_exported_files_import_back(): void {
		$handbook = $this->create( 'Handbook *new*', 0, '📖' );
		$remote   = $this->create( 'Remote', $handbook, '🏠', "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Rules</h2>\n<!-- /wp:heading -->" );
		wp_update_post(
			array(
				'ID'           => $handbook,
				'post_content' => "<!-- wp:tinta/page-link {\"pageId\":{$remote}} /-->",
			)
		);
		$target = $this->create( 'Copy' );

		$path = wp_tempnam( 'import' );
		file_put_contents( $path, Archive::pack( $this->exporter->files( $handbook ) ) ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A temporary file.
		$ids = $this->importer->import( Archive::unpack( $path ), $target );
		wp_delete_file( $path );

		list( $new_handbook, $new_remote ) = $ids;

		$this->assertSame( array( 'Handbook *new*', '📖', $target ), $this->details( $new_handbook ) );
		$this->assertSame( array( 'Remote', '🏠', $new_handbook ), $this->details( $new_remote ) );
		$this->assertSame( "<!-- wp:tinta/page-link {\"pageId\":{$new_remote}} /-->", get_post( $new_handbook )->post_content );
		$this->assertSame( get_post( $remote )->post_content, get_post( $new_remote )->post_content );
	}

	/**
	 * Titles come from front matter, the first heading or the file's name.
	 */
	public function test_finds_titles(): void {
		$ids = $this->importer->import(
			array(
				'a.md'                                     => "---\ntitle: \"From front matter\"\nicon: 🎯\ntags:\n  - x\n---\n\nText",
				'b.md'                                     => "\n# 🚀 From *the* heading\n\nText",
				'c d.md'                                   => "Text\n\n# Not first",
				'Page 0123456789abcdef0123456789abcdef.md' => '',
				'2024.md'                                  => "---\ntitle: Same\n---\n# Same\n\nText",
				'diff.md'                                  => "---\ntitle: One\n---\n# Two",
				'notes.txt'                                => 'Plain text',
			),
			0
		);

		$this->assertSame(
			array(
				array( 'From front matter', '🎯', 0 ),
				array( 'From the heading', '🚀', 0 ),
				array( 'c d', '', 0 ),
				array( 'Page', '', 0 ),
				array( 'Same', '', 0 ),
				array( 'One', '', 0 ),
			),
			array_map( array( $this, 'details' ), array_slice( $ids, 0, 6 ) )
		);
		$this->assertStringNotContainsString( 'heading', get_post( $ids[4] )->post_content );
		$this->assertStringContainsString( 'Two', get_post( $ids[5] )->post_content );
	}

	/**
	 * Folders become pages: with their own file, an index or README inside them, or none.
	 */
	public function test_folders_become_pages(): void {
		$ids = $this->importer->import(
			array(
				'docs/guide/start.md'  => 'See [setup](../setup/README.md#steps), [gone](gone.md) and [web](https://example.org/x.md)',
				'docs/setup/README.md' => "# Set up\n\nBack to [start](../guide/start.md)",
				'docs.md'              => '# Documentation',
			),
			0
		);

		$this->assertSame(
			array( array( 'Documentation', '', 0 ), array( 'guide', '', $ids[0] ), array( 'start', '', $ids[1] ), array( 'Set up', '', $ids[0] ) ),
			array_map( array( $this, 'details' ), $ids )
		);

		$content = get_post( $ids[2] )->post_content;
		$this->assertStringContainsString( "doc={$ids[3]}\">setup</a>", $content );
		$this->assertStringContainsString( "doc={$ids[2]}", get_post( $ids[3] )->post_content );
		$this->assertStringContainsString( 'href="gone.md"', $content );
		$this->assertStringContainsString( 'href="https://example.org/x.md"', $content );
	}

	/**
	 * Nothing is created when there's nothing to import, or too much, or too deep.
	 *
	 * @dataProvider invalid_imports
	 *
	 * @param array<string, string> $files Files.
	 * @param string                $code  Error code.
	 */
	public function test_refuses_what_does_not_fit( array $files, string $code ): void {
		$parent_id = $this->create( 'Parent' );
		$result    = $this->importer->import( $files, $parent_id );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertSame( 1, $this->tree->children( 0 )['total'] );
		$this->assertSame( array(), $this->tree->children( $parent_id )['pages'] );
	}

	/**
	 * Files that can't be imported.
	 *
	 * @return array<string, array{array<string, string>, string}>
	 */
	public static function invalid_imports(): array {
		return array(
			'none'     => array( array(), 'tinta_nothing_to_import' ),
			'too deep' => array( array( 'a/b/c/d/e.md' => '' ), 'tinta_too_deep' ),
			'too many' => array( array_fill_keys( array_map( static fn( int $number ): string => "{$number}.md", range( 1, 501 ) ), '' ), 'tinta_too_many_pages' ),
		);
	}

	/**
	 * Zips from macOS bring files of their own, which aren't pages.
	 */
	public function test_skips_files_that_are_not_pages(): void {
		$path = wp_tempnam( 'import' );
		$zip  = Archive::pack(
			array(
				'Notes/One.md'          => 'One',
				'__MACOSX/Notes/One.md' => 'x',
				'Notes/.hidden.md'      => 'x',
				'.obsidian/a.md'        => 'x',
				'Notes/cat.png'         => 'x',
			)
		);
		file_put_contents( $path, $zip ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.file_ops_file_put_contents, WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A temporary file.

		$this->assertSame( array( 'Notes/One.md' => 'One' ), Archive::unpack( $path ) );
		wp_delete_file( $path );
	}

	/**
	 * Creates a page.
	 *
	 * @param string $title     Title.
	 * @param int    $parent_id Parent page.
	 * @param string $icon      Emoji.
	 * @param string $content   Block markup.
	 */
	private function create( string $title, int $parent_id = 0, string $icon = '', string $content = '' ): int {
		return $this->pages->create(
			array(
				'title'   => $title,
				'parent'  => $parent_id,
				'icon'    => $icon,
				'content' => $content,
			)
		);
	}

	/**
	 * A page's title, icon and parent.
	 *
	 * @param int $page_id Page ID.
	 * @return array{string, string, int}
	 */
	private function details( int $page_id ): array {
		$page = get_post( $page_id );

		return array( html_entity_decode( $page->post_title ), get_post_meta( $page_id, Post_Type::ICON_META, true ), $page->post_parent );
	}
}
