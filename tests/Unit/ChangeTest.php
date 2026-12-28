<?php
/**
 * Studio change tests.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Tests;

use ApertureCore\Projects\Access;
use ApertureCore\Projects\Change;
use ApertureCore\Projects\FieldError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Draft and assignment checks. */
final class ChangeTest extends TestCase {
	private const ASSIGN = array(
		'operation'  => 'member.assigned',
		'request_id' => '00112233445566778899aabbccddeeff',
		'project_id' => '14',
		'user_id'    => '9',
		'version'    => '2',
	);

	/** Check assignment authority. */
	public function test_assignment_needs_owner_and_both_grants(): void {
		$change = Change::parse( self::ASSIGN );
		self::assertTrue( $change->allowed( new Access( 7, 7, true, false, false, true ) ) );
		self::assertFalse( $change->allowed( new Access( 7, 7, true, false, false, false ) ) );
		self::assertFalse( $change->allowed( new Access( 9, 7, true, false, false, true ) ) );
	}

	/** Check request identity. */
	public function test_retry_uses_normalized_target_and_version(): void {
		$digest = Change::parse( self::ASSIGN )->digest();
		self::assertSame( $digest, Change::parse( self::ASSIGN )->digest() );
		self::assertNotSame( $digest, Change::parse( array( 'user_id' => '8' ) + self::ASSIGN )->digest() );
		self::assertNotSame( $digest, Change::parse( array( 'version' => '3' ) + self::ASSIGN )->digest() );
	}

	/**
	 * Supply invalid form values.
	 *
	 * @return iterable<string,array{string,mixed}>
	 */
	public static function invalid_fields(): iterable {
		foreach ( array( 'user_id', 'project_id', 'version' ) as $field ) {
			foreach ( array( '', '0', '-1', '+1', '01', ' 9 ', '1.0', '1e2', '9%20', '1<b>', PHP_INT_MAX . '0', 1, true, null, array( '1' ) ) as $index => $value ) {
				yield $field . $index => array( $field, $value );
			}
		}
		yield 'action' => array( 'operation', 'member.assigned ' );
		yield 'unknown' => array( 'operation', 'member.changed' );
		yield 'request' => array( 'request_id', self::ASSIGN['request_id'] . ' ' );
	}

	/**
	 * Reject machine values without repairing them.
	 *
	 * @param string $field Input key.
	 * @param mixed  $value Invalid value.
	 */
	#[DataProvider( 'invalid_fields' )]
	public function test_rejects_invalid_field( string $field, mixed $value ): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'input' );
		Change::parse( array( $field => $value ) + self::ASSIGN );
	}

	/** Accept the largest representable identifier. */
	public function test_identifier_limit(): void {
		$change = Change::parse( array( 'user_id' => (string) PHP_INT_MAX ) + self::ASSIGN );
		self::assertSame( (string) PHP_INT_MAX, $change->data['user_id'] );
	}

	/** Reject a malformed client reference. */
	public function test_invalid_client_id(): void {
		$this->expectException( RuntimeException::class );
		Change::parse(
			array(
				'operation'  => 'project.created',
				'request_id' => self::ASSIGN['request_id'],
				'client_id'  => ' 1',
				'title'      => 'Draft',
			)
		);
	}

	/** Check stale assignment edits. */
	public function test_stale_assignment_is_refused(): void {
		$change = Change::parse( self::ASSIGN );
		$change->check_version( '2' );
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'stale' );
		$change->check_version( '3' );
	}

	/** Check client email validation. */
	public function test_invalid_client_email_is_refused(): void {
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'input' );
		Change::parse(
			array(
				'operation'  => 'client.created',
				'request_id' => self::ASSIGN['request_id'],
				'name'       => 'Sample Client',
				'email'      => 'missing-address',
			)
		);
	}

	/** Identify the rejected field without copying submitted values into errors. */
	public function test_safe_correction_context(): void {
		$client = array(
			'operation'  => 'client.created',
			'request_id' => self::ASSIGN['request_id'],
			'name'       => 'Example',
			'email'      => 'test@example.org',
		);
		foreach ( array(
			'name'  => '<Example>',
			'email' => 'sample-invalid-address',
		) as $field => $value ) {
			try {
				Change::parse( array( $field => $value ) + $client );
				self::fail( 'Invalid client field accepted' );
			} catch ( FieldError $error ) {
				self::assertSame( $field, $error->field );
				self::assertSame( 'input', $error->getMessage() );
			}
		}
	}
}
