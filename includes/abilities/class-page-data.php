<?php
/**
 * Pages as abilities describe them.
 *
 * @package Tinta
 */

namespace Tinta\Abilities;

use Tinta\Databases\Schema;
use Tinta\Docs\Last_Editor;
use Tinta\Docs\Post_Type;
use Tinta\Docs\Tree;
use Tinta\Markdown\Converter;
use Tinta\Search\Search_Index;
use Tinta\Workspace\Screen;
use WP_Comment;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * What abilities return about a page, and its schema.
 */
final class Page_Data {

	/**
	 * Characters of a page's text shown with a search result.
	 */
	private const EXCERPT_LENGTH = 240;

	/**
	 * Sets where the data comes from.
	 *
	 * @param Tree      $tree      Page tree.
	 * @param Converter $converter Converts content to Markdown.
	 */
	public function __construct( private Tree $tree, private Converter $converter ) {}

	/**
	 * What identifies a page: title, icon, where it is, link and last change,
	 * whether it's a database and, in one, its values.
	 *
	 * @param int $page_id Page ID.
	 * @return array<string, mixed>
	 */
	public function summary( int $page_id ): array {
		return array(
			'id'       => $page_id,
			'title'    => self::text( get_post_field( 'post_title', $page_id, 'raw' ) ),
			'icon'     => (string) get_post_meta( $page_id, Post_Type::ICON_META, true ),
			'path'     => $this->path( $page_id ),
			'modified' => (string) get_post_modified_time( 'Y-m-d\TH:i:s\Z', true, $page_id ),
			'url'      => Screen::url( $page_id ),
			'database' => Schema::is_database( $page_id ),
		) + Database_Data::values( $page_id );
	}

	/**
	 * Loads pages, the pages they're inside, their meta and the people their
	 * values name into the cache in a few queries, so describing each one
	 * doesn't cost queries of its own.
	 *
	 * @param int[] $ids Page IDs.
	 */
	public function prime( array $ids ): void {
		$level_ids = $ids;

		for ( $level = 0; $level_ids && $level <= Post_Type::MAX_DEPTH; $level++ ) {
			_prime_post_caches( $level_ids, false );
			$level_ids = array_diff( array_unique( array_map( static fn( int $id ): int => (int) get_post_field( 'post_parent', $id ), $level_ids ) ), array( 0 ) );
		}

		Database_Data::prime_people( $ids );
	}

	/**
	 * Schema of `summary()`.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function summary_schema(): array {
		return array(
			'id'       => array(
				'type'        => 'integer',
				'description' => __( 'Page ID.', 'tinta' ),
			),
			'title'    => array( 'type' => 'string' ),
			'icon'     => array(
				'type'        => 'string',
				'description' => __( 'Emoji, or an empty string.', 'tinta' ),
			),
			'path'     => array(
				'type'        => 'string',
				'description' => __( 'Titles from the top level to the page, like "Handbook / Onboarding".', 'tinta' ),
			),
			'modified' => array(
				'type'        => 'string',
				'format'      => 'date-time',
				'description' => __( 'Last change, in UTC.', 'tinta' ),
			),
			'url'      => array(
				'type'        => 'string',
				'description' => __( 'Link to the page in the workspace.', 'tinta' ),
			),
			'database' => array(
				'type'        => 'boolean',
				'description' => __( 'Whether it’s a database: its subpages share properties, like status or due date, and each has its own values.', 'tinta' ),
			),
		) + Database_Data::values_schema();
	}

	/**
	 * The first pages right inside a page, in order, and how many there are.
	 *
	 * @param int $page_id Page ID.
	 * @param int $limit   Most subpages to list.
	 * @return array{subpages: list<array{id: int, title: string, icon: string}>, subpages_total: int}
	 */
	public function subpages( int $page_id, int $limit ): array {
		$subpages = $this->tree->children( $page_id, 0, $limit );

		return array(
			'subpages'       => array_map(
				static fn( array $page ): array => array(
					'id'    => $page['id'],
					'title' => self::text( $page['title'] ),
					'icon'  => $page['icon'],
				),
				$subpages['pages']
			),
			'subpages_total' => $subpages['total'],
		);
	}

	/**
	 * Name of the last person to edit a page.
	 *
	 * @param int $page_id Page ID.
	 */
	public function last_editor( int $page_id ): string {
		return ( new Last_Editor() )->get_field( array( 'id' => $page_id ) )['name'] ?? '';
	}

	/**
	 * Part of a page's text, around what was searched. The text has no markup
	 * left, so core's `wp_html_excerpt()` doesn't fit it: it would take
	 * `<channel>` for a tag.
	 *
	 * @param int    $page_id Page ID.
	 * @param string $search  Text searched, or an empty string.
	 */
	public function excerpt( int $page_id, string $search ): string {
		$text  = Search_Index::plain_text( (string) get_post_field( 'post_content', $page_id, 'raw' ) );
		$term  = preg_quote( trim( $search, " \"\n" ), '/' );
		$start = $term && preg_match( "/(?:^|(?<=\\s)).{0,60}{$term}/iu", $text, $found, PREG_OFFSET_CAPTURE ) ? (int) $found[0][1] : 0;
		$text  = substr( $text, $start );
		$part  = mb_substr( $text, 0, self::EXCERPT_LENGTH );

		return ( $start ? '…' : '' ) . ( $part === $text ? $text : rtrim( $part ) . '…' );
	}

	/**
	 * A page's open notes, with their replies and the text they're about.
	 *
	 * @param int $page_id Page ID.
	 * @return list<array<string, mixed>>
	 */
	public function open_notes( int $page_id ): array {
		$notes  = get_comments(
			array(
				'post_id' => $page_id,
				'type'    => 'note',
				'status'  => 'hold',
				'orderby' => 'comment_date_gmt',
				'order'   => 'ASC',
			)
		);
		$blocks = $this->noted_blocks( parse_blocks( (string) get_post_field( 'post_content', $page_id, 'raw' ) ) );
		$open   = array();

		foreach ( $notes as $note ) {
			$id = (int) $note->comment_ID;

			if ( ! $note->comment_parent ) {
				$replies     = array_filter( $notes, static fn( WP_Comment $reply ): bool => (int) $reply->comment_parent === $id );
				$open[ $id ] = self::note( $note ) + array(
					'about'   => $blocks[ $id ] ?? '',
					'replies' => array_values( array_map( array( self::class, 'note' ), $replies ) ),
				);
			}
		}

		return array_values( $open );
	}

	/**
	 * Schema of `open_notes()`.
	 *
	 * @return array<string, mixed>
	 */
	public static function notes_schema(): array {
		$note = array(
			'author' => array( 'type' => 'string' ),
			'date'   => array(
				'type'   => 'string',
				'format' => 'date-time',
			),
			'text'   => array( 'type' => 'string' ),
		);

		return array(
			'type'        => 'array',
			'description' => __( 'Open notes, oldest first.', 'tinta' ),
			'items'       => array(
				'type'       => 'object',
				'properties' => $note + array(
					'about'   => array(
						'type'        => 'string',
						'description' => __( 'Markdown of the block the note is on.', 'tinta' ),
					),
					'replies' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => $note,
						),
					),
				),
			),
		);
	}

	/**
	 * Author, date and text of a note or reply.
	 *
	 * @param WP_Comment $note Note.
	 * @return array{author: string, date: string, text: string}
	 */
	private static function note( WP_Comment $note ): array {
		return array(
			'author' => $note->comment_author,
			'date'   => str_replace( ' ', 'T', $note->comment_date_gmt ) . 'Z',
			'text'   => self::text( wp_strip_all_tags( $note->comment_content ) ),
		);
	}

	/**
	 * Markdown of the blocks with notes, by note ID.
	 *
	 * @param array<int, array<string, mixed>> $blocks Blocks.
	 * @return array<int, string>
	 */
	private function noted_blocks( array $blocks ): array {
		$noted = array();

		foreach ( $blocks as $block ) {
			$note_ids = (array) ( $block['attrs']['metadata']['noteId'] ?? array() );
			$markdown = $note_ids ? $this->converter->to_markdown( serialize_block( $block ) ) : '';
			$noted   += array_fill_keys( array_map( 'intval', $note_ids ), $markdown ) + $this->noted_blocks( $block['innerBlocks'] );
		}

		return $noted;
	}

	/**
	 * Titles from the top level to a page.
	 *
	 * @param int $page_id Page ID.
	 */
	private function path( int $page_id ): string {
		$titles = array_map(
			static function ( int $id ): string {
				$title = self::text( get_post_field( 'post_title', $id, 'raw' ) );

				return '' === $title ? __( 'Untitled', 'tinta' ) : $title;
			},
			array( ...array_reverse( get_post_ancestors( $page_id ) ), $page_id )
		);

		return implode( ' / ', $titles );
	}

	/**
	 * The error for an ID that isn't a page.
	 */
	public static function not_found(): WP_Error {
		return new WP_Error( 'tinta_invalid_page', __( 'There’s no page with this ID. It may be in the trash.', 'tinta' ), array( 'status' => 404 ) );
	}

	/**
	 * Text without HTML entities.
	 *
	 * @param string $html Text as WordPress stores it.
	 */
	public static function text( string $html ): string {
		return html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}
}
