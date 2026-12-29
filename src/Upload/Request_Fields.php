<?php
/**
 * Isolated upload request field checks.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Upload;

use RuntimeException;

/** Checked completion fields; no transport, nonce or access checks. */
final readonly class Request_Fields {
	/**
	 * Store checked completion fields.
	 *
	 * @param 'seal'|'integrity'|'decode' $expected_step Requested step.
	 * @param int                         $expected_attempts Last observed start count.
	 */
	private function __construct(
		public string $expected_step,
		public int $expected_attempts
	) {}

	/**
	 * Require actual JSON field types and the completion limits.
	 *
	 * @param mixed $step Submitted step.
	 * @param mixed $attempts Submitted count.
	 * @throws RuntimeException Missing or malformed fields.
	 */
	public static function completion( mixed $step, mixed $attempts ): self {
		if ( ! is_string( $step ) || ! in_array( $step, array( 'seal', 'integrity', 'decode' ), true )
			|| ! is_int( $attempts ) || $attempts < 0 || $attempts > 2 || ( 'seal' === $step && 0 !== $attempts ) ) {
			throw new RuntimeException( 'input' );
		}
		return new self( $step, $attempts );
	}

	/**
	 * Reject noncanonical decimal path indices before integer conversion.
	 *
	 * @param mixed $index Unmodified path segment.
	 * @throws RuntimeException Invalid index.
	 */
	public static function chunk_index( mixed $index ): int {
		if ( ! is_string( $index ) || ! preg_match( '/^(0|[1-9][0-9]{0,2})$/D', $index ) ) {
			throw new RuntimeException( 'input' );
		}
		return (int) $index;
	}

	/**
	 * Check an already-normalized extension against the ADR list only.
	 *
	 * @param string $extension Normalized extension, including its dot.
	 */
	public static function allowed_extension( string $extension ): bool {
		return in_array( $extension, array( '.jpg', '.jpeg', '.png', '.tif', '.tiff' ), true );
	}

	/**
	 * Check the request identity and normalize the display basename only.
	 *
	 * @param mixed $request_id Unmodified request identity.
	 * @param mixed $display_name Unmodified display name.
	 * @return array{request_id:string,display_name:string}
	 * @throws RuntimeException Invalid metadata.
	 */
	public static function creation_metadata( mixed $request_id, mixed $display_name ): array {
		if ( ! is_string( $request_id ) || ! preg_match( '/^[a-f0-9]{32}$/D', $request_id )
			|| ! is_string( $display_name ) || ! preg_match( '/^[^\p{Cc}]+$/uD', $display_name ) ) {
			throw new RuntimeException( 'input' );
		}
		$name  = str_replace( '\\', '/', $display_name );
		$slash = strrpos( $name, '/' );
		if ( false !== $slash ) {
			$name = substr( $name, $slash + 1 );
		}
		if ( ! preg_match( '/^[^\p{Cc}]{1,191}$/uD', $name ) ) {
			throw new RuntimeException( 'input' );
		}
		$dot = strrpos( $name, '.' );
		if ( false === $dot || 0 === $dot ) {
			throw new RuntimeException( 'input' );
		}
		$extension = strtolower( substr( $name, $dot ) );
		if ( ! self::allowed_extension( $extension ) ) {
			throw new RuntimeException( 'input' );
		}
		return array(
			'request_id'   => $request_id,
			'display_name' => substr( $name, 0, $dot ) . $extension,
		);
	}

	/**
	 * Compare normalized creation fields and the complete immutable plan.
	 * The caller must already have checked uploader, project, client and membership.
	 *
	 * @param array<string,string> $saved Saved canonical metadata.
	 * @param array<string,string> $submitted Checked canonical metadata.
	 * @param Chunk_Plan           $saved_plan Saved immutable plan.
	 * @param Chunk_Plan           $submitted_plan Submitted checked plan.
	 * @phpstan-param array{request_id:string,display_name:string} $saved
	 * @phpstan-param array{request_id:string,display_name:string} $submitted
	 */
	public static function same_creation( array $saved, array $submitted, Chunk_Plan $saved_plan, Chunk_Plan $submitted_plan ): bool {
		return $saved['request_id'] === $submitted['request_id']
			&& $saved['display_name'] === $submitted['display_name']
			&& $saved_plan->same_as( $submitted_plan );
	}

	/**
	 * Map approved refusal labels without performing transport or authorization.
	 *
	 * @param string $reason Internal refusal label.
	 * @return 400|404|409|503
	 * @throws RuntimeException Unknown refusal.
	 */
	public static function error_status( string $reason ): int {
		return match ( $reason ) {
			'input', 'empty_file' => 400,
			'conflict', 'gap', 'mismatch', 'closed', 'expire', 'reject_exhausted', 'busy' => 409,
			'not_found' => 404,
			'blocked' => 503,
			default => throw new RuntimeException( 'state' ),
		};
	}
}
