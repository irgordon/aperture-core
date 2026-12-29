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


	private const TABLES = array(
		'clients'    => array(
			'columns' => array(
				'id'           => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
				'email_hash'   => 'CHAR(64) NOT NULL',
				'client_name'  => 'VARCHAR(190) NOT NULL',
				'client_email' => 'VARCHAR(190) NOT NULL',
				'erased_at'    => 'DATETIME NULL DEFAULT NULL',
				'created_at'   => 'DATETIME NOT NULL',
			),
			'indexes' => array(
				'PRIMARY'        => array( true, array( 'id' ) ),
				'idx_email_hash' => array( false, array( 'email_hash' ) ),
			),
		),
		'projects'   => array(
			'columns' => array(
				'id'                  => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
				'client_id'           => 'BIGINT UNSIGNED NOT NULL',
				'title'               => 'VARCHAR(190) NOT NULL',
				'status'              => 'VARCHAR(32) NOT NULL DEFAULT \'draft\'',
				'proofing_revision'   => 'INT UNSIGNED NOT NULL DEFAULT 1',
				'assigned_staff_id'   => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
				'currency'            => 'CHAR(3) NOT NULL DEFAULT \'USD\'',
				'base_price_cents'    => 'BIGINT NOT NULL DEFAULT 0',
				'included_count'      => 'INT UNSIGNED NOT NULL DEFAULT 0',
				'extra_price_cents'   => 'BIGINT NOT NULL DEFAULT 0',
				'payment_required'    => 'TINYINT(1) NOT NULL DEFAULT 1',
				'partial_refund_hold' => 'TINYINT(1) NOT NULL DEFAULT 0',
				'require_otp'         => 'TINYINT(1) NOT NULL DEFAULT 0',
				'expires_at'          => 'DATETIME NULL DEFAULT NULL',
				'created_at'          => 'DATETIME NOT NULL',
				'updated_at'          => 'DATETIME NOT NULL',
			),
			'indexes' => array(
				'PRIMARY'          => array( true, array( 'id' ) ),
				'idx_staff_status' => array( false, array( 'assigned_staff_id', 'status' ) ),
				'idx_client'       => array( false, array( 'client_id' ) ),
			),
		),
		'assets'     => array(
			'columns' => array(
				'id'                  => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
				'project_id'          => 'BIGINT UNSIGNED NOT NULL',
				'asset_kind'          => 'VARCHAR(16) NOT NULL',
				'parent_asset_id'     => 'BIGINT UNSIGNED NOT NULL DEFAULT 0',
				'proofing_revision'   => 'INT UNSIGNED NOT NULL DEFAULT 1',
				'display_label'       => 'VARCHAR(190) NOT NULL',
				'mime_type'           => 'VARCHAR(64) NOT NULL',
				'original_rel_path'   => 'VARCHAR(255) NOT NULL',
				'derivative_rel_path' => 'VARCHAR(255) NOT NULL',
				'byte_size'           => 'BIGINT UNSIGNED NOT NULL',
				'sha256_hex'          => 'CHAR(64) NOT NULL',
				'width'               => 'INT UNSIGNED NOT NULL',
				'height'              => 'INT UNSIGNED NOT NULL',
				'created_at'          => 'DATETIME NOT NULL',
			),
			'indexes' => array(
				'PRIMARY'              => array( true, array( 'id' ) ),
				'idx_project_kind_rev' => array( false, array( 'project_id', 'asset_kind', 'proofing_revision' ) ),
				'idx_parent'           => array( false, array( 'parent_asset_id' ) ),
			),
		),
		'selections' => array(
			'columns' => array(
				'id'                => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
				'project_id'        => 'BIGINT UNSIGNED NOT NULL',
				'proofing_revision' => 'INT UNSIGNED NOT NULL',
				'asset_id'          => 'BIGINT UNSIGNED NOT NULL',
				'is_selected'       => 'TINYINT(1) NOT NULL DEFAULT 0',
				'client_comment'    => 'TEXT NULL',
				'updated_at'        => 'DATETIME NOT NULL',
			),
			'indexes' => array(
				'PRIMARY'             => array( true, array( 'id' ) ),
				'uniq_proj_rev_asset' => array( true, array( 'project_id', 'proofing_revision', 'asset_id' ) ),
			),
		),
		'approvals'  => array(
			'columns' => array(
				'id'                      => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
				'project_id'              => 'BIGINT UNSIGNED NOT NULL',
				'proofing_revision'       => 'INT UNSIGNED NOT NULL',
				'selected_asset_ids_json' => 'LONGTEXT NOT NULL',
				'selected_count'          => 'INT UNSIGNED NOT NULL',
				'total_price_cents'       => 'BIGINT NOT NULL',
				'currency'                => 'CHAR(3) NOT NULL',
				'approved_at'             => 'DATETIME NOT NULL',
			),
			'indexes' => array(
				'PRIMARY'       => array( true, array( 'id' ) ),
				'uniq_proj_rev' => array( true, array( 'project_id', 'proofing_revision' ) ),
			),
		),
		'payments'   => array(
			'columns' => array(
				'id'           => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
				'project_id'   => 'BIGINT UNSIGNED NOT NULL',
				'entry_type'   => 'VARCHAR(24) NOT NULL',
				'amount_cents' => 'BIGINT NOT NULL',
				'currency'     => 'CHAR(3) NOT NULL',
				'payment_date' => 'DATE NOT NULL',
				'reason'       => 'VARCHAR(255) NOT NULL',
				'recorded_by'  => 'BIGINT UNSIGNED NOT NULL',
				'created_at'   => 'DATETIME NOT NULL',
			),
			'indexes' => array(
				'PRIMARY'     => array( true, array( 'id' ) ),
				'idx_project' => array( false, array( 'project_id' ) ),
			),
		),
		'tokens'     => array(
			'columns' => array(
				'id'            => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
				'project_id'    => 'BIGINT UNSIGNED NOT NULL',
				'client_id'     => 'BIGINT UNSIGNED NOT NULL',
				'purpose'       => 'VARCHAR(24) NOT NULL',
				'token_hash'    => 'CHAR(64) NOT NULL',
				'csrf_hash'     => 'CHAR(64) NULL DEFAULT NULL',
				'otp_verified'  => 'TINYINT(1) NOT NULL DEFAULT 1',
				'attempt_count' => 'INT UNSIGNED NOT NULL DEFAULT 0',
				'expires_at'    => 'DATETIME NOT NULL',
				'consumed_at'   => 'DATETIME NULL DEFAULT NULL',
				'revoked_at'    => 'DATETIME NULL DEFAULT NULL',
				'created_at'    => 'DATETIME NOT NULL',
			),
			'indexes' => array(
				'PRIMARY'             => array( true, array( 'id' ) ),
				'uniq_token_hash'     => array( true, array( 'token_hash' ) ),
				'idx_project_purpose' => array( false, array( 'project_id', 'purpose' ) ),
			),
		),
		'releases'   => array(
			'columns' => array(
				'id'                => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
				'project_id'        => 'BIGINT UNSIGNED NOT NULL',
				'approval_id'       => 'BIGINT UNSIGNED NOT NULL',
				'proofing_revision' => 'INT UNSIGNED NOT NULL',
				'manifest_json'     => 'LONGTEXT NOT NULL',
				'zip_rel_path'      => 'VARCHAR(255) NOT NULL',
				'max_downloads'     => 'INT UNSIGNED NOT NULL DEFAULT 5',
				'download_count'    => 'INT UNSIGNED NOT NULL DEFAULT 0',
				'expires_at'        => 'DATETIME NOT NULL',
				'revoked_at'        => 'DATETIME NULL DEFAULT NULL',
				'released_by'       => 'BIGINT UNSIGNED NOT NULL',
				'created_at'        => 'DATETIME NOT NULL',
			),
			'indexes' => array(
				'PRIMARY'         => array( true, array( 'id' ) ),
				'idx_project_rev' => array( false, array( 'project_id', 'proofing_revision' ) ),
			),
		),
		'audit'      => array(
			'columns' => array(
				'id'             => 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT',
				'occurred_utc'   => 'DATETIME NOT NULL',
				'actor_ref'      => 'VARCHAR(64) NOT NULL',
				'action_key'     => 'VARCHAR(64) NOT NULL',
				'subject_ref'    => 'VARCHAR(64) NOT NULL',
				'outcome'        => 'VARCHAR(16) NOT NULL',
				'reason_code'    => 'VARCHAR(64) NOT NULL',
				'correlation_id' => 'CHAR(16) NOT NULL',
			),
			'indexes' => array(
				'PRIMARY'      => array( true, array( 'id' ) ),
				'idx_subject'  => array( false, array( 'subject_ref' ) ),
				'idx_occurred' => array( false, array( 'occurred_utc' ) ),
			),
		),
	);

	private const VERSION_OPTION = 'aperture_core_schema_version';
	private const PENDING_OPTION = 'aperture_core_install_pending';
	private const LEGACY_TABLES  = array( 'project_members', 'audit_events', 'upload_sessions', 'images', 'variants' );
	private const LEGACY_OPTIONS = array( 'aperture_schema_version', 'aperture_schema_upgrade', 'aperture_owner_id', 'aperture_owner_state', 'aperture_studio' );

	/**
	 * Resolve a site-local table name.
	 *
	 * @param string $short Table suffix.
	 */
	public static function table( string $short ): string {
		/**
		 * Global WordPress database.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		return $wpdb->prefix . 'aperture_' . $short;
	}

	/**
	 * Return a stable, non-sensitive failure.
	 *
	 * @param string $code Error code.
	 */
	private static function error( string $code ): \WP_Error {
		return new \WP_Error( $code, 'Aperture Core schema is unavailable or incompatible. No automatic repair is attempted. Contact the site administrator.' );
	}

	/**
	 * Inspect actual database state, bypassing the options cache.
	 *
	 * @return array<string,string>|\WP_Error
	 */
	private static function options(): array|\WP_Error {
		/**
		 * Global WordPress database.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT option_name, option_value FROM %i WHERE option_name IN (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)',
				$wpdb->options,
				'aperture_schema_version',
				'aperture_schema_upgrade',
				'aperture_owner_id',
				'aperture_owner_state',
				'aperture_studio',
				self::VERSION_OPTION,
				self::PENDING_OPTION,
				'aperture_core_owner_id',
				'aperture_core_settings',
				'aperture_core_confirm_uninstall_purge',
				'aperture_onboarding_complete'
			),
			'ARRAY_A'
		);
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return self::error( 'schema_read_failed' );
		}
		$options = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['option_name'], $row['option_value'] ) || ! is_string( $row['option_name'] ) || ! is_string( $row['option_value'] ) ) {
				return self::error( 'schema_read_failed' );
			}
			$options[ $row['option_name'] ] = $row['option_value'];
		}
		return $options;
	}

	/**
	 * Inspect tables by exact name; false means absent, not an SQL error.
	 *
	 * @param string $short Table suffix.
	 */
	private static function table_exists( string $short ): bool|\WP_Error {
		/**
		 * Global WordPress database.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$name = self::table( $short );
		$rows = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) );
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) || ( array() !== $rows && array( $name ) !== $rows ) ) {
			return self::error( 'schema_read_failed' );
		}
		return array() !== $rows;
	}

	/**
	 * Normalize integer display widths returned by MariaDB and MySQL.
	 *
	 * @param string $type Column type.
	 */
	private static function column_type( string $type ): string {
		return (string) preg_replace( '/^(bigint|int)\(\d+\)/', '$1', strtolower( $type ) );
	}

	/**
	 * Verify every defined column, its type, nullability and default.
	 *
	 * @param string $short Table suffix.
	 */
	private static function verify_table( string $short ): true|\WP_Error {
		/**
		 * Global WordPress database.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$table      = self::table( $short );
		$definition = self::TABLES[ $short ];
		$status     = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS WHERE Name = %s', $table ), 'ARRAY_A' );
		if ( '' !== $wpdb->last_error || ! is_array( $status ) || 'InnoDB' !== ( $status['Engine'] ?? null ) ) {
			return self::error( 'schema_engine' );
		}
		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW FULL COLUMNS FROM %i', $table ), 'ARRAY_A' );
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) || count( $rows ) !== count( $definition['columns'] ) ) {
			return self::error( 'schema_columns' );
		}
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				return self::error( 'schema_columns' );
			}
			$field = $row['Field'] ?? '';
			if ( ! is_string( $field ) || ! isset( $definition['columns'][ $field ] ) || ! is_string( $row['Type'] ?? null ) ) {
				return self::error( 'schema_columns' );
			}
			$decl = $definition['columns'][ $field ];
			if ( ! preg_match( '/^(.+?) (NOT NULL|NULL)(?: DEFAULT (.*?))?(?: (AUTO_INCREMENT))?$/', $decl, $parts, PREG_UNMATCHED_AS_NULL ) ) {
				return self::error( 'schema_definition' );
			}
			$default        = $parts[3] ?? null;
			$default        = null === $default || 'NULL' === $default ? null : trim( $default, "'" );
			$actual_default = $row['Default'] ?? null;
			if ( ( null !== $actual_default && ! is_string( $actual_default ) && ! is_int( $actual_default ) ) || ! is_string( $row['Extra'] ?? null ) ) {
				return self::error( 'schema_columns' );
			}
			if ( self::column_type( $parts[1] ) !== self::column_type( $row['Type'] )
				|| ( 'NULL' === $parts[2] ? 'YES' : 'NO' ) !== ( $row['Null'] ?? null )
				|| strtolower( $parts[4] ?? '' ) !== strtolower( $row['Extra'] )
				|| ( null === $actual_default ? null : (string) $actual_default ) !== $default ) {
				return self::error( 'schema_columns' );
			}
		}

		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), 'ARRAY_A' );
		if ( '' !== $wpdb->last_error || ! is_array( $rows ) ) {
			return self::error( 'schema_indexes' );
		}
		$actual = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				return self::error( 'schema_indexes' );
			}
			$key          = $row['Key_name'] ?? '';
			$column       = $row['Column_name'] ?? '';
			$sequence_raw = $row['Seq_in_index'] ?? null;
			$non_unique   = $row['Non_unique'] ?? null;
			if ( ( ! is_string( $sequence_raw ) && ! is_int( $sequence_raw ) ) || ( ! is_string( $non_unique ) && ! is_int( $non_unique ) ) ) {
				return self::error( 'schema_indexes' );
			}
			$sequence = (int) $sequence_raw;
			if ( ! is_string( $key ) || ! is_string( $column ) || $sequence < 1
				|| ! isset( $definition['indexes'][ $key ] ) || null !== ( $row['Sub_part'] ?? null )
				|| 'BTREE' !== ( $row['Index_type'] ?? null ) || 'A' !== ( $row['Collation'] ?? null )
				|| ( $definition['indexes'][ $key ][0] ? '0' : '1' ) !== (string) $non_unique
				|| 'NO' === ( $row['Visible'] ?? 'YES' ) || 'YES' === ( $row['Ignored'] ?? 'NO' ) ) {
				return self::error( 'schema_indexes' );
			}
			$actual[ $key ][ $sequence ] = $column;
		}
		foreach ( $definition['indexes'] as $key => $expected ) {
			$columns = $actual[ $key ] ?? array();
			ksort( $columns );
			if ( array_keys( $columns ) !== range( 1, count( $expected[1] ) ) || array_values( $columns ) !== $expected[1] ) {
				return self::error( 'schema_indexes' );
			}
		}
		return true;
	}

	/** Read-only compatibility gate used by activation, boot and uninstall.
	 *
	 * @return 'fresh'|'current'|\WP_Error
	 */
	public static function inspect_compatibility(): string|\WP_Error {
		$options = self::options();
		if ( is_wp_error( $options ) ) {
			return $options;
		}
		foreach ( self::LEGACY_OPTIONS as $name ) {
			if ( array_key_exists( $name, $options ) ) {
				return self::error( 'legacy_schema' );
			}
		}
		$active_plugins = get_option( 'active_plugins', array() );
		if ( ! is_array( $active_plugins ) ) {
			return self::error( 'schema_read_failed' );
		}
		foreach ( $active_plugins as $plugin ) {
			if ( is_string( $plugin ) && 'aperture-core.php' === basename( $plugin ) ) {
				return self::error( 'legacy_active' );
			}
		}
		foreach ( self::LEGACY_TABLES as $short ) {
			$exists = self::table_exists( $short );
			if ( is_wp_error( $exists ) ) {
				return $exists;
			}
			if ( $exists ) {
				return self::error( 'legacy_schema' );
			}
		}
		if ( isset( $options[ self::PENDING_OPTION ] ) ) {
			return self::error( 'schema_pending' );
		}
		$current = isset( $options[ self::VERSION_OPTION ] );
		if ( $current && self::SCHEMA_VERSION !== $options[ self::VERSION_OPTION ] ) {
			return self::error( 'schema_unknown' );
		}
		if ( ! $current && array() !== $options ) {
			return self::error( 'schema_unknown' );
		}
		foreach ( array_keys( self::TABLES ) as $short ) {
			$exists = self::table_exists( $short );
			if ( is_wp_error( $exists ) ) {
				return $exists;
			}
			if ( $exists !== $current ) {
				return self::error( 'schema_incomplete' );
			}
			if ( $current ) {
				$verified = self::verify_table( $short );
				if ( is_wp_error( $verified ) ) {
					return $verified;
				}
			}
		}
		return $current ? 'current' : 'fresh';
	}

	/** Runtime only verifies. Never creates or repairs tables. */
	public static function maybe_upgrade(): true|\WP_Error {
		$state = self::inspect_compatibility();
		return 'current' === $state ? true : ( is_wp_error( $state ) ? $state : self::error( 'schema_not_installed' ) );
	}

	/** Create a fresh Studio schema under a site-specific installation lock. */
	public static function install(): true|\WP_Error {
		/**
		 * Global WordPress database.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$lock   = hash( 'sha256', $wpdb->dbname . ':' . self::table( 'install' ) );
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) );
		if ( '1' !== $locked && 1 !== $locked ) {
			return self::error( 'schema_locked' );
		}
		try {
			$state = self::inspect_compatibility();
			if ( 'current' === $state ) {
				return true;
			}
			if ( is_wp_error( $state ) ) {
				return $state;
			}
			if ( ! add_option( self::PENDING_OPTION, self::SCHEMA_VERSION, '', false ) ) {
				return self::error( 'schema_pending' );
			}
			$charset = $wpdb->get_charset_collate();
			foreach ( self::TABLES as $short => $definition ) {
				$parts = array();
				foreach ( $definition['columns'] as $column => $decl ) {
					$parts[] = "`{$column}` {$decl}";
				}
				foreach ( $definition['indexes'] as $name => $index ) {
					$columns = '`' . implode( '`, `', $index[1] ) . '`';
					$label   = 'PRIMARY' === $name ? 'PRIMARY KEY' : ( $index[0] ? 'UNIQUE KEY' : 'KEY' ) . " `{$name}`";
					$parts[] = "{$label} ({$columns})";
				}
				$sql = $wpdb->prepare( 'CREATE TABLE %i (' . implode( ', ', $parts ) . ') ENGINE=InnoDB ' . $charset, self::table( $short ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Fixed manifest DDL and WordPress charset clause cannot be parameterized; table name is bound.
				if ( false === $wpdb->query( $sql ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- DDL built only from the fixed schema manifest and WordPress charset.
					return self::error( 'schema_create_failed' );
				}
			}
			foreach ( array_keys( self::TABLES ) as $short ) {
				$verified = self::verify_table( $short );
				if ( is_wp_error( $verified ) ) {
					return $verified;
				}
			}
			// Pending remains on any failure. No runtime initialization or automatic repair.
			if ( ! self::seed_settings() || ! add_option( self::VERSION_OPTION, self::SCHEMA_VERSION, '', false ) || ! delete_option( self::PENDING_OPTION ) ) {
				return self::error( 'schema_persist_failed' );
			}
			return self::maybe_upgrade();
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/** Seed the original defaults only after schema verification. */
	private static function seed_settings(): bool {
		$default_private_dir = dirname( untrailingslashit( ABSPATH ) ) . DIRECTORY_SEPARATOR . 'aperture-private';
		return add_option(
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
			'',
			false
		);
	}
}
