<?php
/**
 * Schedule private validation separately from reclamation.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Upload;

use ApertureCore\WordPress\Database;
use ApertureCore\WordPress\Schema;
use Throwable;

/** Run one validation step per site at a time on opted-in test sites. */
final class Cron {
	private const RECOVER  = 'aperture_recover_uploads';
	private const VALIDATE = 'aperture_validate_uploads';
	private const CLEANUP  = 'aperture_cleanup_uploads';

	/** Connect both jobs on ordinary loads, including wp-cron.php. */
	public static function register(): void {
		add_action( self::RECOVER, array( self::class, 'validate' ) );
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::VALIDATE, array( self::class, 'validate' ) );
		add_action( self::CLEANUP, array( self::class, 'cleanup' ), 10, 2 );
	}

	/** Coalesce seals and subsequent steps into one pending wake-up. */
	public static function wake(): void {
		if ( ! wp_next_scheduled( self::VALIDATE ) ) {
			wp_schedule_single_event( time(), self::VALIDATE );
		}
	}

	/** Repair missing schedules after activation or upgrade. */
	public static function schedule(): void {
		if ( wp_next_scheduled( self::RECOVER ) && wp_next_scheduled( self::CLEANUP ) ) {
			return;
		}
		try {
			$db = new Database();
			$db->acquire();
			try {
				Schema::require_current( $db );
				if ( '2' !== $db->option( 'aperture_schema_version' ) ) {
					return;
				}
				foreach ( array(
					self::RECOVER => 'hourly',
					self::CLEANUP => 'daily',
				) as $hook => $interval ) {
					if ( ! wp_next_scheduled( $hook ) ) {
						wp_schedule_event( time() + 60, $interval, $hook );
					}
				}
			} finally {
				$db->release();
			}
		} catch ( Throwable ) {
			// A busy writer or incomplete upgrade defers scheduling to the next load.
			return;
		}
	}

	/** Leave private files and receipts intact on deactivation. */
	public static function clear(): void {
		wp_unschedule_hook( self::VALIDATE );
		wp_unschedule_hook( self::RECOVER );
		wp_unschedule_hook( self::CLEANUP );
	}

	/** Spend at most one step on a tick. */
	public static function validate(): void {
		self::run( false );
	}

	/**
	 * Continue past busy or blocked rows without advancing validation.
	 *
	 * @param string $expiry Previous batch deadline.
	 * @param int    $id Previous session ID.
	 */
	public static function cleanup( string $expiry = '1000-01-01 00:00:00', int $id = 0 ): void {
		self::run( true, $expiry, $id );
	}

	/**
	 * Select bounded candidates and recheck each under its transfer lock.
	 *
	 * @param bool   $cleanup Only reclaim terminal or expired sessions.
	 * @param string $expiry Last scanned deadline.
	 * @param int    $id Last scanned ID.
	 */
	private static function run( bool $cleanup, string $expiry = '', int $id = 0 ): void {
		if ( ! wp_doing_cron() || ! Uploads::enabled() ) {
			return;
		}
		try {
			$db = new Database();
			Schema::ensure( $db );
			if ( '2' !== $db->option( 'aperture_schema_version' ) ) {
				return;
			}
			$table = $db->prefix . 'upload_sessions';
			$lock  = hash( 'sha256', $table . ( $cleanup ? ':cleanup' : ':validate' ) );
			if ( '1' !== $db->rows( 'SELECT GET_LOCK(%s,0) AS held', $lock )[0]['held'] ) {
				return;
			}
			try {
				$rows = $cleanup ? $db->rows(
					"SELECT id,expires_at,LOWER(HEX(upload_ref)) AS ref FROM %i WHERE reserved_bytes>0 AND (expires_at,id)>(%s,%d) AND (state IN ('expired','cancelled','rejected') OR (state IN ('receiving','validating') AND (expires_at<=UTC_TIMESTAMP() OR validation_attempts>=2))) ORDER BY expires_at,id LIMIT 21",
					$table,
					$expiry,
					$id
				) : $db->rows(
					"SELECT validation_step,LOWER(HEX(upload_ref)) AS ref FROM %i WHERE state='validating' AND expires_at>UTC_TIMESTAMP() AND validation_attempts<2 ORDER BY expires_at,id LIMIT 20",
					$table
				);
				if ( ! $rows || ( ! $cleanup && ! Jpeg::ready() ) ) {
					return;
				}
				$service = new Sessions( $db, new Host() );
				foreach ( array_slice( $rows, 0, 20 ) as $row ) {
					try {
						$service->work( $row['ref'], $cleanup );
						if ( ! $cleanup ) {
							if ( 'integrity' === $row['validation_step'] || count( $rows ) > 1 ) {
								self::wake();
							}
							return;
						}
					} catch ( Throwable ) {
						// Leave uncertain bytes reserved and skip this candidate.
						continue;
					}
				}
				if ( $cleanup && isset( $rows[20] ) ) {
					wp_schedule_single_event( time() + 60, self::CLEANUP, array( $rows[19]['expires_at'], (int) $rows[19]['id'] ) );
				}
			} finally {
				$db->run( 'SELECT RELEASE_LOCK(%s)', $lock );
			}
		} catch ( Throwable ) {
			// The next scheduled run rechecks the host and schema.
			return;
		}
	}
}
