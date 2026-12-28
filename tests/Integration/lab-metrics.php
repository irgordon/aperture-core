<?php
/**
 * Disposable site query counters.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Tests;

defined( 'ABSPATH' ) || exit;

if ( 'local' === wp_get_environment_type() && defined( 'APERTURE_TEST_LAB' ) && APERTURE_TEST_LAB ) {
	add_filter( 'pre_wp_mail', '__return_true' );
	add_filter( 'pre_http_request', static fn() => new \WP_Error( 'offline' ) );
	ob_start();
	$aperture_counts = array( 0, 0, 0 );
	$aperture_start  = microtime( true );
	add_filter(
		'query',
		static function ( string $sql ) use ( &$aperture_counts ): string {
			++$aperture_counts[2];
			if ( str_contains( $sql, 'information_schema.' ) && str_contains( $sql, 'aperture_clients' ) ) {
				++$aperture_counts[0];
			}
			if ( str_contains( $sql, 'FROM `wp_aperture_project_members`' ) ) {
				++$aperture_counts[1];
			}
			return $sql;
		}
	);
	add_action(
		'shutdown',
		static function () use ( &$aperture_counts, $aperture_start ): void {
			if ( ! headers_sent() ) {
				$aperture_counts[] = (int) ( ( microtime( true ) - $aperture_start ) * 1000000 );
				$aperture_counts[] = memory_get_peak_usage( true );
				header( 'X-Aperture-Lab: ' . implode( ',', $aperture_counts ) );
			}
		},
		0
	);
}
