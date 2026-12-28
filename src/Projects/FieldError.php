<?php
/**
 * Invalid command field.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Projects;

use RuntimeException;

/** Identify the field without carrying its value. */
final class FieldError extends RuntimeException {
	/**
	 * Record the rejected field.
	 *
	 * @param string $field Field name.
	 */
	public function __construct( public readonly string $field ) {
		parent::__construct( 'input' );
	}
}
