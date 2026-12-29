<?php
/**
 * Persist private transfers on the studio connection.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Upload;

use ApertureCore\Storage\File_Identity;
use ApertureCore\WordPress\Database;
use ApertureCore\WordPress\Schema;
use ApertureCore\WordPress\Setup;
use RuntimeException;

/** Coordinate a confirmed file prefix with its schema 2 cursor. */
final class Sessions {
	/**
	 * Session table name.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * Bind the active studio.
	 *
	 * @param Database $db Site connection.
	 * @param Host     $host Reviewed local storage.
	 */
	public function __construct( private Database $db, private Host $host ) {
		$this->table = $db->prefix . 'upload_sessions';
	}

	/**
	 * Resolve the actual client and membership on each request.
	 *
	 * @param int $id Project number.
	 * @return array{client:int,member:int,owner:bool}
	 * @throws RuntimeException Inaccessible project.
	 */
	private function project( int $id ): array {
		$access = Setup::access();
		$row    = $this->db->rows(
			"SELECT c.id AS client,m.id AS member FROM %i p JOIN %i c ON c.id=p.client_id LEFT JOIN %i m ON m.project_id=p.id AND m.user_id=%d WHERE p.id=%d AND p.lifecycle='draft'",
			$this->db->prefix . 'projects',
			$this->db->prefix . 'clients',
			$this->db->prefix . 'project_members',
			get_current_user_id(),
			$id
		)[0] ?? null;
		if ( ! $row || ! $access->can_prepare( ! empty( $row['member'] ) ) ) {
			throw new RuntimeException( 'not_found' );
		}
		return array(
			'client' => (int) $row['client'],
			'member' => $access->is_owner() ? 0 : (int) $row['member'],
			'owner'  => $access->is_owner(),
		);
	}

	/**
	 * Resolve a transfer and recheck its binding.
	 *
	 * @param string $ref Upload reference.
	 * @param bool   $oversight Permit owner inspection or cancellation.
	 * @return array<string,string>
	 * @throws RuntimeException Unknown or inaccessible transfer.
	 */
	private function load( string $ref, bool $oversight = false ): array {
		$row = $this->db->rows(
			'SELECT id,project_id,client_id,uploader_id,membership_id,display_name,total_bytes,chunk_bytes,next_index,state,validation_step,validation_attempts,expires_at,sealed_device,sealed_inode,sealed_bytes,sealed_mtime,reserved_bytes,LOWER(HEX(root_id)) AS binding,LOWER(HEX(storage_key)) AS object_key,LOWER(HEX(chunk_digests)) AS digests FROM %i WHERE upload_ref=UNHEX(%s)',
			$this->table,
			$ref
		)[0] ?? null;
		if ( ! $row ) {
			throw new RuntimeException( 'not_found' );
		}
		$project = $this->project( (int) $row['project_id'] );
		if ( ! ( $oversight && $project['owner'] ) &&
			( get_current_user_id() !== (int) $row['uploader_id'] || (int) $row['membership_id'] !== $project['member'] || (int) $row['client_id'] !== $project['client'] ) ) {
			throw new RuntimeException( 'not_found' );
		}
		if ( $row['binding'] !== $this->host->root || '' === $row['sealed_device'] || '' === $row['sealed_inode'] ) {
			throw new RuntimeException( 'blocked' );
		}
		return $row;
	}

	/**
	 * Restore the immutable plan.
	 *
	 * @param array<string,string> $row Stored state.
	 */
	private static function rules( array $row ): Session_Rules {
		$plan = Chunk_Plan::parse( (int) $row['total_bytes'], (int) $row['chunk_bytes'], str_split( $row['digests'], 64 ), Chunk_Plan::MAX_BYTES, Chunk_Plan::MAX_CHUNK_BYTES );
		return new Session_Rules( $plan, (int) $row['next_index'], $row['state'], '' === $row['validation_step'] ? null : $row['validation_step'], (int) $row['validation_attempts'], (int) strtotime( $row['expires_at'] . ' UTC' ) );
	}

	/**
	 * Return only authorized progress. Never start work from a read.
	 *
	 * @param string $ref Transfer identifier.
	 * @param bool   $manifest Include hashes only in an authorized status read.
	 * @return array<string,mixed>
	 */
	public function status( string $ref, bool $manifest = false ): array {
		$row   = $this->load( $ref, true );
		$rules = self::rules( $row );
		$data  = array(
			'ref'                 => $ref,
			'project'             => (int) $row['project_id'],
			'state'               => 'expire' === $rules->terminal_action( time() ) ? 'expired' : $rules->state,
			'expires_at'          => $rules->expires_at,
			'next_index'          => $rules->next_index,
			'accepted_bytes'      => $rules->plan->accepted_bytes( $rules->next_index ),
			'total_bytes'         => $rules->plan->total_bytes,
			'chunk_bytes'         => $rules->plan->chunk_bytes,
			'validation_step'     => $rules->validation_step,
			'validation_attempts' => $rules->validation_attempts,
		);
		if ( $manifest && get_current_user_id() === (int) $row['uploader_id'] && in_array( $data['state'], array( 'receiving', 'validating' ), true ) ) {
			$this->load( $ref );
			$data['digests'] = str_split( $row['digests'], 64 );
		}
		return $data;
	}

	/**
	 * Reserve the full job while the site writer is held.
	 *
	 * @param int $project Project number.
	 * @param int $bytes New reservation.
	 * @throws RuntimeException Capacity exceeded.
	 */
	private function capacity( int $project, int $bytes ): bool {
		$usage     = $this->db->rows(
			'SELECT COALESCE(SUM(reserved_bytes),0) AS held,COUNT(CASE WHEN project_id=%d AND reserved_bytes>0 THEN 1 END) AS slots,(SELECT COUNT(*) FROM %i WHERE project_id=%d) AS images,(SELECT COALESCE(SUM(byte_count),0) FROM %i) AS used FROM %i',
			$project,
			$this->db->prefix . 'images',
			$project,
			$this->db->prefix . 'variants',
			$this->table
		)[0];
		$pending   = (int) $usage['held'] + $bytes;
		$total     = $pending + (int) $usage['used'];
		$available = $this->host->local->available();
		if ( (int) $usage['slots'] + (int) $usage['images'] >= 2000 || $total >= $this->host->quota * 0.95 || $available < $pending + $this->host->scratch ) {
			throw new RuntimeException( 'quota' );
		}
		return $total >= $this->host->quota * 0.8;
	}

	/**
	 * Reserve once before exclusive creation. Never adopt an unknown object.
	 *
	 * @param int                    $project Draft number.
	 * @param array<array-key,mixed> $input JSON fields.
	 * @return array<string,mixed>
	 * @throws RuntimeException Invalid or conflicting request.
	 * @throws \ApertureCore\Storage\Storage_Error Private creation failed.
	 */
	public function start( int $project, array $input ): array {
		$meta = Request_Fields::creation_metadata( $input['request_id'] ?? null, $input['display_name'] ?? null );
		if ( ! preg_match( '/\.jpe?g$/D', $meta['display_name'] ) ) {
			throw new RuntimeException( 'input' );
		}
		$plan  = Chunk_Plan::parse( $input['total_bytes'] ?? null, $input['chunk_bytes'] ?? null, $input['digests'] ?? null, $this->host->file, $this->host->chunk );
		$actor = get_current_user_id();
		$this->db->acquire();
		try {
			Schema::require_current( $this->db );
			$binding = $this->project( $project );
			$ref     = $this->db->rows( 'SELECT LOWER(HEX(upload_ref)) AS ref FROM %i WHERE uploader_id=%d AND request_id=UNHEX(%s)', $this->table, $actor, $meta['request_id'] )[0]['ref'] ?? null;
			if ( null !== $ref ) {
				$row = $this->load( $ref );
				if ( $project !== (int) $row['project_id'] || $meta['display_name'] !== $row['display_name'] || ! $plan->same_as( self::rules( $row )->plan ) ) {
					throw new RuntimeException( 'conflict' );
				}
				return $this->status( $ref );
			}
			$warning = $this->capacity( $project, $plan->total_bytes );
			$ref     = bin2hex( random_bytes( 16 ) );
			$key     = bin2hex( random_bytes( 32 ) );
			$this->db->require_lock();
			$this->db->change(
				"INSERT INTO %i (upload_ref,request_id,project_id,client_id,uploader_id,membership_id,root_id,storage_key,display_name,total_bytes,chunk_bytes,chunk_digests,next_index,reserved_bytes,state,expires_at,validation_attempts) VALUES (UNHEX(%s),UNHEX(%s),%d,%d,%d,NULLIF(%d,0),UNHEX(%s),UNHEX(%s),%s,%d,%d,UNHEX(%s),0,%d,'receiving',%s,0)",
				$this->table,
				$ref,
				$meta['request_id'],
				$project,
				$binding['client'],
				$actor,
				$binding['member'],
				$this->host->root,
				$key,
				$meta['display_name'],
				$plan->total_bytes,
				$plan->chunk_bytes,
				bin2hex( implode( '', $plan->digests ) ),
				$plan->total_bytes,
				gmdate( 'Y-m-d H:i:s', Session_Rules::deadline( time() ) )
			);
			try {
				$file = $this->host->local->create( $key );
			} catch ( \ApertureCore\Storage\Storage_Error $error ) {
				$this->db->require_lock();
				$this->db->change(
					"DELETE FROM %i WHERE upload_ref=UNHEX(%s) AND storage_key=UNHEX(%s) AND state='receiving' AND next_index=0 AND sealed_device IS NULL AND sealed_inode IS NULL",
					$this->table,
					$ref,
					$key
				);
				throw $error;
			}
			$this->db->require_lock();
			$this->db->change( 'UPDATE %i SET sealed_device=%d,sealed_inode=%d WHERE upload_ref=UNHEX(%s) AND sealed_inode IS NULL', $this->table, $file->dev, $file->ino, $ref );
			return $this->status( $ref ) + array( 'warning' => $warning );
		} finally {
			$this->db->release();
		}
	}

	/**
	 * Serialize all recovery and mutation through the durable confirmation.
	 *
	 * @param string   $ref Transfer reference.
	 * @param int|null $index Chunk index or null to seal or cancel.
	 * @param string   $body Raw chunk or empty.
	 * @param bool     $cancel Cancel instead of sealing.
	 * @return array<string,mixed>
	 * @throws RuntimeException Invalid transfer.
	 */
	public function update( string $ref, ?int $index, string $body, bool $cancel ): array {
		$this->load( $ref, $cancel );
		$lock = hash( 'sha256', $this->table . ':' . $ref );
		if ( '1' !== ( $this->db->rows( 'SELECT GET_LOCK(%s,0) AS held', $lock )[0]['held'] ?? '' ) ) {
			throw new RuntimeException( 'busy' );
		}
		try {
			$row   = $this->load( $ref, $cancel );
			$rules = self::rules( $row );
			if ( $cancel ) {
				$this->cancel( $ref, $row, $rules );
				return $this->status( $ref );
			}
			$plan   = $rules->plan;
			$ready  = $plan->chunk_bytes <= $this->host->chunk && $plan->total_bytes <= $this->host->file;
			$digest = hash( 'sha256', $body, true );
			$action = null === $index
				? $rules->completion( Request_Fields::completion( 'seal', 0 ), time(), false, $ready )['action']
				: $rules->chunk( $index, strlen( $body ), $digest, time(), $ready );
			if ( 'replay' === $action ) {
				return $this->status( $ref );
			}
			if ( ! in_array( $action, array( 'append', 'seal' ), true ) ) {
				throw new RuntimeException( $action );
			}
			$file = $this->recover( $row, $rules );
			if ( null !== $index ) {
				$file = $this->host->local->append_body( $file, $body );
			}
			$this->db->acquire();
			try {
				Schema::require_current( $this->db );
				$current = $this->load( $ref );
				$this->db->require_lock();
				if ( $current !== $row || '1' !== ( $this->db->rows( 'SELECT IS_USED_LOCK(%s)=CONNECTION_ID() AS held', $lock )[0]['held'] ?? '' ) ) {
					throw new RuntimeException( 'conflict' );
				}
				$next = null === $index ? $rules->after_success( 'seal', time() ) : $rules->after_chunk( $index, strlen( $body ), $digest, time() );
				$this->db->change(
					"UPDATE %i SET next_index=%d,state=%s,expires_at=%s,validation_step=NULLIF(%s,''),sealed_bytes=%d,sealed_mtime=%s WHERE id=%d AND state='receiving' AND next_index=%d AND expires_at>UTC_TIMESTAMP()",
					$this->table,
					$next->next_index,
					$next->state,
					gmdate( 'Y-m-d H:i:s', $next->expires_at ),
					$next->validation_step ?? '',
					$file->size,
					gmdate( 'Y-m-d H:i:s', $file->mtime ),
					(int) $row['id'],
					$rules->next_index
				);
			} finally {
				$this->db->release();
			}
			return $this->status( $ref );
		} finally {
			$this->db->run( 'SELECT RELEASE_LOCK(%s)', $lock );
		}
	}

	/**
	 * Verify any unexpected tail against the fresh cursor before truncation.
	 *
	 * @param array<string,string> $row Locked session.
	 * @param Session_Rules        $rules Confirmed progress.
	 * @throws RuntimeException Identity or length changed.
	 */
	private function recover( array $row, Session_Rules $rules ): File_Identity {
		$file   = $this->host->local->inspect( $row['object_key'] );
		$offset = $rules->plan->accepted_bytes( $rules->next_index );
		if ( $file->ino !== (int) $row['sealed_inode'] || $file->dev !== (int) $row['sealed_device'] || $file->size < $offset ) {
			throw new RuntimeException( 'blocked' );
		}
		if ( $file->size === $offset && ( 0 === $offset || gmdate( 'Y-m-d H:i:s', $file->mtime ) === $row['sealed_mtime'] ) ) {
			return $file;
		}
		$prefix = array();
		for ( $i = 0; $i < $rules->next_index; ++$i ) {
			$prefix[] = array(
				'length' => $rules->plan->length( $i ),
				'hash'   => $rules->plan->digests[ $i ],
			);
		}
		return $this->host->local->reconcile( $file->key, $file, $offset, $prefix );
	}

	/**
	 * Persist a terminal decision before reclaiming any storage.
	 *
	 * @param string               $ref Upload reference.
	 * @param array<string,string> $row Locked session.
	 * @param Session_Rules        $rules Current rules.
	 * @throws RuntimeException Closed session or uncertain removal.
	 * @throws \ApertureCore\Storage\Storage_Error Failed private removal.
	 */
	private function cancel( string $ref, array $row, Session_Rules $rules ): void {
		$this->db->acquire();
		try {
			$this->load( $ref, true );
			$this->db->require_lock();
			$action = in_array( $rules->state, array( 'expired', 'rejected' ), true ) ? 'replay' : $rules->cancellation( time() );
			$state  = match ( $action ) {
				'cancel' => 'cancelled',
				'replay' => $rules->state,
				'expire' => 'expired',
				'reject_exhausted' => 'rejected',
				default => throw new RuntimeException( 'closed' ),
			};
			$id = (int) $row['id'];
			if ( 'replay' !== $action ) {
				$this->db->change( 'UPDATE %i SET state=%s,validation_step=NULL,validation_attempts=0 WHERE id=%d AND state IN (\'receiving\',\'validating\')', $this->table, $state, $id );
			}
			if ( '0' === $row['reserved_bytes'] ) {
				return;
			}
			$eligible = function () use ( $id ): bool {
				$this->db->require_lock();
				return (bool) $this->db->rows(
					"SELECT s.id FROM %i s WHERE s.id=%d AND s.state IN ('cancelled','expired','rejected') AND NOT EXISTS (SELECT 1 FROM %i v WHERE v.storage_key=s.storage_key) AND NOT EXISTS (SELECT 1 FROM %i i WHERE i.source_session_id=s.id)",
					$this->table,
					$id,
					$this->db->prefix . 'variants',
					$this->db->prefix . 'images'
				);
			};
			try {
				$file = $this->host->local->inspect( $row['object_key'] );
				if ( $file->ino !== (int) $row['sealed_inode'] || $file->dev !== (int) $row['sealed_device'] ) {
					throw new RuntimeException( 'blocked' );
				}
				$this->host->local->delete_uncommitted( $file->key, $file, $eligible );
			} catch ( \ApertureCore\Storage\Storage_Error $error ) {
				if ( 'not_found' !== $error->getMessage() || ! $eligible() ) {
					throw $error;
				}
			}
			$this->db->change( 'UPDATE %i SET reserved_bytes=0,cleaned_at=UTC_TIMESTAMP() WHERE id=%d AND reserved_bytes>0', $this->table, $id );
		} finally {
			$this->db->release();
		}
	}
}
