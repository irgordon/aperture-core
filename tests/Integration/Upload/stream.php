<?php
/**
 * Exercise an inherited file in the disposable upload lab.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Lab;

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

$aperture_step   = $argv[1] ?? '';
$aperture_stream = 'read' === $aperture_step ? STDIN : STDOUT;
$aperture_stat   = fstat( $aperture_stream );

if ( ! $aperture_stat || 0100600 !== $aperture_stat['mode'] || 1 !== $aperture_stat['nlink'] ) {
	exit( 2 );
}
if ( ! flock( $aperture_stream, LOCK_EX | LOCK_NB ) ) {
	exit( 3 );
}
if ( 'read' === $aperture_step ) {
	exit( 'firstsecond' === stream_get_contents( STDIN, 12 ) ? 0 : 4 );
}

$aperture_parts = array(
	'create' => array( 0, 'first' ),
	'append' => array( 5, 'second' ),
);
if ( ! isset( $aperture_parts[ $aperture_step ] ) ) {
	exit( 5 );
}

list( $aperture_offset, $aperture_bytes ) = $aperture_parts[ $aperture_step ];
if ( $aperture_stat['size'] !== $aperture_offset || 0 !== fseek( STDOUT, $aperture_offset ) ) {
	exit( 6 );
}
if ( strlen( $aperture_bytes ) !== fprintf( STDOUT, '%s', $aperture_bytes ) || ! fflush( STDOUT ) || ! fsync( STDOUT ) ) {
	exit( 7 );
}
