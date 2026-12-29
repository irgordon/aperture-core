<?php
/**
 * Studio database session.
 *
 * @package ApertureCore
 */

namespace ApertureCore\WordPress;

use RuntimeException;
use wpdb;

/** Keep locked operations on the original WordPress session. */
final class Database extends wpdb {
	/**
	 * Site lock name.
	 *
	 * @var string
	 */
	private string $lock_name;

	/**
	 * Bind the active connection.
	 *
	 * @throws RuntimeException Unavailable session.
	 */
	public function __construct() {
		global $wpdb;
		if ( ! $wpdb instanceof wpdb || ! $wpdb->ready || ! $wpdb->dbh ) {
			throw new RuntimeException( 'connection' );
		}
		$this->dbh       = $wpdb->dbh;
		$this->ready     = true;
		$this->prefix    = $wpdb->prefix . 'aperture_';
		$this->options   = $wpdb->options;
		$this->charset   = $wpdb->charset;
		$this->collate   = $wpdb->collate;
		$this->lock_name = hash( 'sha256', $wpdb->dbname . ':' . $this->prefix );
		$this->suppress_errors();
	}

	/**
	 * Prevent query replay after session loss.
	 *
	 * @param bool $allow_bail WordPress failure mode.
	 */
	public function check_connection( $allow_bail = true ): bool {
		return false;
	}

	/**
	 * Execute a prepared statement.
	 *
	 * @param literal-string $sql    Statement.
	 * @param int|string     ...$args Parameters.
	 * @throws RuntimeException Failed statement.
	 */
	public function run( string $sql, int|string ...$args ): int {
		global $wpdb;
		if ( ! $wpdb instanceof wpdb || $this->dbh !== $wpdb->dbh ) {
			throw new RuntimeException( 'connection' );
		}
		$query = $args ? $this->prepare( $sql, ...$args ) : $sql;
		if ( ! $query ) {
			throw new RuntimeException( 'prepare' );
		}
		$result = $this->query( $query );
		if ( false === $result ) {
			throw new RuntimeException( 'database' );
		}
		return (int) $result;
	}

	/**
	 * Require one affected row.
	 *
	 * @param literal-string $sql Statement.
	 * @param int|string     ...$args Parameters.
	 * @throws RuntimeException Unexpected row count.
	 */
	public function change( string $sql, int|string ...$args ): void {
		if ( 1 !== $this->run( $sql, ...$args ) ) {
			throw new RuntimeException( 'missing' );
		}
	}

	/**
	 * Read buffered rows.
	 *
	 * @param literal-string $sql    Statement.
	 * @param int|string     ...$args Parameters.
	 * @return list<array<string,string>>
	 */
	public function rows( string $sql, int|string ...$args ): array {
		$this->run( $sql, ...$args );
		$rows = array();
		foreach ( $this->last_result ?? array() as $record ) {
			$row = array();
			foreach ( get_object_vars( $record ) as $key => $value ) {
				if ( ! is_string( $key ) ) {
					continue;
				}
				$row[ $key ] = is_scalar( $value ) ? (string) $value : '';
			}
			$rows[] = $row;
		}
		return $rows;
	}

	/**
	 * Acquire the site writer lock.
	 *
	 * @throws RuntimeException Unavailable lock.
	 */
	public function acquire(): void {
		$lock = $this->rows( 'SELECT GET_LOCK(%s, 0) AS acquired', $this->lock_name );
		if ( '1' !== ( $lock[0]['acquired'] ?? '' ) ) {
			throw new RuntimeException( 'busy' );
		}
	}

	/**
	 * Verify ownership on the current connection.
	 *
	 * @throws RuntimeException Lost writer lock.
	 */
	public function require_lock(): void {
		$rows = $this->rows( 'SELECT IS_USED_LOCK(%s) = CONNECTION_ID() AS owned', $this->lock_name );
		if ( '1' !== ( $rows[0]['owned'] ?? '' ) ) {
			throw new RuntimeException( 'busy' );
		}
	}

	/** Release the writer lock. */
	public function release(): void {
		$this->run( 'SELECT RELEASE_LOCK(%s)', $this->lock_name );
	}

	/**
	 * Read a persisted option.
	 *
	 * @param string $name Option name.
	 */
	public function option( string $name ): ?string {
		$rows = $this->rows( 'SELECT option_value FROM %i WHERE option_name = %s', $this->options, $name );
		return $rows[0]['option_value'] ?? null;
	}

	/**
	 * Persist a checked state transition.
	 *
	 * @param string      $name Option name.
	 * @param string|null $old  Expected value.
	 * @param string      $next New value.
	 * @throws RuntimeException State conflict.
	 */
	public function persist( string $name, ?string $old, string $next ): void {
		$changed = null === $old
			? $this->run( "INSERT INTO %i (option_name,option_value,autoload) VALUES (%s,%s,'no')", $this->options, $name, $next )
			: $this->run( "UPDATE %i SET option_value = %s, autoload = 'no' WHERE option_name = %s AND BINARY option_value = %s", $this->options, $next, $name, $old );
		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		if ( 1 !== $changed || $this->option( $name ) !== $next ) {
			throw new RuntimeException( 'option' );
		}
	}
}
