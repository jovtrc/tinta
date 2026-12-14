<?php
/**
 * Zip files of Markdown.
 *
 * @package Tinta
 */

namespace Tinta\Transfer;

use WP_Error;
use ZipArchive;

defined( 'ABSPATH' ) || exit;

/**
 * Packs files into a zip and reads Markdown files out of one, without writing
 * what's inside it to disk.
 */
final class Archive {

	/**
	 * Largest Markdown file read, in bytes.
	 */
	private const MAX_FILE_SIZE = 2 * MB_IN_BYTES;

	/**
	 * Packs files.
	 *
	 * @param array<string, string> $files Contents by path.
	 * @return string|WP_Error The zip's bytes.
	 */
	public static function pack( array $files ) {
		if ( ! class_exists( ZipArchive::class ) ) {
			return self::missing_extension();
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';

		$path = wp_tempnam( 'tinta-export' );
		$zip  = new ZipArchive();
		$zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );

		foreach ( $files as $name => $content ) {
			$zip->addFromString( $name, $content );
		}

		$zip->close();
		$bytes = (string) file_get_contents( $path ); // phpcs:ignore WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- A local temporary file.
		wp_delete_file( $path );

		return $bytes;
	}

	/**
	 * Reads the Markdown files of a zip, in its order; hidden files and the ones
	 * macOS adds are left out.
	 *
	 * @param string $path Zip file.
	 * @return array<string, string>|WP_Error Markdown by path.
	 */
	public static function unpack( string $path ) {
		if ( ! class_exists( ZipArchive::class ) ) {
			return self::missing_extension();
		}

		$zip = new ZipArchive();

		if ( true !== $zip->open( $path, ZipArchive::RDONLY ) ) {
			return new WP_Error( 'tinta_invalid_zip', __( 'The .zip file can’t be opened.', 'tinta' ), array( 'status' => 400 ) );
		}

		$files = array();

		for ( $index = 0; $index < $zip->numFiles && count( $files ) <= Importer::MAX_PAGES; $index++ ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase, Generic.CodeAnalysis.ForLoopWithTestFunctionCall.NotAllowed, Squiz.PHP.DisallowSizeFunctionsInLoops.Found -- PHP's own property; reading stops past the limit.
			$name = (string) $zip->getNameIndex( $index );

			if ( preg_match( '/\.(?:md|markdown)$/i', $name ) && ! preg_match( '/(?:^|\/)(?:\.|__MACOSX\/)/', $name ) ) {
				$files[ $name ] = (string) $zip->getFromIndex( $index, self::MAX_FILE_SIZE + 1 );
			}

			if ( strlen( $files[ $name ] ?? '' ) > self::MAX_FILE_SIZE ) {
				return new WP_Error(
					'tinta_file_too_large',
					/* translators: 1: file name, 2: size, like "2 MB". */
					sprintf( __( '%1$s is larger than %2$s.', 'tinta' ), basename( $name ), size_format( self::MAX_FILE_SIZE ) ),
					array( 'status' => 400 )
				);
			}
		}

		$zip->close();

		return $files;
	}

	/**
	 * The error for servers without PHP's zip extension.
	 */
	private static function missing_extension(): WP_Error {
		return new WP_Error( 'tinta_no_zip', __( 'This server can’t handle .zip files: PHP’s zip extension is missing.', 'tinta' ), array( 'status' => 501 ) );
	}
}
