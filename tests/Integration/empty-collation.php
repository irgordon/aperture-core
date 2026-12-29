<?php
/**
 * Test activation with an empty collation.
 *
 * @package ApertureCore
 */

if ( 'cli' !== PHP_SAPI ) {
	exit;
}

if ( ! defined( 'ABSPATH' ) || ! is_string( ABSPATH ) || 'local' !== wp_get_environment_type() ) {
	throw new RuntimeException( 'Use a disposable local WordPress installation.' );
}

require_once ABSPATH . 'wp-admin/includes/plugin.php';

global $wpdb;
$aperture_plugin = 'aperture-core/aperture-core.php';
if ( ! $wpdb instanceof wpdb || '' !== $wpdb->collate || ! in_array( $wpdb->charset, array( 'latin1', '' ), true ) ) {
	throw new RuntimeException( 'Use latin1 with blank DB_COLLATE or omit both settings.' );
}
if ( null !== get_option( 'aperture_schema_version', null ) || in_array( $aperture_plugin, (array) get_option( 'active_plugins' ), true ) ) {
	throw new RuntimeException( 'Start with an inactive plugin and a fresh site.' );
}

$aperture_result = activate_plugin( $aperture_plugin );
if ( is_wp_error( $aperture_result ) || ! is_plugin_active( $aperture_plugin ) || '2' !== get_option( 'aperture_schema_version' ) ) {
	throw new RuntimeException( 'Activation did not complete schema 2.' );
}

require __DIR__ . '/verify-charset.php';
