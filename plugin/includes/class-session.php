<?php
/**
 * Photography projects.
 *
 * @package Aperture
 */

declare(strict_types=1);

namespace Aperture;

defined( 'ABSPATH' ) || exit;

/**
 * Manages the project record for a client session.
 */
final class Session {

	/**
	 * Create an inquiry for an existing client and assign its permanent reference.
	 *
	 * @param int    $client_id Existing client ID.
	 * @param string $title     Project title.
	 * @param string $prefix    Configured studio reference prefix.
	 * @return int|\WP_Error New session ID or a creation error.
	 */
	public static function create( int $client_id, string $title, string $prefix ): int|\WP_Error {
		global $wpdb;

		$title  = sanitize_text_field( $title );
		$prefix = strtoupper( trim( $prefix ) );
		if ( $client_id < 1 || '' === $title || mb_strlen( $title ) > 200 || ! preg_match( '/^[A-Z0-9-]+$/D', $prefix ) ) {
			return new \WP_Error( 'aperture_invalid_session', __( 'Check the client, project title and reference prefix.', 'aperture' ) );
		}

		if ( ! $wpdb instanceof \wpdb || ! Database::is_current() ) {
			return self::creation_error();
		}

		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			return self::creation_error();
		}

		$committed = false;
		try {
			$client = $wpdb->get_var(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE id = %d FOR UPDATE',
					$wpdb->prefix . 'aperture_clients',
					$client_id
				)
			);
			if ( $client_id !== (int) $client ) {
				return self::creation_error();
			}

			$id = self::insert_inquiry( $wpdb, $client_id, $title, $prefix );
			if ( $id instanceof \WP_Error ) {
				return $id;
			}

			$committed = false !== $wpdb->query( 'COMMIT' );
			return $committed ? $id : self::creation_error();
		} finally {
			if ( ! $committed ) {
				$wpdb->query( 'ROLLBACK' );
			}
		}
	}

	/**
	 * Insert and finalize the reference while the client row is locked.
	 *
	 * @param \wpdb  $wpdb      Connection holding the transaction.
	 * @param int    $client_id Existing client ID.
	 * @param string $title     Project title.
	 * @param string $prefix    Studio reference prefix.
	 * @return int|\WP_Error Session ID or the reason to roll back.
	 */
	private static function insert_inquiry( \wpdb $wpdb, int $client_id, string $title, string $prefix ): int|\WP_Error {
		$table     = $wpdb->prefix . 'aperture_sessions';
		$temporary = 'tmp-' . bin2hex( random_bytes( 8 ) );
		$slug      = bin2hex( random_bytes( 16 ) );
		$now       = current_datetime();
		$created   = gmdate( 'Y-m-d H:i:s', $now->getTimestamp() );
		$year      = $now->format( 'Y' );

		$inserted = $wpdb->insert(
			$table,
			array(
				'client_id'  => $client_id,
				'reference'  => $temporary,
				'slug'       => $slug,
				'title'      => $title,
				'created_at' => $created,
				'updated_at' => $created,
			)
		);
		$id       = (int) $wpdb->insert_id;
		if ( 1 !== $inserted || $id < 1 ) {
			return self::creation_error();
		}

		$reference = sprintf( '%s-%s-%04d', $prefix, $year, $id );
		if ( strlen( $reference ) > 32 ) {
			return new \WP_Error( 'aperture_reference_length', __( 'Choose a shorter project reference prefix.', 'aperture' ) );
		}

		$updated = $wpdb->update(
			$table,
			array( 'reference' => $reference ),
			array(
				'id'        => $id,
				'reference' => $temporary,
			)
		);
		return 1 === $updated ? $id : self::creation_error();
	}

	/**
	 * Report a failed write without exposing database details.
	 */
	private static function creation_error(): \WP_Error {
		return new \WP_Error( 'aperture_create_failed', __( 'Aperture could not create the project.', 'aperture' ) );
	}
}
