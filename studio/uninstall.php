<?php
/**
 * Uninstall handler for Aperture Core.
 *
 * Ordinary uninstall preserves studio records, approvals, payments, audit history, and private media
 * per Governance policy unless explicit destructive confirmation was recorded by the designated owner.
 * With purge confirmed, everything the plugin owns is removed: tables, options, owner capabilities,
 * the staff role, the scheduled maintenance hook, and the managed private-storage contents.
 *
 * @package ApertureCore
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$aperture_confirm_purge = get_option( 'aperture_core_confirm_uninstall_purge', 'no' ) === 'yes';
if ( ! $aperture_confirm_purge ) {
	return;
}

// WordPress runs this file without the plugin's normal runtime, so the
// classes used below are loaded explicitly (and only when missing).
if ( ! class_exists( \ApertureCore\Schema::class, false ) ) {
	require_once __DIR__ . '/includes/class-schema.php';
}
if ( ! class_exists( \ApertureCore\Security::class, false ) ) {
	require_once __DIR__ . '/includes/class-security.php';
}

// Neither a legacy schema nor an interrupted or drifted Studio schema may be purged.
if ( 'current' !== \ApertureCore\Schema::inspect_compatibility() ) {
	return;
}

// Read purge inputs before any option is deleted.
$aperture_owner_id = (int) get_option( 'aperture_core_owner_id', 0 );
$aperture_settings = get_option( 'aperture_core_settings', array() );
$aperture_settings = is_array( $aperture_settings ) ? $aperture_settings : array();

global $wpdb;

$aperture_tables = array(
	'clients',
	'projects',
	'assets',
	'selections',
	'approvals',
	'payments',
	'tokens',
	'releases',
	'audit',
);

foreach ( $aperture_tables as $aperture_short ) {
	if ( false === $wpdb->query( $wpdb->prepare( 'DROP TABLE %i', \ApertureCore\Schema::table( $aperture_short ) ) ) ) {
		// Preserve settings, capabilities and private files if table removal is incomplete.
		return;
	}
}

// Strip the four studio capabilities from the designated owner account.
if ( 0 < $aperture_owner_id ) {
	$aperture_owner = get_userdata( $aperture_owner_id );
	if ( $aperture_owner instanceof WP_User ) {
		foreach ( array( \ApertureCore\Security::CAP_PROJECTS, \ApertureCore\Security::CAP_PAYMENTS, \ApertureCore\Security::CAP_DELIVERY, \ApertureCore\Security::CAP_SETTINGS ) as $aperture_cap ) {
			$aperture_owner->remove_cap( $aperture_cap );
		}
	}
}

remove_role( 'aperture_staff' );

wp_clear_scheduled_hook( 'aperture_core_daily_maintenance' );

// Remove the plugin-managed contents of the private storage directory. The
// path is validated without creating it, and deletion is scoped strictly to
// the subdirectories and hardening files the plugin itself manages — the
// storage root itself and anything else inside it is never touched.
$aperture_storage_root = isset( $aperture_settings['storage_root'] ) ? (string) $aperture_settings['storage_root'] : '';
if ( '' !== $aperture_storage_root ) {
	$aperture_valid_root = \ApertureCore\Security::validate_storage_root( $aperture_storage_root, false );
	if ( is_string( $aperture_valid_root ) ) {
		$aperture_delete_tree = static function ( string $dir ) use ( &$aperture_delete_tree ): void {
			$entries = scandir( $dir );
			if ( false === $entries ) {
				return;
			}
			foreach ( $entries as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				$path = $dir . DIRECTORY_SEPARATOR . $entry;
				if ( is_dir( $path ) && ! is_link( $path ) ) {
					$aperture_delete_tree( $path );
					rmdir( $path );
				} else {
					unlink( $path );
				}
			}
		};

		foreach ( array( 'originals', 'proofs', 'finals', 'archives' ) as $aperture_subdir ) {
			$aperture_target = $aperture_valid_root . DIRECTORY_SEPARATOR . $aperture_subdir;
			if ( ! is_link( $aperture_target ) && is_dir( $aperture_target ) ) {
				$aperture_delete_tree( $aperture_target );
				rmdir( $aperture_target );
			}
		}
		foreach ( array( '.htaccess', 'index.php' ) as $aperture_file ) {
			$aperture_target = $aperture_valid_root . DIRECTORY_SEPARATOR . $aperture_file;
			if ( is_file( $aperture_target ) ) {
				unlink( $aperture_target );
			}
		}
	}
}

delete_option( 'aperture_core_schema_version' );
delete_option( 'aperture_core_owner_id' );
delete_option( 'aperture_core_settings' );
delete_option( 'aperture_core_confirm_uninstall_purge' );
delete_option( 'aperture_onboarding_complete' );
