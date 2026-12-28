<?php
/**
 * Measure the local decoder against fixed synthetic fixtures.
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
 * @return array<string,int>
 */
function aperture_limits(): array {
	$limits = array(
		'width'  => array( Imagick::RESOURCETYPE_WIDTH, 512 ),
		'height' => array( Imagick::RESOURCETYPE_HEIGHT, 512 ),
		'area'   => array( Imagick::RESOURCETYPE_AREA, 262144 ),
		'frames' => array( Imagick::RESOURCETYPE_LISTLENGTH, 4 ),
		'memory' => array( Imagick::RESOURCETYPE_MEMORY, 33554432 ),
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
	$seconds                   = 0 === $result['initial_seconds'] ? 5 : min( 5, $result['initial_seconds'] );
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
 * Measure the generated TIFF.
 *
 * @return array<string,mixed>
 */
function aperture_measure(): array {
	$file = 'fixture.tif';
	$size = filesize( $file );
	if ( ! $size || $size > 1048576 || 'image/tiff' !== ( new \finfo( FILEINFO_MIME_TYPE ) )->file( $file ) ) {
		exit( 6 );
	}
	$info = getimagesize( $file );
	if ( ! $info || IMAGETYPE_TIFF_II !== $info[2] || min( $info[0], $info[1] ) < 1 || max( $info[0], $info[1] ) > 512 ) {
		exit( 7 );
	}

	$start = hrtime( true );
	$probe = new Imagick();
	$probe->pingImage( 'TIFF:fixture.tif' );
	$count    = $probe->getNumberImages();
	$metadata = array();
	foreach ( $probe as $page ) {
		$metadata[] = array( $page->getImageWidth(), $page->getImageHeight() );
	}
	if ( 1 > $count || 4 < $count || array( $info[0], $info[1] ) !== ( $metadata[0] ?? null ) ) {
		exit( 8 );
	}
	$probe->clear();
	$images = new Imagick();
	$images->readImage( 'TIFF:fixture.tif' );
	$frames = array();
	foreach ( $images as $image ) {
		if ( 'TIFF' !== $image->getImageFormat() ) {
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

$aperture_limits = aperture_limits();
aperture_check_policy();
$aperture_observation = array(
	'php'         => PHP_VERSION,
	'imagick'     => phpversion( 'imagick' ),
	'imagemagick' => Imagick::getVersion()['versionString'],
	'limits'      => $aperture_limits,
	'gif'         => 'denied by policy',
	'result'      => aperture_measure(),
);

// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Isolated CLI probe runs without WordPress.
echo json_encode( $aperture_observation, JSON_THROW_ON_ERROR );
