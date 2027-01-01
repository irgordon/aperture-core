<?php
/**
 * Project database installation.
 *
 * @package Aperture
 */

declare(strict_types=1);

namespace Aperture;

defined( 'ABSPATH' ) || exit;

/**
 * Installs the per-site client, session and proof tables.
 */
final class Database {

	private const VERSION = 2;

	/**
	 * Determine whether the installed schema supports project writes.
	 */
	public static function is_current(): bool {
		return self::VERSION === self::installed_version();
	}

	/**
	 * WordPress can return the stored integer as a numeric string.
	 */
	private static function installed_version(): int {
		$version = get_option( 'aperture_db_version', 0 );
		return is_numeric( $version ) ? (int) $version : 0;
	}

	/**
	 * Apply the schema and verify the resulting tables before recording the version.
	 */
	public static function install(): bool {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb || self::installed_version() > self::VERSION ) {
			return false;
		}

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$schema = self::schema( $wpdb );
		dbDelta( $schema );

		// dbDelta reports intended changes, including statements that failed.
		if ( dbDelta( $schema, false ) ) {
			return false;
		}

		$tables = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM information_schema.TABLES
				WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s, %s) AND ENGINE = 'InnoDB'",
				$wpdb->prefix . 'aperture_clients',
				$wpdb->prefix . 'aperture_sessions',
				$wpdb->prefix . 'aperture_assets'
			)
		);
		if ( count( $schema ) !== (int) $tables ) {
			return false;
		}

		update_option( 'aperture_db_version', self::VERSION, false );
		return self::is_current();
	}

	/**
	 * Build one dbDelta statement per table.
	 *
	 * @param \wpdb $wpdb WordPress database connection.
	 * @return string[]
	 */
	private static function schema( \wpdb $wpdb ): array {
		$suffix = ' ' . $wpdb->get_charset_collate() . ';';
		return array(
			$wpdb->prepare(
				'CREATE TABLE %i (
				    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				    first_name varchar(100) NOT NULL,
				    last_name varchar(100) NOT NULL,
				    email varchar(254) NOT NULL,
				    phone varchar(32) DEFAULT NULL,
				    created_at datetime NOT NULL,
				    updated_at datetime NOT NULL,
				    PRIMARY KEY  (id),
				    KEY email (email(191)),
				    KEY last_name (last_name)
				) ENGINE=InnoDB',
				$wpdb->prefix . 'aperture_clients'
			) . $suffix,
			$wpdb->prepare(
				"CREATE TABLE %i (
				    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				    client_id bigint(20) unsigned NOT NULL,
				    reference varchar(32) NOT NULL,
				    slug varchar(64) NOT NULL,
				    title varchar(200) NOT NULL,
				    session_type varchar(100) DEFAULT NULL,
				    scheduled_at datetime DEFAULT NULL,
				    location varchar(255) DEFAULT NULL,
				    inquiry_source varchar(100) DEFAULT NULL,
				    inquiry_reference varchar(191) DEFAULT NULL,
				    stage varchar(32) NOT NULL DEFAULT 'inquiry',
				    outcome varchar(32) DEFAULT NULL,
				    agreement_signed_at datetime DEFAULT NULL,
				    agreement_waived_at datetime DEFAULT NULL,
				    deposit_confirmed_at datetime DEFAULT NULL,
				    deposit_waived_at datetime DEFAULT NULL,
				    notes text,
				    cover_file varchar(255) DEFAULT NULL,
				    cover_x tinyint(3) unsigned NOT NULL DEFAULT 50,
				    cover_y tinyint(3) unsigned NOT NULL DEFAULT 50,
				    access_hash char(64) DEFAULT NULL,
				    access_expires_at datetime DEFAULT NULL,
				    access_revoked_at datetime DEFAULT NULL,
				    created_at datetime NOT NULL,
				    updated_at datetime NOT NULL,
				    PRIMARY KEY  (id),
				    UNIQUE KEY reference (reference),
				    UNIQUE KEY slug (slug),
				    KEY client_id (client_id),
				    KEY stage (stage),
				    KEY scheduled_at (scheduled_at)
				) ENGINE=InnoDB",
				$wpdb->prefix . 'aperture_sessions'
			) . $suffix,
			$wpdb->prepare(
				"CREATE TABLE %i (
				    id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				    session_id bigint(20) unsigned NOT NULL,
				    file_name char(36) NOT NULL,
				    original_stem varchar(180) NOT NULL,
				    chapter varchar(100) NOT NULL DEFAULT '',
				    sort_order int(10) unsigned NOT NULL DEFAULT 0,
				    width int(10) unsigned NOT NULL,
				    height int(10) unsigned NOT NULL,
				    created_at datetime NOT NULL,
				    updated_at datetime NOT NULL,
				    PRIMARY KEY  (id),
				    UNIQUE KEY session_file (session_id,file_name),
				    KEY session_stem (session_id,original_stem),
				    KEY session_order (session_id,sort_order,id)
				) ENGINE=InnoDB",
				$wpdb->prefix . 'aperture_assets'
			) . $suffix,
		);
	}
}
