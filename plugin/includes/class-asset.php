<?php
/**
 * Private proof persistence.
 *
 * @package Aperture
 */

declare(strict_types=1);

namespace Aperture;

defined( 'ABSPATH' ) || exit;

/**
 * Write proofs for one project. The caller supplies prepared JPEGs.
 */
final class Asset {

	/**
	 * Bind every query and file operation to the same project.
	 *
	 * @param \wpdb $db         Site database.
	 * @param int   $session_id Owning project.
	 */
	public function __construct( private \wpdb $db, private int $session_id ) {}

	/**
	 * Append a proof to the project.
	 *
	 * @param array{name:string,bytes:string,width:int,height:int} $proof   Original upload name and prepared image.
	 * @param string                                               $chapter Optional chapter name.
	 * @return int|\WP_Error New asset ID or error.
	 */
	public function create( array $proof, string $chapter = '' ): int|\WP_Error {
		$chapter = self::chapter( $chapter );
		if ( is_wp_error( $chapter ) ) {
			return $chapter;
		}
		return $this->write( null, $proof, $chapter );
	}

	/**
	 * Replace a proof with a new identity at its existing position.
	 *
	 * @param int                                                  $id    Asset being replaced.
	 * @param array{name:string,bytes:string,width:int,height:int} $proof Original upload name and prepared image.
	 * @return int|\WP_Error New asset ID or error.
	 */
	public function replace( int $id, array $proof ): int|\WP_Error {
		return $this->write( $id, $proof );
	}

	/**
	 * Remove a proof from an unpublished gallery.
	 *
	 * @param int $id Asset to remove.
	 * @return int|\WP_Error Removed asset ID or error.
	 */
	public function remove( int $id ): int|\WP_Error {
		return $this->write( $id, null );
	}

	/**
	 * Keep the printable reference exactly as exported, without path or extension.
	 *
	 * @param string $name Original upload name.
	 */
	private static function stem( string $name ): string|\WP_Error {
		$name = wp_basename( $name );
		$dot  = strrpos( $name, '.' );
		$stem = preg_replace( '/^\s+|\s+$/u', '', false === $dot ? $name : substr( $name, 0, $dot ) );
		if ( null === $stem || ! preg_match( '/^[\p{L}\p{M}\p{N}\p{P}\p{S}\p{Zs}]{1,180}$/uD', $stem ) ) {
			return new \WP_Error( 'aperture_invalid_stem', __( 'Use a proof name with 1–180 printable characters before the extension.', 'aperture' ) );
		}
		return $stem;
	}

	/**
	 * Normalize a chapter before matching its saved spelling.
	 *
	 * @param string $chapter Submitted chapter.
	 */
	public static function chapter( string $chapter ): string|\WP_Error {
		$chapter = preg_replace( '/\s+/u', ' ', $chapter );
		if ( null === $chapter || preg_match( '/\p{C}/u', $chapter ) || mb_strlen( trim( $chapter ), 'UTF-8' ) > 100 ) {
			return new \WP_Error( 'aperture_invalid_chapter', __( 'Use a chapter name of up to 100 printable characters.', 'aperture' ) );
		}
		return trim( $chapter );
	}

	/**
	 * Store the new JPEG before locking and clean up according to the commit result.
	 *
	 * @param int|null                                                  $id      Prior asset, if any.
	 * @param array{name:string,bytes:string,width:int,height:int}|null $proof   Prepared proof, absent for removal.
	 * @param string                                                    $chapter Chapter for a new proof.
	 */
	private function write( ?int $id, ?array $proof, string $chapter = '' ): int|\WP_Error {
		if ( ! is_ssl() || ! Database::is_current() || ! current_user_can( 'manage_options' ) || $this->session_id < 1 || ( null !== $id && $id < 1 ) ) {
			return self::failure();
		}

		if ( null === $proof ) {
			return $this->transaction( $id, null );
		}
		if ( ! $this->booked( false ) ) {
			return Session::conflict();
		}
		$stem = self::stem( $proof['name'] );
		if ( is_wp_error( $stem ) ) {
			return $stem;
		}
		if ( $proof['width'] < 1 || $proof['height'] < 1 || '' === $proof['bytes'] ) {
			return self::failure();
		}
		$file = Media::store( $this->session_id, $proof['bytes'] );
		if ( false === $file ) {
			return new \WP_Error( 'aperture_storage', __( 'Could not save the proof. Check the private storage folder.', 'aperture' ) );
		}
		$data = array(
			'file_name'     => $file,
			'original_stem' => $stem,
			'chapter'       => $chapter,
			'width'         => $proof['width'],
			'height'        => $proof['height'],
		);
		return $this->transaction( $id, $data );
	}

	/**
	 * Check before writing a file and again under lock before changing rows.
	 *
	 * @param bool $lock Lock the project inside the transaction.
	 */
	private function booked( bool $lock ): bool {
		$table   = $this->db->prefix . 'aperture_sessions';
		$query   = $lock
			? $this->db->prepare( 'SELECT stage, outcome FROM %i WHERE id = %d FOR UPDATE', $table, $this->session_id )
			: $this->db->prepare( 'SELECT stage, outcome FROM %i WHERE id = %d', $table, $this->session_id );
		$session = $this->db->get_row( $query, ARRAY_A );
		return $session && 'booked' === $session['stage'] && null === $session['outcome'];
	}

	/**
	 * Serialize project writes before reading stems, placement or the old file.
	 *
	 * @param int|null                                                                              $id Existing asset ID.
	 * @param array{file_name:string,original_stem:string,chapter:string,width:int,height:int}|null $data New proof metadata.
	 */
	private function transaction( ?int $id, ?array $data ): int|\WP_Error {
		$committed = false;
		$old       = null;
		$unused    = $data['file_name'] ?? null;
		$started   = false !== $this->db->query( 'START TRANSACTION' );
		try {
			if ( ! $started ) {
				return self::failure();
			}
			if ( ! $this->booked( true ) ) {
				return Session::conflict();
			}

			if ( null !== $id ) {
				$old = $this->delete_row( $id );
				if ( is_wp_error( $old ) ) {
					return $old;
				}
			}
			if ( null !== $data ) {
				$id = $this->insert( $data, $old );
				if ( is_wp_error( $id ) ) {
					return $id;
				}
			}
			$committed = false !== $this->db->query( 'COMMIT' );
			if ( ! $committed || null === $id ) {
				return self::failure();
			}
			$unused = $old['file_name'] ?? null;
			return $id;
		} finally {
			if ( $started && ! $committed ) {
				$this->db->query( 'ROLLBACK' );
			}
			if ( null !== $unused ) {
				Media::remove( $this->session_id, $unused );
			}
		}
	}

	/**
	 * Remove only the requested version while retaining its position for replacement.
	 *
	 * @param int $id Expected asset ID.
	 * @return array{file_name:string,chapter:string,sort_order:string}|\WP_Error
	 */
	private function delete_row( int $id ): array|\WP_Error {
		$table = $this->db->prefix . 'aperture_assets';
		/**
		 * Existing proof placement and private file.
		 *
		 * @var array{file_name:string,chapter:string,sort_order:string}|null $old
		 */
		$old = $this->db->get_row(
			$this->db->prepare( 'SELECT file_name, chapter, sort_order FROM %i WHERE session_id = %d AND id = %d', $table, $this->session_id, $id ),
			ARRAY_A
		);
		if ( ! $old ) {
			return Session::conflict();
		}
		$deleted = $this->db->delete(
			$table,
			array(
				'session_id' => $this->session_id,
				'id'         => $id,
			)
		);
		return 1 === $deleted ? $old : self::failure();
	}

	/**
	 * Compare the remaining active proofs using Unicode rules independent of SQL collation.
	 *
	 * @param array{file_name:string,original_stem:string,chapter:string,width:int,height:int} $data New proof metadata.
	 * @param array{file_name:string,chapter:string,sort_order:string}|null                    $old Replaced proof.
	 */
	private function insert( array $data, ?array $old ): int|\WP_Error {
		$table = $this->db->prefix . 'aperture_assets';
		/**
		 * Current proof labels and positions.
		 *
		 * @var list<array{original_stem:string,chapter:string,sort_order:string}>|null $rows
		 */
		$rows = $this->db->get_results(
			$this->db->prepare( 'SELECT original_stem, chapter, sort_order FROM %i WHERE session_id = %d ORDER BY sort_order, id', $table, $this->session_id ),
			ARRAY_A
		);
		if ( null === $rows || '' !== $this->db->last_error ) {
			return self::failure();
		}

		$stem    = mb_convert_case( $data['original_stem'], MB_CASE_FOLD, 'UTF-8' );
		$chapter = mb_convert_case( $data['chapter'], MB_CASE_FOLD, 'UTF-8' );
		$next    = 10;
		foreach ( $rows as $row ) {
			if ( $stem === mb_convert_case( $row['original_stem'], MB_CASE_FOLD, 'UTF-8' ) ) {
				/* translators: %s: Proof filename without its extension. */
				return new \WP_Error( 'aperture_duplicate_stem', sprintf( __( '%s already exists. Use Replace on its row.', 'aperture' ), $row['original_stem'] ) );
			}
			if ( $chapter === mb_convert_case( $row['chapter'], MB_CASE_FOLD, 'UTF-8' ) ) {
				$data['chapter'] = $row['chapter'];
			}
			$next = (int) $row['sort_order'] + 10;
		}
		$data['session_id'] = $this->session_id;
		$data['chapter']    = $old['chapter'] ?? $data['chapter'];
		$data['sort_order'] = $old['sort_order'] ?? $next;
		$data['created_at'] = gmdate( 'Y-m-d H:i:s' );
		$data['updated_at'] = $data['created_at'];
		$result             = $this->db->insert( $table, $data );
		return 1 === $result && $this->db->insert_id > 0 ? (int) $this->db->insert_id : self::failure();
	}

	/**
	 * Keep database and file details out of admin messages.
	 */
	private static function failure(): \WP_Error {
		return new \WP_Error( 'aperture_asset_failed', __( 'Could not save the proof changes.', 'aperture' ) );
	}
}
