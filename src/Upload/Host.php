<?php
/**
 * Bind disposable transfers to an operator-reviewed site.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Upload;

use ApertureCore\Storage\Local;
use RuntimeException;

/** Enforce the approved local profile and request ceilings. */
final readonly class Host {
	/**
	 * Load a pinned approval from the disposable site's configuration.
	 *
	 * @throws RuntimeException Missing or unsafe configuration.
	 */
	public function __construct() {
		$profile = defined( 'APERTURE_UPLOAD_LAB' ) ? constant( 'APERTURE_UPLOAD_LAB' ) : null;
		if ( ! Uploads::enabled() || ! is_array( $profile ) || ! defined( 'APERTURE_PRIVATE_ROOT' )
			|| ! is_string( APERTURE_PRIVATE_ROOT ) || ! function_exists( 'posix_geteuid' )
			|| true !== ( $profile['trusted'] ?? null ) || ! is_array( $profile['served'] ?? null )
			|| ! $profile['served'] || ! is_array( $profile['approval'] ?? null ) ) {
			throw new RuntimeException( 'blocked' );
		}
		foreach ( array( 'quota', 'scratch', 'chunk', 'file' ) as $field ) {
			if ( ! is_int( $profile[ $field ] ?? null ) || $profile[ $field ] < 1 ) {
				throw new RuntimeException( 'blocked' );
			}
		}
		$approval = $profile['approval'];
		$site     = site_url();
		$revision = $profile['revision'] ?? null;
		$root     = $approval['root_id'] ?? null;
		if ( ! is_string( $revision ) || ! is_string( $root ) || ! is_int( $approval['dev'] ?? null )
			|| ! is_int( $approval['ino'] ?? null ) || ! is_int( $approval['uid'] ?? null )
			|| ( $approval['site'] ?? null ) !== $site || ( $approval['revision'] ?? null ) !== $revision
			|| ! array_key_exists( 'group', $approval ) || null !== $approval['group'] ) {
			throw new RuntimeException( 'blocked' );
		}
		$served = array();
		foreach ( $profile['served'] as $tree ) {
			if ( ! is_string( $tree ) ) {
				throw new RuntimeException( 'blocked' );
			}
			$served[] = $tree;
		}
		$uploads = wp_get_upload_dir();
		$core    = constant( 'ABSPATH' );
		$content = constant( 'WP_CONTENT_DIR' );
		if ( $uploads['error'] || ! is_string( $core ) || ! is_string( $content ) ) {
			throw new RuntimeException( 'blocked' );
		}
		$binding     = array(
			'site'     => $site,
			'revision' => $revision,
			'group'    => null,
		);
		$approval    = $binding + array(
			'root_id' => $root,
			'uid'     => $approval['uid'],
			'dev'     => $approval['dev'],
			'ino'     => $approval['ino'],
		);
		$this->local = new Local(
			$approval,
			static fn() => $binding + array(
				'uid'     => posix_geteuid(),
				'core'    => $core,
				'content' => $content,
				'uploads' => $uploads['basedir'],
				'served'  => $served,
				'trusted' => true,
			)
		);
		$this->local->verify_root( $approval );
		$this->root    = hash( 'sha256', (string) wp_json_encode( $approval, JSON_THROW_ON_ERROR ) );
		$this->quota   = $profile['quota'];
		$this->scratch = $profile['scratch'];
		$this->file    = min( Chunk_Plan::MAX_BYTES, $profile['file'] );
		$memory        = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		$chunk         = min( Chunk_Plan::MAX_CHUNK_BYTES, $profile['chunk'], intdiv( $memory - memory_get_usage( true ), 4 ) );
		foreach ( array( 'upload_max_filesize', 'post_max_size' ) as $limit ) {
			$bytes = wp_convert_hr_to_bytes( (string) ini_get( $limit ) );
			if ( $bytes > 0 ) {
				$chunk = min( $chunk, $bytes - 65536 );
			}
		}
		if ( $chunk < 1 ) {
			throw new RuntimeException( 'blocked' );
		}
		$this->chunk = $chunk;
	}

	/**
	 * Verified storage.
	 *
	 * @var Local
	 */
	public Local $local;
	/**
	 * Immutable binding digest.
	 *
	 * @var string
	 */
	public string $root;
	/**
	 * Studio quota in bytes.
	 *
	 * @var int
	 */
	public int $quota;
	/**
	 * Reserved working space in bytes.
	 *
	 * @var int
	 */
	public int $scratch;
	/**
	 * Effective file limit.
	 *
	 * @var int
	 */
	public int $file;
	/**
	 * Effective request payload limit.
	 *
	 * @var int
	 */
	public int $chunk;
}
