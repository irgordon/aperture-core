<?php
/**
 * Define internal private storage operations.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Storage;

/**
 * Private object operations.
 *
 * @phpstan-type Approval array{site:string,revision:string,root_id:string,dev:int,ino:int,uid:int,group:?int}
 */
interface Provider {
	/**
	 * Validate the current host against owner approval.
	 *
	 * @param array $approval Validated site and host binding.
	 * @phpstan-param Approval $approval
	 */
	public function verify_root( array $approval ): void;

	/**
	 * Create an exclusive empty object.
	 *
	 * @param string $key Server key in lowercase hexadecimal.
	 */
	public function create( string $key ): File_Identity;

	/**
	 * Append a verified chunk from a caller-owned stream.
	 *
	 * @param string        $key      Server key in lowercase hexadecimal.
	 * @param File_Identity $identity Expected private object.
	 * @param int           $offset   Starting byte.
	 * @param resource      $stream   Verified chunk input.
	 * @param int           $length   Exact byte count.
	 */
	public function append( string $key, File_Identity $identity, int $offset, $stream, int $length ): File_Identity;

	/**
	 * Inspect a locked object.
	 *
	 * @param string $key Server key in lowercase hexadecimal.
	 */
	public function inspect( string $key ): File_Identity;

	/**
	 * Deliver bounded slices without exposing a handle.
	 *
	 * @param string        $key      Server key in lowercase hexadecimal.
	 * @param File_Identity $identity Expected private object.
	 * @param int           $offset   Starting byte.
	 * @param int           $length   Exact byte count.
	 * @param callable      $consumer Receive a byte string.
	 * @phpstan-param callable(string):void $consumer
	 */
	public function read_stream( string $key, File_Identity $identity, int $offset, int $length, callable $consumer ): void;

	/**
	 * Verify confirmed chunks before removing an unconfirmed tail.
	 *
	 * @param string        $key             Server key in lowercase hexadecimal.
	 * @param File_Identity $identity        Expected private object.
	 * @param int           $confirmed_bytes Durable prefix length.
	 * @param array         $digests         Confirmed chunk lengths and raw SHA-256 digests.
	 * @phpstan-param list<array{length:int,hash:string}> $digests
	 */
	public function reconcile( string $key, File_Identity $identity, int $confirmed_bytes, array $digests ): File_Identity;

	/**
	 * Remove an eligible object or confirm prior absence.
	 *
	 * @param string        $key               Server key in lowercase hexadecimal.
	 * @param File_Identity $identity          Expected private object.
	 * @param callable      $eligibility_check Check current session and variant references.
	 * @phpstan-impure
	 * @phpstan-param callable():bool $eligibility_check
	 */
	public function delete_uncommitted( string $key, File_Identity $identity, callable $eligibility_check ): bool;
}
