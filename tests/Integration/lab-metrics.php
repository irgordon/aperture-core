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
	add_filter(
		'translations_api',
		static function (): array {
			return array( 'translations' => array() );
		}
	);
	add_filter(
		'pre_http_request',
		static function ( mixed $pre, mixed $args, string $url ) {
			$endpoint = explode( '?', $url, 2 )[0];
			$body     = match ( $endpoint ) {
				'https://api.wordpress.org/core/version-check/1.7/' => '{"offers":[],"translations":[]}',
				'https://api.wordpress.org/plugins/update-check/1.1/' => '{"plugins":{},"no_update":{},"translations":[]}',
				'https://api.wordpress.org/themes/update-check/1.1/' => '{"themes":{},"no_update":{},"translations":[]}',
				default => null,
			};
			if ( null === $body ) {
				return new \WP_Error( 'offline' );
			}
			return array(
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'body'     => $body,
				'headers'  => array(),
				'cookies'  => array(),
			);
		},
		10,
		3
	);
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
