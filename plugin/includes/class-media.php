<?php
/**
 * Private session media storage.
 *
 * @package Aperture
 */

declare(strict_types=1);

namespace Aperture;

defined( 'ABSPATH' ) || exit;

/**
 * Resolve every file beneath a verified, non-public project directory.
 */
final class Media {

	/**
	 * Get the directory saved in the Aperture settings.
	 */
	public static function configured_root(): string {
		$settings = get_option( 'aperture_settings' );
		$path     = is_array( $settings ) ? $settings['storage_root'] ?? null : null;
		return is_string( $path ) ? $path : '';
	}

	/**
	 * Reject unresolved roots and overlap in either direction.
	 *
	 * @param string $path Existing absolute private storage directory.
	 */
	public static function root( string $path ): string|false {
		if ( '' === $path || wp_is_stream( $path ) || ! path_is_absolute( $path ) || is_link( untrailingslashit( $path ) ) || ! is_dir( $path ) ) {
			return false;
		}
		$root = realpath( $path );
		if ( false === $root || ! is_readable( $root ) ) {
			return false;
		}
		$document = isset( $_SERVER['DOCUMENT_ROOT'] ) && is_string( $_SERVER['DOCUMENT_ROOT'] )
			? sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) : '';
		$extra    = apply_filters( 'aperture_additional_public_roots', array() );
		if ( ! is_array( $extra ) ) {
			return false;
		}
		foreach ( array_merge( array( ABSPATH, $document, WP_CONTENT_DIR ), $extra ) as $public ) {
			if ( ! is_string( $public ) || '' === $public || ! is_dir( $public ) ) {
				return false;
			}
			$resolved = realpath( $public );
			if ( false === $resolved || self::overlap( $root, $resolved ) || self::overlap( $path, $public ) ) {
				return false;
			}
		}
		return $root;
	}

	/**
	 * Compare complete path components.
	 *
	 * @param string $first  Private directory.
	 * @param string $second Public directory.
	 */
	private static function overlap( string $first, string $second ): bool {
		$first  = trailingslashit( wp_normalize_path( $first ) );
		$second = trailingslashit( wp_normalize_path( $second ) );
		return str_starts_with( $first, $second ) || str_starts_with( $second, $first );
	}

	/**
	 * Check each existing parent before creating the next component.
	 *
	 * @param int  $id     Project ID.
	 * @param bool $create Allow creating missing directories on upload.
	 */
	private static function directory( int $id, bool $create ): string|false {
		$path = self::root( self::configured_root() );
		if ( false === $path || $id < 1 ) {
			return false;
		}
		foreach ( array( 'sessions', (string) $id ) as $part ) {
			$path .= DIRECTORY_SEPARATOR . $part;
			if ( is_link( $path ) ) {
				return false;
			}
			if ( $create && ! is_dir( $path ) && ! wp_mkdir_p( $path ) ) {
				return false;
			}
			if ( ! is_dir( $path ) || realpath( $path ) !== $path ) {
				return false;
			}
		}
		return $path;
	}

	/**
	 * Return a verified local path for an existing JPEG.
	 *
	 * @param int    $id   Project ID.
	 * @param string $name Generated filename.
	 */
	public static function file( int $id, string $name ): string|false {
		if ( ! preg_match( '/^[a-f0-9]{32}\.jpg$/D', $name ) ) {
			return false;
		}
		$directory = self::directory( $id, false );
		if ( false === $directory ) {
			return false;
		}
		$path = $directory . DIRECTORY_SEPARATOR . $name;
		return ! is_link( $path ) && is_file( $path ) && is_readable( $path ) && realpath( $path ) === $path ? $path : false;
	}

	/**
	 * Write a new file without overwriting an existing cover.
	 *
	 * @param int    $id    Project ID.
	 * @param string $bytes Prepared JPEG.
	 */
	public static function store( int $id, string $bytes ): string|false {
		$directory = self::directory( $id, true );
		if ( false === $directory || ! wp_is_writable( $directory ) ) {
			return false;
		}
		$name   = bin2hex( random_bytes( 16 ) ) . '.jpg';
		$path   = $directory . DIRECTORY_SEPARATOR . $name;
		$handle = fopen( $path, 'xb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Exclusive local creation prevents overwriting another file.
		if ( false === $handle ) {
			return false;
		}
		$written = fwrite( $handle, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Write to the exclusively created file.
		$closed  = fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the exclusive file handle before publishing.
		if ( ! $closed || strlen( $bytes ) !== $written ) {
			self::remove( $id, $name );
			return false;
		}
		return $name;
	}

	/**
	 * Remove only a verified project file.
	 *
	 * @param int    $id   Project ID.
	 * @param string $name Generated filename.
	 */
	public static function remove( int $id, string $name ): void {
		$file = self::file( $id, $name );
		if ( false !== $file ) {
			wp_delete_file_from_directory( $file, dirname( $file ) );
		}
	}

	/**
	 * Stream a JPEG after client or administrator authorization.
	 *
	 * @param int    $id   Project ID.
	 * @param string $name Generated filename.
	 */
	public static function stream( int $id, string $name ): never {
		$file = self::file( $id, $name );
		if ( false === $file ) {
			status_header( 404 );
			exit;
		}
		status_header( 200 );
		header( 'Cache-Control: private, no-store' );
		header( 'X-Robots-Tag: noindex, nofollow, noarchive' );
		header( 'Content-Type: image/jpeg' );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Stream the verified local file without buffering it in memory.
		exit;
	}
}
