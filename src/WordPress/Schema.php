<?php
/**
 * Schema version one.
 *
 * @package ApertureCore
 */

namespace ApertureCore\WordPress;

use RuntimeException;

/** Verify and resume table creation. */
final class Schema {
	private const VERSION = 'aperture_schema_version';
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
	);

	/**
	 * Recheck the version inside the writer lock.
	 *
	 * @param Database $db Site session.
	 * @throws RuntimeException Incompatible version.
	 */
	public static function require_current( Database $db ): void {
		if ( '1' !== $db->option( self::VERSION ) ) {
			throw new RuntimeException( 'version' );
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
		if ( '1' === $db->option( self::VERSION ) && ! $active ) {
			self::verify( $db );
			return;
		}
		if ( ! $install ) {
			throw new RuntimeException( 'pending' );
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
		$version = $db->option( self::VERSION );
		if ( '1' === $version ) {
			self::verify( $db );
			Setup::activate();
			return;
		}
		if ( null !== $version && '0' !== $version ) {
			throw new RuntimeException( 'version' );
		}
		$missing = self::inspect( $db );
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
		foreach ( $missing as $suffix ) {
			self::create( $db, $suffix );
			if ( in_array( $suffix, self::inspect( $db ), true ) ) {
				throw new RuntimeException( 'incomplete' );
			}
		}
		self::verify( $db );
		$db->persist( self::VERSION, '0', '1' );
	}

	/**
	 * Require a complete installation.
	 *
	 * @param Database $db Site database.
	 * @throws RuntimeException Incomplete schema.
	 */
	private static function verify( Database $db ): void {
		if ( self::inspect( $db ) ) {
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
			'SELECT TABLE_NAME AS tbl, ENGINE AS engine, TABLE_COLLATION AS collation_name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s,%s,%s,%s)',
			...$names
		);
		$columns  = $db->rows(
			'SELECT TABLE_NAME AS tbl, COLUMN_NAME AS col, COLUMN_TYPE AS kind, IS_NULLABLE AS nullable, COLUMN_DEFAULT AS preset, EXTRA AS extra, COLLATION_NAME AS collation_name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s,%s,%s,%s) ORDER BY ORDINAL_POSITION',
			...$names
		);
		$indexes  = $db->rows(
			'SELECT TABLE_NAME AS tbl, INDEX_NAME AS idx, NON_UNIQUE AS multiple, COLUMN_NAME AS col, SUB_PART AS part, INDEX_TYPE AS kind, COLLATION AS direction FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s,%s,%s,%s) ORDER BY SEQ_IN_INDEX',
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
		foreach ( self::COLUMNS as $suffix => $fields ) {
			if ( $db->rows( 'SELECT id FROM %i LIMIT 1', $db->prefix . $suffix ) ) {
				return false;
			}
		}
		return true;
	}
}
