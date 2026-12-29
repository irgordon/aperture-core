<?php
/**
 * Check a sealed JPEG before admitting an original.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Upload;

use Imagick;
use ImagickException;

/** Verify the worker profile, manifest and bounded header. */
final class Jpeg {
	/** Require the operator's pinned policy and its effective restrictions. */
	public static function ready(): bool {
		$profile = constant( 'APERTURE_UPLOAD_LAB' );
		$dir     = getenv( 'MAGICK_CONFIGURE_PATH' );
		if ( ! is_array( $profile ) || ! is_string( $dir ) || ! str_starts_with( $dir, '/' )
			|| ! is_readable( $dir . '/policy.xml' ) || ! is_string( $profile['jpeg_policy'] ?? null )
			|| hash_file( 'sha256', $dir . '/policy.xml' ) !== $profile['jpeg_policy']
			|| ! extension_loaded( 'fileinfo' ) || ! extension_loaded( 'imagick' )
			|| ! Imagick::queryFormats( 'JPEG' ) ) {
			return false;
		}
		$limits = array(
			Imagick::RESOURCETYPE_MEMORY => 268435456,
			Imagick::RESOURCETYPE_MAP    => 0,
			Imagick::RESOURCETYPE_DISK   => 0,
			Imagick::RESOURCETYPE_THREAD => 1,
			Imagick::RESOURCETYPE_WIDTH  => 32768,
			Imagick::RESOURCETYPE_HEIGHT => 32768,
		);
		if ( defined( 'Imagick::RESOURCETYPE_LISTLENGTH' ) ) {
			$limits[ Imagick::RESOURCETYPE_LISTLENGTH ] = 2;
		}
		foreach ( $limits as $type => $maximum ) {
			if ( Imagick::getResourceLimit( $type ) > $maximum ) {
				return false;
			}
		}
		$seconds = (int) Imagick::getResourceLimit( Imagick::RESOURCETYPE_TIME );
		$seconds = min( 30, $seconds ? $seconds : 30 );
		if ( ! Imagick::setResourceLimit( Imagick::RESOURCETYPE_TIME, $seconds ) || (int) Imagick::getResourceLimit( Imagick::RESOURCETYPE_TIME ) !== $seconds ) {
			return false;
		}
		try {
			// A valid one-pixel GIF must be denied by policy, not just fail to parse.
			( new Imagick() )->readImageBlob( "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xff\xff\xff,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;" );
		} catch ( ImagickException $error ) {
			return str_contains( strtolower( $error->getMessage() ), 'security policy' );
		}
		return false;
	}

	/**
	 * Recheck the confirmed slices, including on a later decode tick.
	 *
	 * @phpstan-param iterable<string> $blocks
	 * @param iterable   $blocks Locked file bytes.
	 * @param Chunk_Plan $plan Immutable upload plan.
	 * @return array{sha256:string,width:int,height:int}|null
	 */
	public static function inspect( iterable $blocks, Chunk_Plan $plan ): ?array {
		$whole  = hash_init( 'sha256' );
		$head   = '';
		$chunk  = '';
		$index  = 0;
		$tail   = '';
		$scan   = false;
		$marker = 2;
		foreach ( $blocks as $bytes ) {
			hash_update( $whole, $bytes );
			$added = min( strlen( $bytes ), 1048576 - strlen( $head ) );
			$head .= substr( $bytes, 0, $added );
			// Skip length-delimited metadata so an EXIF thumbnail is not a second photo.
			$window    = $tail . $bytes;
			$available = strlen( $head );
			while ( ! $scan && $marker + 4 <= $available ) {
				if ( "\xff" !== $head[ $marker ] ) {
					return null;
				}
				if ( "\xda" === $head[ $marker + 1 ] ) {
					$scan   = true;
					$window = substr( $head, $marker ) . substr( $bytes, $added );
					break;
				}
				$length = ord( $head[ $marker + 2 ] ) * 256 + ord( $head[ $marker + 3 ] );
				if ( $length < 2 ) {
					return null;
				}
				$marker += 2 + $length;
			}
			if ( $scan && ( str_contains( $window, "\xff\xd8" ) || str_contains( substr( $window, 0, -1 ), "\xff\xd9" ) ) ) {
				return null;
			}
			$tail   = substr( $window, -2 );
			$chunk .= $bytes;
			while ( $index < $plan->count ) {
				if ( strlen( $chunk ) < $plan->length( $index ) ) {
					break;
				}
				$length = $plan->length( $index );
				if ( hash( 'sha256', substr( $chunk, 0, $length ), true ) !== $plan->digests[ $index ] ) {
					return null;
				}
				$chunk = substr( $chunk, $length );
				++$index;
			}
		}
		if ( $plan->count !== $index || '' !== $chunk || ! $scan || "\xff\xd9" !== $tail
			|| ! str_starts_with( $head, "\xff\xd8\xff" ) || 'image/jpeg' !== ( new \finfo( FILEINFO_MIME_TYPE ) )->buffer( $head ) ) {
			return null;
		}
		$size = getimagesizefromstring( $head );
		if ( ! $size || IMAGETYPE_JPEG !== $size[2] || $size[0] < 1 || $size[1] < 1 || $size[0] > intdiv( 100000000, $size[1] ) ) {
			return null;
		}
		return array(
			'sha256' => hash_final( $whole ),
			'width'  => $size[0],
			'height' => $size[1],
		);
	}
}
