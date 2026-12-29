<?php
/**
 * Isolated decisions over an upload session snapshot.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Prototype\Upload;

use RuntimeException;

/** Read-only rules. The caller must establish authority, locks and durable state. */
final readonly class Session_Rules {
	private const STEPS = array(
		'seal'      => 0,
		'integrity' => 1,
		'decode'    => 2,
	);

	/**
	 * Describe one already-established session snapshot.
	 *
	 * @param Chunk_Plan  $plan Immutable transfer plan.
	 * @param int         $next_index Saved first unconfirmed chunk.
	 * @param string      $state Saved state.
	 * @param string|null $validation_step Saved validation step.
	 * @param int         $validation_attempts Saved starts for that step.
	 * @param int         $expires_at Saved deadline, in UTC seconds.
	 * @param string|null $public_ref Original committed receipt, if any.
	 * @throws RuntimeException Inconsistent snapshot.
	 */
	public function __construct(
		public Chunk_Plan $plan,
		public int $next_index,
		public string $state,
		public ?string $validation_step,
		public int $validation_attempts,
		public int $expires_at,
		public ?string $public_ref = null
	) {
		$plan->accepted_bytes( $next_index );
		if ( ! in_array( $state, array( 'receiving', 'validating', 'committed', 'cancelled', 'expired', 'rejected' ), true )
			|| $expires_at < 0
			|| ( 'committed' === $state && ( null === $public_ref || '' === $public_ref || $next_index !== $plan->count ) )
			|| ( 'committed' !== $state && null !== $public_ref )
			|| ( 'validating' === $state && ( ! in_array( $validation_step, array( 'integrity', 'decode' ), true ) || $validation_attempts < 0 || $validation_attempts > 2 || $next_index !== $plan->count ) )
			|| ( 'validating' !== $state && ( null !== $validation_step || 0 !== $validation_attempts ) ) ) {
			throw new RuntimeException( 'state' );
		}
	}

	/**
	 * Deadline for creation, new confirmation or sealing only.
	 *
	 * @param int $event_at Caller-supplied confirmed event time.
	 * @throws RuntimeException Invalid event time.
	 */
	public static function deadline( int $event_at ): int {
		if ( $event_at < 0 || $event_at > PHP_INT_MAX - 86400 ) {
			throw new RuntimeException( 'state' );
		}
		return $event_at + 86400;
	}

	/**
	 * Decide a chunk request. A replay never proposes a cursor change.
	 *
	 * @param int    $index Checked index.
	 * @param int    $length Measured length.
	 * @param string $digest Binary SHA-256 of the measured body.
	 * @param int    $now Caller-supplied time.
	 * @param bool   $host_ready Caller-established storage and current limits.
	 */
	public function chunk( int $index, int $length, string $digest, int $now, bool $host_ready ): string {
		if ( ! in_array( $this->state, array( 'receiving', 'validating', 'committed' ), true ) ) {
			return 'closed';
		}
		$terminal = $this->terminal_action( $now );
		if ( null !== $terminal ) {
			return $terminal;
		}
		$decision = $this->plan->chunk( $this->next_index, $index, $length, $digest );
		if ( 'append' === $decision && 'receiving' !== $this->state ) {
			return 'conflict';
		}
		return 'append' === $decision && ! $host_ready ? 'blocked' : $decision;
	}

	/**
	 * Project a newly confirmed chunk after the caller completes the append.
	 * The caller must establish authority, hold the lock and sync the verified bytes.
	 * Save the projected cursor and deadline together before acknowledging.
	 *
	 * @param int    $index Confirmed chunk index.
	 * @param int    $length Measured length.
	 * @param string $digest Measured binary SHA-256.
	 * @param int    $event_at Caller-supplied confirmation time.
	 * @throws RuntimeException Invalid confirmation or expired receiving state.
	 */
	public function after_chunk( int $index, int $length, string $digest, int $event_at ): self {
		if ( 'receiving' !== $this->state || $event_at >= $this->expires_at
			|| 'append' !== $this->plan->chunk( $this->next_index, $index, $length, $digest ) ) {
			throw new RuntimeException( 'state' );
		}
		$deadline = max( $this->expires_at, self::deadline( $event_at ) );
		return new self( $this->plan, $this->next_index + 1, 'receiving', null, 0, $deadline );
	}

	/**
	 * Resolve expiry or exhausted starts without running validation.
	 * A sweep calls this only after obtaining the session lock.
	 *
	 * @param int $now Caller-supplied time.
	 * @return string|null Proposed terminal action, or none.
	 */
	public function terminal_action( int $now ): ?string {
		if ( ! in_array( $this->state, array( 'receiving', 'validating' ), true ) ) {
			return null;
		}
		if ( $now >= $this->expires_at ) {
			return 'expire';
		}
		return 2 === $this->validation_attempts ? 'reject_exhausted' : null;
	}

	/**
	 * Resolve one valid completion request in ADR 0006 order.
	 * No action persists anything. A work decision is not an HTTP success.
	 *
	 * @param Request_Fields $request Checked completion fields.
	 * @param int            $now Caller-supplied time.
	 * @param bool           $busy Whether the caller could not obtain the lock.
	 * @param bool           $host_ready Caller-established host prerequisites.
	 * @return array{action:string,status:?int,record_attempts:?int,public_ref:?string}
	 * @throws RuntimeException Inconsistent snapshot.
	 */
	public function completion( Request_Fields $request, int $now, bool $busy, bool $host_ready ): array {
		if ( $busy ) {
			return $this->decision( 'busy', 409 );
		}
		if ( 'committed' === $this->state ) {
			return $this->decision( 'receipt', 200, null, $this->public_ref );
		}
		$terminal = $this->terminal_action( $now );
		if ( null !== $terminal ) {
			return $this->decision( $terminal, 409 );
		}
		if ( ! in_array( $this->state, array( 'receiving', 'validating' ), true ) ) {
			return $this->decision( 'closed', 409 );
		}
		$step     = $this->validation_step ?? 'seal';
		$expected = self::STEPS[ $request->expected_step ];
		$current  = match ( $step ) {
			'seal' => 0,
			'integrity' => 1,
			'decode' => 2,
			default => throw new RuntimeException( 'state' ),
		};
		if ( $expected < $current ) {
			return $this->decision( 'replay', 202 );
		}
		if ( $expected > $current || $this->next_index !== $this->plan->count ) {
			return $this->decision( 'conflict', 409 );
		}
		if ( $request->expected_attempts < $this->validation_attempts ) {
			return $this->decision( 'replay', 202 );
		}
		if ( $request->expected_attempts > $this->validation_attempts ) {
			return $this->decision( 'conflict', 409 );
		}
		if ( ! $host_ready ) {
			return $this->decision( 'blocked', Request_Fields::error_status( 'blocked' ) );
		}
		if ( 'seal' === $step ) {
			return $this->decision( 'seal', null );
		}
		return $this->decision( $step, null, $this->validation_attempts + 1 );
	}

	/**
	 * Project the saved state after a successful operation. The caller must
	 * have completed the work and, for validation, recorded its start first.
	 *
	 * @param string      $action Successfully performed matching operation.
	 * @param int         $event_at Caller-supplied seal time.
	 * @param string|null $public_ref Existing receipt after atomic commitment.
	 * @throws RuntimeException Invalid transition.
	 */
	public function after_success( string $action, int $event_at, ?string $public_ref = null ): self {
		if ( 'seal' === $action && 'receiving' === $this->state && $this->next_index === $this->plan->count && $event_at < $this->expires_at && null === $public_ref ) {
			return new self( $this->plan, $this->next_index, 'validating', 'integrity', 0, self::deadline( $event_at ) );
		}
		if ( 'validating' === $this->state && $action === $this->validation_step && $this->validation_attempts > 0 ) {
			if ( 'integrity' === $action && null === $public_ref ) {
				return new self( $this->plan, $this->next_index, 'validating', 'decode', 0, $this->expires_at );
			}
			if ( 'decode' === $action && null !== $public_ref ) {
				return new self( $this->plan, $this->next_index, 'committed', null, 0, $this->expires_at, $public_ref );
			}
		}
		throw new RuntimeException( 'state' );
	}

	/**
	 * Decide cancellation without deleting anything.
	 *
	 * @param int $now Caller-supplied time.
	 * @return string Cancel, repeat the cancellation, or refuse.
	 */
	public function cancellation( int $now ): string {
		if ( 'cancelled' === $this->state ) {
			return 'replay';
		}
		$terminal = $this->terminal_action( $now );
		if ( null !== $terminal ) {
			return $terminal;
		}
		return in_array( $this->state, array( 'receiving', 'validating' ), true ) ? 'cancel' : 'closed';
	}

	/**
	 * Construct a decision with no implied write on success or failure.
	 *
	 * @param string      $action Internal action, not a wire error code.
	 * @param int|null    $status Defined HTTP response, or null for work.
	 * @param int|null    $record_attempts Start count to persist before validation work.
	 * @param string|null $public_ref Original receipt only for committed replay.
	 * @return array{action:string,status:?int,record_attempts:?int,public_ref:?string}
	 */
	private function decision( string $action, ?int $status, ?int $record_attempts = null, ?string $public_ref = null ): array {
		return array(
			'action'          => $action,
			'status'          => $status,
			'record_attempts' => $record_attempts,
			'public_ref'      => $public_ref,
		);
	}
}
