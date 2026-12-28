<?php
/**
 * Studio records.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Projects;

use ApertureCore\WordPress\Database;
use ApertureCore\WordPress\Setup;
use ApertureCore\WordPress\Schema;
use RuntimeException;
use Throwable;

/** Save authorized studio changes. */
final readonly class Records {
	/**
	 * Bind the site session.
	 *
	 * @param Database $db Site session.
	 */
	public function __construct( private Database $db ) {}

	/**
	 * Save a change and its receipt.
	 *
	 * @param Change $change Submitted operation.
	 * @return array{subject_id:int,project_id:int,version:int,replayed:bool}
	 * @throws Throwable Change failed.
	 */
	public function save( Change $change ): array {
		$this->db->acquire();
		try {
			Schema::require_current( $this->db );
			$this->db->run( 'START TRANSACTION' );
			$result = $this->apply( $change );
			$this->db->run( 'COMMIT' );
			return $result;
		} catch ( Throwable $failure ) {
			$this->db->run( 'ROLLBACK' );
			throw $failure;
		} finally {
			$this->db->release();
		}
	}

	/**
	 * Dispatch under the writer lock.
	 *
	 * @param Change $change Submitted operation.
	 * @return array{subject_id:int,project_id:int,version:int,replayed:bool}
	 * @throws RuntimeException Unauthorized change.
	 */
	private function apply( Change $change ): array {
		$actor  = get_current_user_id();
		$access = Setup::access();
		if ( ! $change->allowed( $access ) ) {
			throw new RuntimeException( 'denied' );
		}
		$audit = new Audit( $this->db, $actor, $change->action, $change->request, $change->digest() );
		if ( 'owner.recovered' === $change->action ) {
			if ( ! Setup::can_recover() ) {
				throw new RuntimeException( 'denied' );
			}
			$receipt = $audit->receipt();
			return ( $receipt ?? $audit->append( $actor ) ) + array( 'replayed' => null !== $receipt );
		}

		$client  = $this->parent_version( 'clients', $change->data['client_id'] ?? null );
		$project = $this->parent_version( 'projects', $change->data['project_id'] ?? null );
		$receipt = $audit->receipt();
		if ( null !== $receipt ) {
			return $receipt + array( 'replayed' => true );
		}
		if ( 'client.updated' === $change->action ) {
			$change->check_version( $client );
		}
		if ( '' !== $project ) {
			$change->check_version( $project );
		}
		return $this->write( $change, $audit ) + array( 'replayed' => false );
	}

	/**
	 * Lock an existing parent.
	 *
	 * @param string      $table Parent table.
	 * @param string|null $id Record ID.
	 * @throws RuntimeException Missing parent.
	 */
	private function parent_version( string $table, ?string $id ): string {
		if ( null === $id ) {
			return '';
		}
		$rows = $this->db->rows( 'SELECT version FROM %i WHERE id = %d FOR UPDATE', $this->db->prefix . $table, $id );
		if ( ! $rows && 'clients' === $table ) {
			$invalid = new FieldError( 'client_id' );
			throw $invalid;
		}
		if ( ! $rows ) {
			throw new RuntimeException( 'missing' );
		}
		return $rows[0]['version'];
	}

	/**
	 * Write a client, draft or assignment.
	 *
	 * @param Change $change Validated fields.
	 * @param Audit  $audit Request receipt.
	 * @return array{subject_id:int,project_id:int,version:int}
	 * @throws RuntimeException Invalid change.
	 */
	private function write( Change $change, Audit $audit ): array {
		$data     = $change->data;
		$version  = (int) ( $data['version'] ?? 0 ) + 1;
		$client   = (int) ( $data['client_id'] ?? 0 );
		$project  = (int) ( $data['project_id'] ?? 0 );
		$user     = (int) ( $data['user_id'] ?? 0 );
		$clients  = $this->db->prefix . 'clients';
		$projects = $this->db->prefix . 'projects';
		$members  = $this->db->prefix . 'project_members';

		switch ( $change->action ) {
			case 'client.created':
				$this->db->change(
					'INSERT INTO %i (name,email,version,created_at,updated_at) VALUES (%s,%s,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())',
					$clients,
					$data['name'],
					$data['email']
				);
				return $audit->append( $this->db->insert_id, 0, 1 );
			case 'client.updated':
				$this->db->change(
					'UPDATE %i SET name=%s,email=%s,version=version+1,updated_at=UTC_TIMESTAMP() WHERE id=%d',
					$clients,
					$data['name'],
					$data['email'],
					$client
				);
				return $audit->append( $client, 0, $version );
			case 'project.created':
				$this->db->change(
					"INSERT INTO %i (client_id,title,lifecycle,version,created_at,updated_at) VALUES (%d,%s,'draft',1,UTC_TIMESTAMP(),UTC_TIMESTAMP())",
					$projects,
					$client,
					$data['title']
				);
				$project = $this->db->insert_id;
				return $audit->append( $project, $project, 1 );
			case 'project.updated':
				$this->db->change(
					'UPDATE %i SET client_id=%d,title=%s,version=version+1,updated_at=UTC_TIMESTAMP() WHERE id=%d',
					$projects,
					$client,
					$data['title'],
					$project
				);
				return $audit->append( $project, $project, $version );
			case 'member.assigned':
				if ( get_current_user_id() === $user || ! get_userdata( $user ) || ! user_can( $user, 'aperture_manage_projects' ) ) {
					throw new RuntimeException( 'member' );
				}
				$this->db->change(
					'INSERT INTO %i (project_id,user_id,created_at) VALUES (%d,%d,UTC_TIMESTAMP())',
					$members,
					$project,
					$user
				);
				break;
			case 'member.removed':
				$this->db->change( 'DELETE FROM %i WHERE project_id=%d AND user_id=%d', $members, $project, $user );
				break;
			default:
				throw new RuntimeException( 'input' );
		}
		$this->db->change( 'UPDATE %i SET version=version+1,updated_at=UTC_TIMESTAMP() WHERE id=%d', $projects, $project );
		return $audit->append( $user, $project, $version );
	}
}
