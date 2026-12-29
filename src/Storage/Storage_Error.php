<?php
/**
 * Report redacted storage failures.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Storage;

use RuntimeException;

/** Identify a failure without disclosing object details. */
final class Storage_Error extends RuntimeException {
	/**
	 * Report a fixed reason.
	 *
	 * @param string $reason Storage failure.
	 */
	public function __construct( string $reason ) {
		parent::__construct(
			match ( $reason ) {
				'root_missing', 'root_unapproved', 'root_changed', 'root_unsafe', 'root_unwritable',
				'invalid_key', 'not_found', 'already_exists', 'busy', 'identity_mismatch',
				'offset_mismatch', 'write_uncertain', 'delete_blocked' => $reason,
				default => 'io_failure',
			}
		);
	}
}
