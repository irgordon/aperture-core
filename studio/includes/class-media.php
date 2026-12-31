<?php
/**
 * Media ingest, metadata stripping, archive building, and private streaming.
 *
 * @package ApertureCore
 */

declare(strict_types=1);

namespace ApertureCore;

defined( 'ABSPATH' ) || exit;

/**
 * Validates uploads, renders clean derivatives, builds release ZIPs, and streams private files.
 */
final class Media {

	public const MAX_PIXELS = 64_000_000; // Hard ceiling. The default is 25 MP.

	private const ZIP_LIMIT = 12 * 1024 * 1024;

	private const ALLOWED_MIMES = array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/tiff' => 'tif',
	);

	/**
	 * Apply host limits even when the owner chooses a larger Studio allowance.
	 *
	 * @return array{bytes:int,pixels:int}
	 */
	public static function upload_limits(): array {
		$settings = Security::settings();
		$mb       = filter_var( $settings['max_upload_mb'] ?? null, FILTER_VALIDATE_INT );
		$mp       = filter_var( $settings['max_upload_mp'] ?? null, FILTER_VALIDATE_INT );
		return array(
			'bytes'  => min( max( 1, min( 64, is_int( $mb ) ? $mb : 10 ) ) * 1048576, wp_max_upload_size() ),
			'pixels' => max( 1, min( self::MAX_PIXELS / 1000000, is_int( $mp ) ? $mp : 25 ) ) * 1000000,
		);
	}

	/**
	 * Leave space for WordPress, encoding and cleanup. Even an unlimited PHP
	 * configuration must not give one shared-host request an unbounded budget.
	 */
	private static function image_budget(): int {
		$raw   = ini_get( 'memory_limit' );
		$limit = '-1' === $raw ? 256 * 1048576 : wp_convert_hr_to_bytes( (string) $raw );
		return max( 0, min( $limit, 512 * 1048576 ) - memory_get_usage( true ) - 16 * 1048576 );
	}

	/**
	 * Resolve only an exact, previously committed upload. The indexed project
	 * assets and audit subjects avoid scanning unrelated clients' receipts.
	 *
	 * @param int    $project_id Project scope.
	 * @param int    $revision   Nonce-bound round.
	 * @param string $kind       Proof or final.
	 * @param int    $parent_id  Matched proof.
	 * @param string $operation  Browser operation ID.
	 * @param string $sha256     Original file digest.
	 * @param string $label      Sanitized filename.
	 * @return int|\WP_Error Zero means no receipt.
	 */
	private static function committed_upload( int $project_id, int $revision, string $kind, int $parent_id, string $operation, string $sha256, string $label ): int|\WP_Error {
		/**
		 * WordPress connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		// The immutable removal receipt carries the original operation in its indexed subject.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check again after acquiring the project lock.
		$removed = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE subject_ref = %s AND action_key = 'asset.delete' AND outcome = 'commit' LIMIT 1", Schema::table( 'audit' ), 'removed:' . $project_id . ':' . $operation ) );
		if ( ! Security::statement_ok() ) {
			return new \WP_Error( 'receipt_unavailable' );
		}
		if ( null !== $removed ) {
			return new \WP_Error( 'asset_removed' );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Always check durable receipts, including after waiting for the project lock.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.id, a.proofing_revision, a.asset_kind, a.parent_asset_id, a.sha256_hex, a.display_label, r.actor_ref
				FROM %i a JOIN %i r ON r.subject_ref = CONCAT('asset:', a.id)
				WHERE a.project_id = %d AND r.action_key = 'asset.upload' AND r.outcome = 'commit'
				AND r.correlation_id = %s LIMIT 2",
				Schema::table( 'assets' ),
				Schema::table( 'audit' ),
				$project_id,
				$operation
			)
		);
		if ( ! is_array( $rows ) || ! Security::statement_ok() ) {
			return new \WP_Error( 'receipt_unavailable' );
		}
		if ( array() === $rows ) {
			return 0;
		}
		$row = $rows[0];
		$id  = is_object( $row ) ? filter_var( $row->id ?? null, FILTER_VALIDATE_INT ) : false;
		if ( 1 !== count( $rows ) || ! is_object( $row ) || ! is_int( $id ) || $id < 1
			|| ( $row->actor_ref ?? null ) !== 'user:' . get_current_user_id()
			|| ( $row->proofing_revision ?? null ) !== (string) $revision
			|| ( $row->asset_kind ?? null ) !== $kind || ( $row->parent_asset_id ?? null ) !== (string) $parent_id
			|| ( $row->sha256_hex ?? null ) !== $sha256 || ( $row->display_label ?? null ) !== $label ) {
			return new \WP_Error( 'operation_conflict' );
		}
		return $id;
	}

	/**
	 * Validate, store untouched original privately, and generate metadata-stripped derivative
	 * (watermarked proof for 'proof', clean delivery copy for 'final').
	 *
	 * @param int           $project_id      Project the asset belongs to.
	 * @param int           $revision        Proofing revision number.
	 * @param string        $kind            Asset kind: 'proof' or 'final'.
	 * @param array         $file            One $_FILES entry (tmp_name is never unslashed; WordPress does not slash $_FILES).
	 * @param int           $parent_asset_id Parent proof asset ID for finals, 0 otherwise.
	 * @param string        $expected_sha256 Optional expected SHA-256 hex digest to verify against.
	 * @param string        $operation       Optional stable queue operation ID.
	 * @param bool          $reconciled      True when returning a previous receipt.
	 * @param int|null      $expected_final Final shown during review, zero for an empty slot, null for legacy forms.
	 * @param bool|\Closure $prepared_jpeg Workstation JPEG choice, optionally read after reconciliation.
	 * @phpstan-param bool|(\Closure(): bool) $prepared_jpeg
	 * @return int|\WP_Error New asset ID, or an error.
	 */
	public static function ingest_upload(
		int $project_id,
		int $revision,
		string $kind,
		array $file,
		int $parent_asset_id = 0,
		string $expected_sha256 = '',
		string $operation = '',
		bool &$reconciled = false,
		?int $expected_final = null,
		bool|\Closure $prepared_jpeg = false
	): int|\WP_Error {
		if ( ! in_array( $kind, array( 'proof', 'final' ), true ) ) {
			return new \WP_Error( 'bad_kind', __( 'Invalid asset category.', 'aperture-core' ) );
		}

		$err = (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE );
		if ( UPLOAD_ERR_OK !== $err ) {
			return new \WP_Error( in_array( $err, array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ? 'size_limit' : 'upload_error', sprintf( /* translators: %d: PHP upload error code. */ __( 'Upload failed with PHP code %d.', 'aperture-core' ), $err ) );
		}

		$tmp_name = (string) ( $file['tmp_name'] ?? '' );
		if ( '' === $tmp_name || ! is_uploaded_file( $tmp_name ) ) {
			return new \WP_Error( 'untrusted_upload', __( 'Upload temporary file verification failed.', 'aperture-core' ) );
		}

		$settings  = Security::settings();
		$limits    = self::upload_limits();
		$byte_size = (int) filesize( $tmp_name );
		if ( 0 >= $byte_size || $byte_size > $limits['bytes'] ) {
			return new \WP_Error( 'size_limit', __( 'This file exceeds the current upload limit.', 'aperture-core' ) );
		}

		$finfo = new \finfo( FILEINFO_MIME_TYPE );
		$mime  = (string) $finfo->file( $tmp_name );
		if ( ! isset( self::ALLOWED_MIMES[ $mime ] ) ) {
			return new \WP_Error( 'disallowed_format', __( 'Only JPEG, PNG, and TIFF images are permitted.', 'aperture-core' ) );
		}

		$sha256 = hash_file( 'sha256', $tmp_name );
		if ( ! is_string( $sha256 ) ) {
			return new \WP_Error( 'hash_failed', __( 'Could not compute SHA-256 digest.', 'aperture-core' ) );
		}
		if ( '' !== $expected_sha256 && ! hash_equals( strtolower( trim( $expected_sha256 ) ), $sha256 ) ) {
			return new \WP_Error( 'checksum_mismatch', __( 'File SHA-256 checksum did not match expected value.', 'aperture-core' ) );
		}

		$ext       = self::ALLOWED_MIMES[ $mime ];
		$raw_label = sanitize_file_name( (string) ( $file['name'] ?? ( 'image.' . $ext ) ) );
		$label     = substr( '' !== $raw_label ? $raw_label : ( 'image.' . $ext ), 0, 180 );
		if ( '' !== $operation ) {
			// The existing binder validates the same 16-hex operation format and sets only the request correlation ID.
			Security::bind_payment_operation( $operation );
			$prior = self::committed_upload( $project_id, $revision, $kind, $parent_asset_id, $operation, $sha256, $label );
			if ( 0 !== $prior ) {
				$reconciled = is_int( $prior );
				return $prior;
			}
		}

		$prepared_jpeg = $prepared_jpeg instanceof \Closure ? $prepared_jpeg() : $prepared_jpeg;
		$dims          = @getimagesize( $tmp_name );
		if ( ! is_array( $dims ) || 0 >= $dims[0] || 0 >= $dims[1] ) {
			return new \WP_Error( 'corrupt_image', __( 'Image dimensions could not be verified.', 'aperture-core' ) );
		}

		$width  = (int) $dims[0];
		$height = (int) $dims[1];
		if ( $limits['pixels'] < ( $width * $height ) ) {
			return new \WP_Error( 'pixel_budget', __( 'Image exceeds the studio pixel budget. Resize locally before uploading.', 'aperture-core' ) );
		}

		if ( 'image/tiff' === $mime && ! imagick_tiff_available() ) {
			return new \WP_Error( 'tiff_unsupported', __( 'TIFF processing is unavailable; export JPEG or PNG locally before uploading.', 'aperture-core' ) );
		}

		if ( $prepared_jpeg ) {
			if ( 'image/jpeg' !== $mime || IMAGETYPE_JPEG !== $dims[2] || 3 !== ( $dims['channels'] ?? 0 ) ) {
				return new \WP_Error( 'prepared_jpeg_invalid', __( 'Export a three-channel sRGB JPEG for workstation-prepared upload.', 'aperture-core' ) );
			}
			// Allow for the source string, output string and temporary copies.
			$work = 4 * $byte_size;
		} else {
			// GD keeps both rasters alive while resampling. Allow 50% extra for codec overhead.
			$scale = 'proof' === $kind ? min( 1, 1800 / max( $width, $height ) ) : 1;
			$work  = ( $width * $height + ceil( $width * $scale ) * ceil( $height * $scale ) ) * 6;
		}
		if ( $work > self::image_budget() ) {
			return new \WP_Error( 'insufficient_memory' );
		}

		$orig_key       = sprintf( 'originals/p%d/%s.%s', $project_id, bin2hex( random_bytes( 16 ) ), $ext );
		$deriv_ext      = 'proof' === $kind ? 'jpg' : $ext;
		$deriv_folder   = 'proof' === $kind ? 'proofs' : 'finals';
		$derivative_key = sprintf( '%s/p%d/%s.%s', $deriv_folder, $project_id, bin2hex( random_bytes( 16 ) ), $deriv_ext );

		$orig_dest  = self::original_path( $project_id, $orig_key, false );
		$deriv_dest = Security::resolve_project_path( $project_id, $deriv_folder, $derivative_key, false );
		if ( is_wp_error( $orig_dest ) ) {
			return $orig_dest;
		}
		if ( is_wp_error( $deriv_dest ) ) {
			return $deriv_dest;
		}

		$actor    = 'user:' . get_current_user_id();
		$is_proof = 'proof' === $kind;
		$output   = $is_proof ? 'image/jpeg' : $mime;
		$keep     = false;
		$original = false;
		$copy     = false;
		try {
			// Exclusive keys are private and undiscoverable until their row commits.
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Local upload streams require native descriptors and redacted open failures.
			$original = @fopen( $orig_dest, 'x+b' );
			if ( false === $original || ! chmod( $orig_dest, 0640 ) ) {
				return new \WP_Error( 'store_failed' );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Local upload streams require native descriptors and redacted open failures.
			$source = @fopen( $tmp_name, 'rb' );
			if ( false === $source ) {
				return new \WP_Error( 'store_failed' );
			}
			try {
				if ( stream_copy_to_stream( $source, $original ) !== $byte_size || ! fsync( $original ) || hash_file( 'sha256', $orig_dest ) !== $sha256 ) {
					return new \WP_Error( 'store_failed' );
				}
			} finally {
				fclose( $source ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the local upload descriptor.
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Local upload streams require native descriptors and redacted open failures.
			$copy = @fopen( $deriv_dest, 'x+b' );
			if ( false === $copy || ! chmod( $deriv_dest, 0640 ) ) {
				return new \WP_Error( 'store_failed' );
			}
			$rendered = $prepared_jpeg ? self::render_prepared_jpeg( $original, $copy, $byte_size ) : self::render_clean_derivative( $tmp_name, $mime, $copy, $is_proof, $is_proof ? (string) $settings['watermark_text'] : '' );
			if ( is_wp_error( $rendered ) ) {
				return $rendered;
			}
			$size = ftell( $copy );
			if ( false === $size || $size < 1 || ! fsync( $copy ) ) {
				return new \WP_Error( 'derivative_invalid' );
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid output must not expose the private path in a warning.
			$metadata = @getimagesize( $deriv_dest );
			if ( false === $metadata || $metadata['mime'] !== $output
				|| ( $prepared_jpeg && ( $metadata[0] !== $width || $metadata[1] !== $height || IMAGETYPE_JPEG !== $metadata[2] ) ) ) {
				return new \WP_Error( 'derivative_invalid' );
			}
			// GD may return true on a short write. Require the encoder's end marker.
			$end = match ( $output ) {
				'image/jpeg' => "\xff\xd9",
				'image/png'  => "IEND\xae\x42\x60\x82",
				default      => '',
			};
			if ( '' !== $end && ( 0 !== fseek( $copy, -strlen( $end ), SEEK_END ) || stream_get_contents( $copy ) !== $end ) ) {
				return new \WP_Error( 'derivative_truncated' );
			}

			$id      = 0;
			$prior   = 0;
			$outcome = Security::transaction(
				static function ( string $token ) use ( $project_id, $revision, $kind, $parent_asset_id, $label, $output, $orig_key, $derivative_key, $size, $sha256, $width, $height, $actor, $original, $copy, $deriv_folder, $byte_size, $operation, $expected_final, &$prior, &$id ): bool {
					/**
					 * WordPress connection.
					 *
					 * @var \wpdb $wpdb
					 */
					global $wpdb;
					if ( ! self::accepts_upload( $project_id, $revision, $kind, $parent_asset_id )
						|| null === self::owned_file( $project_id, 'originals', $orig_key, $original, $byte_size )
						|| null === self::owned_file( $project_id, $deriv_folder, $derivative_key, $copy, $size ) ) {
						return false;
					}
					if ( '' !== $operation ) {
						// This is the first consistent read after locking the project. A competing upload may have committed while we staged.
						$prior = self::committed_upload( $project_id, $revision, $kind, $parent_asset_id, $operation, $sha256, $label );
						if ( 0 !== $prior ) {
							return false;
						}
					}
					if ( null !== $expected_final ) {
						// Check after reconciliation so retrying our own committed upload still succeeds.
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the latest match under the parent project lock.
						$current = $wpdb->get_var(
							$wpdb->prepare(
								"SELECT COALESCE(MAX(id), 0) FROM %i WHERE project_id = %d AND proofing_revision = %d AND parent_asset_id = %d AND asset_kind = 'final'",
								Schema::table( 'assets' ),
								$project_id,
								$revision,
								$parent_asset_id
							)
						);
						if ( ! Security::statement_ok() ) {
							return false;
						}
						if ( (string) $expected_final !== $current ) {
							$prior = new \WP_Error( 'final_changed' );
							return false;
						}
					}
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Guard the catalog insert against connection replay.
					$written = $wpdb->query(
						$wpdb->prepare(
							'INSERT INTO %i (project_id, asset_kind, parent_asset_id, proofing_revision, display_label, mime_type, original_rel_path, derivative_rel_path, byte_size, sha256_hex, width, height, created_at)
							SELECT %d, %s, %d, %d, %s, %s, %s, %s, %d, %s, %d, %d, %s FROM DUAL WHERE @ap_tx_token = %s',
							Schema::table( 'assets' ),
							$project_id,
							$kind,
							$parent_asset_id,
							$revision,
							$label,
							$output,
							$orig_key,
							$derivative_key,
							$size,
							$sha256,
							$width,
							$height,
							Security::utc_now(),
							$token
						) ?? ''
					);
					$id      = (int) $wpdb->insert_id;
					return 1 === $written && Security::statement_ok() && $id > 0 && Security::audit( $actor, 'asset.upload', 'asset:' . $id, 'commit', $kind, $token );
				}
			);
			if ( 0 !== $prior ) {
				// Discard only this attempt's two files in finally.
				$reconciled = is_int( $prior );
				return $prior;
			}
			if ( Security::COMMITTED === $outcome ) {
				$keep = true;
				return $id;
			}
			if ( Security::UNCERTAIN === $outcome ) {
				$keep = true;
				$keep = ! self::upload_unreferenced( $project_id, $orig_key, $derivative_key );
				return new \WP_Error( 'commit_uncertain' );
			}
			return new \WP_Error( 'upload_rolled_back' );
		} finally {
			self::finish_upload_file( $project_id, $deriv_folder, $derivative_key, $copy, $keep );
			self::finish_upload_file( $project_id, 'originals', $orig_key, $original, $keep );
		}
	}

	/**
	 * Create a private derivative from the preflighted and pinned upload.
	 *
	 * @param resource $original Stored original handle.
	 * @param resource $copy     Exclusive derivative handle.
	 * @param int      $bytes    Verified source length.
	 */
	private static function render_prepared_jpeg( $original, $copy, int $bytes ): true|\WP_Error {
		$data  = rewind( $original ) ? stream_get_contents( $original, $bytes + 1 ) : false;
		$clean = is_string( $data ) && strlen( $data ) === $bytes ? self::strip_jpeg_metadata( $data ) : null;
		if ( null === $clean ) {
			return new \WP_Error( 'prepared_jpeg_invalid', __( 'Re-export as a standard sRGB JPEG with orientation baked into the pixels.', 'aperture-core' ) );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.PHP.NoSilencedErrors.Discouraged -- Write to the exclusive derivative handle and redact filesystem failures.
		if ( @fwrite( $copy, $clean ) !== strlen( $clean ) ) {
			return new \WP_Error( 'derivative_invalid' );
		}
		return true;
	}

	/**
	 * Read an unsigned big-endian word after the caller bounds the field.
	 *
	 * @param string $data Segment bytes.
	 * @param int    $pos  Byte offset.
	 */
	private static function jpeg_word( string $data, int $pos ): int {
		return ( ord( $data[ $pos ] ) << 8 ) | ord( $data[ $pos + 1 ] );
	}

	/**
	 * Accept absent or top-left orientation in a bounded TIFF IFD0.
	 *
	 * @param string $tiff TIFF bytes after the Exif signature.
	 */
	private static function jpeg_orientation_is_upright( string $tiff ): bool {
		$order = substr( $tiff, 0, 4 );
		if ( strlen( $tiff ) < 14 || ! in_array( $order, array( "II\x2a\0", "MM\0\x2a" ), true ) ) {
			return false;
		}
		$little = 'I' === $order[0];
		$read   = static function ( int $pos, int $size ) use ( $little, $tiff ): int {
			$value = 0;
			for ( $i = 0; $i < $size; ++$i ) {
				$value = ( $value << 8 ) | ord( $tiff[ $pos + ( $little ? $size - 1 - $i : $i ) ] );
			}
			return $value;
		};
		$pos    = $read( 4, 4 );
		if ( $pos < 8 || $pos > strlen( $tiff ) - 6 || $pos % 2 ) {
			return false;
		}
		$count = $read( $pos, 2 );
		$pos  += 2;
		if ( $pos + 12 * $count + 4 > strlen( $tiff ) ) {
			return false;
		}
		$seen = false;
		for ( $i = 0; $i < $count; ++$i, $pos += 12 ) {
			if ( 0x0112 === $read( $pos, 2 ) ) {
				if ( $seen || 3 !== $read( $pos + 2, 2 ) || 1 !== $read( $pos + 4, 4 ) || 1 !== $read( $pos + 8, 2 ) ) {
					return false;
				}
				$seen = true;
			}
		}
		return true;
	}

	/**
	 * Bound each quantization or Huffman table to its exact payload.
	 *
	 * @param string $data Segment payload.
	 * @param bool   $huffman Whether this is a Huffman table.
	 */
	private static function jpeg_tables_are_valid( string $data, bool $huffman ): bool {
		$end = strlen( $data );
		$pos = 0;
		while ( $pos < $end ) {
			$info = ord( $data[ $pos++ ] );
			if ( ( $info & 0xef ) > 3 ) {
				return false;
			}
			if ( ! $huffman ) {
				$pos += $info < 16 ? 64 : 128;
				continue;
			}
			if ( $pos + 16 > $end ) {
				return false;
			}
			$count = 0;
			$slots = 1;
			for ( $i = 0; $i < 16; ++$i ) {
				$n      = ord( $data[ $pos++ ] );
				$count += $n;
				$slots  = 2 * $slots - $n;
				if ( $slots <= 0 ) {
					return false;
				}
			}
			if ( ! $count || $count > 256 ) {
				return false;
			}
			$pos += $count;
		}
		return $end > 0 && $pos === $end;
	}

	/**
	 * Verify the layout of an RGB ICC profile before copying its APP2 chunks.
	 *
	 * @param string $icc Concatenated profile data.
	 */
	private static function valid_rgb_profile( string $icc ): bool {
		$size = strlen( $icc );
		if ( $size < 144 || $size > 16384 || self::profile_integer( $icc, 0 ) !== $size
			|| 'RGB ' !== substr( $icc, 16, 4 ) || 'acsp' !== substr( $icc, 36, 4 ) ) {
			return false;
		}

		$count = self::profile_integer( $icc, 128 );
		$end   = 132 + 12 * $count;
		if ( 0 === $count || $end >= $size ) {
			return false;
		}

		$tags   = array();
		$blocks = array();
		for ( $entry = 132; $entry < $end; $entry += 12 ) {
			$tag    = substr( $icc, $entry, 4 );
			$offset = self::profile_integer( $icc, $entry + 4 );
			$length = self::profile_integer( $icc, $entry + 8 );
			if ( isset( $tags[ $tag ] ) || $offset % 4 || $offset < $end || $length < 8 || $length > $size - $offset
				|| ( isset( $blocks[ $offset ] ) && $blocks[ $offset ] !== $length ) ) {
				return false;
			}
			$tags[ $tag ]      = true;
			$blocks[ $offset ] = $length;
		}

		ksort( $blocks, SORT_NUMERIC );
		foreach ( $blocks as $offset => $length ) {
			$padding = ( 4 - $length % 4 ) % 4;
			if ( $offset !== $end || str_repeat( "\0", $padding ) !== substr( $icc, $offset + $length, $padding ) ) {
				return false;
			}
			$end += $length + $padding;
		}
		return $end === $size;
	}

	/**
	 * Read an unsigned big-endian ICC integer from a bounded header or table entry.
	 *
	 * @param string $icc Profile data.
	 * @param int    $pos Byte offset.
	 */
	private static function profile_integer( string $icc, int $pos ): int {
		return ( self::jpeg_word( $icc, $pos ) << 16 ) | self::jpeg_word( $icc, $pos + 2 );
	}

	/**
	 * Walk baseline/progressive markers after MIME, dimension and size preflight.
	 * A null result rejects the entire derivative. No entropy decoding is performed.
	 *
	 * @param string $jpeg Private source bytes.
	 */
	private static function strip_jpeg_metadata( string $jpeg ): ?string {
		$size = strlen( $jpeg );
		if ( ! str_starts_with( $jpeg, "\xff\xd8" ) ) {
			return null;
		}
		$out     = "\xff\xd8";
		$pos     = 2;
		$frame   = array();
		$scanned = array();
		$exif    = false;
		$chunks  = 0;
		$parts   = 0;
		$icc     = '';
		$markers = 0;
		$adobe   = false;
		while ( $pos < $size && ++$markers <= 1024 ) {
			if ( "\xff" !== $jpeg[ $pos ] ) {
				return null;
			}
			$pos += strspn( $jpeg, "\xff", $pos );
			if ( $pos >= $size ) {
				return null;
			}
			$marker = ord( $jpeg[ $pos++ ] );
			if ( 0xd9 === $marker ) {
				return $pos === $size && 3 === count( $scanned ) && $chunks === $parts && ( ! $chunks || self::valid_rgb_profile( $icc ) ) ? $out . "\xff\xd9" : null;
			}
			if ( $pos + 2 > $size ) {
				return null;
			}
			$length = self::jpeg_word( $jpeg, $pos );
			if ( $length < 2 || $pos + $length > $size ) {
				return null;
			}
			$data = substr( $jpeg, $pos + 2, $length - 2 );
			$pos += $length;
			if ( 0xe1 === $marker && str_starts_with( $data, 'Exif' ) ) {
				if ( $exif || ! str_starts_with( $data, "Exif\0\0" ) || ! self::jpeg_orientation_is_upright( substr( $data, 6 ) ) ) {
					return null;
				}
				$exif = true;
				continue;
			}
			if ( 0xe2 === $marker && str_starts_with( $data, 'ICC_PROFILE' ) ) {
				++$chunks;
				if ( $scanned || $length < 17 || "\0" !== $data[11] || ord( $data[12] ) !== $chunks ) {
					return null;
				}
				$parts = 1 === $chunks ? ord( $data[13] ) : $parts;
				$icc  .= substr( $data, 14 );
				if ( $chunks > $parts || ord( $data[13] ) !== $parts || strlen( $icc ) > 16384 ) {
					return null;
				}
			} elseif ( 0xee === $marker && str_starts_with( $data, 'Adobe' ) ) {
				if ( $adobe || $scanned || 14 !== $length || ord( $data[11] ) > 1 ) {
					return null;
				}
				$adobe = true;
				$out  .= "\xff\xee\0\x0eAdobe\0\x64\0\0\0\0" . $data[11];
				continue;
			} elseif ( 0xfe === $marker || ( $marker >= 0xe0 && $marker <= 0xef ) ) {
				continue;
			} elseif ( 0xc0 === $marker || 0xc2 === $marker ) {
				if ( $frame || 17 !== $length || 8 !== ord( $data[0] ) || 3 !== ord( $data[5] ) || ! self::jpeg_word( $data, 1 ) || ! self::jpeg_word( $data, 3 ) ) {
					return null;
				}
				foreach ( array( 6, 9, 12 ) as $index ) {
					$frame[ ord( $data[ $index ] ) ] = true;
				}
				if ( 3 !== count( $frame ) ) {
					return null;
				}
			} elseif ( 0xda === $marker ) {
				$n = ord( $data[0] ?? "\0" );
				if ( $n < 1 || $n > 3 || 6 + 2 * $n !== $length ) {
					return null;
				}
				$ids = array();
				for ( $i = 0; $i < $n; ++$i ) {
					$id = ord( $data[ 1 + 2 * $i ] );
					if ( ! isset( $frame[ $id ] ) || isset( $ids[ $id ] ) ) {
						return null;
					}
					$ids[ $id ] = true;
				}
				$scanned += $ids;
			} elseif ( 0xdb === $marker || 0xc4 === $marker ) {
				if ( ! self::jpeg_tables_are_valid( $data, 0xc4 === $marker ) ) {
					return null;
				}
			} elseif ( 0xdd !== $marker || 4 !== $length ) {
				return null;
			}
			$out .= "\xff" . chr( $marker ) . substr( $jpeg, $pos - $length, $length );
			if ( 0xda === $marker ) {
				$start = $pos;
				while ( true ) {
					$next = strpos( $jpeg, "\xff", $pos );
					if ( false === $next || $next + 1 >= $size ) {
						return null;
					}
					$code = ord( $jpeg[ $next + 1 ] );
					if ( 0 !== $code && ( $code < 0xd0 || $code > 0xd7 ) ) {
						if ( $next === $start ) {
							return null;
						}
						$out .= substr( $jpeg, $start, $next - $start );
						$pos  = $next;
						break;
					}
					$pos = $next + 2;
				}
			}
		}
		return null;
	}

	/**
	 * Check the current round after acquiring the project lock.
	 *
	 * @param int    $project_id Project receiving the photograph.
	 * @param int    $revision   Round bound to the upload form.
	 * @param string $kind       Proof or final.
	 * @param int    $parent_id     Selected proof for a final.
	 */
	private static function accepts_upload( int $project_id, int $revision, string $kind, int $parent_id ): bool {
		/**
		 * WordPress connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Serialize against reassignment, approval and reopening.
		$project = $wpdb->get_row( $wpdb->prepare( 'SELECT status, assigned_staff_id FROM %i WHERE id = %d AND proofing_revision = %d FOR UPDATE', Schema::table( 'projects' ), $project_id, $revision ) );
		if ( ! Security::statement_ok() || ! $project instanceof \stdClass || ! Security::can_access_project( $project ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Freeze current approval membership before locking the proof.
		$approval = $wpdb->get_row( $wpdb->prepare( 'SELECT selected_asset_ids_json, selected_count FROM %i WHERE project_id = %d AND proofing_revision = %d FOR UPDATE', Schema::table( 'approvals' ), $project_id, $revision ) );
		if ( ! Security::statement_ok() ) {
			return false;
		}
		if ( 'proof' === $kind ) {
			return 0 === $parent_id && null === $approval && in_array( $project->status, array( 'draft', 'proofing' ), true );
		}
		$json = $approval->selected_asset_ids_json ?? null;
		$ids  = is_string( $json ) ? json_decode( $json, true ) : null;
		if ( ! in_array( $project->status, array( 'approved', 'released' ), true ) || ! is_array( $ids ) || ! array_is_list( $ids )
			|| count( $ids ) !== filter_var( $approval->selected_count ?? null, FILTER_VALIDATE_INT ) || ! in_array( $parent_id, $ids, true ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify the selected parent under the same lock.
		$proof = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE id = %d AND project_id = %d AND proofing_revision = %d AND asset_kind = 'proof' FOR UPDATE", Schema::table( 'assets' ), $parent_id, $project_id, $revision ) );
		return Security::statement_ok() && (string) $parent_id === $proof;
	}

	/**
	 * Wait out the original transaction before checking both generated keys.
	 *
	 * @param int    $project_id Project barrier.
	 * @param string $original   Original key.
	 * @param string $derivative Derivative key.
	 */
	private static function upload_unreferenced( int $project_id, string $original, string $derivative ): bool {
		return Security::COMMITTED === Security::transaction(
			static function () use ( $project_id, $original, $derivative ): bool {
				/**
				 * WordPress connection.
				 *
				 * @var \wpdb $wpdb
				 */
				global $wpdb;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Observe the project only after the original writer has finished.
				$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', Schema::table( 'projects' ), $project_id ) );
				if ( (string) $project_id !== $id || ! Security::statement_ok() ) {
					return false;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Only a verified absence permits removal.
				$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE project_id = %d AND (original_rel_path = %s OR derivative_rel_path = %s)', Schema::table( 'assets' ), $project_id, $original, $derivative ) );
				return '0' === $count && Security::statement_ok();
			}
		);
	}

	/**
	 * Keep originals private to ingestion and outside the delivery allowlist.
	 *
	 * @param int    $project_id Project owning the upload.
	 * @param string $key        Original storage key.
	 * @param bool   $must_exist Require a regular file after creation.
	 */
	private static function original_path( int $project_id, string $key, bool $must_exist = true ): string|\WP_Error {
		if ( $project_id < 1 || dirname( $key ) !== 'originals/p' . $project_id ) {
			return new \WP_Error( 'storage_containment_denied' );
		}
		return Security::resolve_contained_path( $key, $must_exist );
	}

	/**
	 * Match the exclusively created descriptor even for a zero-byte failed write.
	 *
	 * @param int      $project_id Project owning the attempt.
	 * @param string   $category   Storage category.
	 * @param string   $key        Attempt key.
	 * @param resource $handle     Pinned file.
	 * @param int|null $size       Expected length on commit.
	 */
	private static function owned_file( int $project_id, string $category, string $key, $handle, ?int $size = null ): ?string {
		$path = 'originals' === $category ? self::original_path( $project_id, $key ) : Security::resolve_project_path( $project_id, $category, $key );
		if ( ! is_string( $path ) ) {
			return null;
		}
		$stat = lstat( $path );
		$held = fstat( $handle );
		return false !== $stat && false !== $held && 0100000 === ( $stat['mode'] & 0170000 ) && 1 === $stat['nlink']
			&& $stat['dev'] === $held['dev'] && $stat['ino'] === $held['ino'] && ( null === $size || $size === $stat['size'] ) ? $path : null;
	}

	/**
	 * Hold both files across commit so a replaced path cannot be unlinked.
	 *
	 * @param int    $project_id Locked project.
	 * @param string $original   Private original key.
	 * @param string $proof      Private proof key.
	 * @return array<string,array{string,resource}>|null
	 */
	public static function pin_proof( int $project_id, string $original, string $proof ): ?array {
		$pair = array();
		$keys = array(
			'originals' => $original,
			'proofs'    => $proof,
		);
		foreach ( $keys as $category => $key ) {
			$path = 'originals' === $category ? self::original_path( $project_id, $key ) : Security::resolve_project_path( $project_id, $category, $key );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged -- Pin a local inode without disclosing a private path.
			$handle = is_string( $path ) ? @fopen( $path, 'rb' ) : false;
			if ( false === $handle || null === self::owned_file( $project_id, $category, $key, $handle ) ) {
				return null;
			}
			$pair[ $category ] = array( $key, $handle );
		}
		return $pair;
	}

	/**
	 * Close both descriptors on every outcome. Only a confirmed delete permits unlink.
	 *
	 * @param int                                  $project_id Project owning the proof.
	 * @param array<string,array{string,resource}> $pair       Verified keys and descriptors.
	 * @param bool                                 $committed Confirmed database removal.
	 */
	public static function finish_proof_removal( int $project_id, array $pair, bool $committed ): bool {
		$clean = true;
		foreach ( $pair as $category => list( $key, $handle ) ) {
			clearstatcache( true );
			if ( ! self::finish_upload_file( $project_id, $category, $key, $handle, ! $committed ) ) {
				$clean = false;
			}
		}
		return $clean;
	}

	/**
	 * Remove only the file matching the pinned descriptor.
	 *
	 * @param int            $project_id Project owning the attempt.
	 * @param string         $category   Storage category.
	 * @param string         $key        Attempt key.
	 * @param resource|false $handle     Exclusive handle if creation succeeded.
	 * @param bool           $keep       Preserve committed or unresolved files.
	 */
	private static function finish_upload_file( int $project_id, string $category, string $key, $handle, bool $keep ): bool {
		if ( false === $handle ) {
			return true;
		}
		$removed = false;
		try {
			if ( ! $keep ) {
				$path = self::owned_file( $project_id, $category, $key, $handle );
				// phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink, WordPress.PHP.NoSilencedErrors.Discouraged -- A filter must not redirect removal away from the verified inode. Redact private paths.
				$removed = null !== $path && @unlink( $path );
			}
		} catch ( \Throwable ) {
			$removed = false;
		} finally {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Release the local upload descriptor.
		}
		if ( ! $keep && ! $removed ) {
			error_log( 'Aperture: private upload cleanup requires review.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Fixed diagnostic without private keys.
		}
		return $keep || $removed;
	}

	/**
	 * Re-encode onto a clean canvas to strip all EXIF/GPS/device metadata (PR-2) and watermark proofs.
	 *
	 * @param string   $src_path       Source image path.
	 * @param string   $mime           Detected MIME type.
	 * @param resource $destination Exclusive derivative stream.
	 * @param bool     $is_proof       Whether this derivative is a watermarked proof.
	 * @param string   $watermark_text Watermark text for proofs ('' for the default label).
	 * @return true|\WP_Error True on success, or an error.
	 */
	private static function render_clean_derivative(
		string $src_path,
		string $mime,
		$destination,
		bool $is_proof,
		string $watermark_text
	): true|\WP_Error {
		if ( class_exists( \Imagick::class ) && 'image/tiff' === $mime ) {
			$original_limits = array();
			try {
				$budget = self::image_budget();
				$caps   = array(
					\Imagick::RESOURCETYPE_MEMORY => $budget,
					\Imagick::RESOURCETYPE_AREA   => min( self::upload_limits()['pixels'], intdiv( $budget, 8 ) ),
					\Imagick::RESOURCETYPE_MAP    => 0,
					\Imagick::RESOURCETYPE_DISK   => 0,
				);
				foreach ( $caps as $type => $cap ) {
					$current = \Imagick::getResourceLimit( $type );
					if ( $current > $cap ) {
						$original_limits[ $type ] = $current;
						if ( ! \Imagick::setResourceLimit( $type, $cap ) ) {
							return new \WP_Error( 'imagick_failed' );
						}
					}
				}
				$img = new \Imagick( $src_path . '[0]' );
				$img->stripImage();
				if ( $is_proof ) {
					$img->thumbnailImage( 1800, 1800, true );
					$draw = new \ImagickDraw();
					$draw->setFillColor( new \ImagickPixel( 'rgba(255, 255, 255, 0.55)' ) );
					$draw->setStrokeColor( new \ImagickPixel( 'rgba(0, 0, 0, 0.45)' ) );
					$draw->setFontSize( 34 );
					$draw->setGravity( \Imagick::GRAVITY_CENTER );
					$img->annotateImage( $draw, 0, 0, -25, '' !== $watermark_text ? $watermark_text : 'PROOF' );
					$img->setImageFormat( 'jpeg' );
					$img->setImageCompressionQuality( 84 );
				}
				$saved = $img->writeImageFile( $destination );
				$img->clear();
				return $saved ? true : new \WP_Error( 'imagick_failed' );
			} catch ( \Throwable ) {
				return new \WP_Error( 'imagick_failed', __( 'Failed to process TIFF image safely.', 'aperture-core' ) );
			} finally {
				unset( $img );
				foreach ( $original_limits as $type => $limit ) {
					\Imagick::setResourceLimit( $type, $limit );
				}
			}
		}

		$src = match ( $mime ) {
			'image/jpeg' => @imagecreatefromjpeg( $src_path ),
			'image/png'  => @imagecreatefrompng( $src_path ),
			default      => false,
		};

		if ( ! $src instanceof \GdImage ) {
			return new \WP_Error( 'gd_decode_failed', __( 'Could not decode uploaded image.', 'aperture-core' ) );
		}

		$src_w = imagesx( $src );
		$src_h = imagesy( $src );

		$target_w = $src_w;
		$target_h = $src_h;
		if ( $is_proof && 1800 < max( $src_w, $src_h ) ) {
			$ratio    = 1800 / max( $src_w, $src_h );
			$target_w = max( 1, (int) round( $src_w * $ratio ) );
			$target_h = max( 1, (int) round( $src_h * $ratio ) );
		}

		$canvas = imagecreatetruecolor( $target_w, $target_h );
		if ( ! $canvas instanceof \GdImage ) {
			return new \WP_Error( 'gd_canvas_failed', __( 'Insufficient memory to allocate clean image buffer.', 'aperture-core' ) );
		}

		if ( ! $is_proof && 'image/png' === $mime ) {
			imagealphablending( $canvas, false );
			imagesavealpha( $canvas, true );
			$transparent = imagecolorallocatealpha( $canvas, 0, 0, 0, 127 );
			imagefilledrectangle( $canvas, 0, 0, $target_w, $target_h, $transparent );
		} else {
			$bg = imagecolorallocate( $canvas, 255, 255, 255 );
			imagefilledrectangle( $canvas, 0, 0, $target_w, $target_h, $bg );
		}

		imagecopyresampled( $canvas, $src, 0, 0, 0, 0, $target_w, $target_h, $src_w, $src_h );
		unset( $src );

		if ( $is_proof ) {
			self::apply_gd_watermark( $canvas, $target_w, $target_h, '' !== $watermark_text ? $watermark_text : 'STUDIO PROOF' );
			$saved = imagejpeg( $canvas, $destination, 84 );
		} elseif ( 'image/png' === $mime ) {
			$saved = imagepng( $canvas, $destination, 6 );
		} else {
			$saved = imagejpeg( $canvas, $destination, 92 );
		}

		unset( $canvas );

		return $saved ? true : new \WP_Error( 'gd_write_failed', __( 'Failed to write sanitized derivative image.', 'aperture-core' ) );
	}

	/**
	 * Tile a diagonal watermark label across a proof canvas.
	 *
	 * @param \GdImage $canvas Destination image.
	 * @param int      $w      Canvas width in pixels.
	 * @param int      $h      Canvas height in pixels.
	 * @param string   $text   Watermark text.
	 */
	private static function apply_gd_watermark( \GdImage $canvas, int $w, int $h, string $text ): void {
		imagealphablending( $canvas, true );
		$band_half = max( 22, (int) round( $h * 0.06 ) );
		$mid_y     = (int) round( $h / 2 );

		$overlay = imagecolorallocatealpha( $canvas, 18, 18, 18, 72 );
		$line    = imagecolorallocatealpha( $canvas, 255, 255, 255, 75 );
		$fg      = imagecolorallocatealpha( $canvas, 255, 255, 255, 32 );

		imagefilledrectangle( $canvas, 0, max( 0, $mid_y - $band_half ), $w, min( $h, $mid_y + $band_half ), $overlay );
		imageline( $canvas, 0, 0, $w, $h, $line );
		imageline( $canvas, 0, $h, $w, 0, $line );

		$clean_text = preg_replace( '/[^\x20-\x7E]/', ' ', $text ) ?? 'PROOF';
		$label      = strtoupper( trim( $clean_text ) );
		if ( '' === $label ) {
			$label = 'PROOF';
		}

		$font   = 5;
		$char_w = imagefontwidth( $font );
		$char_h = imagefontheight( $font );
		$text_w = strlen( $label ) * $char_w;

		$step_x = max( $text_w + 60, 220 );
		$step_y = max( (int) round( $h / 4 ), 110 );

		for ( $y = (int) round( $step_y / 2 ); $y < $h; $y += $step_y ) {
			for ( $x = 24; $x < $w; $x += $step_x ) {
				imagestring( $canvas, $font, $x, max( 4, $y - (int) ( $char_h / 2 ) ), $label, $fg );
			}
		}
	}

	/** Exclusive byte ceiling for both source files combined and the completed ZIP. */
	public static function zip_limit(): int {
		return self::ZIP_LIMIT;
	}

	/**
	 * Build a private ZIP from the exact reviewed entries, outside the project lock.
	 *
	 * @param int   $project_id Authorized project.
	 * @param int   $revision   Approved round.
	 * @param array $entries    Ordered manifest from the release plan.
	 * @phpstan-param list<array{derivative_rel_path:string,archive_entry_name:string,byte_size:int,mime_type:string}> $entries
	 * @return array{key:string,handle:\SplFileObject}|\WP_Error Pinned staging file.
	 */
	public static function build_release_zip( int $project_id, int $revision, array $entries ): array|\WP_Error {
		if ( ! $entries ) {
			return new \WP_Error( 'empty_release' );
		}
		$total = array_sum( array_column( $entries, 'byte_size' ) );
		if ( $total >= self::ZIP_LIMIT ) {
			return new \WP_Error( 'zip_budget_exceeded' );
		}
		$zip_rel  = sprintf( 'archives/p%d/release-r%d-%s.tmp', $project_id, $revision, bin2hex( random_bytes( 12 ) ) );
		$zip_dest = Security::resolve_project_path( $project_id, 'archives', $zip_rel, false );
		if ( is_wp_error( $zip_dest ) ) {
			return $zip_dest;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Some hosts cannot report free space. Never expose the private path.
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( dirname( $zip_dest ) ) : false;
		if ( false === $free ) {
			error_log( 'Aperture: archive free space unavailable. Skipping disk preflight.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Fixed operational message.
		} elseif ( $free < $total + 32 * 1048576 ) {
			return new \WP_Error( 'zip_disk_space' );
		}

		$zip = new \ZipArchive();
		if ( true !== $zip->open( $zip_dest, \ZipArchive::CREATE | \ZipArchive::EXCL ) ) {
			return new \WP_Error( 'zip_open_failed' );
		}
		try {
			foreach ( $entries as $item ) {
				$file = self::open_private_file( $project_id, 'finals', $item['derivative_rel_path'] );
				$name = $item['archive_entry_name'];
				if ( ! $file || $file['size'] !== $item['byte_size'] || '' === $name || basename( $name ) !== $name
					|| str_contains( $name, '\\' ) || in_array( $name, array( '.', '..' ), true ) ) {
					$zip->unchangeAll();
					return new \WP_Error( 'release_plan_stale' );
				}
				// Open now, not lazily by filename during close. Never overwrite an earlier entry.
				$path = $file['handle']->getPathname();
				$stat = $file['handle']->fstat();
				if ( ! $zip->addFile( $path, $name, 0, 0, \ZipArchive::FL_OPEN_FILE_NOW )
					|| ( 'image/jpeg' === $item['mime_type'] && ! $zip->setCompressionName( $name, \ZipArchive::CM_STORE ) ) ) {
					$zip->unchangeAll();
					return new \WP_Error( 'zip_entry_failed' );
				}
				clearstatcache( true );
				$after = lstat( $path );
				if ( ! $after || $after['dev'] !== $stat['dev'] || $after['ino'] !== $stat['ino'] || 1 !== $after['nlink'] || realpath( $path ) !== $path ) {
					$zip->unchangeAll();
					return new \WP_Error( 'release_plan_stale' );
				}
			}
			if ( $zip->close() && @chmod( $zip_dest, 0640 ) ) {
				$staged = self::open_private_file( $project_id, 'archives', $zip_rel );
				if ( null !== $staged && $staged['size'] >= self::ZIP_LIMIT ) {
					// Release the handle so the existing failure cleanup removes the archive.
					unset( $staged );
					return new \WP_Error( 'zip_budget_exceeded' );
				}
				if ( null !== $staged ) {
					return array(
						'key'    => $zip_rel,
						'handle' => $staged['handle'],
					);
				}
			}
		} catch ( \Throwable ) {
			return new \WP_Error( 'zip_entry_failed', __( 'Could not package the final image.', 'aperture-core' ) );
		} finally {
			unset( $zip );
			if ( ! isset( $staged ) && Security::resolve_project_path( $project_id, 'archives', $zip_rel ) === $zip_dest ) {
				wp_delete_file( $zip_dest );
			}
		}
		return new \WP_Error( 'zip_close_failed', __( 'Failed finalizing gallery ZIP archive.', 'aperture-core' ) );
	}

	/**
	 * Reject a replaced or linked staging file before promotion or cleanup.
	 *
	 * @param int            $project_id Project owning the attempt.
	 * @param string         $key        Current archive key.
	 * @param \SplFileObject $handle     Descriptor pinned after ZIP close.
	 */
	public static function archive_path( int $project_id, string $key, \SplFileObject $handle ): ?string {
		$path = Security::resolve_project_path( $project_id, 'archives', $key );
		if ( ! is_string( $path ) ) {
			return null;
		}
		$stat = lstat( $path );
		$held = $handle->fstat();
		return false !== $stat && 1 === $stat['nlink'] && $stat['dev'] === $held['dev'] && $stat['ino'] === $held['ino'] && $stat['size'] > 0 ? $path : null;
	}

	/**
	 * Promote in the same private directory and verify the original descriptor.
	 *
	 * @param int            $project_id Project owning the attempt.
	 * @param string         $key        Updated immediately after promotion.
	 * @param \SplFileObject $handle     Descriptor pinned after ZIP close.
	 */
	public static function promote_archive( int $project_id, string &$key, \SplFileObject $handle ): bool {
		$source = self::archive_path( $project_id, $key, $handle );
		$final  = substr( $key, 0, -4 ) . '.zip';
		$target = Security::resolve_project_path( $project_id, 'archives', $final, false );
		if ( null === $source || ! str_ends_with( $key, '.tmp' ) || ! is_string( $target ) || dirname( $source ) !== dirname( $target ) ) {
			return false;
		}
		if ( ! rename( $source, $target ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Same-directory atomic promotion requires a local rename.
			return false;
		}
		$key = $final;
		return self::archive_path( $project_id, $key, $handle ) === $target;
	}

	/**
	 * Bind the opened descriptor to the checked directory entry.
	 *
	 * @param int    $project_id Authorized project.
	 * @param string $category   Expected media directory.
	 * @param string $key        Relative storage key.
	 * @return array{handle:\SplFileObject,size:positive-int}|null
	 */
	public static function open_private_file( int $project_id, string $category, string $key ): ?array {
		$path = Security::resolve_project_path( $project_id, $category, $key );
		if ( is_wp_error( $path ) || ! is_readable( $path ) ) {
			return null;
		}

		$before = lstat( $path );
		try {
			$handle = new \SplFileObject( $path, 'rb' );
			$stat   = $handle->fstat();
		} catch ( \RuntimeException ) {
			return null;
		}

		clearstatcache( true );
		if ( false === $before || realpath( $path ) !== $path ||
			0100000 !== ( $stat['mode'] & 0170000 ) || 1 !== $stat['nlink'] || 1 > $stat['size'] ||
			$before['dev'] !== $stat['dev'] || $before['ino'] !== $stat['ino'] ) {
			return null;
		}
		return array(
			'handle' => $handle,
			'size'   => $stat['size'],
		);
	}

	/**
	 * Stream only the verified bytes, without reopening the storage path.
	 *
	 * @param array  $file              Verified private file.
	 * @param string $mime_type         Response type.
	 * @param string $download_filename Client filename.
	 * @param bool   $inline            Display inline.
	 * @phpstan-param array{handle:\SplFileObject,size:positive-int} $file
	 */
	public static function stream_private_file(
		array $file,
		string $mime_type,
		string $download_filename,
		bool $inline
	): never {
		Security::require_secure_transport();
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		Security::send_private_nocache_headers();
		$remaining = $file['size'];
		header( 'Content-Type: ' . $mime_type );
		header( 'Content-Length: ' . $remaining );

		$safe_name = sanitize_file_name( $download_filename );
		$disp      = $inline ? 'inline' : 'attachment';
		header( sprintf( 'Content-Disposition: %s; filename="%s"', $disp, $safe_name ) );

		while ( $remaining > 0 ) {
			$chunk = $file['handle']->fread( min( 65536, $remaining ) );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$remaining -= strlen( $chunk );
			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Raw binary file payload streamed to the client; escaping would corrupt the download.
			flush();
		}
		exit;
	}
}
