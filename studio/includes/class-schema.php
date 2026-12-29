<?php
/**
 * Table schema installer for Aperture Core.
 *
 * @package ApertureCore
 */

declare(strict_types=1);

namespace ApertureCore;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and upgrades the nine plugin tables.
 */
final class Schema {

	public const SCHEMA_VERSION = '1.0.0';

	/**
	 * Full table name for a short table key.
	 *
	 * @param string $short Short table key (e.g. 'projects').
	 * @return string Prefixed table name.
	 */
	public static function table( string $short ): string {
		global $wpdb;
		return $wpdb->prefix . 'aperture_' . $short;
	}

	/**
	 * Run the installer when the stored schema version differs (safe on load).
	 */
	public static function maybe_upgrade(): void {
		$installed = (string) get_option( 'aperture_core_schema_version', '' );
		if ( self::SCHEMA_VERSION !== $installed ) {
			self::install();
		}
	}

	/**
	 * Create all plugin tables if missing and seed default settings.
	 */
	public static function install(): void {
		global $wpdb;

		$charset = $wpdb->get_charset_collate();

		$queries = array(
			'CREATE TABLE IF NOT EXISTS `' . self::table( 'clients' ) . "` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `email_hash` CHAR(64) NOT NULL,
                `client_name` VARCHAR(190) NOT NULL,
                `client_email` VARCHAR(190) NOT NULL,
                `erased_at` DATETIME NULL DEFAULT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_email_hash` (`email_hash`)
            ) {$charset};",

			'CREATE TABLE IF NOT EXISTS `' . self::table( 'projects' ) . "` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `client_id` BIGINT UNSIGNED NOT NULL,
                `title` VARCHAR(190) NOT NULL,
                `status` VARCHAR(32) NOT NULL DEFAULT 'draft',
                `proofing_revision` INT UNSIGNED NOT NULL DEFAULT 1,
                `assigned_staff_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `currency` CHAR(3) NOT NULL DEFAULT 'USD',
                `base_price_cents` BIGINT NOT NULL DEFAULT 0,
                `included_count` INT UNSIGNED NOT NULL DEFAULT 0,
                `extra_price_cents` BIGINT NOT NULL DEFAULT 0,
                `payment_required` TINYINT(1) NOT NULL DEFAULT 1,
                `partial_refund_hold` TINYINT(1) NOT NULL DEFAULT 0,
                `require_otp` TINYINT(1) NOT NULL DEFAULT 0,
                `expires_at` DATETIME NULL DEFAULT NULL,
                `created_at` DATETIME NOT NULL,
                `updated_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_staff_status` (`assigned_staff_id`, `status`),
                KEY `idx_client` (`client_id`)
            ) {$charset};",

			'CREATE TABLE IF NOT EXISTS `' . self::table( 'assets' ) . "` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `project_id` BIGINT UNSIGNED NOT NULL,
                `asset_kind` VARCHAR(16) NOT NULL,
                `parent_asset_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
                `proofing_revision` INT UNSIGNED NOT NULL DEFAULT 1,
                `display_label` VARCHAR(190) NOT NULL,
                `mime_type` VARCHAR(64) NOT NULL,
                `original_rel_path` VARCHAR(255) NOT NULL,
                `derivative_rel_path` VARCHAR(255) NOT NULL,
                `byte_size` BIGINT UNSIGNED NOT NULL,
                `sha256_hex` CHAR(64) NOT NULL,
                `width` INT UNSIGNED NOT NULL,
                `height` INT UNSIGNED NOT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_project_kind_rev` (`project_id`, `asset_kind`, `proofing_revision`),
                KEY `idx_parent` (`parent_asset_id`)
            ) {$charset};",

			'CREATE TABLE IF NOT EXISTS `' . self::table( 'selections' ) . "` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `project_id` BIGINT UNSIGNED NOT NULL,
                `proofing_revision` INT UNSIGNED NOT NULL,
                `asset_id` BIGINT UNSIGNED NOT NULL,
                `is_selected` TINYINT(1) NOT NULL DEFAULT 0,
                `client_comment` TEXT NULL,
                `updated_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_proj_rev_asset` (`project_id`, `proofing_revision`, `asset_id`)
            ) {$charset};",

			'CREATE TABLE IF NOT EXISTS `' . self::table( 'approvals' ) . "` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `project_id` BIGINT UNSIGNED NOT NULL,
                `proofing_revision` INT UNSIGNED NOT NULL,
                `selected_asset_ids_json` LONGTEXT NOT NULL,
                `selected_count` INT UNSIGNED NOT NULL,
                `total_price_cents` BIGINT NOT NULL,
                `currency` CHAR(3) NOT NULL,
                `approved_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_proj_rev` (`project_id`, `proofing_revision`)
            ) {$charset};",

			'CREATE TABLE IF NOT EXISTS `' . self::table( 'payments' ) . "` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `project_id` BIGINT UNSIGNED NOT NULL,
                `entry_type` VARCHAR(24) NOT NULL,
                `amount_cents` BIGINT NOT NULL,
                `currency` CHAR(3) NOT NULL,
                `payment_date` DATE NOT NULL,
                `reason` VARCHAR(255) NOT NULL,
                `recorded_by` BIGINT UNSIGNED NOT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_project` (`project_id`)
            ) {$charset};",

			'CREATE TABLE IF NOT EXISTS `' . self::table( 'tokens' ) . "` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `project_id` BIGINT UNSIGNED NOT NULL,
                `client_id` BIGINT UNSIGNED NOT NULL,
                `purpose` VARCHAR(24) NOT NULL,
                `token_hash` CHAR(64) NOT NULL,
                `csrf_hash` CHAR(64) NULL DEFAULT NULL,
                `otp_verified` TINYINT(1) NOT NULL DEFAULT 1,
                `attempt_count` INT UNSIGNED NOT NULL DEFAULT 0,
                `expires_at` DATETIME NOT NULL,
                `consumed_at` DATETIME NULL DEFAULT NULL,
                `revoked_at` DATETIME NULL DEFAULT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_token_hash` (`token_hash`),
                KEY `idx_project_purpose` (`project_id`, `purpose`)
            ) {$charset};",

			'CREATE TABLE IF NOT EXISTS `' . self::table( 'releases' ) . "` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `project_id` BIGINT UNSIGNED NOT NULL,
                `approval_id` BIGINT UNSIGNED NOT NULL,
                `proofing_revision` INT UNSIGNED NOT NULL,
                `manifest_json` LONGTEXT NOT NULL,
                `zip_rel_path` VARCHAR(255) NOT NULL,
                `max_downloads` INT UNSIGNED NOT NULL DEFAULT 5,
                `download_count` INT UNSIGNED NOT NULL DEFAULT 0,
                `expires_at` DATETIME NOT NULL,
                `revoked_at` DATETIME NULL DEFAULT NULL,
                `released_by` BIGINT UNSIGNED NOT NULL,
                `created_at` DATETIME NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_project_rev` (`project_id`, `proofing_revision`)
            ) {$charset};",

			'CREATE TABLE IF NOT EXISTS `' . self::table( 'audit' ) . "` (
                `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                `occurred_utc` DATETIME NOT NULL,
                `actor_ref` VARCHAR(64) NOT NULL,
                `action_key` VARCHAR(64) NOT NULL,
                `subject_ref` VARCHAR(64) NOT NULL,
                `outcome` VARCHAR(16) NOT NULL,
                `reason_code` VARCHAR(64) NOT NULL,
                `correlation_id` CHAR(16) NOT NULL,
                PRIMARY KEY (`id`),
                KEY `idx_subject` (`subject_ref`),
                KEY `idx_occurred` (`occurred_utc`)
            ) {$charset};",
		);

		foreach ( $queries as $sql ) {
			$wpdb->query( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- DDL statement: table identifiers are internally generated (fixed suffix list + $wpdb prefix) and the charset clause comes from $wpdb->get_charset_collate(); DDL cannot be expressed with prepare() placeholders.
		}

		update_option( 'aperture_core_schema_version', self::SCHEMA_VERSION, true );

		if ( false === get_option( 'aperture_core_settings' ) ) {
			$default_private_dir = dirname( untrailingslashit( ABSPATH ) ) . DIRECTORY_SEPARATOR . 'aperture-private';
			update_option(
				'aperture_core_settings',
				array(
					'studio_name'      => (string) get_bloginfo( 'name' ),
					'support_email'    => (string) get_bloginfo( 'admin_email' ),
					'watermark_text'   => ( (string) get_bloginfo( 'name' ) ) . ' · PROOF',
					'storage_root'     => $default_private_dir,
					'max_upload_mb'    => 10,
					'invite_days'      => 14,
					'release_days'     => 14,
					'max_downloads'    => 5,
					'retention_days'   => 90,
					'contact_revision' => 1,
				),
				false
			);
		}
	}
}
