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
		add_action( 'template_redirect', array( self::class, 'dispatch' ) );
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
		$route = isset( $_GET['aperture'] ) ? sanitize_key( wp_unslash( (string) $_GET['aperture'] ) ) : '';
		if ( '' === $route && isset( $_POST['aperture'] ) && is_string( $_POST['aperture'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Routing/exchange reads only: GET is side-effect-free (DL-3) and the exchange is bound to the hashed invitation token plus throttling; no WordPress session or nonce exists pre-exchange (SECURITY.md client sessions).
			// Defensive twin of the query-string route: every portal form
			// carries ?aperture=… in its action URL, but a form that posts
			// the route as a hidden field still resolves (baseline E2E fix).
			$route = sanitize_key( wp_unslash( (string) $_POST['aperture'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Routing/exchange reads only: GET is side-effect-free (DL-3) and the exchange is bound to the hashed invitation token plus throttling; no WordPress session or nonce exists pre-exchange (SECURITY.md client sessions).
		}
		if ( ! in_array( $route, array( 'portal', 'download' ), true ) ) {
			return;
		}

		Security::send_private_nocache_headers();

		$method    = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$action    = isset( $_REQUEST['aperture_action'] ) ? sanitize_key( wp_unslash( (string) $_REQUEST['aperture_action'] ) ) : '';
		$raw_token = '';
		if ( isset( $_REQUEST['token'] ) && is_string( $_REQUEST['token'] ) ) {
			$raw_token = trim( sanitize_text_field( wp_unslash( (string) $_REQUEST['token'] ) ) );
		}

		// Token-bearing requests: landing (GET) or explicit exchange (POST).
		if ( '' !== $raw_token && ( '' === $action || 'continue' === $action ) ) {
			if ( 'POST' === $method && 'continue' === $action ) {
				self::handle_exchange( $route );
			}
			self::render_token_landing( $route, $raw_token );
		}

		// The download route without a token is just the portal hub — except
		// for session POST actions (download claims, logout), whose forms
		// post to ?aperture=download and fall through to the session flow.
		if ( 'download' === $route && ! ( 'POST' === $method && in_array( $action, array( 'download_file', 'download_zip', 'logout' ), true ) ) ) {
			wp_safe_redirect( self::portal_url() );
			exit;
		}

		$context = self::load_session_context();
		if ( null === $context ) {
			Security::audit( 'client:0', 'portal.session', 'portal:0', 'deny', 'no_valid_session' );
			self::render_help_page();
		}
		$session = $context['session'];
		$project = $context['project'];

		// Proof streaming is a read-only GET, still session + project scoped.
		if ( 'GET' === $method && 'proof' === $action ) {
			if ( ! self::session_is_verified( $context ) ) {
				self::render_help_page();
			}
			self::stream_proof( $context );
		}

		// OTP gate: an unverified session can only see and answer the OTP form.
		if ( ! self::session_is_verified( $context ) ) {
			if ( 'POST' === $method && 'otp_verify' === $action ) {
				self::handle_otp_verify( $context );
			}
			if ( 'POST' === $method && 'otp_resend' === $action ) {
				self::handle_otp_resend( $context );
			}
			if ( 'POST' === $method && 'logout' === $action ) {
				self::handle_logout( $context );
			}
			self::render_otp_page( $context );
		}

		if ( 'POST' === $method ) {
			match ( $action ) {
				'select'        => self::handle_select( $context ),
				'approve'       => self::handle_approve( $context ),
				'download_file' => self::handle_download_file( $context ),
				'download_zip'  => self::handle_download_zip( $context ),
				'logout'        => self::handle_logout( $context ),
				default         => self::redirect_with_message( 'err_invalid' ),
			};
		}

		self::render_hub( $context );
	}

	// ------------------------------------------------------------------
	// Token landing + exchange
	// ------------------------------------------------------------------

	/**
	 * GET landing for an emailed link. Validates the hash only; consumes
	 * nothing, creates no session, and sets no cookie (DL-3).
	 *
	 * @param string $route Route.
	 * @param string $raw_token Raw token.
	 * @return never Result.
	 */
	private static function render_token_landing( string $route, string $raw_token ): never {
		$purpose = 'download' === $route ? 'download' : 'invite';
		$token   = self::find_token( $raw_token, $purpose );
		if ( null === $token || ! self::token_is_usable( $token ) ) {
			Security::audit( 'client:0', 'portal.landing', 'portal:0', 'deny', null === $token ? 'token_unknown' : 'token_unusable' );
			self::render_help_page();
		}

		$project = self::load_project( (int) $token->project_id );
		if ( null === $project || ! self::project_allows_token( $project, $purpose ) ) {
			Security::audit( 'client:0', 'portal.landing', 'project:' . (int) $token->project_id, 'deny', 'project_state' );
			self::render_help_page();
		}

		$settings = Security::settings();
		$studio   = (string) $settings['studio_name'];

		self::page_open( $studio, 'download' === $route ? __( 'Your photos are ready', 'aperture-core' ) : __( 'Your photo proofs', 'aperture-core' ) );
		echo '<h1>' . esc_html( $studio ) . '</h1>';
		echo '<p><strong>' . esc_html( (string) $project->title ) . '</strong></p>';
		if ( 'download' === $route ) {
			echo '<p>' . esc_html__( 'Your finished photos are ready to download. Choose Continue to open your private download page.', 'aperture-core' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'Your proofs are ready to review. Choose Continue to open your private gallery.', 'aperture-core' ) . '</p>';
		}
		// Route travels in the action URL's query string; the raw token
		// stays in the hidden POST field only, never in a POST target URL.
		echo '<form method="post" action="' . esc_url( add_query_arg( array( 'aperture' => $route ), home_url( '/' ) ) ) . '">';
		echo '<input type="hidden" name="aperture" value="' . esc_attr( $route ) . '">';
		echo '<input type="hidden" name="aperture_action" value="continue">';
		echo '<input type="hidden" name="token" value="' . esc_attr( $raw_token ) . '">';
		echo '<p><button type="submit">' . esc_html__( 'Continue', 'aperture-core' ) . '</button></p>';
		echo '</form>';
		self::page_close();
	}

	/**
	 * POST Continue: the explicit exchange. Creates a hashed session row and
	 * sets the session + CSRF cookies, then redirects to the clean portal URL
	 * so the secret leaves the visible URL (SECURITY § Client sessions 2).
	 *
	 * Invite semantics (chosen): the invite itself is NOT marked consumed.
	 * It stays usable until its expiry or until Admin revokes it (issuing a
	 * new invite, reopening proofing, or a full refund), which is what lets
	 * the same client open a fresh session on a new device. Sessions are the
	 * revocable unit: Admin revokes unconsumed token rows, so session rows
	 * keep consumed_at NULL while active.
	 *
	 * @param string $route Route.
	 * @return never Result.
	 */
	private static function handle_exchange( string $route ): never {
		if ( ! Security::throttle_check( 'portal_exchange', 20, 10 * MINUTE_IN_SECONDS ) ) {
			Security::audit( 'client:0', 'portal.exchange', 'portal:0', 'deny', 'throttled' );
			self::render_help_page();
		}

		$purpose   = 'download' === $route ? 'download' : 'invite';
		$raw_token = isset( $_POST['token'] ) && is_string( $_POST['token'] ) ? trim( sanitize_text_field( wp_unslash( (string) $_POST['token'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Routing/exchange reads only: GET is side-effect-free (DL-3) and the exchange is bound to the hashed invitation token plus throttling; no WordPress session or nonce exists pre-exchange (SECURITY.md client sessions).
		$token     = '' !== $raw_token ? self::find_token( $raw_token, $purpose ) : null;
		if ( null === $token || ! self::token_is_usable( $token ) ) {
			Security::audit( 'client:0', 'portal.exchange', 'portal:0', 'deny', null === $token ? 'token_unknown' : 'token_unusable' );
			self::render_help_page();
		}

		$project = self::load_project( (int) $token->project_id );
		if ( null === $project || ! self::project_allows_token( $project, $purpose ) ) {
			Security::audit( 'client:0', 'portal.exchange', 'project:' . (int) $token->project_id, 'deny', 'project_state' );
			self::render_help_page();
		}

		if ( 'download' === $purpose && self::active_release( $project ) === null ) {
			Security::audit( 'client:0', 'portal.exchange', 'project:' . (int) $project->id, 'deny', 'no_active_release' );
			self::render_help_page();
		}

		self::create_session( $token, $project );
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
	 * @param object $token Token.
	 * @param object $project Project.
	 * @return never Result.
	 */
	private static function create_session( object $token, object $project ): never {
		global $wpdb;

		$raw_secret = bin2hex( random_bytes( 32 ) );
		$raw_csrf   = bin2hex( random_bytes( 32 ) );
		$now        = Security::utc_now();
		// The session never outlives the grant it was exchanged from.
		$expires   = (string) $token->expires_at;
		$needs_otp = 1 === (int) $project->require_otp;

		$data = array(
			'project_id'    => (int) $project->id,
			'client_id'     => (int) $token->client_id,
			'purpose'       => 'session',
			'token_hash'    => hash( 'sha256', $raw_secret ),
			'csrf_hash'     => hash( 'sha256', $raw_csrf ),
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
		$session    = (object) $data;

		$cookie_expiry = time() + 14 * DAY_IN_SECONDS;
		self::set_cookie( self::SESSION_COOKIE, $raw_secret, $cookie_expiry );
		self::set_cookie( self::CSRF_COOKIE, $raw_csrf, $cookie_expiry );

		Security::audit( 'client:' . (int) $token->client_id, 'portal.exchange', 'project:' . (int) $project->id, 'commit', 'session_created_from_' . (string) $token->purpose );

		if ( $needs_otp ) {
			$client = self::load_client( (int) $project->client_id );
			if ( null !== $client ) {
				self::issue_otp( $session, $project, $client );
			}
		}

		wp_safe_redirect( self::portal_url() );
		exit;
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
		$path = defined( 'COOKIEPATH' ) && is_string( COOKIEPATH ) && COOKIEPATH !== '' ? COOKIEPATH : '/';
		setcookie(
			$name,
			$value,
			array(
				'expires'  => $expiry,
				'path'     => $path,
				'domain'   => defined( 'COOKIE_DOMAIN' ) && is_string( COOKIE_DOMAIN ) ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * Clear cookie.
	 *
	 * @param string $name Name.
	 * @return void
	 */
	private static function clear_cookie( string $name ): void {
		$path = defined( 'COOKIEPATH' ) && is_string( COOKIEPATH ) && COOKIEPATH !== '' ? COOKIEPATH : '/';
		setcookie(
			$name,
			'',
			array(
				'expires'  => time() - HOUR_IN_SECONDS,
				'path'     => $path,
				'domain'   => defined( 'COOKIE_DOMAIN' ) && is_string( COOKIE_DOMAIN ) ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	// ------------------------------------------------------------------
	// Session loading and CSRF
	// ------------------------------------------------------------------

	/**
	 * Resolve the session cookie to its stored row + project + client.
	 * Every field is re-checked on every request (SEC-018).
	 *
	 * @return array{session: object, project: object, client: object}|null
	 */
	private static function load_session_context(): ?array {
		$raw = isset( $_COOKIE[ self::SESSION_COOKIE ] ) && is_string( $_COOKIE[ self::SESSION_COOKIE ] )
			? trim( sanitize_text_field( wp_unslash( (string) $_COOKIE[ self::SESSION_COOKIE ] ) ) )
			: '';
		if ( '' === $raw ) {
			return null;
		}

		global $wpdb;
		$session = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE token_hash = %s AND purpose = %s LIMIT 1',
				Schema::table( 'tokens' ),
				hash( 'sha256', $raw ),
				'session'
			)
		);
		if ( null === $session || ! self::token_is_usable( $session ) ) {
			return null;
		}

		$project = self::load_project( (int) $session->project_id );
		$client  = self::load_client( (int) $session->client_id );
		if ( null === $project || null === $client ) {
			return null;
		}
		if ( (int) $project->client_id !== (int) $session->client_id || (int) $client->id !== (int) $session->client_id ) {
			return null;
		}
		if ( 'archived' === (string) $project->status ) {
			return null;
		}

		return array(
			'session' => $session,
			'project' => $project,
			'client'  => $client,
		);
	}

	/**
	 * Session is verified.
	 *
	 * @param array $context Context.
	 * @return bool Result.
	 */
	private static function session_is_verified( array $context ): bool {
		if ( 1 !== (int) $context['project']->require_otp ) {
			return true;
		}
		return 1 === (int) $context['session']->otp_verified;
	}

	/**
	 * Session-bound anti-forgery check: the raw CSRF secret travels in its
	 * own HttpOnly cookie; only its sha256 hash is stored on the session row.
	 *
	 * @param object $session Session.
	 * @return bool Result.
	 */
	private static function csrf_is_valid( object $session ): bool {
		$stored = $session->csrf_hash ?? null;
		if ( ! is_string( $stored ) || '' === $stored ) {
			return false;
		}
		$raw = isset( $_COOKIE[ self::CSRF_COOKIE ] ) && is_string( $_COOKIE[ self::CSRF_COOKIE ] )
			? trim( sanitize_text_field( wp_unslash( (string) $_COOKIE[ self::CSRF_COOKIE ] ) ) )
			: '';
		if ( '' === $raw ) {
			return false;
		}
		return hash_equals( $stored, hash( 'sha256', $raw ) );
	}

	/**
	 * Require csrf.
	 *
	 * @param array $context Context.
	 * @return void
	 */
	private static function require_csrf( array $context ): void {
		if ( ! self::csrf_is_valid( $context['session'] ) ) {
			Security::audit(
				'client:' . (int) $context['session']->client_id,
				'portal.csrf',
				'project:' . (int) $context['project']->id,
				'deny',
				'csrf_mismatch'
			);
			self::redirect_with_message( 'err_invalid' );
		}
	}

	// ------------------------------------------------------------------
	// OTP (AC-3)
	// ------------------------------------------------------------------

	/**
	 * Issue a 6-digit code. Only sha256(code . session_token_hash) is stored,
	 * which binds the code to this one session; the csrf_hash column is not
	 * reused for binding. Issuing revokes any earlier unconsumed code for the
	 * same project + client so at most one code is live at a time.
	 *
	 * @param object $session Session.
	 * @param object $project Project.
	 * @param object $client Client.
	 * @return bool Result.
	 */
	private static function issue_otp( object $session, object $project, object $client ): bool {
		global $wpdb;

		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET revoked_at = %s WHERE project_id = %d AND client_id = %d AND purpose = %s AND consumed_at IS NULL AND revoked_at IS NULL',
				Schema::table( 'tokens' ),
				Security::utc_now(),
				(int) $project->id,
				(int) $client->id,
				'otp'
			)
		);

		$code = str_pad( (string) random_int( 0, 999999 ), 6, '0', STR_PAD_LEFT );
		$hash = hash( 'sha256', $code . (string) $session->token_hash );

		$inserted = $wpdb->insert(
			Schema::table( 'tokens' ),
			array(
				'project_id'    => (int) $project->id,
				'client_id'     => (int) $client->id,
				'purpose'       => 'otp',
				'token_hash'    => $hash,
				'csrf_hash'     => null,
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
			wp_mail( (string) $client->client_email, $subject, $body );
		}

		Security::audit( 'client:' . (int) $client->id, 'portal.otp_issue', 'project:' . (int) $project->id, 'commit', 'code_issued' );
		return true;
	}

	/**
	 * The live OTP row for this session's project + client, if any.
	 *
	 * @param array $context Context.
	 * @return object|null Result.
	 */
	private static function active_otp_row( array $context ): ?object {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE project_id = %d AND client_id = %d AND purpose = %s AND consumed_at IS NULL AND revoked_at IS NULL ORDER BY id DESC LIMIT 1',
				Schema::table( 'tokens' ),
				(int) $context['project']->id,
				(int) $context['client']->id,
				'otp'
			)
		);
		return $row ? $row : null;
	}

	/**
	 * Render otp page.
	 *
	 * @param array $context Context.
	 * @return never Result.
	 */
	private static function render_otp_page( array $context ): never {
		$settings = Security::settings();
		$studio   = (string) $settings['studio_name'];

		// OTP issuance is POST-only: the first code is dispatched by the
		// invite-exchange POST (create_session) before it redirects here,
		// and replacements go through the throttled, CSRF-checked resend
		// POST (AC-3). This GET view never issues a code, so refreshes and
		// back-button navigation cannot burn codes or rate limits.

		self::page_open( $studio, __( 'Enter your one-time code', 'aperture-core' ) );
		echo '<h1>' . esc_html( $studio ) . '</h1>';
		echo '<p><strong>' . esc_html( (string) $context['project']->title ) . '</strong></p>';
		self::render_notice();
		echo '<p>' . esc_html__( 'We emailed a 6-digit one-time code to the address on file for this project. Enter it below to continue. The code expires in 10 minutes.', 'aperture-core' ) . '</p>';
		echo '<form method="post" action="' . esc_url( self::portal_url() ) . '">';
		echo '<input type="hidden" name="aperture_action" value="otp_verify">';
		echo '<p><label for="ap_code">' . esc_html__( 'One-time code', 'aperture-core' ) . '</label><br>';
		echo '<input type="text" id="ap_code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required></p>';
		echo '<p><button type="submit">' . esc_html__( 'Verify code', 'aperture-core' ) . '</button></p>';
		echo '</form>';
		echo '<form method="post" action="' . esc_url( self::portal_url() ) . '">';
		echo '<input type="hidden" name="aperture_action" value="otp_resend">';
		echo '<p><button type="submit">' . esc_html__( 'Send a new code', 'aperture-core' ) . '</button></p>';
		echo '</form>';
		self::render_logout_form();
		self::page_close();
	}

	/**
	 * Handle otp resend.
	 *
	 * @param array $context Context.
	 * @return never Result.
	 */
	private static function handle_otp_resend( array $context ): never {
		self::require_csrf( $context );
		if ( ! Security::throttle_check( 'otp_issue_p' . (int) $context['project']->id, 5, 10 * MINUTE_IN_SECONDS ) ) {
			Security::audit( 'client:' . (int) $context['client']->id, 'portal.otp_issue', 'project:' . (int) $context['project']->id, 'deny', 'throttled' );
			self::redirect_with_message( 'err_throttled' );
		}
		self::issue_otp( $context['session'], $context['project'], $context['client'] );
		self::redirect_with_message( 'otp_sent' );
	}

	/**
	 * Handle otp verify.
	 *
	 * @param array $context Context.
	 * @return never Result.
	 */
	private static function handle_otp_verify( array $context ): never {
		self::require_csrf( $context );
		$project = $context['project'];
		$session = $context['session'];
		$client  = $context['client'];

		if ( ! Security::throttle_check( 'otp_verify_p' . (int) $project->id, 10, 10 * MINUTE_IN_SECONDS ) ) {
			Security::audit( 'client:' . (int) $client->id, 'portal.otp_verify', 'project:' . (int) $project->id, 'deny', 'throttled' );
			self::redirect_with_message( 'err_throttled' );
		}

		$code = isset( $_POST['code'] ) && is_string( $_POST['code'] ) ? trim( sanitize_text_field( wp_unslash( (string) $_POST['code'] ) ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The client portal uses a session-bound CSRF token verified before processing (Portal::require_csrf() / gate_download()); WordPress nonces do not apply to this cookie-session flow (SECURITY.md client sessions).
		$otp  = self::active_otp_row( $context );
		if ( null === $otp || ! self::token_is_usable( $otp ) || preg_match( '/^\d{6}$/', $code ) !== 1 ) {
			Security::audit( 'client:' . (int) $client->id, 'portal.otp_verify', 'project:' . (int) $project->id, 'deny', 'otp_unavailable' );
			self::redirect_with_message( 'err_code' );
		}

		// AC-3: the sixth attempt fails even if the code is correct. The
		// counter is claimed atomically before the code is compared.
		global $wpdb;
		$claimed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET attempt_count = attempt_count + 1 WHERE id = %d AND attempt_count < 5 AND consumed_at IS NULL AND revoked_at IS NULL AND expires_at > %s',
				Schema::table( 'tokens' ),
				(int) $otp->id,
				Security::utc_now()
			)
		);
		if ( 1 !== $claimed ) {
			Security::audit( 'client:' . (int) $client->id, 'portal.otp_verify', 'project:' . (int) $project->id, 'deny', 'otp_attempts_exhausted' );
			self::redirect_with_message( 'err_code' );
		}

		$candidate = hash( 'sha256', $code . (string) $session->token_hash );
		if ( ! hash_equals( (string) $otp->token_hash, $candidate ) ) {
			Security::audit( 'client:' . (int) $client->id, 'portal.otp_verify', 'project:' . (int) $project->id, 'deny', 'otp_mismatch' );
			self::redirect_with_message( 'err_code' );
		}

		// One successful use only: consume the code, then verify the session.
		$consumed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET consumed_at = %s WHERE id = %d AND consumed_at IS NULL',
				Schema::table( 'tokens' ),
				Security::utc_now(),
				(int) $otp->id
			)
		);
		if ( 1 !== $consumed ) {
			Security::audit( 'client:' . (int) $client->id, 'portal.otp_verify', 'project:' . (int) $project->id, 'deny', 'otp_replay' );
			self::redirect_with_message( 'err_code' );
		}

		$wpdb->update(
			Schema::table( 'tokens' ),
			array( 'otp_verified' => 1 ),
			array( 'id' => (int) $session->id ),
			array( '%d' ),
			array( '%d' )
		);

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
	 * @return never Result.
	 */
	private static function stream_proof( array $context ): never {
		$project  = $context['project'];
		$asset_id = isset( $_GET['asset'] ) ? absint( $_GET['asset'] ) : 0;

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
		if ( null === $asset ) {
			Security::audit( 'client:' . (int) $context['client']->id, 'portal.proof_view', 'project:' . (int) $project->id, 'deny', 'asset_not_in_scope' );
			status_header( 404 );
			exit( esc_html__( 'File unavailable.', 'aperture-core' ) );
		}

		Media::stream_private_file(
			(string) $asset->derivative_rel_path,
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
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Selection map for the current revision: asset_id => row.
	 *
	 * @param object $project Project.
	 * @return array<int, object>
	 */
	private static function selection_map( object $project ): array {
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
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE project_id = %d AND proofing_revision = %d',
				Schema::table( 'approvals' ),
				(int) $project->id,
				(int) $project->proofing_revision
			)
		);
		return $row ? $row : null;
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

	/**
	 * Render hub.
	 *
	 * @param array $context Context.
	 * @return never Result.
	 */
	private static function render_hub( array $context ): never {
		$project  = $context['project'];
		$settings = Security::settings();
		$studio   = (string) $settings['studio_name'];
		$status   = (string) $project->status;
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

		self::page_open( $studio, (string) $project->title );
		echo '<h1>' . esc_html( $studio ) . '</h1>';
		echo '<p><strong>' . esc_html( (string) $project->title ) . '</strong></p>';
		self::render_notice();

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

		if ( 'released' === $status ) {
			self::render_downloads_section( $context );
		} elseif ( 'approved' === $status ) {
			echo '<p>' . esc_html__( 'Your finished photos are being prepared. This page will offer downloads once the studio releases them.', 'aperture-core' ) . '</p>';
		} elseif ( 'proofing' !== $status ) {
			echo '<p>' . esc_html__( 'This gallery is not open yet. If you were expecting access, contact the studio for help.', 'aperture-core' ) . '</p>';
			self::render_logout_form();
			self::page_close();
		}

		// Gallery (read-only once approved).
		$editable = 'proofing' === $status && null === $approval;
		echo '<section aria-label="' . esc_attr__( 'Gallery', 'aperture-core' ) . '">';
		echo '<h2>' . sprintf( /* translators: %d: Proofing round number. */ esc_html__( 'Gallery — Round %d', 'aperture-core' ), (int) $project->proofing_revision ) . '</h2>';
		if ( array() === $proofs ) {
			echo '<p>' . esc_html__( 'No proofs have been added yet.', 'aperture-core' ) . '</p>';
		}
		foreach ( $proofs as $proof ) {
			$asset_id = (int) $proof->id;
			$sel      = $sel_map[ $asset_id ] ?? null;
			$is_sel   = null !== $sel && 1 === (int) $sel->is_selected;
			$comment  = null !== $sel ? (string) ( $sel->client_comment ?? '' ) : '';
			$img_url  = add_query_arg(
				array(
					'aperture'        => 'portal',
					'aperture_action' => 'proof',
					'asset'           => $asset_id,
				),
				home_url( '/' )
			);
			echo '<figure>';
			echo '<img src="' . esc_url( $img_url ) . '" alt="' . esc_attr( (string) $proof->display_label ) . '" loading="lazy" style="max-width:100%;height:auto;">';
			echo '<figcaption>' . esc_html( (string) $proof->display_label )
				. ( $is_sel ? ' — <strong>' . esc_html__( 'Selected', 'aperture-core' ) . '</strong>' : '' ) . '</figcaption>';
			echo '</figure>';

			if ( $editable ) {
				echo '<form method="post" action="' . esc_url( self::portal_url() ) . '">';
				echo '<input type="hidden" name="aperture_action" value="select">';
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
				'<strong>' . esc_html( self::format_money( $price['total_cents'], (string) $project->currency ) ) . '</strong>'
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
				echo '<input type="hidden" name="aperture_action" value="approve">';
				echo '<p><label><input type="checkbox" name="confirm" value="1" required> ' . esc_html__( 'I confirm this selection and price. Approving locks this round.', 'aperture-core' ) . '</label></p>';
				echo '<p><button type="submit">' . esc_html__( 'Confirm approval', 'aperture-core' ) . '</button></p>';
				echo '</form>';
			}
			echo '</section>';
		}

		self::render_logout_form();
		self::page_close();
	}

	// ------------------------------------------------------------------
	// Selections (autosave — never an approval)
	// ------------------------------------------------------------------

	/**
	 * Handle select.
	 *
	 * @param array $context Context.
	 * @return never Result.
	 */
	private static function handle_select( array $context ): never {
		self::require_csrf( $context );
		$project = $context['project'];

		if ( 'proofing' !== (string) $project->status || self::approval_for_current_revision( $project ) !== null ) {
			Security::audit( 'client:' . (int) $context['client']->id, 'portal.select', 'project:' . (int) $project->id, 'deny', 'selections_locked' );
			self::redirect_with_message( 'err_locked' );
		}

		$asset_id = isset( $_POST['asset_id'] ) ? absint( $_POST['asset_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The client portal uses a session-bound CSRF token verified before processing (Portal::require_csrf() / gate_download()); WordPress nonces do not apply to this cookie-session flow (SECURITY.md client sessions).

		global $wpdb;
		$asset = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE id = %d AND project_id = %d AND asset_kind = %s AND proofing_revision = %d',
				Schema::table( 'assets' ),
				$asset_id,
				(int) $project->id,
				'proof',
				(int) $project->proofing_revision
			)
		);
		if ( null === $asset ) {
			Security::audit( 'client:' . (int) $context['client']->id, 'portal.select', 'project:' . (int) $project->id, 'deny', 'asset_not_in_scope' );
			self::redirect_with_message( 'err_invalid' );
		}

		$selected = isset( $_POST['selected'] ) && '1' === sanitize_text_field( wp_unslash( (string) $_POST['selected'] ) ) ? 1 : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The client portal uses a session-bound CSRF token verified before processing (Portal::require_csrf() / gate_download()); WordPress nonces do not apply to this cookie-session flow (SECURITY.md client sessions).
		$comment  = isset( $_POST['comment'] ) && is_string( $_POST['comment'] ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The client portal uses a session-bound CSRF token verified before processing (Portal::require_csrf() / gate_download()); WordPress nonces do not apply to this cookie-session flow (SECURITY.md client sessions).
			? substr( sanitize_textarea_field( wp_unslash( (string) $_POST['comment'] ) ), 0, 1000 ) // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The client portal uses a session-bound CSRF token verified before processing (Portal::require_csrf() / gate_download()); WordPress nonces do not apply to this cookie-session flow (SECURITY.md client sessions).
			: '';

		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (project_id, proofing_revision, asset_id, is_selected, client_comment, updated_at)
             VALUES (%d, %d, %d, %d, %s, %s)
             ON DUPLICATE KEY UPDATE is_selected = VALUES(is_selected), client_comment = VALUES(client_comment), updated_at = VALUES(updated_at)',
				Schema::table( 'selections' ),
				(int) $project->id,
				(int) $project->proofing_revision,
				$asset_id,
				$selected,
				$comment,
				Security::utc_now()
			)
		);

		self::redirect_with_message( 'saved' );
	}

	// ------------------------------------------------------------------
	// Approval (PR-3)
	// ------------------------------------------------------------------

	/**
	 * Handle approve.
	 *
	 * @param array $context Context.
	 * @return never Result.
	 */
	private static function handle_approve( array $context ): never {
		self::require_csrf( $context );
		$project = $context['project'];
		$client  = $context['client'];

		if ( ! isset( $_POST['confirm'] ) || '1' !== sanitize_text_field( wp_unslash( (string) $_POST['confirm'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The client portal uses a session-bound CSRF token verified before processing (Portal::require_csrf() / gate_download()); WordPress nonces do not apply to this cookie-session flow (SECURITY.md client sessions).
			self::redirect_with_message( 'err_invalid' );
		}
		if ( 'proofing' !== (string) $project->status ) {
			Security::audit( 'client:' . (int) $client->id, 'portal.approve', 'project:' . (int) $project->id, 'deny', 'not_proofing' );
			self::redirect_with_message( 'err_locked' );
		}

		global $wpdb;
		$lock_name = 'aperture_approve_' . (int) $project->id;
		$locked    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock_name ) ) === 1;

		try {
			// Re-read the CURRENT selections under the lock so a concurrent
			// or repeated approval produces exactly one snapshot (PR-3).
			$existing = self::approval_for_current_revision( $project );
			if ( null !== $existing ) {
				self::redirect_with_message( 'already_approved' );
			}

			$rows         = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT asset_id FROM %i WHERE project_id = %d AND proofing_revision = %d AND is_selected = 1 ORDER BY asset_id ASC',
					Schema::table( 'selections' ),
					(int) $project->id,
					(int) $project->proofing_revision
				)
			);
			$selected_ids = array();
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$selected_ids[] = (int) $row->asset_id;
			}
			if ( array() === $selected_ids ) {
				self::redirect_with_message( 'err_no_selection' );
			}

			$price    = self::price_for( $project, $selected_ids );
			$inserted = $wpdb->insert(
				Schema::table( 'approvals' ),
				array(
					'project_id'              => (int) $project->id,
					'proofing_revision'       => (int) $project->proofing_revision,
					'selected_asset_ids_json' => (string) wp_json_encode( $selected_ids ),
					'selected_count'          => $price['count'],
					'total_price_cents'       => $price['total_cents'],
					'currency'                => (string) $project->currency,
					'approved_at'             => Security::utc_now(),
				),
				array( '%d', '%d', '%s', '%d', '%d', '%s', '%s' )
			);

			if ( 1 !== $inserted ) {
				// The UNIQUE (project, revision) key is the backstop: a
				// racing confirm that lost the insert race finds the
				// winner's snapshot and reports it as its own result.
				$winner = self::approval_for_current_revision( $project );
				if ( null !== $winner ) {
					self::redirect_with_message( 'already_approved' );
				}
				Security::audit( 'client:' . (int) $client->id, 'portal.approve', 'project:' . (int) $project->id, 'deny', 'insert_failed' );
				self::redirect_with_message( 'err_invalid' );
			}

			$wpdb->update(
				Schema::table( 'projects' ),
				array(
					'status'     => 'approved',
					'updated_at' => Security::utc_now(),
				),
				array( 'id' => (int) $project->id ),
				array( '%s', '%s' ),
				array( '%d' )
			);

			Security::audit( 'client:' . (int) $client->id, 'portal.approve', 'project:' . (int) $project->id, 'commit', 'approved_rev_' . (int) $project->proofing_revision );

			// Notify the owner (PRD workflow step 4).
			$owner_id = Security::owner_id();
			$owner    = $owner_id > 0 ? get_userdata( $owner_id ) : false;
			if ( $owner instanceof \WP_User && is_email( $owner->user_email ) ) {
				$settings = Security::settings();
				$subject  = sprintf( /* translators: %s: Studio name. */ __( '%s — a client approved their proofs', 'aperture-core' ), (string) $settings['studio_name'] );
				$body     = sprintf(
					/* translators: 1: Project title, 2: Round number, 3: Approved image count, 4: Total price. */
					__( "Project \"%1\$s\" (Round %2\$d) was approved.\n\nImages approved: %3\$d\nTotal: %4\$s\n\nSign in to match finals and release the gallery.", 'aperture-core' ),
					(string) $project->title,
					(int) $project->proofing_revision,
					$price['count'],
					self::format_money( $price['total_cents'], (string) $project->currency )
				);
				wp_mail( $owner->user_email, $subject, $body );
			}

			self::redirect_with_message( 'approved' );
		} finally {
			if ( $locked ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
			}
		}
	}

	// ------------------------------------------------------------------
	// Downloads (DL-1, DL-2, DL-4)
	// ------------------------------------------------------------------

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

		global $wpdb;
		$release = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE project_id = %d AND proofing_revision = %d AND revoked_at IS NULL ORDER BY id DESC LIMIT 1',
				Schema::table( 'releases' ),
				(int) $project->id,
				(int) $project->proofing_revision
			)
		);
		if ( null === $release ) {
			return null;
		}
		if ( (string) $release->expires_at <= Security::utc_now() ) {
			return null;
		}
		if ( (int) $release->download_count >= (int) $release->max_downloads ) {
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
		if ( null === $approval ) {
			return null;
		}

		return $release;
	}

	/**
	 * Download entitlement for this session: a live (non-revoked, unexpired)
	 * download grant row for the same project + client, minted at or after
	 * the active release was created. The tokens table has no release
	 * column, so the created_at binding is what stops a token minted under
	 * an earlier release from becoming valid again after a revoke/restore
	 * or re-release cycle. The comparison is INCLUSIVE: release and token
	 * are routinely minted in the same MySQL DATETIME second, and an equal
	 * timestamp must pass. Admin also revokes these rows on revoke / reopen
	 * / full refund, so their existence tracks the grant. Note PY-3: a
	 * partial-refund hold alone does NOT remove an already-active release,
	 * so it is deliberately not checked here.
	 *
	 * @param object $project Project.
	 * @param object $client Client.
	 * @param object $release Release.
	 * @return bool Result.
	 */
	private static function has_live_download_grant( object $project, object $client, object $release ): bool {
		global $wpdb;
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE project_id = %d AND client_id = %d AND purpose = %s AND revoked_at IS NULL AND expires_at > %s AND created_at >= %s',
				Schema::table( 'tokens' ),
				(int) $project->id,
				(int) $client->id,
				'download',
				Security::utc_now(),
				(string) $release->created_at
			)
		);
		return $count > 0;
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
	 * @return void
	 */
	private static function render_downloads_section( array $context ): void {
		$project = $context['project'];
		$release = self::active_release( $project );

		echo '<section aria-label="' . esc_attr__( 'Downloads', 'aperture-core' ) . '">';
		echo '<h2>' . esc_html__( 'Downloads', 'aperture-core' ) . '</h2>';
		if ( null === $release || ! self::has_live_download_grant( $project, $context['client'], $release ) ) {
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
			echo '<input type="hidden" name="aperture_action" value="download_file">';
			echo '<input type="hidden" name="asset_id" value="' . (int) $entry['final_asset_id'] . '">';
			echo '<button type="submit">' . esc_html__( 'Download', 'aperture-core' ) . '</button>';
			echo '</form></li>';
		}
		echo '</ul>';

		echo '<form method="post" action="' . esc_url( self::download_url() ) . '">';
		echo '<input type="hidden" name="aperture_action" value="download_zip">';
		echo '<p><button type="submit">' . esc_html__( 'Download all as ZIP', 'aperture-core' ) . '</button></p>';
		echo '</form>';
		echo '</section>';
	}

	/**
	 * Full gate for a download POST, re-run at commit time: CSRF, live
	 * grant, active release. Returns the release or denies generically.
	 *
	 * @param array $context Context.
	 * @return object Result.
	 */
	private static function gate_download( array $context ): object {
		self::require_csrf( $context );
		$project = $context['project'];

		$release = self::active_release( $project );
		if ( null === $release || ! self::has_live_download_grant( $project, $context['client'], $release ) ) {
			Security::audit( 'client:' . (int) $context['client']->id, 'portal.download', 'project:' . (int) $project->id, 'deny', 'no_active_grant' );
			self::redirect_with_message( 'err_download' );
		}
		return $release;
	}

	/**
	 * Atomically claim one download (DL-2): the increment only lands when
	 * the release is still live and under its cap, so concurrent redemptions
	 * cannot both spend the last download.
	 *
	 * @param object $release Release.
	 * @return bool Result.
	 */
	private static function claim_download( object $release ): bool {
		global $wpdb;
		$claimed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET download_count = download_count + 1 WHERE id = %d AND download_count < max_downloads AND revoked_at IS NULL AND expires_at > %s',
				Schema::table( 'releases' ),
				(int) $release->id,
				Security::utc_now()
			)
		);
		return 1 === $claimed;
	}

	/**
	 * Handle download file.
	 *
	 * @param array $context Context.
	 * @return never Result.
	 */
	private static function handle_download_file( array $context ): never {
		$release  = self::gate_download( $context );
		$project  = $context['project'];
		$asset_id = isset( $_POST['asset_id'] ) ? absint( $_POST['asset_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The client portal uses a session-bound CSRF token verified before processing (Portal::require_csrf() / gate_download()); WordPress nonces do not apply to this cookie-session flow (SECURITY.md client sessions).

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
			Security::audit( 'client:' . (int) $context['client']->id, 'portal.download', 'project:' . (int) $project->id, 'deny', 'asset_not_in_manifest' );
			self::redirect_with_message( 'err_download' );
		}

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
		if ( null === $asset ) {
			Security::audit( 'client:' . (int) $context['client']->id, 'portal.download', 'project:' . (int) $project->id, 'deny', 'final_not_found' );
			self::redirect_with_message( 'err_download' );
		}

		if ( ! self::claim_download( $release ) ) {
			Security::audit( 'client:' . (int) $context['client']->id, 'portal.download', 'project:' . (int) $project->id, 'deny', 'download_limit_reached' );
			self::redirect_with_message( 'err_download' );
		}

		Security::audit( 'client:' . (int) $context['client']->id, 'portal.download', 'project:' . (int) $project->id, 'commit', 'file_downloaded' );
		Media::stream_private_file(
			$match['derivative_rel_path'],
			(string) $asset->mime_type,
			'' !== $match['display_label'] ? $match['display_label'] : (string) $asset->display_label,
			false
		);
	}

	/**
	 * Handle download zip.
	 *
	 * @param array $context Context.
	 * @return never Result.
	 */
	private static function handle_download_zip( array $context ): never {
		$release = self::gate_download( $context );
		$project = $context['project'];

		if ( '' === (string) $release->zip_rel_path ) {
			Security::audit( 'client:' . (int) $context['client']->id, 'portal.download', 'project:' . (int) $project->id, 'deny', 'zip_missing' );
			self::redirect_with_message( 'err_download' );
		}

		if ( ! self::claim_download( $release ) ) {
			Security::audit( 'client:' . (int) $context['client']->id, 'portal.download', 'project:' . (int) $project->id, 'deny', 'download_limit_reached' );
			self::redirect_with_message( 'err_download' );
		}

		Security::audit( 'client:' . (int) $context['client']->id, 'portal.download', 'project:' . (int) $project->id, 'commit', 'zip_downloaded' );
		Media::stream_private_file(
			(string) $release->zip_rel_path,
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
	 * @return never Result.
	 */
	private static function handle_logout( array $context ): never {
		self::require_csrf( $context );

		global $wpdb;
		$wpdb->update(
			Schema::table( 'tokens' ),
			array( 'revoked_at' => Security::utc_now() ),
			array( 'id' => (int) $context['session']->id ),
			array( '%s' ),
			array( '%d' )
		);
		self::clear_cookie( self::SESSION_COOKIE );
		self::clear_cookie( self::CSRF_COOKIE );

		Security::audit( 'client:' . (int) $context['client']->id, 'portal.logout', 'project:' . (int) $context['project']->id, 'commit', 'session_revoked' );
		wp_safe_redirect( home_url( '/' ) );
		exit;
	}

	/**
	 * Render logout form.
	 *
	 * @return void
	 */
	private static function render_logout_form(): void {
		echo '<form method="post" action="' . esc_url( self::portal_url() ) . '">';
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
	 * @param string $raw_token Raw token.
	 * @param string $purpose Purpose.
	 * @return object|null Result.
	 */
	private static function find_token( string $raw_token, string $purpose ): ?object {
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE token_hash = %s AND purpose = %s LIMIT 1',
				Schema::table( 'tokens' ),
				hash( 'sha256', $raw_token ),
				$purpose
			)
		);
		return $row ? $row : null;
	}

	/**
	 * A stored token is usable only while unrevoked and unexpired
	 * (string comparison is exact for the UTC 'Y-m-d H:i:s' format).
	 *
	 * @param object $token Token.
	 * @return bool Result.
	 */
	private static function token_is_usable( object $token ): bool {
		if ( null !== $token->revoked_at ) {
			return false;
		}
		return (string) $token->expires_at > Security::utc_now();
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
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				Schema::table( 'projects' ),
				$project_id
			)
		);
		return $row ? $row : null;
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
		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				Schema::table( 'clients' ),
				$client_id
			)
		);
		if ( null === $row || null !== $row->erased_at ) {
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
		return add_query_arg( array( 'aperture' => 'portal' ), home_url( '/' ) );
	}

	/**
	 * Download url.
	 *
	 * @return string Result.
	 */
	private static function download_url(): string {
		return add_query_arg( array( 'aperture' => 'download' ), home_url( '/' ) );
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
