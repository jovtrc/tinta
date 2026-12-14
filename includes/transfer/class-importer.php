<?php
/**
 * Markdown files as pages.
 *
 * @package Tinta
 */

namespace Tinta\Transfer;

use Tinta\Docs\Pages;
use Tinta\Docs\Post_Type;
use Tinta\Markdown\Converter;
use Tinta\Workspace\Screen;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Creates a page per file, nested like the files' folders. `Handbook.md` is the
 * page of the `Handbook` folder; a folder with no such file uses its own
 * `index.md` or `README.md`, or gets an empty page. Links between the files
 * become links between the pages.
 */
final class Importer {

	/**
	 * Most pages created at once.
	 */
	public const MAX_PAGES = 500;

	/**
	 * Reads files.
	 *
	 * @var Markdown_File
	 */
	private Markdown_File $file;

	/**
	 * Sets what creates pages and what reads the files.
	 *
	 * @param Pages     $pages     Creates pages.
	 * @param Converter $converter Converts Markdown.
	 */
	public function __construct( private Pages $pages, private Converter $converter ) {
		$this->file = new Markdown_File( $converter );
	}

	/**
	 * Creates the pages. Everything is checked first, so nothing is created when
	 * something doesn't fit.
	 *
	 * @param array<string, string> $files     Markdown by path, with extensions.
	 * @param int                   $parent_id Page they go under, or 0 for the top level.
	 * @return list<int>|WP_Error IDs of the pages created; the first is at the top.
	 */
	public function import( array $files, int $parent_id ) {
		$sources = self::with_folders( $files );
		$error   = self::check( $sources, $parent_id );

		if ( $error ) {
			return $error;
		}

		$ids   = array( '' => $parent_id );
		$links = array();

		foreach ( $sources as $path => $source ) {
			$page = $this->file->read( basename( $path ), $source['markdown'] );
			$id   = $this->pages->create(
				array(
					'title'  => $page['title'],
					'icon'   => $page['icon'],
					'parent' => $ids[ self::folder( $path ) ],
				)
			);

			if ( is_wp_error( $id ) ) {
				return $id;
			}

			$ids[ $path ]                 = $id;
			$links[ $source['file'] ]     = $id;
			$sources[ $path ]['markdown'] = $page['body'];
		}

		unset( $ids[''] );

		foreach ( $sources as $path => $source ) {
			$this->write( $ids[ $path ], self::link_pages( $source['markdown'], $source['file'], $links ) );
		}

		return array_values( $ids );
	}

	/**
	 * Writes a new page's content, once every page it may link to exists.
	 *
	 * @param int    $page_id  Page ID.
	 * @param string $markdown Markdown.
	 */
	private function write( int $page_id, string $markdown ): void {
		if ( '' !== $markdown ) {
			wp_update_post(
				wp_slash(
					array(
						'ID'           => $page_id,
						'post_content' => $this->converter->to_blocks( $markdown ),
					)
				)
			);
		}
	}

	/**
	 * Pages to create by path, each folder before what's inside it, with the
	 * Markdown and the file (without extension) each one comes from.
	 *
	 * @param array<string, string> $files Markdown by path.
	 * @return array<string, array{markdown: string, file: string}>
	 */
	private static function with_folders( array $files ): array {
		$sources = array();

		foreach ( $files as $path => $markdown ) {
			if ( ! preg_match( '/\.(?:md|markdown)$/i', $path ) ) {
				continue;
			}

			$file     = (string) preg_replace( '/\.\w+$/', '', trim( str_replace( '\\', '/', $path ), '/' ) );
			$folder   = self::folder( $file );
			$is_index = '' !== $folder && preg_match( '/^(?:index|readme)$/i', basename( $file ) ) && ! isset( $files[ "{$folder}.md" ] );

			$sources[ $is_index ? $folder : $file ] = array(
				'markdown' => $markdown,
				'file'     => $file,
			);
		}

		$ordered = array();

		foreach ( array_keys( $sources ) as $path ) {
			foreach ( array_reverse( self::folders( (string) $path ) ) as $folder ) {
				$ordered += array(
					$folder => $sources[ $folder ] ?? array(
						'markdown' => '',
						'file'     => '',
					),
				);
			}

			$ordered += array( $path => $sources[ $path ] );
		}

		return $ordered;
	}

	/**
	 * Folders a path is in, from the closest.
	 *
	 * @param string $path Path.
	 * @return list<string>
	 */
	private static function folders( string $path ): array {
		$folder = self::folder( $path );

		return '' === $folder ? array() : array( $folder, ...self::folders( $folder ) );
	}

	/**
	 * Folder of a path, or an empty string at the top.
	 *
	 * @param string $path Path.
	 */
	private static function folder( string $path ): string {
		return substr( $path, 0, (int) strrpos( $path, '/' ) );
	}

	/**
	 * Why the pages can't be created.
	 *
	 * @param array<string, mixed> $sources   Pages by path.
	 * @param int                  $parent_id Page they go under.
	 */
	private static function check( array $sources, int $parent_id ): ?WP_Error {
		if ( ! $sources ) {
			return new WP_Error( 'tinta_nothing_to_import', __( 'There are no Markdown files to import.', 'tinta' ), array( 'status' => 400 ) );
		}

		if ( count( $sources ) > self::MAX_PAGES ) {
			return new WP_Error(
				'tinta_too_many_pages',
				/* translators: %d: maximum number of pages. */
				sprintf( __( 'You can import up to %d pages at once.', 'tinta' ), self::MAX_PAGES ),
				array( 'status' => 400 )
			);
		}

		$levels = 1 + max( array_map( static fn( string $path ): int => substr_count( $path, '/' ), array_map( 'strval', array_keys( $sources ) ) ) );

		if ( $levels + ( $parent_id ? Post_Type::level( $parent_id ) : 0 ) > Post_Type::MAX_DEPTH ) {
			return new WP_Error(
				'tinta_too_deep',
				/* translators: %d: maximum number of levels. */
				sprintf( __( 'Pages can be nested up to %d levels.', 'tinta' ), Post_Type::MAX_DEPTH ),
				array( 'status' => 400 )
			);
		}

		return null;
	}

	/**
	 * Points links to imported files at their pages.
	 *
	 * @param string             $markdown Markdown.
	 * @param string             $from     File it's from.
	 * @param array<string, int> $ids      Page IDs by file.
	 */
	private static function link_pages( string $markdown, string $from, array $ids ): string {
		return (string) preg_replace_callback(
			'/\]\((?:<([^<>\n]+)\.(?:md|markdown)(?:#[^<>\n]*)?>|([^()\s<>]+)\.(?:md|markdown)(?:#[^()\s]*)?)\)/i',
			static function ( array $link ) use ( $from, $ids ): string {
				$path = self::resolve( self::folder( $from ), rawurldecode( $link[1] . ( $link[2] ?? '' ) ) );

				return isset( $ids[ $path ] ) ? '](' . Screen::url( $ids[ $path ] ) . ')' : $link[0];
			},
			$markdown
		);
	}

	/**
	 * A relative path, from the top.
	 *
	 * @param string $folder Folder it's relative to.
	 * @param string $path   Relative path.
	 */
	private static function resolve( string $folder, string $path ): string {
		$parts = '' === $folder ? array() : explode( '/', $folder );

		foreach ( explode( '/', $path ) as $part ) {
			if ( '..' === $part ) {
				array_pop( $parts );
			} elseif ( '.' !== $part ) {
				$parts[] = $part;
			}
		}

		return implode( '/', $parts );
	}
}
