<?php
/**
 * Studio schema verification and migration.
 *
 * @package ApertureCore
 */

namespace ApertureCore\WordPress;

use RuntimeException;

/** Verify and resume table creation. */
final class Schema {
	private const VERSION = 'aperture_schema_version';
	private const MARKER  = 'aperture_schema_upgrade';
	private const ADDED   = array( 'upload_sessions', 'images', 'variants' );
	private const ID      = 'bigint unsigned';

	private const COLUMNS = array(
		'clients'         => array(
			'name'       => 'varchar(191)',
			'email'      => 'varchar(254)',
			'version'    => self::ID,
			'created_at' => 'datetime',
			'updated_at' => 'datetime',
		),
		'projects'        => array(
			'client_id'  => self::ID,
			'title'      => 'varchar(191)',
			'lifecycle'  => 'varchar(24)',
			'version'    => self::ID,
			'created_at' => 'datetime',
			'updated_at' => 'datetime',
		),
		'project_members' => array(
			'project_id' => self::ID,
			'user_id'    => self::ID,
			'created_at' => 'datetime',
		),
		'audit_events'    => array(
			'project_id'     => '?' . self::ID,
			'actor_user_id'  => self::ID,
			'action'         => 'varchar(48)',
			'subject_id'     => self::ID,
			'reason'         => 'varchar(48)',
			'request_id'     => 'binary(16)',
			'input_digest'   => 'binary(32)',
			'result_version' => '?' . self::ID,
			'created_at'     => 'datetime',
		),
		'upload_sessions' => array(
			'upload_ref'          => 'binary(16)',
			'request_id'          => 'binary(16)',
			'project_id'          => self::ID,
			'client_id'           => self::ID,
			'uploader_id'         => self::ID,
			'membership_id'       => '?' . self::ID,
			'root_id'             => 'binary(32)',
			'storage_key'         => 'binary(32)',
			'display_name'        => 'varchar(191)',
			'total_bytes'         => self::ID,
			'chunk_bytes'         => self::ID,
			'chunk_digests'       => 'blob',
			'next_index'          => self::ID,
			'reserved_bytes'      => self::ID,
			'state'               => 'varchar(24)',
			'expires_at'          => 'datetime',
			'validation_step'     => '?varchar(24)',
			'validation_attempts' => self::ID,
			'sealed_device'       => '?' . self::ID,
			'sealed_inode'        => '?' . self::ID,
			'sealed_bytes'        => '?' . self::ID,
			'sealed_mtime'        => '?datetime',
			'verified_sha256'     => '?binary(32)',
			'failure_code'        => '?varchar(48)',
			'cleaned_at'          => '?datetime',
		),
		'images'          => array(
			'project_id'        => self::ID,
			'source_session_id' => self::ID,
			'public_ref'        => 'binary(16)',
			'display_name'      => 'varchar(191)',
			'sort_order'        => self::ID,
		),
		'variants'        => array(
			'image_id'        => self::ID,
			'kind'            => 'varchar(24)',
			'version'         => self::ID,
			'provider'        => 'varchar(24)',
			'root_id'         => 'binary(32)',
			'storage_key'     => 'binary(32)',
			'sha256'          => 'binary(32)',
			'byte_count'      => self::ID,
			'verified_format' => 'varchar(24)',
			'width'           => self::ID,
			'height'          => self::ID,
			'status'          => 'varchar(24)',
		),
	);

	private const INDEXES = array(
		'clients'         => array( 'KEY email' => 'email(191)' ),
		'projects'        => array(
			'KEY client'    => 'client_id,id',
			'KEY lifecycle' => 'lifecycle,id',
		),
		'project_members' => array(
			'UNIQUE KEY membership' => 'project_id,user_id',
			'KEY staff'             => 'user_id,project_id',
		),
		'audit_events'    => array(
			'UNIQUE KEY receipt' => 'actor_user_id,request_id',
			'KEY timeline'       => 'project_id,created_at,id',
		),
		'upload_sessions' => array(
			'UNIQUE KEY upload_ref'    => 'upload_ref',
			'UNIQUE KEY storage_key'   => 'storage_key',
			'UNIQUE KEY start_request' => 'uploader_id,request_id',
			'KEY project_uploader'     => 'project_id,uploader_id',
			'KEY expiry'               => 'state,expires_at',
		),
		'images'          => array(
			'UNIQUE KEY source_session' => 'source_session_id',
			'UNIQUE KEY public_ref'     => 'public_ref',
			'KEY project_order'         => 'project_id,sort_order,id',
		),
		'variants'        => array(
			'UNIQUE KEY image_version' => 'image_id,kind,version',
			'UNIQUE KEY stored_object' => 'provider,root_id,storage_key',
		),
	);

	/**
	 * Read both migration options in one statement.
	 *
	 * @param Database $db Site session.
	 * @return array{?string,?string}
	 * @throws RuntimeException Unexpected option name.
	 */
	private static function state( Database $db ): array {
		$rows  = $db->rows(
			'SELECT option_name,option_value FROM %i WHERE option_name IN (%s,%s)',
			$db->options,
			self::VERSION,
			self::MARKER
		);
		$state = array();
		foreach ( $rows as $row ) {
			if ( ! in_array( $row['option_name'], array( self::VERSION, self::MARKER ), true ) ) {
				throw new RuntimeException( 'version' );
			}
			$state[ $row['option_name'] ] = $row['option_value'];
		}
		return array( $state[ self::VERSION ] ?? null, $state[ self::MARKER ] ?? null );
	}

	/**
	 * Recheck readiness inside the writer lock.
	 *
	 * @param Database $db Site session.
	 * @throws RuntimeException Incompatible or interrupted schema.
	 */
	public static function require_current( Database $db ): void {
		list( $version, $marker ) = self::state( $db );
		if ( null !== $marker || ! in_array( $version, array( '1', '2' ), true ) ) {
			throw new RuntimeException( 'pending' );
		}
	}

	/**
	 * Check readiness before opening studio data.
	 *
	 * @param Database $db      Site database.
	 * @param bool     $install Permit migration.
	 * @param bool     $active  Explicit activation.
	 * @throws RuntimeException Schema unavailable.
	 */
	public static function ensure( Database $db, bool $install = false, bool $active = false ): void {
		self::resolve_encoding( $db );
		if ( ! $install ) {
			$state = self::state( $db );
			if ( null !== $state[1] || ! in_array( $state[0], array( '1', '2' ), true ) ) {
				throw new RuntimeException( 'pending' );
			}
			self::verify( $db, '1' === $state[0] );
			if ( self::state( $db ) !== $state ) {
				throw new RuntimeException( 'pending' );
			}
			return;
		}
		$db->acquire();
		try {
			self::migrate( $db, $active );
		} finally {
			$db->release();
		}
	}

	/**
	 * Resolve omitted settings for creation and inspection.
	 *
	 * @param Database $db Site session.
	 * @throws RuntimeException Unknown database encoding.
	 */
	private static function resolve_encoding( Database $db ): void {
		if ( '' !== $db->charset && '' !== $db->collate ) {
			return;
		}

		if ( '' !== $db->charset ) {
			$defaults = $db->rows(
				'SELECT CHARACTER_SET_NAME AS charset_name, DEFAULT_COLLATE_NAME AS collation_name FROM information_schema.CHARACTER_SETS WHERE CHARACTER_SET_NAME = %s',
				$db->charset
			);
		} elseif ( '' !== $db->collate ) {
			$defaults = $db->rows(
				'SELECT CHARACTER_SET_NAME AS charset_name, COLLATION_NAME AS collation_name FROM information_schema.COLLATIONS WHERE COLLATION_NAME = %s',
				$db->collate
			);
		} else {
			$defaults = $db->rows(
				'SELECT DEFAULT_CHARACTER_SET_NAME AS charset_name, DEFAULT_COLLATION_NAME AS collation_name FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE()'
			);
		}

		if ( 1 !== count( $defaults ) || empty( $defaults[0]['charset_name'] ) || empty( $defaults[0]['collation_name'] ) ) {
			throw new RuntimeException( 'charset' );
		}
		$db->charset = $defaults[0]['charset_name'];
		$db->collate = $defaults[0]['collation_name'];
	}

	/**
	 * Resume a locked installation.
	 *
	 * @param Database $db     Site database.
	 * @param bool     $active Explicit activation.
	 * @throws RuntimeException Unsafe migration.
	 */
	private static function migrate( Database $db, bool $active ): void {
		$db->require_lock();
		list( $version, $marker ) = self::state( $db );
		if ( null === $marker && ( null === $version || '0' === $version ) ) {
			self::install_first( $db, $active, $version );
			list( $version, $marker ) = self::state( $db );
		} elseif ( in_array( $version, array( '1', '2' ), true ) && ( null === $marker || '1-to-2' === $marker ) ) {
			Setup::activate();
		} else {
			throw new RuntimeException( 'version' );
		}

		if ( '1' === $version ) {
			if ( null === $marker ) {
				self::verify( $db, true );
				self::confirm( $db, '1', null );
				$db->persist( self::MARKER, null, '1-to-2' );
			}
			self::confirm( $db, '1', '1-to-2' );
			$missing = self::inspect( $db );
			if ( array_diff( $missing, self::ADDED ) ) {
				throw new RuntimeException( 'incomplete' );
			}
			foreach ( $missing as $suffix ) {
				self::confirm( $db, '1', '1-to-2' );
				self::create( $db, $suffix );
			}
			self::verify( $db );
			self::confirm( $db, '1', '1-to-2' );
			$db->persist( self::VERSION, '1', '2' );
			$marker = '1-to-2';
		}
		self::confirm( $db, '2', $marker );
		self::verify( $db );
		self::confirm( $db, '2', $marker );
		if ( '1-to-2' === $marker ) {
			$db->change( 'DELETE FROM %i WHERE option_name=%s AND BINARY option_value=%s', $db->options, self::MARKER, '1-to-2' );
			wp_cache_delete( self::MARKER, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			self::confirm( $db, '2', null );
		}
	}

	/**
	 * Confirm persisted progress on the original lock.
	 *
	 * @param Database    $db Site session.
	 * @param string      $version Required version.
	 * @param string|null $marker Required marker.
	 * @throws RuntimeException State changed.
	 */
	private static function confirm( Database $db, string $version, ?string $marker ): void {
		if ( array( $version, $marker ) !== self::state( $db ) ) {
			throw new RuntimeException( 'pending' );
		}
		$db->require_lock();
	}

	/**
	 * Complete the original four tables first.
	 *
	 * @param Database    $db Site session.
	 * @param bool        $active Explicit activation.
	 * @param string|null $version Initial version.
	 * @throws RuntimeException Unsafe initialization.
	 */
	private static function install_first( Database $db, bool $active, ?string $version ): void {
		$missing = self::inspect( $db );
		if ( array_diff( self::ADDED, $missing ) ) {
			throw new RuntimeException( 'conflict' );
		}
		if ( null === $version ) {
			if ( count( $missing ) !== count( self::COLUMNS ) ) {
				throw new RuntimeException( 'conflict' );
			}
			Setup::initialize( $db, $active );
			$db->persist( self::VERSION, null, '0' );
		}
		if ( null === $db->option( Setup::STATE ) ) {
			throw new RuntimeException( 'owner' );
		}
		Setup::activate();
		foreach ( array_diff( $missing, self::ADDED ) as $suffix ) {
			self::confirm( $db, '0', null );
			self::create( $db, $suffix );
		}
		self::verify( $db, true );
		self::confirm( $db, '0', null );
		$db->persist( self::VERSION, '0', '1' );
	}

	/**
	 * Require exactly four or seven verified tables.
	 *
	 * @param Database $db Site session.
	 * @param bool     $first Require schema one.
	 * @throws RuntimeException Incomplete schema.
	 */
	private static function verify( Database $db, bool $first = false ): void {
		if ( self::inspect( $db ) !== ( $first ? self::ADDED : array() ) ) {
			throw new RuntimeException( 'incomplete' );
		}
	}

	/**
	 * Check all existing definitions.
	 *
	 * @param Database $db Site database.
	 * @return list<key-of<self::COLUMNS>>
	 * @throws RuntimeException Definition mismatch.
	 */
	private static function inspect( Database $db ): array {
		$names = array();
		foreach ( self::COLUMNS as $suffix => $fields ) {
			$names[] = $db->prefix . $suffix;
		}
		$tables   = $db->rows(
			'SELECT TABLE_NAME AS tbl, ENGINE AS engine, TABLE_COLLATION AS collation_name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s,%s,%s,%s,%s,%s,%s)',
			...$names
		);
		$columns  = $db->rows(
			'SELECT TABLE_NAME AS tbl, COLUMN_NAME AS col, COLUMN_TYPE AS kind, IS_NULLABLE AS nullable, COLUMN_DEFAULT AS preset, EXTRA AS extra, COLLATION_NAME AS collation_name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s,%s,%s,%s,%s,%s,%s) ORDER BY ORDINAL_POSITION',
			...$names
		);
		$indexes  = $db->rows(
			'SELECT TABLE_NAME AS tbl, INDEX_NAME AS idx, NON_UNIQUE AS multiple, COLUMN_NAME AS col, SUB_PART AS part, INDEX_TYPE AS kind, COLLATION AS direction FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s,%s,%s,%s,%s,%s,%s) ORDER BY SEQ_IN_INDEX',
			...$names
		);
		$existing = array();
		foreach ( $tables as $table ) {
			if ( $db->collate !== $table['collation_name'] ) {
				throw new RuntimeException( 'collation' );
			}
			if ( 'InnoDB' !== $table['engine'] ) {
				throw new RuntimeException( 'storage' );
			}
			$existing[ $table['tbl'] ] = true;
		}
		$fields = array();
		foreach ( $columns as $column ) {
			$nullable = 'YES' === $column['nullable'];
			$extra    = 'id' === $column['col'] ? 'auto_increment' : '';
			if ( $extra !== $column['extra'] || ( '' !== $column['preset'] && ! ( $nullable && 'NULL' === $column['preset'] ) )
				|| ( '' !== $column['collation_name'] && $db->collate !== $column['collation_name'] ) ) {
				throw new RuntimeException( 'column' );
			}
			$kind                                       = preg_replace( '/^bigint\(\d+\)/', 'bigint', strtolower( $column['kind'] ) );
			$fields[ $column['tbl'] ][ $column['col'] ] = ( $nullable ? '?' : '' ) . $kind;
		}
		$keys = array();
		foreach ( $indexes as $index ) {
			if ( 'BTREE' !== $index['kind'] || 'A' !== $index['direction'] ) {
				throw new RuntimeException( 'index' );
			}
			$label                          = '0' === $index['multiple'] ? 'UNIQUE KEY ' : 'KEY ';
			$name                           = $label . $index['idx'];
			$item                           = $index['col'] . ( '' === $index['part'] ? '' : '(' . $index['part'] . ')' );
			$prior                          = $keys[ $index['tbl'] ][ $name ] ?? '';
			$keys[ $index['tbl'] ][ $name ] = '' === $prior ? $item : $prior . ',' . $item;
		}
		$missing = array();
		foreach ( self::COLUMNS as $suffix => $expected ) {
			$table = $db->prefix . $suffix;
			if ( ! isset( $existing[ $table ] ) ) {
				$missing[] = $suffix;
				continue;
			}
			$wanted = array( 'UNIQUE KEY PRIMARY' => 'id' ) + self::INDEXES[ $suffix ];
			$actual = $keys[ $table ] ?? array();
			ksort( $actual );
			ksort( $wanted );
			if ( ( $fields[ $table ] ?? array() ) !== array( 'id' => self::ID ) + $expected || $actual !== $wanted ) {
				throw new RuntimeException( 'conflict' );
			}
		}
		return $missing;
	}

	/**
	 * Create a missing table.
	 *
	 * @param Database $db     Site database.
	 * @param string   $suffix Table suffix.
	 * @phpstan-param key-of<self::COLUMNS> $suffix
	 */
	private static function create( Database $db, string $suffix ): void {
		$parts = array( 'id bigint unsigned NOT NULL AUTO_INCREMENT', 'PRIMARY KEY (id)' );
		foreach ( self::COLUMNS[ $suffix ] as $name => $type ) {
			$parts[] = $name . ' ' . ltrim( $type, '?' ) . ( str_starts_with( $type, '?' ) ? ' DEFAULT NULL' : ' NOT NULL' );
		}
		foreach ( self::INDEXES[ $suffix ] as $index => $columns ) {
			$parts[] = $index . ' (' . $columns . ')';
		}
		$db->run(
			'CREATE TABLE %i (' . implode( ', ', $parts ) . ') ENGINE=InnoDB DEFAULT CHARACTER SET %i COLLATE %i',
			$db->prefix . $suffix,
			$db->charset,
			$db->collate
		);
	}

	/**
	 * Check first-claim eligibility.
	 *
	 * @param Database $db Site database.
	 */
	public static function empty_studio( Database $db ): bool {
		list( $version ) = self::state( $db );
		foreach ( self::COLUMNS as $suffix => $fields ) {
			if ( '1' === $version && in_array( $suffix, self::ADDED, true ) ) {
				continue;
			}
			if ( $db->rows( 'SELECT id FROM %i LIMIT 1', $db->prefix . $suffix ) ) {
				return false;
			}
		}
		return true;
	}
}
