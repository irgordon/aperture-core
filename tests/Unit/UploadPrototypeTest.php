<?php
/**
 * Isolated upload prototype tests.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Tests;

use ApertureCore\Prototype\Upload\Chunk_Plan;
use ApertureCore\Prototype\Upload\Request_Fields;
use ApertureCore\Prototype\Upload\Session_Rules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__ . '/../../prototype/Upload/Chunk_Plan.php';
require_once __DIR__ . '/../../prototype/Upload/Request_Fields.php';
require_once __DIR__ . '/../../prototype/Upload/Session_Rules.php';

/** Exercise only the deterministic ADR rules. */
final class UploadPrototypeTest extends TestCase {
	/** Plan with two full chunks and one short final chunk. */
	private static function plan(): Chunk_Plan {
		return Chunk_Plan::parse( 12, 5, array( str_repeat( 'a', 64 ), str_repeat( 'b', 64 ), str_repeat( 'c', 64 ) ), 200000000, 5000000 );
	}

	/** Confirm fixed lengths, offsets, progress and whole-plan retry identity. */
	public function test_plan(): void {
		$plan = self::plan();
		self::assertSame( 3, $plan->count );
		self::assertSame( str_repeat( "\xaa", 32 ), $plan->digests[0] );
		self::assertSame( 5, $plan->length( 0 ) );
		self::assertSame( 10, $plan->offset( 2 ) );
		self::assertSame( 2, $plan->length( 2 ) );
		self::assertSame( 10, $plan->accepted_bytes( 2 ) );
		self::assertSame( 12, $plan->accepted_bytes( 3 ) );
		self::assertTrue( $plan->same_as( self::plan() ) );
		self::assertFalse( $plan->same_as( Chunk_Plan::parse( 12, 5, array( str_repeat( 'a', 64 ), str_repeat( 'b', 64 ), str_repeat( 'd', 64 ) ), 200000000, 5000000 ) ) );

		$limit = Chunk_Plan::parse( 200000000, 5000000, array_fill( 0, 40, str_repeat( 'a', 64 ) ), 200000001, 5000001 );
		self::assertSame( 40, $limit->count );
		self::assertSame( 5000000, $limit->length( 39 ) );
		self::assertSame( 200000000, $limit->accepted_bytes( 40 ) );
	}

	/** Reject an empty file before examining a manifest. */
	public function test_empty_file(): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'empty_file' );
		Chunk_Plan::parse( 0, 5, array(), 200000000, 5000000 );
	}

	/**
	 * Supply invalid plan values.
	 *
	 * @return iterable<string,array{mixed,mixed,mixed,int,int}>
	 */
	public static function invalid_plans(): iterable {
		$digest = array( str_repeat( 'a', 64 ) );
		yield 'numeric string' => array( '1', 1, $digest, 200000000, 5000000 );
		yield 'fractional chunk' => array( 1, 1.0, $digest, 200000000, 5000000 );
		yield 'file ceiling' => array( 200000001, 5000000, $digest, 200000001, 5000000 );
		yield 'chunk ceiling' => array( 1, 5000001, $digest, 200000000, 5000001 );
		yield 'host file limit' => array( 2, 1, $digest, 1, 5000000 );
		yield 'host chunk limit' => array( 1, 2, $digest, 200000000, 1 );
		yield 'manifest ceiling' => array( 1001, 1, array_fill( 0, 1001, $digest[0] ), 200000000, 5000000 );
		yield 'manifest length' => array( 2, 1, $digest, 200000000, 5000000 );
		yield 'digest length' => array( 1, 1, array( 'bad' ), 200000000, 5000000 );
		yield 'digest case' => array( 1, 1, array( str_repeat( 'A', 64 ) ), 200000000, 5000000 );
	}

	/**
	 * Refuse plans that do not meet the fixed or supplied limits.
	 *
	 * @param mixed $total_bytes Submitted total.
	 * @param mixed $chunk_bytes Submitted chunk length.
	 * @param mixed $digests Submitted hexadecimal manifest.
	 * @param int   $file_limit Effective limit.
	 * @param int   $chunk_limit Effective limit.
	 */
	#[DataProvider( 'invalid_plans' )]
	public function test_invalid_plan( mixed $total_bytes, mixed $chunk_bytes, mixed $digests, int $file_limit, int $chunk_limit ): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'input' );
		Chunk_Plan::parse( $total_bytes, $chunk_bytes, $digests, $file_limit, $chunk_limit );
	}

	/** Exact replay, changed content, length and gaps do not advance the cursor. */
	public function test_chunk_replay(): void {
		$plan = self::plan();
		self::assertSame( 'append', $plan->chunk( 1, 1, 5, str_repeat( "\xbb", 32 ) ) );
		self::assertSame( 'replay', $plan->chunk( 1, 0, 5, str_repeat( "\xaa", 32 ) ) );
		self::assertSame( 'mismatch', $plan->chunk( 1, 0, 5, str_repeat( "\xbb", 32 ) ) );
		self::assertSame( 'mismatch', $plan->chunk( 1, 1, 4, str_repeat( "\xbb", 32 ) ) );
		self::assertSame( 'gap', $plan->chunk( 1, 2, 2, str_repeat( "\xcc", 32 ) ) );
		self::assertSame( 5, $plan->accepted_bytes( 1 ) );
	}

	/**
	 * Supply malformed completion fields.
	 *
	 * @return iterable<string,array{mixed,mixed}>
	 */
	public static function invalid_completion_fields(): iterable {
		yield 'missing step' => array( null, 0 );
		yield 'unknown step' => array( 'commit', 0 );
		yield 'missing attempts' => array( 'integrity', null );
		yield 'string count' => array( 'integrity', '1' );
		yield 'third start' => array( 'decode', 3 );
		yield 'seal count' => array( 'seal', 1 );
	}

	/**
	 * Refuse malformed fields before making a completion decision.
	 *
	 * @param mixed $step Submitted step.
	 * @param mixed $attempts Submitted count.
	 */
	#[DataProvider( 'invalid_completion_fields' )]
	public function test_invalid_completion( mixed $step, mixed $attempts ): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'input' );
		Request_Fields::completion( $step, $attempts );
	}

	/** Parse zero-based indices without coercion. */
	public function test_chunk_index(): void {
		self::assertSame( 0, Request_Fields::chunk_index( '0' ) );
		self::assertSame( 999, Request_Fields::chunk_index( '999' ) );
		$this->expectException( RuntimeException::class );
		Request_Fields::chunk_index( '01' );
	}

	/** Normalize only the display basename and compare canonical retry fields. */
	public function test_creation_metadata(): void {
		$id        = str_repeat( 'a', 32 );
		$saved     = Request_Fields::creation_metadata( $id, 'folder/Résumé.TIF' );
		$submitted = Request_Fields::creation_metadata( $id, 'C:\\folder\\Résumé.tif' );
		self::assertSame( 'Résumé.tif', $saved['display_name'] );
		self::assertTrue( Request_Fields::same_creation( $saved, $submitted, self::plan(), self::plan() ) );
		self::assertFalse( Request_Fields::same_creation( $saved, Request_Fields::creation_metadata( $id, 'other.tif' ), self::plan(), self::plan() ) );
		self::assertTrue( Request_Fields::allowed_extension( '.tif' ) );
		self::assertFalse( Request_Fields::allowed_extension( '.raw' ) );
		self::assertSame( 400, Request_Fields::error_status( 'input' ) );
		self::assertSame( 409, Request_Fields::error_status( 'mismatch' ) );
		self::assertSame( 404, Request_Fields::error_status( 'not_found' ) );
		self::assertSame( 503, Request_Fields::error_status( 'blocked' ) );
		foreach ( array( "bad\x00.tif", str_repeat( 'a', 188 ) . '.tif', 'bad.raw' ) as $name ) {
			try {
				Request_Fields::creation_metadata( $id, $name );
				self::fail( 'Invalid display name accepted' );
			} catch ( RuntimeException $error ) {
				self::assertSame( 'input', $error->getMessage() );
			}
		}
		$this->expectException( RuntimeException::class );
		Request_Fields::creation_metadata( str_repeat( 'A', 32 ), 'example.tif' );
	}

	/** Confirm a new chunk and refresh the deadline, never on replay. */
	public function test_confirmed_chunk(): void {
		$plan   = self::plan();
		$saved  = new Session_Rules( $plan, 0, 'receiving', null, 0, Session_Rules::deadline( 10 ) );
		$digest = str_repeat( "\xaa", 32 );
		self::assertSame( 'append', $saved->chunk( 0, 5, $digest, 20, true ) );
		$next = $saved->after_chunk( 0, 5, $digest, 20 );
		self::assertSame( 1, $next->next_index );
		self::assertSame( 5, $next->plan->accepted_bytes( $next->next_index ) );
		self::assertSame( 86420, $next->expires_at );
		self::assertSame( 0, $saved->next_index );
		self::assertSame( 'replay', $next->chunk( 0, 5, $digest, 21, true ) );
		self::assertSame( 86420, $next->expires_at );
	}

	/** Check the ordered seal, integrity and decode contract, including lost replies. */
	public function test_completion_steps(): void {
		$plan      = self::plan();
		$seal      = Request_Fields::completion( 'seal', 0 );
		$integrity = Request_Fields::completion( 'integrity', 0 );
		$decode    = Request_Fields::completion( 'decode', 0 );
		$receiving = new Session_Rules( $plan, 2, 'receiving', null, 0, 86400 );
		self::assertSame( 409, $receiving->completion( $seal, 1, false, true )['status'] );
		$receiving = new Session_Rules( $plan, 3, 'receiving', null, 0, 86400 );
		self::assertSame( 'seal', $receiving->completion( $seal, 1, false, true )['action'] );
		self::assertSame( 409, $receiving->completion( $integrity, 1, false, true )['status'] );

		$sealed = $receiving->after_success( 'seal', 10 );
		self::assertSame( 86410, $sealed->expires_at );
		self::assertSame( 'integrity', $sealed->validation_step );
		self::assertSame( 'replay', $sealed->chunk( 2, 2, str_repeat( "\xcc", 32 ), 11, false ) );
		self::assertSame( 'mismatch', $sealed->chunk( 2, 2, str_repeat( "\xaa", 32 ), 11, true ) );
		self::assertSame( 202, $sealed->completion( $seal, 11, false, true )['status'] );
		self::assertSame( 1, $sealed->completion( $integrity, 11, false, true )['record_attempts'] );
		$started = new Session_Rules( $plan, 3, 'validating', 'integrity', 1, $sealed->expires_at );
		$decoded = $started->after_success( 'integrity', 12 );
		self::assertSame( 'decode', $decoded->validation_step );
		self::assertSame( 0, $decoded->validation_attempts );
		self::assertSame( $sealed->expires_at, $decoded->expires_at );
		self::assertSame( 202, $decoded->completion( $integrity, 12, false, true )['status'] );
		self::assertSame( 1, $decoded->completion( $decode, 12, false, true )['record_attempts'] );

		$started   = new Session_Rules( $plan, 3, 'validating', 'decode', 1, $decoded->expires_at );
		$receipt   = str_repeat( 'a', 32 );
		$committed = $started->after_success( 'decode', 13, $receipt );
		self::assertSame( 'committed', $committed->state );
		self::assertSame( 'replay', $committed->chunk( 2, 2, str_repeat( "\xcc", 32 ), 99999, false ) );
		self::assertSame(
			array(
				'action'          => 'receipt',
				'status'          => 200,
				'record_attempts' => null,
				'public_ref'      => $receipt,
			),
			$committed->completion( $seal, 99999, false, false )
		);
		self::assertSame( 'closed', $committed->cancellation( 13 ) );
	}

	/** A stale count, busy lock or blocked host cannot spend another start. */
	public function test_interrupted_validation(): void {
		$plan    = self::plan();
		$stale   = Request_Fields::completion( 'integrity', 0 );
		$current = Request_Fields::completion( 'integrity', 1 );
		$ahead   = Request_Fields::completion( 'integrity', 2 );
		$saved   = new Session_Rules( $plan, 3, 'validating', 'integrity', 1, 86400 );
		self::assertSame( 202, $saved->completion( $stale, 1, false, true )['status'] );
		self::assertNull( $saved->completion( $stale, 1, false, true )['record_attempts'] );
		self::assertSame( 409, $saved->completion( $ahead, 1, false, true )['status'] );
		self::assertSame( 'busy', $saved->completion( $current, 1, true, true )['action'] );
		self::assertNull( $saved->completion( $current, 1, true, true )['record_attempts'] );
		self::assertSame( 'blocked', $saved->completion( $current, 1, false, false )['action'] );
		self::assertSame( 503, $saved->completion( $current, 1, false, false )['status'] );
		self::assertNull( $saved->completion( $current, 1, false, false )['record_attempts'] );
		self::assertSame( 2, $saved->completion( $current, 1, false, true )['record_attempts'] );
		$exhausted = new Session_Rules( $plan, 3, 'validating', 'integrity', 2, 86400 );
		self::assertSame( 'reject_exhausted', $exhausted->terminal_action( 1 ) );
		self::assertSame( 'reject_exhausted', $exhausted->cancellation( 1 ) );
		self::assertSame( 'expire', $exhausted->terminal_action( 86400 ) );
		self::assertSame( 'expire', $exhausted->cancellation( 86400 ) );
		self::assertSame( 'reject_exhausted', $exhausted->completion( $stale, 1, false, true )['action'] );
		self::assertNull( $exhausted->completion( $ahead, 1, false, true )['record_attempts'] );
	}

	/** Fixed deadlines, cancellation and expiry never reopen a session. */
	public function test_expiry(): void {
		$plan      = self::plan();
		$receiving = new Session_Rules( $plan, 0, 'receiving', null, 0, Session_Rules::deadline( 10 ) );
		self::assertSame( 'cancel', $receiving->cancellation( 11 ) );
		self::assertNull( $receiving->terminal_action( 86409 ) );
		self::assertSame( 'expire', $receiving->terminal_action( 86410 ) );
		self::assertSame( 'expire', $receiving->cancellation( 86410 ) );
		self::assertSame( 'expire', $receiving->chunk( 0, 5, str_repeat( "\xaa", 32 ), 86410, true ) );
		$cancelled = new Session_Rules( $plan, 0, 'cancelled', null, 0, 86410 );
		self::assertSame( 'replay', $cancelled->cancellation( 86411 ) );
		self::assertSame( 'closed', $cancelled->chunk( 0, 5, str_repeat( "\xaa", 32 ), 86411, true ) );
		self::assertSame( 409, $cancelled->completion( Request_Fields::completion( 'seal', 0 ), 86411, false, true )['status'] );
		$complete = new Session_Rules( $plan, 3, 'receiving', null, 0, 86410 );
		self::assertSame( 'expire', $complete->completion( Request_Fields::completion( 'seal', 0 ), 86410, false, true )['action'] );
		$this->expectException( RuntimeException::class );
		$complete->after_success( 'seal', 86410 );
	}
}
