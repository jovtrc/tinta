<?php
/**
 * Edited Markdown back into a page.
 *
 * @package Tinta
 */

namespace Tinta\Markdown;

use Text_Diff;
use Text_Diff_Op_add;
use Text_Diff_Op_change;
use Text_Diff_Op_copy;

defined( 'ABSPATH' ) || exit;

/**
 * Puts the blocks of edited Markdown in place of a page's blocks. Blocks whose
 * Markdown is the same stay as they were, with what Markdown can't say (colors,
 * alignment, image sizes), even when they moved. A block whose text changed
 * keeps its metadata, which is where the notes attached to it are.
 */
final class Merger {

	/**
	 * Sets the writer that tells which blocks say the same.
	 *
	 * @param Block_Writer $writer Writes blocks as Markdown.
	 */
	public function __construct( private Block_Writer $writer ) {
		require_once ABSPATH . 'wp-includes/wp-diff.php';
	}

	/**
	 * The new blocks, each with what it keeps from the old ones.
	 *
	 * @param array<int, array<string, mixed>> $current Current blocks.
	 * @param array<int, array<string, mixed>> $edited  Blocks of the edited Markdown.
	 * @return list<array<string, mixed>>
	 */
	public function merge( array $current, array $edited ): array {
		$diff   = new Text_Diff( 'auto', array( $this->keys( $current ), $this->keys( $edited ) ) );
		$merged = array();
		$moved  = array();

		foreach ( $diff->getDiff() as $edit ) {
			$before = array_splice( $current, 0, $edit->norig() );
			$after  = array_splice( $edited, 0, $edit->nfinal() );

			if ( $edit instanceof Text_Diff_Op_copy ) {
				array_push( $merged, ...$before );
				continue;
			}

			if ( $edit instanceof Text_Diff_Op_change && array_column( $before, 'blockName' ) === array_column( $after, 'blockName' ) ) {
				array_push( $merged, ...array_map( $this->keep_metadata( ... ), $before, $after ) );
				continue;
			}

			array_push( $moved, ...$before );
			array_push( $merged, ...$after );
		}

		return $this->restore_moved( $merged, $moved );
	}

	/**
	 * A text per block, the same for blocks that say the same.
	 *
	 * @param array<int, array<string, mixed>> $blocks Blocks.
	 * @return list<string>
	 */
	private function keys( array $blocks ): array {
		return array_map( fn( array $block ): string => md5( $this->writer->write( array( $block ) ) ), array_values( $blocks ) );
	}

	/**
	 * An edited block with the metadata it had, and the same for the blocks inside it.
	 *
	 * @param array<string, mixed> $before Block before the edit.
	 * @param array<string, mixed> $after  Block after the edit.
	 * @return array<string, mixed>
	 */
	private function keep_metadata( array $before, array $after ): array {
		if ( isset( $before['attrs']['metadata'] ) ) {
			$after['attrs']['metadata'] = $before['attrs']['metadata'];
		}

		$after['innerBlocks'] = $this->merge( $before['innerBlocks'], $after['innerBlocks'] );

		return $after;
	}

	/**
	 * Puts back blocks that only changed places.
	 *
	 * @param list<array<string, mixed>> $merged Blocks so far.
	 * @param list<array<string, mixed>> $moved  Old blocks no longer where they were.
	 * @return list<array<string, mixed>>
	 */
	private function restore_moved( array $merged, array $moved ): array {
		$places = array_flip( $this->keys( $moved ) );

		if ( ! $places ) {
			return $merged;
		}

		foreach ( $this->keys( $merged ) as $index => $key ) {
			if ( isset( $places[ $key ] ) ) {
				$merged[ $index ] = $moved[ $places[ $key ] ];
				unset( $places[ $key ] );
			}
		}

		return $merged;
	}
}
