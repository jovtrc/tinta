<?php
/**
 * Pages as Markdown files.
 *
 * @package Tinta
 */

namespace Tinta\Transfer;

use Tinta\Docs\Tree;
use Tinta\Markdown\Converter;
use Tinta\Workspace\Screen;

defined( 'ABSPATH' ) || exit;

/**
 * Writes a page and its subpages as files: `Handbook.md`, with its subpages in
 * the `Handbook` folder. Links between exported pages point to their files.
 */
final class Exporter {

	/**
	 * Writes pages as files.
	 *
	 * @var Markdown_File
	 */
	private Markdown_File $file;

	/**
	 * Sets where pages come from and what writes them.
	 *
	 * @param Tree      $tree      Page tree.
	 * @param Converter $converter Converts Markdown.
	 */
	public function __construct( private Tree $tree, private Converter $converter ) {
		$this->file = new Markdown_File( $converter );
	}

	/**
	 * The files of a page and its subpages, in tree order.
	 *
	 * @param int $page_id Page ID.
	 * @return array<string, string> Markdown by path.
	 */
	public function files( int $page_id ): array {
		$root = $this->tree->get( array( $page_id ) )[ $page_id ] ?? null;

		if ( ! $root ) {
			return array();
		}

		$branch = $this->tree->branch( $page_id );
		$pages  = array( $page_id => $root ) + array_column( array_merge( array(), ...array_values( $branch ) ), null, 'id' );
		$paths  = self::paths( array( $root ), $branch, '' );
		$files  = array();

		foreach ( $paths as $id => $path ) {
			$body  = $this->converter->to_markdown( (string) get_post_field( 'post_content', $id, 'raw' ) );
			$title = html_entity_decode( $pages[ $id ]['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );

			$files[ "{$path}.md" ] = $this->file->write( $title, $pages[ $id ]['icon'], self::link_files( $body, $path, $paths ) );
		}

		return $files;
	}

	/**
	 * Paths of pages and their subpages, without extension.
	 *
	 * @param array<int, array{id: int, title: string}>       $siblings  Pages of a folder.
	 * @param array<int, list<array{id: int, title: string}>> $by_parent Pages by the page they're in.
	 * @param string                                          $folder    Folder, with a slash at the end.
	 * @return array<int, string> Paths by page ID.
	 */
	private static function paths( array $siblings, array $by_parent, string $folder ): array {
		$paths = array();
		$names = array();

		foreach ( $siblings as $page ) {
			$name = self::file_name( $page['title'] );
			$path = $name;
			$copy = 2;

			while ( isset( $names[ strtolower( $path ) ] ) ) {
				$path = "{$name} {$copy}";
				++$copy;
			}

			$names[ strtolower( $path ) ] = true;
			$paths[ $page['id'] ]         = $folder . $path;

			$paths += self::paths( $by_parent[ $page['id'] ] ?? array(), $by_parent, "{$folder}{$path}/" );
		}

		return $paths;
	}

	/**
	 * A title as a file name every system accepts.
	 *
	 * @param string $title Title.
	 */
	public static function file_name( string $title ): string {
		$name = html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$name = (string) preg_replace( array( '/[\/\\\\:*?"<>|\x00-\x1f]+/', '/\s+/' ), array( '-', ' ' ), $name );
		$name = trim( mb_substr( $name, 0, 100 ), ' .' );

		return '' === $name ? __( 'Untitled', 'tinta' ) : $name;
	}

	/**
	 * Points links to exported pages at their files.
	 *
	 * @param string             $markdown Markdown.
	 * @param string             $from     Path of the page it's from.
	 * @param array<int, string> $paths    Paths by page ID.
	 */
	private static function link_files( string $markdown, string $from, array $paths ): string {
		return (string) preg_replace_callback(
			'/\]\(' . preg_quote( Screen::url(), '/' ) . '&doc=(\d+)\)/',
			static fn( array $link ): string => isset( $paths[ (int) $link[1] ] ) ? '](' . self::relative( $from, $paths[ (int) $link[1] ] ) . '.md)' : $link[0],
			$markdown
		);
	}

	/**
	 * A path as seen from another, ready for a link.
	 *
	 * @param string $from Path of the file with the link.
	 * @param string $to   Path it goes to.
	 */
	private static function relative( string $from, string $to ): string {
		$from = explode( '/', $from );
		$to   = explode( '/', $to );

		while ( count( $from ) > 1 && count( $to ) > 1 && $from[0] === $to[0] ) { // phpcs:ignore Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- Both get shorter as the loop goes.
			array_shift( $from );
			array_shift( $to );
		}

		return str_repeat( '../', count( $from ) - 1 ) . implode( '/', array_map( 'rawurlencode', $to ) );
	}
}
