<?php
/**
 * Exercise the private provider in the disposable WordPress lab.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Lab;

use ApertureCore\Storage\Local;
use ApertureCore\Storage\Storage_Error;
use RuntimeException;

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

require_once __DIR__ . '/../../src/Storage/Provider.php';
require_once __DIR__ . '/../../src/Storage/File_Identity.php';
require_once __DIR__ . '/../../src/Storage/Storage_Error.php';
require_once __DIR__ . '/../../src/Storage/Local.php';

/**
 * Require a specific redacted refusal.
 *
 * @param string   $reason    Expected reason.
 * @param callable $operation Checked operation.
 * @throws Storage_Error Unexpected refusal.
 * @throws RuntimeException Unexpected result.
 */
function aperture_refusal( string $reason, callable $operation ): void {
	try {
		$operation();
	} catch ( Storage_Error $error ) {
		if ( $error->getMessage() === $reason ) {
			return;
		}
		throw $error;
	}
	throw new RuntimeException( 'Expected refusal.' );
}

$aperture_root = $argv[1] ?? '';
if ( '' === $aperture_root || 0 === posix_geteuid() ) {
	exit( 2 );
}
define( 'APERTURE_PRIVATE_ROOT', $aperture_root );
umask( 0022 );
$aperture_stat     = is_dir( $aperture_root ) ? lstat( $aperture_root ) : false;
$aperture_host     = array(
	'site'     => 'test',
	'revision' => 'one',
	'uid'      => posix_geteuid(),
	'group'    => null,
	'core'     => __DIR__,
	'content'  => __DIR__,
	'uploads'  => __DIR__,
	'served'   => array( __DIR__ ),
	'trusted'  => true,
);
$aperture_approval = array(
	'site'     => 'test',
	'revision' => 'one',
	'uid'      => posix_geteuid(),
	'group'    => null,
	'root_id'  => hash( 'sha256', $aperture_root ),
	'dev'      => $aperture_stat['dev'] ?? 0,
	'ino'      => $aperture_stat['ino'] ?? 0,
);
$aperture_local    = new Local( $aperture_approval, static fn() => $aperture_host );
if ( isset( $argv[2] ) ) {
	aperture_refusal( $argv[2], static fn() => $aperture_local->verify_root( $aperture_approval ) );
	exit;
}

$aperture_key = bin2hex( random_bytes( 32 ) );
aperture_refusal( 'invalid_key', static fn() => $aperture_local->create( '../' . $aperture_key ) );
foreach ( array( 'b', 'c' ) as $aperture_letter ) {
	aperture_refusal( 'identity_mismatch', static fn() => $aperture_local->inspect( str_repeat( $aperture_letter, 64 ) ) );
}
$aperture_file = $aperture_local->create( $aperture_key );
aperture_refusal( 'already_exists', static fn() => $aperture_local->create( $aperture_key ) );
if ( 0100600 !== $aperture_file->mode || 0040700 !== ( $aperture_stat['mode'] ?? 0 ) ) {
	throw new RuntimeException( 'Unexpected permissions.' );
}
$aperture_file = $aperture_local->append( $aperture_key, $aperture_file, 0, STDIN, 5 );
aperture_refusal( 'write_uncertain', static fn() => $aperture_local->append( $aperture_key, $aperture_file, 5, STDIN, 6 ) );
$aperture_plan = array(
	array(
		'length' => 5,
		'hash'   => hash( 'sha256', 'first', true ),
	),
);
$aperture_file = $aperture_local->reconcile( $aperture_key, $aperture_file, 5, $aperture_plan );
$aperture_local->read_stream(
	$aperture_key,
	$aperture_file,
	0,
	5,
	static function ( string $bytes ) use ( $aperture_local, $aperture_key ): void {
		if ( 'first' !== $bytes ) {
			throw new RuntimeException( 'Unexpected bytes.' );
		}
		aperture_refusal( 'busy', static fn() => $aperture_local->inspect( $aperture_key ) );
	}
);
aperture_refusal( 'delete_blocked', static fn() => $aperture_local->delete_uncommitted( $aperture_key, $aperture_file, static fn() => false ) );
if ( ! $aperture_local->delete_uncommitted( $aperture_key, $aperture_file, static fn() => true )
	|| $aperture_local->delete_uncommitted( $aperture_key, $aperture_file, static fn() => true ) ) {
	throw new RuntimeException( 'Unexpected cleanup result.' );
}
echo 'OK';
