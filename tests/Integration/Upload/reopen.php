<?php
/**
 * Reopen two disposable PHP files using only PHP streams.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Lab;

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

/**
 * Check a locked handle against the saved identity and expected position.
 *
 * @param resource              $handle Opened file.
 * @param array<int|string,int> $saved Saved stat values.
 * @param int                   $offset Expected size.
 */
function aperture_matches( $handle, array $saved, int $offset ): bool {
	$stat = fstat( $handle );
	return false !== $stat
		&& $stat['dev'] === $saved['dev']
		&& $stat['ino'] === $saved['ino']
		&& $stat['uid'] === $saved['uid']
		&& 0100600 === $stat['mode']
		&& 1 === $stat['nlink']
		&& $stat['size'] === $offset;
}

/**
 * Append a fixed marker only through the checked handle.
 *
 * @phpstan-impure
 * @param string                $path Generated fixture name.
 * @param array<int|string,int> $saved Identity recorded at creation.
 * @param int                   $offset Expected position.
 */
function aperture_reopen( string $path, array $saved, int $offset ): string {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The CLI probe tests native non-truncating reopen.
	$handle = fopen( $path, 'r+b' );
	if ( false === $handle ) {
		return 'open';
	}
	try {
		if ( ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
			return 'busy';
		}
		if ( ! aperture_matches( $handle, $saved, $offset ) ) {
			return 'refused';
		}
		if ( 0 !== fseek( $handle, $offset ) || 6 !== fprintf( $handle, '%s', 'second' ) || ! fflush( $handle ) || ! fsync( $handle ) ) {
			return 'io';
		}
		return aperture_matches( $handle, $saved, $offset + 6 ) ? 'verified' : 'uncertain';
	} finally {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the tested handle and its lock.
		fclose( $handle );
	}
}

$aperture_file  = tmpfile();
$aperture_other = tmpfile();
if ( ! $aperture_file || ! $aperture_other || 5 !== fprintf( $aperture_file, '%s', 'first' ) || 5 !== fprintf( $aperture_other, '%s', 'other' )
	|| ! fflush( $aperture_file ) || ! fflush( $aperture_other ) ) {
	exit( 2 );
}
$aperture_saved = fstat( $aperture_file );
$aperture_path  = stream_get_meta_data( $aperture_file )['uri'] ?? null;
$aperture_decoy = stream_get_meta_data( $aperture_other )['uri'] ?? null;
if ( ! $aperture_saved || ! is_string( $aperture_path ) || ! is_string( $aperture_decoy )
	|| ! flock( $aperture_file, LOCK_EX | LOCK_NB )
	|| 'busy' !== aperture_reopen( $aperture_path, $aperture_saved, 5 )
	|| ! flock( $aperture_file, LOCK_UN )
	|| 'refused' !== aperture_reopen( $aperture_decoy, $aperture_saved, 5 )
	|| 'refused' !== aperture_reopen( $aperture_path, array( 'dev' => -1 ) + $aperture_saved, 5 )
	|| 'refused' !== aperture_reopen( $aperture_path, $aperture_saved, 4 )
	|| 'first' !== stream_get_contents( $aperture_file, 12, 0 )
	|| 'other' !== stream_get_contents( $aperture_other, 12, 0 )
	|| 'verified' !== aperture_reopen( $aperture_path, $aperture_saved, 5 )
	|| 'refused' !== aperture_reopen( $aperture_path, $aperture_saved, 5 )
	|| 'firstsecond' !== stream_get_contents( $aperture_file, 12, 0 ) ) {
	exit( 3 );
}
unset( $aperture_file, $aperture_other );
echo "PASS PHP reopen, contention, identity, offset, append and replay\n";
