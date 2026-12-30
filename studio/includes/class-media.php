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

	public const MAX_PIXELS    = 25_000_000; // 25 MP pixel budget for shared hosting memory protection
	public const MAX_ZIP_BYTES = 67_108_864; // 64 MB archive cap for synchronous shared-host ZIP builds

	private const ALLOWED_MIMES = array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/tiff' => 'tif',
	);

	/**
	 * Validate, store untouched original privately, and generate metadata-stripped derivative
	 * (watermarked proof for 'proof', clean delivery copy for 'final').
	 *
	 * @param int    $project_id      Project the asset belongs to.
	 * @param int    $revision        Proofing revision number.
	 * @param string $kind            Asset kind: 'proof' or 'final'.
	 * @param array  $file            One $_FILES entry (tmp_name is never unslashed; WordPress does not slash $_FILES).
	 * @param int    $parent_asset_id Parent proof asset ID for finals, 0 otherwise.
	 * @param string $expected_sha256 Optional expected SHA-256 hex digest to verify against.
	 * @return int|\WP_Error New asset ID, or an error.
	 */
	public static function ingest_upload(
		int $project_id,
		int $revision,
		string $kind,
		array $file,
		int $parent_asset_id = 0,
		string $expected_sha256 = ''
	): int|\WP_Error {
		if ( ! in_array( $kind, array( 'proof', 'final' ), true ) ) {
			return new \WP_Error( 'bad_kind', __( 'Invalid asset category.', 'aperture-core' ) );
		}

		$err = (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE );
		if ( UPLOAD_ERR_OK !== $err ) {
			return new \WP_Error( 'upload_error', sprintf( /* translators: %d: PHP upload error code. */ __( 'Upload failed with PHP code %d.', 'aperture-core' ), $err ) );
		}

		$tmp_name = (string) ( $file['tmp_name'] ?? '' );
		if ( '' === $tmp_name || ! is_uploaded_file( $tmp_name ) ) {
			return new \WP_Error( 'untrusted_upload', __( 'Upload temporary file verification failed.', 'aperture-core' ) );
		}

		$settings  = Security::settings();
		$max_bytes = max( 1, min( 32, (int) $settings['max_upload_mb'] ) ) * 1024 * 1024;
		$byte_size = (int) filesize( $tmp_name );
		if ( 0 >= $byte_size || $byte_size > $max_bytes ) {
			return new \WP_Error( 'size_limit', sprintf( /* translators: %d: Maximum upload size in megabytes. */ __( 'File exceeds the %d MB studio limit.', 'aperture-core' ), (int) $settings['max_upload_mb'] ) );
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

		$dims = @getimagesize( $tmp_name );
		if ( ! is_array( $dims ) || 0 >= $dims[0] || 0 >= $dims[1] ) {
			return new \WP_Error( 'corrupt_image', __( 'Image dimensions could not be verified.', 'aperture-core' ) );
		}

		$width  = (int) $dims[0];
		$height = (int) $dims[1];
		if ( self::MAX_PIXELS < ( $width * $height ) ) {
			return new \WP_Error( 'pixel_budget', __( 'Image exceeds the 25-megapixel shared-hosting safety budget. Resize locally before uploading.', 'aperture-core' ) );
		}

		if ( 'image/tiff' === $mime && ! imagick_tiff_available() ) {
			return new \WP_Error( 'tiff_unsupported', __( 'TIFF processing is unavailable; export JPEG or PNG locally before uploading.', 'aperture-core' ) );
		}

		$ext            = self::ALLOWED_MIMES[ $mime ];
		$orig_key       = sprintf( 'originals/p%d/%s.%s', $project_id, bin2hex( random_bytes( 16 ) ), $ext );
		$deriv_ext      = 'proof' === $kind ? 'jpg' : $ext;
		$deriv_folder   = 'proof' === $kind ? 'proofs' : 'finals';
		$derivative_key = sprintf( '%s/p%d/%s.%s', $deriv_folder, $project_id, bin2hex( random_bytes( 16 ) ), $deriv_ext );

		$orig_dest  = Security::resolve_contained_path( $orig_key, false );
		$deriv_dest = Security::resolve_project_path( $project_id, $deriv_folder, $derivative_key, false );
		if ( is_wp_error( $orig_dest ) ) {
			return $orig_dest;
		}
		if ( is_wp_error( $deriv_dest ) ) {
			return $deriv_dest;
		}

		$watermark = 'proof' === $kind ? (string) $settings['watermark_text'] : '';
		$rendered  = self::render_clean_derivative( $tmp_name, $mime, $deriv_dest, 'proof' === $kind, $watermark );
		if ( is_wp_error( $rendered ) ) {
			@unlink( $deriv_dest );
			return $rendered;
		}

		if ( ! @move_uploaded_file( $tmp_name, $orig_dest ) ) {
			@unlink( $deriv_dest );
			return new \WP_Error( 'store_failed', __( 'Could not commit private original file.', 'aperture-core' ) );
		}
		@chmod( $orig_dest, 0640 );
		@chmod( $deriv_dest, 0640 );

		$raw_label = sanitize_file_name( (string) ( $file['name'] ?? ( 'image.' . $ext ) ) );
		$label     = substr( '' !== $raw_label ? $raw_label : ( 'image.' . $ext ), 0, 180 );

		global $wpdb;
		$ok = $wpdb->insert(
			Schema::table( 'assets' ),
			array(
				'project_id'          => $project_id,
				'asset_kind'          => $kind,
				'parent_asset_id'     => $parent_asset_id,
				'proofing_revision'   => $revision,
				'display_label'       => $label,
				'mime_type'           => 'proof' === $kind ? 'image/jpeg' : $mime,
				'original_rel_path'   => $orig_key,
				'derivative_rel_path' => $derivative_key,
				'byte_size'           => (int) filesize( $deriv_dest ),
				'sha256_hex'          => $sha256,
				'width'               => $width,
				'height'              => $height,
				'created_at'          => Security::utc_now(),
			),
			array( '%d', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%d', '%s' )
		);

		if ( 1 !== $ok ) {
			@unlink( $orig_dest );
			@unlink( $deriv_dest );
			return new \WP_Error( 'db_insert_failed', __( 'Failed to catalog validated asset.', 'aperture-core' ) );
		}

		return (int) $wpdb->insert_id;
	}

	/**
	 * Re-encode onto a clean canvas to strip all EXIF/GPS/device metadata (PR-2) and watermark proofs.
	 *
	 * @param string $src_path       Source image path.
	 * @param string $mime           Detected MIME type.
	 * @param string $dest_path      Destination path for the derivative.
	 * @param bool   $is_proof       Whether this derivative is a watermarked proof.
	 * @param string $watermark_text Watermark text for proofs ('' for the default label).
	 * @return true|\WP_Error True on success, or an error.
	 */
	private static function render_clean_derivative(
		string $src_path,
		string $mime,
		string $dest_path,
		bool $is_proof,
		string $watermark_text
	): true|\WP_Error {
		if ( class_exists( \Imagick::class ) && 'image/tiff' === $mime ) {
			try {
				$img = new \Imagick( $src_path );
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
				$img->writeImage( $dest_path );
				$img->clear();
				return true;
			} catch ( \Throwable ) {
				return new \WP_Error( 'imagick_failed', __( 'Failed to process TIFF image safely.', 'aperture-core' ) );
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
			$saved = imagejpeg( $canvas, $dest_path, 84 );
		} elseif ( 'image/png' === $mime ) {
			$saved = imagepng( $canvas, $dest_path, 6 );
		} else {
			$saved = imagejpeg( $canvas, $dest_path, 92 );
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

	/**
	 * Build release-bound ZIP containing only metadata-stripped final copies from the exact manifest (DL-4, PR-2).
	 *
	 * @param int                $project_id   Project the release belongs to.
	 * @param int                $revision     Proofing revision number.
	 * @param array<int, object> $final_assets Final asset rows to package.
	 * @return array{key:string,handle:\SplFileObject}|\WP_Error Pinned, private staging file.
	 */
	public static function build_release_zip( int $project_id, int $revision, array $final_assets ): array|\WP_Error {
		if ( array() === $final_assets ) {
			return new \WP_Error( 'empty_release', __( 'No matched final images available to package.', 'aperture-core' ) );
		}

		$total_bytes = 0;
		$entries     = array();
		$used_names  = array();

		foreach ( $final_assets as $asset ) {
			$key  = (string) $asset->derivative_rel_path;
			$file = self::open_private_file( $project_id, 'finals', $key );
			if ( null === $file ) {
				return new \WP_Error( 'media_unavailable', __( 'Protected asset file is unavailable.', 'aperture-core' ) );
			}
			$size         = $file['size'];
			$total_bytes += $size;
			if ( self::MAX_ZIP_BYTES < $total_bytes ) {
				return new \WP_Error( 'zip_budget_exceeded', __( 'Gallery exceeds the 64 MB shared-hosting ZIP archive budget.', 'aperture-core' ) );
			}

			$base_name = sanitize_file_name( (string) $asset->display_label );
			if ( '' === $base_name ) {
				$base_name = 'photo-' . (int) $asset->id . '.jpg';
			}
			if ( isset( $used_names[ strtolower( $base_name ) ] ) ) {
				$base_name = ( (int) $asset->id ) . '-' . $base_name;
			}
			$used_names[ strtolower( $base_name ) ] = true;
			$entries[]                              = array(
				'file' => $file,
				'name' => $base_name,
			);
		}

		$zip_rel  = sprintf( 'archives/p%d/release-r%d-%s.tmp', $project_id, $revision, bin2hex( random_bytes( 12 ) ) );
		$zip_dest = Security::resolve_project_path( $project_id, 'archives', $zip_rel, false );
		if ( is_wp_error( $zip_dest ) ) {
			return $zip_dest;
		}

		$zip = new \ZipArchive();
		if ( true !== $zip->open( $zip_dest, \ZipArchive::CREATE | \ZipArchive::EXCL ) ) {
			return new \WP_Error( 'zip_open_failed', __( 'Could not create private ZIP archive.', 'aperture-core' ) );
		}

		try {
			foreach ( $entries as $item ) {
				$file = $item['file'];
				$data = $file['handle']->fread( $file['size'] );
				if ( false === $data || strlen( $data ) !== $file['size'] || ! $zip->addFromString( $item['name'], $data ) ) {
					$zip->unchangeAll();
					return new \WP_Error( 'zip_entry_failed', __( 'Could not package the final image.', 'aperture-core' ) );
				}
				unset( $data );
			}
			if ( $zip->close() && @chmod( $zip_dest, 0640 ) ) {
				$staged = self::open_private_file( $project_id, 'archives', $zip_rel );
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
