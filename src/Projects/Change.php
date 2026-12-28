<?php
/**
 * Studio change validation.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Projects;

use RuntimeException;

/** Validated input for one studio change. */
final readonly class Change {
	private const FIELDS = array(
		'client.created'  => array( 'name', 'email' ),
		'client.updated'  => array( 'client_id', 'version', 'name', 'email' ),
		'project.created' => array( 'client_id', 'title' ),
		'project.updated' => array( 'project_id', 'version', 'client_id', 'title' ),
		'member.assigned' => array( 'project_id', 'version', 'user_id' ),
		'member.removed'  => array( 'project_id', 'version', 'user_id' ),
		'owner.recovered' => array(),
	);

	/**
	 * Store normalized fields.
	 *
	 * @param string               $action Operation.
	 * @param string               $request Request ID.
	 * @param array<string,string> $data Accepted fields.
	 */
	private function __construct(
		public string $action,
		public string $request,
		public array $data
	) {}

	/**
	 * Validate a form submission.
	 *
	 * @param array<string,mixed> $input Form fields.
	 * @throws RuntimeException Invalid input.
	 */
	public static function parse( array $input ): self {
		$action  = $input['operation'] ?? null;
		$request = $input['request_id'] ?? null;
		if ( ! is_string( $action ) || ! isset( self::FIELDS[ $action ] ) || ! is_string( $request ) || ! preg_match( '/^[a-f0-9]{32}$/D', $request ) ) {
			throw new RuntimeException( 'input' );
		}
		$data = array();
		foreach ( self::FIELDS[ $action ] as $field ) {
			$value = $input[ $field ] ?? null;
			if ( ! is_string( $value ) ) {
				$invalid = new FieldError( $field );
				throw $invalid;
			}
			if ( in_array( $field, array( 'name', 'title' ), true ) ) {
				$value = trim( $value, ' ' );
			}
			$valid = match ( $field ) {
				'name', 'title' => 1 === preg_match( '/^[^<>\p{Cc}]{1,191}$/uD', $value ),
				'email' => strlen( $value ) <= 254 && ! preg_match( '/[[:cntrl:]]/', $value ) && false !== filter_var( $value, FILTER_VALIDATE_EMAIL ),
				default => (int) $value > 0 && (string) (int) $value === $value,
			};
			if ( ! $valid ) {
				$invalid = new FieldError( $field );
				throw $invalid;
			}
			$data[ $field ] = $value;
		}
		return new self( $action, $request, $data );
	}

	/**
	 * Check the required grants.
	 *
	 * @param Access $access Current permissions.
	 */
	public function allowed( Access $access ): bool {
		return $access->can_manage_projects()
			&& ( ! str_starts_with( $this->action, 'member.' ) || $access->can_manage_settings() );
	}

	/** Fingerprint the normalized change. */
	public function digest(): string {
		return hash( 'sha256', $this->action . ':' . http_build_query( $this->data, '', '&', PHP_QUERY_RFC3986 ) );
	}

	/**
	 * Reject stale edits.
	 *
	 * @param string $current Stored version.
	 * @throws RuntimeException Stale change.
	 */
	public function check_version( string $current ): void {
		if ( ( $this->data['version'] ?? null ) !== $current ) {
			throw new RuntimeException( 'stale' );
		}
	}
}
