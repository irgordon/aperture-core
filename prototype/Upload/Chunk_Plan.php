<?php
/**
 * Isolated upload plan and chunk decisions.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Prototype\Upload;

use RuntimeException;

/** Fixed transfer plan, using decoded binary SHA-256 values. */
final readonly class Chunk_Plan {
	public const MAX_BYTES       = 200000000;
	public const MAX_CHUNK_BYTES = 5000000;
	public const MAX_CHUNKS      = 1000;

	/**
	 * Store the checked plan.
	 *
	 * @param int               $total_bytes Original length.
	 * @param int               $chunk_bytes Fixed chunk size.
	 * @param int               $count Number of chunks.
	 * @param array<int,string> $digests Ordered binary SHA-256 digests.
	 * @phpstan-param list<string> $digests
	 */
	private function __construct(
		public int $total_bytes,
		public int $chunk_bytes,
		public int $count,
		public array $digests
	) {}

	/**
	 * Validate the defined creation fields without changing submitted values.
	 *
	 * @param mixed $total_bytes Submitted JSON integer.
	 * @param mixed $chunk_bytes Submitted JSON integer.
	 * @param mixed $digests Ordered lowercase hexadecimal SHA-256 values.
	 * @param int   $file_limit Effective site and host file limit.
	 * @param int   $chunk_limit Effective site and host chunk limit.
	 * @throws RuntimeException Empty file or invalid plan.
	 */
	public static function parse( mixed $total_bytes, mixed $chunk_bytes, mixed $digests, int $file_limit, int $chunk_limit ): self {
		if ( 0 === $total_bytes ) {
			throw new RuntimeException( 'empty_file' );
		}
		if ( ! is_int( $total_bytes ) || $total_bytes < 1 || $total_bytes > min( self::MAX_BYTES, $file_limit )
			|| ! is_int( $chunk_bytes ) || $chunk_bytes < 1 || $chunk_bytes > min( self::MAX_CHUNK_BYTES, $chunk_limit ) ) {
			throw new RuntimeException( 'input' );
		}
		$count = intdiv( $total_bytes - 1, $chunk_bytes ) + 1;
		if ( $count > self::MAX_CHUNKS || ! is_array( $digests ) || ! array_is_list( $digests ) || count( $digests ) !== $count ) {
			throw new RuntimeException( 'input' );
		}
		$valid = array();
		foreach ( $digests as $digest ) {
			if ( ! is_string( $digest ) || ! preg_match( '/^[a-f0-9]{64}$/D', $digest ) ) {
				throw new RuntimeException( 'input' );
			}
			$binary = hex2bin( $digest );
			if ( false === $binary ) {
				throw new RuntimeException( 'input' );
			}
			$valid[] = $binary;
		}
		return new self( $total_bytes, $chunk_bytes, $count, $valid );
	}

	/**
	 * Derive the offset from the immutable plan.
	 *
	 * @param int $index Chunk index.
	 * @throws RuntimeException Index outside the plan.
	 */
	public function offset( int $index ): int {
		if ( $index < 0 || $index >= $this->count ) {
			throw new RuntimeException( 'input' );
		}
		return $index * $this->chunk_bytes;
	}

	/**
	 * Derive the exact expected length, including the final chunk.
	 *
	 * @param int $index Chunk index.
	 */
	public function length( int $index ): int {
		return min( $this->chunk_bytes, $this->total_bytes - $this->offset( $index ) );
	}

	/**
	 * Derive progress from the saved cursor; never from client claims.
	 *
	 * @param int $next_index First unconfirmed chunk.
	 * @throws RuntimeException Cursor outside the plan.
	 */
	public function accepted_bytes( int $next_index ): int {
		if ( $next_index < 0 || $next_index > $this->count ) {
			throw new RuntimeException( 'state' );
		}
		return min( $this->total_bytes, $next_index * $this->chunk_bytes );
	}

	/**
	 * Compare the complete plan for creation retries and resume.
	 *
	 * @param self $other The other checked plan.
	 */
	public function same_as( self $other ): bool {
		return $this->total_bytes === $other->total_bytes
			&& $this->chunk_bytes === $other->chunk_bytes
			&& $this->digests === $other->digests;
	}

	/**
	 * Classify bytes measured by the caller, without writing or advancing.
	 *
	 * @param int    $next_index Saved first unconfirmed chunk.
	 * @param int    $index Requested index.
	 * @param int    $length Measured body length.
	 * @param string $digest Measured binary SHA-256 of the same body.
	 */
	public function chunk( int $next_index, int $index, int $length, string $digest ): string {
		$this->accepted_bytes( $next_index );
		if ( $index >= $this->count ) {
			return 'conflict';
		}
		$expected = $this->length( $index );
		if ( $index > $next_index ) {
			return 'gap';
		}
		if ( $expected !== $length || ! hash_equals( $this->digests[ $index ], $digest ) ) {
			return 'mismatch';
		}
		return $index < $next_index ? 'replay' : 'append';
	}
}
