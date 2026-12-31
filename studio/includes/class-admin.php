<?php
/**
 * Admin screens and handlers for Aperture Core.
 *
 * @package ApertureCore
 */

declare(strict_types=1);

namespace ApertureCore;

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI and admin-post handlers: projects, uploads, invitations, payments, releases, settings.
 *
 * @phpstan-type FinancialState array{
 *     project:object, approval:?object, approval_id:?int, satisfied:bool, due_cents:int, paid_cents:int, balance_cents:int,
 *     currency:string, payment_required:bool, partial_refund_hold:bool, latest_payment_id:int,
 *     is_release_eligible:bool, entries:array<int,\stdClass>
 * }
 */
final class Admin {

	/**
	 * Register.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'register_menus' ) );
		add_action( 'admin_menu', array( self::class, 'guard_project_detail_access' ), 1 );
		add_action( 'admin_head', array( self::class, 'hide_completed_setup_menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_admin_assets' ) );
		add_action( 'admin_notices', array( self::class, 'render_handoff_notice' ) );

		add_action( 'admin_post_aperture_admin_preview', array( self::class, 'admin_preview' ) );
		add_action( 'admin_post_nopriv_aperture_admin_preview', array( self::class, 'admin_preview' ) );
		add_action( 'admin_post_aperture_gallery_preview', array( Portal::class, 'gallery_preview' ) );
		add_action( 'admin_post_nopriv_aperture_gallery_preview', array( Portal::class, 'gallery_preview' ) );

		$actions = array(
			'aperture_claim_owner'         => array( self::class, 'handle_claim_owner' ),
			'aperture_onboarding_owner'    => array( self::class, 'handle_onboarding_owner' ),
			'aperture_onboarding_identity' => array( self::class, 'handle_onboarding_identity' ),
			'aperture_onboarding_storage'  => array( self::class, 'handle_onboarding_storage' ),
			'aperture_onboarding_finish'   => array( self::class, 'handle_onboarding_finish' ),
			'aperture_save_settings'       => array( self::class, 'handle_save_settings' ),
			'aperture_create_project'      => array( self::class, 'handle_create_project' ),
			'aperture_update_assignment'   => array( self::class, 'handle_update_assignment' ),
			'aperture_upload_assets'       => array( self::class, 'handle_upload_assets' ),
			'aperture_delete_assets'       => array( self::class, 'handle_delete_assets' ),
			'aperture_revoke_invite'       => array( self::class, 'handle_revoke_invite' ),
			'aperture_publish_invite'      => array( self::class, 'handle_publish_invite' ),
			'aperture_reopen_proofing'     => array( self::class, 'handle_reopen_proofing' ),
			'aperture_record_payment'      => array( self::class, 'handle_record_payment' ),
			'aperture_clear_hold'          => array( self::class, 'handle_clear_hold' ),
			'aperture_release_project'     => array( self::class, 'handle_release_project' ),
			'aperture_fulfill_manually'    => array( self::class, 'handle_fulfill_manually' ),
			'aperture_manage_release'      => array( self::class, 'handle_manage_release' ),
		);

		foreach ( $actions as $hook => $callback ) {
			add_action( 'admin_post_' . $hook, $callback );
			add_action( 'admin_post_nopriv_' . $hook, array( self::class, 'deny_anonymous_action' ) );
		}
	}

	/** Authorize private gallery and image reads against the current WordPress user. */
	public static function require_preview_project(): object {
		Security::require_secure_transport();
		if ( ! is_user_logged_in() ) {
			Security::deny( 'authentication' );
		}
		$method = Security::request_method();
		if ( ! in_array( $method, array( 'GET', 'HEAD' ), true ) ) {
			// The shared denial defaults to POST for admin mutations.
			header_register_callback(
				static function (): void {
					header( 'Allow: GET, HEAD' );
				}
			);
			Security::deny( 'invalid_method', 405 );
		}

		$project_id = filter_input( INPUT_GET, 'project_id', FILTER_VALIDATE_INT );
		if ( ! is_int( $project_id ) || $project_id < 1 ) {
			Security::deny( 'asset_scope_denied', 404 );
		}
		return self::require_project( $project_id );
	}

	/** Read current-round derivatives with the same authorization as project detail. */
	public static function admin_preview(): never {
		/**
		 * WordPress database connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$project    = self::require_preview_project();
		$project_id = filter_var( $project->id ?? null, FILTER_VALIDATE_INT );
		if ( ! is_int( $project_id ) || $project_id < 1 ) {
			Security::deny( 'asset_scope_denied', 404 );
		}
		$method   = Security::request_method();
		$asset_id = filter_input( INPUT_GET, 'asset_id', FILTER_VALIDATE_INT );
		if ( ! is_int( $asset_id ) || $asset_id < 1 ) {
			Security::deny( 'asset_scope_denied', 404 );
		}
		$revision = filter_var( $project->proofing_revision ?? null, FILTER_VALIDATE_INT );
		if ( ! is_int( $revision ) || $revision < 1 ) {
			Security::deny( 'asset_scope_denied', 404 );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read authoritative current-round metadata before opening a private file.
		$asset = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT asset_kind, derivative_rel_path, mime_type FROM %i WHERE id = %d AND project_id = %d AND proofing_revision = %d',
				Schema::table( 'assets' ),
				$asset_id,
				$project_id,
				$revision
			)
		);

		if ( ! is_object( $asset ) ) {
			Security::deny( 'asset_scope_denied', 404 );
		}
		$category = match ( $asset->asset_kind ?? null ) {
			'proof' => 'proofs',
			'final' => 'finals',
			default => null,
		};
		$key  = $asset->derivative_rel_path ?? null;
		$mime = $asset->mime_type ?? null;
		if ( null === $category || ! is_string( $key ) || ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/tiff' ), true ) ) {
			Security::deny( 'asset_scope_denied', 404 );
		}
		$file = Media::open_private_file( $project_id, $category, $key );
		if ( null === $file ) {
			Security::deny( 'storage_containment_denied', 404 );
		}
		if ( 'HEAD' === $method ) {
			Security::send_private_nocache_headers();
			header( 'Content-Type: ' . $mime );
			header( 'Content-Length: ' . $file['size'] );
			header( 'Content-Disposition: inline; filename="preview"' );
			exit;
		}
		Media::stream_private_file( $file, $mime, 'preview', true );
	}

	/**
	 * Link directly to the protected image when the lightbox is unavailable.
	 *
	 * @param int   $project_id Authorized project.
	 * @param mixed $asset      Asset from the current project and round.
	 * @param mixed $selection  Client feedback on the corresponding proof.
	 */
	private static function preview_link( int $project_id, $asset, $selection ): void {
		if ( ! is_object( $asset ) ) {
			return;
		}
		$id     = filter_var( $asset->id ?? null, FILTER_VALIDATE_INT );
		$width  = filter_var( $asset->width ?? null, FILTER_VALIDATE_INT );
		$height = filter_var( $asset->height ?? null, FILTER_VALIDATE_INT );
		$label  = $asset->display_label ?? null;
		if ( ! is_int( $id ) || $id < 1 || ! is_int( $width ) || $width < 1 || ! is_int( $height ) || $height < 1 || ! is_string( $label ) ) {
			return;
		}
		$comment = is_object( $selection ) ? ( $selection->client_comment ?? '' ) : '';
		$url     = self::preview_url( $project_id, $id );
		?>
		<a class="ap-preview" href="<?php echo esc_url( $url ); ?>" data-comment="<?php echo esc_attr( is_string( $comment ) ? $comment : '' ); ?>">
			<img loading="lazy" decoding="async" width="<?php echo (int) $width; ?>" height="<?php echo (int) $height; ?>" src="<?php echo esc_url( $url ); ?>" alt="<?php echo esc_attr( $label ); ?>">
		</a>
		<?php
	}

	/**
	 * Build a private, session-authorized derivative URL.
	 *
	 * @param int $project_id Project ID.
	 * @param int $id         Asset ID.
	 */
	public static function preview_url( int $project_id, int $id ): string {
		return add_query_arg(
			array(
				'action'     => 'aperture_admin_preview',
				'project_id' => $project_id,
				'asset_id'   => $id,
			),
			admin_url( 'admin-post.php' )
		);
	}

	/** Audit requests WordPress would otherwise reject before Studio runs. */
	public static function deny_anonymous_action(): never {
		Security::require_post();
		Security::deny( 'authentication' );
	}

	/** Only an unclaimed, incomplete installation permits owner designation. */
	private static function can_claim(): bool {
		return ! self::onboarding_complete() && 0 === Security::owner_id() && current_user_can( 'manage_options' );
	}

	/** Once designated, only the owner can finish configuring this studio. */
	private static function can_configure(): bool {
		return ! self::onboarding_complete() && current_user_can( 'manage_options' ) && Security::can_manage_settings();
	}

	/**
	 * Verify transport, method, origin and authority before reading object IDs.
	 *
	 * @param string $action Fixed handler name.
	 */
	private static function require_action( string $action ): void {
		Security::require_post();
		if ( ! Security::request_origin_is_valid() ) {
			Security::deny( 'origin' );
		}
		$allowed = is_user_logged_in() && match ( $action ) {
			'claim_owner', 'onboarding_owner' => self::can_claim(),
			'onboarding_identity', 'onboarding_storage', 'onboarding_finish' => self::can_configure(),
			'save_settings' => Security::can_manage_settings(),
			'create_project', 'update_assignment', 'delete_assets', 'revoke_invite', 'publish_invite', 'reopen_proofing' => Security::is_owner() && current_user_can( Security::CAP_PROJECTS ),
			'record_payment', 'clear_hold' => Security::can_manage_payments() && current_user_can( Security::CAP_PROJECTS ),
			'upload_assets' => current_user_can( Security::CAP_PROJECTS ),
			'fulfill_manually' => Security::is_owner() && current_user_can( Security::CAP_PROJECTS ) && current_user_can( Security::CAP_DELIVERY ),
			'release_project', 'manage_release' => current_user_can( Security::CAP_PROJECTS ) && current_user_can( Security::CAP_DELIVERY ),
			default => false,
		};
		if ( ! $allowed ) {
			Security::deny( 'capability_denied' );
		}
	}

	/**
	 * Enforce the same scope and response for absent and inaccessible rows.
	 *
	 * @param int  $project_id Requested project.
	 * @param bool $delivery   Require a delivery grant.
	 */
	private static function require_project( int $project_id, bool $delivery = false ): object {
		$project = self::load_project( $project_id );
		if ( null === $project || ! Security::can_access_project( $project ) ) {
			Security::deny( Security::is_owner() ? 'project_scope_denied' : 'assignment_denied' );
		}
		if ( $delivery && ! Security::can_deliver_project( $project ) ) {
			Security::deny( 'capability_denied' );
		}
		return $project;
	}

	/**
	 * Register menus.
	 *
	 * @return void
	 */
	public static function register_menus(): void {
		$onboarding_done = ! self::can_claim() && ! self::can_configure();
		$can_projects    = current_user_can( Security::CAP_PROJECTS );
		$is_admin        = current_user_can( 'manage_options' );

		if ( ! $can_projects && ! $is_admin ) {
			return;
		}

		if ( ! $can_projects ) {
			// An administrator without studio capabilities (for example the
			// person installing the plugin before an owner exists) only ever
			// sees the setup wizard, and only while onboarding is incomplete.
			// The page stays registered after completion (removed from the
			// displayed menu only) so a direct visit is answered by the
			// wizard's own 403 instead of a WordPress "page not found":
			// menu.php resolves the page through the registration records,
			// which remove_menu_page() leaves intact for a top-level page.
			add_menu_page(
				'Aperture Setup',
				'Aperture Core',
				'manage_options',
				'aperture-setup',
				array( self::class, 'render_setup_wizard' ),
				'dashicons-camera',
				26
			);
			if ( $onboarding_done ) {
				remove_menu_page( 'aperture-setup' );
			}
			return;
		}

		add_menu_page(
			'Aperture Projects',
			'Aperture Core',
			Security::CAP_PROJECTS,
			'aperture-projects',
			array( self::class, 'render_projects_router' ),
			'dashicons-camera',
			26
		);

		add_submenu_page(
			'aperture-projects',
			'All Projects',
			'All Projects',
			Security::CAP_PROJECTS,
			'aperture-projects',
			array( self::class, 'render_projects_router' )
		);

		if ( Security::is_owner() ) {
			add_submenu_page(
				'aperture-projects',
				'Add New Project',
				'Add New Project',
				Security::CAP_PROJECTS,
				'aperture-project-new',
				array( self::class, 'render_project_new' )
			);
		}

		if ( Security::can_manage_settings() ) {
			add_submenu_page(
				'aperture-projects',
				'Settings & Health',
				'Settings & Health',
				Security::CAP_SETTINGS,
				'aperture-settings',
				array( self::class, 'render_settings_screen' )
			);
		}

		if ( $is_admin ) {
			// Always registered for administrators: after onboarding
			// completes, the item is hidden from the rendered sidebar by
			// hide_completed_setup_menu() (admin_head), while the page
			// itself stays routable so its own 403 guard can answer.
			// Removing the submenu entry at registration time would break
			// WordPress's parent resolution and turn the visit into a 404.
			add_submenu_page(
				'aperture-projects',
				'Setup Wizard',
				'Setup Wizard',
				'manage_options',
				'aperture-setup',
				array( self::class, 'render_setup_wizard' )
			);
		}
	}

	/**
	 * Hide the Setup Wizard item from the rendered sidebar once onboarding
	 * is complete. Runs on admin_head — after menu.php has resolved and
	 * authorized the current page, before the sidebar markup is printed —
	 * so routing is unaffected.
	 *
	 * @return void
	 */
	public static function hide_completed_setup_menu(): void {
		if ( ! self::onboarding_complete() ) {
			return;
		}
		global $submenu;
		if ( ! isset( $submenu['aperture-projects'] ) || ! is_array( $submenu['aperture-projects'] ) ) {
			return;
		}
		foreach ( $submenu['aperture-projects'] as $i => $item ) {
			if ( isset( $item[2] ) && 'aperture-setup' === $item[2] ) {
				unset( $submenu['aperture-projects'][ $i ] );
			}
		}
	}

	/**
	 * Whether the first-run setup wizard has been completed.
	 *
	 * @return bool Result.
	 */
	private static function onboarding_complete(): bool {
		return (bool) get_option( 'aperture_onboarding_complete', false );
	}

	/**
	 * Enqueue the admin stylesheet and script on Aperture Core screens only.
	 *
	 * The matching admin hook suffixes are toplevel_page_aperture-projects,
	 * toplevel_page_aperture-setup, aperture-core_page_aperture-projects,
	 * aperture-core_page_aperture-project-new, aperture-core_page_aperture-settings
	 * and aperture-core_page_aperture-setup; the page slug check below covers
	 * all of them without depending on the parent menu slug.
	 *
	 * @return void
	 */
	public static function enqueue_admin_assets(): void {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing check used only to decide asset loading; no state changes.
		if ( ! in_array( $page, array( 'aperture-projects', 'aperture-project-new', 'aperture-settings', 'aperture-setup' ), true ) ) {
			return;
		}
		wp_enqueue_style(
			'aperture-admin',
			plugins_url( 'assets/admin.css', APERTURE_CORE_FILE ),
			array(),
			VERSION
		);
		wp_enqueue_script(
			'aperture-admin',
			plugins_url( 'assets/admin.js', APERTURE_CORE_FILE ),
			array(),
			VERSION,
			true
		);
	}

	/**
	 * One-time handoff notice for an administrator who designated a different
	 * account as studio owner during onboarding Step 1.
	 *
	 * @return void
	 */
	public static function render_handoff_notice(): void {
		$uid = get_current_user_id();
		if ( $uid <= 0 || ! is_admin() ) {
			return;
		}
		$key   = 'aperture_handoff_notice_' . $uid;
		$owner = get_transient( $key );
		if ( ! is_string( $owner ) || '' === $owner ) {
			return;
		}
		delete_transient( $key );
		printf(
			'<div class="notice notice-success is-dismissible"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: display name of the designated studio owner. */
					__( 'Studio ownership assigned to %s. Sign in as that account to finish setup Steps 2-4.', 'aperture-core' ),
					$owner
				)
			)
		);
	}

	/**
	 * Render claim owner screen.
	 *
	 * @return void
	 */
	public static function render_claim_owner_screen(): void {
		// Backwards-compatible entry point: owner designation now happens in
		// Step 1 of the setup wizard.
		if ( ! self::can_claim() ) {
			Security::deny( 'capability_denied' );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=aperture-setup&step=1' ) );
		exit;
	}

	/**
	 * Render the first-run setup wizard (Steps 1-4).
	 *
	 * An administrator can designate the first owner. Only that owner can continue.
	 *
	 * @return void
	 */
	public static function render_setup_wizard(): void {
		if ( ! self::can_claim() && ! self::can_configure() ) {
			Security::deny( 'capability_denied' );
		}
		Security::send_private_nocache_headers();

		$step = isset( $_GET['step'] ) ? absint( $_GET['step'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only step selector, validated against the 1-4 allowlist below.
		if ( $step < 1 || $step > 4 ) {
			$step = 1;
		}
		$msg = isset( $_GET['msg'] ) ? sanitize_key( (string) $_GET['msg'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only flash code, matched against a fixed map before display.

		if ( self::can_claim() ) {
			$step = 1;
		}
		$owner_id   = Security::owner_id();
		$owner_user = $owner_id > 0 ? get_userdata( $owner_id ) : null;

		$steps = array(
			1 => __( 'Studio Owner', 'aperture-core' ),
			2 => __( 'Studio Identity', 'aperture-core' ),
			3 => __( 'Private Storage & Defaults', 'aperture-core' ),
			4 => __( 'System Check', 'aperture-core' ),
		);
		?>
		<div class="wrap aperture-setup-wrap">
			<h1><?php esc_html_e( 'Aperture Core · First-Run Setup', 'aperture-core' ); ?></h1>
			<ol class="aperture-steps">
				<?php foreach ( $steps as $num => $label ) : ?>
					<li class="<?php echo esc_attr( $num === $step ? 'is-current' : ( $num < $step ? 'is-done' : '' ) ); ?>">
						<span class="aperture-step-num"><?php echo (int) $num; ?></span> <?php echo esc_html( $label ); ?>
					</li>
				<?php endforeach; ?>
			</ol>

			<?php if ( 'err_owner_invalid' === $msg ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'The selected account does not exist or is not an administrator. Nothing was changed.', 'aperture-core' ); ?></p></div>
			<?php elseif ( 'err_invalid' === $msg ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'The submission was incomplete or invalid. Nothing was changed.', 'aperture-core' ); ?></p></div>
			<?php elseif ( 'err_storage' === $msg ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'The storage directory was rejected. It must exist or be creatable outside the public web root.', 'aperture-core' ); ?></p></div>
			<?php endif; ?>

			<div class="aperture-card">
				<?php
				match ( $step ) {
					1       => self::render_setup_step_owner( $owner_user ),
					2       => self::render_setup_step_identity(),
					3       => self::render_setup_step_storage(),
					default => self::render_setup_step_check(),
				};
		?>
			</div>
		</div>
		<?php
	}

	/**
	 * Wizard Step 1: designate the studio owner.
	 *
	 * @param \WP_User|false|null $owner_user Current owner, if designated.
	 * @return void
	 */
	private static function render_setup_step_owner( \WP_User|false|null $owner_user ): void {
		?>
		<h2><?php esc_html_e( 'Step 1 · Studio Owner', 'aperture-core' ); ?></h2>
		<?php if ( $owner_user instanceof \WP_User ) : ?>
			<p>
				<span class="aperture-step-done"><?php esc_html_e( 'Done.', 'aperture-core' ); ?></span>
				<?php
				printf(
					/* translators: %s: display name of the designated studio owner. */
					esc_html__( 'Studio owner: %s. Ownership is locked and cannot be reassigned from this screen.', 'aperture-core' ),
					esc_html( $owner_user->display_name )
				);
				?>
			</p>
			<p><a class="button button-primary" href="<?php echo esc_url( admin_url( 'admin.php?page=aperture-setup&step=2' ) ); ?>"><?php esc_html_e( 'Continue to Studio Identity', 'aperture-core' ); ?></a></p>
		<?php else : ?>
			<p><?php esc_html_e( 'Aperture Core supports one studio owner per WordPress site. Choose the WordPress administrator account that will run the studio.', 'aperture-core' ); ?></p>
			<div class="notice notice-info inline">
				<p><?php esc_html_e( 'Grants full access to projects, payments, client delivery, and studio settings. Assigning another administrator transfers access immediately and redirects you to the Dashboard.', 'aperture-core' ); ?></p>
			</div>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="aperture_onboarding_owner">
				<?php wp_nonce_field( 'aperture_onboarding_owner' ); ?>
				<p>
					<label for="ap_owner_user_id"><strong><?php esc_html_e( 'Studio Owner Account', 'aperture-core' ); ?></strong></label><br>
					<?php self::render_user_picker_select( 'owner_user_id', 'ap_owner_user_id', self::get_admin_users(), get_current_user_id() ); ?>
				</p>
				<?php submit_button( __( 'Designate Studio Owner', 'aperture-core' ) ); ?>
			</form>
		<?php endif; ?>
		<?php
	}

	/**
	 * Wizard Step 2: studio identity.
	 *
	 * @return void
	 */
	private static function render_setup_step_identity(): void {
		$settings = Security::settings();
		$email    = (string) $settings['support_email'];
		$at_part  = strrchr( $email, '@' );
		$domain   = strtolower( false === $at_part ? '' : substr( $at_part, 1 ) );
		$freemail = array( 'gmail.com', 'yahoo.com', 'hotmail.com', 'outlook.com', 'icloud.com', 'aol.com', 'proton.me', 'protonmail.com' );
		?>
		<h2><?php esc_html_e( 'Step 2 · Studio Identity', 'aperture-core' ); ?></h2>
		<p><?php esc_html_e( 'These details appear on client invitations and portal pages. They can be changed later in Settings & Health.', 'aperture-core' ); ?></p>
		<?php if ( in_array( $domain, $freemail, true ) ) : ?>
			<div class="notice notice-warning inline">
				<p><?php esc_html_e( 'The support email uses a generic freemail domain. Invitations and one-time codes are more likely to be filtered as spam than mail from your own studio domain.', 'aperture-core' ); ?></p>
			</div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="aperture_onboarding_identity">
			<?php wp_nonce_field( 'aperture_onboarding_identity' ); ?>
			<fieldset>
				<legend class="screen-reader-text"><?php esc_html_e( 'Studio Identity', 'aperture-core' ); ?></legend>
				<table class="form-table">
					<tr>
						<th><label for="ap_ob_studio_name"><?php esc_html_e( 'Studio Name', 'aperture-core' ); ?></label></th>
						<td><input type="text" id="ap_ob_studio_name" name="studio_name" class="regular-text" value="<?php echo esc_attr( (string) $settings['studio_name'] ); ?>" required></td>
					</tr>
					<tr>
						<th><label for="ap_ob_support_email"><?php esc_html_e( 'Support Email', 'aperture-core' ); ?></label></th>
						<td>
							<input type="email" id="ap_ob_support_email" name="support_email" class="regular-text" value="<?php echo esc_attr( $email ); ?>" required>
							<p class="description"><?php esc_html_e( 'Clients see this address on invitations and help text.', 'aperture-core' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="ap_ob_watermark"><?php esc_html_e( 'Watermark Text', 'aperture-core' ); ?></label></th>
						<td>
							<input type="text" id="ap_ob_watermark" name="watermark_text" class="regular-text" value="<?php echo esc_attr( (string) $settings['watermark_text'] ); ?>">
							<p class="description"><?php esc_html_e( 'Drawn across proof images so previews cannot be used as finals.', 'aperture-core' ); ?></p>
						</td>
					</tr>
				</table>
			</fieldset>
			<?php submit_button( __( 'Save & Continue', 'aperture-core' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Wizard Step 3: private storage and access defaults.
	 *
	 * @return void
	 */
	private static function render_setup_step_storage(): void {
		$settings = Security::settings();
		?>
		<h2><?php esc_html_e( 'Step 3 · Private Storage & Defaults', 'aperture-core' ); ?></h2>
		<p><?php esc_html_e( 'Originals, proofs and release ZIPs live in a private directory outside the web root.', 'aperture-core' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="aperture_onboarding_storage">
			<?php wp_nonce_field( 'aperture_onboarding_storage' ); ?>
			<table class="form-table">
				<tr>
					<th><label for="ap_ob_storage"><?php esc_html_e( 'Private Storage Directory', 'aperture-core' ); ?></label></th>
					<td>
						<input type="text" id="ap_ob_storage" name="storage_root" class="large-text" value="<?php echo esc_attr( (string) $settings['storage_root'] ); ?>" required>
						<p class="description"><?php esc_html_e( 'Must resolve outside the WordPress and document roots. A public location is rejected.', 'aperture-core' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label for="ap_ob_max_upload"><?php esc_html_e( 'Max Upload (MiB per file)', 'aperture-core' ); ?></label></th>
					<td><input type="number" id="ap_ob_max_upload" name="max_upload_mb" min="1" max="64" value="<?php echo (int) $settings['max_upload_mb']; ?>" style="width:80px;"></td>
				</tr>
				<tr>
					<th><label for="ap_upload_mp"><?php esc_html_e( 'Max Image Size (megapixels)', 'aperture-core' ); ?></label></th>
					<td><input type="number" id="ap_upload_mp" name="max_upload_mp" min="1" max="64" value="<?php echo (int) ( Media::upload_limits()['pixels'] / 1000000 ); ?>">
						<p class="description"><?php esc_html_e( 'WordPress upload and available memory limits still apply.', 'aperture-core' ); ?></p>
					</td>
				</tr>
				<tr>
					<th><label for="ap_ob_invite_days"><?php esc_html_e( 'Invitation Lifetime (days)', 'aperture-core' ); ?></label></th>
					<td><input type="number" id="ap_ob_invite_days" name="invite_days" min="1" max="60" value="<?php echo (int) $settings['invite_days']; ?>" style="width:80px;"></td>
				</tr>
				<tr>
					<th><label for="ap_ob_release_days"><?php esc_html_e( 'Release Lifetime (days)', 'aperture-core' ); ?></label></th>
					<td><input type="number" id="ap_ob_release_days" name="release_days" min="1" max="90" value="<?php echo (int) $settings['release_days']; ?>" style="width:80px;"></td>
				</tr>
				<tr>
					<th><label for="ap_ob_max_dl"><?php esc_html_e( 'Max Downloads per Release', 'aperture-core' ); ?></label></th>
					<td><input type="number" id="ap_ob_max_dl" name="max_downloads" min="1" max="50" value="<?php echo (int) $settings['max_downloads']; ?>" style="width:80px;"></td>
				</tr>
				<tr>
					<th><label for="ap_ob_retention"><?php esc_html_e( 'Retention (days)', 'aperture-core' ); ?></label></th>
					<td><input type="number" id="ap_ob_retention" name="retention_days" min="7" max="730" value="<?php echo (int) $settings['retention_days']; ?>" style="width:80px;"></td>
				</tr>
			</table>
			<?php submit_button( __( 'Save & Continue', 'aperture-core' ) ); ?>
		</form>
		<?php
	}

	/**
	 * Wizard Step 4: system check and launch.
	 *
	 * @return void
	 */
	private static function render_setup_step_check(): void {
		$checks = self::health_checks();
		?>
		<h2><?php esc_html_e( 'Step 4 · System Check', 'aperture-core' ); ?></h2>
		<table class="widefat striped">
			<thead><tr><th><?php esc_html_e( 'Check', 'aperture-core' ); ?></th><th><?php esc_html_e( 'Status', 'aperture-core' ); ?></th><th><?php esc_html_e( 'Detail', 'aperture-core' ); ?></th></tr></thead>
			<tbody>
				<?php foreach ( $checks as [$label, $ok, $detail] ) : ?>
					<tr>
						<td><?php echo esc_html( $label ); ?></td>
						<td><strong><?php echo $ok ? esc_html__( 'PASS', 'aperture-core' ) : esc_html__( 'ATTENTION', 'aperture-core' ); ?></strong></td>
						<td><?php echo esc_html( $detail ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:16px;">
			<input type="hidden" name="action" value="aperture_onboarding_finish">
			<?php wp_nonce_field( 'aperture_onboarding_finish' ); ?>
			<p>
				<?php submit_button( __( 'Finish Setup', 'aperture-core' ), 'primary', 'submit', false ); ?>
				<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=aperture-project-new' ) ); ?>"><?php esc_html_e( 'Create First Project', 'aperture-core' ); ?></a>
				<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=aperture-projects' ) ); ?>"><?php esc_html_e( 'Go to Projects', 'aperture-core' ); ?></a>
			</p>
		</form>
		<?php
	}

	/**
	 * Handle onboarding Step 1: designate the studio owner.
	 *
	 * @return never Result.
	 */
	public static function handle_onboarding_owner(): never {
		self::require_action( 'onboarding_owner' );
		Security::require_admin_nonce( wp_verify_nonce( Security::posted_identifier( '_wpnonce' ), 'aperture_onboarding_owner' ) );

		$target_id = isset( $_POST['owner_user_id'] ) ? absint( $_POST['owner_user_id'] ) : 0;
		$target    = $target_id > 0 ? get_userdata( $target_id ) : false;
		if ( ! $target instanceof \WP_User || ! user_can( $target, 'manage_options' ) ) {
			Security::audit( 'user:' . get_current_user_id(), 'studio.owner_designated', 'studio:1', 'deny', 'invalid_owner_target' );
			wp_safe_redirect( admin_url( 'admin.php?page=aperture-setup&step=1&msg=err_owner_invalid' ) );
			exit;
		}

		if ( ! Security::provision_roles_and_owner( $target_id, 'onboarding' ) ) {
			Security::deny( 'owner_claim_conflict' );
		}

		if ( get_current_user_id() === $target_id ) {
			wp_safe_redirect( admin_url( 'admin.php?page=aperture-setup&step=2' ) );
			exit;
		}

		// Handoff branch: the designator is about to lose Aperture menu
		// access, so send them to a safe core destination with a one-time
		// notice instead of Step 2 (which would 403 for them).
		set_transient( 'aperture_handoff_notice_' . get_current_user_id(), (string) $target->display_name, HOUR_IN_SECONDS );
		wp_safe_redirect( admin_url( 'index.php' ) );
		exit;
	}

	/**
	 * Handle onboarding Step 2: studio identity.
	 *
	 * Contact-revision seam (owner ruling): the wizard performs the initial
	 * contact set, so it reads the stored revision (absent = 0) and saves
	 * with revision + 1 without requiring a posted revision match. Later
	 * edits through Settings & Health keep the revision-match rule.
	 *
	 * @return never Result.
	 */
	public static function handle_onboarding_identity(): never {
		self::require_action( 'onboarding_identity' );
		Security::require_admin_nonce( wp_verify_nonce( Security::posted_identifier( '_wpnonce' ), 'aperture_onboarding_identity' ) );

		$uid           = get_current_user_id();
		$studio_name   = isset( $_POST['studio_name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['studio_name'] ) ) : '';
		$support_email = isset( $_POST['support_email'] ) ? sanitize_email( wp_unslash( (string) $_POST['support_email'] ) ) : '';
		if ( '' === $studio_name || ! is_email( $support_email ) ) {
			Security::audit( 'user:' . $uid, 'settings.save', 'studio:1', 'deny', 'onboarding_invalid_contact' );
			wp_safe_redirect( admin_url( 'admin.php?page=aperture-setup&step=2&msg=err_invalid' ) );
			exit;
		}

		$raw_settings = get_option( 'aperture_core_settings', array() );
		$current_rev  = is_array( $raw_settings ) && isset( $raw_settings['contact_revision'] ) ? (int) $raw_settings['contact_revision'] : 0;

		$next                     = Security::settings();
		$next['studio_name']      = substr( $studio_name, 0, 190 );
		$next['support_email']    = $support_email;
		$next['watermark_text']   = substr(
			isset( $_POST['watermark_text'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['watermark_text'] ) ) : (string) $next['watermark_text'],
			0,
			120
		);
		$next['contact_revision'] = $current_rev + 1;

		update_option( 'aperture_core_settings', $next, false );
		Security::audit( 'user:' . $uid, 'settings.save', 'studio:1', 'commit', 'onboarding_identity' );

		wp_safe_redirect( admin_url( 'admin.php?page=aperture-setup&step=3' ) );
		exit;
	}

	/**
	 * Handle onboarding Step 3: private storage and defaults.
	 *
	 * Runs the same supplied storage validator the settings save uses, with
	 * creation enabled, so the private directory and its deny files exist
	 * before the first upload.
	 *
	 * @return never Result.
	 */
	public static function handle_onboarding_storage(): never {
		self::require_action( 'onboarding_storage' );
		Security::require_admin_nonce( wp_verify_nonce( Security::posted_identifier( '_wpnonce' ), 'aperture_onboarding_storage' ) );

		$uid         = get_current_user_id();
		$storage_raw = isset( $_POST['storage_root'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['storage_root'] ) ) : '';
		$storage     = Security::validate_storage_root( $storage_raw, true );
		if ( is_wp_error( $storage ) ) {
			Security::audit( 'user:' . $uid, 'settings.save', 'studio:1', 'deny', 'onboarding_storage_' . $storage->get_error_code() );
			wp_safe_redirect( admin_url( 'admin.php?page=aperture-setup&step=3&msg=err_storage' ) );
			exit;
		}

		$current                = Security::settings();
		$next                   = $current;
		$next['storage_root']   = $storage;
		$next['max_upload_mb']  = self::bounded_int( isset( $_POST['max_upload_mb'] ) && is_scalar( $_POST['max_upload_mb'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['max_upload_mb'] ) ) : null, 1, 64, (int) $current['max_upload_mb'] );
		$next['max_upload_mp']  = self::bounded_int( Security::posted_identifier( 'max_upload_mp' ), 1, 64, (int) ( Media::upload_limits()['pixels'] / 1000000 ) );
		$next['invite_days']    = self::bounded_int( isset( $_POST['invite_days'] ) && is_scalar( $_POST['invite_days'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['invite_days'] ) ) : null, 1, 60, (int) $current['invite_days'] );
		$next['release_days']   = self::bounded_int( isset( $_POST['release_days'] ) && is_scalar( $_POST['release_days'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['release_days'] ) ) : null, 1, 90, (int) $current['release_days'] );
		$next['max_downloads']  = self::bounded_int( isset( $_POST['max_downloads'] ) && is_scalar( $_POST['max_downloads'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['max_downloads'] ) ) : null, 1, 50, (int) $current['max_downloads'] );
		$next['retention_days'] = self::bounded_int( isset( $_POST['retention_days'] ) && is_scalar( $_POST['retention_days'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['retention_days'] ) ) : null, 7, 730, (int) $current['retention_days'] );

		update_option( 'aperture_core_settings', $next, false );
		Security::audit( 'user:' . $uid, 'settings.save', 'studio:1', 'commit', 'onboarding_storage' );

		wp_safe_redirect( admin_url( 'admin.php?page=aperture-setup&step=4' ) );
		exit;
	}

	/**
	 * Handle onboarding Step 4 finish: mark setup complete.
	 *
	 * @return never Result.
	 */
	public static function handle_onboarding_finish(): never {
		self::require_action( 'onboarding_finish' );
		Security::require_admin_nonce( wp_verify_nonce( Security::posted_identifier( '_wpnonce' ), 'aperture_onboarding_finish' ) );

		update_option( 'aperture_onboarding_complete', 1, false );
		Security::audit( 'user:' . get_current_user_id(), 'studio.onboarding_complete', 'studio:1', 'commit', 'setup_finished' );

		wp_safe_redirect( admin_url( 'admin.php?page=aperture-projects&msg=setup_complete' ) );
		exit;
	}

	/**
	 * Users eligible for the owner picker: administrators holding
	 * manage_options. Role membership alone never establishes the grant
	 * (SECURITY.md), so each candidate is capability-checked.
	 *
	 * @return \WP_User[]
	 */
	private static function get_admin_users(): array {
		$users = get_users(
			array(
				'role'    => 'administrator',
				'orderby' => 'display_name',
				'order'   => 'ASC',
			)
		);
		return array_values(
			array_filter(
				$users,
				static fn( \WP_User $user ): bool => user_can( $user, 'manage_options' )
			)
		);
	}

	/**
	 * Render a user-picker <select> (progressively enhanced by admin.js into
	 * a searchable avatar combobox; fully functional without JavaScript).
	 *
	 * @param string     $name       Field name.
	 * @param string     $id         Element id.
	 * @param \WP_User[] $users      Candidate users.
	 * @param int        $selected_id Currently selected user id (0 = none).
	 * @param string     $none_label Label for the value-0 option, or '' to omit it.
	 * @return void
	 */
	private static function render_user_picker_select( string $name, string $id, array $users, int $selected_id, string $none_label = '' ): void {
		?>
		<select class="aperture-user-picker" name="<?php echo esc_attr( $name ); ?>" id="<?php echo esc_attr( $id ); ?>">
			<?php if ( '' !== $none_label ) : ?>
				<option value="0" data-name="<?php echo esc_attr( $none_label ); ?>" <?php selected( $selected_id, 0 ); ?>><?php echo esc_html( $none_label ); ?></option>
			<?php endif; ?>
			<?php foreach ( $users as $user ) : ?>
				<option value="<?php echo (int) $user->ID; ?>"
					data-avatar="<?php echo esc_url( (string) get_avatar_url( $user->ID ) ); ?>"
					data-name="<?php echo esc_attr( (string) $user->display_name ); ?>"
					data-meta="<?php echo esc_attr( $user->user_login . ' · ' . $user->user_email ); ?>"
					<?php selected( $selected_id, (int) $user->ID ); ?>>
					<?php echo esc_html( $user->display_name . ' (' . $user->user_login . ' · ' . $user->user_email . ')' ); ?>
				</option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	/**
	 * Handle claim owner.
	 *
	 * @return never Result.
	 */
	public static function handle_claim_owner(): never {
		self::require_action( 'claim_owner' );
		Security::require_admin_nonce( wp_verify_nonce( Security::posted_identifier( '_wpnonce' ), 'aperture_claim_owner' ) );

		$uid = get_current_user_id();
		if ( ! Security::provision_roles_and_owner( $uid, 'initial_setup' ) ) {
			Security::deny( 'owner_claim_conflict' );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=aperture-settings&msg=owner_set' ) );
		exit;
	}

	/**
	 * Render projects router.
	 *
	 * @return void
	 */
	public static function render_projects_router(): void {
		Security::send_private_nocache_headers();
		if ( ! current_user_can( Security::CAP_PROJECTS ) ) {
			Security::deny( 'capability_denied' );
		}

		$project_id = isset( $_GET['project_id'] ) ? absint( $_GET['project_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing parameter; access is capability-checked in the router and again in the detail guard.
		if ( $project_id > 0 ) {
			self::render_project_detail( $project_id );
			return;
		}
		self::render_projects_list();
	}

	/**
	 * Render projects list.
	 *
	 * @return void
	 */
	private static function render_projects_list(): void {
		global $wpdb;

		$uid      = get_current_user_id();
		$is_owner = Security::is_owner( $uid );
		$p_table  = Schema::table( 'projects' );
		$c_table  = Schema::table( 'clients' );

		$status_filter = isset( $_GET['status'] ) ? sanitize_key( (string) $_GET['status'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filter, validated against the status allowlist below.
		$allowed_st    = array( 'draft', 'proofing', 'approved', 'released', 'archived' );

		// Enforce scope before counts and queries (SECURITY.md): counts are
		// computed inside the same owner/staff scope as the list itself.
		$scope_where  = array();
		$scope_params = array();
		if ( ! $is_owner ) {
			$scope_where[]  = 'p.assigned_staff_id = %d';
			$scope_params[] = $uid;
		}
		$scope_sql = array() !== $scope_where ? ( 'WHERE ' . implode( ' AND ', $scope_where ) ) : '';

		$count_rows = $wpdb->get_results( $wpdb->prepare( 'SELECT p.status, COUNT(*) AS n FROM %i p ' . $scope_sql . ' GROUP BY p.status', $p_table, ...$scope_params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $scope_sql is built only from the allowlisted %d fragment above; values are bound via prepare.
		$counts     = array_fill_keys( $allowed_st, 0 );
		$total      = 0;
		foreach ( (array) $count_rows as $row ) {
			if ( isset( $counts[ (string) $row->status ] ) ) {
				$counts[ (string) $row->status ] = (int) $row->n;
			}
			$total += (int) $row->n;
		}

		$where  = $scope_where;
		$params = $scope_params;
		if ( in_array( $status_filter, $allowed_st, true ) ) {
			$where[]  = 'p.status = %s';
			$params[] = $status_filter;
		}

		$where_sql = array() !== $where ? ( 'WHERE ' . implode( ' AND ', $where ) ) : '';
		// Default order is newest first; the Created column makes it visible.
		$sql      = 'SELECT p.*, c.client_name FROM %i p INNER JOIN %i c ON c.id = p.client_id ' . $where_sql . ' ORDER BY p.created_at DESC, p.id DESC LIMIT 100';
		$projects = $wpdb->get_results( $wpdb->prepare( $sql, $p_table, $c_table, ...$params ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $where_sql is built only from allowlisted %d/%s fragments above; values are bound via prepare.

		$storage_check = Security::get_storage_root();
		$list_base     = admin_url( 'admin.php?page=aperture-projects' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Projects', 'aperture-core' ); ?>
				<?php if ( $is_owner ) : ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=aperture-project-new' ) ); ?>" class="page-title-action"><?php esc_html_e( 'Add New Project', 'aperture-core' ); ?></a>
				<?php endif; ?>
			</h1>
			<?php self::render_flash_notice(); ?>

			<?php if ( $is_owner && ! self::onboarding_complete() ) : ?>
				<div class="notice notice-info">
					<p><strong><?php esc_html_e( 'Setup is not finished yet.', 'aperture-core' ); ?></strong>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=aperture-setup' ) ); ?>"><?php esc_html_e( 'Continue the Setup Wizard', 'aperture-core' ); ?></a> <?php esc_html_e( 'to complete studio identity, storage and defaults.', 'aperture-core' ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $is_owner && is_wp_error( $storage_check ) ) : ?>
				<div class="notice notice-warning">
					<p><strong><?php esc_html_e( 'Storage setup needed:', 'aperture-core' ); ?></strong> <?php echo esc_html( $storage_check->get_error_message() ); ?>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=aperture-settings' ) ); ?>"><?php esc_html_e( 'Configure Settings & Health', 'aperture-core' ); ?></a>.</p>
				</div>
			<?php endif; ?>

			<ul class="subsubsub">
				<li class="all"><a href="<?php echo esc_url( $list_base ); ?>"<?php echo '' === $status_filter ? ' class="current" aria-current="page"' : ''; ?><?php esc_html_e( 'All', 'aperture-core' ); ?> <span class="count">(<?php echo (int) $total; ?>)</span></a> |</li>
				<?php foreach ( $allowed_st as $idx => $st ) : ?>
					<li class="<?php echo esc_attr( $st ); ?>">
						<a href="<?php echo esc_url( add_query_arg( 'status', $st, $list_base ) ); ?>"<?php echo $status_filter === $st ? ' class="current" aria-current="page"' : ''; ?>><?php echo esc_html( ucfirst( $st ) ); ?> <span class="count">(<?php echo (int) $counts[ $st ]; ?>)</span></a><?php echo $idx < count( $allowed_st ) - 1 ? ' |' : ''; ?>
					</li>
				<?php endforeach; ?>
			</ul>

			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'ID', 'aperture-core' ); ?></th>
						<th><?php esc_html_e( 'Project', 'aperture-core' ); ?></th>
						<th><?php esc_html_e( 'Client', 'aperture-core' ); ?></th>
						<th><?php esc_html_e( 'Status', 'aperture-core' ); ?></th>
						<th><?php esc_html_e( 'Round', 'aperture-core' ); ?></th>
						<th><?php esc_html_e( 'Created', 'aperture-core' ); ?></th>
						<?php if ( $is_owner ) : ?>
							<th><?php esc_html_e( 'Terms', 'aperture-core' ); ?></th>
						<?php endif; ?>
						<th><?php esc_html_e( 'Next Action', 'aperture-core' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $projects ) ) : ?>
						<tr><td colspan="<?php echo $is_owner ? 8 : 7; ?>"><?php esc_html_e( 'No accessible projects found.', 'aperture-core' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $projects as $proj ) : ?>
							<?php
							$next = match ( (string) $proj->status ) {
								'draft'    => __( 'Upload proofs & invite client', 'aperture-core' ),
								'proofing' => __( 'Awaiting client selection & approval', 'aperture-core' ),
								'approved' => __( 'Match finals & verify payment to release', 'aperture-core' ),
								'released' => __( 'Active delivery grant', 'aperture-core' ),
								'archived' => __( 'Archived', 'aperture-core' ),
								default    => __( 'Review', 'aperture-core' ),
							};
	?>
							<tr>
								<td>#<?php echo (int) $proj->id; ?></td>
								<td>
									<a href="<?php echo esc_url( admin_url( 'admin.php?page=aperture-projects&project_id=' . (int) $proj->id ) ); ?>">
										<strong><?php echo esc_html( (string) $proj->title ); ?></strong>
									</a>
								</td>
								<td><?php echo esc_html( (string) $proj->client_name ); ?></td>
								<td><code><?php echo esc_html( (string) $proj->status ); ?></code></td>
								<td><?php /* translators: %d: proofing round number. */ printf( esc_html__( 'Rev %d', 'aperture-core' ), (int) $proj->proofing_revision ); ?></td>
								<td><?php echo esc_html( date_i18n( 'Y-m-d', (int) strtotime( (string) $proj->created_at ) ) ); ?></td>
								<?php if ( $is_owner ) : ?>
									<td>
										<?php if ( 0 === (int) $proj->payment_required ) : ?>
											<?php esc_html_e( 'No payment required', 'aperture-core' ); ?>
										<?php else : ?>
											<?php echo esc_html( self::format_money( (int) $proj->base_price_cents, (string) $proj->currency ) ); ?>
											(<?php echo (int) $proj->included_count; ?> <?php esc_html_e( 'incl.', 'aperture-core' ); ?>)
										<?php endif; ?>
									</td>
								<?php endif; ?>
								<td><?php echo esc_html( $next ); ?></td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Render the dedicated Add New Project screen.
	 *
	 * The create form moved here from the projects landing so the landing
	 * stays a scannable list. The form posts to the unchanged
	 * aperture_create_project handler with the same field names.
	 *
	 * @return void
	 */
	public static function render_project_new(): void {
		if ( ! Security::is_owner() || ! current_user_can( Security::CAP_PROJECTS ) ) {
			Security::deny( 'capability_denied' );
		}
		Security::send_private_nocache_headers();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Add New Project', 'aperture-core' ); ?></h1>
			<?php self::render_flash_notice(); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="max-width:720px;">
				<input type="hidden" name="action" value="aperture_create_project">
				<?php wp_nonce_field( 'aperture_create_project' ); ?>
				<table class="form-table">
					<tr>
						<th><label for="ap_title"><?php esc_html_e( 'Project Title', 'aperture-core' ); ?></label></th>
						<td><input type="text" id="ap_title" name="title" class="regular-text" required></td>
					</tr>
					<tr>
						<th><label for="ap_cname"><?php esc_html_e( 'Client Name', 'aperture-core' ); ?></label></th>
						<td><input type="text" id="ap_cname" name="client_name" class="regular-text" required></td>
					</tr>
					<tr>
						<th><label for="ap_cemail"><?php esc_html_e( 'Client Email', 'aperture-core' ); ?></label></th>
						<td><input type="email" id="ap_cemail" name="client_email" class="regular-text" required></td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Payment Terms', 'aperture-core' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Payment Terms', 'aperture-core' ); ?></legend>
								<label><input type="radio" name="payment_required" value="1" checked> <?php esc_html_e( 'Payment required before release', 'aperture-core' ); ?></label><br>
								<label><input type="radio" name="payment_required" value="0"> <?php esc_html_e( 'No payment required', 'aperture-core' ); ?></label>
							</fieldset>
						</td>
					</tr>
					<tr id="aperture-price-row">
						<th><label for="ap_price"><?php esc_html_e( 'Base Price & Currency', 'aperture-core' ); ?></label></th>
						<td>
							<input type="number" step="0.01" min="0" id="ap_price" name="base_price" value="0.00" style="width:120px;">
							<input type="text" name="currency" value="USD" maxlength="3" style="width:65px;text-transform:uppercase;">
						</td>
					</tr>
					<tr>
						<th><label for="ap_incl"><?php esc_html_e( 'Selection Allowance', 'aperture-core' ); ?></label></th>
						<td>
							<input type="number" min="0" id="ap_incl" name="included_count" value="10" style="width:90px;"> <?php esc_html_e( 'included images', 'aperture-core' ); ?> ·
							<?php esc_html_e( 'Extra image charge:', 'aperture-core' ); ?> <input type="number" step="0.01" min="0" name="extra_price" value="0.00" style="width:100px;">
						</td>
					</tr>
					<tr>
						<th><label for="ap_otp"><?php esc_html_e( 'Client Security', 'aperture-core' ); ?></label></th>
						<td>
							<label><input type="checkbox" id="ap_otp" name="require_otp" value="1"> <?php esc_html_e( 'Require emailed 10-minute one-time code on new client devices', 'aperture-core' ); ?></label>
						</td>
					</tr>
					<tr>
						<th><label for="ap_staff"><?php esc_html_e( 'Assign Staff (Optional)', 'aperture-core' ); ?></label></th>
						<td>
							<?php self::render_user_picker_select( 'assigned_staff_id', 'ap_staff', self::get_staff_users(), 0, __( '— Owner only —', 'aperture-core' ) ); ?>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Create Project', 'aperture-core' ) ); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Render project detail.
	 *
	 * @param int $project_id Project id.
	 * @return void
	 */
	private static function render_project_detail( int $project_id ): void {
		$project = self::require_project( $project_id );

		global $wpdb;
		$is_owner    = Security::is_owner();
		$can_deliver = Security::can_deliver_project( $project );
		$rev         = (int) $project->proofing_revision;
		$limits      = Media::upload_limits();

		$client = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d',
				Schema::table( 'clients' ),
				(int) $project->client_id
			)
		);

		$proofs = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE project_id = %d AND asset_kind = %s AND proofing_revision = %d ORDER BY id ASC',
				Schema::table( 'assets' ),
				$project_id,
				'proof',
				$rev
			)
		);

		$finals_raw       = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE project_id = %d AND asset_kind = %s AND proofing_revision = %d ORDER BY id DESC',
				Schema::table( 'assets' ),
				$project_id,
				'final',
				$rev
			)
		);
		$finals_by_parent = array();
		foreach ( $finals_raw as $f ) {
			if ( ! isset( $finals_by_parent[ (int) $f->parent_asset_id ] ) ) {
				$finals_by_parent[ (int) $f->parent_asset_id ] = $f;
			}
		}

		$selections_raw = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE project_id = %d AND proofing_revision = %d',
				Schema::table( 'selections' ),
				$project_id,
				$rev
			)
		);
		$sel_map        = array();
		foreach ( $selections_raw as $s ) {
			$sel_map[ (int) $s->asset_id ] = $s;
		}

		$approval = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE project_id = %d AND proofing_revision = %d',
				Schema::table( 'approvals' ),
				$project_id,
				$rev
			)
		);

		$prior_approvals = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE project_id = %d AND proofing_revision < %d ORDER BY proofing_revision DESC',
				Schema::table( 'approvals' ),
				$project_id,
				$rev
			)
		);

		$financial = self::compute_financial_state( $project, $approval );
		if ( null === $financial ) {
			Security::deny( 'financial_state_invalid' );
		}

		$latest_release = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE project_id = %d AND proofing_revision = %d ORDER BY id DESC LIMIT 1',
				Schema::table( 'releases' ),
				$project_id,
				$rev
			)
		);

		$approved_ids   = is_object( $approval ) ? self::approved_proof_ids( $approval ) : array();
		$missing_finals = 0;
		foreach ( $approved_ids as $aid ) {
			if ( ! isset( $finals_by_parent[ (int) $aid ] ) ) {
				++$missing_finals;
			}
		}

		$release_blockers = array();
		if ( 'archived' === (string) $project->status ) {
			$release_blockers[] = __( 'Project is archived.', 'aperture-core' );
		}
		if ( ! $approval ) {
			$release_blockers[] = sprintf( /* translators: %d: proofing round number. */ __( 'Client approval for Round %d has not been confirmed.', 'aperture-core' ), $rev );
		}
		if ( $missing_finals > 0 ) {
			$release_blockers[] = sprintf( /* translators: %d: number of approved selections missing a final. */ __( '%d approved selection(s) still need a matched final image.', 'aperture-core' ), $missing_finals );
		}
		if ( ! $financial['satisfied'] ) {
			$release_blockers[] = __( 'Payment balance remains unsettled.', 'aperture-core' );
		}
		if ( 1 === (int) $project->partial_refund_hold ) {
			$release_blockers[] = __( 'Partial refund hold requires owner review before release or extension.', 'aperture-core' );
		}

		$payments = Security::can_manage_payments() ? $financial['entries'] : array();

		$latest_id = $latest_release instanceof \stdClass ? filter_var( $latest_release->id ?? null, FILTER_VALIDATE_INT ) : false;
		if ( null !== $latest_release && ( ! is_int( $latest_id ) || 1 > $latest_id ) ) {
			Security::deny( 'project_scope_denied' );
		}

		$release_status = Security::release_status( is_object( $latest_release ) ? $latest_release : null );
		$release_label  = match ( $release_status ) {
			'active' => __( 'Active', 'aperture-core' ),
			'exhausted' => __( 'Exhausted', 'aperture-core' ),
			'expired' => __( 'Expired', 'aperture-core' ),
			'revoked' => __( 'Revoked', 'aperture-core' ),
			default => __( 'Not released', 'aperture-core' ),
		};
		$can_revoke       = in_array( $release_status, array( 'active', 'exhausted' ), true );
		$manual_state     = null === $latest_release && null !== $financial['approval_id'] ? self::manual_receipt( $financial['approval_id'] ) : false;
		$manual_requested = true === $manual_state;
		if ( $manual_requested ) {
			$release_label = __( 'Manual fulfillment requested', 'aperture-core' );
		}

		// Stage tabs are server-rendered and switched by a query argument
		// validated against this strict allowlist; the validated value is the
		// only tab value ever appended to redirect targets.
		$allowed_tabs = array( 'proofs', 'selections', 'finals', 'payments', 'release' );
		$tab          = isset( $_GET['tab'] ) ? sanitize_key( (string) $_GET['tab'] ) : 'proofs'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selector, validated against the allowlist below.
		if ( ! in_array( $tab, $allowed_tabs, true ) ) {
			$tab = 'proofs';
		}
		if ( ! Security::can_manage_payments() && 'payments' === $tab ) {
			// The payments stage is owner-only; staff never see amounts (AC-2).
			$tab = 'proofs';
		}

		$selected_count = 0;
		foreach ( $sel_map as $sel_row ) {
			if ( 1 === (int) $sel_row->is_selected ) {
				++$selected_count;
			}
		}
		$matched_count = count( $approved_ids ) - $missing_finals;

		$tab_badges  = array(
			'proofs'     => (string) count( $proofs ),
			'selections' => $approval ? __( 'Approved', 'aperture-core' ) : (string) $selected_count,
			'finals'     => $approval ? $matched_count . '/' . count( $approved_ids ) : '0/0',
			'payments'   => ! $financial['payment_required'] ? __( 'No payment required', 'aperture-core' ) : ( $financial['satisfied'] ? __( 'Paid', 'aperture-core' ) : __( 'Balance due', 'aperture-core' ) ),
			'release'    => $release_label,
		);
		$tab_labels  = array(
			'proofs'     => __( 'Proofs & Invite', 'aperture-core' ),
			'selections' => __( 'Selections', 'aperture-core' ),
			'finals'     => __( 'Match Finals', 'aperture-core' ),
			'payments'   => __( 'Payments', 'aperture-core' ),
			'release'    => __( 'Release & Delivery', 'aperture-core' ),
		);
		$detail_base = admin_url( 'admin.php?page=aperture-projects&project_id=' . $project_id );
		?>
		<div class="wrap">
			<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=aperture-projects' ) ); ?>">&larr; <?php esc_html_e( 'Back to Projects', 'aperture-core' ); ?></a></p>
			<h1><?php echo esc_html( (string) $project->title ); ?> <span style="font-size:14px;font-weight:normal;">(<?php /* translators: %d: proofing round number. */ printf( esc_html__( 'Round %d', 'aperture-core' ), (int) $rev ); ?>)</span></h1>

			<?php self::render_flash_notice(); ?>

			<div class="aperture-summary-strip">
				<span><strong><?php esc_html_e( 'Status:', 'aperture-core' ); ?></strong> <span class="aperture-badge aperture-badge-<?php echo esc_attr( (string) $project->status ); ?>"><?php echo esc_html( ucfirst( (string) $project->status ) ); ?></span></span>
				<span aria-hidden="true">·</span>
				<span><strong><?php esc_html_e( 'Client:', 'aperture-core' ); ?></strong> <?php echo esc_html( (string) ( $client->client_name ?? __( 'Unknown', 'aperture-core' ) ) ); ?>
				<?php if ( $is_owner && $client ) : ?>
					(<?php echo esc_html( (string) $client->client_email ); ?>)
				<?php endif; ?></span>
				<span aria-hidden="true">·</span>
				<span><strong><?php esc_html_e( 'Allowance:', 'aperture-core' ); ?></strong>
					<?php
					printf(
						/* translators: %d: number of included images. */
						esc_html__( '%d images', 'aperture-core' ),
						(int) $project->included_count
					);
					?>
				</span>
				<span aria-hidden="true">·</span>
				<span><strong><?php esc_html_e( 'OTP:', 'aperture-core' ); ?></strong> <?php echo 1 === (int) $project->require_otp ? esc_html__( 'On', 'aperture-core' ) : esc_html__( 'Off', 'aperture-core' ); ?></span>
				<?php if ( $is_owner ) : ?>
					<span aria-hidden="true">·</span>
					<span><strong><?php esc_html_e( 'Balance:', 'aperture-core' ); ?></strong> <?php echo esc_html( self::format_money( $financial['balance_cents'], $financial['currency'] ) ); ?></span>
				<?php elseif ( $financial['payment_required'] ) : ?>
					<span aria-hidden="true">·</span>
					<span><strong><?php esc_html_e( 'Payment:', 'aperture-core' ); ?></strong> <?php esc_html_e( 'required before release', 'aperture-core' ); ?></span>
				<?php endif; ?>
				<span aria-hidden="true">·</span>
				<span><strong><?php esc_html_e( 'Release:', 'aperture-core' ); ?></strong>
					<?php echo esc_html( $release_label ); ?>
					<?php if ( $latest_release ) : ?>
						<?php /* translators: 1: downloads used, 2: download limit. */ printf( esc_html__( '(%1$d/%2$d downloads)', 'aperture-core' ), (int) $latest_release->download_count, (int) $latest_release->max_downloads ); ?>
					<?php endif; ?>
				</span>

				<?php if ( $is_owner && 'archived' !== (string) $project->status ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="aperture-summary-assign">
						<input type="hidden" name="action" value="aperture_update_assignment">
						<input type="hidden" name="project_id" value="<?php echo (int) $project_id; ?>">
						<?php wp_nonce_field( 'aperture_update_assignment_' . $project_id ); ?>
						<label for="ap_assigned_staff"><strong><?php esc_html_e( 'Assigned Staff:', 'aperture-core' ); ?></strong></label>
						<?php self::render_user_picker_select( 'assigned_staff_id', 'ap_assigned_staff', self::get_staff_users(), (int) $project->assigned_staff_id, __( '— Owner only —', 'aperture-core' ) ); ?>
						<button type="submit" class="button"><?php esc_html_e( 'Update Assignment', 'aperture-core' ); ?></button>
					</form>
				<?php endif; ?>
			</div>

			<h2 class="nav-tab-wrapper">
				<?php foreach ( $allowed_tabs as $tab_key ) : ?>
					<?php if ( ! Security::can_manage_payments() && 'payments' === $tab_key ) : ?>
						<?php continue; ?>
					<?php endif; ?>
					<a href="<?php echo esc_url( add_query_arg( 'tab', $tab_key, $detail_base ) ); ?>" class="nav-tab<?php echo $tab === $tab_key ? ' nav-tab-active' : ''; ?>">
						<?php echo esc_html( $tab_labels[ $tab_key ] ); ?> <span class="aperture-tab-badge">(<?php echo esc_html( $tab_badges[ $tab_key ] ); ?>)</span>
					</a>
				<?php endforeach; ?>
			</h2>

			<?php if ( in_array( $tab, array( 'proofs', 'finals', 'release' ), true ) ) : ?>
				<dialog class="ap-viewer" aria-labelledby="ap-viewer-title" hidden>
					<div class="ap-viewer-bar">
						<span class="ap-viewer-position"></span>
						<button type="button" data-step="-1" aria-label="<?php esc_attr_e( 'Previous photograph', 'aperture-core' ); ?>">&#8592;</button>
						<button type="button" data-step="1" aria-label="<?php esc_attr_e( 'Next photograph', 'aperture-core' ); ?>">&#8594;</button>
						<button type="button" class="ap-viewer-close" autofocus><?php esc_html_e( 'Close', 'aperture-core' ); ?></button>
					</div>
					<div class="ap-viewer-stage">
						<p hidden><?php esc_html_e( 'Preview unavailable. Check your access or open the image directly.', 'aperture-core' ); ?></p>
					</div>
					<div class="ap-viewer-caption" aria-live="polite">
						<a id="ap-viewer-title"></a>
						<span class="ap-viewer-size"></span>
						<p></p>
					</div>
				</dialog>
			<?php endif; ?>

			<?php if ( 'proofs' === $tab ) : ?>
			<!-- STEP 1: PROOFS & INVITATION -->
			<div style="background:#fff;border:1px solid #ccd0d4;padding:16px;margin-bottom:20px;">
				<h2><?php /* translators: %d: proofing round number. */ printf( esc_html__( '1. Proofs & Client Invitation (Round %d)', 'aperture-core' ), (int) $rev ); ?></h2>
				<p>
					<a class="button" href="<?php echo esc_url( add_query_arg( 'project_id', $project_id, admin_url( 'admin-post.php?action=aperture_gallery_preview' ) ) ); ?>"><?php esc_html_e( 'Preview client gallery', 'aperture-core' ); ?></a>
				</p>
				<?php if ( $is_owner && 'archived' !== ( $project->status ?? null ) ) : ?>
					<?php self::invitation_status( $project_id ); ?>
				<?php endif; ?>
				<?php if ( 'archived' !== (string) $project->status && ! $approval ) : ?>
					<form class="ap-upload" data-max-bytes="<?php echo (int) $limits['bytes']; ?>" data-max-pixels="<?php echo (int) $limits['pixels']; ?>" method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="aperture_upload_assets">
						<input type="hidden" name="project_id" value="<?php echo (int) $project_id; ?>">
						<input type="hidden" name="asset_kind" value="proof">
						<?php wp_nonce_field( 'aperture_upload_assets_' . $project_id . '_proof_0_' . (int) $rev ); ?>
						<?php self::upload_mode( $limits['bytes'], true ); ?>
						<p>
							<label><strong><?php esc_html_e( 'Select proofs (JPEG, PNG or TIFF)', 'aperture-core' ); ?></strong>
								<input type="file" name="assets[]" multiple accept=".jpg,.jpeg,.png,.tif,.tiff" required>
							</label>
							<button type="submit" class="button button-primary"><?php esc_html_e( 'Upload Proofs', 'aperture-core' ); ?></button>
						</p>
					</form>
				<?php endif; ?>

				<p><strong><?php /* translators: %d: proofing round number. */ printf( esc_html__( 'Uploaded Proofs in Round %d:', 'aperture-core' ), (int) $rev ); ?></strong> <span class="ap-proof-count"><?php echo count( $proofs ); ?></span></p>

				<div class="ap-filters" hidden>
					<button type="button" data-filter="all" aria-pressed="true"><?php esc_html_e( 'All', 'aperture-core' ); ?></button>
					<button type="button" data-filter="selected" aria-pressed="false"><?php esc_html_e( 'Selected', 'aperture-core' ); ?></button>
					<button type="button" data-filter="unselected" aria-pressed="false"><?php esc_html_e( 'Unselected', 'aperture-core' ); ?></button>
					<button type="button" data-filter="commented" aria-pressed="false"><?php esc_html_e( 'Has comments', 'aperture-core' ); ?></button>
					<button type="button" data-filter="missing" aria-pressed="false"><?php esc_html_e( 'Missing final', 'aperture-core' ); ?></button>
					<span role="status"></span>
				</div>
				<?php $can_remove = $is_owner && ! $approval && in_array( $project->status ?? null, array( 'draft', 'proofing' ), true ); ?>
				<?php if ( $can_remove ) : ?>
					<p class="description"><?php esc_html_e( 'Removal permanently deletes the original and proof. Choose up to 50 at a time. Proofs with client activity, finals or release references are protected.', 'aperture-core' ); ?></p>
					<?php foreach ( array( 'ap-remove-one', 'ap-remove-bulk' ) as $form_id ) : ?>
						<form id="<?php echo esc_attr( $form_id ); ?>" class="ap-removal" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
							<input type="hidden" name="action" value="aperture_delete_assets">
							<input type="hidden" name="project_id" value="<?php echo (int) $project_id; ?>">
							<input type="hidden" name="proofing_revision" value="<?php echo (int) $rev; ?>">
							<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'aperture_delete_assets_' . $project_id . '_' . $rev ) ); ?>">
							<?php if ( 'ap-remove-bulk' === $form_id ) : ?>
								<label hidden><input type="checkbox" class="ap-select-visible"> <?php esc_html_e( 'Select visible proofs', 'aperture-core' ); ?></label>
								<button type="submit" class="button"><?php esc_html_e( 'Remove checked proofs', 'aperture-core' ); ?></button>
								<span role="status"></span>
							<?php endif; ?>
						</form>
					<?php endforeach; ?>
					<template id="ap-remove-controls"><?php self::proof_controls( 0 ); ?></template>
				<?php endif; ?>

				<?php if ( array() !== $proofs ) : ?>
					<div class="ap-proof-grid">
						<?php foreach ( $proofs as $proof ) : ?>
							<?php
							$proof_id  = (int) $proof->id;
							$proof_sel = $sel_map[ $proof_id ] ?? null;
							$is_sel    = $proof_sel && 1 === (int) $proof_sel->is_selected;
							$comment   = is_object( $proof_sel ) ? ( $proof_sel->client_comment ?? '' ) : '';
							$has_final = isset( $finals_by_parent[ $proof_id ] );
							?>
							<article class="ap-proof-card" data-asset-id="<?php echo (int) $proof_id; ?>" data-selected="<?php echo (int) $is_sel; ?>" data-commented="<?php echo (int) ( is_string( $comment ) && '' !== $comment ); ?>" data-has-final="<?php echo (int) $has_final; ?>">
								<?php self::preview_link( $project_id, $proof, $proof_sel ); ?>
								<div class="ap-proof-info">
									<strong><?php echo esc_html( (string) $proof->display_label ); ?></strong>
									<span><?php /* translators: %d: proof asset ID. */ printf( esc_html__( 'Proof #%d', 'aperture-core' ), (int) $proof_id ); ?> · <?php echo (int) $proof->width; ?>×<?php echo (int) $proof->height; ?> · <?php echo esc_html( number_format_i18n( (int) round( ( (int) $proof->byte_size ) / 1024 ) ) ); ?> KB</span>
									<div class="ap-proof-badges">
										<span class="<?php echo $is_sel ? 'ap-selected' : ''; ?>"><?php echo $is_sel ? esc_html__( 'Selected by client', 'aperture-core' ) : esc_html__( 'Not selected', 'aperture-core' ); ?></span>
										<span><?php echo $has_final ? esc_html__( 'Final matched', 'aperture-core' ) : esc_html__( 'No final matched', 'aperture-core' ); ?></span>
										<?php if ( is_string( $comment ) && '' !== $comment ) : ?>
											<span><?php esc_html_e( '1 comment', 'aperture-core' ); ?></span>
										<?php endif; ?>
									</div>
									<?php if ( is_string( $comment ) && '' !== $comment ) : ?>
										<p><?php echo esc_html( $comment ); ?></p>
									<?php endif; ?>
								</div>
								<?php if ( $can_remove && ! $proof_sel && ! $has_final ) : ?>
									<?php self::proof_controls( $proof_id ); ?>
								<?php endif; ?>
							</article>
						<?php endforeach; ?>
					</div>
				<?php else : ?>
					<p class="ap-proof-empty"><?php esc_html_e( 'Upload proofs to see the photographs for this round.', 'aperture-core' ); ?></p>
				<?php endif; ?>

				<?php if ( $is_owner && 'archived' !== (string) $project->status && ! $approval ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:12px;">
						<input type="hidden" name="action" value="aperture_publish_invite">
						<input type="hidden" name="project_id" value="<?php echo (int) $project_id; ?>">
						<?php wp_nonce_field( 'aperture_publish_invite_' . $project_id ); ?>
						<p>
							<button type="submit" class="button button-primary" <?php disabled( count( $proofs ), 0 ); ?>><?php esc_html_e( 'Publish Proofs & Issue Invitation', 'aperture-core' ); ?></button>
							<span><?php esc_html_e( 'Issuing a new invitation revokes any earlier unconsumed invitation for this project. The link is also emailed to the client.', 'aperture-core' ); ?></span>
						</p>
					</form>
				<?php elseif ( $is_owner && $approval ) : ?>
					<p><?php /* translators: %d: proofing round number. */ printf( esc_html__( 'Proofing for Round %d is approved and locked. Reopen proofing below to invite the client for a new round.', 'aperture-core' ), (int) $rev ); ?></p>
				<?php endif; ?>
			</div>

			<?php endif; ?>

			<?php if ( 'selections' === $tab ) : ?>
			<!-- STEP 2: SELECTIONS & APPROVAL -->
			<div style="background:#fff;border:1px solid #ccd0d4;padding:16px;margin-bottom:20px;">
				<h2><?php esc_html_e( 'Selections & Approval', 'aperture-core' ); ?></h2>
				<?php
				$selected_proofs = array();
				foreach ( $proofs as $proof ) {
					$sel = $sel_map[ (int) $proof->id ] ?? null;
					if ( $sel && 1 === (int) $sel->is_selected ) {
						$selected_proofs[] = $proof;
					}
				}
				?>
				<?php if ( array() === $selected_proofs ) : ?>
					<p><?php /* translators: %d: proofing round number. */ printf( esc_html__( 'No selections saved yet for Round %d.', 'aperture-core' ), (int) $rev ); ?></p>
				<?php else : ?>
					<table class="widefat striped">
						<thead><tr><th><?php esc_html_e( 'Proof', 'aperture-core' ); ?></th><th><?php esc_html_e( 'Client Comment', 'aperture-core' ); ?></th></tr></thead>
						<tbody>
							<?php foreach ( $selected_proofs as $proof ) : ?>
								<tr>
									<td><?php echo esc_html( (string) $proof->display_label ); ?> (#<?php echo (int) $proof->id; ?>)</td>
									<td><?php echo esc_html( (string) ( $sel_map[ (int) $proof->id ]->client_comment ?? '' ) ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>

				<?php if ( $approval ) : ?>
					<p style="margin-top:12px;">
						<strong><?php esc_html_e( 'Approval confirmed', 'aperture-core' ); ?></strong> <?php /* translators: 1: proofing round number, 2: approval date and time, 3: number of approved images. */ printf( esc_html__( 'for Round %1$d on %2$s UTC — %3$d image(s) approved.', 'aperture-core' ), (int) $rev, esc_html( (string) $approval->approved_at ), (int) $approval->selected_count ); ?>
						<?php if ( $is_owner ) : ?>
							<?php esc_html_e( 'Approved total:', 'aperture-core' ); ?> <strong><?php echo esc_html( self::format_money( (int) $approval->total_price_cents, (string) $approval->currency ) ); ?></strong>
						<?php endif; ?>
					</p>
				<?php else : ?>
					<p style="margin-top:12px;"><?php /* translators: %d: proofing round number. */ printf( esc_html__( 'No approval has been confirmed for Round %d yet. Autosaved selections are not an approval.', 'aperture-core' ), (int) $rev ); ?></p>
				<?php endif; ?>

				<?php if ( array() !== $prior_approvals ) : ?>
					<h3><?php esc_html_e( 'Prior Rounds (preserved)', 'aperture-core' ); ?></h3>
					<ul>
						<?php foreach ( $prior_approvals as $prior ) : ?>
							<li>
								<?php /* translators: 1: proofing round number, 2: number of selected images, 3: approval date and time. */ printf( esc_html__( 'Round %1$d — %2$d image(s), approved %3$s UTC', 'aperture-core' ), (int) $prior->proofing_revision, (int) $prior->selected_count, esc_html( (string) $prior->approved_at ) ); ?>
								<?php if ( $is_owner ) : ?>
									· <?php echo esc_html( self::format_money( (int) $prior->total_price_cents, (string) $prior->currency ) ); ?>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>

				<?php if ( $is_owner && $approval && 'archived' !== (string) $project->status ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:12px;">
						<input type="hidden" name="action" value="aperture_reopen_proofing">
						<input type="hidden" name="project_id" value="<?php echo (int) $project_id; ?>">
						<input type="hidden" name="proofing_revision" value="<?php echo (int) $rev; ?>">
						<?php wp_nonce_field( 'aperture_reopen_proofing_' . $project_id . '_' . $rev ); ?>
						<p>
							<button type="submit" class="button"><?php /* translators: %d: new proofing round number. */ printf( esc_html__( 'Reopen Proofing (Start Round %d)', 'aperture-core' ), (int) $rev + 1 ); ?></button>
							<span><?php /* translators: %d: proofing round number. */ printf( esc_html__( 'The Round %d approval stays on record. Outstanding invitations, sessions, and download grants stop working.', 'aperture-core' ), (int) $rev ); ?></span>
						</p>
					</form>
				<?php endif; ?>
			</div>

			<?php endif; ?>

			<?php if ( 'finals' === $tab ) : ?>
			<!-- STEP 3: FINALS MATCHING -->
			<div style="background:#fff;border:1px solid #ccd0d4;padding:16px;margin-bottom:20px;">
				<h2><?php esc_html_e( 'Match Finals', 'aperture-core' ); ?></h2>
				<?php if ( ! $approval ) : ?>
					<p><?php esc_html_e( 'Finals are matched to approved selections after the client confirms approval.', 'aperture-core' ); ?></p>
				<?php else : ?>
					<?php if ( 'archived' !== ( $project->status ?? null ) && $approved_ids ) : ?>
						<section class="ap-final-batch ap-drop" aria-labelledby="ap-batch-title" hidden>
							<h3 id="ap-batch-title"><?php esc_html_e( 'Match a batch of finals', 'aperture-core' ); ?></h3>
							<p id="ap-batch-help"><?php esc_html_e( 'Drop edited files here or choose them below. Unique filenames match automatically, ignoring case and extension. Review the pairs before uploading. Choose an existing match explicitly to replace it.', 'aperture-core' ); ?></p>
							<label>
								<strong><?php esc_html_e( 'Edited finals', 'aperture-core' ); ?></strong>
								<input type="file" multiple accept=".jpg,.jpeg,.png,.tif,.tiff" aria-describedby="ap-batch-help">
							</label>
							<span class="ap-batch-limits description"></span>
							<?php self::upload_mode( $limits['bytes'], false ); ?>
							<ol class="ap-queue ap-review"></ol>
							<div class="ap-batch-footer">
								<button class="button button-primary" type="button" disabled><?php esc_html_e( 'Upload matched finals', 'aperture-core' ); ?></button>
								<span role="status"></span>
							</div>
							<div class="ap-batch-status" role="status"></div>
							<ol class="ap-queue ap-batch-progress"></ol>
						</section>
					<?php endif; ?>
					<table class="widefat striped ap-matches">
						<thead><tr><th><?php esc_html_e( 'Approved Proof', 'aperture-core' ); ?></th><th><?php esc_html_e( 'Matched Final', 'aperture-core' ); ?></th><th><?php esc_html_e( 'Upload Final', 'aperture-core' ); ?></th></tr></thead>
						<tbody>
							<?php foreach ( $approved_ids as $aid ) : ?>
								<?php
								$aid_int = (int) $aid;
								$matched = $finals_by_parent[ $aid_int ] ?? null;
								$notes   = $sel_map[ $aid_int ] ?? null;
								?>
								<tr>
									<td>
										<?php
										foreach ( $proofs as $proof ) {
											if ( (int) $proof->id === $aid_int ) {
												self::preview_link( $project_id, $proof, $notes );
												echo esc_html( (string) $proof->display_label );
												break;
											}
										}
										?>
										(#<?php echo (int) $aid_int; ?>)
									</td>
									<td data-asset-id="<?php echo is_object( $matched ) ? (int) filter_var( $matched->id ?? null, FILTER_VALIDATE_INT ) : 0; ?>">
										<?php
										if ( $matched ) {
											self::preview_link( $project_id, $matched, $notes );
											echo esc_html( (string) $matched->display_label );
										} else {
											esc_html_e( 'Missing', 'aperture-core' );
										}
										?>
									</td>
									<td>
										<?php if ( 'archived' !== (string) $project->status ) : ?>
											<form class="ap-upload" data-max-bytes="<?php echo (int) $limits['bytes']; ?>" data-max-pixels="<?php echo (int) $limits['pixels']; ?>" method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
												<input type="hidden" name="action" value="aperture_upload_assets">
												<input type="hidden" name="project_id" value="<?php echo (int) $project_id; ?>">
												<input type="hidden" name="asset_kind" value="final">
												<input type="hidden" name="parent_asset_id" value="<?php echo (int) $aid_int; ?>">
												<?php wp_nonce_field( 'aperture_upload_assets_' . $project_id . '_final_' . (int) $aid_int . '_' . (int) $rev ); ?>
												<?php self::upload_mode( $limits['bytes'], false ); ?>
												<input type="file" name="assets[]" accept=".jpg,.jpeg,.png,.tif,.tiff" required>
												<button type="submit" class="button"><?php echo $matched ? esc_html__( 'Replace Final', 'aperture-core' ) : esc_html__( 'Upload Final', 'aperture-core' ); ?></button>
											</form>
										<?php endif; ?>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php endif; ?>
			</div>

			<?php endif; ?>

			<?php if ( Security::can_manage_payments() && 'payments' === $tab ) : ?>
			<!-- STEP 4: PAYMENTS (OWNER ONLY) -->
			<div style="background:#fff;border:1px solid #ccd0d4;padding:16px;margin-bottom:20px;">
				<h2><?php esc_html_e( 'Payments', 'aperture-core' ); ?></h2>
				<?php if ( 0 === (int) $project->payment_required ) : ?>
					<p><strong><?php esc_html_e( 'No payment required', 'aperture-core' ); ?></strong> <?php esc_html_e( '— this term was recorded when the project was opened. Release is not blocked by a balance.', 'aperture-core' ); ?></p>
				<?php else : ?>
					<p>
						<?php esc_html_e( 'Total due:', 'aperture-core' ); ?> <strong><?php echo esc_html( self::format_money( $financial['due_cents'], $financial['currency'] ) ); ?></strong> ·
						<?php esc_html_e( 'Net paid:', 'aperture-core' ); ?> <strong><?php echo esc_html( self::format_money( $financial['paid_cents'], $financial['currency'] ) ); ?></strong> ·
						<?php esc_html_e( 'Balance:', 'aperture-core' ); ?> <strong><?php echo esc_html( self::format_money( $financial['balance_cents'], $financial['currency'] ) ); ?></strong>
						<?php echo $financial['satisfied'] ? ' — <strong>' . esc_html__( 'Settled', 'aperture-core' ) . '</strong>' : ' — <strong>' . esc_html__( 'Outstanding', 'aperture-core' ) . '</strong>'; ?>
					</p>
				<?php endif; ?>

				<?php if ( 1 === (int) $project->partial_refund_hold ) : ?>
					<div class="notice notice-warning inline">
						<p><strong><?php esc_html_e( 'Partial refund hold is active.', 'aperture-core' ); ?></strong> <?php esc_html_e( 'Existing client access is unchanged, but release and extension are blocked until you clear this hold after review.', 'aperture-core' ); ?></p>
					</div>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="aperture_clear_hold">
						<input type="hidden" name="project_id" value="<?php echo (int) $project_id; ?>">
						<input type="hidden" name="reviewed_payment_id" value="<?php echo (int) $financial['latest_payment_id']; ?>">
						<?php wp_nonce_field( 'aperture_clear_hold_' . $project_id . '_' . $financial['latest_payment_id'] ); ?>
						<p><button type="submit" class="button"><?php esc_html_e( 'Clear Partial Refund Hold', 'aperture-core' ); ?></button></p>
					</form>
				<?php endif; ?>

				<?php if ( array() !== $payments ) : ?>
					<table class="widefat striped">
						<thead><tr><th><?php esc_html_e( 'Date', 'aperture-core' ); ?></th><th><?php esc_html_e( 'Type', 'aperture-core' ); ?></th><th><?php esc_html_e( 'Amount', 'aperture-core' ); ?></th><th><?php esc_html_e( 'Reason', 'aperture-core' ); ?></th></tr></thead>
						<tbody>
							<?php foreach ( $payments as $entry ) : ?>
								<tr>
									<td><?php echo esc_html( (string) $entry->payment_date ); ?></td>
									<td><code><?php echo esc_html( (string) $entry->entry_type ); ?></code></td>
									<td><?php echo esc_html( self::format_money( (int) $entry->amount_cents, (string) $entry->currency ) ); ?></td>
									<td><?php echo esc_html( (string) $entry->reason ); ?></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				<?php else : ?>
					<p><?php esc_html_e( 'No payment entries recorded yet.', 'aperture-core' ); ?></p>
				<?php endif; ?>

				<?php if ( 'archived' !== (string) $project->status ) : ?>
					<h3><?php esc_html_e( 'Record a Manual Entry', 'aperture-core' ); ?></h3>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="max-width:720px;">
						<input type="hidden" name="action" value="aperture_record_payment">
						<input type="hidden" name="project_id" value="<?php echo (int) $project_id; ?>">
						<input type="hidden" name="payment_operation" value="<?php echo esc_attr( Security::correlation_id() ); ?>">
						<?php wp_nonce_field( 'aperture_record_payment_' . $project_id . '_' . Security::correlation_id() ); ?>
						<table class="form-table">
							<tr>
								<th><?php esc_html_e( 'Entry Type', 'aperture-core' ); ?></th>
								<td>
									<fieldset>
										<legend class="screen-reader-text"><?php esc_html_e( 'Entry Type', 'aperture-core' ); ?></legend>
										<label><input type="radio" name="entry_type" value="payment" checked> <?php esc_html_e( 'Payment received', 'aperture-core' ); ?></label><br>
										<label><input type="radio" name="entry_type" value="refund_partial"> <?php esc_html_e( 'Partial refund (holds new releases, keeps current access)', 'aperture-core' ); ?></label><br>
										<label><input type="radio" name="entry_type" value="refund_full"> <?php esc_html_e( 'Full refund (revokes client access)', 'aperture-core' ); ?></label>
									</fieldset>
								</td>
							</tr>
							<tr>
								<th><label for="ap_amount_<?php echo (int) $project_id; ?>"><?php esc_html_e( 'Amount', 'aperture-core' ); ?></label></th>
								<td>
									<input type="text" id="ap_amount_<?php echo (int) $project_id; ?>" name="amount" placeholder="0.00" style="width:120px;" required>
									<input type="text" name="currency" value="<?php echo esc_attr( (string) $project->currency ); ?>" maxlength="3" style="width:65px;text-transform:uppercase;" required>
								</td>
							</tr>
							<tr>
								<th><label for="ap_pay_date_<?php echo (int) $project_id; ?>"><?php esc_html_e( 'Date', 'aperture-core' ); ?></label></th>
								<td><input type="date" id="ap_pay_date_<?php echo (int) $project_id; ?>" name="payment_date" value="<?php echo esc_attr( gmdate( 'Y-m-d' ) ); ?>" required></td>
							</tr>
							<tr>
								<th><label for="ap_reason_<?php echo (int) $project_id; ?>"><?php esc_html_e( 'Reason', 'aperture-core' ); ?></label></th>
								<td><input type="text" id="ap_reason_<?php echo (int) $project_id; ?>" name="reason" class="regular-text" maxlength="255" required></td>
							</tr>
						</table>
						<?php submit_button( __( 'Record Entry', 'aperture-core' ) ); ?>
					</form>
				<?php endif; ?>
			</div>
			<?php endif; ?>

			<?php if ( 'release' === $tab ) : ?>
			<!-- STEP 5: RELEASE & DELIVERY -->
			<div style="background:#fff;border:1px solid #ccd0d4;padding:16px;margin-bottom:20px;">
				<h2><?php esc_html_e( 'Release & Delivery', 'aperture-core' ); ?></h2>

				<?php
				$plan      = null;
				$can_build = false === $manual_state;
				if ( $can_build && $can_deliver && ! $can_revoke && ( 'revoked' !== $release_status || $is_owner ) && is_object( $approval ) && 0 === $missing_finals ) {
					$plan = self::release_plan( $project_id, $rev, $approval, false );
					if ( null === $plan ) {
						$release_blockers[] = __( 'A matched final is unavailable. Review Match Finals before releasing.', 'aperture-core' );
					} elseif ( $plan['total'] >= $plan['limit'] ) {
						$release_blockers[] = __( 'These files reach or exceed the private ZIP limit. Use smaller exports or ask the owner to fulfill manually.', 'aperture-core' );
					}
				}
				?>
				<?php if ( $plan ) : ?>
					<h3><?php esc_html_e( 'Delivery preview', 'aperture-core' ); ?></h3>
					<p>
						<?php
						/* translators: %d: number of delivery files. */
						printf( esc_html( _n( '%d final', '%d finals', count( $plan['entries'] ), 'aperture-core' ) ), count( $plan['entries'] ) );
						printf(
							/* translators: 1: total final size in MiB, 2: ZIP input budget in MiB. */
							esc_html__( ' · %1$s of %2$d MiB ZIP budget', 'aperture-core' ),
							esc_html( number_format_i18n( $plan['total'] / 1048576, 2 ) ),
							(int) ( $plan['limit'] / 1048576 )
						);
						/* translators: %d: release lifetime in days. */
						printf( esc_html( _n( ' · %d day of access', ' · %d days of access', $plan['days'], 'aperture-core' ) ), (int) $plan['days'] );
						/* translators: %d: maximum downloads per release. */
						printf( esc_html( _n( ' · %d download', ' · %d downloads', $plan['downloads'], 'aperture-core' ) ), (int) $plan['downloads'] );
						?>
					</p>
					<div class="ap-proof-grid">
						<?php foreach ( $plan['entries'] as $index => $entry ) : ?>
							<article class="ap-proof-card">
								<?php self::preview_link( $project_id, $plan['assets'][ $index ], null ); ?>
								<div class="ap-proof-info">
									<strong class="ap-archive-name"><?php echo esc_html( $entry['archive_entry_name'] ); ?></strong>
									<?php if ( $entry['display_label'] !== $entry['archive_entry_name'] ) : ?>
										<span><?php /* translators: %s: filename before ZIP disambiguation. */ printf( esc_html__( 'Uploaded as %s', 'aperture-core' ), esc_html( $entry['display_label'] ) ); ?></span>
									<?php endif; ?>
									<span><?php /* translators: 1: approved proof ID, 2: file size. */ printf( esc_html__( 'Proof #%1$d · %2$s', 'aperture-core' ), (int) $entry['proof_asset_id'], esc_html( (string) size_format( $entry['byte_size'], 2 ) ) ); ?></span>
								</div>
							</article>
						<?php endforeach; ?>
					</div>
				<?php endif; ?>

				<?php if ( $latest_release ) : ?>
					<p>
						<?php /* translators: 1: release ID, 2: proofing round number. */ printf( esc_html__( 'Latest release (#%1$d, Round %2$d):', 'aperture-core' ), (int) $latest_id, (int) $latest_release->proofing_revision ); ?>
						<strong><?php echo esc_html( $release_label ); ?></strong>
						<?php if ( 'revoked' === $release_status ) : ?>
							<?php /* translators: %s: revocation date and time. */ printf( esc_html__( '%s UTC.', 'aperture-core' ), esc_html( (string) $latest_release->revoked_at ) ); ?>
						<?php else : ?>
							<?php /* translators: 1: release expiry, 2: downloads used, 3: limit. */ printf( esc_html__( 'Expiry %1$s UTC · Downloads used %2$d of %3$d', 'aperture-core' ), esc_html( (string) $latest_release->expires_at ), (int) $latest_release->download_count, (int) $latest_release->max_downloads ); ?>
						<?php endif; ?>
					</p>
				<?php endif; ?>

				<?php if ( $manual_requested ) : ?>
					<?php if ( $is_owner && is_object( $approval ) ) : ?>
						<?php self::render_manual_work_list( self::manual_work_list( $project_id, $rev, $approval ) ); ?>
					<?php else : ?>
						<p><?php esc_html_e( 'Manual fulfillment requested', 'aperture-core' ); ?></p>
					<?php endif; ?>
				<?php elseif ( ! $can_deliver ) : ?>
					<p><?php esc_html_e( 'Delivery actions require the delivery capability', 'aperture-core' ); ?><?php echo $is_owner ? '' : esc_html__( ', an assignment to this project, and a delivery grant from the owner', 'aperture-core' ); ?>.</p>
				<?php elseif ( array() !== $release_blockers ) : ?>
					<p><strong><?php esc_html_e( 'Release is blocked:', 'aperture-core' ); ?></strong></p>
					<ul style="list-style:disc;margin-left:20px;">
						<?php foreach ( $release_blockers as $blocker ) : ?>
							<li><?php echo esc_html( $blocker ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>

				<?php
				if ( $can_build && 'approved' === ( $project->status ?? null ) && $is_owner && $can_deliver && $financial['is_release_eligible']
					&& null === $latest_release && null !== $financial['approval_id'] && array() !== $approved_ids ) :
					?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="aperture_fulfill_manually">
						<input type="hidden" name="project_id" value="<?php echo (int) $project_id; ?>">
						<input type="hidden" name="approval_id" value="<?php echo (int) $financial['approval_id']; ?>">
						<?php wp_nonce_field( 'aperture_fulfill_manually_' . $project_id . '_' . $financial['approval_id'] ); ?>
						<p>
							<button type="submit" class="button"><?php esc_html_e( 'Fulfill Manually', 'aperture-core' ); ?></button>
							<span><?php esc_html_e( 'Prepare the approved photos on your workstation. Studio saves the work list and emails you a copy.', 'aperture-core' ); ?></span>
						</p>
					</form>
				<?php endif; ?>

				<?php if ( $can_deliver && array() === $release_blockers && in_array( $release_status, array( 'none', 'expired' ), true ) && $plan ) : ?>
					<div class="aperture-action-group">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="aperture_release_project">
							<input type="hidden" name="project_id" value="<?php echo (int) $project_id; ?>">
							<input type="hidden" name="plan_hash" value="<?php echo esc_attr( $plan['plan_hash'] ); ?>">
							<?php wp_nonce_field( 'aperture_release_project_' . $project_id . '_' . $plan['plan_hash'] ); ?>
							<p>
								<button type="submit" class="button button-primary"><?php esc_html_e( 'Create Private ZIP Release', 'aperture-core' ); ?></button>
								<span><?php esc_html_e( 'Packages exactly the approved finals into a private ZIP and issues a limited download grant.', 'aperture-core' ); ?></span>
							</p>
						</form>
					</div>
				<?php endif; ?>

				<?php if ( $can_deliver && 'active' === $release_status ) : ?>
					<div class="aperture-action-group">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="aperture_manage_release">
							<input type="hidden" name="op" value="extend">
							<input type="hidden" name="project_id" value="<?php echo (int) $project_id; ?>">
							<input type="hidden" name="release_id" value="<?php echo (int) $latest_id; ?>">
							<?php wp_nonce_field( 'aperture_manage_release_' . $project_id . '_' . (int) $latest_id . '_extend' ); ?>
							<p>
								<label><?php esc_html_e( 'Extend expiry by', 'aperture-core' ); ?> <input type="number" name="extend_days" min="1" max="90" value="<?php echo (int) Security::settings()['release_days']; ?>" style="width:70px;"> <?php esc_html_e( 'days', 'aperture-core' ); ?></label>
								<button type="submit" class="button"><?php esc_html_e( 'Extend Expiry', 'aperture-core' ); ?></button>
							</p>
						</form>
					</div>
				<?php endif; ?>

				<?php if ( $can_deliver && $latest_release && ( $can_revoke || ( 'revoked' === $release_status && $is_owner && $plan && ! $release_blockers ) ) ) : ?>
					<div class="aperture-danger-zone">
						<?php if ( $can_revoke ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="aperture_manage_release">
								<input type="hidden" name="op" value="revoke">
								<input type="hidden" name="project_id" value="<?php echo (int) $project_id; ?>">
								<input type="hidden" name="release_id" value="<?php echo (int) $latest_id; ?>">
								<?php wp_nonce_field( 'aperture_manage_release_' . $project_id . '_' . (int) $latest_id . '_revoke' ); ?>
								<p>
									<button type="submit" class="button-link-delete"><?php esc_html_e( 'Revoke Access', 'aperture-core' ); ?></button>
									<span class="description"><?php esc_html_e( 'Takes effect immediately; restoring later issues a new release link.', 'aperture-core' ); ?></span>
								</p>
							</form>
						<?php elseif ( $is_owner ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="aperture_manage_release">
								<input type="hidden" name="op" value="restore">
								<input type="hidden" name="project_id" value="<?php echo (int) $project_id; ?>">
								<input type="hidden" name="release_id" value="<?php echo (int) $latest_id; ?>">
								<input type="hidden" name="plan_hash" value="<?php echo esc_attr( $plan['plan_hash'] ); ?>">
								<?php wp_nonce_field( 'aperture_manage_release_' . $project_id . '_' . (int) $latest_id . '_restore_' . $plan['plan_hash'] ); ?>
								<p>
									<button type="submit" class="button"><?php esc_html_e( 'Restore / Issue New Release', 'aperture-core' ); ?></button>
									<span class="description"><?php esc_html_e( 'Restoring access never revives a revoked grant — it issues a brand-new release and download link (owner only).', 'aperture-core' ); ?></span>
								</p>
							</form>
						<?php endif; ?>
					</div>
				<?php endif; ?>
			</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The nine studio health checks, shared by Settings & Health and by
	 * Step 4 of the setup wizard so both screens always agree. GD and
	 * Imagick are reported as separate rows; either one satisfies the image
	 * library requirement, which each row's detail states.
	 *
	 * @return array<int, array{0: string, 1: bool, 2: string}> Rows of [label, ok, detail].
	 */
	private static function health_checks(): array {
		global $wp_version;

		$php_ok     = PHP_VERSION_ID >= MIN_PHP_ID;
		$wp_ok      = version_compare( (string) $wp_version, MIN_WP, '>=' );
		$gd_ok      = gd_codecs_available();
		$imagick_ok = imagick_tiff_available();
		$zip_ok     = class_exists( \ZipArchive::class );

		$storage    = Security::get_storage_root();
		$storage_ok = ! is_wp_error( $storage );

		$schema_installed = (string) get_option( 'aperture_core_schema_version', '' );
		$schema_ok        = Schema::SCHEMA_VERSION === $schema_installed;

		$tables_ok = 'current' === Schema::inspect_compatibility();

		$staff_role = get_role( 'aperture_staff' );
		$extra_caps = array();
		if ( null !== $staff_role ) {
			$expected = array(
				'read'                 => true,
				Security::CAP_PROJECTS => true,
			);
			foreach ( (array) $staff_role->capabilities as $cap => $granted ) {
				if ( $granted && ! isset( $expected[ $cap ] ) ) {
					$extra_caps[] = (string) $cap;
				}
			}
		}

		return array(
			array( __( 'PHP version', 'aperture-core' ), $php_ok, sprintf( /* translators: 1: current version, 2: required version. */ __( 'Current %1$s · requires %2$s or newer', 'aperture-core' ), PHP_VERSION, MIN_PHP_TEXT ) ),
			array( __( 'WordPress version', 'aperture-core' ), $wp_ok, sprintf( /* translators: 1: current version, 2: required version. */ __( 'Current %1$s · requires %2$s or newer', 'aperture-core' ), (string) $wp_version, MIN_WP ) ),
			array( __( 'Image library (GD)', 'aperture-core' ), $gd_ok, $gd_ok ? __( 'JPEG and PNG decoding and encoding available', 'aperture-core' ) : __( 'Required JPEG/PNG support unavailable', 'aperture-core' ) ),
			array( __( 'Image library (Imagick, optional)', 'aperture-core' ), true, $imagick_ok ? __( 'Optional TIFF processing available', 'aperture-core' ) : __( 'Optional TIFF processing unavailable; JPEG and PNG remain supported', 'aperture-core' ) ),
			array( 'Fileinfo', class_exists( \finfo::class ), __( 'Required for image content verification', 'aperture-core' ) ),
			array( 'ZipArchive', $zip_ok, $zip_ok ? __( 'Available for release ZIPs', 'aperture-core' ) : __( 'Missing — release ZIPs cannot be built', 'aperture-core' ) ),
			array( __( 'Private storage root', 'aperture-core' ), $storage_ok, $storage_ok ? __( 'Resolves outside the web root and is writable', 'aperture-core' ) : $storage->get_error_message() ),
			array( __( 'Studio owner designated', 'aperture-core' ), Security::owner_id() > 0, Security::owner_id() > 0 ? __( 'Owner account is recorded', 'aperture-core' ) : __( 'No owner recorded', 'aperture-core' ) ),
			array( __( 'Studio tables present', 'aperture-core' ), $tables_ok && $schema_ok, $tables_ok ? sprintf( /* translators: 1: installed schema version, 2: expected schema version. */ __( 'All nine Aperture tables verified · schema %1$s of %2$s', 'aperture-core' ), '' !== $schema_installed ? $schema_installed : __( '(none)', 'aperture-core' ), Schema::SCHEMA_VERSION ) : __( 'Studio schema is incomplete or incompatible', 'aperture-core' ) ),
			array( __( 'Staff role has no extra capabilities', 'aperture-core' ), array() === $extra_caps, array() === $extra_caps ? __( 'aperture_staff holds only read + project access', 'aperture-core' ) : sprintf( /* translators: %s: comma-separated capability names. */ __( 'Extra capabilities present: %s', 'aperture-core' ), implode( ', ', $extra_caps ) ) ),
		);
	}

	/**
	 * Render settings screen.
	 *
	 * @return void
	 */
	public static function render_settings_screen(): void {
		if ( ! Security::can_manage_settings() ) {
			Security::deny( 'capability_denied' );
		}
		Security::send_private_nocache_headers();

		$settings = Security::settings();
		$checks   = self::health_checks();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Settings & Health', 'aperture-core' ); ?></h1>
			<?php self::render_flash_notice(); ?>

			<?php if ( ! self::onboarding_complete() ) : ?>
				<div class="notice notice-info">
					<p><strong><?php esc_html_e( 'Setup is not finished yet.', 'aperture-core' ); ?></strong>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=aperture-setup' ) ); ?>"><?php esc_html_e( 'Continue the Setup Wizard', 'aperture-core' ); ?></a> <?php esc_html_e( 'to complete studio identity, storage and defaults.', 'aperture-core' ); ?></p>
				</div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Health Checks', 'aperture-core' ); ?></h2>
			<table class="widefat striped" style="max-width:900px;">
				<thead><tr><th><?php esc_html_e( 'Check', 'aperture-core' ); ?></th><th><?php esc_html_e( 'Status', 'aperture-core' ); ?></th><th><?php esc_html_e( 'Detail', 'aperture-core' ); ?></th></tr></thead>
				<tbody>
					<?php foreach ( $checks as [$label, $ok, $detail] ) : ?>
						<tr>
							<td><?php echo esc_html( $label ); ?></td>
							<td><strong><?php echo $ok ? esc_html__( 'PASS', 'aperture-core' ) : esc_html__( 'ATTENTION', 'aperture-core' ); ?></strong></td>
							<td><?php echo esc_html( $detail ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<h2 style="margin-top:28px;"><?php esc_html_e( 'Studio Settings', 'aperture-core' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="max-width:760px;">
				<input type="hidden" name="action" value="aperture_save_settings">
				<input type="hidden" name="contact_revision" value="<?php echo (int) $settings['contact_revision']; ?>">
				<?php wp_nonce_field( 'aperture_save_settings' ); ?>
				<table class="form-table">
					<tr>
						<th><label for="ap_studio_name"><?php esc_html_e( 'Studio Name', 'aperture-core' ); ?></label></th>
						<td><input type="text" id="ap_studio_name" name="studio_name" class="regular-text" value="<?php echo esc_attr( (string) $settings['studio_name'] ); ?>" required></td>
					</tr>
					<tr>
						<th><label for="ap_support_email"><?php esc_html_e( 'Support Email', 'aperture-core' ); ?></label></th>
						<td>
							<input type="email" id="ap_support_email" name="support_email" class="regular-text" value="<?php echo esc_attr( (string) $settings['support_email'] ); ?>" required>
							<p class="description"><?php esc_html_e( 'Studio name and support email change together under a revision check — if this form is stale, the save is refused so an old copy cannot restore old contact details.', 'aperture-core' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="ap_watermark"><?php esc_html_e( 'Watermark Text', 'aperture-core' ); ?></label></th>
						<td><input type="text" id="ap_watermark" name="watermark_text" class="regular-text" value="<?php echo esc_attr( (string) $settings['watermark_text'] ); ?>"></td>
					</tr>
					<tr>
						<th><label for="ap_storage"><?php esc_html_e( 'Private Storage Directory', 'aperture-core' ); ?></label></th>
						<td>
							<input type="text" id="ap_storage" name="storage_root" class="large-text" value="<?php echo esc_attr( (string) $settings['storage_root'] ); ?>" required>
							<p class="description"><?php esc_html_e( 'Must resolve outside the WordPress and document roots. A public location is rejected.', 'aperture-core' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><label for="ap_max_upload"><?php esc_html_e( 'Max Upload (MiB per file)', 'aperture-core' ); ?></label></th>
						<td><input type="number" id="ap_max_upload" name="max_upload_mb" min="1" max="64" value="<?php echo (int) $settings['max_upload_mb']; ?>" style="width:80px;"></td>
					</tr>
					<tr>
						<th><label for="ap_upload_mp"><?php esc_html_e( 'Max Image Size (megapixels)', 'aperture-core' ); ?></label></th>
						<td><input type="number" id="ap_upload_mp" name="max_upload_mp" min="1" max="64" value="<?php echo (int) ( Media::upload_limits()['pixels'] / 1000000 ); ?>">
							<p class="description"><?php esc_html_e( 'WordPress upload and available memory limits still apply.', 'aperture-core' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Private ZIP limit', 'aperture-core' ); ?></th>
						<td><?php esc_html_e( 'Under 12 MiB', 'aperture-core' ); ?></td>
					</tr>
					<tr>
						<th><label for="ap_invite_days"><?php esc_html_e( 'Invitation Lifetime (days)', 'aperture-core' ); ?></label></th>
						<td><input type="number" id="ap_invite_days" name="invite_days" min="1" max="60" value="<?php echo (int) $settings['invite_days']; ?>" style="width:80px;"></td>
					</tr>
					<tr>
						<th><label for="ap_release_days"><?php esc_html_e( 'Release Lifetime (days)', 'aperture-core' ); ?></label></th>
						<td><input type="number" id="ap_release_days" name="release_days" min="1" max="90" value="<?php echo (int) $settings['release_days']; ?>" style="width:80px;"></td>
					</tr>
					<tr>
						<th><label for="ap_max_dl"><?php esc_html_e( 'Max Downloads per Release', 'aperture-core' ); ?></label></th>
						<td><input type="number" id="ap_max_dl" name="max_downloads" min="1" max="50" value="<?php echo (int) $settings['max_downloads']; ?>" style="width:80px;"></td>
					</tr>
					<tr>
						<th><label for="ap_retention"><?php esc_html_e( 'Retention (days)', 'aperture-core' ); ?></label></th>
						<td><input type="number" id="ap_retention" name="retention_days" min="7" max="730" value="<?php echo (int) $settings['retention_days']; ?>" style="width:80px;"></td>
					</tr>
				</table>
				<?php submit_button( __( 'Save Settings', 'aperture-core' ) ); ?>
			</form>
			<p class="description"><?php esc_html_e( 'Saving settings never changes the studio owner, provider credentials, or the WordPress administrator email.', 'aperture-core' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Handle save settings.
	 *
	 * @return never Result.
	 */
	public static function handle_save_settings(): never {
		self::require_action( 'save_settings' );
		Security::require_admin_nonce( wp_verify_nonce( Security::posted_identifier( '_wpnonce' ), 'aperture_save_settings' ) );

		$uid      = get_current_user_id();
		$current  = Security::settings();
		$back_url = admin_url( 'admin.php?page=aperture-settings' );

		$studio_name   = isset( $_POST['studio_name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['studio_name'] ) ) : '';
		$support_email = isset( $_POST['support_email'] ) ? sanitize_email( wp_unslash( (string) $_POST['support_email'] ) ) : '';
		if ( '' === $studio_name || ! is_email( $support_email ) ) {
			Security::audit( 'user:' . $uid, 'settings.save', 'studio:1', 'deny', 'invalid_contact' );
			wp_safe_redirect( add_query_arg( 'msg', 'err_invalid', $back_url ) );
			exit;
		}

		// Studio-details rule (SECURITY.md): name + support email change together only
		// when the submitted contact revision matches the stored one. A stale or
		// replayed form is denied and can never restore an old contact.
		$contact_changed = $studio_name !== (string) $current['studio_name']
			|| strtolower( $support_email ) !== strtolower( (string) $current['support_email'] );
		$submitted_rev   = isset( $_POST['contact_revision'] ) ? absint( $_POST['contact_revision'] ) : 0;
		if ( $contact_changed && $submitted_rev !== (int) $current['contact_revision'] ) {
			Security::audit( 'user:' . $uid, 'settings.save', 'studio:1', 'deny', 'contact_revision_conflict' );
			wp_safe_redirect( add_query_arg( 'msg', 'err_contact_conflict', $back_url ) );
			exit;
		}

		$storage_raw = isset( $_POST['storage_root'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['storage_root'] ) ) : '';
		$storage     = Security::validate_storage_root( $storage_raw, true );
		if ( is_wp_error( $storage ) ) {
			Security::audit( 'user:' . $uid, 'settings.save', 'studio:1', 'deny', 'storage_rejected_' . $storage->get_error_code() );
			wp_safe_redirect( add_query_arg( 'msg', 'err_storage', $back_url ) );
			exit;
		}

		$next                   = $current;
		$next['studio_name']    = substr( $studio_name, 0, 190 );
		$next['support_email']  = $support_email;
		$next['watermark_text'] = substr(
			isset( $_POST['watermark_text'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['watermark_text'] ) ) : (string) $current['watermark_text'],
			0,
			120
		);
		$next['storage_root']   = $storage;
		$next['max_upload_mb']  = self::bounded_int( isset( $_POST['max_upload_mb'] ) && is_scalar( $_POST['max_upload_mb'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['max_upload_mb'] ) ) : null, 1, 64, (int) $current['max_upload_mb'] );
		$next['max_upload_mp']  = self::bounded_int( Security::posted_identifier( 'max_upload_mp' ), 1, 64, (int) ( Media::upload_limits()['pixels'] / 1000000 ) );
		$next['invite_days']    = self::bounded_int( isset( $_POST['invite_days'] ) && is_scalar( $_POST['invite_days'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['invite_days'] ) ) : null, 1, 60, (int) $current['invite_days'] );
		$next['release_days']   = self::bounded_int( isset( $_POST['release_days'] ) && is_scalar( $_POST['release_days'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['release_days'] ) ) : null, 1, 90, (int) $current['release_days'] );
		$next['max_downloads']  = self::bounded_int( isset( $_POST['max_downloads'] ) && is_scalar( $_POST['max_downloads'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['max_downloads'] ) ) : null, 1, 50, (int) $current['max_downloads'] );
		$next['retention_days'] = self::bounded_int( isset( $_POST['retention_days'] ) && is_scalar( $_POST['retention_days'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['retention_days'] ) ) : null, 7, 730, (int) $current['retention_days'] );
		if ( $contact_changed ) {
			$next['contact_revision'] = (int) $current['contact_revision'] + 1;
		}

		unset( $next['max_zip_mb'] );
		update_option( 'aperture_core_settings', $next, false );
		Security::audit( 'user:' . $uid, 'settings.save', 'studio:1', 'commit', $contact_changed ? 'contact_updated' : 'saved' );

		wp_safe_redirect( add_query_arg( 'msg', 'settings_saved', $back_url ) );
		exit;
	}

	/**
	 * Handle create project.
	 *
	 * @return never Result.
	 */
	public static function handle_create_project(): never {
		self::require_action( 'create_project' );
		Security::require_admin_nonce( wp_verify_nonce( Security::posted_identifier( '_wpnonce' ), 'aperture_create_project' ) );

		global $wpdb;
		$uid = get_current_user_id();

		$title        = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['title'] ) ) : '';
		$client_name  = isset( $_POST['client_name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['client_name'] ) ) : '';
		$client_email = isset( $_POST['client_email'] ) ? sanitize_email( wp_unslash( (string) $_POST['client_email'] ) ) : '';
		if ( '' === $title || '' === $client_name || ! is_email( $client_email ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=aperture-project-new&msg=err_invalid' ) );
			exit;
		}

		$currency = isset( $_POST['currency'] ) ? strtoupper( sanitize_text_field( wp_unslash( (string) $_POST['currency'] ) ) ) : 'USD';
		if ( preg_match( '/^[A-Z]{3}$/', $currency ) !== 1 ) {
			wp_safe_redirect( admin_url( 'admin.php?page=aperture-project-new&msg=err_invalid' ) );
			exit;
		}

		$base_cents  = self::parse_money_to_cents( isset( $_POST['base_price'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['base_price'] ) ) : '0' );
		$extra_cents = self::parse_money_to_cents( isset( $_POST['extra_price'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['extra_price'] ) ) : '0' );
		if ( null === $base_cents || null === $extra_cents ) {
			wp_safe_redirect( admin_url( 'admin.php?page=aperture-project-new&msg=err_invalid' ) );
			exit;
		}

		$staff_id = isset( $_POST['assigned_staff_id'] ) ? absint( $_POST['assigned_staff_id'] ) : 0;
		if ( $staff_id > 0 && ! self::is_staff_user( $staff_id ) ) {
			Security::audit( 'user:' . $uid, 'project.create', 'project:0', 'deny', 'invalid_staff' );
			wp_safe_redirect( admin_url( 'admin.php?page=aperture-project-new&msg=err_invalid' ) );
			exit;
		}

		$now        = Security::utc_now();
		$email_norm = strtolower( trim( $client_email ) );
		$email_hash = hash( 'sha256', $email_norm );

		$client_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE email_hash = %s LIMIT 1',
				Schema::table( 'clients' ),
				$email_hash
			)
		);

		if ( $client_id > 0 ) {
			$wpdb->update(
				Schema::table( 'clients' ),
				array(
					'client_name'  => substr( $client_name, 0, 190 ),
					'client_email' => $email_norm,
				),
				array( 'id' => $client_id ),
				array( '%s', '%s' ),
				array( '%d' )
			);
		} else {
			$inserted = $wpdb->insert(
				Schema::table( 'clients' ),
				array(
					'email_hash'   => $email_hash,
					'client_name'  => substr( $client_name, 0, 190 ),
					'client_email' => $email_norm,
					'erased_at'    => null,
					'created_at'   => $now,
				),
				array( '%s', '%s', '%s', '%s', '%s' )
			);
			if ( 1 !== $inserted ) {
				wp_safe_redirect( admin_url( 'admin.php?page=aperture-project-new&msg=err_invalid' ) );
				exit;
			}
			$client_id = (int) $wpdb->insert_id;
		}

		$inserted = $wpdb->insert(
			Schema::table( 'projects' ),
			array(
				'client_id'           => $client_id,
				'title'               => substr( $title, 0, 190 ),
				'status'              => 'draft',
				'proofing_revision'   => 1,
				'assigned_staff_id'   => $staff_id,
				'currency'            => $currency,
				'base_price_cents'    => $base_cents,
				'included_count'      => isset( $_POST['included_count'] ) ? absint( $_POST['included_count'] ) : 0,
				'extra_price_cents'   => $extra_cents,
				'payment_required'    => ( isset( $_POST['payment_required'] ) && '0' === sanitize_text_field( wp_unslash( (string) $_POST['payment_required'] ) ) ) ? 0 : 1,
				'partial_refund_hold' => 0,
				'require_otp'         => ! empty( $_POST['require_otp'] ) ? 1 : 0,
				'expires_at'          => null,
				'created_at'          => $now,
				'updated_at'          => $now,
			),
			array( '%d', '%s', '%s', '%d', '%d', '%s', '%d', '%d', '%d', '%d', '%d', '%d', '%s', '%s', '%s' )
		);
		if ( 1 !== $inserted ) {
			wp_safe_redirect( admin_url( 'admin.php?page=aperture-project-new&msg=err_invalid' ) );
			exit;
		}

		$project_id = (int) $wpdb->insert_id;
		Security::audit( 'user:' . $uid, 'project.create', 'project:' . $project_id, 'commit', 'created' );

		wp_safe_redirect( admin_url( 'admin.php?page=aperture-projects&project_id=' . $project_id . '&msg=project_created' ) );
		exit;
	}

	/**
	 * Handle update assignment.
	 *
	 * @return never Result.
	 */
	public static function handle_update_assignment(): never {
		self::require_action( 'update_assignment' );
		$project_id = Security::posted_id( 'project_id' );
		Security::require_admin_nonce( wp_verify_nonce( Security::posted_identifier( '_wpnonce' ), 'aperture_update_assignment_' . $project_id ) );
		self::require_project( $project_id );

		$staff_id = isset( $_POST['assigned_staff_id'] ) ? absint( $_POST['assigned_staff_id'] ) : 0;
		if ( $staff_id > 0 && ! self::is_staff_user( $staff_id ) ) {
			Security::audit( 'user:' . get_current_user_id(), 'project.assign', 'project:' . $project_id, 'deny', 'invalid_staff' );
			self::redirect_project( $project_id, 'err_invalid' );
		}

		global $wpdb;
		$wpdb->update(
			Schema::table( 'projects' ),
			array(
				'assigned_staff_id' => $staff_id,
				'updated_at'        => Security::utc_now(),
			),
			array( 'id' => $project_id ),
			array( '%d', '%s' ),
			array( '%d' )
		);
		Security::audit( 'user:' . get_current_user_id(), 'project.assign', 'project:' . $project_id, 'commit', $staff_id > 0 ? 'staff_assigned' : 'staff_unassigned' );

		self::redirect_project( $project_id, 'assignment_updated' );
	}

	/**
	 * Render the same upload option on batch and individual forms.
	 *
	 * @param int  $limit Effective per-file byte limit.
	 * @param bool $proof Whether this uploads proofs.
	 */
	private static function upload_mode( int $limit, bool $proof ): void {
		?>
		<div class="ap-upload-mode">
			<label><input type="checkbox" name="workstation_prepared" value="1"> <?php esc_html_e( 'Workstation-prepared JPEG', 'aperture-core' ); ?></label>
			<p class="description">
				<?php
				/* translators: %s: effective maximum file size. */
				printf( esc_html__( 'Limit per file: %s.', 'aperture-core' ), esc_html( (string) size_format( $limit, 2 ) ) );
				echo ' ';
				echo $proof
					? esc_html__( 'Export sRGB JPEGs with orientation and your watermark baked in. Upload finished JPEGs separately under Match Finals.', 'aperture-core' )
					: esc_html__( 'Upload separately exported sRGB finals with orientation baked in.', 'aperture-core' );
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Keep database details and temporary paths out of queue responses.
	 *
	 * @param string $code Stable upload outcome.
	 */
	private static function upload_error( string $code ): never {
		$message = match ( $code ) {
			'size_limit' => __( 'Export a smaller file. This exceeds the upload limit.', 'aperture-core' ),
			'prepared_jpeg_invalid' => __( 'Re-export as a three-channel sRGB JPEG with orientation baked into the pixels.', 'aperture-core' ),
			'pixel_budget' => __( 'Reduce the image dimensions to fit the studio pixel limit.', 'aperture-core' ),
			'insufficient_memory', 'gd_canvas_failed' => __( 'This image needs more memory than available. Export a smaller copy.', 'aperture-core' ),
			'disallowed_format', 'tiff_unsupported', 'imagick_failed', 'corrupt_image', 'gd_decode_failed' => __( 'Cannot process this image. Try a fresh JPEG or PNG export.', 'aperture-core' ),
			'final_changed' => __( 'This proof has a newer final. Refresh the page and review the match.', 'aperture-core' ),
			'asset_removed' => __( 'This photograph was already removed. Select a new file to upload it again.', 'aperture-core' ),
			'operation_conflict' => __( 'This upload ID already belongs to another file. Check the gallery before selecting a new file.', 'aperture-core' ),
			'commit_uncertain', 'receipt_unavailable', 'ingest_failed' => __( 'Save not confirmed. Check and retry this same file.', 'aperture-core' ),
			'invalid_kind_or_state', 'upload_rolled_back' => __( 'Upload was not saved. Check the project round and permissions.', 'aperture-core' ),
			default => __( 'Upload failed. Check the file and the studio storage settings.', 'aperture-core' ),
		};
		$unknown = in_array( $code, array( 'commit_uncertain', 'receipt_unavailable', 'ingest_failed' ), true );
		Security::send_private_nocache_headers();
		wp_send_json(
			array(
				'status'            => $unknown ? 'uncertain' : 'failed',
				'code'              => $code,
				'message'           => $message,
				'reconciled'        => false,
				'duplicate_warning' => false,
				'duplicate_kind'    => null,
			),
			$unknown ? 503 : ( in_array( $code, array( 'operation_conflict', 'asset_removed', 'final_changed' ), true ) ? 409 : 422 )
		);
	}

	/**
	 * Return only public-facing card fields, never storage keys or hashes.
	 *
	 * @param int  $project_id Authorized project.
	 * @param int  $revision   Nonce-bound round.
	 * @param int  $id         Committed asset ID.
	 * @param bool $reconciled Whether the operation had already committed.
	 */
	private static function uploaded_card( int $project_id, int $revision, int $id, bool $reconciled ): never {
		/**
		 * WordPress connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$table = Schema::table( 'assets' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare only earlier assets of this kind within this project's round.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT a.asset_kind, a.display_label, a.width, a.height, a.byte_size,
				(SELECT MAX(IF(b.sha256_hex = a.sha256_hex, 2, 1)) FROM %i b
				 WHERE b.project_id = a.project_id AND b.asset_kind = a.asset_kind
				 AND b.proofing_revision = a.proofing_revision AND b.id < a.id
				 AND (b.sha256_hex = a.sha256_hex OR b.display_label = a.display_label)) AS duplicate_rank
				FROM %i a WHERE a.project_id = %d AND a.proofing_revision = %d AND a.id = %d',
				$table,
				$table,
				$project_id,
				$revision,
				$id
			)
		);
		if ( ! is_object( $row ) || ! is_string( $row->display_label ?? null ) ) {
			self::upload_error( 'receipt_unavailable' );
		}
		$duplicate = match ( $row->duplicate_rank ?? null ) {
			'2', 2 => 'exact',
			'1', 1 => 'filename',
			default => null,
		};
		Security::send_private_nocache_headers();
		wp_send_json(
			array(
				'status'            => 'uploaded',
				'code'              => $reconciled ? 'verified' : 'created',
				'message'           => $reconciled ? __( 'Uploaded (verified)', 'aperture-core' ) : __( 'Uploaded', 'aperture-core' ),
				'reconciled'        => $reconciled,
				'duplicate_warning' => null !== $duplicate,
				'duplicate_kind'    => $duplicate,
				'asset'             => array(
					'id'          => $id,
					'label'       => $row->display_label,
					'width'       => filter_var( $row->width ?? null, FILTER_VALIDATE_INT ),
					'height'      => filter_var( $row->height ?? null, FILTER_VALIDATE_INT ),
					'byte_size'   => filter_var( $row->byte_size ?? null, FILTER_VALIDATE_INT ),
					'preview_url' => self::preview_url( $project_id, $id ),
				),
			),
			$reconciled ? 200 : 201
		);
	}

	/**
	 * Separate form owners keep a single click independent of checked siblings.
	 *
	 * @param int $id Proof ID, or zero for the inert upload template.
	 */
	private static function proof_controls( int $id ): void {
		?>
		<div class="ap-proof-actions">
			<label><input type="checkbox" form="ap-remove-bulk" name="asset_ids[]" value="<?php echo (int) $id; ?>"> <?php esc_html_e( 'Check for removal', 'aperture-core' ); ?></label>
			<button type="submit" class="button-link-delete" form="ap-remove-one" name="asset_ids[]" value="<?php echo (int) $id; ?>"><?php esc_html_e( 'Remove', 'aperture-core' ); ?></button>
		</div>
		<?php
	}

	/** Remove only unreferenced proofs from the round shown to the owner. */
	public static function handle_delete_assets(): never {
		self::require_action( 'delete_assets' );
		$project_id = Security::posted_id( 'project_id' );
		$revision   = Security::posted_id( 'proofing_revision' );
		Security::require_admin_nonce( wp_verify_nonce( Security::posted_identifier( '_wpnonce' ), 'aperture_delete_assets_' . $project_id . '_' . $revision ) );
		self::require_project( $project_id );
		$input = isset( $_POST['asset_ids'] ) ? wp_unslash( $_POST['asset_ids'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Strict positive integer validation below.
		if ( ! is_array( $input ) || ! $input || count( $input ) > 50 ) {
			Security::deny( 'invalid_request' );
		}
		$ids = array();
		foreach ( $input as $value ) {
			$id = is_string( $value ) ? filter_var( $value, FILTER_VALIDATE_INT ) : false;
			if ( ! is_int( $id ) || $id < 1 || (string) $id !== $value ) {
				Security::deny( 'invalid_request' );
			}
			$ids[ $id ] = $id;
		}

		$files   = array();
		$actor   = 'user:' . get_current_user_id();
		$outcome = Security::transaction(
			static function ( string $token ) use ( $project_id, $revision, $ids, $actor, &$files ): bool {
				/**
				 * WordPress connection.
				 *
				 * @var \wpdb $wpdb
				 */
				global $wpdb;
				$project = self::lock_project( $project_id );
				if ( ! $project || ! Security::is_owner() || ! in_array( $project->status ?? null, array( 'draft', 'proofing' ), true )
					|| ( $project->proofing_revision ?? null ) !== (string) $revision ) {
					return false;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock the same round as approval.
				$approval = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE project_id = %d AND proofing_revision = %d FOR UPDATE', Schema::table( 'approvals' ), $project_id, $revision ) );
				if ( null !== $approval || ! Security::statement_ok() ) {
					return false;
				}
				$protected = self::released_proofs( $project_id );
				if ( null === $protected ) {
					return false;
				}
				$table = Schema::table( 'assets' );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One locked batch. Even a cleared selection or shared storage key protects the proof.
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT a.id, a.original_rel_path, a.derivative_rel_path, r.correlation_id
						FROM %i a LEFT JOIN %i r ON r.subject_ref = CONCAT('asset:', a.id)
							AND r.action_key = 'asset.upload' AND r.outcome = 'commit'
						WHERE a.project_id = %d AND a.proofing_revision = %d AND a.asset_kind = 'proof'
							AND FIND_IN_SET(a.id, %s)
							AND NOT EXISTS (SELECT 1 FROM %i s WHERE s.project_id = a.project_id AND s.asset_id = a.id)
							AND NOT EXISTS (SELECT 1 FROM %i f WHERE f.parent_asset_id = a.id)
							AND NOT EXISTS (SELECT 1 FROM %i b WHERE b.project_id = a.project_id AND b.id <> a.id
								AND (b.original_rel_path = a.original_rel_path OR b.derivative_rel_path = a.derivative_rel_path))
						ORDER BY a.id FOR UPDATE",
						$table,
						Schema::table( 'audit' ),
						$project_id,
						$revision,
						implode( ',', $ids ),
						Schema::table( 'selections' ),
						$table,
						$table
					)
				);
				if ( ! is_array( $rows ) || ! Security::statement_ok() ) {
					return false;
				}
				foreach ( $rows as $row ) {
					$id         = is_object( $row ) ? filter_var( $row->id ?? null, FILTER_VALIDATE_INT ) : false;
					$original   = $row->original_rel_path ?? null;
					$derivative = $row->derivative_rel_path ?? null;
					$operation  = $row->correlation_id ?? null;
					if ( ! is_int( $id ) || ! is_string( $original ) || ! is_string( $derivative ) || isset( $protected[ $id ] ) || isset( $protected[ $derivative ] ) ) {
						continue;
					}
					$pair = Media::pin_proof( $project_id, $original, $derivative );
					if ( null === $pair ) {
						continue;
					}
					$files[] = $pair;
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Never replay deletion outside the locked transaction.
					$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id = %d AND project_id = %d AND @ap_tx_token = %s', $table, $id, $project_id, $token ) ?? '' );
					// Keep the operation searchable after losing the asset-to-project join.
					$subject = is_string( $operation ) ? 'removed:' . $project_id . ':' . $operation : 'project:' . $project_id;
					if ( 1 !== $deleted || ! Security::statement_ok() || ! Security::audit( $actor, 'asset.delete', $subject, 'commit', 'proof_' . $id, $token ) ) {
						return false;
					}
				}
				return $files || Security::audit( $actor, 'asset.delete', 'project:' . $project_id, 'deny', 'protected_proofs', $token );
			}
		);
		$clean   = true;
		foreach ( $files as $pair ) {
			if ( ! Media::finish_proof_removal( $project_id, $pair, Security::COMMITTED === $outcome ) ) {
				$clean = false;
			}
		}
		if ( Security::ROLLED_BACK === $outcome ) {
			Security::deny( 'removal_refused' );
		}
		if ( Security::COMMITTED !== $outcome || ! $clean ) {
			Security::audit( $actor, 'asset.delete', 'project:' . $project_id, 'error', 'cleanup_review' );
			self::redirect_project( $project_id, 'removal_review' );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=aperture-projects&project_id=' . $project_id . '&tab=proofs&msg=proofs_removed&ok=' . count( $files ) . '&fail=' . ( count( $ids ) - count( $files ) ) ) );
		exit;
	}

	/**
	 * Include expired and revoked releases. Unreadable history blocks removal.
	 *
	 * @param int $project_id Locked project.
	 * @return array<int|string,true>|null
	 */
	private static function released_proofs( int $project_id ): ?array {
		/**
		 * WordPress connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read immutable manifests under the project lock.
		$history = $wpdb->get_col( $wpdb->prepare( 'SELECT manifest_json FROM %i WHERE project_id = %d ORDER BY id', Schema::table( 'releases' ), $project_id ) );
		if ( ! Security::statement_ok() ) {
			return null;
		}
		$protected = array();
		foreach ( $history as $json ) {
			$items = is_string( $json ) ? json_decode( $json, true ) : null;
			if ( ! is_array( $items ) || ! array_is_list( $items ) ) {
				return null;
			}
			foreach ( $items as $item ) {
				if ( ! is_array( $item ) || ! is_int( $item['proof_asset_id'] ?? null ) || ! is_int( $item['final_asset_id'] ?? null ) || ! is_string( $item['derivative_rel_path'] ?? null ) ) {
					return null;
				}
				$protected[ $item['proof_asset_id'] ]      = true;
				$protected[ $item['final_asset_id'] ]      = true;
				$protected[ $item['derivative_rel_path'] ] = true;
			}
		}
		return $protected;
	}

	/**
	 * Handle upload assets.
	 *
	 * @return never Result.
	 */
	public static function handle_upload_assets(): never {
		self::require_action( 'upload_assets' );
		$project_id = Security::posted_id( 'project_id' );
		$kind       = Security::posted_identifier( 'asset_kind' );
		$parent_id  = 'final' === $kind ? Security::posted_id( 'parent_asset_id' ) : 0;
		$project    = self::require_project( $project_id );
		$uid        = get_current_user_id();
		$rev        = (int) $project->proofing_revision;
		Security::require_admin_nonce( wp_verify_nonce( Security::posted_identifier( '_wpnonce' ), 'aperture_upload_assets_' . $project_id . '_' . $kind . '_' . $parent_id . '_' . $rev ) );
		$json      = 'json' === Security::posted_identifier( 'response_format' );
		$operation = Security::posted_identifier( 'upload_operation' );
		if ( ( $json && ! preg_match( '/\A[a-f0-9]{16}\z/', $operation ) ) || ( ! $json && '' !== $operation ) ) {
			Security::deny( 'invalid_upload_operation' );
		}
		if ( $json ) {
			// Finish one bounded attempt even when the browser stops waiting.
			ignore_user_abort( true );
			Security::send_private_nocache_headers();
		}
		if ( ! in_array( $kind, array( 'proof', 'final' ), true ) || 'archived' === (string) $project->status ) {
			Security::audit( 'user:' . $uid, 'asset.upload', 'project:' . $project_id, 'deny', 'invalid_kind_or_state' );
			if ( $json ) {
				self::upload_error( 'invalid_kind_or_state' );
			}
			self::redirect_project( $project_id, 'err_invalid' );
		}

		$expected_final = null;
		if ( $json && 'final' === $kind && isset( $_POST['expected_final_id'] ) ) {
			$expected_final = '0' === Security::posted_identifier( 'expected_final_id' ) ? 0 : Security::posted_id( 'expected_final_id' );
		}
		if ( 'final' === $kind ) {
			global $wpdb;
			$parent_ok = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE id = %d AND project_id = %d AND proofing_revision = %d AND asset_kind = %s',
					Schema::table( 'assets' ),
					$parent_id,
					$project_id,
					$rev,
					'proof'
				)
			);
			if ( 1 !== $parent_ok ) {
				Security::deny( 'project_scope_denied' );
			}
		}

		$files = self::normalize_files_array( $_FILES['assets'] ?? null ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- $_FILES is not slashed by WordPress and tmp_name must never be unslashed (owner watch-out W2); entry structure is normalized here and every file is re-validated by Media::ingest_upload() via finfo before use.
		if ( $json && 1 !== count( $files ) ) {
			self::upload_error( 'single_file_required' );
		}
		if ( array() === $files ) {
			self::redirect_project( $project_id, 'err_upload_failed' );
		}

		// Lazily initialize the private storage root through the same
		// supplied helper the settings save uses, so a first upload before
		// any settings save no longer fails on a missing directory. The
		// helper owns all directory/permission logic; nothing is duplicated
		// here. A WP_Error fails the upload closed with the standard flash.
		$storage_root = Security::validate_storage_root( (string) Security::settings()['storage_root'], true );
		if ( is_wp_error( $storage_root ) ) {
			Security::audit( 'user:' . $uid, 'asset.upload', 'project:' . $project_id, 'deny', 'storage_unavailable' );
			if ( $json ) {
				self::upload_error( 'storage_unavailable' );
			}
			self::redirect_project( $project_id, 'err_upload_failed' );
		}

		$ok_count   = 0;
		$fail_codes = array();
		foreach ( $files as $file ) {
			if ( ! $json && (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) === UPLOAD_ERR_NO_FILE ) {
				continue;
			}
			$reconciled = false;
			try {
				$result = Media::ingest_upload( $project_id, $rev, $kind, $file, $parent_id, '', $operation, $reconciled, $expected_final, static fn (): bool => '1' === Security::posted_identifier( 'workstation_prepared' ) );
			} catch ( \Throwable ) {
				$result = new \WP_Error( 'ingest_failed' );
			}
			if ( is_wp_error( $result ) ) {
				$reason       = (string) $result->get_error_code();
				$fail_codes[] = $reason;
				Security::audit( 'user:' . $uid, 'asset.upload', 'project:' . $project_id, 'commit_uncertain' === $reason ? 'error' : 'deny', $reason );
				if ( $json ) {
					self::upload_error( $reason );
				}
			} else {
				if ( $json ) {
					self::uploaded_card( $project_id, $rev, $result, $reconciled );
				}
				++$ok_count;
			}
		}

		$code = array() === $fail_codes ? 'upload_done' : ( $ok_count > 0 ? 'upload_partial' : 'err_upload_failed' );
		if ( 0 === $ok_count && in_array( 'prepared_jpeg_invalid', $fail_codes, true ) ) {
			$code = 'prepared_jpeg_invalid';
		}
		if ( in_array( 'commit_uncertain', $fail_codes, true ) ) {
			$code = 'upload_uncertain';
		}
		$url = 'admin.php?page=aperture-projects&project_id=' . $project_id
			. '&msg=' . $code . '&ok=' . $ok_count . '&fail=' . count( $fail_codes );
		if ( 'final' === $kind ) {
			$url .= '&tab=finals';
		}
		wp_safe_redirect( admin_url( $url ) );
		exit;
	}

	/**
	 * Show invitation expiry and revocation independently of the publish action.
	 *
	 * @param int $project_id Owner-authorized project.
	 */
	private static function invitation_status( int $project_id ): void {
		/**
		 * WordPress database connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Display current grant expiry without fetching bearer data.
		$invite = $wpdb->get_row( $wpdb->prepare( "SELECT id, expires_at FROM %i WHERE project_id = %d AND purpose = 'invite' AND revoked_at IS NULL AND consumed_at IS NULL AND expires_at > %s ORDER BY id DESC LIMIT 1", Schema::table( 'tokens' ), $project_id, Security::utc_now() ) );
		?>
		<?php if ( ! Security::statement_ok() ) : ?>
			<p><?php esc_html_e( 'Invitation status unavailable. Refresh before making changes.', 'aperture-core' ); ?></p>
		<?php elseif ( $invite instanceof \stdClass && is_string( $invite->id ?? null ) && is_string( $invite->expires_at ?? null ) ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="aperture_revoke_invite">
				<input type="hidden" name="project_id" value="<?php echo (int) $project_id; ?>">
				<input type="hidden" name="invite_id" value="<?php echo esc_attr( $invite->id ); ?>">
				<?php wp_nonce_field( 'aperture_revoke_invite_' . $project_id . '_' . $invite->id ); ?>
				<p><strong><?php /* translators: %s: expiration time in UTC. */ printf( esc_html__( 'Invitation active until %s UTC', 'aperture-core' ), esc_html( $invite->expires_at ) ); ?></strong></p>
				<p>
					<button type="submit" class="button"><?php esc_html_e( 'Revoke Invitation', 'aperture-core' ); ?></button>
					<?php esc_html_e( 'Ends proofing access on every device. Paid download links stay active.', 'aperture-core' ); ?>
				</p>
			</form>
		<?php else : ?>
			<p><?php esc_html_e( 'No active invitation.', 'aperture-core' ); ?></p>
		<?php endif; ?>
		<?php
	}

	/** Withdraw project invitations without changing delivery grants or proofing state. */
	public static function handle_revoke_invite(): never {
		self::require_action( 'revoke_invite' );
		$project_id = Security::posted_id( 'project_id' );
		$reviewed   = Security::posted_identifier( 'invite_id' );
		Security::require_admin_nonce( wp_verify_nonce( Security::posted_identifier( '_wpnonce' ), 'aperture_revoke_invite_' . $project_id . '_' . $reviewed ) );
		self::require_project( $project_id );
		$actor   = 'user:' . get_current_user_id();
		$subject = 'project:' . $project_id;
		$result  = Security::transaction(
			static function ( string $token ) use ( $project_id, $reviewed, $actor, $subject ): bool {
				/**
				 * WordPress connection.
				 *
				 * @var \wpdb $wpdb
				 */
				global $wpdb;
				if ( null === self::lock_project( $project_id ) ) {
					return false;
				}
				$now = Security::utc_now();
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Lock live invitations in ID order after the project.
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE project_id = %d AND purpose = 'invite' AND revoked_at IS NULL AND consumed_at IS NULL AND expires_at > %s ORDER BY id ASC FOR UPDATE", Schema::table( 'tokens' ), $project_id, $now ) );
				// A stale tab must never revoke a newer invitation.
				if ( ! Security::statement_ok() || ! $ids || end( $ids ) !== $reviewed ) {
					return false;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Restrict the write to this locked grant set and database session.
				$changed = $wpdb->query( $wpdb->prepare( "UPDATE %i SET revoked_at = %s WHERE project_id = %d AND purpose = 'invite' AND id <= %d AND revoked_at IS NULL AND consumed_at IS NULL AND expires_at > %s AND @ap_tx_token = %s", Schema::table( 'tokens' ), $now, $project_id, $reviewed, $now, $token ) ?? '' );
				return count( $ids ) === $changed && Security::statement_ok()
					&& Security::audit( $actor, 'invite.revoke', $subject, 'commit', 'invitation_revoked', $token );
			}
		);
		if ( Security::COMMITTED !== $result ) {
			$unknown = Security::UNCERTAIN === $result;
			Security::audit( $actor, 'invite.revoke', $subject, $unknown ? 'error' : 'deny', $unknown ? 'commit_uncertain' : 'revocation_failed' );
			self::redirect_project( $project_id, 'invite_review' );
		}
		self::redirect_project( $project_id, 'invite_revoked' );
	}

	/**
	 * Handle publish invite.
	 *
	 * @return never Result.
	 */
	public static function handle_publish_invite(): never {
		self::require_action( 'publish_invite' );
		$project_id = Security::posted_id( 'project_id' );
		Security::require_admin_nonce( wp_verify_nonce( Security::posted_identifier( '_wpnonce' ), 'aperture_publish_invite_' . $project_id ) );
		$project = self::require_project( $project_id );

		global $wpdb;
		$uid = get_current_user_id();
		$rev = (int) $project->proofing_revision;

		if ( 'archived' === (string) $project->status ) {
			Security::audit( 'user:' . $uid, 'invite.publish', 'project:' . $project_id, 'deny', 'archived' );
			self::redirect_project( $project_id, 'err_blocked' );
		}

		$approval = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE project_id = %d AND proofing_revision = %d',
				Schema::table( 'approvals' ),
				$project_id,
				$rev
			)
		);
		if ( $approval ) {
			Security::audit( 'user:' . $uid, 'invite.publish', 'project:' . $project_id, 'deny', 'round_already_approved' );
			self::redirect_project( $project_id, 'err_blocked' );
		}

		$proof_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE project_id = %d AND asset_kind = %s AND proofing_revision = %d',
				Schema::table( 'assets' ),
				$project_id,
				'proof',
				$rev
			)
		);
		if ( $proof_count < 1 ) {
			Security::audit( 'user:' . $uid, 'invite.publish', 'project:' . $project_id, 'deny', 'no_proofs' );
			self::redirect_project( $project_id, 'err_blocked' );
		}

		// A fresh invitation replaces every earlier unconsumed invitation for this project.
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET revoked_at = %s WHERE project_id = %d AND purpose = %s AND consumed_at IS NULL AND revoked_at IS NULL',
				Schema::table( 'tokens' ),
				Security::utc_now(),
				$project_id,
				'invite'
			)
		);

		$settings  = Security::settings();
		$raw_token = bin2hex( random_bytes( 32 ) );
		$now_ts    = time();
		$expires   = gmdate( 'Y-m-d H:i:s', $now_ts + max( 1, (int) $settings['invite_days'] ) * DAY_IN_SECONDS );

		$inserted = $wpdb->insert(
			Schema::table( 'tokens' ),
			array(
				'project_id'    => $project_id,
				'client_id'     => (int) $project->client_id,
				'purpose'       => 'invite',
				'token_hash'    => hash( 'sha256', $raw_token ),
				'csrf_hash'     => null,
				'otp_verified'  => 1 === (int) $project->require_otp ? 0 : 1,
				'attempt_count' => 0,
				'expires_at'    => $expires,
				'consumed_at'   => null,
				'revoked_at'    => null,
				'created_at'    => Security::utc_now(),
			),
			array( '%d', '%d', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s' )
		);
		if ( 1 !== $inserted ) {
			Security::audit( 'user:' . $uid, 'invite.publish', 'project:' . $project_id, 'deny', 'token_insert_failed' );
			self::redirect_project( $project_id, 'err_blocked' );
		}

		if ( 'draft' === (string) $project->status ) {
			$wpdb->update(
				Schema::table( 'projects' ),
				array(
					'status'     => 'proofing',
					'updated_at' => Security::utc_now(),
				),
				array( 'id' => $project_id ),
				array( '%s', '%s' ),
				array( '%d' )
			);
		}

		$portal_url = add_query_arg(
			array(
				'aperture' => 'portal',
				'token'    => $raw_token,
			),
			Security::private_home_url()
		);

		$client = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT client_name, client_email FROM %i WHERE id = %d',
				Schema::table( 'clients' ),
				(int) $project->client_id
			)
		);
		if ( $client && is_email( (string) $client->client_email ) ) {
			$subject = sprintf( '%s — your photo proofs are ready', (string) $settings['studio_name'] );
			$body    = sprintf(
				"Hello %s,\n\nYour proofs are ready to review. Open your private gallery here:\n\n%s\n\nThis link is personal to you and expires in %d day(s). Loading the link does not use it up — choose Continue on the page to enter.\n\n— %s",
				(string) $client->client_name,
				$portal_url,
				max( 1, (int) $settings['invite_days'] ),
				(string) $settings['studio_name']
			);
			wp_mail( (string) $client->client_email, $subject, $body );
		}

		Security::audit( 'user:' . $uid, 'invite.publish', 'project:' . $project_id, 'commit', 'invite_issued_rev_' . $rev );
		self::present_link( $project_id, $portal_url, 'proofs' );
	}

	/**
	 * Handle reopen proofing.
	 *
	 * @return never Result.
	 */
	public static function handle_reopen_proofing(): never {
		self::require_action( 'reopen_proofing' );
		$project_id = Security::posted_id( 'project_id' );
		$rev        = Security::posted_identifier( 'proofing_revision' );
		Security::require_admin_nonce( wp_verify_nonce( Security::posted_identifier( '_wpnonce' ), 'aperture_reopen_proofing_' . $project_id . '_' . $rev ) );
		self::require_project( $project_id );
		$uid    = get_current_user_id();
		$result = Security::transaction(
			static function ( string $token ) use ( $project_id, $rev, $uid ): bool {
				/**
				 * WordPress connection.
				 *
				 * @var \wpdb $wpdb
				 */
				global $wpdb;
				$state = self::lock_financial_state( $project_id );
				if ( ! $state || ! $state['approval_id'] || ( $state['project']->proofing_revision ?? null ) !== $rev
					|| null === self::lock_delivery( $project_id ) || ! self::retire_delivery( $project_id, $token, true ) ) {
					return false;
				}
				$updated = $wpdb->query(
					$wpdb->prepare(
						"UPDATE %i SET proofing_revision = proofing_revision + 1, status = 'proofing', updated_at = %s
						WHERE id = %d AND proofing_revision = %d AND @ap_tx_token = %s",
						Schema::table( 'projects' ),
						Security::utc_now(),
						$project_id,
						$rev,
						$token
					) ?? ''
				);
				return 1 === $updated && Security::statement_ok()
					&& Security::audit( 'user:' . $uid, 'proofing.reopen', 'project:' . $project_id, 'commit', 'reopened_from_rev_' . $rev, $token );
			}
		);
		if ( Security::COMMITTED !== $result ) {
			self::delivery_failure( $project_id, 'proofing.reopen', $result, 'no_approval_to_reopen' );
		}
		self::redirect_project( $project_id, 'proofing_reopened' );
	}

	/**
	 * Handle record payment.
	 *
	 * @return never Result.
	 */
	public static function handle_record_payment(): never {
		self::require_action( 'record_payment' );
		$project_id = Security::posted_id( 'project_id' );
		$operation  = Security::posted_identifier( 'payment_operation' );
		Security::require_admin_nonce( wp_verify_nonce( Security::posted_identifier( '_wpnonce' ), 'aperture_record_payment_' . $project_id . '_' . $operation ) );
		Security::bind_payment_operation( $operation );
		$project = self::require_project( $project_id );

		$uid = get_current_user_id();

		$entry_type = isset( $_POST['entry_type'] ) && is_string( $_POST['entry_type'] ) ? sanitize_text_field( wp_unslash( $_POST['entry_type'] ) ) : '';
		if ( ! in_array( $entry_type, array( 'payment', 'refund_full', 'refund_partial' ), true ) ) {
			Security::audit( 'user:' . $uid, 'payment.record', 'project:' . $project_id, 'deny', 'invalid_entry_type' );
			self::redirect_project( $project_id, 'err_invalid', 'payments' );
		}

		$amount_cents = self::parse_money_to_cents( isset( $_POST['amount'] ) && is_string( $_POST['amount'] ) ? sanitize_text_field( wp_unslash( $_POST['amount'] ) ) : '' );
		$currency     = isset( $_POST['currency'] ) && is_string( $_POST['currency'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_POST['currency'] ) ) ) : '';
		$reason       = isset( $_POST['reason'] ) && is_string( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( $_POST['reason'] ) ) : '';
		$date_raw     = isset( $_POST['payment_date'] ) && is_string( $_POST['payment_date'] ) ? sanitize_text_field( wp_unslash( $_POST['payment_date'] ) ) : '';
		$date_obj     = preg_match( '/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $date_raw ) ? \DateTimeImmutable::createFromFormat( 'Y-m-d', $date_raw ) : false;

		if (
			null === $amount_cents || $amount_cents <= 0
			|| $currency !== (string) $project->currency
			|| '' === $reason
			|| false === $date_obj || $date_obj->format( 'Y-m-d' ) !== $date_raw
		) {
			Security::audit( 'user:' . $uid, 'payment.record', 'project:' . $project_id, 'deny', 'invalid_entry_fields' );
			self::redirect_project( $project_id, 'err_invalid', 'payments' );
		}

		$failure = 'financial_state_invalid';
		$result  = Security::transaction(
			static function ( string $token ) use ( $project_id, $uid, $entry_type, $amount_cents, $currency, $date_raw, $reason, &$failure ): bool {
				/**
				 * WordPress connection.
				 *
				 * @var \wpdb $wpdb
				 */
				global $wpdb;
				$state = self::lock_financial_state( $project_id );
				if ( null === $state || $currency !== $state['currency'] ) {
					return false;
				}
				$subject = 'project:' . $project_id;
				$prior   = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT id FROM %i WHERE subject_ref = %s AND action_key = 'payment.record' AND outcome = 'commit' AND correlation_id = %s LIMIT 1",
						Schema::table( 'audit' ),
						$subject,
						Security::correlation_id()
					)
				);
				if ( ! Security::statement_ok() ) {
					return false;
				}
				if ( null !== $prior ) {
					$failure = 'payment_replay';
					return false;
				}
				if ( 'payment' !== $entry_type && $amount_cents > $state['paid_cents'] ) {
					$failure = 'refund_exceeds_balance';
					return false;
				}
				if ( 'payment' === $entry_type && $amount_cents > PHP_INT_MAX - $state['paid_cents'] ) {
					return false;
				}
				$failure  = 'payment_write_failed';
				$inserted = $wpdb->query(
					$wpdb->prepare(
						'INSERT INTO %i (project_id, entry_type, amount_cents, currency, payment_date, reason, recorded_by, created_at)
						SELECT %d, %s, %d, %s, %s, %s, %d, %s FROM DUAL WHERE @ap_tx_token = %s',
						Schema::table( 'payments' ),
						$project_id,
						$entry_type,
						$amount_cents,
						$currency,
						$date_raw,
						substr( $reason, 0, 255 ),
						$uid,
						Security::utc_now(),
						$token
					) ?? ''
				);
				if ( 1 !== $inserted || ! Security::statement_ok() ) {
					return false;
				}
				if ( 'refund_partial' === $entry_type && ! $state['partial_refund_hold'] ) {
					$held = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET partial_refund_hold = 1, updated_at = %s WHERE id = %d AND partial_refund_hold = 0 AND @ap_tx_token = %s', Schema::table( 'projects' ), Security::utc_now(), $project_id, $token ) ?? '' );
					if ( 1 !== $held || ! Security::statement_ok() ) {
						return false;
					}
				}
				if ( 'refund_full' === $entry_type && ( null === self::lock_delivery( $project_id ) || ! self::retire_delivery( $project_id, $token ) ) ) {
					return false;
				}
				return Security::audit( 'user:' . $uid, 'payment.record', $subject, 'commit', 'entry_' . $entry_type, $token );
			}
		);
		self::finish_financial_action( $result, $project_id, 'payment.record', $failure, 'payment_recorded' );
	}

	/**
	 * Lock children after the project, always releases before tokens.
	 *
	 * @param int $project_id Locked project.
	 * @return list<\stdClass>|null Current releases in ID order, or null on failure.
	 */
	private static function lock_delivery( int $project_id ): ?array {
		/**
		 * WordPress connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Acquire release rows before token rows.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, approval_id, proofing_revision, zip_rel_path, revoked_at, expires_at, download_count, max_downloads FROM %i WHERE project_id = %d ORDER BY id ASC FOR UPDATE', Schema::table( 'releases' ), $project_id ) );
		if ( ! is_array( $rows ) || ! Security::statement_ok() ) {
			return null;
		}
		$releases = array();
		foreach ( $rows as $row ) {
			if ( ! $row instanceof \stdClass ) {
				return null;
			}
			$releases[] = $row;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Serialize grant replacement after release locks.
		$locked = $wpdb->query( $wpdb->prepare( 'SELECT id FROM %i WHERE project_id = %d ORDER BY id ASC FOR UPDATE', Schema::table( 'tokens' ), $project_id ) ?? '' );
		return false !== $locked && Security::statement_ok() ? $releases : null;
	}

	/**
	 * Retire delivery under existing child locks.
	 *
	 * @param int    $project_id Locked project.
	 * @param string $token      Transaction guard.
	 * @param bool   $reopen     Also revoke proofing credentials.
	 */
	private static function retire_delivery( int $project_id, string $token, bool $reopen = false ): bool {
		/**
		 * WordPress connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$now = Security::utc_now();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Revoke remaining releases on the guarded session.
		$releases = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET revoked_at = %s WHERE project_id = %d AND revoked_at IS NULL AND @ap_tx_token = %s', Schema::table( 'releases' ), $now, $project_id, $token ) ?? '' );
		if ( false === $releases || ! Security::statement_ok() ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reopening retires all grants while delivery changes retire download grants only.
		$grants = $wpdb->query( $wpdb->prepare( "UPDATE %i SET revoked_at = %s WHERE project_id = %d AND (purpose = 'download' OR %d = 1) AND revoked_at IS NULL AND consumed_at IS NULL AND @ap_tx_token = %s", Schema::table( 'tokens' ), $now, $project_id, (int) $reopen, $token ) ?? '' );
		if ( false === $grants || ! Security::statement_ok() ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Guard the released-to-approved transition on the same session.
		$status = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'approved', updated_at = %s WHERE id = %d AND status = 'released' AND @ap_tx_token = %s", Schema::table( 'projects' ), $now, $project_id, $token ) ?? '' );
		return false !== $status && Security::statement_ok();
	}

	/** Clear only the ledger version the owner reviewed. */
	public static function handle_clear_hold(): never {
		self::require_action( 'clear_hold' );
		$project_id = Security::posted_id( 'project_id' );
		$watermark  = Security::posted_identifier( 'reviewed_payment_id' );
		Security::require_admin_nonce( wp_verify_nonce( Security::posted_identifier( '_wpnonce' ), 'aperture_clear_hold_' . $project_id . '_' . $watermark ) );
		$reviewed = Security::posted_id( 'reviewed_payment_id' );
		self::require_project( $project_id );

		$uid     = get_current_user_id();
		$failure = 'stale_financial_state';
		$result  = Security::transaction(
			static function ( string $token ) use ( $project_id, $reviewed, $uid, &$failure ): bool {
				/**
				 * WordPress connection.
				 *
				 * @var \wpdb $wpdb
				 */
				global $wpdb;
				$state = self::lock_financial_state( $project_id );
				if ( null === $state || ! $state['partial_refund_hold'] || $reviewed !== $state['latest_payment_id'] ) {
					return false;
				}
				$failure = 'hold_write_failed';
				$cleared = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET partial_refund_hold = 0, updated_at = %s WHERE id = %d AND partial_refund_hold = 1 AND @ap_tx_token = %s', Schema::table( 'projects' ), Security::utc_now(), $project_id, $token ) ?? '' );
				return 1 === $cleared && Security::statement_ok()
					&& Security::audit( 'user:' . $uid, 'payment.clear_hold', 'project:' . $project_id, 'commit', 'partial_refund_hold_cleared', $token );
			}
		);
		self::finish_financial_action( $result, $project_id, 'payment.clear_hold', $failure, 'hold_cleared' );
	}

	/**
	 * Report failures only after the financial transaction has ended.
	 *
	 * @param string $result     Transaction outcome.
	 * @param int    $project_id Authorized project.
	 * @param string $action     Audit action.
	 * @param string $failure    Denial reason.
	 * @param string $success    Success notice.
	 */
	private static function finish_financial_action( string $result, int $project_id, string $action, string $failure, string $success ): never {
		if ( Security::COMMITTED === $result ) {
			self::redirect_project( $project_id, $success, 'payments' );
		}
		$unknown = Security::UNCERTAIN === $result;
		Security::audit( 'user:' . get_current_user_id(), $action, 'project:' . $project_id, $unknown ? 'error' : 'deny', $unknown ? 'commit_uncertain' : $failure );
		self::redirect_project( $project_id, $unknown ? 'payment_uncertain' : 'payment_conflict', 'payments' );
	}

	/** Record owner fulfillment for the current approved round. */
	public static function handle_fulfill_manually(): never {
		self::require_action( 'fulfill_manually' );
		$project_id  = Security::posted_id( 'project_id' );
		$approval_id = Security::posted_id( 'approval_id' );
		Security::require_admin_nonce( wp_verify_nonce( Security::posted_identifier( '_wpnonce' ), 'aperture_fulfill_manually_' . $project_id . '_' . $approval_id ) );
		self::require_project( $project_id, true );
		$owner = get_current_user_id();
		$job   = null;

		$result = Security::transaction(
			static function ( string $token ) use ( $project_id, $approval_id, $owner, &$job ): bool {
				/**
				 * WordPress connection.
				 *
				 * @var \wpdb $wpdb
				 */
				global $wpdb;
				$state = self::lock_financial_state( $project_id );
				if ( null === $state || ! $state['is_release_eligible'] || $approval_id !== $state['approval_id']
					|| null === $state['approval'] || 'approved' !== ( $state['project']->status ?? null )
					|| ! Security::is_owner( $owner ) || ! Security::can_deliver_project( $state['project'], $owner ) ) {
					return false;
				}

				$revision = filter_var( $state['project']->proofing_revision ?? null, FILTER_VALIDATE_INT );
				$releases = self::lock_delivery( $project_id );
				if ( ! is_int( $revision ) || $revision < 1 || null === $releases ) {
					return false;
				}
				foreach ( $releases as $release ) {
					if ( ( $release->proofing_revision ?? null ) === (string) $revision ) {
						return false;
					}
				}
				if ( false !== self::manual_receipt( $approval_id ) || array() === self::manual_work_list( $project_id, $revision, $state['approval'] ) ) {
					return false;
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Guard the one-way transition on the locked connection.
				$updated = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'released', updated_at = %s WHERE id = %d AND proofing_revision = %d AND status = 'approved' AND @ap_tx_token = %s", Schema::table( 'projects' ), Security::utc_now(), $project_id, $revision, $token ) ?? '' );
				if ( 1 !== $updated || ! Security::statement_ok()
					|| ! Security::audit( 'user:' . $owner, 'release.manual_fulfillment', 'approval_' . $approval_id, 'commit', 'manual_requested', $token ) ) {
					return false;
				}
				$job = array(
					'state'    => $state,
					'revision' => $revision,
					'approval' => $state['approval'],
				);
				return true;
			}
		);
		if ( Security::COMMITTED !== $result || null === $job ) {
			self::delivery_failure( $project_id, 'release.manual_fulfillment', $result, 'manual_conflict' );
		}

		$sent = self::mail_manual_work_list( $project_id, $owner, $job['revision'], $job['approval'], $job['state'] );
		self::redirect_project( $project_id, $sent ? 'manual_requested' : 'manual_mail_failed', 'release' );
	}

	/**
	 * Read the commit receipt for the globally unique approval.
	 *
	 * @param int $approval_id Current approval.
	 * @return bool|null Null indicates a read failure.
	 */
	private static function manual_receipt( int $approval_id ): ?bool {
		/**
		 * WordPress connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check the durable receipt under the project lock or while rendering the current approval.
		$id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE subject_ref = %s AND action_key = 'release.manual_fulfillment' AND outcome = 'commit' LIMIT 1", Schema::table( 'audit' ), 'approval_' . $approval_id ) );
		return Security::statement_ok() ? null !== $id : null;
	}

	/**
	 * Resolve the frozen selection in snapshot order and read current comments.
	 *
	 * @param int    $project_id Authorized project.
	 * @param int    $revision   Approval round.
	 * @param object $approval   Current approval.
	 * @return array<int, array{label:string, comment:string}> Indexed by approved proof ID.
	 */
	private static function manual_work_list( int $project_id, int $revision, object $approval ): array {
		/**
		 * WordPress connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$ids = self::approved_proof_ids( $approval );
		if ( array() === $ids ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Scope the proof and comment to the same project and round.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.id, a.display_label, s.client_comment FROM %i a LEFT JOIN %i s
				ON s.asset_id = a.id AND s.project_id = a.project_id AND s.proofing_revision = a.proofing_revision
				WHERE a.project_id = %d AND a.proofing_revision = %d AND a.asset_kind = 'proof'",
				Schema::table( 'assets' ),
				Schema::table( 'selections' ),
				$project_id,
				$revision
			)
		);
		if ( ! is_array( $rows ) || ! Security::statement_ok() ) {
			return array();
		}
		$proofs = array();
		foreach ( $rows as $row ) {
			if ( $row instanceof \stdClass && is_string( $row->id ) && is_string( $row->display_label ) ) {
				$proofs[ (int) $row->id ] = array(
					'label'   => $row->display_label,
					'comment' => is_string( $row->client_comment ) ? $row->client_comment : '',
				);
			}
		}
		$list = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $proofs[ $id ] ) ) {
				return array();
			}
			$list[ $id ] = $proofs[ $id ];
		}
		return $list;
	}

	/**
	 * Display the durable work list with duplicate stems identified by proof ID.
	 *
	 * @param array<int, array{label:string, comment:string}> $items Approved rows.
	 */
	private static function render_manual_work_list( array $items ): void {
		?>
		<h3><?php esc_html_e( 'Manual fulfillment requested', 'aperture-core' ); ?></h3>
		<?php if ( array() === $items ) : ?>
			<p><?php esc_html_e( 'The approved work list is unavailable. Review the approval before packaging.', 'aperture-core' ); ?></p>
			<?php return; ?>
		<?php endif; ?>
		<?php
		$stems = array();
		foreach ( $items as $id => $item ) {
			$stems[ $id ] = pathinfo( $item['label'], PATHINFO_FILENAME );
		}
		$duplicates = array_count_values( array_map( 'strtolower', $stems ) );
		?>
		<p><?php /* translators: %d: number of approved photographs. */ printf( esc_html( _n( '%d approved photo', '%d approved photos', count( $items ), 'aperture-core' ) ), count( $items ) ); ?></p>
		<table class="widefat striped">
			<thead><tr><th scope="col"><?php esc_html_e( 'Proof ID', 'aperture-core' ); ?></th><th scope="col"><?php esc_html_e( 'Approved filename', 'aperture-core' ); ?></th><th scope="col"><?php esc_html_e( 'Client comment', 'aperture-core' ); ?></th></tr></thead>
			<tbody>
				<?php foreach ( $items as $id => $item ) : ?>
					<tr>
						<td><?php echo (int) $id; ?></td>
						<td>
							<?php echo esc_html( $item['label'] ); ?>
							<?php if ( $duplicates[ strtolower( $stems[ $id ] ) ] > 1 ) : ?>
								<strong><?php esc_html_e( 'Duplicate stem. Match by proof ID.', 'aperture-core' ); ?></strong>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( $item['comment'] ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p><label for="ap-lightroom-list"><?php esc_html_e( 'Lightroom filename search list', 'aperture-core' ); ?></label></p>
		<textarea class="large-text" id="ap-lightroom-list" rows="3" readonly><?php echo esc_textarea( implode( ', ', $stems ) ); ?></textarea>
		<?php
	}

	/**
	 * Send a plain-text work list after a confirmed commit.
	 *
	 * @param int    $project_id Authorized project.
	 * @param int    $owner      Designated owner.
	 * @param int    $revision   Approved round.
	 * @param object $approval   Confirmed approval.
	 * @param array  $state      Committed financial state.
	 * @phpstan-param FinancialState $state
	 */
	private static function mail_manual_work_list( int $project_id, int $owner, int $revision, object $approval, array $state ): bool {
		$user  = get_userdata( $owner );
		$items = self::manual_work_list( $project_id, $revision, $approval );
		if ( ! $user || ! Security::is_owner( $owner ) || ! is_email( $user->user_email ) || array() === $items ) {
			return false;
		}
		$title = $state['project']->title ?? '';
		$body  = implode(
			"\n",
			array(
				/* translators: 1: project ID, 2: project title. */
				sprintf( __( 'Project #%1$d — %2$s', 'aperture-core' ), $project_id, is_string( $title ) ? wp_strip_all_tags( $title, true ) : '' ),
				/* translators: %s: studio client reference. */
				sprintf( __( 'Client reference #%s', 'aperture-core' ), is_string( $state['project']->client_id ?? null ) ? $state['project']->client_id : '' ),
				/* translators: 1: proofing round, 2: photo count. */
				sprintf( __( 'Round %1$d · %2$d approved photos', 'aperture-core' ), $revision, count( $items ) ),
				/* translators: %s: payment status. */
				sprintf( __( 'Payment: %s', 'aperture-core' ), $state['payment_required'] ? __( 'Paid', 'aperture-core' ) : __( 'No payment required', 'aperture-core' ) ),
			)
		) . "\n\n";
		foreach ( $items as $id => $item ) {
			$body .= '#' . $id . ' ' . $item['label'] . "\n";
			if ( '' !== $item['comment'] ) {
				$body .= wp_strip_all_tags( $item['comment'] ) . "\n";
			}
		}
		$body .= "\n" . admin_url( 'admin.php?page=aperture-projects&project_id=' . $project_id . '&tab=release' );
		/* translators: %d: project ID. */
		$subject = sprintf( __( 'Aperture Studio manual fulfillment for project #%d', 'aperture-core' ), $project_id );
		try {
			return wp_mail( $user->user_email, $subject, $body );
		} catch ( \Throwable ) {
			return false;
		}
	}

	/**
	 * Handle release project.
	 *
	 * @return never Result.
	 */
	public static function handle_release_project(): never {
		self::require_action( 'release_project' );
		$project_id = Security::posted_id( 'project_id' );
		$plan_hash  = Security::posted_identifier( 'plan_hash' );
		Security::require_admin_nonce( wp_verify_nonce( Security::posted_identifier( '_wpnonce' ), 'aperture_release_project_' . $project_id . '_' . $plan_hash ) );
		$project = self::require_project( $project_id, true );

		$uid    = get_current_user_id();
		$result = self::create_release( $project, $uid, $plan_hash );
		if ( is_string( $result ) ) {
			self::delivery_failure( $project_id, 'release.create', $result, $result );
		}
		self::present_link( $project_id, $result['url'], 'release' );
	}

	/**
	 * Handle manage release.
	 *
	 * @return never Result.
	 */
	public static function handle_manage_release(): never {
		self::require_action( 'manage_release' );
		$project_id = Security::posted_id( 'project_id' );
		$release_id = Security::posted_id( 'release_id' );
		$op         = Security::posted_identifier( 'op' );
		if ( ! in_array( $op, array( 'extend', 'revoke', 'restore' ), true ) || ( 'restore' === $op && ! Security::is_owner() ) ) {
			Security::deny( 'capability_denied' );
		}
		$plan_hash = 'restore' === $op ? Security::posted_identifier( 'plan_hash' ) : '';
		Security::require_admin_nonce( wp_verify_nonce( Security::posted_identifier( '_wpnonce' ), 'aperture_manage_release_' . $project_id . '_' . $release_id . '_' . $op . ( 'restore' === $op ? '_' . $plan_hash : '' ) ) );
		$project = self::require_project( $project_id, true );

		/**
		 * WordPress connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$uid = get_current_user_id();

		$revision = filter_var( $project->proofing_revision ?? null, FILTER_VALIDATE_INT );
		if ( ! is_int( $revision ) || 1 > $revision ) {
			Security::deny( 'project_scope_denied' );
		}
		$release = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d AND project_id = %d AND proofing_revision = %d',
				Schema::table( 'releases' ),
				$release_id,
				$project_id,
				$revision
			)
		);
		if ( null === $release ) {
			Security::deny( 'project_scope_denied' );
		}

		if ( 'restore' !== $op ) {
			$days   = self::bounded_int( isset( $_POST['extend_days'] ) && is_scalar( $_POST['extend_days'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['extend_days'] ) ) : null, 1, 90, (int) Security::settings()['release_days'] );
			$result = Security::transaction(
				static function ( string $token ) use ( $project_id, $revision, $release_id, $op, $days, $uid, $release ): bool {
					$state  = 'extend' === $op ? self::lock_financial_state( $project_id ) : null;
					$parent = 'extend' === $op ? ( $state['project'] ?? null ) : self::lock_project( $project_id );
					if ( ! $parent || ! Security::can_deliver_project( $parent, $uid ) || ( $parent->proofing_revision ?? null ) !== (string) $revision ) {
						return false;
					}
					$rows = self::lock_delivery( $project_id );
					$last = $rows ? end( $rows ) : null;
					if ( ! $last instanceof \stdClass || ( $last->id ?? null ) !== (string) $release_id
						|| ( $last->proofing_revision ?? null ) !== (string) $revision || null !== $last->revoked_at ) {
						return false;
					}
					if ( 'extend' === $op ) {
						$zip = $last->zip_rel_path ?? null;
						if ( ! $state || ! $state['is_release_eligible'] || ( $last->approval_id ?? null ) !== (string) $state['approval_id']
							|| ! is_string( $zip ) || null === Media::open_private_file( $project_id, 'archives', $zip )
							|| ( $release->expires_at ?? null ) !== ( $last->expires_at ?? null )
							|| ! self::extend_delivery( $project_id, $release_id, $last, $days, $token ) ) {
							return false;
						}
					} elseif ( ! self::retire_delivery( $project_id, $token ) ) {
						return false;
					}
					return Security::audit( 'user:' . $uid, 'release.manage', 'project:' . $project_id, 'commit', 'extend' === $op ? 'release_extended' : 'release_revoked', $token );
				}
			);
			if ( Security::COMMITTED !== $result ) {
				self::delivery_failure( $project_id, 'release.manage', $result, $op . '_blocked' );
			}
			self::redirect_project( $project_id, 'extend' === $op ? 'release_extended' : 'release_revoked', 'release' );
		}

		$result = self::create_release( $project, $uid, $plan_hash, $release_id );
		if ( is_string( $result ) ) {
			self::delivery_failure( $project_id, 'release.manage', $result, 'restore_' . $result );
		}
		self::present_link( $project_id, $result['url'], 'release' );
	}

	/**
	 * Extend the current release and its sole outstanding grant together.
	 *
	 * @param int       $project_id Locked project.
	 * @param int       $release_id Target release.
	 * @param \stdClass $row        Locked release.
	 * @param int       $days       Requested days.
	 * @param string    $token      Session guard.
	 */
	private static function extend_delivery( int $project_id, int $release_id, \stdClass $row, int $days, string $token ): bool {
		/**
		 * WordPress connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$old = $row->expires_at ?? null;
		if ( ! is_string( $old ) || 'active' !== Security::release_status( $row ) ) {
			return false;
		}
		$expiry = gmdate( 'Y-m-d H:i:s', (int) strtotime( $old ) + $days * 86400 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Check active expiry and session in the write.
		$changed = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET expires_at = %s WHERE id = %d AND project_id = %d AND revoked_at IS NULL AND expires_at = %s AND download_count < max_downloads AND @ap_tx_token = %s', Schema::table( 'releases' ), $expiry, $release_id, $project_id, $old, $token ) ?? '' );
		if ( 1 !== $changed || ! Security::statement_ok() ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Require the matching outstanding grant on this connection.
		$changed = $wpdb->query( $wpdb->prepare( "UPDATE %i SET expires_at = %s WHERE project_id = %d AND purpose = 'download' AND consumed_at IS NULL AND revoked_at IS NULL AND expires_at = %s AND @ap_tx_token = %s", Schema::table( 'tokens' ), $expiry, $project_id, $old, $token ) ?? '' );
		return 1 === $changed && Security::statement_ok();
	}

	/**
	 * Record failures after rollback without presenting a bearer URL.
	 *
	 * @param int    $id     Project ID.
	 * @param string $action Audit action.
	 * @param string $result Transaction outcome.
	 * @param string $reason Fixed diagnostic.
	 */
	private static function delivery_failure( int $id, string $action, string $result, string $reason ): never {
		$unknown = Security::UNCERTAIN === $result;
		Security::audit( 'user:' . get_current_user_id(), $action, 'project:' . $id, $unknown ? 'error' : 'deny', $unknown ? 'commit_uncertain' : $reason );
		$notice = match ( $result ) {
			Security::UNCERTAIN => 'delivery_uncertain',
			'release_plan_stale', 'zip_disk_space', 'zip_budget_exceeded' => $result,
			default => 'err_blocked',
		};
		self::redirect_project( $id, $notice, 'proofing.reopen' === $action ? 'proofs' : 'release' );
	}

	/**
	 * Re-check every release blocker at commit time and, when clear, build the
	 * manifest-bound ZIP and insert the release plus a hashed download token.
	 *
	 * @param object $project Project.
	 * @param int    $uid Uid.
	 * @param string $plan_hash Reviewed delivery bound to the nonce.
	 * @param int    $restore_id Owner-authorized revoked release, or zero for ordinary creation.
	 * @return array{url:string}|string Private URL on success, blocker reason code on failure.
	 */
	private static function create_release( object $project, int $uid, string $plan_hash, int $restore_id = 0 ): array|string {
		/**
		 * WordPress connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;

		$project_id = (int) $project->id;
		$rev        = (int) $project->proofing_revision;

		if ( 'archived' === (string) $project->status ) {
			return 'archived';
		}
		if ( 1 === (int) $project->partial_refund_hold ) {
			return 'partial_refund_hold';
		}

		$approval = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE project_id = %d AND proofing_revision = %d',
				Schema::table( 'approvals' ),
				$project_id,
				$rev
			)
		);
		if ( ! is_object( $approval ) ) {
			return 'no_approval';
		}

		$financial = self::compute_financial_state( $project, $approval );
		if ( null === $financial || ! $financial['is_release_eligible'] || null === $financial['approval_id']
			|| false !== self::manual_receipt( $financial['approval_id'] ) ) {
			return 'balance_outstanding';
		}

		// An old create form must never act as a restoration grant. A revoked
		// result names the revoked release which only the owner may replace.
		$gate = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT CASE
					WHEN MAX(CASE WHEN revoked_at IS NULL AND expires_at > %s THEN 1 ELSE 0 END) = 1 THEN 'active'
					WHEN MAX(CASE WHEN revoked_at IS NOT NULL THEN id END) = MAX(id) THEN CONCAT( 'revoked_', MAX(id) )
					ELSE 'clear' END
				FROM %i WHERE project_id = %d AND proofing_revision = %d",
				Security::utc_now(),
				Schema::table( 'releases' ),
				$project_id,
				$rev
			)
		);
		if ( 'active' === $gate ) {
			return 'release_already_active';
		}
		$expected = 0 < $restore_id ? 'revoked_' . $restore_id : 'clear';
		if ( $expected !== $gate || ( 0 < $restore_id && ! Security::is_owner() ) ) {
			Security::deny( 'project_scope_denied' );
		}

		$plan = self::release_plan( $project_id, $rev, $approval, false );
		if ( null === $plan || ! hash_equals( $plan_hash, $plan['plan_hash'] ) ) {
			return 'release_plan_stale';
		}
		$days      = $plan['days'];
		$limit     = $plan['downloads'];
		$raw_token = bin2hex( random_bytes( 32 ) );
		$stage     = Media::build_release_zip( $project_id, $rev, $plan['entries'] );
		if ( is_wp_error( $stage ) ) {
			$code = $stage->get_error_code();
			return is_string( $code ) ? $code : 'zip_failed';
		}

		$stale      = false;
		$key        = $stage['key'];
		$handle     = $stage['handle'];
		$release_id = 0;
		$result     = Security::transaction(
			static function ( string $token ) use ( $project_id, $rev, $uid, $restore_id, $plan, $financial, $days, $limit, $raw_token, &$key, $handle, &$release_id, &$stale ): bool {
				/**
				 * WordPress connection.
				 *
				 * @var \wpdb $wpdb
				 */
				global $wpdb;
				$state = self::lock_financial_state( $project_id );
				if ( ! $state || ! $state['is_release_eligible'] || $financial['approval_id'] !== $state['approval_id']
					|| ( $state['project']->proofing_revision ?? null ) !== (string) $rev
					|| $financial['latest_payment_id'] !== $state['latest_payment_id']
					|| ( $state['project']->client_id ?? null ) !== ( $financial['project']->client_id ?? null )
					|| ! Security::can_deliver_project( $state['project'], $uid )
					|| null === $state['approval'] ) {
					return false;
				}
				$current = self::release_plan( $project_id, $rev, $state['approval'], true );
				if ( ! $current || ! hash_equals( $plan['plan_hash'], $current['plan_hash'] ) || $current['total'] >= $current['limit'] ) {
					$stale = true;
					return false;
				}
				$rows = self::lock_delivery( $project_id );
				if ( null === $rows || false !== self::manual_receipt( $state['approval_id'] ) ) {
					return false;
				}
				$last = null;
				$now  = Security::utc_now();
				foreach ( $rows as $row ) {
					if ( null === $row->revoked_at && ( ! is_string( $row->expires_at ) || $row->expires_at > $now ) ) {
						return false;
					}
					if ( ( $row->proofing_revision ?? null ) === (string) $rev ) {
						$last = $row;
					}
				}
				if ( $restore_id > 0 ) {
					if ( ! $last || ! Security::is_owner( $uid ) || ( $last->id ?? null ) !== (string) $restore_id
						|| null === $last->revoked_at || ( $last->approval_id ?? null ) !== (string) $state['approval_id']
						|| ! is_string( $last->zip_rel_path ) || null === Media::open_private_file( $project_id, 'archives', $last->zip_rel_path ) ) {
						return false;
					}
				} elseif ( $last && null !== $last->revoked_at ) {
					return false;
				}
				$client_id = filter_var( $state['project']->client_id ?? null, FILTER_VALIDATE_INT );
				if ( ! is_int( $client_id ) || $client_id < 1 || ! self::retire_delivery( $project_id, $token )
					|| ! Media::promote_archive( $project_id, $key, $handle ) ) {
					return false;
				}
				$expires  = gmdate( 'Y-m-d H:i:s', time() + $days * 86400 );
				$inserted = $wpdb->query(
					$wpdb->prepare(
						'INSERT INTO %i (project_id, approval_id, proofing_revision, manifest_json, zip_rel_path, max_downloads, download_count, expires_at, released_by, created_at)
						SELECT %d, %d, %d, %s, %s, %d, 0, %s, %d, %s FROM DUAL WHERE @ap_tx_token = %s',
						Schema::table( 'releases' ),
						$project_id,
						$state['approval_id'],
						$rev,
						$plan['manifest'],
						$key,
						$limit,
						$expires,
						$uid,
						$now,
						$token
					) ?? ''
				);
				if ( 1 !== $inserted || ! Security::statement_ok() || $wpdb->insert_id < 1 ) {
					return false;
				}
				$release_id = $wpdb->insert_id;
				$issued     = $wpdb->query(
					$wpdb->prepare(
						"INSERT INTO %i (project_id, client_id, purpose, token_hash, otp_verified, expires_at, created_at)
						SELECT %d, %d, 'download', %s, 1, %s, %s FROM DUAL WHERE @ap_tx_token = %s",
						Schema::table( 'tokens' ),
						$project_id,
						$client_id,
						Security::download_digest( $raw_token, $release_id ),
						$expires,
						$now,
						$token
					) ?? ''
				);
				if ( 1 !== $issued || ! Security::statement_ok() ) {
					return false;
				}
				$updated = $wpdb->query( $wpdb->prepare( "UPDATE %i SET status = 'released', updated_at = %s WHERE id = %d AND proofing_revision = %d AND status = 'approved' AND @ap_tx_token = %s", Schema::table( 'projects' ), $now, $project_id, $rev, $token ) ?? '' );
				return 1 === $updated && Security::statement_ok()
					&& Security::audit( 'user:' . $uid, $restore_id ? 'release.manage' : 'release.create', 'project:' . $project_id, 'commit', $restore_id ? 'access_restored_fresh_release' : 'released_rev_' . $rev, $token );
			}
		);
		if ( Security::COMMITTED !== $result ) {
			if ( Security::ROLLED_BACK === $result || self::archive_unreferenced( $project_id, $key ) ) {
				$path = Media::archive_path( $project_id, $key, $handle );
				if ( null === $path || ! wp_delete_file( $path ) ) {
					error_log( 'Aperture: release archive cleanup requires inspection.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Redacted failed compensation diagnostic.
				}
			}
			return $stale && Security::ROLLED_BACK === $result ? 'release_plan_stale' : $result;
		}
		$url = add_query_arg(
			array(
				'aperture' => 'download',
				'token'    => $raw_token . '.' . $release_id,
			),
			Security::private_home_url()
		);
		return array( 'url' => $url );
	}

	/**
	 * Validate the ordered proof IDs in an approval snapshot.
	 *
	 * @param object $approval Current approval.
	 * @return list<int>
	 */
	private static function approved_proof_ids( object $approval ): array {
		$json = $approval->selected_asset_ids_json ?? null;
		$ids  = is_string( $json ) ? json_decode( $json, true ) : null;
		if ( ! is_array( $ids ) || ! array_is_list( $ids ) || count( $ids ) !== filter_var( $approval->selected_count ?? null, FILTER_VALIDATE_INT ) ) {
			return array();
		}
		$seen = array();
		foreach ( $ids as $id ) {
			if ( ! is_int( $id ) || $id < 1 || isset( $seen[ $id ] ) ) {
				return array();
			}
			$seen[ $id ] = true;
		}
		return $ids;
	}

	/**
	 * Wait for the original project writer to finish before proving absence.
	 *
	 * @param int    $project_id Project ID.
	 * @param string $key        Attempt-specific archive key.
	 */
	private static function archive_unreferenced( int $project_id, string $key ): bool {
		return Security::COMMITTED === Security::transaction(
			static function () use ( $project_id, $key ): bool {
				/**
				 * WordPress connection.
				 *
				 * @var \wpdb $wpdb
				 */
				global $wpdb;
				if ( null === self::lock_project( $project_id ) ) {
					return false;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Only a current post-barrier read can authorize cleanup.
				$count = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE project_id = %d AND zip_rel_path = %s', Schema::table( 'releases' ), $project_id, $key ) );
				return '0' === $count && Security::statement_ok();
			}
		);
	}

	/**
	 * Match the newest derivative to each approved proof in snapshot order.
	 *
	 * @param int    $id       Project ID.
	 * @param int    $rev      Proofing revision.
	 * @param object $approval Frozen approval.
	 * @param bool   $locked   Revalidate under project lock.
	 * @return array{assets:list<\stdClass>,entries:list<array{proof_asset_id:int,final_asset_id:int,derivative_rel_path:string,display_label:string,archive_entry_name:string,byte_size:int,mime_type:string}>,manifest:string,plan_hash:string,total:int,limit:int,days:int,downloads:int}|null
	 */
	private static function release_plan( int $id, int $rev, object $approval, bool $locked ): ?array {
		/**
		 * WordPress connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$ids = self::approved_proof_ids( $approval );
		if ( array() === $ids ) {
			return null;
		}
		$rows = $locked
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Match against current project derivatives and lock the revision range before release.
			? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE project_id = %d AND proofing_revision = %d AND asset_kind = 'final' ORDER BY id ASC FOR UPDATE", Schema::table( 'assets' ), $id, $rev ) )
			: $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE project_id = %d AND proofing_revision = %d AND asset_kind = 'final' ORDER BY id ASC", Schema::table( 'assets' ), $id, $rev ) );
		if ( ! is_array( $rows ) || ! Security::statement_ok() ) {
			return null;
		}
		$latest = array();
		foreach ( $rows as $row ) {
			if ( ! $row instanceof \stdClass || ! is_string( $row->parent_asset_id ) ) {
				return null;
			}
			$latest[ (int) $row->parent_asset_id ] = $row;
		}
		$assets   = array();
		$manifest = array();
		$sources  = array();
		$names    = array();
		$total    = 0;
		$limit    = Media::zip_limit();
		foreach ( $ids as $proof ) {
			if ( ! isset( $latest[ $proof ] ) ) {
				return null;
			}
			$asset = $latest[ $proof ];
			unset( $latest[ $proof ] );
			$final = filter_var( $asset->id ?? null, FILTER_VALIDATE_INT );
			if ( ! is_int( $final ) || $final < 1 || ! is_string( $asset->derivative_rel_path ) || ! is_string( $asset->display_label )
				|| ! is_string( $asset->sha256_hex ) || ! is_string( $asset->mime_type ) ) {
				return null;
			}
			$file = Media::open_private_file( $id, 'finals', $asset->derivative_rel_path );
			if ( null === $file ) {
				return null;
			}
			$name = sanitize_file_name( $asset->display_label );
			if ( '' === $name || str_contains( $name, '/' ) || str_contains( $name, '\\' ) || in_array( $name, array( '.', '..' ), true ) ) {
				return null;
			}
			$base   = $name;
			$dot    = strrpos( $base, '.' );
			$suffix = 2;
			while ( isset( $names[ strtolower( $name ) ] ) ) {
				$name = false === $dot ? $base . '-' . $suffix : substr( $base, 0, $dot ) . '-' . $suffix . substr( $base, $dot );
				++$suffix;
			}
			$names[ strtolower( $name ) ] = true;
			$total                       += $file['size'];
			$stat                         = $file['handle']->fstat();
			$assets[]                     = $asset;
			$sources[]                    = implode( ':', array( $asset->sha256_hex, $stat['dev'], $stat['ino'], $stat['size'], $stat['mtime'] ) );
			$manifest[]                   = array(
				'proof_asset_id'      => $proof,
				'final_asset_id'      => $final,
				'derivative_rel_path' => $asset->derivative_rel_path,
				'display_label'       => $asset->display_label,
				'archive_entry_name'  => $name,
				'byte_size'           => $file['size'],
				'mime_type'           => $asset->mime_type,
			);
		}
		$encoded = wp_json_encode( $manifest );
		if ( ! is_string( $encoded ) ) {
			return null;
		}
		$settings  = Security::settings();
		$days      = max( 1, (int) $settings['release_days'] );
		$downloads = max( 1, (int) $settings['max_downloads'] );
		return array(
			'days'      => $days,
			'downloads' => $downloads,
			'assets'    => $assets,
			'entries'   => $manifest,
			'manifest'  => $encoded,
			'plan_hash' => hash( 'sha256', $encoded . '|' . $days . '|' . $downloads . '|' . implode( '|', $sources ) ),
			'total'     => $total,
			'limit'     => $limit,
		);
	}


	/**
	 * Display the bearer only in the issuing POST response.
	 *
	 * @param int    $project_id Authorized project.
	 * @param string $url        Client link.
	 * @param string $tab        Project tab to return to.
	 */
	private static function present_link( int $project_id, string $url, string $tab ): never {
		if ( headers_sent() ) {
			exit;
		}
		Security::send_private_nocache_headers();
		$return_url = admin_url( 'admin.php?page=aperture-projects&project_id=' . $project_id . '&tab=' . $tab );
		$title      = 'proofs' === $tab ? __( 'Client invitation', 'aperture-core' ) : __( 'Client download link', 'aperture-core' );
		?>
		<!doctype html>
		<html <?php language_attributes(); ?>>
		<head>
			<meta charset="<?php bloginfo( 'charset' ); ?>">
			<meta name="viewport" content="width=device-width, initial-scale=1">
			<title><?php echo esc_html( $title ); ?></title>
		</head>
		<body>
			<main>
				<h1><?php echo esc_html( $title ); ?></h1>
				<p><label for="client-link"><?php esc_html_e( 'Copy this private link now. It will not appear on the project page.', 'aperture-core' ); ?></label></p>
				<textarea id="client-link" readonly autocomplete="off" rows="5" cols="40"><?php echo esc_textarea( $url ); ?></textarea>
				<p><a href="<?php echo esc_url( $return_url ); ?>"><?php esc_html_e( 'Return to project', 'aperture-core' ); ?></a></p>
			</main>
		</body>
		</html>
		<?php
		exit;
	}

	/** Guard registered Studio screens before WordPress resolves menu permissions. */
	public static function guard_project_detail_access(): void {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only menu routing.
		if ( ! in_array( $page, array( 'aperture-setup', 'aperture-settings', 'aperture-project-new', 'aperture-projects' ), true ) ) {
			return;
		}
		Security::require_secure_transport();
		Security::send_private_nocache_headers();
		$allowed = match ( $page ) {
			'aperture-setup' => self::can_claim() || self::can_configure(),
			'aperture-settings' => Security::can_manage_settings(),
			'aperture-project-new' => Security::is_owner() && current_user_can( Security::CAP_PROJECTS ),
			default => current_user_can( Security::CAP_PROJECTS ),
		};
		if ( ! $allowed ) {
			Security::deny( 'capability_denied' );
		}
		if ( 'aperture-projects' !== $page ) {
			return;
		}
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only project routing.
		$tab    = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab guard.
		if ( ( 'new' === $action && ! Security::is_owner() ) || ( 'payments' === $tab && ! Security::can_manage_payments() ) ) {
			Security::deny( 'capability_denied' );
		}
		$id = isset( $_GET['project_id'] ) ? filter_var( wp_unslash( $_GET['project_id'] ), FILTER_VALIDATE_INT ) : null; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only identifier validated below.
		if ( null !== $id ) {
			if ( ! is_int( $id ) || 1 > $id ) {
				Security::deny( 'project_scope_denied' );
			}
			self::require_project( $id );
		}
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
	 * Acquire the common project anchor before any child locks.
	 *
	 * @param int $project_id Authorized project.
	 */
	private static function lock_project( int $project_id ): ?\stdClass {
		/**
		 * WordPress connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Serialize financial decisions on the live project row.
		$project = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', Schema::table( 'projects' ), $project_id ) );
		if ( ! Security::statement_ok() || ! $project instanceof \stdClass || 'archived' === ( $project->status ?? null ) ) {
			return null;
		}
		return $project;
	}

	/**
	 * Lock the parent before reading the current approval and payment history.
	 *
	 * @param int $project_id Authorized project.
	 * @phpstan-return FinancialState|null
	 */
	private static function lock_financial_state( int $project_id ): ?array {
		/**
		 * WordPress connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$project = self::lock_project( $project_id );
		if ( null === $project ) {
			return null;
		}
		$revision = filter_var( $project->proofing_revision ?? null, FILTER_VALIDATE_INT );
		if ( ! is_int( $revision ) || $revision < 1 ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Freeze the approval for the revision read under lock.
		$approval = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE project_id = %d AND proofing_revision = %d FOR UPDATE', Schema::table( 'approvals' ), $project_id, $revision ) );
		if ( ! Security::statement_ok() || ( null !== $approval && ! is_object( $approval ) ) ) {
			return null;
		}
		return self::compute_financial_state( $project, $approval, true );
	}

	/**
	 * Evaluate the same ledger for display, preflight and locked decisions.
	 *
	 * @param object      $project  Current project.
	 * @param object|null $approval Current revision approval, if issued.
	 * @param bool        $locked   Caller holds the project and approval locks.
	 * @phpstan-return FinancialState|null
	 */
	private static function compute_financial_state( object $project, ?object $approval, bool $locked = false ): ?array {
		/**
		 * WordPress connection.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;
		$id       = filter_var( $project->id ?? null, FILTER_VALIDATE_INT );
		$currency = $project->currency ?? null;
		$required = filter_var( $project->payment_required ?? null, FILTER_VALIDATE_INT );
		$hold     = filter_var( $project->partial_refund_hold ?? null, FILTER_VALIDATE_INT );
		$due      = filter_var( null === $approval ? ( $project->base_price_cents ?? null ) : ( $approval->total_price_cents ?? null ), FILTER_VALIDATE_INT );
		$approved = null === $approval ? null : filter_var( $approval->id ?? null, FILTER_VALIDATE_INT );
		if ( ! is_int( $id ) || $id < 1 || ! is_string( $currency ) || ! preg_match( '/\A[A-Z]{3}\z/', $currency )
			|| ! in_array( $required, array( 0, 1 ), true ) || ! in_array( $hold, array( 0, 1 ), true )
			|| ! is_int( $due ) || $due < 0
			|| ( null !== $approval && ( ! is_int( $approved ) || $approved < 1 || ( $approval->currency ?? null ) !== $currency ) ) ) {
			return null;
		}
		$rows = $locked
			? $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE project_id = %d ORDER BY id ASC FOR UPDATE', Schema::table( 'payments' ), $id ) )
			: $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE project_id = %d ORDER BY id ASC', Schema::table( 'payments' ), $id ) );
		if ( ! Security::statement_ok() || ! is_array( $rows ) ) {
			return null;
		}
		$entries = array();
		$paid    = 0;
		$latest  = 0;
		foreach ( $rows as $row ) {
			if ( ! $row instanceof \stdClass || ( $row->currency ?? null ) !== $currency ) {
				return null;
			}
			$amount = filter_var( $row->amount_cents ?? null, FILTER_VALIDATE_INT );
			$entry  = filter_var( $row->id ?? null, FILTER_VALIDATE_INT );
			$type   = $row->entry_type ?? null;
			if ( ! is_int( $amount ) || $amount <= 0 || ! is_int( $entry ) || $entry <= $latest ) {
				return null;
			}
			if ( 'payment' === $type && $amount <= PHP_INT_MAX - $paid ) {
				$paid += $amount;
			} elseif ( in_array( $type, array( 'refund_full', 'refund_partial' ), true ) && $amount <= $paid ) {
				$paid -= $amount;
			} else {
				return null;
			}
			$latest    = $entry;
			$entries[] = $row;
		}
		$satisfied = 0 === $required || $paid >= $due;
		return array(
			'project'             => $project,
			'approval'            => $approval,
			'approval_id'         => $approved,
			'satisfied'           => $satisfied,
			'due_cents'           => $due,
			'paid_cents'          => $paid,
			'balance_cents'       => $due - $paid,
			'currency'            => $currency,
			'payment_required'    => 1 === $required,
			'partial_refund_hold' => 1 === $hold,
			'latest_payment_id'   => $latest,
			'is_release_eligible' => null !== $approved && 0 === $hold && $satisfied,
			'entries'             => $entries,
		);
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
	 * Parse a decimal string to integer cents without float math.
	 * Returns null for anything that is not a plain non-negative decimal.
	 *
	 * @param string $raw Raw.
	 * @return int|null Result.
	 */
	private static function parse_money_to_cents( string $raw ): ?int {
		$raw = trim( $raw );
		if ( preg_match( '/^(\d+)(?:\.(\d{1,2}))?$/', $raw, $m ) !== 1 ) {
			return null;
		}
		$dollars = (int) $m[1];
		$cents   = isset( $m[2] ) ? (int) str_pad( $m[2], 2, '0' ) : 0;
		return $dollars > intdiv( PHP_INT_MAX - $cents, 100 ) ? null : $dollars * 100 + $cents;
	}

	/**
	 * Bounded int.
	 *
	 * @param mixed $raw Raw.
	 * @param int   $min Min.
	 * @param int   $max Max.
	 * @param int   $fallback Fallback.
	 * @return int Result.
	 */
	private static function bounded_int( mixed $raw, int $min, int $max, int $fallback ): int {
		if ( null === $raw || ! is_numeric( $raw ) ) {
			return $fallback;
		}
		return max( $min, min( $max, (int) $raw ) );
	}

	/**
	 * Is staff user.
	 *
	 * @param int $user_id User id.
	 * @return bool Result.
	 */
	private static function is_staff_user( int $user_id ): bool {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			return false;
		}
		// Staff status is a permission, not a role name (CODING_STYLE.md): a user
		// qualifies when they hold the projects capability, however it was granted.
		return user_can( $user_id, Security::CAP_PROJECTS );
	}

	/**
	 * Get staff users.
	 *
	 * @return \WP_User[]
	 */
	private static function get_staff_users(): array {
		$users = get_users(
			array(
				'role'    => 'aperture_staff',
				'orderby' => 'display_name',
				'order'   => 'ASC',
			)
		);
		return $users;
	}

	/**
	 * Normalize the $_FILES shape for a multi-file input into per-file arrays.
	 *
	 * @param mixed $files Files.
	 * @return array<int, array<string, mixed>>
	 */
	private static function normalize_files_array( mixed $files ): array {
		if ( ! is_array( $files ) || ! isset( $files['name'] ) ) {
			return array();
		}
		if ( ! is_array( $files['name'] ) ) {
			return array( $files );
		}

		$out = array();
		foreach ( $files['name'] as $i => $name ) {
			$out[] = array(
				'name'     => $name,
				'type'     => $files['type'][ $i ] ?? '',
				'tmp_name' => $files['tmp_name'][ $i ] ?? '',
				'error'    => $files['error'][ $i ] ?? UPLOAD_ERR_NO_FILE,
				'size'     => $files['size'][ $i ] ?? 0,
			);
		}
		return $out;
	}

	/**
	 * Redirect project.
	 *
	 * The tab argument is only ever a hard-coded value from the handler's
	 * own stage mapping (uploads/invite/reopen/assignment → proofs, finals
	 * matching → finals, payments → payments, release operations → release);
	 * it is re-validated against the same allowlist the detail screen uses
	 * before it is appended to the redirect target.
	 *
	 * @param int    $project_id Project id.
	 * @param string $msg_code Msg code.
	 * @param string $tab Tab.
	 * @return never Result.
	 */
	private static function redirect_project( int $project_id, string $msg_code, string $tab = 'proofs' ): never {
		if ( ! in_array( $tab, array( 'proofs', 'selections', 'finals', 'payments', 'release' ), true ) ) {
			$tab = 'proofs';
		}
		$url = 'admin.php?page=aperture-projects&project_id=' . $project_id . '&msg=' . $msg_code;
		if ( 'proofs' !== $tab ) {
			$url .= '&tab=' . $tab;
		}
		wp_safe_redirect( admin_url( $url ) );
		exit;
	}

	/**
	 * Render flash notice.
	 *
	 * @return void
	 */
	private static function render_flash_notice(): void {
		$code = isset( $_GET['msg'] ) ? sanitize_key( (string) $_GET['msg'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only flash code, matched against a fixed notice map before display; no state changes.
		if ( '' === $code ) {
			return;
		}

		$notices = array(
			'proofs_removed'        => array( 'success', __( 'Proof removal complete.', 'aperture-core' ) ),
			'removal_review'        => array( 'error', __( 'Removal could not be fully confirmed. Check the gallery and private storage before retrying.', 'aperture-core' ) ),
			'owner_set'             => array( 'success', __( 'Studio owner designated.', 'aperture-core' ) ),
			'setup_complete'        => array( 'success', __( 'Setup complete. Your studio is ready — open your first project when you are.', 'aperture-core' ) ),
			'settings_saved'        => array( 'success', __( 'Settings saved.', 'aperture-core' ) ),
			'project_created'       => array( 'success', __( 'Project created.', 'aperture-core' ) ),
			'assignment_updated'    => array( 'success', __( 'Assignment updated. The change applies to the next request.', 'aperture-core' ) ),
			'upload_done'           => array( 'success', __( 'Upload complete.', 'aperture-core' ) ),
			'upload_uncertain'      => array( 'warning', __( 'Studio could not confirm every upload. Check the project files before retrying.', 'aperture-core' ) ),
			'upload_partial'        => array( 'warning', __( 'Some files were uploaded; others were rejected. Check the counts below.', 'aperture-core' ) ),
			'invite_revoked'        => array( 'success', __( 'Invitation revoked. Existing proofing sessions can no longer access this gallery.', 'aperture-core' ) ),
			'invite_review'         => array( 'warning', __( 'Revocation could not be confirmed. Check the current invitation before trying again.', 'aperture-core' ) ),
			'proofing_reopened'     => array( 'success', __( 'Proofing reopened for a new round. The prior approval is preserved.', 'aperture-core' ) ),
			'payment_conflict'      => array( 'error', __( 'The entry or hold change was refused. Review the current ledger before submitting again.', 'aperture-core' ) ),
			'delivery_uncertain'    => array( 'error', __( 'Delivery could not be confirmed. Review the release and audit history before retrying.', 'aperture-core' ) ),
			'payment_uncertain'     => array( 'error', __( 'The payment change could not be confirmed. Check the ledger and audit history before retrying.', 'aperture-core' ) ),
			'payment_recorded'      => array( 'success', __( 'Payment entry recorded.', 'aperture-core' ) ),
			'hold_cleared'          => array( 'success', __( 'Partial refund hold cleared.', 'aperture-core' ) ),
			'release_extended'      => array( 'success', __( 'Release expiry extended.', 'aperture-core' ) ),
			'release_revoked'       => array( 'success', __( 'Release revoked. Client access stops on the next request.', 'aperture-core' ) ),
			'err_invalid'           => array( 'error', __( 'The submission was incomplete or invalid. Nothing was changed.', 'aperture-core' ) ),
			'release_plan_stale'    => array( 'error', __( 'The delivery changed. Review the updated preview before releasing again.', 'aperture-core' ) ),
			'zip_disk_space'        => array( 'error', __( 'Insufficient disk space for the ZIP and 32 MiB reserve. Free space before trying again.', 'aperture-core' ) ),
			'zip_budget_exceeded'   => array( 'error', __( 'The private ZIP must be under 12 MiB including archive overhead. Use smaller exports or choose Fulfill Manually when available.', 'aperture-core' ) ),
			'manual_requested'      => array( 'success', __( 'Manual fulfillment requested.', 'aperture-core' ) ),
			'manual_mail_failed'    => array( 'warning', __( 'Manual fulfillment is saved. The owner email could not be sent. Use the work list below.', 'aperture-core' ) ),
			'err_blocked'           => array( 'error', __( 'That action is blocked by the current project state. Nothing was changed.', 'aperture-core' ) ),
			'prepared_jpeg_invalid' => array( 'error', __( 'Re-export as a three-channel sRGB JPEG with orientation baked into the pixels.', 'aperture-core' ) ),
			'err_upload_failed'     => array( 'error', __( 'No files could be uploaded. Check the file type, size, and pixel limits.', 'aperture-core' ) ),
			'err_storage'           => array( 'error', __( 'The storage directory was rejected. It must exist or be creatable outside the public web root.', 'aperture-core' ) ),
			'err_contact_conflict'  => array( 'error', __( 'Studio contact details changed since this form was loaded. Reload the settings and save again — the stale submission was refused.', 'aperture-core' ) ),
		);

		if ( ! isset( $notices[ $code ] ) ) {
			return;
		}
		[$type, $text] = $notices[ $code ];

		if ( 'proofs_removed' === $code || 'upload_done' === $code || 'upload_partial' === $code || 'err_upload_failed' === $code ) {
			$ok   = isset( $_GET['ok'] ) ? absint( $_GET['ok'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display count for the flash notice.
			$fail = isset( $_GET['fail'] ) ? absint( $_GET['fail'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display count for the flash notice.
			if ( 'proofs_removed' === $code ) {
				/* translators: 1: removed proofs, 2: skipped proofs. */
				$text = sprintf( __( '%1$d removed, %2$d skipped.', 'aperture-core' ), $ok, $fail );
				if ( $fail ) {
					$type  = 'warning';
					$text .= ' ' . __( 'Skipped proofs may have client activity, attached finals, release references or unavailable files.', 'aperture-core' );
				}
			} elseif ( $ok > 0 || $fail > 0 ) {
				$text .= sprintf( /* translators: 1: succeeded count, 2: failed count. */ __( ' (%1$d succeeded, %2$d failed)', 'aperture-core' ), $ok, $fail );
			}
		}

		printf(
			'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
			esc_attr( $type ),
			esc_html( $text )
		);
	}
}
