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

	private const TRANSITIONS = array(
		'inquiry'         => array( 'proposed', 'declined' ),
		'proposed'        => array( 'booking_pending', 'declined' ),
		'booking_pending' => array( 'booked', 'cancelled' ),
		'booked'          => array( 'cancelled' ),
	);

	private const REQUIREMENTS = array(
		'agreement_signed_at'  => 'agreement_waived_at',
		'deposit_confirmed_at' => 'deposit_waived_at',
	);

	/**
	 * Saved lifecycle fields used for display and optimistic updates.
	 *
	 * @var array<string,string|null>
	 */
	public readonly array $state;

	/**
	 * Check credential state only when ending a project.
	 *
	 * @var array<string,string|null>
	 */
	private readonly array $access;

	/**
	 * Use the same snapshot for the checklist and the write condition.
	 *
	 * @param int                       $id     Project ID.
	 * @param array<string,string|null> $record Project row from the database.
	 */
	public function __construct( public readonly int $id, array $record ) {
		$state = array(
			'stage'        => $record['stage'],
			'outcome'      => $record['outcome'],
			'scheduled_at' => $record['scheduled_at'],
		);
		foreach ( self::REQUIREMENTS as $confirmation => $waiver ) {
			$state[ $confirmation ] = $record[ $confirmation ];
			$state[ $waiver ]       = $record[ $waiver ];
		}
		$this->state  = $state;
		$this->access = array(
			'access_hash'       => $record['access_hash'],
			'access_revoked_at' => $record['access_revoked_at'],
		);
	}

	/**
	 * A booking needs a date and exactly one decision per requirement.
	 */
	public function ready(): bool {
		if ( ! isset( $this->state['scheduled_at'] ) ) {
			return false;
		}
		foreach ( self::REQUIREMENTS as $confirmation => $waiver ) {
			if ( isset( $this->state[ $confirmation ] ) === isset( $this->state[ $waiver ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A real confirmation may replace a waiver, including after booking.
	 *
	 * @return string[]
	 */
	public function actions(): array {
		$stage = $this->state['stage'];
		if ( null !== $this->state['outcome'] || ! isset( self::TRANSITIONS[ $stage ] ) ) {
			return array();
		}

		$actions = self::TRANSITIONS[ $stage ];
		if ( ! in_array( $stage, array( 'booking_pending', 'booked' ), true ) ) {
			return $actions;
		}
		foreach ( self::REQUIREMENTS as $confirmation => $waiver ) {
			if ( isset( $this->state[ $confirmation ] ) ) {
				continue;
			}
			$actions[] = $confirmation;
			if ( 'booking_pending' === $stage && ! isset( $this->state[ $waiver ] ) ) {
				$actions[] = $waiver;
			}
		}
		return $actions;
	}

	/**
	 * Outcomes keep the current stage and stop all further progression.
	 *
	 * @param string $action Requested decision.
	 */
	public static function terminal( string $action ): bool {
		return in_array( $action, array( 'declined', 'cancelled' ), true );
	}

	/**
	 * Apply one permitted decision without overwriting a competing update.
	 *
	 * @param string $action Requested transition or booking decision.
	 */
	public function transition( string $action ): true|\WP_Error {
		global $wpdb;

		if ( ! $wpdb instanceof \wpdb || ! in_array( $action, $this->actions(), true ) ) {
			return self::conflict();
		}
		if ( 'booked' === $action && ! $this->ready() ) {
			return new \WP_Error( 'aperture_booking_incomplete', __( 'Complete the booking checklist first.', 'aperture' ) );
		}

		$now     = gmdate( 'Y-m-d H:i:s' );
		$where   = array( 'id' => $this->id ) + $this->state;
		$changes = array( 'updated_at' => $now );
		if ( self::terminal( $action ) ) {
			$changes['outcome'] = $action;
			$where             += $this->access;
			if ( null !== $this->access['access_hash'] && null === $this->access['access_revoked_at'] ) {
				$changes['access_revoked_at'] = $now;
			}
		} elseif ( isset( self::TRANSITIONS[ $action ] ) ) {
			$changes['stage'] = $action;
		} else {
			$changes[ $action ] = $now;
			if ( isset( self::REQUIREMENTS[ $action ] ) ) {
				$changes[ self::REQUIREMENTS[ $action ] ] = null;
			}
		}

		$updated = $wpdb->update( $wpdb->prefix . 'aperture_sessions', $changes, $where );
		if ( false === $updated ) {
			return new \WP_Error( 'aperture_update_failed', __( 'Changes could not be saved.', 'aperture' ) );
		}
		return 1 === $updated ? true : self::conflict();
	}

	/**
	 * A stale form must never retry against a newer decision automatically.
	 */
	public static function conflict(): \WP_Error {
		return new \WP_Error( 'aperture_conflict', __( 'This project has changed or the form has expired. Refresh the project and try again.', 'aperture' ) );
	}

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
