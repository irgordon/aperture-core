<?php
/**
 * Client portal routing and handlers for Aperture Core.
 *
 * @package ApertureCore
 */

declare(strict_types=1);

namespace ApertureCore;

defined( 'ABSPATH' ) || exit;

/**
 * Unauthenticated client portal: token exchange, OTP, selections, approvals, downloads.
 *
 * @phpstan-type PortalContext array{grant_id:int,session:\stdClass,project:\stdClass,client:\stdClass,csrf:string,purpose:string,release_id:int}
 */
final class Portal {

	private const SESSION_COOKIE = 'aperture_session';
	private const CSRF_COOKIE    = 'aperture_csrf';

	/**
	 * Register.
	 *
	 * @return void
	 */
	public static function register(): void {
		// Guard bearer URLs before WordPress canonical redirects can forward them.
		add_action( 'template_redirect', array( self::class, 'dispatch' ), 1 );
	}

	/**
	 * Entry point for every client-facing route.
	 *
	 * URL contract (fixed by Admin):
	 *  - Invite:   home_url('/') . '?aperture=portal&token=RAW'
	 *  - Download: home_url('/') . '?aperture=download&token=RAW'
	 *  - Clean portal (after exchange): home_url('/') . '?aperture=portal'
	 *
	 * A GET never consumes anything and never creates a session (DL-3).
	 * Only an explicit POST performs an exchange or a mutation.
	 *
	 * @return void
	 */
	public static function dispatch(): void {
		$route = isset( $_GET['aperture'] ) ? sanitize_key( wp_unslash( $_GET['aperture'] ) ) : '';
		if ( '' === $route && isset( $_POST['aperture'] ) && is_string( $_POST['aperture'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Routing/exchange reads only: GET is side-effect-free (DL-3) and the exchange is bound to the hashed invitation token plus throttling; no WordPress session or nonce exists pre-exchange (SECURITY.md client sessions).
			// Defensive twin of the query-string route: every portal form
			// carries ?aperture=… in its action URL, but a form that posts
			// the route as a hidden field still resolves (baseline E2E fix).
			$route = sanitize_key( wp_unslash( (string) $_POST['aperture'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Routing/exchange reads only: GET is side-effect-free (DL-3) and the exchange is bound to the hashed invitation token plus throttling; no WordPress session or nonce exists pre-exchange (SECURITY.md client sessions).
		}
		if ( ! in_array( $route, array( 'portal', 'download' ), true ) ) {
			return;
		}

		Security::require_secure_transport();
		Security::send_private_nocache_headers();

		$method = Security::request_method();
		$action = isset( $_REQUEST['aperture_action'] ) ? filter_var( wp_unslash( $_REQUEST['aperture_action'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\A[a-z_]+\z/' ) ) ) : '';
		if ( ! is_string( $action ) ) {
			Security::deny( 'invalid_action' );
		}
		if ( ! in_array( $action, array( '', 'proof' ), true ) ) {
			Security::require_post();
		} elseif ( ! in_array( $method, array( 'GET', 'POST' ), true ) ) {
			Security::deny( 'portal_method', 405 );
		}
		if ( 'POST' === $method && ! Security::request_origin_is_valid() ) {
			Security::deny( 'invalid_origin' );
		}
		if ( 'POST' === $method && 'continue' === $action ) {
			self::handle_exchange( $route );
		}
		if ( 'GET' === $method && isset( $_GET['token'] ) ) {
			$raw = filter_var( wp_unslash( $_GET['token'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\A[a-f0-9.]{64,84}\z/' ) ) );
			self::render_token_landing( $route, is_string( $raw ) ? $raw : '' );
		}

		$context = self::load_session_context();
		if ( null === $context ) {
			Security::deny( 'no_valid_session' );
		}
		if ( ! self::session_is_verified( $context ) ) {
			if ( 'GET' === $method && '' === $action && 'portal' === $route ) {
				self::render_otp_page( $context['csrf'] );
			}
			match ( $action ) {
				'otp_verify' => self::handle_otp_verify( $context ),
				'otp_resend' => self::handle_otp_resend( $context ),
				'logout'     => self::handle_logout( $context ),
				default      => Security::deny( 'otp_required' ),
			};
		}

		self::check_scope( $context, $action );
		if ( 'GET' === $method && 'proof' === $action ) {
			if ( 'invite' !== $context['purpose'] ) {
				Security::deny( 'grant_scope' );
			}
			self::stream_proof( $context );
		}
		if ( 'POST' === $method ) {
			match ( $action ) {
				'select'        => self::handle_select( $context ),
				'approve'       => self::handle_approve( $context ),
				'download_file' => self::handle_download_file( $context ),
				'download_zip'  => self::handle_download_zip( $context ),
				'logout'        => self::handle_logout( $context ),
				default         => Security::deny( 'invalid_action' ),
			};
		}

		self::render_hub( $context );
	}

	// ------------------------------------------------------------------
	// Token landing + exchange
	// ------------------------------------------------------------------

	/**
	 * GET landing for an emailed link. Checks current eligibility, consumes
	 * nothing, creates no session, and sets no cookie (DL-3).
	 *
	 * @param string $route Route.
	 * @param string $raw_token Raw token.
	 * @return never Result.
	 */
	private static function render_token_landing( string $route, string $raw_token ): never {
		if ( null === self::resolve_grant( $route, $raw_token ) ) {
			self::render_help_page();
		}

		$settings = Security::settings();
		$studio   = (string) $settings['studio_name'];

		self::page_open( $studio, 'download' === $route ? __( 'Your photos are ready', 'aperture-core' ) : __( 'Your photo proofs', 'aperture-core' ) );
		echo '<h1>' . esc_html( $studio ) . '</h1>';
		if ( 'download' === $route ) {
			echo '<p>' . esc_html__( 'Your finished photos are ready to download. Choose Continue to open your private download page.', 'aperture-core' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Your proofs are ready to review. Choose Continue to open your private gallery.', 'aperture-core' ) . '</p>';
		}
		// Route travels in the action URL's query string; the raw token
		// stays in the hidden POST field only, never in a POST target URL.
		echo '<form method="post" action="' . esc_url( add_query_arg( array( 'aperture' => $route ), Security::private_home_url() ) ) . '">';
		echo '<input type="hidden" name="aperture" value="' . esc_attr( $route ) . '">';
		echo '<input type="hidden" name="aperture_action" value="continue">';
		echo '<input type="hidden" name="token" value="' . esc_attr( $raw_token ) . '">';
		echo '<p><button type="submit">' . esc_html__( 'Continue', 'aperture-core' ) . '</button></p>';
		echo '</form>';
		self::page_close();
	}

	/**
	 * POST Continue: the explicit exchange. Creates a hashed session row and
	 * sets the session cookie, then redirects to the clean portal URL
	 * so the secret leaves the visible URL (SECURITY § Client sessions 2).
	 *
	 * Invitations and download grants remain reusable across devices until
	 * expiry or revocation. Each session must retain its originating grant.
	 *
	 * @param string $route Route.
	 * @return never Result.
	 */
	private static function handle_exchange( string $route ): never {
		if ( ! Security::throttle_check( 'portal_exchange', 20, 10 * MINUTE_IN_SECONDS ) ) {
			Security::audit( 'client:0', 'portal.exchange', 'portal:0', 'deny', 'throttled' );
			self::render_help_page();
		}

		$raw     = filter_var( wp_unslash( $_POST['token'] ?? '' ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\A[a-f0-9.]{64,84}\z/' ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Pre-session exchange authenticates the submitted bearer after transport and origin checks.
		$context = self::resolve_grant( $route, is_string( $raw ) ? $raw : '' );
		if ( null === $context ) {
			Security::deny( 'invalid_grant' );
		}
		self::create_session( $context );
	}

	/**
	 * Accept a canonical positive ID without truncating overflow.
	 *
	 * @param string $value Decimal digits.
	 */
	private static function positive_id( string $value ): int {
		$id = (int) $value;
		return 0 < $id && (string) $id === $value ? $id : 0;
	}

	/**
	 * Read a scalar database value without accepting absent or malformed fields.
	 *
	 * @param object $row   Database result.
	 * @param string $field Column name.
	 */
	private static function field( object $row, string $field ): string {
		$value = get_object_vars( $row )[ $field ] ?? null;
		return is_string( $value ) || is_int( $value ) ? (string) $value : '';
	}

	/**
	 * Validate the bearer identically for a read-only landing and POST exchange.
	 *
	 * @param string $route Portal or download.
	 * @param string $raw   Submitted credential.
	 * @return array{grant:object,project:object,client:object,release_id:int,expires:string}|null
	 */
	private static function resolve_grant( string $route, string $raw ): ?array {
		$purpose    = 'download' === $route ? 'download' : 'invite';
		$release_id = 0;
		if ( 'download' === $purpose ) {
			if ( ! preg_match( '/\A([a-f0-9]{64})\.([1-9][0-9]{0,18})\z/', $raw, $parts ) ) {
				return null;
			}
			$release_id = self::positive_id( $parts[2] );
			if ( 0 === $release_id ) {
				return null;
			}
			$digest = Security::download_digest( $parts[1], $release_id );
		} else {
			if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $raw ) ) {
				return null;
			}
			$digest = hash( 'sha256', $raw );
		}
		$grant = self::find_token( $digest, $purpose );
		return null === $grant ? null : self::grant_context( $grant, $purpose, $release_id );
	}

	/**
	 * Recheck live authority, including the current approval and release cap.
	 *
	 * @param object $grant      Originating grant.
	 * @param string $purpose    Expected purpose.
	 * @param int    $release_id Zero for invitations.
	 * @return array{grant:object,project:object,client:object,release_id:int,expires:string}|null
	 */
	private static function grant_context( object $grant, string $purpose, int $release_id ): ?array {
		if ( ! self::token_is_usable( $grant, $purpose ) ) {
			return null;
		}
		$project_id = self::positive_id( self::field( $grant, 'project_id' ) );
		$client_id  = self::positive_id( self::field( $grant, 'client_id' ) );
		$project    = self::load_project( $project_id );
		$client     = self::load_client( $client_id );
		if ( null === $project || null === $client || self::field( $project, 'client_id' ) !== (string) $client_id
			|| ! self::project_allows_token( $project, $purpose ) ) {
			return null;
		}
		$expires = self::field( $grant, 'expires_at' );
		if ( 'download' === $purpose ) {
			$release = self::active_release( $project );
			if ( null === $release || 0 >= $release_id || self::field( $release, 'id' ) !== (string) $release_id ) {
				return null;
			}
			$expires = min( $expires, self::field( $release, 'expires_at' ) );
		} elseif ( 'invite' !== $purpose || 0 !== $release_id ) {
			return null;
		}
		return array(
			'grant'      => $grant,
			'project'    => $project,
			'client'     => $client,
			'release_id' => $release_id,
			'expires'    => $expires,
		);
	}

	/**
	 * Project allows token.
	 *
	 * @param object $project Project.
	 * @param string $purpose Purpose.
	 * @return bool Result.
	 */
	private static function project_allows_token( object $project, string $purpose ): bool {
		$status = (string) $project->status;
		if ( 'download' === $purpose ) {
			return 'released' === $status;
		}
		return in_array( $status, array( 'proofing', 'approved', 'released' ), true );
	}

	/**
	 * Create the session row (hashes only) and cookies, then redirect clean.
	 *
	 * @param array{grant:object,project:object,client:object,release_id:int,expires:string} $context Validated grant.
	 */
	private static function create_session( array $context ): never {
		/**
		 * WordPress database connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;

		$token      = $context['grant'];
		$project    = $context['project'];
		$grant_id   = self::positive_id( self::field( $token, 'id' ) );
		$purpose    = self::field( $token, 'purpose' );
		$release_id = $context['release_id'];
		$raw_secret = bin2hex( random_bytes( 32 ) );
		$now        = Security::utc_now();
		$expires    = min( $context['expires'], gmdate( 'Y-m-d H:i:s', time() + 14 * DAY_IN_SECONDS ) );
		$expiry     = strtotime( $expires . ' UTC' );
		$needs_otp  = '1' === self::field( $project, 'require_otp' );
		if ( 0 === $grant_id || false === $expiry || $expiry <= time() ) {
			Security::deny( 'invalid_grant' );
		}

		$data = array(
			'project_id'    => (int) $project->id,
			'client_id'     => (int) $token->client_id,
			'purpose'       => 'session',
			'token_hash'    => self::session_digest( $raw_secret, $grant_id, $purpose, $release_id ),
			'csrf_hash'     => null,
			'otp_verified'  => $needs_otp ? 0 : 1,
			'attempt_count' => 0,
			'expires_at'    => $expires,
			'consumed_at'   => null,
			'revoked_at'    => null,
			'created_at'    => $now,
		);

		$inserted = $wpdb->insert(
			Schema::table( 'tokens' ),
			$data,
			array( '%d', '%d', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s' )
		);
		if ( 1 !== $inserted ) {
			Security::audit( 'client:' . (int) $token->client_id, 'portal.exchange', 'project:' . (int) $project->id, 'deny', 'session_insert_failed' );
			self::render_help_page();
		}

		$data['id'] = (int) $wpdb->insert_id;
		// The generated row ID is part of the verifier. Publish no cookie until it is stored.
		$data['csrf_hash'] = hash( 'sha256', self::csrf_secret( $raw_secret, $data['id'] ) );
		$updated           = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional initialization of an uncached custom session row requires its generated ID.
			Schema::table( 'tokens' ),
			array( 'csrf_hash' => $data['csrf_hash'] ),
			array(
				'id'         => $data['id'],
				'purpose'    => 'session',
				'token_hash' => $data['token_hash'],
				'csrf_hash'  => null,
				'revoked_at' => null,
			),
			array( '%s' ),
			array( '%d', '%s', '%s', '%s', '%s' )
		);
		if ( 1 !== $updated ) {
			Security::deny( 'csrf_setup_failed' );
		}
		$session = (object) $data;

		if ( $needs_otp && ! self::issue_otp( $session, $project, $context['client'] ) ) {
			Security::deny( 'otp_issue_failed' );
		}
		$cookie = sprintf( 'v1.%s.%d.%s.%d', $raw_secret, $grant_id, $purpose, $release_id );
		self::set_cookie( self::SESSION_COOKIE, $cookie, $expiry );
		self::clear_cookie( self::CSRF_COOKIE );
		Security::audit( 'client:' . self::field( $token, 'client_id' ), 'portal.exchange', 'project:' . self::field( $project, 'id' ), 'commit', 'session_created_from_' . $purpose );
		wp_safe_redirect( self::portal_url(), 303 );
		exit;
	}

	/**
	 * Authenticate every cookie component through the stored session digest.
	 *
	 * @param string $secret     Session secret.
	 * @param int    $grant_id   Parent token.
	 * @param string $purpose    Invitation or download.
	 * @param int    $release_id Exact release or zero.
	 */
	private static function session_digest( string $secret, int $grant_id, string $purpose, int $release_id ): string {
		return hash( 'sha256', sprintf( 'ap_sess_v1|%s|%d|%s|%d', $secret, $grant_id, $purpose, $release_id ) );
	}

	/**
	 * Scope creation and deletion identically on subdirectory installations.
	 *
	 * @param int $expiry Unix timestamp.
	 * @return array{expires:int,path:string,domain:string,secure:bool,httponly:true,samesite:'Lax'}
	 */
	private static function cookie_options( int $expiry ): array {
		return array(
			'expires'  => $expiry,
			'path'     => defined( 'COOKIEPATH' ) && is_string( COOKIEPATH ) && '' !== COOKIEPATH ? COOKIEPATH : '/',
			'domain'   => defined( 'COOKIE_DOMAIN' ) && is_string( COOKIE_DOMAIN ) ? COOKIE_DOMAIN : '',
			'secure'   => is_ssl(),
			'httponly' => true,
			'samesite' => 'Lax',
		);
	}

	/**
	 * Set cookie.
	 *
	 * @param string $name Name.
	 * @param string $value Value.
	 * @param int    $expiry Expiry.
	 * @return void
	 */
	private static function set_cookie( string $name, string $value, int $expiry ): void {
		setcookie( $name, $value, self::cookie_options( $expiry ) );
	}

	/**
	 * Clear cookie.
	 *
	 * @param string $name Name.
	 * @return void
	 */
	private static function clear_cookie( string $name ): void {
		setcookie( $name, '', self::cookie_options( time() - HOUR_IN_SECONDS ) );
	}

	/**
	 * Resolve the session cookie to its stored row + project + client.
	 * Every field is re-checked on every request (SEC-018).
	 *
	 * @return array|null
	 * @phpstan-return PortalContext|null
	 */
	private static function load_session_context(): ?array {
		$raw = filter_var( wp_unslash( $_COOKIE[ self::SESSION_COOKIE ] ?? '' ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\A[a-z0-9.]{1,120}\z/' ) ) );
		if ( ! is_string( $raw ) || ! preg_match( '/\Av1\.([a-f0-9]{64})\.([1-9][0-9]{0,18})\.(invite|download)\.(0|[1-9][0-9]{0,18})\z/', $raw, $parts ) ) {
			return null;
		}
		$grant_id   = self::positive_id( $parts[2] );
		$purpose    = $parts[3];
		$release_id = self::positive_id( $parts[4] );
		if ( 0 === $grant_id || (string) $release_id !== $parts[4] || ( 'invite' === $purpose ) !== ( 0 === $release_id ) ) {
			return null;
		}
		$digest  = self::session_digest( $parts[1], $grant_id, $purpose, $release_id );
		$session = self::find_token( $digest, 'session' );
		if ( null === $session || ! self::token_is_usable( $session, 'session' ) ) {
			return null;
		}
		/**
		 * WordPress database connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$grant = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d AND project_id = %d AND client_id = %d AND purpose = %s',
				Schema::table( 'tokens' ),
				$grant_id,
				self::positive_id( self::field( $session, 'project_id' ) ),
				self::positive_id( self::field( $session, 'client_id' ) ),
				$purpose
			)
		);
		$scope = is_object( $grant ) ? self::grant_context( $grant, $purpose, $release_id ) : null;
		if ( null === $scope || ! $session instanceof \stdClass || ! $scope['project'] instanceof \stdClass || ! $scope['client'] instanceof \stdClass ) {
			return null;
		}
		$session_id = self::positive_id( self::field( $session, 'id' ) );
		$csrf       = self::csrf_secret( $parts[1], $session_id );
		if ( 0 === $session_id || ! hash_equals( self::field( $session, 'csrf_hash' ), hash( 'sha256', $csrf ) ) ) {
			return null;
		}
		return array(
			'grant_id'   => $grant_id,
			'csrf'       => $csrf,
			'session'    => $session,
			'project'    => $scope['project'],
			'client'     => $scope['client'],
			'purpose'    => $purpose,
			'release_id' => $release_id,
		);
	}

	/**
	 * Reject stale forms and foreign identifiers before an operation is dispatched.
	 *
	 * @param array{project:object,purpose:string,release_id:int} $context Session scope.
	 * @param string                                              $action  Portal action.
	 */
	private static function check_scope( array $context, string $action ): void {
		$project = $context['project'];
		$fields  = array(
			'project_id'        => self::field( $project, 'id' ),
			'proofing_revision' => self::field( $project, 'proofing_revision' ),
			'release_id'        => (string) $context['release_id'],
		);
		foreach ( $fields as $key => $expected ) {
			if ( isset( $_REQUEST[ $key ] ) && filter_var( wp_unslash( $_REQUEST[ $key ] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\A[0-9]+\z/' ) ) ) !== $expected ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Reject conflicts before handler CSRF verification.
				Security::deny( 'proofing_revision' === $key ? 'revision_mismatch' : 'project_scope_denied' );
			}
		}
		if ( in_array( $action, array( 'select', 'approve' ), true ) ) {
			if ( 'invite' !== $context['purpose'] || Security::posted_identifier( 'project_id' ) !== $fields['project_id'] ) {
				Security::deny( 'project_scope_denied' );
			}
			if ( Security::posted_identifier( 'proofing_revision' ) !== $fields['proofing_revision'] ) {
				Security::deny( 'revision_mismatch' );
			}
		}
	}

	/**
	 * Session is verified.
	 *
	 * @param array $context Context.
	 * @phpstan-param PortalContext $context
	 * @return bool Result.
	 */
	private static function session_is_verified( array $context ): bool {
		if ( 1 !== (int) $context['project']->require_otp ) {
			return true;
		}
		return 1 === (int) $context['session']->otp_verified;
	}

	/**
	 * Derive the form value without exposing the session credential.
	 *
	 * @param string $secret Authenticated session secret.
	 * @param int    $id     Session row ID.
	 */
	private static function csrf_secret( string $secret, int $id ): string {
		return hash_hmac( 'sha256', 'ap_csrf_v1|' . $id, $secret );
	}

	/**
	 * Print inside each authenticated POST form.
	 *
	 * @param string $csrf Session form value.
	 */
	private static function csrf_field( string $csrf ): void {
		echo '<input type="hidden" name="aperture_csrf" value="' . esc_attr( $csrf ) . '">';
	}

	/**
	 * Require one explicit source. Dispatch already validated the request origin.
	 *
	 * @param object $session Authenticated session row.
	 */
	private static function csrf_is_valid( object $session ): bool {
		$options = array( 'options' => array( 'regexp' => '/\A(?:[a-f0-9]{64})?\z/' ) );
		$field   = isset( $_POST['aperture_csrf'] ) ? filter_var( wp_unslash( $_POST['aperture_csrf'] ), FILTER_VALIDATE_REGEXP, $options ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- This field is the portal verifier itself.
		$header  = isset( $_SERVER['HTTP_X_APERTURE_CSRF'] ) ? filter_var( wp_unslash( $_SERVER['HTTP_X_APERTURE_CSRF'] ), FILTER_VALIDATE_REGEXP, $options ) : null;
		if ( null !== $field && null !== $header ) {
			return false;
		}
		$submitted = $field ?? $header;
		if ( null === $submitted || '' === $submitted ) {
			Security::deny( 'csrf_missing' );
		}
		return is_string( $submitted ) && hash_equals( self::field( $session, 'csrf_hash' ), hash( 'sha256', $submitted ) );
	}

	/**
	 * Reject missing or invalid submissions before any mutation.
	 *
	 * @param array $context Context.
	 * @phpstan-param PortalContext $context
	 */
	private static function require_csrf( array $context ): void {
		Security::require_post();
		if ( ! self::csrf_is_valid( $context['session'] ) ) {
			Security::deny( 'csrf_mismatch' );
		}
	}

	// ------------------------------------------------------------------
	// OTP (AC-3)
	// ------------------------------------------------------------------

	/**
	 * Schema 1.0.0 bridge. Only OTP rows use csrf_hash for session ownership.
	 * The session row retains its separate client CSRF verifier.
	 *
	 * @param object $session Session row.
	 */
	private static function otp_owner( object $session ): string {
		return hash( 'sha256', 'ap_otp_owner_v1|' . self::field( $session, 'id' ) );
	}

	/**
	 * Replace the current device's challenge without revoking other devices.
	 *
	 * @param object $session Session.
	 * @param object $project Project.
	 * @param object $client Client.
	 * @return bool Result.
	 */
	private static function issue_otp( object $session, object $project, object $client ): bool {
		/**
		 * WordPress database connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;

		$revoked = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET revoked_at = %s WHERE project_id = %d AND client_id = %d AND purpose = %s AND csrf_hash = %s AND consumed_at IS NULL AND revoked_at IS NULL',
				Schema::table( 'tokens' ),
				Security::utc_now(),
				(int) $project->id,
				(int) $client->id,
				'otp',
				self::otp_owner( $session )
			) ?? ''
		);

		if ( false === $revoked ) {
			return false;
		}
		$code = str_pad( (string) random_int( 0, 999999 ), 6, '0', STR_PAD_LEFT );
		$hash = hash( 'sha256', $code . (string) $session->token_hash );

		$inserted = $wpdb->insert(
			Schema::table( 'tokens' ),
			array(
				'project_id'    => (int) $project->id,
				'client_id'     => (int) $client->id,
				'purpose'       => 'otp',
				'token_hash'    => $hash,
				'csrf_hash'     => self::otp_owner( $session ),
				'otp_verified'  => 0,
				'attempt_count' => 0,
				'expires_at'    => gmdate( 'Y-m-d H:i:s', time() + 10 * MINUTE_IN_SECONDS ),
				'consumed_at'   => null,
				'revoked_at'    => null,
				'created_at'    => Security::utc_now(),
			),
			array( '%d', '%d', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s' )
		);
		if ( 1 !== $inserted ) {
			return false;
		}

		$settings = Security::settings();
		if ( is_email( (string) $client->client_email ) ) {
			$subject = sprintf( /* translators: %s: Studio name. */ __( '%s — your one-time code', 'aperture-core' ), (string) $settings['studio_name'] );
			$body    = sprintf(
				/* translators: 1: Project title, 2: One-time code, 3: Studio name. */
				__( "Your one-time code for \"%1\$s\" is:\n\n%2\$s\n\nIt expires in 10 minutes and can be used once. If you did not request it, you can ignore this email.\n\n— %3\$s", 'aperture-core' ),
				(string) $project->title,
				$code,
				(string) $settings['studio_name']
			);
			if ( ! wp_mail( (string) $client->client_email, $subject, $body ) ) {
				return false;
			}
		} else {
			return false;
		}

		Security::audit( 'client:' . (int) $client->id, 'portal.otp_issue', 'project:' . (int) $project->id, 'commit', 'code_issued' );
		return true;
	}

	/**
	 * The live OTP row for this session's project + client, if any.
	 *
	 * @param array $context Context.
	 * @phpstan-param PortalContext $context
	 * @return object|null Result.
	 */
	private static function active_otp_row( array $context ): ?object {
		/**
		 * WordPress database connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE project_id = %d AND client_id = %d AND purpose = %s AND csrf_hash = %s AND consumed_at IS NULL AND revoked_at IS NULL ORDER BY id DESC LIMIT 1',
				Schema::table( 'tokens' ),
				(int) $context['project']->id,
				(int) $context['client']->id,
				'otp',
				self::otp_owner( $context['session'] )
			)
		);
		return is_object( $row ) ? $row : null;
	}

	/**
	 * Render the challenge without revealing private project details.
	 *
	 * @param string $csrf Session form value.
	 */
	private static function render_otp_page( string $csrf ): never {
		$settings = Security::settings();
		$studio   = (string) $settings['studio_name'];

		// OTP issuance is POST-only: the first code is dispatched by the
		// invite-exchange POST (create_session) before it redirects here,
		// and replacements go through the throttled, CSRF-checked resend
		// POST (AC-3). This GET view never issues a code, so refreshes and
		// back-button navigation cannot burn codes or rate limits.

		self::page_open( $studio, __( 'Enter your one-time code', 'aperture-core' ) );
		echo '<h1>' . esc_html( $studio ) . '</h1>';
		self::render_notice();
		echo '<p>' . esc_html__( 'We emailed a 6-digit one-time code to the address on file for this project. Enter it below to continue. The code expires in 10 minutes.', 'aperture-core' ) . '</p>';
		echo '<form method="post" action="' . esc_url( self::portal_url() ) . '">';
		self::csrf_field( $csrf );
		echo '<input type="hidden" name="aperture_action" value="otp_verify">';
		echo '<p><label for="ap_code">' . esc_html__( 'One-time code', 'aperture-core' ) . '</label><br>';
		echo '<input type="text" id="ap_code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required></p>';
		echo '<p><button type="submit">' . esc_html__( 'Verify code', 'aperture-core' ) . '</button></p>';
		echo '</form>';
		echo '<form method="post" action="' . esc_url( self::portal_url() ) . '">';
		self::csrf_field( $csrf );
		echo '<input type="hidden" name="aperture_action" value="otp_resend">';
		echo '<p><button type="submit">' . esc_html__( 'Send a new code', 'aperture-core' ) . '</button></p>';
		echo '</form>';
		self::render_logout_form( $csrf );
		self::page_close();
	}

	/**
	 * Handle otp resend.
	 *
	 * @param array $context Context.
	 * @phpstan-param PortalContext $context
	 * @return never Result.
	 */
	private static function handle_otp_resend( array $context ): never {
		self::require_csrf( $context );
		if ( ! Security::throttle_check( 'otp_issue_s' . self::field( $context['session'], 'id' ), 5, 10 * MINUTE_IN_SECONDS ) ) {
			Security::audit( 'client:' . (int) $context['client']->id, 'portal.otp_issue', 'project:' . (int) $context['project']->id, 'deny', 'throttled' );
			self::redirect_with_message( 'err_throttled' );
		}
		if ( ! self::issue_otp( $context['session'], $context['project'], $context['client'] ) ) {
			Security::deny( 'otp_issue_failed' );
		}
		self::redirect_with_message( 'otp_sent' );
	}

	/**
	 * Handle otp verify.
	 *
	 * @param array $context Context.
	 * @phpstan-param PortalContext $context
	 * @return never Result.
	 */
	private static function handle_otp_verify( array $context ): never {
		self::require_csrf( $context );
		$project = $context['project'];
		$session = $context['session'];
		$client  = $context['client'];

		$session_id = self::positive_id( self::field( $session, 'id' ) );
		$project_id = self::positive_id( self::field( $project, 'id' ) );
		$client_id  = self::positive_id( self::field( $client, 'id' ) );
		if ( ! Security::throttle_check( 'otp_verify_s' . $session_id, 10, 10 * MINUTE_IN_SECONDS ) ) {
			Security::deny( 'otp_locked' );
		}
		$code = Security::posted_identifier( 'code' );
		$otp  = self::active_otp_row( $context );
		if ( null === $otp || ! self::token_is_usable( $otp, 'otp' ) ) {
			Security::deny( null !== $otp && '5' === self::field( $otp, 'attempt_count' ) ? 'otp_locked' : 'otp_unavailable' );
		}
		/**
		 * WordPress database connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$owner     = self::otp_owner( $session );
		$otp_id    = self::positive_id( self::field( $otp, 'id' ) );
		$candidate = hash( 'sha256', $code . self::field( $session, 'token_hash' ) );
		if ( ! preg_match( '/\A[0-9]{6}\z/', $code ) || ! hash_equals( self::field( $otp, 'token_hash' ), $candidate ) ) {
			$claimed = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET attempt_count = attempt_count + 1 WHERE id = %d AND project_id = %d AND client_id = %d AND purpose = 'otp' AND csrf_hash = %s AND attempt_count < 5 AND consumed_at IS NULL AND revoked_at IS NULL AND expires_at > %s",
					Schema::table( 'tokens' ),
					$otp_id,
					$project_id,
					$client_id,
					$owner,
					Security::utc_now()
				) ?? ''
			);
			if ( 1 !== $claimed || '4' === self::field( $otp, 'attempt_count' ) ) {
				Security::deny( 'otp_locked' );
			}
			Security::audit( 'client:' . $client_id, 'portal.otp_verify', 'project:' . $project_id, 'deny', 'otp_mismatch' );
			self::redirect_with_message( 'err_code' );
		}

		$now      = Security::utc_now();
		$consumed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET consumed_at = %s WHERE id = %d AND project_id = %d AND client_id = %d AND purpose = 'otp' AND csrf_hash = %s AND attempt_count < 5 AND consumed_at IS NULL AND revoked_at IS NULL AND expires_at > %s",
				Schema::table( 'tokens' ),
				$now,
				$otp_id,
				$project_id,
				$client_id,
				$owner,
				$now
			) ?? ''
		);
		if ( 1 !== $consumed ) {
			Security::deny( 'otp_replay' );
		}
		$promoted = $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET otp_verified = 1 WHERE id = %d AND project_id = %d AND client_id = %d AND purpose = 'session' AND otp_verified = 0 AND revoked_at IS NULL AND consumed_at IS NULL AND expires_at > %s",
				Schema::table( 'tokens' ),
				$session_id,
				$project_id,
				$client_id,
				Security::utc_now()
			) ?? ''
		);
		if ( 1 !== $promoted ) {
			Security::deny( 'otp_promotion_failed' );
		}
		Security::audit( 'client:' . (int) $client->id, 'portal.otp_verify', 'project:' . (int) $project->id, 'commit', 'code_verified' );
		self::redirect_with_message( 'otp_verified' );
	}

	// ------------------------------------------------------------------
	// Gallery + proof streaming (PR-1)
	// ------------------------------------------------------------------

	/**
	 * Stream one proof derivative inline. The asset must belong to the
	 * session's project, be a proof, and be in the current revision.
	 * Originals and finals are never served from this route.
	 *
	 * @param array $context Context.
	 * @phpstan-param PortalContext $context
	 * @return never Result.
	 */
	private static function stream_proof( array $context ): never {
		$project  = $context['project'];
		$raw      = filter_var( wp_unslash( $_GET['asset'] ?? '' ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\A[1-9][0-9]{0,18}\z/' ) ) );
		$asset_id = is_string( $raw ) ? self::positive_id( $raw ) : 0;
		if ( 0 === $asset_id ) {
			Security::deny( 'revision_mismatch', 404 );
		}

		/**
		 * WordPress database connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$asset = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d AND project_id = %d AND asset_kind = %s AND proofing_revision = %d',
				Schema::table( 'assets' ),
				$asset_id,
				(int) $project->id,
				'proof',
				(int) $project->proofing_revision
			)
		);
		if ( ! is_object( $asset ) ) {
			Security::deny( 'revision_mismatch', 404 );
		}

		$file = Media::open_private_file( (int) self::field( $project, 'id' ), 'proofs', self::field( $asset, 'derivative_rel_path' ) );
		if ( null === $file ) {
			Security::deny( 'storage_containment_denied', 404 );
		}

		Media::stream_private_file(
			$file,
			(string) $asset->mime_type,
			(string) $asset->display_label,
			true
		);
	}

	/**
	 * Current-revision proofs for the session's project only (AC-1).
	 *
	 * @param object $project Project.
	 * @return object[]
	 */
	private static function current_proofs( object $project ): array {
		/**
		 * WordPress database connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE project_id = %d AND asset_kind = %s AND proofing_revision = %d ORDER BY id ASC',
				Schema::table( 'assets' ),
				(int) $project->id,
				'proof',
				(int) $project->proofing_revision
			)
		);
		return is_array( $rows ) ? array_filter( $rows, 'is_object' ) : array();
	}

	/**
	 * Selection map for the current revision: asset_id => row.
	 *
	 * @param object $project Project.
	 * @return array<int, object>
	 */
	private static function selection_map( object $project ): array {
		/**
		 * WordPress database connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE project_id = %d AND proofing_revision = %d',
				Schema::table( 'selections' ),
				(int) $project->id,
				(int) $project->proofing_revision
			)
		);
		$map  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_object( $row ) ) {
				Security::deny( 'invalid_selection' );
			}
			$map[ (int) $row->asset_id ] = $row;
		}
		return $map;
	}

	/**
	 * Approval for current revision.
	 *
	 * @param object $project Project.
	 * @return object|null Result.
	 */
	private static function approval_for_current_revision( object $project ): ?object {
		/**
		 * WordPress database connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE project_id = %d AND proofing_revision = %d',
				Schema::table( 'approvals' ),
				(int) $project->id,
				(int) $project->proofing_revision
			)
		);
		return is_object( $row ) ? $row : null;
	}

	/**
	 * Server-side price (SEC-010): base + extras beyond the included count.
	 *
	 * @param object $project      Project.
	 * @param int[]  $selected_ids Selected ids.
	 * @return array{count: int, total_cents: int}
	 */
	private static function price_for( object $project, array $selected_ids ): array {
		$count  = count( $selected_ids );
		$extras = max( 0, $count - (int) $project->included_count );
		$total  = (int) $project->base_price_cents + $extras * (int) $project->extra_price_cents;
		return array(
			'count'       => $count,
			'total_cents' => $total,
		);
	}

	// ------------------------------------------------------------------
	// Hub page
	// ------------------------------------------------------------------

	/** Studio display name for client and photographer views. */
	private static function studio_name(): string {
		$name = Security::settings()['studio_name'] ?? '';
		return is_string( $name ) ? $name : '';
	}

	/**
	 * Render hub.
	 *
	 * @param array $context Context.
	 * @phpstan-param PortalContext $context
	 * @return never Result.
	 */
	private static function render_hub( array $context ): never {
		$studio = self::studio_name();
		if ( 'download' === $context['purpose'] ) {
			self::page_open( $studio, __( 'Downloads', 'aperture-core' ) );
			self::render_notice();
			self::render_downloads_section( $context );
			self::render_logout_form( $context['csrf'] );
			self::page_close();
		}
		self::render_gallery( $context['project'], $studio, $context['csrf'] );
	}

	/** Read-only admin view without a client grant, session or CSRF secret. */
	public static function gallery_preview(): never {
		$project = Admin::require_preview_project();
		if ( 'HEAD' === Security::request_method() ) {
			Security::send_private_nocache_headers();
			exit;
		}
		self::render_gallery( $project, self::studio_name(), null );
	}

	/**
	 * Share the proofing layout without granting portal actions to staff.
	 *
	 * @param object      $project Authorized project.
	 * @param string      $studio  Studio name.
	 * @param string|null $csrf    Verified client secret, absent for admin previews.
	 */
	private static function render_gallery( object $project, string $studio, ?string $csrf ): never {
		$preview  = null === $csrf;
		$status   = self::field( $project, 'status' );
		$approval = self::approval_for_current_revision( $project );
		$proofs   = self::current_proofs( $project );
		$sel_map  = self::selection_map( $project );

		$selected_ids = array();
		foreach ( $sel_map as $asset_id => $row ) {
			if ( 1 === (int) $row->is_selected ) {
				$selected_ids[] = $asset_id;
			}
		}
		sort( $selected_ids );
		$price = self::price_for( $project, $selected_ids );

		self::page_open( $studio, self::field( $project, 'title' ) );
		echo '<h1>' . esc_html( $studio ) . '</h1>';
		echo '<p><strong>' . esc_html( self::field( $project, 'title' ) ) . '</strong></p>';
		if ( $preview ) {
			$currency = self::field( $project, 'currency' );
			echo '<aside class="ap-gallery-preview"><strong>' . esc_html__( 'Preview Mode — Read-Only', 'aperture-core' ) . '</strong>';
			echo '<a href="' . esc_url( admin_url( 'admin.php?page=aperture-projects&project_id=' . self::field( $project, 'id' ) . '&tab=proofs' ) ) . '">' . esc_html__( 'Back to project', 'aperture-core' ) . '</a></aside>';
			echo '<p>' . sprintf(
				/* translators: 1: base price, 2: included photo count, 3: additional price per photo, 4: selection total. */
				esc_html__( 'Base price %1$s · Photos included %2$d · Each additional photo %3$s · Current total %4$s', 'aperture-core' ),
				esc_html( self::format_money( (int) self::field( $project, 'base_price_cents' ), $currency ) ),
				(int) self::field( $project, 'included_count' ),
				esc_html( self::format_money( (int) self::field( $project, 'extra_price_cents' ), $currency ) ),
				esc_html( self::format_money( $price['total_cents'], $currency ) )
			) . '</p>';
		} else {
			self::render_notice();
		}

		if ( null !== $approval ) {
			echo '<section aria-label="' . esc_attr__( 'Approval', 'aperture-core' ) . '">';
			echo '<h2>' . esc_html__( 'Approval confirmed', 'aperture-core' ) . '</h2>';
			echo '<p>' . sprintf(
				/* translators: 1: Approved image count, 2: Approval date (UTC), 3: Total price. */
				esc_html__( 'You approved %1$d image(s) on %2$s UTC for a total of %3$s. This snapshot is saved and cannot be changed. If your selections need to change, contact the studio — reopening starts a new round and keeps this approval on record.', 'aperture-core' ),
				(int) $approval->selected_count,
				esc_html( (string) $approval->approved_at ),
				esc_html( self::format_money( (int) $approval->total_price_cents, (string) $approval->currency ) )
			) . '</p>';
			echo '</section>';
		}

		if ( 'released' === $status && null !== $approval && self::release_row_absent( $project ) ) {
			echo '<p>' . esc_html__( 'Selections approved — your photographer is preparing your delivery.', 'aperture-core' ) . '</p>';
		} elseif ( in_array( $status, array( 'approved', 'released' ), true ) ) {
			echo '<p>' . esc_html__( 'Use the separate delivery link from the studio to download your finished photos.', 'aperture-core' ) . '</p>';
		} elseif ( ! $preview && 'proofing' !== $status ) {
			echo '<p>' . esc_html__( 'This gallery is not open yet. If you were expecting access, contact the studio for help.', 'aperture-core' ) . '</p>';
			self::render_logout_form( $csrf );
			self::page_close();
		}

		// Gallery (read-only once approved).
		$editable = ! $preview && 'proofing' === $status && null === $approval;
		echo '<section aria-label="' . esc_attr__( 'Gallery', 'aperture-core' ) . '">';
		echo '<h2>' . sprintf( /* translators: %d: Proofing round number. */ esc_html__( 'Gallery — Round %d', 'aperture-core' ), (int) self::field( $project, 'proofing_revision' ) ) . '</h2>';
		if ( array() === $proofs ) {
			echo '<p>' . esc_html__( 'No proofs have been added yet.', 'aperture-core' ) . '</p>';
		}
		foreach ( $proofs as $proof ) {
			$asset_id = (int) $proof->id;
			$sel      = $sel_map[ $asset_id ] ?? null;
			$is_sel   = null !== $sel && 1 === (int) $sel->is_selected;
			$comment  = null !== $sel ? (string) ( $sel->client_comment ?? '' ) : '';
			$img_url  = $preview ? Admin::preview_url( (int) self::field( $project, 'id' ), $asset_id ) : add_query_arg(
				array(
					'aperture'          => 'portal',
					'aperture_action'   => 'proof',
					'asset'             => $asset_id,
					'proofing_revision' => self::field( $project, 'proofing_revision' ),
				),
				Security::private_home_url()
			);
			echo '<figure>';
			echo '<img src="' . esc_url( $img_url ) . '" alt="' . esc_attr( (string) $proof->display_label ) . '" loading="lazy" style="max-width:100%;height:auto;">';
			echo '<figcaption>' . esc_html( (string) $proof->display_label )
				. ( $is_sel ? ' — <strong>' . esc_html__( 'Selected', 'aperture-core' ) . '</strong>' : '' ) . '</figcaption>';
			echo '</figure>';

			if ( $editable ) {
				echo '<form method="post" action="' . esc_url( self::portal_url() ) . '">';
				self::csrf_field( $csrf );
				echo '<input type="hidden" name="aperture_action" value="select">';
				echo '<input type="hidden" name="project_id" value="' . esc_attr( self::field( $project, 'id' ) ) . '">';
				echo '<input type="hidden" name="proofing_revision" value="' . esc_attr( self::field( $project, 'proofing_revision' ) ) . '">';
				echo '<input type="hidden" name="asset_id" value="' . (int) $asset_id . '">';
				echo '<p><label><input type="checkbox" name="selected" value="1"' . ( $is_sel ? ' checked' : '' ) . '> ' . esc_html__( 'Select this photo', 'aperture-core' ) . '</label></p>';
				echo '<p><label for="ap_comment_' . (int) $asset_id . '">' . esc_html__( 'Comment for the studio', 'aperture-core' ) . '</label><br>';
				echo '<textarea id="ap_comment_' . (int) $asset_id . '" name="comment" rows="2" cols="40" maxlength="1000">'
					. esc_textarea( $comment ) . '</textarea></p>';
				echo '<p><button type="submit">' . esc_html__( 'Save', 'aperture-core' ) . '</button></p>';
				echo '</form>';
			} elseif ( '' !== $comment ) {
				echo '<p><em>' . esc_html__( 'Your comment:', 'aperture-core' ) . '</em> ' . esc_html( $comment ) . '</p>';
			}
		}
		echo '</section>';

		if ( $editable ) {
			echo '<section aria-label="' . esc_attr__( 'Review and approve', 'aperture-core' ) . '">';
			echo '<h2>' . esc_html__( 'Review & approve', 'aperture-core' ) . '</h2>';
			echo '<p>' . sprintf(
				/* translators: 1: Saved selection count, 2: Total price. */
				esc_html__( 'Saved selections: %1$s · Total: %2$s', 'aperture-core' ),
				'<strong>' . (int) $price['count'] . '</strong>',
				'<strong>' . esc_html( self::format_money( $price['total_cents'], self::field( $project, 'currency' ) ) ) . '</strong>'
			) . '</p>';
			if ( array() === $selected_ids ) {
				echo '<p>' . esc_html__( 'Select at least one photo before confirming approval.', 'aperture-core' ) . '</p>';
			} else {
				echo '<ul>';
				foreach ( $proofs as $proof ) {
					if ( in_array( (int) $proof->id, $selected_ids, true ) ) {
						echo '<li>' . esc_html( (string) $proof->display_label ) . '</li>';
					}
				}
				echo '</ul>';
				echo '<form method="post" action="' . esc_url( self::portal_url() ) . '">';
				self::csrf_field( $csrf );
				echo '<input type="hidden" name="aperture_action" value="approve">';
				echo '<input type="hidden" name="project_id" value="' . esc_attr( self::field( $project, 'id' ) ) . '">';
				echo '<input type="hidden" name="proofing_revision" value="' . esc_attr( self::field( $project, 'proofing_revision' ) ) . '">';
				echo '<p><label><input type="checkbox" name="confirm" value="1" required> ' . esc_html__( 'I confirm this selection and price. Approving locks this round.', 'aperture-core' ) . '</label></p>';
				echo '<p><button type="submit">' . esc_html__( 'Confirm approval', 'aperture-core' ) . '</button></p>';
				echo '</form>';
			}
			echo '</section>';
		}

		if ( ! $preview ) {
			self::render_logout_form( $csrf );
		}
		self::page_close();
	}

	// ------------------------------------------------------------------
	// Selections (autosave — never an approval)
	// ------------------------------------------------------------------

	/**
	 * Anchor both autosave and approval on the same current project.
	 *
	 * @param array $context Verified invitation context.
	 * @phpstan-param PortalContext $context
	 * @return \stdClass|null Current proofing project.
	 */
	private static function lock_proofing( array $context ): ?\stdClass {
		/**
		 * WordPress connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$expected = $context['project'];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Both approval and autosave require this project row lock.
		$project = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Schema::table( 'projects' ), self::field( $expected, 'id' ) ) );
		if ( ! Security::statement_ok() || ! $project instanceof \stdClass || 'proofing' !== self::field( $project, 'status' )
			|| self::field( $project, 'proofing_revision' ) !== self::field( $expected, 'proofing_revision' )
			|| self::field( $project, 'client_id' ) !== self::field( $context['client'], 'id' ) ) {
			return null;
		}
		return $project;
	}

	/**
	 * Check both grants at the end of the lock order before accepting a change.
	 *
	 * @param array     $context Bound client context.
	 * @param \stdClass $project Locked project.
	 * @phpstan-param PortalContext $context
	 */
	private static function lock_session_grant( array $context, \stdClass $project ): bool {
		/**
		 * WordPress connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Verify revocation under row locks before committing.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE project_id = %d AND client_id = %d AND id IN (%d, %d) ORDER BY id FOR UPDATE',
				Schema::table( 'tokens' ),
				self::field( $project, 'id' ),
				self::field( $project, 'client_id' ),
				$context['grant_id'],
				self::field( $context['session'], 'id' )
			)
		);
		if ( ! Security::statement_ok() || ! is_array( $rows ) || 2 !== count( $rows ) ) {
			return false;
		}
		foreach ( $rows as $row ) {
			if ( ! is_object( $row ) ) {
				return false;
			}
			if ( self::field( $row, 'id' ) === (string) $context['grant_id'] ) {
				if ( ! self::token_is_usable( $row, $context['purpose'] ) ) {
					return false;
				}
			} elseif ( ! self::token_is_usable( $row, 'session' )
				|| self::field( $row, 'token_hash' ) !== self::field( $context['session'], 'token_hash' )
				|| self::field( $row, 'csrf_hash' ) !== self::field( $context['session'], 'csrf_hash' )
				|| ( '1' === self::field( $project, 'require_otp' ) && '1' !== self::field( $row, 'otp_verified' ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Handle select.
	 *
	 * @param array $context Context.
	 * @phpstan-param PortalContext $context
	 * @return never Result.
	 */
	private static function handle_select( array $context ): never {
		self::require_csrf( $context );
		$asset_id = Security::posted_id( 'asset_id' );
		$selected = isset( $_POST['selected'] ) && '1' === sanitize_text_field( wp_unslash( (string) $_POST['selected'] ) ) ? 1 : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The client portal uses a session-bound CSRF token verified before processing (Portal::require_csrf() / gate_download()); WordPress nonces do not apply to this cookie-session flow (SECURITY.md client sessions).
		$comment  = isset( $_POST['comment'] ) && is_string( $_POST['comment'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The client portal uses a session-bound CSRF token verified before processing (Portal::require_csrf() / gate_download()); WordPress nonces do not apply to this cookie-session flow (SECURITY.md client sessions).
			? substr( sanitize_textarea_field( wp_unslash( (string) $_POST['comment'] ) ), 0, 1000 ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The client portal uses a session-bound CSRF token verified before processing (Portal::require_csrf() / gate_download()); WordPress nonces do not apply to this cookie-session flow (SECURITY.md client sessions).
			: '';

		$id     = (int) self::field( $context['project'], 'id' );
		$rev    = (int) self::field( $context['project'], 'proofing_revision' );
		$client = 'client:' . self::field( $context['client'], 'id' );
		$reason = 'selections_locked';
		$result = Security::transaction(
			static function ( string $token ) use ( $context, $id, $rev, $client, $asset_id, $selected, $comment, &$reason ): bool {
				/**
				 * WordPress connection.
				 *
				 * @var \wpdb $wpdb
				 */
				global $wpdb;
				$project = self::lock_proofing( $context );
				if ( null === $project ) {
					return false;
				}
				$asset = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE id = %d AND project_id = %d AND asset_kind = 'proof' AND proofing_revision = %d FOR UPDATE", Schema::table( 'assets' ), $asset_id, $id, $rev ) );
				if ( ! Security::statement_ok() || (string) $asset_id !== $asset ) {
					$reason = 'revision_mismatch';
					return false;
				}
				$saved = $wpdb->query(
					$wpdb->prepare(
						'INSERT INTO %i (project_id, proofing_revision, asset_id, is_selected, client_comment, updated_at)
						SELECT %d, %d, %d, %d, %s, %s FROM DUAL WHERE @ap_tx_token = %s
						ON DUPLICATE KEY UPDATE is_selected = %d, client_comment = %s, updated_at = %s',
						Schema::table( 'selections' ),
						$id,
						$rev,
						$asset_id,
						$selected,
						$comment,
						Security::utc_now(),
						$token,
						$selected,
						$comment,
						Security::utc_now()
					) ?? ''
				);
				// An unchanged autosave in the same second can affect zero rows.
				if ( false === $saved || ! Security::statement_ok() ) {
					return false;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A cached approval check cannot close the autosave race.
				$approval = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE project_id = %d AND proofing_revision = %d FOR UPDATE', Schema::table( 'approvals' ), $id, $rev ) );
				return null === $approval && Security::statement_ok() && self::lock_session_grant( $context, $project )
					&& Security::audit( $client, 'portal.select', 'project:' . $id, 'commit', 'saved', $token );
			}
		);
		if ( Security::COMMITTED !== $result ) {
			if ( 'revision_mismatch' === $reason ) {
				Security::deny( $reason, 404 );
			}
			Security::audit( $client, 'portal.select', 'project:' . $id, Security::UNCERTAIN === $result ? 'error' : 'deny', Security::UNCERTAIN === $result ? 'commit_uncertain' : $reason );
			self::redirect_with_message( 'err_locked' );
		}
		self::redirect_with_message( 'saved' );
	}

	// ------------------------------------------------------------------
	// Approval (PR-3)
	// ------------------------------------------------------------------

	/**
	 * Handle approve.
	 *
	 * @param array $context Context.
	 * @phpstan-param PortalContext $context
	 * @return never Result.
	 */
	private static function handle_approve( array $context ): never {
		self::require_csrf( $context );
		if ( ! isset( $_POST['confirm'] ) || '1' !== sanitize_text_field( wp_unslash( (string) $_POST['confirm'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The client portal uses a session-bound CSRF token verified before processing (Portal::require_csrf() / gate_download()); WordPress nonces do not apply to this cookie-session flow (SECURITY.md client sessions).
			self::redirect_with_message( 'err_invalid' );
		}
		$id     = (int) self::field( $context['project'], 'id' );
		$rev    = (int) self::field( $context['project'], 'proofing_revision' );
		$client = 'client:' . self::field( $context['client'], 'id' );
		$reason = 'not_proofing';
		$notice = null;
		$result = Security::transaction(
			static function ( string $token ) use ( $context, $id, $rev, $client, &$reason, &$notice ): bool {
				/**
				 * WordPress connection.
				 *
				 * @var \wpdb $wpdb
				 */
				global $wpdb;
				$project = self::lock_proofing( $context );
				if ( null === $project ) {
					return false;
				}
				$rows   = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT s.asset_id, a.id AS proof FROM %i s LEFT JOIN %i a ON a.id = s.asset_id
						AND a.project_id = s.project_id AND a.proofing_revision = s.proofing_revision AND a.asset_kind = 'proof'
						WHERE s.project_id = %d AND s.proofing_revision = %d AND s.is_selected = 1 ORDER BY s.id ASC FOR UPDATE",
						Schema::table( 'selections' ),
						Schema::table( 'assets' ),
						$id,
						$rev
					)
				);
				$reason = 'invalid_selection';
				if ( ! is_array( $rows ) || ! Security::statement_ok() ) {
					return false;
				}
				$ids = array();
				foreach ( $rows as $row ) {
					if ( ! is_object( $row ) || self::field( $row, 'asset_id' ) !== self::field( $row, 'proof' ) ) {
						return false;
					}
					$ids[] = (int) self::field( $row, 'asset_id' );
				}
				if ( array() === $ids ) {
					$reason = 'no_selection';
					return false;
				}
				sort( $ids, SORT_NUMERIC );
				$price    = self::price_for( $project, $ids );
				$reason   = 'approval_conflict';
				$inserted = $wpdb->query(
					$wpdb->prepare(
						'INSERT INTO %i (project_id, proofing_revision, selected_asset_ids_json, selected_count, total_price_cents, currency, approved_at)
						SELECT %d, %d, %s, %d, %d, %s, %s FROM DUAL WHERE @ap_tx_token = %s',
						Schema::table( 'approvals' ),
						$id,
						$rev,
						wp_json_encode( $ids ),
						$price['count'],
						$price['total_cents'],
						self::field( $project, 'currency' ),
						Security::utc_now(),
						$token
					) ?? ''
				);
				if ( 1 !== $inserted || ! Security::statement_ok() ) {
					return false;
				}
				$reason = 'invitation_invalid';
				if ( ! self::lock_session_grant( $context, $project ) ) {
					return false;
				}
				$reason  = 'approval_write_failed';
				$updated = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'approved', updated_at = %s WHERE id = %d AND proofing_revision = %d AND status = 'proofing' AND @ap_tx_token = %s", Schema::table( 'projects' ), Security::utc_now(), $id, $rev, $token ) ?? '' );
				if ( 1 !== $updated || ! Security::statement_ok() ) {
					return false;
				}
				$notice = array( $project, $price );
				return Security::audit( $client, 'portal.approve', 'project:' . $id, 'commit', 'approved_rev_' . $rev, $token );
			}
		);
		if ( Security::COMMITTED !== $result || null === $notice ) {
			Security::audit( $client, 'portal.approve', 'project:' . $id, Security::UNCERTAIN === $result ? 'error' : 'deny', Security::UNCERTAIN === $result ? 'commit_uncertain' : $reason );
			self::redirect_with_message( 'no_selection' === $reason ? 'err_no_selection' : 'err_locked' );
		}
		list( $project, $price ) = $notice;

		// Notify the owner (PRD workflow step 4).
		$owner_id = Security::owner_id();
		$owner    = $owner_id > 0 ? get_userdata( $owner_id ) : false;
		if ( $owner instanceof \WP_User && is_email( $owner->user_email ) ) {
			$settings = Security::settings();
			$subject  = sprintf( /* translators: %s: Studio name. */ __( '%s — a client approved their proofs', 'aperture-core' ), (string) $settings['studio_name'] );
			$body     = sprintf(
				/* translators: 1: Project title, 2: Round number, 3: Approved image count, 4: Total price. */
				__( "Project \"%1\$s\" (Round %2\$d) was approved.\n\nImages approved: %3\$d\nTotal: %4\$s\n\nSign in to match finals and release the gallery.", 'aperture-core' ),
				self::field( $project, 'title' ),
				$rev,
				$price['count'],
				self::format_money( $price['total_cents'], self::field( $project, 'currency' ) )
			);
			wp_mail( $owner->user_email, $subject, $body );
		}

		self::redirect_with_message( 'approved' );
	}

	// ------------------------------------------------------------------
	// Downloads (DL-1, DL-2, DL-4)
	// ------------------------------------------------------------------

	/**
	 * Check whether an approved round has no online release, including inactive ones.
	 *
	 * @param object $project Authorized project.
	 */
	private static function release_row_absent( object $project ): bool {
		/**
		 * WordPress connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Use current release state without inspecting tokens.
		$id = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE project_id = %d AND proofing_revision = %d LIMIT 1', Schema::table( 'releases' ), (int) self::field( $project, 'id' ), (int) self::field( $project, 'proofing_revision' ) ) );
		return null === $id && Security::statement_ok();
	}

	/**
	 * The release a session may draw from: the latest non-revoked release
	 * for the project's CURRENT revision, with an approval behind it.
	 * Rechecked on every request — nothing is cached from page render.
	 *
	 * @param object $project Project.
	 * @return object|null Result.
	 */
	private static function active_release( object $project ): ?object {
		if ( 'released' !== (string) $project->status ) {
			return null;
		}

		/**
		 * WordPress database connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$release = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE project_id = %d AND proofing_revision = %d ORDER BY id DESC LIMIT 1',
				Schema::table( 'releases' ),
				(int) $project->id,
				(int) $project->proofing_revision
			)
		);
		if ( ! is_object( $release ) || 'active' !== Security::release_status( $release ) ) {
			return null;
		}

		$approval = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE id = %d AND project_id = %d AND proofing_revision = %d',
				Schema::table( 'approvals' ),
				(int) $release->approval_id,
				(int) $project->id,
				(int) $release->proofing_revision
			)
		);
		if ( ! is_object( $approval ) ) {
			return null;
		}

		return $release;
	}

	/**
	 * A live grant elsewhere on the project cannot authorize this session.
	 *
	 * @param array{project:object,purpose:string,release_id:int} $context Session scope.
	 */
	private static function bound_release( array $context ): ?object {
		if ( 'download' !== $context['purpose'] ) {
			return null;
		}
		$release = self::active_release( $context['project'] );
		return null !== $release && self::field( $release, 'id' ) === (string) $context['release_id'] ? $release : null;
	}

	/**
	 * Decode the frozen release manifest (DL-4).
	 *
	 * @param object $release Release.
	 * @return array<int, array{proof_asset_id: int, final_asset_id: int, derivative_rel_path: string, display_label: string}>
	 */
	private static function release_manifest( object $release ): array {
		$decoded = json_decode( (string) $release->manifest_json, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}
		$out = array();
		foreach ( $decoded as $entry ) {
			if ( ! is_array( $entry ) || ! isset( $entry['final_asset_id'], $entry['derivative_rel_path'] ) ) {
				continue;
			}
			$out[] = array(
				'proof_asset_id'      => (int) ( $entry['proof_asset_id'] ?? 0 ),
				'final_asset_id'      => (int) $entry['final_asset_id'],
				'derivative_rel_path' => (string) $entry['derivative_rel_path'],
				'display_label'       => (string) ( $entry['display_label'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * Render downloads section.
	 *
	 * @param array $context Context.
	 * @phpstan-param PortalContext $context
	 * @return void
	 */
	private static function render_downloads_section( array $context ): void {
		$release = self::bound_release( $context );

		echo '<section aria-label="' . esc_attr__( 'Downloads', 'aperture-core' ) . '">';
		echo '<h2>' . esc_html__( 'Downloads', 'aperture-core' ) . '</h2>';
		if ( null === $release ) {
			echo '<p>' . esc_html__( 'Downloads are not available right now. If you were expecting access, contact the studio for help.', 'aperture-core' ) . '</p>';
			echo '</section>';
			return;
		}

		$remaining = (int) $release->max_downloads - (int) $release->download_count;
		echo '<p>' . sprintf(
			/* translators: 1: Downloads remaining, 2: Access expiry (UTC). */
			esc_html__( 'Downloads remaining: %1$s · Access expires %2$s UTC. Each file or ZIP download uses one download.', 'aperture-core' ),
			'<strong>' . (int) $remaining . '</strong>',
			esc_html( (string) $release->expires_at )
		) . '</p>';

		$manifest = self::release_manifest( $release );
		if ( array() === $manifest ) {
			echo '<p>' . esc_html__( 'No files are listed in this release. Contact the studio for help.', 'aperture-core' ) . '</p>';
			echo '</section>';
			return;
		}

		echo '<ul>';
		foreach ( $manifest as $entry ) {
			echo '<li>' . esc_html( '' !== $entry['display_label'] ? $entry['display_label'] : sprintf( /* translators: %d: Photo asset ID. */ __( 'Photo %d', 'aperture-core' ), (int) $entry['final_asset_id'] ) );
			echo ' <form method="post" action="' . esc_url( self::download_url() ) . '" style="display:inline;">';
			self::csrf_field( $context['csrf'] );
			echo '<input type="hidden" name="aperture_action" value="download_file">';
			echo '<input type="hidden" name="release_id" value="' . esc_attr( self::field( $release, 'id' ) ) . '">';
			echo '<input type="hidden" name="asset_id" value="' . (int) $entry['final_asset_id'] . '">';
			echo '<button type="submit">' . esc_html__( 'Download', 'aperture-core' ) . '</button>';
			echo '</form></li>';
		}
		echo '</ul>';

		echo '<form method="post" action="' . esc_url( self::download_url() ) . '">';
		self::csrf_field( $context['csrf'] );
		echo '<input type="hidden" name="aperture_action" value="download_zip">';
		echo '<input type="hidden" name="release_id" value="' . esc_attr( self::field( $release, 'id' ) ) . '">';
		echo '<p><button type="submit">' . esc_html__( 'Download all as ZIP', 'aperture-core' ) . '</button></p>';
		echo '</form>';
		echo '</section>';
	}

	/**
	 * Full gate for a download POST, re-run at commit time: CSRF, live
	 * grant, active release. Returns the release or denies generically.
	 *
	 * @param array $context Context.
	 * @phpstan-param PortalContext $context
	 * @return object Result.
	 */
	private static function gate_download( array $context ): object {
		self::require_csrf( $context );
		$release = self::bound_release( $context );
		if ( null === $release || Security::posted_identifier( 'release_id' ) !== self::field( $release, 'id' ) ) {
			Security::deny( 'no_active_grant' );
		}
		return $release;
	}

	/**
	 * Commit the last-slot claim and transfer-start receipt before sending bytes.
	 *
	 * @param array  $context Verified session.
	 * @param string $reason Transfer type.
	 * @phpstan-param PortalContext $context
	 */
	private static function claim_download( array $context, string $reason ): void {
		$project = $context['project'];
		$id      = (int) self::field( $project, 'id' );
		$result  = Security::transaction(
			static function ( string $token ) use ( $context, $project, $id, $reason ): bool {
				/**
				 * WordPress connection.
				 *
				 * @var \wpdb $wpdb
				 */
				global $wpdb;
				$claimed = $wpdb->query(
					$wpdb->prepare(
						'UPDATE %i SET download_count = download_count + 1
						WHERE id = %d AND project_id = %d AND proofing_revision = %d
						AND download_count < max_downloads AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP() AND @ap_tx_token = %s',
						Schema::table( 'releases' ),
						$context['release_id'],
						$id,
						self::field( $project, 'proofing_revision' ),
						$token
					) ?? ''
				);
				return 1 === $claimed && Security::statement_ok() && self::lock_session_grant( $context, $project )
					&& Security::audit( 'client:' . self::field( $context['client'], 'id' ), 'portal.download', 'project:' . $id, 'commit', $reason, $token );
			}
		);
		if ( Security::COMMITTED !== $result ) {
			Security::deny( Security::UNCERTAIN === $result ? 'commit_uncertain' : 'download_claim_refused' );
		}
	}

	/**
	 * Handle download file.
	 *
	 * @param array $context Context.
	 * @phpstan-param PortalContext $context
	 * @return never Result.
	 */
	private static function handle_download_file( array $context ): never {
		$release  = self::gate_download( $context );
		$project  = $context['project'];
		$asset_id = Security::posted_id( 'asset_id' );

		// DL-4: only finals frozen into THIS release's manifest are
		// reachable, and they are served from the manifest's stored path —
		// files added to a later release are not visible to this grant.
		$match = null;
		foreach ( self::release_manifest( $release ) as $entry ) {
			if ( $entry['final_asset_id'] === $asset_id ) {
				$match = $entry;
				break;
			}
		}
		if ( null === $match ) {
			Security::deny( 'project_scope_denied' );
		}

		/**
		 * WordPress database connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$asset = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d AND project_id = %d AND proofing_revision = %d AND asset_kind = %s',
				Schema::table( 'assets' ),
				$asset_id,
				(int) $project->id,
				(int) $release->proofing_revision,
				'final'
			)
		);
		if ( ! is_object( $asset ) || self::field( $asset, 'derivative_rel_path' ) !== $match['derivative_rel_path'] ) {
			Security::deny( 'manifest_mismatch', 404 );
		}

		$file = Media::open_private_file( (int) self::field( $project, 'id' ), 'finals', $match['derivative_rel_path'] );
		if ( null === $file ) {
			Security::deny( 'storage_containment_denied', 404 );
		}

		self::claim_download( $context, 'file_transfer_started' );
		Media::stream_private_file(
			$file,
			(string) $asset->mime_type,
			'' !== $match['display_label'] ? $match['display_label'] : (string) $asset->display_label,
			false
		);
	}

	/**
	 * Handle download zip.
	 *
	 * @param array $context Context.
	 * @phpstan-param PortalContext $context
	 * @return never Result.
	 */
	private static function handle_download_zip( array $context ): never {
		$release = self::gate_download( $context );
		$project = $context['project'];

		if ( self::field( $release, 'project_id' ) !== self::field( $project, 'id' ) ) {
			Security::deny( 'manifest_mismatch', 404 );
		}

		$file = Media::open_private_file( (int) self::field( $project, 'id' ), 'archives', self::field( $release, 'zip_rel_path' ) );
		if ( null === $file ) {
			Security::deny( 'storage_containment_denied', 404 );
		}

		self::claim_download( $context, 'zip_transfer_started' );
		Media::stream_private_file(
			$file,
			'application/zip',
			'release-' . (int) $release->id . '.zip',
			false
		);
	}

	// ------------------------------------------------------------------
	// Logout
	// ------------------------------------------------------------------

	/**
	 * Handle logout.
	 *
	 * @param array $context Context.
	 * @phpstan-param PortalContext $context
	 * @return never Result.
	 */
	private static function handle_logout( array $context ): never {
		self::require_csrf( $context );

		/**
		 * WordPress database connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$revoked = $wpdb->update(
			Schema::table( 'tokens' ),
			array( 'revoked_at' => Security::utc_now() ),
			array( 'id' => (int) $context['session']->id ),
			array( '%s' ),
			array( '%d' )
		);
		self::clear_cookie( self::SESSION_COOKIE );
		self::clear_cookie( self::CSRF_COOKIE );

		if ( 1 !== $revoked ) {
			Security::deny( 'logout_failed' );
		}
		Security::audit( 'client:' . (int) $context['client']->id, 'portal.logout', 'project:' . (int) $context['project']->id, 'commit', 'session_revoked' );
		wp_safe_redirect( Security::private_home_url() );
		exit;
	}

	/**
	 * Render logout form.
	 *
	 * @param string $csrf Session form value.
	 */
	private static function render_logout_form( string $csrf ): void {
		echo '<form method="post" action="' . esc_url( self::portal_url() ) . '">';
		self::csrf_field( $csrf );
		echo '<input type="hidden" name="aperture_action" value="logout">';
		echo '<p><button type="submit">' . esc_html__( 'Sign out of this gallery', 'aperture-core' ) . '</button></p>';
		echo '</form>';
	}

	// ------------------------------------------------------------------
	// Lookups and small helpers
	// ------------------------------------------------------------------

	/**
	 * Find token.
	 *
	 * @param string $digest Stored digest.
	 * @param string $purpose Purpose.
	 * @return object|null Result.
	 */
	private static function find_token( string $digest, string $purpose ): ?object {
		/**
		 * WordPress database connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE token_hash = %s AND purpose = %s LIMIT 1',
				Schema::table( 'tokens' ),
				$digest,
				$purpose
			)
		);
		return is_object( $row ) && hash_equals( self::field( $row, 'token_hash' ), $digest ) ? $row : null;
	}

	/**
	 * Validate the row itself. Grant and session parents are checked in grant_context().
	 *
	 * @param object $token   Stored token.
	 * @param string $purpose Required purpose.
	 */
	private static function token_is_usable( object $token, string $purpose ): bool {
		$row = get_object_vars( $token );
		if ( ( $row['purpose'] ?? null ) !== $purpose || ! array_key_exists( 'revoked_at', $row )
			|| ! array_key_exists( 'consumed_at', $row ) || null !== $row['revoked_at'] || null !== $row['consumed_at']
			|| self::field( $token, 'expires_at' ) <= Security::utc_now() ) {
			return false;
		}
		return match ( $purpose ) {
			'invite', 'download', 'session' => true,
			'otp' => 1 === preg_match( '/\A[0-4]\z/', self::field( $token, 'attempt_count' ) ),
			default => false,
		};
	}

	/**
	 * Load project.
	 *
	 * @param int $project_id Project id.
	 * @return object|null Result.
	 */
	private static function load_project( int $project_id ): ?object {
		if ( $project_id <= 0 ) {
			return null;
		}
		/**
		 * WordPress database connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				Schema::table( 'projects' ),
				$project_id
			)
		);
		return is_object( $row ) ? $row : null;
	}

	/**
	 * Load client.
	 *
	 * @param int $client_id Client id.
	 * @return object|null Result.
	 */
	private static function load_client( int $client_id ): ?object {
		if ( $client_id <= 0 ) {
			return null;
		}
		/**
		 * WordPress database connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d AND erased_at IS NULL',
				Schema::table( 'clients' ),
				$client_id
			)
		);
		if ( ! is_object( $row ) || null !== $row->erased_at ) {
			return null;
		}
		return $row;
	}

	/**
	 * Portal url.
	 *
	 * @return string Result.
	 */
	private static function portal_url(): string {
		return add_query_arg( array( 'aperture' => 'portal' ), Security::private_home_url() );
	}

	/**
	 * Download url.
	 *
	 * @return string Result.
	 */
	private static function download_url(): string {
		return add_query_arg( array( 'aperture' => 'download' ), Security::private_home_url() );
	}

	/**
	 * Format money.
	 *
	 * @param int    $cents Cents.
	 * @param string $currency Currency.
	 * @return string Result.
	 */
	private static function format_money( int $cents, string $currency ): string {
		$sign    = $cents < 0 ? '-' : '';
		$abs     = abs( $cents );
		$dollars = intdiv( $abs, 100 );
		$rest    = $abs % 100;
		return sprintf( '%s%s %s.%02d', $sign, strtoupper( $currency ), number_format_i18n( $dollars ), $rest );
	}

	/**
	 * Redirect with message.
	 *
	 * @param string $code Code.
	 * @return never Result.
	 */
	private static function redirect_with_message( string $code ): never {
		wp_safe_redirect( add_query_arg( 'msg', $code, self::portal_url() ) );
		exit;
	}

	/**
	 * Render notice.
	 *
	 * @return void
	 */
	private static function render_notice(): void {
		$code = isset( $_GET['msg'] ) ? sanitize_key( (string) $_GET['msg'] ) : '';
		if ( '' === $code ) {
			return;
		}
		$notices = array(
			'saved'            => __( 'Saved.', 'aperture-core' ),
			'approved'         => __( 'Thank you — your approval has been recorded.', 'aperture-core' ),
			'already_approved' => __( 'This round was already approved. The saved approval is shown below.', 'aperture-core' ),
			'otp_sent'         => __( 'A new one-time code has been emailed to you.', 'aperture-core' ),
			'otp_verified'     => __( 'Code verified. Welcome in.', 'aperture-core' ),
			'err_invalid'      => __( 'That request could not be completed. Please try again.', 'aperture-core' ),
			'err_locked'       => __( 'Selections for this round are locked.', 'aperture-core' ),
			'err_no_selection' => __( 'Select at least one photo before confirming approval.', 'aperture-core' ),
			'err_code'         => __( 'That code is invalid, expired, or has no attempts left. Request a new code if needed.', 'aperture-core' ),
			'err_throttled'    => __( 'Too many attempts. Please wait a few minutes and try again.', 'aperture-core' ),
			'err_download'     => __( 'That download is not available. Your remaining downloads, if any, are shown below.', 'aperture-core' ),
		);
		if ( ! isset( $notices[ $code ] ) ) {
			return;
		}
		echo '<p role="status">' . esc_html( $notices[ $code ] ) . '</p>';
	}

	// ------------------------------------------------------------------
	// Page rendering
	// ------------------------------------------------------------------

	/**
	 * Generic help response: identical for unknown, expired, revoked, and
	 * consumed links, so nothing about any project leaks (AC-1, DL-2).
	 *
	 * @return never Result.
	 */
	private static function render_help_page(): never {
		$settings = Security::settings();
		$studio   = (string) $settings['studio_name'];
		$support  = (string) $settings['support_email'];

		status_header( 404 );
		self::page_open( $studio, __( 'Link unavailable', 'aperture-core' ) );
		echo '<h1>' . esc_html( $studio ) . '</h1>';
		echo '<p>' . esc_html__( 'This link is not available. It may have expired, been replaced by a newer link, or been withdrawn.', 'aperture-core' ) . '</p>';
		if ( is_email( $support ) ) {
			echo '<p>' . sprintf(
				/* translators: %s: Studio support email link. */
				esc_html__( 'For help, contact the studio at %s. Asking for help cannot restore a withdrawn link — only the studio can issue a new one.', 'aperture-core' ),
				'<a href="mailto:' . esc_attr( $support ) . '">' . esc_html( $support ) . '</a>'
			) . '</p>';
		}
		self::page_close();
	}

	/**
	 * Page open.
	 *
	 * @param string $studio Studio.
	 * @param string $page_title Page title.
	 * @return void
	 */
	private static function page_open( string $studio, string $page_title ): void {
		Security::send_private_nocache_headers();
		echo '<!DOCTYPE html>';
		echo '<html ';
		language_attributes();
		echo '><head><meta charset="utf-8">';
		echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
		echo '<meta name="referrer" content="no-referrer">';
		echo '<title>' . esc_html( $page_title . ' · ' . $studio ) . '</title>';
		// Standalone document: no wp_head() (theme/third-party assets must
		// never leak into token/session views). The portal handle is
		// registered and enqueued immediately before printing, and only
		// that handle is printed into this <head>.
		wp_register_style( 'aperture-portal', APERTURE_CORE_URL . 'assets/portal.css', array(), VERSION );
		wp_enqueue_style( 'aperture-portal' );
		wp_print_styles( array( 'aperture-portal' ) );
		echo '</head><body><main>';
	}

	/**
	 * Page close.
	 *
	 * @return never Result.
	 */
	private static function page_close(): never {
		echo '</main></body></html>';
		exit;
	}
}
