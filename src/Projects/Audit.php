<?php
/**
 * Change receipts.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Projects;

use ApertureCore\WordPress\Database;
use ApertureCore\WordPress\Setup;
use RuntimeException;

/** Append and retrieve studio events. */
final readonly class Audit {
	/**
	 * Bind the actor and request.
	 *
	 * @param Database $db Site session.
	 * @param int      $actor Actor ID.
	 * @param string   $action Action code.
	 * @param string   $request Request ID.
	 * @param string   $digest Input digest.
	 */
	public function __construct(
		private Database $db,
		private int $actor,
		private string $action,
		private string $request,
		private string $digest
	) {}

	/**
	 * Coalesce denied writes per actor and minute.
	 *
	 * @param string $action Fixed event code.
	 */
	public static function denied( string $action ): void {
		$actor = get_current_user_id();
		if ( $actor < 1 || ! in_array( $action, array( 'studio.denied', 'workspace.denied' ), true ) ) {
			return;
		}
		try {
			$db = new Database();
			if ( ! Setup::owner_id( $db ) ) {
				return;
			}
			$digest = hash( 'sha256', $action . ':' . $actor . ':' . intdiv( time(), 60 ) );
			$audit  = new self( $db, $actor, $action, substr( $digest, 0, 32 ), $digest );
			if ( null === $audit->receipt() ) {
				$audit->append( $actor );
			}
		} catch ( RuntimeException ) {
			return;
		}
	}

	/**
	 * Retrieve a matching receipt.
	 *
	 * @return array{subject_id:int,project_id:int,version:int}|null
	 * @throws RuntimeException Changed request.
	 */
	public function receipt(): ?array {
		$rows = $this->db->rows(
			'SELECT action, LOWER(HEX(input_digest)) AS digest, subject_id, project_id, result_version FROM %i WHERE actor_user_id = %d AND request_id = UNHEX(%s)',
			$this->db->prefix . 'audit_events',
			$this->actor,
			$this->request
		);
		if ( ! $rows ) {
			return null;
		}
		$row = $rows[0];
		if ( $row['action'] !== $this->action || $row['digest'] !== $this->digest ) {
			throw new RuntimeException( 'reused' );
		}
		return array(
			'subject_id' => (int) $row['subject_id'],
			'project_id' => (int) $row['project_id'],
			'version'    => (int) $row['result_version'],
		);
	}

	/**
	 * Append an event.
	 *
	 * @param int $subject Affected ID.
	 * @param int $project Optional project.
	 * @param int $version Result version.
	 * @return array{subject_id:int,project_id:int,version:int}
	 * @throws RuntimeException Missing receipt.
	 */
	public function append( int $subject, int $project = 0, int $version = 0 ): array {
		$reason = match ( $this->action ) {
			'studio.denied', 'workspace.denied' => 'access.denied',
			'owner.claimed', 'owner.recovered' => 'owner.confirmed',
			'image.committed', 'studio.updated', 'client.created', 'client.updated', 'project.created', 'project.updated' => 'change.committed',
			'member.assigned', 'member.removed' => 'assignment.changed',
			default => throw new RuntimeException( 'audit' ),
		};
		$written = $this->db->run(
			'INSERT INTO %i (project_id,actor_user_id,action,subject_id,reason,request_id,input_digest,result_version,created_at)
			 VALUES (NULLIF(%d,0),%d,%s,%d,%s,UNHEX(%s),UNHEX(%s),NULLIF(%d,0),UTC_TIMESTAMP())',
			$this->db->prefix . 'audit_events',
			$project,
			$this->actor,
			$this->action,
			$subject,
			$reason,
			$this->request,
			$this->digest,
			$version
		);
		if ( 1 !== $written ) {
			throw new RuntimeException( 'audit' );
		}
		return array(
			'subject_id' => $subject,
			'project_id' => $project,
			'version'    => $version,
		);
	}
}
