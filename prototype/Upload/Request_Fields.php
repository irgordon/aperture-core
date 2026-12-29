<?php
/**
 * Isolated upload request field checks.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Prototype\Upload;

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
	 * Require the two named creation metadata fields. This is not normalization
	 * or a complete creation request validator.
	 *
	 * @param mixed $request_id Unmodified request identity.
	 * @param mixed $display_name Unmodified display name.
	 * @throws RuntimeException Missing field or wrong type.
	 */
	public static function creation_metadata( mixed $request_id, mixed $display_name ): void {
		if ( ! is_string( $request_id ) || '' === $request_id || ! is_string( $display_name ) || '' === $display_name ) {
			throw new RuntimeException( 'input' );
		}
	}
}
