<?php
/**
 * Measure the isolated decoder against fixed-name private specimens.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Lab;

use Imagick;
use ImagickException;

if ( 'cli' !== PHP_SAPI || ! extension_loaded( 'imagick' ) || ! extension_loaded( 'fileinfo' ) ) {
	exit( 2 );
}

/**
 * Inspect effective limits.
 *
 * @param bool $reference Use the separate reference-export lab profile.
 * @return array<string,int>
 */
function aperture_limits( bool $reference ): array {
	$limits = array(
		'width'  => array( Imagick::RESOURCETYPE_WIDTH, $reference ? 32768 : 512 ),
		'height' => array( Imagick::RESOURCETYPE_HEIGHT, $reference ? 32768 : 512 ),
		'area'   => array( Imagick::RESOURCETYPE_AREA, $reference ? 100000000 : 262144 ),
		'frames' => array( Imagick::RESOURCETYPE_LISTLENGTH, $reference ? 32 : 4 ),
		'memory' => array( Imagick::RESOURCETYPE_MEMORY, $reference ? 1073741824 : 33554432 ),
		'map'    => array( Imagick::RESOURCETYPE_MAP, 0 ),
		'disk'   => array( Imagick::RESOURCETYPE_DISK, 0 ),
		'thread' => array( Imagick::RESOURCETYPE_THREAD, 1 ),
	);
	$result = array();
	foreach ( $limits as $name => list( $resource, $expected ) ) {
		$result[ $name ] = (int) Imagick::getResourceLimit( $resource );
		if ( $expected !== $result[ $name ] ) {
			exit( 3 );
		}
	}
	$result['initial_seconds'] = (int) Imagick::getResourceLimit( Imagick::RESOURCETYPE_TIME );
	$ceiling                   = $reference ? 30 : 5;
	$seconds                   = 0 === $result['initial_seconds'] ? $ceiling : min( $ceiling, $result['initial_seconds'] );
	if ( ! Imagick::setResourceLimit( Imagick::RESOURCETYPE_TIME, $seconds ) ) {
		exit( 4 );
	}
	$result['process_seconds'] = (int) Imagick::getResourceLimit( Imagick::RESOURCETYPE_TIME );
	if ( $seconds !== $result['process_seconds'] ) {
		exit( 4 );
	}
	return $result;
}

/** Require an explicit coder policy denial. */
function aperture_check_policy(): void {
	try {
		$control = new Imagick();
		$control->readImage( 'GIF:control.gif' );
	} catch ( ImagickException $error ) {
		if ( str_contains( strtolower( $error->getMessage() ), 'security policy' ) ) {
			return;
		}
	}
	exit( 5 );
}

/**
 * Measure the fixed-name TIFF. Never accept a caller-supplied decoder path.
 *
 * @param bool $reference Use the separate reference-export lab profile.
 * @return array<string,mixed>
 */
function aperture_measure( bool $reference ): array {
	$file       = 'fixture.tif';
	$size       = filesize( $file );
	$max_bytes  = $reference ? 200000000 : 1048576;
	$max_side   = $reference ? 32768 : 512;
	$max_frames = $reference ? 32 : 4;
	$max_pixels = $reference ? 100000000 : 262144;
	if ( ! $size || $size > $max_bytes || 'image/tiff' !== ( new \finfo( FILEINFO_MIME_TYPE ) )->file( $file ) ) {
		exit( 6 );
	}
	$info = getimagesize( $file );
	if ( ! $info || ! in_array( $info[2], array( IMAGETYPE_TIFF_II, IMAGETYPE_TIFF_MM ), true ) || min( $info[0], $info[1] ) < 1 || max( $info[0], $info[1] ) > $max_side || $info[0] > intdiv( $max_pixels, $info[1] ) ) {
		exit( 7 );
	}

	$start = hrtime( true );
	$probe = new Imagick();
	$probe->pingImage( 'TIFF:fixture.tif' );
	$count    = $probe->getNumberImages();
	$metadata = array();
	$pixels   = 0;
	if ( 1 > $count || $count > $max_frames ) {
		exit( 8 );
	}
	foreach ( $probe as $page ) {
		$width  = $page->getImageWidth();
		$height = $page->getImageHeight();
		if ( min( $width, $height ) < 1 || max( $width, $height ) > $max_side || $width > intdiv( $max_pixels - $pixels, $height ) ) {
			exit( 8 );
		}
		$pixels    += $width * $height;
		$metadata[] = array( $width, $height );
	}
	if ( count( $metadata ) !== $count || array( $info[0], $info[1] ) !== $metadata[0] ) {
		exit( 8 );
	}
	$probe->clear();
	$images = new Imagick();
	$images->readImage( 'TIFF:fixture.tif' );
	$frames = array();
	foreach ( $images as $image ) {
		if ( 'TIFF' !== $image->getImageFormat() || count( $frames ) >= $max_frames ) {
			exit( 9 );
		}
		$frames[] = array( $image->getImageWidth(), $image->getImageHeight() );
	}
	$images->clear();
	if ( $metadata !== $frames ) {
		exit( 10 );
	}
	$usage = getrusage();
	if ( ! $usage || ! isset( $usage['ru_maxrss'] ) ) {
		exit( 11 );
	}
	return array(
		'ping'       => $count,
		'decode'     => $frames,
		'elapsed_us' => (int) ( ( hrtime( true ) - $start ) / 1000 ),
		'peak_kib'   => $usage['ru_maxrss'],
	);
}

$aperture_reference = '--reference' === ( $argv[1] ?? '' );
if ( ! isset( $argv[0] ) || isset( $argv[2] ) || ( ! $aperture_reference && isset( $argv[1] ) ) ) {
	exit( 2 );
}
$aperture_limits = aperture_limits( $aperture_reference );
aperture_check_policy();
$aperture_observation = array(
	'php'         => PHP_VERSION,
	'imagick'     => phpversion( 'imagick' ),
	'imagemagick' => Imagick::getVersion()['versionString'],
	'limits'      => $aperture_limits,
	'gif'         => 'denied by policy',
	'result'      => aperture_measure( $aperture_reference ),
);

// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Isolated CLI probe runs without WordPress.
echo json_encode( $aperture_observation, JSON_THROW_ON_ERROR );
