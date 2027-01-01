<?php
/**
 * Lossless JPEG preparation.
 *
 * @package Aperture
 */

declare(strict_types=1);

namespace Aperture;

defined( 'ABSPATH' ) || exit;

/**
 * Remove application metadata and comments without regenerating image data.
 */
final class Jpeg {

	/**
	 * Accept only an uploaded JPEG within the site limit and decode budget.
	 *
	 * @param string $temporary PHP upload path.
	 */
	public static function prepare( string $temporary ): string|false {
		if ( ! is_uploaded_file( $temporary ) || filesize( $temporary ) > wp_max_upload_size() ) {
			return false;
		}
		$mime = new \finfo( FILEINFO_MIME_TYPE );
		if ( 'image/jpeg' !== $mime->file( $temporary ) ) {
			return false;
		}

		$size = wp_getimagesize( $temporary );
		if ( ! $size || IMAGETYPE_JPEG !== $size[2] ) {
			return false;
		}
		$limit  = wp_convert_hr_to_bytes( ini_get( 'memory_limit' ) );
		$budget = $limit - memory_get_usage( true );
		if ( $limit > 0 && $size[0] * $size[1] * 8 + 3 * filesize( $temporary ) > $budget ) {
			return false;
		}
		$bytes = file_get_contents( $temporary ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Verified local PHP upload.
		if ( false === $bytes || ! str_starts_with( $bytes, "\xff\xd8" ) ) {
			return false;
		}
		$clean = self::strip( $bytes );
		if ( false === $clean || ! imagecreatefromstring( $clean ) ) {
			return false;
		}
		return $clean;
	}

	/**
	 * Walk length-prefixed segments, including those between progressive scans.
	 *
	 * @param string $bytes Original JPEG bytes.
	 */
	private static function strip( string $bytes ): string|false {
		$length  = strlen( $bytes );
		$output  = "\xff\xd8";
		$offset  = 2;
		$scanned = false;
		while ( $offset + 1 < $length && "\xff" === $bytes[ $offset ] ) {
			$marker = ord( $bytes[ $offset + 1 ] );
			if ( 0xff === $marker ) {
				++$offset;
				continue;
			}
			if ( 0xd9 === $marker ) {
				return $scanned ? $output . "\xff\xd9" : false;
			}
			if ( $offset + 4 > $length ) {
				return false;
			}
			$size = ( ord( $bytes[ $offset + 2 ] ) << 8 ) + ord( $bytes[ $offset + 3 ] );
			$end  = $offset + 2 + $size;
			if ( $size < 2 || $end > $length ) {
				return false;
			}
			if ( self::keep( $marker, $bytes, $offset + 4 ) ) {
				$output .= substr( $bytes, $offset, $size + 2 );
			}
			$offset = $end;
			if ( 0xda === $marker ) {
				// Skip stuffed FF bytes and restart markers inside the compressed scan.
				if ( ! preg_match( '/\xff(?=[^\x00\xd0-\xd7\xff])/', $bytes, $next, PREG_OFFSET_CAPTURE, $end ) ) {
					return false;
				}
				$offset  = $next[0][1];
				$output .= substr( $bytes, $end, $offset - $end );
				$scanned = true;
			}
		}
		return false;
	}

	/**
	 * Of the APP segments, retain only the embedded ICC color profile.
	 *
	 * @param int    $marker  JPEG marker byte.
	 * @param string $bytes   JPEG data.
	 * @param int    $payload Start of the segment contents.
	 */
	private static function keep( int $marker, string $bytes, int $payload ): bool {
		if ( 0xe2 === $marker ) {
			return "ICC_PROFILE\0" === substr( $bytes, $payload, 12 );
		}
		return 0xfe !== $marker && ( $marker < 0xe0 || $marker > 0xef );
	}
}
