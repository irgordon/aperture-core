<?php
/**
 * Record private object identity and progress.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Storage;

/** Snapshot from a checked handle. */
final readonly class File_Identity {
	/**
	 * Capture a private file observation.
	 *
	 * @param string $root_id Approved root fingerprint.
	 * @param string $key     Generated object key.
	 * @param int    $dev     Device number.
	 * @param int    $ino     Inode number.
	 * @param int    $uid     Owner ID.
	 * @param int    $gid     Group ID.
	 * @param int    $mode    Regular type and permissions.
	 * @param int    $nlink   Link count.
	 * @param int    $size    Observed bytes.
	 * @param int    $mtime   Observed modification time.
	 */
	public function __construct(
		public string $root_id,
		public string $key,
		public int $dev,
		public int $ino,
		public int $uid,
		public int $gid,
		public int $mode,
		public int $nlink,
		public int $size,
		public int $mtime,
	) {}

	/**
	 * Compare invariant fields only.
	 *
	 * @param self $other Observed identity.
	 */
	public function matches( self $other ): bool {
		return $this->root_id === $other->root_id && $this->key === $other->key
			&& $this->dev === $other->dev && $this->ino === $other->ino
			&& $this->uid === $other->uid && $this->gid === $other->gid
			&& $this->mode === $other->mode && 1 === $this->nlink && 1 === $other->nlink;
	}
}
