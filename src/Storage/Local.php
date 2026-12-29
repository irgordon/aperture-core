<?php
/**
 * Store private originals on a verified local volume.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Storage;

use Closure;
use DirectoryIterator;
use Throwable;

/**
 * Operate only on a reviewed private local filesystem.
 *
 * @phpstan-import-type Approval from Provider
 * @phpstan-type Host array{site:string,revision:string,uid:int,group:?int,core:string,content:string,uploads:string,served:list<string>,trusted:bool}
 */
final class Local implements Provider {
	/**
	 * Bind owner approval and a fresh service-account and mapping review.
	 *
	 * @param array   $approval Owner-approved identity.
	 * @param Closure $host     Current host evidence.
	 * @phpstan-param Approval $approval
	 * @phpstan-param Closure():Host $host
	 */
	public function __construct(
		private readonly array $approval,
		private readonly Closure $host,
	) {}

	/**
	 * Contain native diagnostics without changing application error handling.
	 *
	 * @template T
	 * @param callable():T $operation Native operation.
	 * @return T
	 * @throws Storage_Error Unsafe or failed operation.
	 */
	private static function native( callable $operation ) {
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- ADR 0014 filesystem warnings disclose paths. Restore the handler in finally.
		set_error_handler( static fn(): bool => true, E_WARNING | E_NOTICE );
		try {
			return $operation();
		} catch ( Storage_Error $error ) {
			throw $error;
		} catch ( Throwable ) {
			throw new Storage_Error( 'io_failure' );
		} finally {
			restore_error_handler();
		}
	}

	/**
	 * Resolve a preprovisioned local directory.
	 *
	 * @throws Storage_Error Missing configuration.
	 */
	private static function root(): string {
		$root = defined( 'APERTURE_PRIVATE_ROOT' ) ? constant( 'APERTURE_PRIVATE_ROOT' ) : null;
		if ( ! is_string( $root ) || '' === $root ) {
			throw new Storage_Error( 'root_missing' );
		}
		if ( ! str_starts_with( $root, '/' ) || '/' === $root || str_contains( $root, "\0" ) ) {
			throw new Storage_Error( 'root_unsafe' );
		}
		return $root;
	}

	/**
	 * Validate the current host against owner approval.
	 *
	 * @param array $approval Validated site and host binding.
	 * @phpstan-param Approval $approval
	 * @throws Storage_Error Unapproved host.
	 */
	public function verify_root( array $approval ): void {
		$host = ( $this->host )();
		if ( $approval !== $this->approval || ! $host['trusted'] || ! $host['served']
			|| ( function_exists( 'posix_geteuid' ) && posix_geteuid() !== $host['uid'] )
			|| '' === $host['site'] || '' === $host['revision'] || 0 >= $host['uid']
			|| $host['site'] !== $approval['site'] || $host['revision'] !== $approval['revision']
			|| $host['uid'] !== $approval['uid'] || $host['group'] !== $approval['group']
			|| ( null !== $host['group'] && 0 >= $host['group'] ) ) {
			throw new Storage_Error( 'root_unapproved' );
		}
		self::native( fn() => $this->check_location( $host ) );
	}

	/**
	 * Refuse untrusted ancestors and overlap with any served tree.
	 *
	 * @param array $host Current environment.
	 * @phpstan-param Host $host
	 * @throws Storage_Error Unverified location.
	 */
	private function check_location( array $host ): void {
		clearstatcache( true );
		$root = self::root();
		$real = realpath( $root );
		if ( false === $real ) {
			throw new Storage_Error( 'root_missing' );
		}
		if ( $real !== $root || hash( 'sha256', $real ) !== $this->approval['root_id'] ) {
			throw new Storage_Error( 'root_changed' );
		}
		$trees = array_merge( $host['served'], array( $host['core'], $host['content'], $host['uploads'] ) );
		if ( defined( 'ABSPATH' ) ) {
			$trees[] = ABSPATH;
		}
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$trees[] = WP_CONTENT_DIR;
		}
		foreach ( $trees as $tree ) {
			if ( ! is_string( $tree ) || ! str_starts_with( $tree, '/' ) || str_contains( $tree, "\0" ) ) {
				throw new Storage_Error( 'root_unsafe' );
			}
			$target = realpath( $tree );
			if ( false === $target ) {
				throw new Storage_Error( 'root_unsafe' );
			}
			foreach ( array( $tree, $target ) as $location ) {
				$prefix = rtrim( $location, '/' ) . '/';
				if ( str_starts_with( $real . '/', $prefix ) || str_starts_with( $prefix, $real . '/' ) ) {
					throw new Storage_Error( 'root_unsafe' );
				}
			}
		}
		for ( $parent = dirname( $real ); ; $parent = dirname( $parent ) ) {
			$info = lstat( $parent );
			if ( ! $info || ! in_array( $info['uid'], array( 0, $host['uid'] ), true )
				|| 0040000 !== ( $info['mode'] & 0170022 ) ) {
				throw new Storage_Error( 'root_unsafe' );
			}
			if ( '/' === $parent ) {
				break;
			}
		}
		$stat = lstat( $real );
		if ( ! $stat || $stat['dev'] !== $this->approval['dev'] || $stat['ino'] !== $this->approval['ino'] ) {
			throw new Storage_Error( 'root_changed' );
		}
		if ( $stat['uid'] !== $host['uid'] || ( null !== $host['group'] && $stat['gid'] !== $host['group'] ) ) {
			throw new Storage_Error( 'root_unsafe' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- ADR 0014 checks the local worker's effective access.
		if ( ! is_writable( $real ) || ! is_readable( $real ) || ! is_executable( $real ) ) {
			throw new Storage_Error( 'root_unwritable' );
		}
		if ( ( null === $host['group'] ? 0040700 : 0040750 ) !== $stat['mode'] ) {
			throw new Storage_Error( 'root_unsafe' );
		}
	}

	/**
	 * Require one server-generated key component.
	 *
	 * @param string $key Object key.
	 * @throws Storage_Error Malformed key.
	 */
	private function path( string $key ): string {
		if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $key ) ) {
			throw new Storage_Error( 'invalid_key' );
		}
		$this->verify_root( $this->approval );
		return self::root() . '/' . $key;
	}

	/**
	 * Reject aliases before opening and recheck against the locked handle.
	 *
	 * @param string                $key  Object key.
	 * @param array<int|string,int> $stat Native metadata.
	 * @throws Storage_Error Foreign object.
	 */
	private function identity( string $key, array $stat ): File_Identity {
		$group = $this->approval['group'];
		if ( $stat['uid'] !== $this->approval['uid'] || ( null !== $group && $stat['gid'] !== $group )
			|| ( null === $group ? 0100600 : 0100640 ) !== $stat['mode'] || 1 !== $stat['nlink']
			|| $stat['dev'] !== $this->approval['dev'] ) {
			throw new Storage_Error( 'identity_mismatch' );
		}
		return new File_Identity(
			$this->approval['root_id'],
			$key,
			$stat['dev'],
			$stat['ino'],
			$stat['uid'],
			$stat['gid'],
			$stat['mode'],
			$stat['nlink'],
			$stat['size'],
			$stat['mtime']
		);
	}

	/**
	 * Confirm the directory entry still identifies the locked object.
	 *
	 * @param resource           $handle File under lock.
	 * @param string             $key    Object key.
	 * @param File_Identity|null $saved  Prior observation.
	 * @throws Storage_Error Missing or substituted file.
	 */
	private function snapshot( $handle, string $key, ?File_Identity $saved ): File_Identity {
		clearstatcache( true );
		$stat = fstat( $handle );
		$link = lstat( self::root() . '/' . $key );
		if ( ! $stat || ! $link ) {
			throw new Storage_Error( 'identity_mismatch' );
		}
		$file = $this->identity( $key, $stat );
		if ( ! $file->matches( $this->identity( $key, $link ) ) || ( $saved && ! $file->matches( $saved ) ) ) {
			throw new Storage_Error( 'identity_mismatch' );
		}
		return $file;
	}

	/**
	 * Distinguish a missing key from an unreadable entry.
	 *
	 * @param string $key Object key.
	 * @throws Storage_Error Failed inspection.
	 */
	private static function absent( string $key ): void {
		foreach ( new DirectoryIterator( self::root() ) as $entry ) {
			if ( $entry->getFilename() === $key ) {
				throw new Storage_Error( 'io_failure' );
			}
		}
	}

	/**
	 * Hold one checked handle through an entire operation.
	 *
	 * @template T
	 * @param string                             $key       Object key.
	 * @param File_Identity|null                 $saved     Structural identity.
	 * @param string                             $mode      Native open mode.
	 * @param callable(resource,File_Identity):T $operation Locked work.
	 * @param callable|null                      $missing   Confirmed absence.
	 * @phpstan-param (callable():T)|null $missing
	 * @return T
	 * @throws Storage_Error Failed or contended operation.
	 */
	private function locked( string $key, ?File_Identity $saved, string $mode, callable $operation, ?callable $missing = null ) {
		$path   = $this->path( $key );
		$before = self::native( static fn() => lstat( $path ) );
		if ( 'x+b' === $mode ) {
			if ( $before ) {
				throw new Storage_Error( 'already_exists' );
			}
		} elseif ( $before ) {
			$prior = $this->identity( $key, $before );
			if ( $saved && ! $prior->matches( $saved ) ) {
				throw new Storage_Error( 'identity_mismatch' );
			}
			$saved = $prior;
		} else {
			self::native( static fn() => self::absent( $key ) );
			if ( null !== $missing ) {
				return $missing();
			}
			throw new Storage_Error( 'not_found' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- ADR 0014 requires exclusive creation or non-truncating reopen.
		$handle = self::native( static fn() => fopen( $path, $mode ) );
		if ( ! $handle ) {
			throw new Storage_Error( 'io_failure' );
		}
		try {
			if ( ! self::native( static fn() => flock( $handle, LOCK_EX | LOCK_NB ) ) ) {
				throw new Storage_Error( 'busy' );
			}
			if ( 'x+b' === $mode ) {
				$bits = null === $this->approval['group'] ? 0600 : 0640;
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- ADR 0014 requires explicit private permissions before writing.
				if ( ! self::native( static fn() => chmod( $path, $bits ) ) ) {
					throw new Storage_Error( 'io_failure' );
				}
			}
			$file = self::native( fn() => $this->snapshot( $handle, $key, $saved ) );
			return $operation( $handle, $file );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- ADR 0014 releases the checked handle and lock together.
			self::native( static fn() => fclose( $handle ) );
		}
	}

	/**
	 * Create an exclusive empty object.
	 *
	 * @param string $key Server key in lowercase hexadecimal.
	 */
	public function create( string $key ): File_Identity {
		return $this->locked( $key, null, 'x+b', static fn( $handle, File_Identity $file ) => $file );
	}

	/**
	 * Inspect a locked object.
	 *
	 * @param string $key Server key in lowercase hexadecimal.
	 */
	public function inspect( string $key ): File_Identity {
		return $this->locked( $key, null, 'rb', static fn( $handle, File_Identity $file ) => $file );
	}

	/**
	 * Report free space on the approved volume.
	 *
	 * @throws Storage_Error Unavailable volume.
	 */
	public function available(): int {
		$this->verify_root( $this->approval );
		$bytes = self::native( static fn() => disk_free_space( self::root() ) );
		if ( false === $bytes ) {
			throw new Storage_Error( 'io_failure' );
		}
		return (int) $bytes;
	}

	/**
	 * Bridge a verified, bounded WordPress request to the stream API.
	 *
	 * @param File_Identity $file Confirmed prefix.
	 * @param string        $body Verified bytes.
	 * @throws Storage_Error Buffer unavailable.
	 */
	public function append_body( File_Identity $file, string $body ): File_Identity {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- ADR 0014 keeps the checked append in this adapter. Never spill to public temp.
		$stream = self::native( static fn() => fopen( 'php://memory', 'w+b' ) );
		if ( ! $stream ) {
			throw new Storage_Error( 'io_failure' );
		}
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- ADR 0014 passes only this bounded memory stream to the locked writer.
			if ( strlen( $body ) !== self::native( static fn() => fwrite( $stream, $body ) ) || ! rewind( $stream ) ) {
				throw new Storage_Error( 'io_failure' );
			}
			return $this->append( $file->key, $file, $file->size, $stream, strlen( $body ) );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- ADR 0014 limits the stream lifetime to this operation.
			fclose( $stream );
		}
	}

	/**
	 * Require one bounded nonempty read.
	 *
	 * @param resource $stream Input.
	 * @param int      $length Remaining bytes.
	 * @phpstan-param positive-int $length
	 * @throws Storage_Error Invalid length or short source.
	 */
	private static function block( $stream, int $length ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- ADR 0014 requires bounded reads through the original handle.
		$data = self::native( static fn() => fread( $stream, min( 65536, $length ) ) );
		if ( false === $data || '' === $data ) {
			throw new Storage_Error( 'io_failure' );
		}
		return $data;
	}

	/**
	 * Check durable progress before returning to the caller.
	 *
	 * @param resource      $handle Locked file.
	 * @param File_Identity $file   Original identity.
	 * @param int           $size   Required length.
	 * @throws Storage_Error Uncertain mutation.
	 */
	private function sync( $handle, File_Identity $file, int $size ): File_Identity {
		if ( ! fflush( $handle ) || ! fsync( $handle ) ) {
			throw new Storage_Error( 'write_uncertain' );
		}
		$after = $this->snapshot( $handle, $file->key, $file );
		if ( $after->size !== $size ) {
			throw new Storage_Error( 'write_uncertain' );
		}
		return $after;
	}

	/**
	 * Append a verified chunk from a caller-owned stream.
	 *
	 * @param string        $key      Server key in lowercase hexadecimal.
	 * @param File_Identity $identity Expected private object.
	 * @param int           $offset   Starting byte.
	 * @param resource      $stream   Verified chunk input.
	 * @param int           $length   Exact byte count.
	 * @throws Storage_Error Invalid or uncertain append.
	 */
	public function append( string $key, File_Identity $identity, int $offset, $stream, int $length ): File_Identity {
		if ( ! is_resource( $stream ) || 'stream' !== get_resource_type( $stream ) ) {
			throw new Storage_Error( 'io_failure' );
		}
		if ( 1 > $length || 5000000 < $length || 0 > $offset || $offset > 200000000 - $length ) {
			throw new Storage_Error( 'offset_mismatch' );
		}
		return $this->locked(
			$key,
			$identity,
			'r+b',
			function ( $handle, File_Identity $file ) use ( $identity, $offset, $stream, $length ): File_Identity {
				if ( $file->size !== $offset || $identity->size !== $offset || $identity->mtime !== $file->mtime ) {
					throw new Storage_Error( 'offset_mismatch' );
				}
				if ( 0 !== self::native( static fn() => fseek( $handle, $offset ) ) ) {
					throw new Storage_Error( 'io_failure' );
				}
				try {
					$left = $length;
					while ( 0 < $left ) {
						$data = self::block( $stream, $left );
						// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- ADR 0014 writes only through the locked handle.
						if ( strlen( $data ) !== self::native( static fn() => fwrite( $handle, $data ) ) ) {
							throw new Storage_Error( 'write_uncertain' );
						}
						$left -= strlen( $data );
					}
					return self::native( fn() => $this->sync( $handle, $file, $offset + $length ) );
				} catch ( Storage_Error ) {
					throw new Storage_Error( 'write_uncertain' );
				}
			}
		);
	}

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
	public function read_stream( string $key, File_Identity $identity, int $offset, int $length, callable $consumer ): void {
		$this->locked(
			$key,
			$identity,
			'rb',
			static function ( $handle, File_Identity $file ) use ( $identity, $offset, $length, $consumer ): void {
				if ( $file->size !== $identity->size || $file->mtime !== $identity->mtime || 0 > $offset
					|| 0 > $length || 200000000 < $length || $offset > $file->size - $length ) {
					throw new Storage_Error( 'offset_mismatch' );
				}
				if ( 0 !== self::native( static fn() => fseek( $handle, $offset ) ) ) {
					throw new Storage_Error( 'io_failure' );
				}
				while ( 0 < $length ) {
					$data = self::block( $handle, $length );
					$consumer( $data );
					$length -= strlen( $data );
				}
			}
		);
	}

	/**
	 * Hold a read lock from attempt recording through the final database decision.
	 *
	 * @param File_Identity $sealed Expected sealed file.
	 * @param bool          $decode Require a full raster read.
	 * @param callable      $check Verify the bounded input.
	 * @param callable      $finish Persist the result under lock.
	 * @phpstan-param callable(iterable<string>):(array{sha256:string,width:int,height:int}|null) $check
	 * @phpstan-param callable(?array{sha256:string,width:int,height:int}):void $finish
	 * @throws Storage_Error Uncertain identity.
	 */
	public function check_sealed( File_Identity $sealed, bool $decode, callable $check, callable $finish ): void {
		$this->locked(
			$sealed->key,
			$sealed,
			'rb',
			function ( $handle, File_Identity $file ) use ( $sealed, $decode, $check, $finish ): void {
				$verify = function () use ( $handle, $sealed ): void {
					$this->verify_root( $this->approval );
					$current = self::native( fn() => $this->snapshot( $handle, $sealed->key, $sealed ) );
					if ( $current->size !== $sealed->size || $current->mtime !== $sealed->mtime ) {
						throw new Storage_Error( 'identity_mismatch' );
					}
				};
				$verify();
				$blocks = static function () use ( $handle, $file ): \Generator {
					$left = $file->size;
					while ( $left > 0 ) {
						$block = self::block( $handle, $left );
						$left -= strlen( $block );
						yield $block;
					}
				};
				$result = $check( $blocks() );
				if ( $decode && $result ) {
					$verify();
					$image = new \Imagick();
					try {
						// ADR 0014 permits read-only decoding of this verified private path.
						$path = 'JPEG:' . $this->path( $file->key );
						if ( ! $image->readImage( $path ) || 1 !== $image->getNumberImages()
							|| 'JPEG' !== $image->getImageFormat() || $result['width'] !== $image->getImageWidth()
							|| $result['height'] !== $image->getImageHeight() || ! $image->getImageSignature() ) {
							$result = null;
						}
					} catch ( \ImagickException ) {
						$result = null;
					} finally {
						$image->clear();
					}
				}
				$verify();
				$finish( $result );
			}
		);
	}

	/**
	 * Verify confirmed chunks before removing an unconfirmed tail.
	 *
	 * @param string        $key             Server key in lowercase hexadecimal.
	 * @param File_Identity $identity        Expected private object.
	 * @param int           $confirmed_bytes Durable prefix length.
	 * @param array         $digests         Confirmed chunk lengths and raw SHA-256 digests.
	 * @phpstan-param list<array{length:int,hash:string}> $digests
	 */
	public function reconcile( string $key, File_Identity $identity, int $confirmed_bytes, array $digests ): File_Identity {
		return $this->locked(
			$key,
			$identity,
			'r+b',
			function ( $handle, File_Identity $file ) use ( $confirmed_bytes, $digests ): File_Identity {
				if ( 0 > $confirmed_bytes || 200000000 < $confirmed_bytes || $file->size < $confirmed_bytes || 1000 < count( $digests ) ) {
					throw new Storage_Error( 'offset_mismatch' );
				}
				$remaining = $confirmed_bytes;
				foreach ( $digests as $chunk ) {
					$left = $chunk['length'];
					if ( 1 > $left || $left > min( $remaining, 5000000 ) ) {
						throw new Storage_Error( 'offset_mismatch' );
					}
					$hash = hash_init( 'sha256' );
					while ( 0 < $left ) {
						$data = self::block( $handle, $left );
						hash_update( $hash, $data );
						$left -= strlen( $data );
					}
					if ( ! hash_equals( $chunk['hash'], hash_final( $hash, true ) ) ) {
						throw new Storage_Error( 'identity_mismatch' );
					}
					$remaining -= $chunk['length'];
				}
				if ( 0 !== $remaining ) {
					throw new Storage_Error( 'offset_mismatch' );
				}
				if ( $file->size === $confirmed_bytes ) {
					return $file;
				}
				try {
					if ( ! self::native( static fn() => ftruncate( $handle, $confirmed_bytes ) ) ) {
						throw new Storage_Error( 'write_uncertain' );
					}
					return self::native( fn() => $this->sync( $handle, $file, $confirmed_bytes ) );
				} catch ( Storage_Error ) {
					throw new Storage_Error( 'write_uncertain' );
				}
			}
		);
	}

	/**
	 * Remove an eligible object or confirm prior absence.
	 *
	 * @param string        $key               Server key in lowercase hexadecimal.
	 * @param File_Identity $identity          Expected private object.
	 * @param callable      $eligibility_check Check current session and variant references.
	 * @phpstan-impure
	 * @phpstan-param callable():bool $eligibility_check
	 * @throws Storage_Error Unverified cleanup.
	 */
	public function delete_uncommitted( string $key, File_Identity $identity, callable $eligibility_check ): bool {
		if ( $identity->key !== $key || $identity->root_id !== $this->approval['root_id'] ) {
			throw new Storage_Error( 'identity_mismatch' );
		}
		return $this->locked(
			$key,
			$identity,
			'r+b',
			function ( $handle, File_Identity $file ) use ( $key, $eligibility_check ): bool {
				if ( true !== $eligibility_check() ) {
					throw new Storage_Error( 'delete_blocked' );
				}
				$path = $this->path( $key );
				self::native( fn() => $this->snapshot( $handle, $key, $file ) );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- ADR 0014 requires deletion of exactly this verified entry under lock.
				if ( ! self::native( static fn() => unlink( $path ) ) ) {
					throw new Storage_Error( 'io_failure' );
				}
				return true;
			},
			static fn(): bool => false
		);
	}
}
