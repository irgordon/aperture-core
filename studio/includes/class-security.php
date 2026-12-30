<?php
/**
 * Security primitives for Aperture Core: capabilities, storage validation,
 * audit logging, and request throttling.
 *
 * @package ApertureCore
 */

declare(strict_types=1);

namespace ApertureCore;

defined( 'ABSPATH' ) || exit;

/**
 * Capability checks, private-storage enforcement, audit writer, and throttling.
 */
final class Security {

	public const CAP_PROJECTS = 'aperture_manage_projects';
	public const CAP_PAYMENTS = 'aperture_manage_payments';
	public const CAP_DELIVERY = 'aperture_manage_delivery';
	public const CAP_SETTINGS = 'aperture_manage_settings';

	/**
	 * Per-request correlation ID, generated lazily.
	 *
	 * @var string|null
	 */
	private static ?string $correlation_id = null;

	/**
	 * Classify the release itself. Project, approval and grant checks still apply.
	 *
	 * @param object|null $release Latest release for the current round.
	 */
	public static function release_status( ?object $release ): string {
		if ( null === $release ) {
			return 'none';
		}
		if ( null !== ( $release->revoked_at ?? null ) ) {
			return 'revoked';
		}
		$expiry = $release->expires_at ?? null;
		if ( ! is_string( $expiry ) || $expiry <= self::utc_now() ) {
			return 'expired';
		}
		$used  = filter_var( $release->download_count ?? null, FILTER_VALIDATE_INT );
		$limit = filter_var( $release->max_downloads ?? null, FILTER_VALIDATE_INT );
		return is_int( $used ) && is_int( $limit ) && $used >= 0 && $used < $limit ? 'active' : 'exhausted';
	}

	/**
	 * Current UTC timestamp in MySQL DATETIME format.
	 *
	 * @return string UTC timestamp.
	 */
	public static function utc_now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Correlation ID shared by every audit row written during this request.
	 *
	 * @return string 16-character hex correlation ID.
	 */
	public static function correlation_id(): string {
		if ( null === self::$correlation_id ) {
			self::$correlation_id = bin2hex( random_bytes( 8 ) );
		}
		return self::$correlation_id;
	}

	/**
	 * Reuse the nonce-bound form identifier for the manual payment receipt.
	 *
	 * @param string $operation Authenticated payment operation.
	 */
	public static function bind_payment_operation( string $operation ): void {
		if ( ! preg_match( '/\A[a-f0-9]{16}\z/', $operation ) ) {
			self::deny( 'invalid_payment_operation' );
		}
		self::$correlation_id = $operation;
	}

	/**
	 * Create the staff role if missing and repair its capabilities.
	 */
	public static function ensure_staff_role(): void {
		$role = get_role( 'aperture_staff' );
		if ( null === $role ) {
			add_role(
				'aperture_staff',
				__( 'Aperture Staff', 'aperture-core' ),
				array(
					'read'             => true,
					self::CAP_PROJECTS => true,
				)
			);
			return;
		}
		if ( ! $role->has_cap( 'read' ) ) {
			$role->add_cap( 'read', true );
		}
		if ( ! $role->has_cap( self::CAP_PROJECTS ) ) {
			$role->add_cap( self::CAP_PROJECTS, true );
		}
	}

	public const COMMITTED   = 'committed';
	public const ROLLED_BACK = 'rolled_back';
	public const UNCERTAIN   = 'uncertain';

	/**
	 * Whether this request owns a transaction boundary.
	 *
	 * @var bool
	 */
	private static bool $in_transaction = false;

	/**
	 * Receipt used to reconcile an unconfirmed commit.
	 *
	 * @var int
	 */
	private static int $receipt_id = 0;

	/**
	 * Run one non-nested unit. The callback must predicate every write on the
	 * supplied session token, check affected rows and return without exiting.
	 *
	 * @param callable(string):bool $work Guarded business writes and receipt.
	 * @throws \LogicException On nested entry.
	 * @throws \RuntimeException Caught locally to roll back rejected work.
	 * @return string One of COMMITTED, ROLLED_BACK or UNCERTAIN.
	 */
	public static function transaction( callable $work ): string {
		/**
		 * WordPress connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		if ( self::$in_transaction ) {
			throw new \LogicException( 'Nested Studio transaction.' );
		}
		self::$in_transaction = true;
		self::$receipt_id     = 0;
		$previous             = $wpdb->suppress_errors();
		$started              = false;
		$committing           = false;
		try {
			// Both engines reject SET TRANSACTION inside an existing transaction.
			// START alone would implicitly commit work belonging to another plugin.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection identity and autocommit must come from this session.
			$id = (int) $wpdb->get_var( 'SELECT CONNECTION_ID() WHERE @@autocommit = 1' );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Server guard against an implicit commit of another writer.
			if ( $id < 1 || false === $wpdb->query( 'SET TRANSACTION READ WRITE' ) ) {
				return self::ROLLED_BACK;
			}
			$token = bin2hex( random_bytes( 32 ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Begin the connection-local unit.
			if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
				return self::ROLLED_BACK;
			}
			$started = true;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bind writes to the original connection even on wpdb replay.
			if ( false === $wpdb->query( $wpdb->prepare( 'SET @ap_tx_token = IF(CONNECTION_ID() = %d, %s, NULL)', $id, $token ) ?? '' )
				|| ! self::same_transaction( $id, $token )
				|| false === $wpdb->query( 'SAVEPOINT ap_studio_guard' )
				|| ! $work( $token ) || ! self::statement_ok()
				|| false === $wpdb->query( 'RELEASE SAVEPOINT ap_studio_guard' )
				|| ! self::same_transaction( $id, $token ) ) {
				throw new \RuntimeException( 'Studio transaction refused.' );
			}
			$committing = true;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Commit on the verified session only.
			if ( false === $wpdb->query( 'COMMIT' ) || ! self::statement_ok() || ! self::same_transaction( $id, $token ) ) {
				throw new \RuntimeException( 'Commit unconfirmed.' );
			}
			return self::COMMITTED;
		} catch ( \Throwable ) {
			$message = 'Aperture: transaction outcome uncertain. Verify the business record before retrying.';
			try {
				if ( ! $started ) {
					return self::ROLLED_BACK;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Roll back before emitting a denial.
				$ended = false !== $wpdb->query( 'ROLLBACK' ) && self::statement_ok();
				if ( $ended && ! $committing ) {
					return self::ROLLED_BACK;
				}
				if ( $ended && self::$receipt_id > 0 ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recovery must observe the durable receipt directly.
					$receipt = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE id = %d AND correlation_id = %s AND outcome = 'commit'", Schema::table( 'audit' ), self::$receipt_id, self::correlation_id() ) );
					if ( $receipt === (string) self::$receipt_id ) {
						$message = 'Aperture: commit receipt found after connection loss. Check pending notifications.';
					}
				}
			} catch ( \Throwable ) {
				$message = 'Aperture: unable to verify transaction outcome. Review required.';
			}
			error_log( $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Fixed operational warning when database logging is unreliable.
			return self::UNCERTAIN;
		} finally {
			try {
				if ( $started ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Clear the connection-local guard before reuse.
					$wpdb->query( 'SET @ap_tx_token = NULL' );
				}
			} finally {
				self::$receipt_id     = 0;
				self::$in_transaction = false;
				$wpdb->suppress_errors( $previous );
			}
		}
	}

	/**
	 * Inspect the immediately preceding wpdb operation before another query resets it.
	 *
	 * @phpstan-impure
	 */
	public static function statement_ok(): bool {
		/**
		 * WordPress connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		return '' === $wpdb->last_error;
	}

	/**
	 * Check the physical session on both sides of COMMIT, including replay.
	 *
	 * @phpstan-impure
	 * @param int    $id    Original connection.
	 * @param string $token Scope secret.
	 */
	private static function same_transaction( int $id, string $token ): bool {
		/**
		 * WordPress connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Both checks require live identity and session state.
		return '1' === $wpdb->get_var( $wpdb->prepare( 'SELECT CONNECTION_ID() = %d AND @ap_tx_token = %s', $id, $token ) );
	}

	/**
	 * Serialize all owner entry points. Repair only the recorded owner on activation.
	 *
	 * @param int    $owner_id Eligible WordPress administrator.
	 * @param string $reason   Entry point.
	 */
	public static function provision_roles_and_owner( int $owner_id, string $reason ): bool {
		/**
		 * WordPress connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		if ( self::$in_transaction || $owner_id < 1 || ! user_can( $owner_id, 'manage_options' ) ) {
			return false;
		}
		$name = 'ap_owner_' . substr( hash( 'sha256', ( defined( 'DB_NAME' ) && is_string( DB_NAME ) ? DB_NAME : '' ) . ':' . $wpdb->prefix ), 0, 40 );
		$key  = bin2hex( random_bytes( 32 ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Serialize missing-option creation across workers.
		$id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT IF(GET_LOCK(%s, 5) = 1, CONNECTION_ID(), 0)', $name ) );
		if ( $id < 1 ) {
			return false;
		}
		try {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bind the claim guard to the actual lock holder.
			if ( false === $wpdb->query( $wpdb->prepare( 'SET @ap_lock_token = IF(CONNECTION_ID() = %d AND IS_USED_LOCK(%s) = CONNECTION_ID(), %s, NULL)', $id, $name, $key ) ?? '' ) ) {
				return false;
			}
			$actor  = 'user:' . get_current_user_id();
			$result = self::transaction(
				static function ( string $token ) use ( $owner_id, $reason, $key, $actor ): bool {
					/**
					 * WordPress connection.
					 *
					 * @var \wpdb $wpdb
					 */
					global $wpdb;
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check both WordPress table engines on the locked session.
					$engines = $wpdb->get_var(
						$wpdb->prepare(
							"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s, %s) AND ENGINE = 'InnoDB' AND @ap_lock_token = %s",
							$wpdb->options,
							$wpdb->usermeta,
							$key
						)
					);
					if ( '2' !== $engines || ! self::statement_ok() ) {
						return false;
					}
					$option = 'aperture_core_owner_id';
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A cached owner cannot serialize concurrent claims.
					$owner = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s FOR UPDATE', $wpdb->options, $option ) );
					if ( ! self::statement_ok() || ( null !== $owner && '0' !== $owner && ( 'activation' !== $reason || (string) $owner_id !== $owner ) ) ) {
						return false;
					}
					$new = null === $owner || '0' === $owner;
					if ( $new ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Recheck completion while holding the site lock.
						$complete = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s FOR UPDATE', $wpdb->options, 'aperture_onboarding_complete' ) );
						if ( ! self::statement_ok() || ( null !== $complete && '0' !== $complete ) ) {
							return false;
						}
						$claimed = null === $owner
							// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cache APIs cannot conditionally claim an absent option inside the transaction.
							? $wpdb->query( $wpdb->prepare( "INSERT INTO %i (option_name, option_value, autoload) SELECT %s, %d, 'no' FROM DUAL WHERE @ap_tx_token = %s AND @ap_lock_token = %s", $wpdb->options, $option, $owner_id, $token, $key ) ?? '' )
							: $wpdb->query( $wpdb->prepare( "UPDATE %i SET option_value = %d WHERE option_name = %s AND option_value = '0' AND @ap_tx_token = %s AND @ap_lock_token = %s", $wpdb->options, $owner_id, $option, $token, $key ) ?? '' );
						if ( 1 !== $claimed || ! self::statement_ok() ) {
							return false;
						}
					}
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock current capabilities and reject duplicate metadata.
					$meta = $wpdb->get_col( $wpdb->prepare( 'SELECT meta_value FROM %i WHERE user_id = %d AND meta_key = %s FOR UPDATE', $wpdb->usermeta, $owner_id, $wpdb->prefix . 'capabilities' ) );
					if ( ! self::statement_ok() || 1 !== count( $meta ) || ! is_string( $meta[0] ) ) {
						return false;
					}
					$caps = maybe_unserialize( $meta[0] );
					if ( ! is_array( $caps ) ) {
						return false;
					}
					$before = $caps;
					foreach ( array( self::CAP_PROJECTS, self::CAP_PAYMENTS, self::CAP_DELIVERY, self::CAP_SETTINGS ) as $cap ) {
						$caps[ $cap ] = true;
					}
					if ( $before !== $caps ) {
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Publish the owner and capabilities together, then invalidate user caches.
						$changed = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_value = %s WHERE user_id = %d AND meta_key = %s AND @ap_tx_token = %s AND @ap_lock_token = %s', $wpdb->usermeta, maybe_serialize( $caps ), $owner_id, $wpdb->prefix . 'capabilities', $token, $key ) ?? '' );
						if ( 1 !== $changed || ! self::statement_ok() ) {
							return false;
						}
					} elseif ( ! $new ) {
						return true;
					}
					return self::audit( $actor, 'studio.owner_designated', 'studio:1', 'commit', $new ? $reason : 'owner_repaired', $token );
				}
			);
			return self::COMMITTED === $result;
		} finally {
			try {
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( 'notoptions', 'options' );
				wp_cache_delete( 'aperture_core_owner_id', 'options' );
				clean_user_cache( $owner_id );
				if ( get_current_user_id() === $owner_id ) {
					wp_get_current_user()->for_site();
				}
			} finally {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Clear the session guard before handing off.
				$wpdb->query( 'SET @ap_lock_token = NULL' );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the site lock on this session.
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) );
			}
		}
	}

	/**
	 * Designated studio owner user ID (0 when unclaimed).
	 *
	 * @return int Owner user ID.
	 */
	public static function owner_id(): int {
		return (int) get_option( 'aperture_core_owner_id', 0 );
	}

	/**
	 * Whether the given (or current) user is the designated studio owner.
	 *
	 * @param int|null $user_id User ID, or null for the current user.
	 * @return bool True when the user is the designated owner.
	 */
	public static function is_owner( ?int $user_id = null ): bool {
		$uid   = $user_id ?? get_current_user_id();
		$owner = self::owner_id();
		return 0 < $uid && 0 < $owner && $uid === $owner;
	}

	/**
	 * Whether the current user is the owner holding the settings capability.
	 *
	 * @return bool True when settings may be managed.
	 */
	public static function can_manage_settings(): bool {
		return self::is_owner() && current_user_can( self::CAP_SETTINGS );
	}

	/**
	 * Whether the current user is the owner holding the payments capability.
	 *
	 * @return bool True when payments may be managed.
	 */
	public static function can_manage_payments(): bool {
		return self::is_owner() && current_user_can( self::CAP_PAYMENTS );
	}

	/**
	 * Whether a user may view a project (owner, or assigned staff with the projects capability).
	 *
	 * @param object   $project Project row.
	 * @param int|null $user_id User ID, or null for the current user.
	 * @return bool True when the user may access the project.
	 */
	public static function can_access_project( object $project, ?int $user_id = null ): bool {
		$uid = $user_id ?? get_current_user_id();
		if ( 0 >= $uid || ! user_can( $uid, self::CAP_PROJECTS ) ) {
			return false;
		}
		if ( self::is_owner( $uid ) ) {
			return true;
		}
		return (int) ( $project->assigned_staff_id ?? 0 ) === $uid;
	}

	/**
	 * Whether a user may deliver a project (owner, or staff with a named delivery grant).
	 *
	 * @param object   $project Project row.
	 * @param int|null $user_id User ID, or null for the current user.
	 * @return bool True when the user may deliver the project.
	 */
	public static function can_deliver_project( object $project, ?int $user_id = null ): bool {
		$uid = $user_id ?? get_current_user_id();
		if ( 0 >= $uid || ! self::can_access_project( $project, $uid ) || ! user_can( $uid, self::CAP_DELIVERY ) ) {
			return false;
		}
		if ( self::is_owner( $uid ) ) {
			return true;
		}
		return '1' === get_user_meta( $uid, 'aperture_delivery_grant', true );
	}

	/**
	 * Plugin settings merged over the seeded defaults.
	 *
	 * @return array<string, mixed> Settings map.
	 */
	public static function settings(): array {
		$raw      = get_option( 'aperture_core_settings', array() );
		$defaults = array(
			'studio_name'      => (string) get_bloginfo( 'name' ),
			'support_email'    => (string) get_bloginfo( 'admin_email' ),
			'watermark_text'   => ( (string) get_bloginfo( 'name' ) ) . ' · PROOF',
			'storage_root'     => dirname( untrailingslashit( ABSPATH ) ) . DIRECTORY_SEPARATOR . 'aperture-private',
			'max_upload_mb'    => 10,
			'invite_days'      => 14,
			'release_days'     => 14,
			'max_downloads'    => 5,
			'max_zip_mb'       => 128,
			'retention_days'   => 90,
			'contact_revision' => 1,
		);
		return is_array( $raw ) ? array_merge( $defaults, $raw ) : $defaults;
	}

	/**
	 * Compare HTTP origins using the effective port. Reject ambiguous authorities.
	 *
	 * @param string $url Absolute HTTP URL or serialized origin.
	 * @param bool   $bare Whether paths and queries are forbidden.
	 * @return array{string,string,int}|null
	 */
	private static function origin_tuple( string $url, bool $bare = false ): ?array {
		if ( preg_match( '/[\x00-\x20\x7f\\\\#]/', $url ) ) {
			return null;
		}
		$pattern = '~\A(https?)://([a-z0-9._-]+|\[[a-f0-9:]+\])(?::([1-9][0-9]{0,4}))?~i';
		if ( ! preg_match( $pattern, $url, $parts ) ) {
			return null;
		}
		$tail = substr( $url, strlen( $parts[0] ) );
		if ( '' !== $tail && ( $bare || ! str_starts_with( $tail, '/' ) ) ) {
			return null;
		}
		$scheme = strtolower( $parts[1] );
		$port   = isset( $parts[3] ) ? (int) $parts[3] : ( 'https' === $scheme ? 443 : 80 );
		return $port <= 65535 ? array( $scheme, strtolower( $parts[2] ), $port ) : null;
	}

	/**
	 * Read one printable ASCII request field without silently rewriting it.
	 *
	 * @param string $key Server field name.
	 */
	private static function request_field( string $key ): string {
		if ( ! isset( $_SERVER[ $key ] ) || ! is_string( $_SERVER[ $key ] ) ) {
			return '';
		}
		$value = filter_var( wp_unslash( $_SERVER[ $key ] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\A[!-~]+\z/' ) ) );
		return is_string( $value ) ? $value : '';
	}

	/** Return the exact request method, failing closed on absent input. */
	public static function request_method(): string {
		return self::request_field( 'REQUEST_METHOD' );
	}

	/** Accept HTTP only for explicitly configured, local loopback fixtures. */
	public static function transport_is_secure(): bool {
		if ( is_ssl() ) {
			return true;
		}
		if ( ! defined( 'APERTURE_CORE_ALLOW_LOOPBACK_HTTP' ) || true !== constant( 'APERTURE_CORE_ALLOW_LOOPBACK_HTTP' )
			|| 'local' !== wp_get_environment_type() ) {
			return false;
		}
		$peer = self::request_field( 'REMOTE_ADDR' );
		$host = self::request_field( 'HTTP_HOST' );
		if ( ! in_array( $peer, array( '127.0.0.1', '::1' ), true ) ) {
			return false;
		}
		$request = self::origin_tuple( 'http://' . $host, true );
		return null !== $request && in_array( $request[1], array( '127.0.0.1', '[::1]', 'localhost' ), true )
			&& self::origin_tuple( home_url( '/' ) ) === $request;
	}

	/** Build a private route on the configured site, retaining subdirectory installs. */
	public static function private_home_url(): string {
		return home_url( '/', ! is_ssl() && self::transport_is_secure() ? 'http' : 'https' );
	}

	/** Enforce transport at HTTP entrypoints only. */
	public static function require_secure_transport(): void {
		if ( ! self::transport_is_secure() ) {
			self::deny( 'transport' );
		}
	}

	/** Require positive evidence of same-origin submission alongside CSRF validation. */
	public static function request_origin_is_valid(): bool {
		$bare = array_key_exists( 'HTTP_ORIGIN', $_SERVER );
		if ( ! $bare && ! array_key_exists( 'HTTP_REFERER', $_SERVER ) ) {
			return false;
		}
		$url  = self::request_field( $bare ? 'HTTP_ORIGIN' : 'HTTP_REFERER' );
		$site = self::origin_tuple( self::private_home_url() );
		if ( null === $site ) {
			return false;
		}
		// A no-referrer HTML form can send Origin: null. Require browser
		// confirmation of same-origin navigation to the configured authority.
		if ( $bare && 'null' === $url ) {
			$authority = $site[0] . '://' . self::request_field( 'HTTP_HOST' );
			return 'same-origin' === self::request_field( 'HTTP_SEC_FETCH_SITE' )
				&& ! array_key_exists( 'HTTP_REFERER', $_SERVER )
				&& self::origin_tuple( $authority, true ) === $site;
		}
		return self::origin_tuple( $url, $bare ) === $site;
	}

	/** Enforce POST before any Studio admin action reads its payload. */
	public static function require_post(): void {
		self::require_secure_transport();
		if ( 'POST' !== self::request_method() ) {
			self::deny( 'invalid_method', 405 );
		}
	}

	/**
	 * Bind a random download secret to exactly one release under schema 1.0.0.
	 *
	 * @param string $secret     Lowercase hex secret.
	 * @param int    $release_id Issued release.
	 */
	public static function download_digest( string $secret, int $release_id ): string {
		return hash( 'sha256', 'ap_dl_v1|' . $secret . '|' . $release_id );
	}

	/**
	 * Read a strict form identifier for nonce verification before loading objects.
	 *
	 * @param string $key Expected field.
	 */
	public static function posted_identifier( string $key ): string {
		$value = filter_var( wp_unslash( $_POST[ $key ] ?? '' ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\A[a-zA-Z0-9_]+\z/' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Only the nonce and its scope may be read before verification.
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Reject malformed and out-of-range identifiers without coercion.
	 *
	 * @param string $key Form field.
	 */
	public static function posted_id( string $key ): int {
		$value = self::posted_identifier( $key );
		$id    = (int) $value;
		if ( 1 > $id || (string) $id !== $value ) {
			self::deny( 'project_scope_denied' );
		}
		return $id;
	}

	/**
	 * Require the result of WordPress nonce verification at the handler boundary.
	 *
	 * @param int|false $result WordPress tick or failure.
	 */
	public static function require_admin_nonce( int|false $result ): void {
		if ( ! in_array( $result, array( 1, 2 ), true ) ) {
			self::deny( 'nonce_invalid' );
		}
	}

	/**
	 * Deny without exposing database errors or writing to an unverified schema.
	 *
	 * @param string $reason Internal reason code only.
	 * @param int    $status HTTP denial status.
	 */
	public static function deny( string $reason, int $status = 403 ): never {
		/**
		 * WordPress database connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		self::send_private_nocache_headers();
		$logged = false;
		try {
			$previous = $wpdb->suppress_errors();
			try {
				$logged = true === Schema::maybe_upgrade()
					&& self::audit( 'wp:' . get_current_user_id(), 'request.denied', 'studio:0', 'deny', $reason );
			} finally {
				$wpdb->suppress_errors( $previous );
			}
		} catch ( \Throwable ) {
			// Never include exception text, request data, or SQL in the fallback.
			$logged = false;
		}
		if ( ! $logged ) {
			error_log( 'Aperture: request denied, audit unavailable.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Required redacted fallback when the audit store is unavailable.
		}
		status_header( in_array( $status, array( 403, 404, 405 ), true ) ? $status : 403 );
		if ( 405 === $status ) {
			header( 'portal_method' === $reason ? 'Allow: GET, POST' : 'Allow: POST' );
		}
		exit( esc_html__( 'Request denied.', 'aperture-core' ) );
	}

	/**
	 * Enforce SEC-016: exclude all private pages, metadata, streams, and errors from shared caches.
	 */
	public static function send_private_nocache_headers(): void {
		if ( headers_sent() ) {
			return;
		}
		nocache_headers();
		header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0' );
		header( 'Pragma: no-cache' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Frame-Options: SAMEORIGIN' );
		header( 'Referrer-Policy: no-referrer' );
	}

	/**
	 * Enforce SEC-006, SEC-009, OP-2: storage root must resolve outside ABSPATH and DOCUMENT_ROOT.
	 *
	 * @param string $raw_path         Candidate storage directory path.
	 * @param bool   $create_if_missing Create and harden the directory when it does not exist yet.
	 * @return string|\WP_Error Resolved absolute path, or an error.
	 */
	public static function validate_storage_root( string $raw_path, bool $create_if_missing = false ): string|\WP_Error {
		$trimmed = trim( $raw_path );
		if ( '' === $trimmed || str_contains( $trimmed, "\0" ) ) {
			return new \WP_Error( 'bad_storage_path', __( 'Storage directory path cannot be empty.', 'aperture-core' ) );
		}

		if ( is_link( untrailingslashit( $trimmed ) ) ) {
			return new \WP_Error( 'unusable_storage', __( 'Private storage cannot be a symbolic link.', 'aperture-core' ) );
		}

		if ( ! is_dir( $trimmed ) ) {
			if ( ! $create_if_missing ) {
				return new \WP_Error( 'missing_storage_dir', __( 'Configured private storage directory does not exist yet. Save settings to initialize it.', 'aperture-core' ) );
			}
			$parent      = dirname( $trimmed );
			$real_parent = realpath( $parent );
			if ( false === $real_parent || ! is_writable( $real_parent ) ) {
				return new \WP_Error( 'unwritable_parent', __( 'Parent directory does not exist or is not writable on this host.', 'aperture-core' ) );
			}
			if ( self::is_inside_webroot( $real_parent . DIRECTORY_SEPARATOR . basename( $trimmed ) ) ) {
				return new \WP_Error( 'public_storage_rejected', __( 'Private storage cannot be placed inside the public WordPress or document root.', 'aperture-core' ) );
			}
			if ( ! wp_mkdir_p( $trimmed ) ) {
				return new \WP_Error( 'mkdir_failed', __( 'Could not create the private storage directory.', 'aperture-core' ) );
			}
			@chmod( $trimmed, 0750 );
		}

		$real = realpath( $trimmed );
		if ( false === $real || ! is_dir( $real ) || ! is_writable( $real ) ) {
			return new \WP_Error( 'unusable_storage', __( 'Private storage directory could not be resolved or is not writable.', 'aperture-core' ) );
		}

		if ( self::is_inside_webroot( $real ) ) {
			return new \WP_Error( 'public_storage_rejected', __( 'Private storage resolves inside a public web directory and was rejected.', 'aperture-core' ) );
		}

		self::harden_directory( $real );
		return $real;
	}

	/**
	 * Whether a candidate path resolves inside ABSPATH or the server document root.
	 *
	 * @param string $candidate Path to test.
	 * @return bool True when the path is inside a public root.
	 */
	private static function is_inside_webroot( string $candidate ): bool {
		$norm_candidate = wp_normalize_path( untrailingslashit( $candidate ) ) . '/';

		$roots    = array();
		$real_abs = realpath( ABSPATH );
		if ( false !== $real_abs ) {
			$roots[] = wp_normalize_path( untrailingslashit( $real_abs ) ) . '/';
		}
		$doc_root = isset( $_SERVER['DOCUMENT_ROOT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wp_unslash() is applied in the same expression; the value is sanitized with sanitize_text_field() before use.
		if ( '' !== $doc_root ) {
			$real_doc = realpath( $doc_root );
			if ( false !== $real_doc ) {
				$roots[] = wp_normalize_path( untrailingslashit( $real_doc ) ) . '/';
			}
		}

		foreach ( $roots as $public_root ) {
			if ( str_starts_with( $norm_candidate, $public_root ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Write deny-all hardening files into a private directory.
	 *
	 * @param string $real_dir Resolved directory path.
	 */
	private static function harden_directory( string $real_dir ): void {
		$htaccess = $real_dir . DIRECTORY_SEPARATOR . '.htaccess';
		if ( ! is_link( $htaccess ) && ! file_exists( $htaccess ) ) {
			@file_put_contents( $htaccess, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
		}
		$index = $real_dir . DIRECTORY_SEPARATOR . 'index.php';
		if ( ! is_link( $index ) && ! file_exists( $index ) ) {
			@file_put_contents( $index, "<?php\nhttp_response_code(403);\nexit;\n" );
		}
	}

	/**
	 * Validated private storage root from settings.
	 *
	 * @return string|\WP_Error Resolved storage root, or an error.
	 */
	public static function get_storage_root(): string|\WP_Error {
		$settings = self::settings();
		return self::validate_storage_root( (string) $settings['storage_root'], false );
	}

	/**
	 * Check the exact generated directory before any file lookup or creation.
	 * resolve_contained_path() verifies each canonical parent and rejects links.
	 *
	 * @param int    $project_id Authorized project.
	 * @param string $category   Expected media directory.
	 * @param string $key        Relative storage key.
	 * @param bool   $must_exist Require an existing regular file.
	 * @return string|\WP_Error Verified path or a generic refusal.
	 */
	public static function resolve_project_path( int $project_id, string $category, string $key, bool $must_exist = true ): string|\WP_Error {
		if ( $project_id <= 0 || ! in_array( $category, array( 'proofs', 'finals', 'archives' ), true )
			|| dirname( $key ) !== $category . '/p' . $project_id ) {
			return new \WP_Error( 'storage_containment_denied', __( 'Protected asset file is unavailable.', 'aperture-core' ) );
		}

		return self::resolve_contained_path( $key, $must_exist );
	}

	/**
	 * Resolve relative server-generated key strictly inside the verified private storage root (SEC-009).
	 *
	 * @param string $rel_path   Relative storage key.
	 * @param bool   $must_exist Require the target file to exist.
	 * @return string|\WP_Error Resolved absolute path, or an error.
	 */
	public static function resolve_contained_path( string $rel_path, bool $must_exist = true ): string|\WP_Error {
		if ( ! preg_match( '#\A[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*\.[a-zA-Z0-9]+\z#', $rel_path ) ) {
			return new \WP_Error( 'invalid_rel_path', __( 'Invalid storage key.', 'aperture-core' ) );
		}

		clearstatcache( true );
		$dir = self::get_storage_root();
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}

		$parts = explode( '/', $rel_path );
		$leaf  = array_pop( $parts );
		$error = new \WP_Error( 'media_unavailable', __( 'Protected asset file is unavailable.', 'aperture-core' ) );
		foreach ( $parts as $part ) {
			$dir .= DIRECTORY_SEPARATOR . $part;
			if ( is_link( $dir ) ) {
				return $error;
			}
			if ( ! is_dir( $dir ) && ( $must_exist || ! wp_mkdir_p( $dir ) ) ) {
				return $error;
			}
			clearstatcache( true );
			if ( realpath( $dir ) !== $dir || ! is_dir( $dir ) ) {
				return $error;
			}
		}

		$file = $dir . DIRECTORY_SEPARATOR . $leaf;
		if ( is_link( $file ) || ( $must_exist ? ! is_file( $file ) || realpath( $file ) !== $file : file_exists( $file ) ) ) {
			return $error;
		}
		return $file;
	}

	/**
	 * Redacted audit writer (SEC-011, SEC-012): no PII, secrets, raw inputs, or file paths.
	 *
	 * @param string      $actor_ref   Actor reference (e.g. 'user:1', 'client:2').
	 * @param string      $action_key  Action key (e.g. 'release.manage').
	 * @param string      $subject_ref Subject reference (e.g. 'project:1').
	 * @param string      $outcome     Outcome token ('commit' or 'deny').
	 * @param string      $reason_code Reason code token.
	 * @param string|null $token Transaction guard for required receipts.
	 * @return bool True when the audit row was inserted.
	 */
	public static function audit(
		string $actor_ref,
		string $action_key,
		string $subject_ref,
		string $outcome,
		string $reason_code,
		?string $token = null
	): bool {
		/**
		 * WordPress connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;

		if ( ( null !== $token ) !== self::$in_transaction ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Receipt insert must check the session token in the same statement.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (occurred_utc, actor_ref, action_key, subject_ref, outcome, reason_code, correlation_id)
				SELECT %s, %s, %s, %s, %s, %s, %s FROM DUAL WHERE %d = 1 OR @ap_tx_token = %s',
				Schema::table( 'audit' ),
				self::utc_now(),
				substr( preg_replace( '/[^a-zA-Z0-9:_-]/', '', $actor_ref ) ?? 'unknown', 0, 64 ),
				substr( preg_replace( '/[^a-zA-Z0-9._-]/', '', $action_key ) ?? 'unknown', 0, 64 ),
				substr( preg_replace( '/[^a-zA-Z0-9:_-]/', '', $subject_ref ) ?? 'none', 0, 64 ),
				substr( preg_replace( '/[^a-z]/', '', $outcome ) ?? 'error', 0, 16 ),
				substr( preg_replace( '/[^a-zA-Z0-9._-]/', '', $reason_code ) ?? 'unspecified', 0, 64 ),
				self::correlation_id(),
				(int) ( null === $token ),
				$token ?? ''
			) ?? ''
		);

		if ( 1 !== $inserted || ! self::statement_ok() ) {
			return false;
		}
		if ( null !== $token ) {
			self::$receipt_id = $wpdb->insert_id;
		}
		return true;
	}

	/**
	 * Lightweight rate limiter for shared hosting (SEC-019).
	 *
	 * @param string $bucket_key     Logical bucket name.
	 * @param int    $limit          Maximum hits allowed inside the window.
	 * @param int    $window_seconds Window length in seconds.
	 * @return bool True when the request is within the limit.
	 */
	public static function throttle_check( string $bucket_key, int $limit, int $window_seconds ): bool {
		$raw_ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- wp_unslash() is applied in the same expression; the value is sanitized with sanitize_text_field() and validated as an IP below.
		$ip     = '' !== $raw_ip && false !== filter_var( $raw_ip, FILTER_VALIDATE_IP ) ? $raw_ip : '0.0.0.0';
		$hash   = substr( hash( 'sha256', $bucket_key . '|' . $ip ), 0, 32 );
		$key    = 'ap_rl_' . $hash;

		$state = get_transient( $key );
		$now   = time();

		if ( ! is_array( $state ) || $now >= ( $state['reset'] ?? 0 ) ) {
			set_transient(
				$key,
				array(
					'count' => 1,
					'reset' => $now + $window_seconds,
				),
				$window_seconds
			);
			return true;
		}

		if ( $limit <= ( $state['count'] ?? 0 ) ) {
			return false;
		}

		++$state['count'];
		set_transient( $key, $state, max( 1, (int) $state['reset'] - $now ) );
		return true;
	}
}
