<?php
/**
 * Passwordless client session access.
 *
 * @package Aperture
 */

declare(strict_types=1);

namespace Aperture;

defined( 'ABSPATH' ) || exit;

/**
 * Authenticate a single project on one configured host.
 */
final class Access {

	/**
	 * Bind every decision to the saved project and current entry point.
	 *
	 * @param array<string,string|null> $project   Live project row.
	 * @param bool                      $subdomain Dedicated client host.
	 */
	private function __construct( private array $project, private bool $subdomain ) {}

	/**
	 * Keep unknown projects private and reject unsupported request methods.
	 *
	 * @param string $slug      Requested project slug.
	 * @param bool   $subdomain Dedicated client host.
	 * @param string $route     Requested session route.
	 */
	public static function serve( string $slug, bool $subdomain, string $route ): never {
		global $wpdb;
		if ( ! $wpdb instanceof \wpdb || ! Database::is_current() ) {
			status_header( 404 );
			exit;
		}

		/**
		 * Public-facing details and authorization fields only.
		 *
		 * @var array<string,string|null>|null $project
		 */
		$project = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, slug, title, stage, outcome, session_type, scheduled_at, location, cover_file, cover_x, cover_y,
				agreement_signed_at, agreement_waived_at, deposit_confirmed_at, deposit_waived_at,
				access_hash, access_expires_at, access_revoked_at
				FROM %i WHERE slug = %s',
				$wpdb->prefix . 'aperture_sessions',
				$slug
			),
			ARRAY_A
		);
		if ( ! $project || $slug !== $project['slug'] ) {
			status_header( 404 );
			exit;
		}
		$exchange = 'session.action' === $route;
		$method   = $exchange ? 'POST' : 'GET';
		if ( $method !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			header( 'Allow: ' . $method );
			status_header( 405 );
			exit;
		}

		$access = new self( $project, $subdomain );
		if ( $exchange ) {
			$access->exchange();
		}
		if ( ! $access->authenticated() ) {
			if ( 'session.cover' === $route ) {
				status_header( 404 );
				exit;
			}
			$access->prompt( false );
		}

		$id   = (int) $project['id'];
		$name = (string) $project['cover_file'];
		if ( 'session.cover' === $route ) {
			Media::stream( $id, $name );
		}
		if ( false !== Media::file( $id, $name ) ) {
			$cover_url = Router::session_path( $subdomain ) . $slug . '/cover';
		}
		status_header( 200 );
		require dirname( __DIR__ ) . '/templates/portal.php';
		exit;
	}

	/**
	 * Separate cookies for each project and authentication phase.
	 *
	 * @param string $phase Cookie purpose.
	 */
	private function name( string $phase ): string {
		return 'aperture_' . $phase . '_' . $this->project['slug'];
	}

	/**
	 * Read only the cookie scoped to this project.
	 *
	 * @param string $phase Cookie purpose.
	 */
	private function cookie( string $phase ): string {
		$name = $this->name( $phase );
		return isset( $_COOKIE[ $name ] ) && is_string( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
	}

	/**
	 * Use host-only HTTPS cookies for both slash variants.
	 *
	 * @param string $phase   Cookie purpose.
	 * @param string $value   Cookie contents.
	 * @param int    $expires Absolute expiry.
	 */
	private function set_cookie( string $phase, string $value, int $expires ): void {
		setcookie(
			$this->name( $phase ),
			$value,
			array(
				'expires'  => $expires,
				'path'     => Router::session_path( $this->subdomain ),
				'secure'   => true,
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * Sign a purpose-specific, unambiguous sequence for this host and project.
	 *
	 * @param string $purpose Signature purpose.
	 * @param string ...$parts Additional signed fields.
	 */
	private function sign( string $purpose, string ...$parts ): string {
		$fields = array( 'aperture', $purpose, $this->project['id'], $this->project['slug'], Router::origin( $this->subdomain ), ...$parts );
		return hash_hmac( 'sha256', (string) wp_json_encode( $fields ), wp_salt( 'auth' ) );
	}

	/**
	 * A replacement key invalidates every earlier browser signature.
	 *
	 * @param string $payload Expiry and random browser nonce.
	 */
	private function signature( string $payload ): string {
		$fingerprint = $this->sign( 'fingerprint', (string) $this->project['access_hash'] );
		return $this->sign( 'session', $payload, $fingerprint );
	}

	/**
	 * Verify the browser and the live invitation independently on every request.
	 */
	private function authenticated(): bool {
		$cookie = $this->cookie( 's' );
		if ( ! Invitation::active( $this->project ) || ! preg_match( '/^(\d+)\.([a-f0-9]{32})\.([a-f0-9]{64})$/D', $cookie, $parts ) ) {
			return false;
		}
		return (int) $parts[1] > time() && hash_equals( $this->signature( $parts[1] . '.' . $parts[2] ), $parts[3] );
	}

	/**
	 * Reuse a short-lived browser nonce across tabs. Each form has its own deadline.
	 *
	 * @param bool $invalid Whether the submitted key failed.
	 */
	private function prompt( bool $invalid ): never {
		$expires = time() + 10 * MINUTE_IN_SECONDS;
		$browser = $this->cookie( 'p' );
		if ( ! preg_match( '/^[a-f0-9]{32}$/D', $browser ) ) {
			$browser = bin2hex( random_bytes( 16 ) );
		}
		$this->set_cookie( 'p', $browser, $expires );
		$token  = $expires . '.' . $this->sign( 'exchange', $browser, (string) $expires );
		$action = Router::session_path( $this->subdomain ) . $this->project['slug'] . '/action';
		status_header( $invalid ? 403 : 200 );
		require dirname( __DIR__ ) . '/templates/portal.php';
		exit;
	}

	/**
	 * Validate the browser-bound form before accepting an invitation.
	 *
	 * @param string $token Signed exchange form token.
	 */
	private function valid_form( string $token ): bool {
		$browser = $this->cookie( 'p' );
		return '' !== $browser && 1 === preg_match( '/^(\d+)\.([a-f0-9]{64})$/D', $token, $parts )
			&& (int) $parts[1] > time() && hash_equals( $this->sign( 'exchange', $browser, $parts[1] ), $parts[2] );
	}

	/**
	 * Exchange the key via the same POST for manual entry and automatic opening.
	 */
	private function exchange(): never {
		if ( Router::origin( $this->subdomain ) !== get_http_origin() ) {
			status_header( 403 );
			exit;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Signed anonymous exchange token, verified below.
		$token = isset( $_POST['token'] ) && is_string( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		if ( ! $this->valid_form( $token ) ) {
			$this->prompt( true );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Browser-bound form and exact origin verified above.
		$key = isset( $_POST['key'] ) && is_string( $_POST['key'] ) ? trim( wp_unslash( $_POST['key'] ) ) : '';
		if ( ! preg_match( '/^[A-Za-z0-9_-]{43}$/D', $key ) || ! Invitation::active( $this->project )
			|| ! hash_equals( (string) $this->project['access_hash'], hash( 'sha256', $key ) ) ) {
			$this->prompt( true );
		}
		$expires = min( time() + DAY_IN_SECONDS, (int) strtotime( $this->project['access_expires_at'] . ' UTC' ) );
		$payload = $expires . '.' . bin2hex( random_bytes( 16 ) );
		$this->set_cookie( 'p', '', time() - HOUR_IN_SECONDS );
		$this->set_cookie( 's', $payload . '.' . $this->signature( $payload ), $expires );
		wp_safe_redirect( Router::session_path( $this->subdomain ) . $this->project['slug'] . '/', 303, 'Aperture' );
		exit;
	}
}
