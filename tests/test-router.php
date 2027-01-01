<?php
/**
 * Route table check. Run with: php tests/test-router.php
 *
 * @package Aperture
 */

declare(strict_types=1);

define( 'ABSPATH', __DIR__ );
require dirname( __DIR__ ) . '/plugin/includes/class-router.php';

use Aperture\Router;

$cases = array(
	array( 'clients.example.com', '', 'portal.home' ),
	array( 'example.com', 'clients', 'portal.home' ),
	array( 'clients.example.com', 'session/abc', 'session.view' ),
	array( 'example.com', 'clients/session/abc', 'session.view' ),
	array( 'clients.example.com', 'session/abc/cover', 'session.cover' ),
	array( 'example.com', 'clients/session/abc/cover', 'session.cover' ),
	array( 'example.com', 'clients/session/abc/media/7', 'session.media' ),
	array( 'clients.example.com', 'session/abc/action', 'session.action' ),
	array( 'clients.example.com', 'about', null ),
	array( 'example.com', 'about', null ),
);

foreach ( $cases as list( $host, $path, $expected ) ) {
	$portal = Router::portal_path( $host, $path, 'www.example.com' );
	$actual = null === $portal ? null : Router::route( $portal );
	if ( $actual !== $expected ) {
		fwrite( STDERR, "FAIL {$host} /{$path}\n" );
		exit( 1 );
	}
}
echo 'OK ' . count( $cases ) . " routes\n";
