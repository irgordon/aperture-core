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
 */
final class Admin {

	/**
	 * Register.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'register_menus' ) );
		add_action( 'admin_init', array( self::class, 'guard_project_detail_access' ) );
		add_action( 'admin_init', array( self::class, 'guard_setup_wizard_access' ) );
		add_action( 'admin_head', array( self::class, 'hide_completed_setup_menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_admin_assets' ) );
		add_action( 'admin_notices', array( self::class, 'render_handoff_notice' ) );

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
			'aperture_publish_invite'      => array( self::class, 'handle_publish_invite' ),
			'aperture_reopen_proofing'     => array( self::class, 'handle_reopen_proofing' ),
			'aperture_record_payment'      => array( self::class, 'handle_record_payment' ),
			'aperture_clear_hold'          => array( self::class, 'handle_clear_hold' ),
			'aperture_release_project'     => array( self::class, 'handle_release_project' ),
			'aperture_manage_release'      => array( self::class, 'handle_manage_release' ),
		);

		foreach ( $actions as $hook => $callback ) {
			add_action( 'admin_post_' . $hook, $callback );
		}
	}

	/**
	 * Register menus.
	 *
	 * @return void
	 */
	public static function register_menus(): void {
		$onboarding_done = self::onboarding_complete();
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
		if ( ! current_user_can( 'manage_options' ) || Security::owner_id() > 0 ) {
			wp_die( esc_html__( 'Unauthorized.', 'aperture-core' ), esc_html__( 'Forbidden', 'aperture-core' ), array( 'response' => 403 ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=aperture-setup&step=1' ) );
		exit;
	}

	/**
	 * Render the first-run setup wizard (Steps 1-4).
	 *
	 * Access rule: while onboarding is incomplete, any administrator
	 * (manage_options) may run the wizard, because the person installing the
	 * plugin may designate a different account as studio owner in Step 1 and
	 * still needs to reach the wizard. Once onboarding is complete the page
	 * is closed to everyone. Step 1 itself keeps the one-time owner lock.
	 *
	 * @return void
	 */
	public static function render_setup_wizard(): void {
		if ( self::onboarding_complete() || ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'aperture-core' ), esc_html__( 'Forbidden', 'aperture-core' ), array( 'response' => 403 ) );
		}
		Security::send_private_nocache_headers();

		$step = isset( $_GET['step'] ) ? absint( $_GET['step'] ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only step selector, validated against the 1-4 allowlist below.
		if ( $step < 1 || $step > 4 ) {
			$step = 1;
		}
		$msg = isset( $_GET['msg'] ) ? sanitize_key( (string) $_GET['msg'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only flash code, matched against a fixed map before display.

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
					<th><label for="ap_ob_max_upload"><?php esc_html_e( 'Max Upload (MB per file)', 'aperture-core' ); ?></label></th>
					<td><input type="number" id="ap_ob_max_upload" name="max_upload_mb" min="1" max="32" value="<?php echo (int) $settings['max_upload_mb']; ?>" style="width:80px;"></td>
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
		// The one-time lock is checked before the nonce, matching the claim
		// handler: once an owner exists, designation is closed to everyone.
		if ( ! current_user_can( 'manage_options' ) || Security::owner_id() > 0 ) {
			wp_die( esc_html__( 'Unauthorized.', 'aperture-core' ), esc_html__( 'Forbidden', 'aperture-core' ), array( 'response' => 403 ) );
		}
		check_admin_referer( 'aperture_onboarding_owner' );

		$target_id = isset( $_POST['owner_user_id'] ) ? absint( $_POST['owner_user_id'] ) : 0;
		$target    = $target_id > 0 ? get_userdata( $target_id ) : false;
		if ( ! $target instanceof \WP_User || ! user_can( $target, 'manage_options' ) ) {
			Security::audit( 'user:' . get_current_user_id(), 'studio.owner_designated', 'studio:1', 'deny', 'invalid_owner_target' );
			wp_safe_redirect( admin_url( 'admin.php?page=aperture-setup&step=1&msg=err_owner_invalid' ) );
			exit;
		}

		Security::provision_roles_and_owner( $target_id );
		Security::audit( 'user:' . get_current_user_id(), 'studio.owner_designated', 'studio:1', 'commit', 'onboarding' );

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
		if ( self::onboarding_complete() || ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'aperture-core' ), esc_html__( 'Forbidden', 'aperture-core' ), array( 'response' => 403 ) );
		}
		check_admin_referer( 'aperture_onboarding_identity' );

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
		if ( self::onboarding_complete() || ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'aperture-core' ), esc_html__( 'Forbidden', 'aperture-core' ), array( 'response' => 403 ) );
		}
		check_admin_referer( 'aperture_onboarding_storage' );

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
		$next['max_upload_mb']  = self::bounded_int( isset( $_POST['max_upload_mb'] ) && is_scalar( $_POST['max_upload_mb'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['max_upload_mb'] ) ) : null, 1, 32, (int) $current['max_upload_mb'] );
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
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'aperture-core' ), esc_html__( 'Forbidden', 'aperture-core' ), array( 'response' => 403 ) );
		}
		check_admin_referer( 'aperture_onboarding_finish' );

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
		if ( ! current_user_can( 'manage_options' ) || Security::owner_id() > 0 ) {
			wp_die( esc_html__( 'Unauthorized.', 'aperture-core' ), esc_html__( 'Forbidden', 'aperture-core' ), array( 'response' => 403 ) );
		}
		check_admin_referer( 'aperture_claim_owner' );

		$uid = get_current_user_id();
		Security::provision_roles_and_owner( $uid );
		Security::audit( 'user:' . $uid, 'studio.owner_designated', 'studio:1', 'commit', 'initial_setup' );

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
			wp_die( esc_html__( 'Unauthorized.', 'aperture-core' ), esc_html__( 'Forbidden', 'aperture-core' ), array( 'response' => 403 ) );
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
			wp_die( esc_html__( 'Unauthorized.', 'aperture-core' ), esc_html__( 'Forbidden', 'aperture-core' ), array( 'response' => 403 ) );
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
		$project = self::load_project( $project_id );
		if ( null === $project || ! Security::can_access_project( $project ) ) {
			Security::audit( 'user:' . get_current_user_id(), 'project.view', 'project:' . $project_id, 'deny', 'unauthorized' );
			wp_die( esc_html__( 'You do not have permission to access this project.', 'aperture-core' ), esc_html__( 'Forbidden', 'aperture-core' ), array( 'response' => 403 ) );
		}

		global $wpdb;
		$is_owner    = Security::is_owner();
		$can_deliver = Security::can_deliver_project( $project );
		$rev         = (int) $project->proofing_revision;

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

		$latest_release = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE project_id = %d AND proofing_revision = %d ORDER BY id DESC LIMIT 1',
				Schema::table( 'releases' ),
				$project_id,
				$rev
			)
		);

		$invite_flash_key = 'ap_inv_link_' . $project_id . '_' . get_current_user_id();
		$fresh_invite_url = get_transient( $invite_flash_key );
		if ( is_string( $fresh_invite_url ) ) {
			delete_transient( $invite_flash_key );
		}

		$decoded        = $approval ? json_decode( (string) $approval->selected_asset_ids_json, true ) : null;
		$approved_ids   = is_array( $decoded ) ? $decoded : array();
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

		$payments = array();
		if ( $is_owner ) {
			$payments = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE project_id = %d ORDER BY id ASC',
					Schema::table( 'payments' ),
					$project_id
				)
			);
		}

		$download_flash_key = 'ap_dl_link_' . $project_id . '_' . get_current_user_id();
		$fresh_download_url = get_transient( $download_flash_key );
		if ( is_string( $fresh_download_url ) ) {
			delete_transient( $download_flash_key );
		}

		$active_release = ( $latest_release && null === $latest_release->revoked_at && strtotime( (string) $latest_release->expires_at ) > time() )
			? $latest_release
			: null;

		// Stage tabs are server-rendered and switched by a query argument
		// validated against this strict allowlist; the validated value is the
		// only tab value ever appended to redirect targets.
		$allowed_tabs = array( 'proofs', 'selections', 'finals', 'payments', 'release' );
		$tab          = isset( $_GET['tab'] ) ? sanitize_key( (string) $_GET['tab'] ) : 'proofs'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab selector, validated against the allowlist below.
		if ( ! in_array( $tab, $allowed_tabs, true ) ) {
			$tab = 'proofs';
		}
		if ( ! $is_owner && 'payments' === $tab ) {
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
			'release'    => $active_release ? __( 'Active', 'aperture-core' ) : ( $latest_release && null !== $latest_release->revoked_at ? __( 'Revoked', 'aperture-core' ) : __( 'None', 'aperture-core' ) ),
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

			<?php if ( is_string( $fresh_invite_url ) && '' !== $fresh_invite_url ) : ?>
				<div class="notice notice-success">
					<p><strong><?php esc_html_e( 'Client Invitation Link Generated (copy now — stored hashed and not shown again):', 'aperture-core' ); ?></strong><br>
					<input type="text" readonly class="large-text" value="<?php echo esc_attr( $fresh_invite_url ); ?>" onclick="this.select();"></p>
				</div>
			<?php endif; ?>

			<?php if ( is_string( $fresh_download_url ) && '' !== $fresh_download_url ) : ?>
				<div class="notice notice-success">
					<p><strong><?php esc_html_e( 'Client Download Link Generated (copy now — stored hashed and not shown again):', 'aperture-core' ); ?></strong><br>
					<input type="text" readonly class="large-text" value="<?php echo esc_attr( $fresh_download_url ); ?>" onclick="this.select();"></p>
				</div>
			<?php endif; ?>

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
					<?php if ( $active_release ) : ?>
						<?php
						printf(
							/* translators: 1: downloads used, 2: download limit. */
							esc_html__( 'Active (%1$d/%2$d downloads)', 'aperture-core' ),
							(int) $active_release->download_count,
							(int) $active_release->max_downloads
						);
						?>
					<?php elseif ( $latest_release && null !== $latest_release->revoked_at ) : ?>
						<?php esc_html_e( 'Revoked', 'aperture-core' ); ?>
					<?php else : ?>
						<?php esc_html_e( 'None', 'aperture-core' ); ?>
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
					<?php if ( ! $is_owner && 'payments' === $tab_key ) : ?>
						<?php continue; ?>
					<?php endif; ?>
					<a href="<?php echo esc_url( add_query_arg( 'tab', $tab_key, $detail_base ) ); ?>" class="nav-tab<?php echo $tab === $tab_key ? ' nav-tab-active' : ''; ?>">
						<?php echo esc_html( $tab_labels[ $tab_key ] ); ?> <span class="aperture-tab-badge">(<?php echo esc_html( $tab_badges[ $tab_key ] ); ?>)</span>
					</a>
				<?php endforeach; ?>
			</h2>

			<?php if ( 'proofs' === $tab ) : ?>
			<!-- STEP 1: PROOFS & INVITATION -->
			<div style="background:#fff;border:1px solid #ccd0d4;padding:16px;margin-bottom:20px;">
				<h2><?php /* translators: %d: proofing round number. */ printf( esc_html__( '1. Proofs & Client Invitation (Round %d)', 'aperture-core' ), (int) $rev ); ?></h2>
				<?php if ( 'archived' !== (string) $project->status && ! $approval ) : ?>
					<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="aperture_upload_assets">
						<input type="hidden" name="project_id" value="<?php echo (int) $project_id; ?>">
						<input type="hidden" name="asset_kind" value="proof">
						<?php wp_nonce_field( 'aperture_upload_assets_' . $project_id ); ?>
						<p>
							<label><strong><?php esc_html_e( 'Select Pre-Sized Proofs (JPEG/PNG/TIFF):', 'aperture-core' ); ?></strong>
								<input type="file" name="assets[]" multiple accept=".jpg,.jpeg,.png,.tif,.tiff" required>
							</label>
							<button type="submit" class="button button-primary"><?php esc_html_e( 'Upload & Watermark Proofs', 'aperture-core' ); ?></button>
						</p>
					</form>
				<?php endif; ?>

				<p><strong><?php /* translators: %d: proofing round number. */ printf( esc_html__( 'Uploaded Proofs in Round %d:', 'aperture-core' ), (int) $rev ); ?></strong> <?php echo count( $proofs ); ?></p>

				<?php if ( array() !== $proofs ) : ?>
					<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:12px;margin:14px 0;">
						<?php foreach ( $proofs as $proof ) : ?>
							<?php
							$proof_id  = (int) $proof->id;
							$proof_sel = $sel_map[ $proof_id ] ?? null;
							$is_sel    = $proof_sel && 1 === (int) $proof_sel->is_selected;
							$has_final = isset( $finals_by_parent[ $proof_id ] );
							?>
							<div style="border:1px solid #dcdcde;padding:10px;background:#f6f7f7;">
								<strong><?php echo esc_html( (string) $proof->display_label ); ?></strong><br>
								<span><?php /* translators: %d: proof asset ID. */ printf( esc_html__( 'Proof #%d', 'aperture-core' ), (int) $proof_id ); ?> · <?php echo (int) $proof->width; ?>×<?php echo (int) $proof->height; ?> · <?php echo esc_html( number_format_i18n( (int) round( ( (int) $proof->byte_size ) / 1024 ) ) ); ?> KB</span><br>
								<span><?php echo $is_sel ? '<strong>' . esc_html__( 'Selected by client', 'aperture-core' ) . '</strong>' : esc_html__( 'Not selected', 'aperture-core' ); ?></span><br>
								<span><?php echo $has_final ? esc_html__( 'Final matched', 'aperture-core' ) : esc_html__( 'No final matched', 'aperture-core' ); ?></span>
								<?php if ( $proof_sel && is_string( $proof_sel->client_comment ) && '' !== $proof_sel->client_comment ) : ?>
									<p style="margin:8px 0 0;"><em><?php esc_html_e( 'Client comment:', 'aperture-core' ); ?></em> <?php echo esc_html( (string) $proof_sel->client_comment ); ?></p>
								<?php endif; ?>
							</div>
						<?php endforeach; ?>
					</div>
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
						<?php wp_nonce_field( 'aperture_reopen_proofing_' . $project_id ); ?>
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
					<table class="widefat striped">
						<thead><tr><th><?php esc_html_e( 'Approved Proof', 'aperture-core' ); ?></th><th><?php esc_html_e( 'Matched Final', 'aperture-core' ); ?></th><th><?php esc_html_e( 'Upload Final', 'aperture-core' ); ?></th></tr></thead>
						<tbody>
							<?php foreach ( $approved_ids as $aid ) : ?>
								<?php
								$aid_int     = (int) $aid;
								$proof_label = sprintf( /* translators: %d: proof asset ID. */ __( 'Proof #%d', 'aperture-core' ), $aid_int );
								foreach ( $proofs as $proof ) {
									if ( (int) $proof->id === $aid_int ) {
										$proof_label = (string) $proof->display_label;
										break;
									}
								}
								$matched = $finals_by_parent[ $aid_int ] ?? null;
								?>
								<tr>
									<td><?php echo esc_html( $proof_label ); ?> (#<?php echo (int) $aid_int; ?>)</td>
									<td><?php echo $matched ? esc_html( (string) $matched->display_label ) : '<em>' . esc_html__( 'Missing', 'aperture-core' ) . '</em>'; ?></td>
									<td>
										<?php if ( 'archived' !== (string) $project->status ) : ?>
											<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
												<input type="hidden" name="action" value="aperture_upload_assets">
												<input type="hidden" name="project_id" value="<?php echo (int) $project_id; ?>">
												<input type="hidden" name="asset_kind" value="final">
												<input type="hidden" name="parent_asset_id" value="<?php echo (int) $aid_int; ?>">
												<?php wp_nonce_field( 'aperture_upload_assets_' . $project_id ); ?>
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

			<?php if ( $is_owner && 'payments' === $tab ) : ?>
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
						<?php wp_nonce_field( 'aperture_clear_hold_' . $project_id ); ?>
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
						<?php wp_nonce_field( 'aperture_record_payment_' . $project_id ); ?>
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

				<?php if ( $latest_release ) : ?>
					<p>
						<?php /* translators: 1: release ID, 2: proofing round number. */ printf( esc_html__( 'Latest release (#%1$d, Round %2$d):', 'aperture-core' ), (int) $latest_release->id, (int) $latest_release->proofing_revision ); ?>
						<?php if ( null !== $latest_release->revoked_at ) : ?>
							<strong><?php esc_html_e( 'Revoked', 'aperture-core' ); ?></strong> <?php /* translators: %s: revocation date and time. */ printf( esc_html__( '%s UTC.', 'aperture-core' ), esc_html( (string) $latest_release->revoked_at ) ); ?>
						<?php elseif ( $active_release ) : ?>
							<strong><?php esc_html_e( 'Active', 'aperture-core' ); ?></strong> <?php /* translators: 1: release expiry date and time, 2: downloads used, 3: download limit. */ printf( esc_html__( '— expires %1$s UTC · Downloads used: %2$d of %3$d', 'aperture-core' ), esc_html( (string) $latest_release->expires_at ), (int) $latest_release->download_count, (int) $latest_release->max_downloads ); ?>
						<?php else : ?>
							<strong><?php esc_html_e( 'Expired', 'aperture-core' ); ?></strong> <?php /* translators: 1: release expiry date and time, 2: downloads used, 3: download limit. */ printf( esc_html__( '%1$s UTC · Downloads used: %2$d of %3$d', 'aperture-core' ), esc_html( (string) $latest_release->expires_at ), (int) $latest_release->download_count, (int) $latest_release->max_downloads ); ?>
						<?php endif; ?>
					</p>
				<?php endif; ?>

				<?php if ( ! $can_deliver ) : ?>
					<p><?php esc_html_e( 'Delivery actions require the delivery capability', 'aperture-core' ); ?><?php echo $is_owner ? '' : esc_html__( ', an assignment to this project, and a delivery grant from the owner', 'aperture-core' ); ?>.</p>
				<?php elseif ( array() !== $release_blockers ) : ?>
					<p><strong><?php esc_html_e( 'Release is blocked:', 'aperture-core' ); ?></strong></p>
					<ul style="list-style:disc;margin-left:20px;">
						<?php foreach ( $release_blockers as $blocker ) : ?>
							<li><?php echo esc_html( $blocker ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>

				<?php if ( $can_deliver && array() === $release_blockers && ! $active_release ) : ?>
					<div class="aperture-action-group">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="aperture_release_project">
							<input type="hidden" name="project_id" value="<?php echo (int) $project_id; ?>">
							<?php wp_nonce_field( 'aperture_release_project_' . $project_id ); ?>
							<p>
								<button type="submit" class="button button-primary"><?php esc_html_e( 'Release Gallery to Client', 'aperture-core' ); ?></button>
								<span><?php esc_html_e( 'Packages exactly the approved finals into a private ZIP and issues a limited download grant.', 'aperture-core' ); ?></span>
							</p>
						</form>
					</div>
				<?php endif; ?>

				<?php if ( $can_deliver && $active_release ) : ?>
					<div class="aperture-action-group">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="aperture_manage_release">
							<input type="hidden" name="op" value="extend">
							<input type="hidden" name="project_id" value="<?php echo (int) $project_id; ?>">
							<input type="hidden" name="release_id" value="<?php echo (int) $latest_release->id; ?>">
							<?php wp_nonce_field( 'aperture_manage_release_' . $project_id ); ?>
							<p>
								<label><?php esc_html_e( 'Extend expiry by', 'aperture-core' ); ?> <input type="number" name="extend_days" min="1" max="90" value="<?php echo (int) Security::settings()['release_days']; ?>" style="width:70px;"> <?php esc_html_e( 'days', 'aperture-core' ); ?></label>
								<button type="submit" class="button"><?php esc_html_e( 'Extend Expiry', 'aperture-core' ); ?></button>
							</p>
						</form>
					</div>
				<?php endif; ?>

				<?php if ( $can_deliver && $latest_release && ( $active_release || ( null !== $latest_release->revoked_at && $is_owner ) ) ) : ?>
					<div class="aperture-danger-zone">
						<?php if ( $active_release ) : ?>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="aperture_manage_release">
								<input type="hidden" name="op" value="revoke">
								<input type="hidden" name="project_id" value="<?php echo (int) $project_id; ?>">
								<input type="hidden" name="release_id" value="<?php echo (int) $latest_release->id; ?>">
								<?php wp_nonce_field( 'aperture_manage_release_' . $project_id ); ?>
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
								<input type="hidden" name="release_id" value="<?php echo (int) $latest_release->id; ?>">
								<?php wp_nonce_field( 'aperture_manage_release_' . $project_id ); ?>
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
		global $wp_version, $wpdb;

		$php_ok     = PHP_VERSION_ID >= MIN_PHP_ID;
		$wp_ok      = version_compare( (string) $wp_version, MIN_WP, '>=' );
		$gd_ok      = extension_loaded( 'gd' );
		$imagick_ok = extension_loaded( 'imagick' );
		$zip_ok     = class_exists( \ZipArchive::class );

		$storage    = Security::get_storage_root();
		$storage_ok = ! is_wp_error( $storage );

		$schema_installed = (string) get_option( 'aperture_core_schema_version', '' );
		$schema_ok        = Schema::SCHEMA_VERSION === $schema_installed;

		$tables_ok = true;
		foreach ( array( 'clients', 'projects', 'assets', 'approvals', 'payments', 'tokens', 'releases' ) as $short ) {
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', Schema::table( $short ) ) );
			if ( Schema::table( $short ) !== $found ) {
				$tables_ok = false;
				break;
			}
		}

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
			array( __( 'Image library (GD)', 'aperture-core' ), $gd_ok, $gd_ok ? __( 'Loaded', 'aperture-core' ) : __( 'Not loaded — Imagick can substitute; one of the two is required', 'aperture-core' ) ),
			array( __( 'Image library (Imagick)', 'aperture-core' ), $imagick_ok, $imagick_ok ? __( 'Loaded', 'aperture-core' ) : __( 'Not loaded — GD can substitute; one of the two is required', 'aperture-core' ) ),
			array( 'ZipArchive', $zip_ok, $zip_ok ? __( 'Available for release ZIPs', 'aperture-core' ) : __( 'Missing — release ZIPs cannot be built', 'aperture-core' ) ),
			array( __( 'Private storage root', 'aperture-core' ), $storage_ok, $storage_ok ? __( 'Resolves outside the web root and is writable', 'aperture-core' ) : $storage->get_error_message() ),
			array( __( 'Studio owner designated', 'aperture-core' ), Security::owner_id() > 0, Security::owner_id() > 0 ? __( 'Owner account is recorded', 'aperture-core' ) : __( 'No owner recorded', 'aperture-core' ) ),
			array( __( 'Studio tables present', 'aperture-core' ), $tables_ok && $schema_ok, $tables_ok ? sprintf( /* translators: 1: installed schema version, 2: expected schema version. */ __( 'All Aperture tables found · schema %1$s of %2$s', 'aperture-core' ), '' !== $schema_installed ? $schema_installed : __( '(none)', 'aperture-core' ), Schema::SCHEMA_VERSION ) : __( 'One or more Aperture tables are missing', 'aperture-core' ) ),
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
			Security::audit( 'user:' . get_current_user_id(), 'settings.view', 'studio:1', 'deny', 'unauthorized' );
			wp_die( esc_html__( 'Unauthorized.', 'aperture-core' ), esc_html__( 'Forbidden', 'aperture-core' ), array( 'response' => 403 ) );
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
						<th><label for="ap_max_upload"><?php esc_html_e( 'Max Upload (MB per file)', 'aperture-core' ); ?></label></th>
						<td><input type="number" id="ap_max_upload" name="max_upload_mb" min="1" max="32" value="<?php echo (int) $settings['max_upload_mb']; ?>" style="width:80px;"></td>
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
		// Authority first (SEC-005): owner identity + settings capability, then the nonce.
		if ( ! Security::can_manage_settings() ) {
			Security::audit( 'user:' . get_current_user_id(), 'settings.save', 'studio:1', 'deny', 'unauthorized' );
			wp_die( esc_html__( 'Unauthorized.', 'aperture-core' ), esc_html__( 'Forbidden', 'aperture-core' ), array( 'response' => 403 ) );
		}
		check_admin_referer( 'aperture_save_settings' );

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
		$next['max_upload_mb']  = self::bounded_int( isset( $_POST['max_upload_mb'] ) && is_scalar( $_POST['max_upload_mb'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['max_upload_mb'] ) ) : null, 1, 32, (int) $current['max_upload_mb'] );
		$next['invite_days']    = self::bounded_int( isset( $_POST['invite_days'] ) && is_scalar( $_POST['invite_days'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['invite_days'] ) ) : null, 1, 60, (int) $current['invite_days'] );
		$next['release_days']   = self::bounded_int( isset( $_POST['release_days'] ) && is_scalar( $_POST['release_days'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['release_days'] ) ) : null, 1, 90, (int) $current['release_days'] );
		$next['max_downloads']  = self::bounded_int( isset( $_POST['max_downloads'] ) && is_scalar( $_POST['max_downloads'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['max_downloads'] ) ) : null, 1, 50, (int) $current['max_downloads'] );
		$next['retention_days'] = self::bounded_int( isset( $_POST['retention_days'] ) && is_scalar( $_POST['retention_days'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['retention_days'] ) ) : null, 7, 730, (int) $current['retention_days'] );
		if ( $contact_changed ) {
			$next['contact_revision'] = (int) $current['contact_revision'] + 1;
		}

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
		if ( ! Security::is_owner() || ! current_user_can( Security::CAP_PROJECTS ) ) {
			Security::audit( 'user:' . get_current_user_id(), 'project.create', 'project:0', 'deny', 'unauthorized' );
			wp_die( esc_html__( 'Unauthorized.', 'aperture-core' ), esc_html__( 'Forbidden', 'aperture-core' ), array( 'response' => 403 ) );
		}
		check_admin_referer( 'aperture_create_project' );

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
		$project_id = isset( $_POST['project_id'] ) ? absint( $_POST['project_id'] ) : 0;
		if ( ! Security::is_owner() || ! current_user_can( Security::CAP_PROJECTS ) ) {
			Security::audit( 'user:' . get_current_user_id(), 'project.assign', 'project:' . $project_id, 'deny', 'unauthorized' );
			wp_die( esc_html__( 'Unauthorized.', 'aperture-core' ), esc_html__( 'Forbidden', 'aperture-core' ), array( 'response' => 403 ) );
		}
		check_admin_referer( 'aperture_update_assignment_' . $project_id );

		$project = self::load_project( $project_id );
		if ( null === $project ) {
			wp_die( esc_html__( 'Project not found.', 'aperture-core' ), esc_html__( 'Not Found', 'aperture-core' ), array( 'response' => 404 ) );
		}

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
	 * Handle upload assets.
	 *
	 * @return never Result.
	 */
	public static function handle_upload_assets(): never {
		$project_id = isset( $_POST['project_id'] ) ? absint( $_POST['project_id'] ) : 0;
		$project    = self::load_project( $project_id );
		if ( null === $project || ! Security::can_access_project( $project ) ) {
			Security::audit( 'user:' . get_current_user_id(), 'asset.upload', 'project:' . $project_id, 'deny', 'unauthorized' );
			wp_die( esc_html__( 'Unauthorized.', 'aperture-core' ), esc_html__( 'Forbidden', 'aperture-core' ), array( 'response' => 403 ) );
		}
		check_admin_referer( 'aperture_upload_assets_' . $project_id );

		$uid  = get_current_user_id();
		$rev  = (int) $project->proofing_revision;
		$kind = isset( $_POST['asset_kind'] ) ? sanitize_key( (string) $_POST['asset_kind'] ) : '';
		if ( ! in_array( $kind, array( 'proof', 'final' ), true ) || 'archived' === (string) $project->status ) {
			Security::audit( 'user:' . $uid, 'asset.upload', 'project:' . $project_id, 'deny', 'invalid_kind_or_state' );
			self::redirect_project( $project_id, 'err_invalid' );
		}

		$parent_asset_id = 0;
		if ( 'final' === $kind ) {
			$parent_asset_id = isset( $_POST['parent_asset_id'] ) ? absint( $_POST['parent_asset_id'] ) : 0;
			global $wpdb;
			$parent_ok = (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE id = %d AND project_id = %d AND proofing_revision = %d AND asset_kind = %s',
					Schema::table( 'assets' ),
					$parent_asset_id,
					$project_id,
					$rev,
					'proof'
				)
			);
			if ( $parent_asset_id <= 0 || 1 !== $parent_ok ) {
				Security::audit( 'user:' . $uid, 'asset.upload', 'project:' . $project_id, 'deny', 'invalid_parent_proof' );
				self::redirect_project( $project_id, 'err_invalid' );
			}
		}

		$files = self::normalize_files_array( $_FILES['assets'] ?? null ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- $_FILES is not slashed by WordPress and tmp_name must never be unslashed (owner watch-out W2); entry structure is normalized here and every file is re-validated by Media::ingest_upload() via finfo before use.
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
			self::redirect_project( $project_id, 'err_upload_failed' );
		}

		$ok_count   = 0;
		$fail_codes = array();
		foreach ( $files as $file ) {
			if ( (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) === UPLOAD_ERR_NO_FILE ) {
				continue;
			}
			$result = Media::ingest_upload( $project_id, $rev, $kind, $file, $parent_asset_id );
			if ( is_wp_error( $result ) ) {
				$fail_codes[] = $result->get_error_code();
			} else {
				++$ok_count;
			}
		}

		Security::audit(
			'user:' . $uid,
			'asset.upload',
			'project:' . $project_id,
			$ok_count > 0 ? 'commit' : 'deny',
			$kind . '_ok_' . $ok_count . '_fail_' . count( $fail_codes )
		);

		$code = array() === $fail_codes ? 'upload_done' : ( $ok_count > 0 ? 'upload_partial' : 'err_upload_failed' );
		$url  = 'admin.php?page=aperture-projects&project_id=' . $project_id
			. '&msg=' . $code . '&ok=' . $ok_count . '&fail=' . count( $fail_codes );
		if ( 'final' === $kind ) {
			$url .= '&tab=finals';
		}
		wp_safe_redirect( admin_url( $url ) );
		exit;
	}

	/**
	 * Handle publish invite.
	 *
	 * @return never Result.
	 */
	public static function handle_publish_invite(): never {
		$project_id = isset( $_POST['project_id'] ) ? absint( $_POST['project_id'] ) : 0;
		if ( ! Security::is_owner() || ! current_user_can( Security::CAP_PROJECTS ) ) {
			Security::audit( 'user:' . get_current_user_id(), 'invite.publish', 'project:' . $project_id, 'deny', 'unauthorized' );
			wp_die( esc_html__( 'Unauthorized.', 'aperture-core' ), esc_html__( 'Forbidden', 'aperture-core' ), array( 'response' => 403 ) );
		}
		check_admin_referer( 'aperture_publish_invite_' . $project_id );

		$project = self::load_project( $project_id );
		if ( null === $project ) {
			wp_die( esc_html__( 'Project not found.', 'aperture-core' ), esc_html__( 'Not Found', 'aperture-core' ), array( 'response' => 404 ) );
		}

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
			home_url( '/' )
		);
		set_transient( 'ap_inv_link_' . $project_id . '_' . $uid, $portal_url, 10 * MINUTE_IN_SECONDS );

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
		self::redirect_project( $project_id, 'invite_sent' );
	}

	/**
	 * Handle reopen proofing.
	 *
	 * @return never Result.
	 */
	public static function handle_reopen_proofing(): never {
		$project_id = isset( $_POST['project_id'] ) ? absint( $_POST['project_id'] ) : 0;
		if ( ! Security::is_owner() || ! current_user_can( Security::CAP_PROJECTS ) ) {
			Security::audit( 'user:' . get_current_user_id(), 'proofing.reopen', 'project:' . $project_id, 'deny', 'unauthorized' );
			wp_die( esc_html__( 'Unauthorized.', 'aperture-core' ), esc_html__( 'Forbidden', 'aperture-core' ), array( 'response' => 403 ) );
		}
		check_admin_referer( 'aperture_reopen_proofing_' . $project_id );

		$project = self::load_project( $project_id );
		if ( null === $project ) {
			wp_die( esc_html__( 'Project not found.', 'aperture-core' ), esc_html__( 'Not Found', 'aperture-core' ), array( 'response' => 404 ) );
		}

		global $wpdb;
		$uid = get_current_user_id();
		$rev = (int) $project->proofing_revision;

		$approval = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE project_id = %d AND proofing_revision = %d',
				Schema::table( 'approvals' ),
				$project_id,
				$rev
			)
		);
		if ( ! $approval || 'archived' === (string) $project->status ) {
			Security::audit( 'user:' . $uid, 'proofing.reopen', 'project:' . $project_id, 'deny', 'no_approval_to_reopen' );
			self::redirect_project( $project_id, 'err_blocked' );
		}

		// Prior approval rows are preserved untouched (PR-4). Outstanding client
		// access for the old round stops: tokens are revoked and old-round
		// releases are revoked so old links cannot authorize the new revision.
		self::revoke_project_tokens( $project_id );
		$wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET revoked_at = %s WHERE project_id = %d AND proofing_revision = %d AND revoked_at IS NULL',
				Schema::table( 'releases' ),
				Security::utc_now(),
				$project_id,
				$rev
			)
		);

		$wpdb->update(
			Schema::table( 'projects' ),
			array(
				'proofing_revision' => $rev + 1,
				'status'            => 'proofing',
				'updated_at'        => Security::utc_now(),
			),
			array( 'id' => $project_id ),
			array( '%d', '%s', '%s' ),
			array( '%d' )
		);

		Security::audit( 'user:' . $uid, 'proofing.reopen', 'project:' . $project_id, 'commit', 'reopened_from_rev_' . $rev );
		self::redirect_project( $project_id, 'proofing_reopened' );
	}

	/**
	 * Handle record payment.
	 *
	 * @return never Result.
	 */
	public static function handle_record_payment(): never {
		$project_id = isset( $_POST['project_id'] ) ? absint( $_POST['project_id'] ) : 0;
		// PY-4 / SEC-002: only the designated owner holding the payments capability.
		if ( ! Security::can_manage_payments() ) {
			Security::audit( 'user:' . get_current_user_id(), 'payment.record', 'project:' . $project_id, 'deny', 'unauthorized' );
			wp_die( esc_html__( 'Unauthorized.', 'aperture-core' ), esc_html__( 'Forbidden', 'aperture-core' ), array( 'response' => 403 ) );
		}
		check_admin_referer( 'aperture_record_payment_' . $project_id );

		$project = self::load_project( $project_id );
		if ( null === $project ) {
			wp_die( esc_html__( 'Project not found.', 'aperture-core' ), esc_html__( 'Not Found', 'aperture-core' ), array( 'response' => 404 ) );
		}

		global $wpdb;
		$uid = get_current_user_id();

		$entry_type = isset( $_POST['entry_type'] ) ? sanitize_key( (string) $_POST['entry_type'] ) : '';
		if ( ! in_array( $entry_type, array( 'payment', 'refund_full', 'refund_partial' ), true ) ) {
			Security::audit( 'user:' . $uid, 'payment.record', 'project:' . $project_id, 'deny', 'invalid_entry_type' );
			self::redirect_project( $project_id, 'err_invalid', 'payments' );
		}

		$amount_cents = self::parse_money_to_cents( isset( $_POST['amount'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['amount'] ) ) : '' );
		$currency     = isset( $_POST['currency'] ) ? strtoupper( sanitize_text_field( wp_unslash( (string) $_POST['currency'] ) ) ) : '';
		$reason       = isset( $_POST['reason'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['reason'] ) ) : '';
		$date_raw     = isset( $_POST['payment_date'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['payment_date'] ) ) : '';
		$date_obj     = \DateTimeImmutable::createFromFormat( 'Y-m-d', $date_raw );

		if (
			null === $amount_cents || $amount_cents <= 0
			|| $currency !== (string) $project->currency
			|| '' === $reason
			|| false === $date_obj || $date_obj->format( 'Y-m-d' ) !== $date_raw
		) {
			Security::audit( 'user:' . $uid, 'payment.record', 'project:' . $project_id, 'deny', 'invalid_entry_fields' );
			self::redirect_project( $project_id, 'err_invalid', 'payments' );
		}

		$inserted = $wpdb->insert(
			Schema::table( 'payments' ),
			array(
				'project_id'   => $project_id,
				'entry_type'   => $entry_type,
				'amount_cents' => $amount_cents,
				'currency'     => $currency,
				'payment_date' => $date_raw,
				'reason'       => substr( $reason, 0, 255 ),
				'recorded_by'  => $uid,
				'created_at'   => Security::utc_now(),
			),
			array( '%d', '%s', '%d', '%s', '%s', '%s', '%d', '%s' )
		);
		if ( 1 !== $inserted ) {
			Security::audit( 'user:' . $uid, 'payment.record', 'project:' . $project_id, 'deny', 'insert_failed' );
			self::redirect_project( $project_id, 'err_invalid', 'payments' );
		}

		if ( 'refund_full' === $entry_type ) {
			// PY-3: a full refund revokes further delivery immediately.
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET revoked_at = %s WHERE project_id = %d AND revoked_at IS NULL',
					Schema::table( 'releases' ),
					Security::utc_now(),
					$project_id
				)
			);
			self::revoke_project_tokens( $project_id, array( 'download' ) );
			if ( 'released' === (string) $project->status ) {
				$wpdb->update(
					Schema::table( 'projects' ),
					array(
						'status'     => 'approved',
						'updated_at' => Security::utc_now(),
					),
					array( 'id' => $project_id ),
					array( '%s', '%s' ),
					array( '%d' )
				);
			}
		} elseif ( 'refund_partial' === $entry_type ) {
			// PY-3: a partial refund leaves existing access unchanged and blocks
			// release or extension until the owner reviews and clears the hold.
			$wpdb->update(
				Schema::table( 'projects' ),
				array(
					'partial_refund_hold' => 1,
					'updated_at'          => Security::utc_now(),
				),
				array( 'id' => $project_id ),
				array( '%d', '%s' ),
				array( '%d' )
			);
		}

		Security::audit( 'user:' . $uid, 'payment.record', 'project:' . $project_id, 'commit', 'entry_' . $entry_type );
		self::redirect_project( $project_id, 'payment_recorded', 'payments' );
	}

	/**
	 * Handle clear hold.
	 *
	 * @return never Result.
	 */
	public static function handle_clear_hold(): never {
		$project_id = isset( $_POST['project_id'] ) ? absint( $_POST['project_id'] ) : 0;
		if ( ! Security::is_owner() || ! current_user_can( Security::CAP_PROJECTS ) ) {
			Security::audit( 'user:' . get_current_user_id(), 'payment.clear_hold', 'project:' . $project_id, 'deny', 'unauthorized' );
			wp_die( esc_html__( 'Unauthorized.', 'aperture-core' ), esc_html__( 'Forbidden', 'aperture-core' ), array( 'response' => 403 ) );
		}
		check_admin_referer( 'aperture_clear_hold_' . $project_id );

		$project = self::load_project( $project_id );
		if ( null === $project ) {
			wp_die( esc_html__( 'Project not found.', 'aperture-core' ), esc_html__( 'Not Found', 'aperture-core' ), array( 'response' => 404 ) );
		}

		global $wpdb;
		$wpdb->update(
			Schema::table( 'projects' ),
			array(
				'partial_refund_hold' => 0,
				'updated_at'          => Security::utc_now(),
			),
			array( 'id' => $project_id ),
			array( '%d', '%s' ),
			array( '%d' )
		);

		Security::audit( 'user:' . get_current_user_id(), 'payment.clear_hold', 'project:' . $project_id, 'commit', 'partial_refund_hold_cleared' );
		self::redirect_project( $project_id, 'hold_cleared', 'payments' );
	}

	/**
	 * Handle release project.
	 *
	 * @return never Result.
	 */
	public static function handle_release_project(): never {
		$project_id = isset( $_POST['project_id'] ) ? absint( $_POST['project_id'] ) : 0;
		$project    = self::load_project( $project_id );
		if ( null === $project || ! Security::can_deliver_project( $project ) ) {
			Security::audit( 'user:' . get_current_user_id(), 'release.create', 'project:' . $project_id, 'deny', 'unauthorized' );
			wp_die( esc_html__( 'Unauthorized.', 'aperture-core' ), esc_html__( 'Forbidden', 'aperture-core' ), array( 'response' => 403 ) );
		}
		check_admin_referer( 'aperture_release_project_' . $project_id );

		$uid    = get_current_user_id();
		$result = self::create_release( $project, $uid );
		if ( is_string( $result ) ) {
			Security::audit( 'user:' . $uid, 'release.create', 'project:' . $project_id, 'deny', $result );
			self::redirect_project( $project_id, 'err_blocked', 'release' );
		}

		Security::audit( 'user:' . $uid, 'release.create', 'project:' . $project_id, 'commit', 'released_rev_' . (int) $project->proofing_revision );
		self::redirect_project( $project_id, 'released', 'release' );
	}

	/**
	 * Handle manage release.
	 *
	 * @return never Result.
	 */
	public static function handle_manage_release(): never {
		$project_id = isset( $_POST['project_id'] ) ? absint( $_POST['project_id'] ) : 0;
		$release_id = isset( $_POST['release_id'] ) ? absint( $_POST['release_id'] ) : 0;
		$op         = isset( $_POST['op'] ) ? sanitize_key( (string) $_POST['op'] ) : '';

		$project = self::load_project( $project_id );
		// Restore is owner-only; extend/revoke require delivery authority on the project.
		$authorized = null !== $project
			&& ( 'restore' === $op ? Security::is_owner() : Security::can_deliver_project( $project ) );
		if ( ! $authorized ) {
			Security::audit( 'user:' . get_current_user_id(), 'release.manage', 'project:' . $project_id, 'deny', 'unauthorized' );
			wp_die( esc_html__( 'Unauthorized.', 'aperture-core' ), esc_html__( 'Forbidden', 'aperture-core' ), array( 'response' => 403 ) );
		}
		check_admin_referer( 'aperture_manage_release_' . $project_id );

		global $wpdb;
		$uid = get_current_user_id();

		$release = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d AND project_id = %d',
				Schema::table( 'releases' ),
				$release_id,
				$project_id
			)
		);
		if ( null === $release ) {
			Security::audit( 'user:' . $uid, 'release.manage', 'project:' . $project_id, 'deny', 'release_not_found' );
			self::redirect_project( $project_id, 'err_invalid', 'release' );
		}

		if ( 'extend' === $op ) {
			if ( null !== $release->revoked_at || 1 === (int) $project->partial_refund_hold ) {
				Security::audit( 'user:' . $uid, 'release.manage', 'project:' . $project_id, 'deny', 'extend_blocked' );
				self::redirect_project( $project_id, 'err_blocked', 'release' );
			}
			$days       = self::bounded_int( isset( $_POST['extend_days'] ) && is_scalar( $_POST['extend_days'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['extend_days'] ) ) : null, 1, 90, (int) Security::settings()['release_days'] );
			$base_ts    = max( time(), strtotime( (string) $release->expires_at ) );
			$new_expiry = gmdate( 'Y-m-d H:i:s', $base_ts + $days * DAY_IN_SECONDS );
			$wpdb->update(
				Schema::table( 'releases' ),
				array( 'expires_at' => $new_expiry ),
				array( 'id' => $release_id ),
				array( '%s' ),
				array( '%d' )
			);
			// Download tokens for the project must not outlive the old expiry.
			$wpdb->query(
				$wpdb->prepare(
					'UPDATE %i SET expires_at = %s WHERE project_id = %d AND purpose = %s AND consumed_at IS NULL AND revoked_at IS NULL',
					Schema::table( 'tokens' ),
					$new_expiry,
					$project_id,
					'download'
				)
			);
			Security::audit( 'user:' . $uid, 'release.manage', 'project:' . $project_id, 'commit', 'release_extended' );
			self::redirect_project( $project_id, 'release_extended', 'release' );
		}

		if ( 'revoke' === $op ) {
			if ( null === $release->revoked_at ) {
				$wpdb->update(
					Schema::table( 'releases' ),
					array( 'revoked_at' => Security::utc_now() ),
					array( 'id' => $release_id ),
					array( '%s' ),
					array( '%d' )
				);
			}
			// SEC-018: revocation stops subsequent protected requests immediately.
			self::revoke_project_tokens( $project_id, array( 'download' ) );
			if ( 'released' === (string) $project->status ) {
				$still_active = (int) $wpdb->get_var(
					$wpdb->prepare(
						'SELECT COUNT(*) FROM %i WHERE project_id = %d AND revoked_at IS NULL AND expires_at > %s',
						Schema::table( 'releases' ),
						$project_id,
						Security::utc_now()
					)
				);
				if ( 0 === $still_active ) {
					$wpdb->update(
						Schema::table( 'projects' ),
						array(
							'status'     => 'approved',
							'updated_at' => Security::utc_now(),
						),
						array( 'id' => $project_id ),
						array( '%s', '%s' ),
						array( '%d' )
					);
				}
			}
			Security::audit( 'user:' . $uid, 'release.manage', 'project:' . $project_id, 'commit', 'release_revoked' );
			self::redirect_project( $project_id, 'release_revoked', 'release' );
		}

		if ( 'restore' === $op ) {
			// Only the owner may restore revoked access, and only by issuing a
			// fresh release and grant — a revoked release is never un-revoked.
			if ( null === $release->revoked_at ) {
				self::redirect_project( $project_id, 'err_blocked', 'release' );
			}
			$fresh_project = self::load_project( $project_id );
			$result        = null !== $fresh_project ? self::create_release( $fresh_project, $uid ) : 'project_missing';
			if ( is_string( $result ) ) {
				Security::audit( 'user:' . $uid, 'release.manage', 'project:' . $project_id, 'deny', 'restore_' . $result );
				self::redirect_project( $project_id, 'err_blocked', 'release' );
			}
			Security::audit( 'user:' . $uid, 'release.manage', 'project:' . $project_id, 'commit', 'access_restored_fresh_release' );
			self::redirect_project( $project_id, 'release_restored', 'release' );
		}

		Security::audit( 'user:' . $uid, 'release.manage', 'project:' . $project_id, 'deny', 'invalid_op' );
		self::redirect_project( $project_id, 'err_invalid', 'release' );
	}

	/**
	 * Re-check every release blocker at commit time and, when clear, build the
	 * manifest-bound ZIP and insert the release plus a hashed download token.
	 *
	 * @param object $project Project.
	 * @param int    $uid Uid.
	 * @return int|string Release ID on success, blocker reason code on failure.
	 */
	private static function create_release( object $project, int $uid ): int|string {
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
		if ( ! $approval ) {
			return 'no_approval';
		}

		$financial = self::compute_financial_state( $project, $approval );
		if ( ! $financial['satisfied'] ) {
			return 'balance_outstanding';
		}

		$existing_active = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE project_id = %d AND proofing_revision = %d AND revoked_at IS NULL AND expires_at > %s',
				Schema::table( 'releases' ),
				$project_id,
				$rev,
				Security::utc_now()
			)
		);
		if ( $existing_active > 0 ) {
			return 'release_already_active';
		}

		$approved_ids = json_decode( (string) $approval->selected_asset_ids_json, true );
		if ( ! is_array( $approved_ids ) || array() === $approved_ids ) {
			return 'empty_approval';
		}

		$final_assets = array();
		$manifest     = array();
		foreach ( $approved_ids as $aid ) {
			$aid_int = (int) $aid;
			$final   = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE project_id = %d AND proofing_revision = %d AND asset_kind = %s AND parent_asset_id = %d ORDER BY id DESC LIMIT 1',
					Schema::table( 'assets' ),
					$project_id,
					$rev,
					'final',
					$aid_int
				)
			);
			if ( null === $final ) {
				return 'missing_final';
			}
			$final_assets[] = $final;
			$manifest[]     = array(
				'proof_asset_id'      => $aid_int,
				'final_asset_id'      => (int) $final->id,
				'derivative_rel_path' => (string) $final->derivative_rel_path,
				'display_label'       => (string) $final->display_label,
			);
		}

		$zip_rel = Media::build_release_zip( $project_id, $rev, $final_assets );
		if ( is_wp_error( $zip_rel ) ) {
			return 'zip_' . $zip_rel->get_error_code();
		}

		$settings = Security::settings();
		$expires  = gmdate( 'Y-m-d H:i:s', time() + max( 1, (int) $settings['release_days'] ) * DAY_IN_SECONDS );

		$inserted = $wpdb->insert(
			Schema::table( 'releases' ),
			array(
				'project_id'        => $project_id,
				'approval_id'       => (int) $approval->id,
				'proofing_revision' => $rev,
				'manifest_json'     => (string) wp_json_encode( $manifest ),
				'zip_rel_path'      => $zip_rel,
				'max_downloads'     => max( 1, (int) $settings['max_downloads'] ),
				'download_count'    => 0,
				'expires_at'        => $expires,
				'revoked_at'        => null,
				'released_by'       => $uid,
				'created_at'        => Security::utc_now(),
			),
			array( '%d', '%d', '%d', '%s', '%s', '%d', '%d', '%s', '%s', '%d', '%s' )
		);
		if ( 1 !== $inserted ) {
			return 'release_insert_failed';
		}
		$release_id = (int) $wpdb->insert_id;

		$raw_token = bin2hex( random_bytes( 32 ) );
		$token_ok  = $wpdb->insert(
			Schema::table( 'tokens' ),
			array(
				'project_id'    => $project_id,
				'client_id'     => (int) $project->client_id,
				'purpose'       => 'download',
				'token_hash'    => hash( 'sha256', $raw_token ),
				'csrf_hash'     => null,
				'otp_verified'  => 1,
				'attempt_count' => 0,
				'expires_at'    => $expires,
				'consumed_at'   => null,
				'revoked_at'    => null,
				'created_at'    => Security::utc_now(),
			),
			array( '%d', '%d', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s' )
		);
		if ( 1 !== $token_ok ) {
			$wpdb->update(
				Schema::table( 'releases' ),
				array( 'revoked_at' => Security::utc_now() ),
				array( 'id' => $release_id ),
				array( '%s' ),
				array( '%d' )
			);
			return 'token_insert_failed';
		}

		$download_url = add_query_arg(
			array(
				'aperture' => 'download',
				'token'    => $raw_token,
			),
			home_url( '/' )
		);
		set_transient( 'ap_dl_link_' . $project_id . '_' . $uid, $download_url, 10 * MINUTE_IN_SECONDS );

		$wpdb->update(
			Schema::table( 'projects' ),
			array(
				'status'     => 'released',
				'updated_at' => Security::utc_now(),
			),
			array( 'id' => $project_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		return $release_id;
	}

	/**
	 * Revoke unconsumed tokens for a project. The tokens table carries no
	 * revision or release column, so revocation is scoped by project + purpose.
	 *
	 * @param int           $project_id Project id.
	 * @param string[]|null $purposes   Null revokes every client-facing purpose.
	 * @return void
	 */
	private static function revoke_project_tokens( int $project_id, ?array $purposes = null ): void {
		global $wpdb;

		$purposes = $purposes ?? array( 'invite', 'session', 'download', 'otp' );
		if ( array() === $purposes ) {
			return;
		}
		$placeholders = implode( ',', array_fill( 0, count( $purposes ), '%s' ) );
		$wpdb->query(
			$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The interpolated {$placeholders} is a generated list of %d/%s tokens, one per bound ID; every value is bound through $wpdb->prepare() arguments, and the table name is bound via %i.
				"UPDATE %i SET revoked_at = %s WHERE project_id = %d AND purpose IN ({$placeholders}) AND consumed_at IS NULL AND revoked_at IS NULL", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The interpolated {$placeholders} is a generated list of %d/%s tokens, one per bound ID; every value is bound through $wpdb->prepare() arguments, and the table name is bound via %i.
				Schema::table( 'tokens' ),
				Security::utc_now(),
				$project_id,
				...$purposes
			)
		);
	}

	/**
	 * Guard project detail access.
	 *
	 * Runs on admin_init, before the admin header is printed, so a denial
	 * can still send a real HTTP status: wp_die() called from inside the
	 * rendered page cannot change the response code once output has begun.
	 * The render path keeps its own identical check as defense in depth.
	 *
	 * @return void
	 */
	public static function guard_project_detail_access(): void {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing check; no state is changed by this guard.
		if ( 'aperture-projects' !== $page ) {
			return;
		}
		$project_id = isset( $_GET['project_id'] ) ? absint( $_GET['project_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing check; the render path re-validates the same ID.
		if ( 0 === $project_id ) {
			return;
		}
		if ( ! current_user_can( Security::CAP_PROJECTS ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'aperture-core' ), esc_html__( 'Forbidden', 'aperture-core' ), array( 'response' => 403 ) );
		}
		$project = self::load_project( $project_id );
		if ( null === $project ) {
			wp_die( esc_html__( 'Project not found.', 'aperture-core' ), esc_html__( 'Not Found', 'aperture-core' ), array( 'response' => 404 ) );
		}
		if ( ! Security::can_access_project( $project ) ) {
			Security::audit( 'user:' . get_current_user_id(), 'project.view', 'project:' . $project_id, 'deny', 'unauthorized' );
			wp_die( esc_html__( 'You do not have permission to access this project.', 'aperture-core' ), esc_html__( 'Forbidden', 'aperture-core' ), array( 'response' => 403 ) );
		}
	}

	/**
	 * Guard setup wizard access.
	 *
	 * The wizard page stays registered after onboarding completes (only
	 * its sidebar entry is hidden), so menu.php authorizes the route and
	 * this admin_init guard — like the project-detail guard — answers a
	 * direct visit with a real 403 before any output. The same 403 answers
	 * users without manage_options. The render path keeps its identical
	 * check as defense in depth.
	 *
	 * @return void
	 */
	public static function guard_setup_wizard_access(): void {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing check; no state is changed by this guard.
		if ( 'aperture-setup' !== $page ) {
			return;
		}
		if ( self::onboarding_complete() || ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Unauthorized.', 'aperture-core' ), esc_html__( 'Forbidden', 'aperture-core' ), array( 'response' => 403 ) );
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
	 * Server-side balance (SEC-010). Due comes from the frozen approval snapshot
	 * when one exists, otherwise from the project terms. Net paid is payments
	 * minus refunds from the payments ledger.
	 *
	 * @param object      $project Project.
	 * @param object|null $approval Approval.
	 * @return array{satisfied: bool, due_cents: int, paid_cents: int, balance_cents: int, currency: string, payment_required: bool}
	 */
	private static function compute_financial_state( object $project, ?object $approval ): array {
		global $wpdb;

		$currency = $approval ? (string) $approval->currency : (string) $project->currency;
		$due      = $approval
			? (int) $approval->total_price_cents
			: (int) $project->base_price_cents;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT entry_type, amount_cents FROM %i WHERE project_id = %d',
				Schema::table( 'payments' ),
				(int) $project->id
			)
		);

		$paid = 0;
		foreach ( $rows as $row ) {
			if ( 'payment' === (string) $row->entry_type ) {
				$paid += (int) $row->amount_cents;
			} elseif ( in_array( (string) $row->entry_type, array( 'refund_full', 'refund_partial' ), true ) ) {
				$paid -= (int) $row->amount_cents;
			}
		}

		$balance  = $due - $paid;
		$required = 1 === (int) $project->payment_required;

		return array(
			'satisfied'        => ! $required || $balance <= 0,
			'due_cents'        => $due,
			'paid_cents'       => $paid,
			'balance_cents'    => $balance,
			'currency'         => $currency,
			'payment_required' => $required,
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
		return $dollars * 100 + $cents;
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
			'owner_set'            => array( 'success', __( 'Studio owner designated.', 'aperture-core' ) ),
			'setup_complete'       => array( 'success', __( 'Setup complete. Your studio is ready — open your first project when you are.', 'aperture-core' ) ),
			'settings_saved'       => array( 'success', __( 'Settings saved.', 'aperture-core' ) ),
			'project_created'      => array( 'success', __( 'Project created.', 'aperture-core' ) ),
			'assignment_updated'   => array( 'success', __( 'Assignment updated. The change applies to the next request.', 'aperture-core' ) ),
			'upload_done'          => array( 'success', __( 'Upload complete.', 'aperture-core' ) ),
			'upload_partial'       => array( 'warning', __( 'Some files were uploaded; others were rejected. Check the counts below.', 'aperture-core' ) ),
			'invite_sent'          => array( 'success', __( 'Invitation issued. The one-time link is shown below and was emailed to the client.', 'aperture-core' ) ),
			'proofing_reopened'    => array( 'success', __( 'Proofing reopened for a new round. The prior approval is preserved.', 'aperture-core' ) ),
			'payment_recorded'     => array( 'success', __( 'Payment entry recorded.', 'aperture-core' ) ),
			'hold_cleared'         => array( 'success', __( 'Partial refund hold cleared.', 'aperture-core' ) ),
			'released'             => array( 'success', __( 'Gallery released. The one-time download link is shown below.', 'aperture-core' ) ),
			'release_extended'     => array( 'success', __( 'Release expiry extended.', 'aperture-core' ) ),
			'release_revoked'      => array( 'success', __( 'Release revoked. Client access stops on the next request.', 'aperture-core' ) ),
			'release_restored'     => array( 'success', __( 'Access restored with a fresh release and a new download link, shown below.', 'aperture-core' ) ),
			'err_invalid'          => array( 'error', __( 'The submission was incomplete or invalid. Nothing was changed.', 'aperture-core' ) ),
			'err_blocked'          => array( 'error', __( 'That action is blocked by the current project state. Nothing was changed.', 'aperture-core' ) ),
			'err_upload_failed'    => array( 'error', __( 'No files could be uploaded. Check the file type, size, and pixel limits.', 'aperture-core' ) ),
			'err_storage'          => array( 'error', __( 'The storage directory was rejected. It must exist or be creatable outside the public web root.', 'aperture-core' ) ),
			'err_contact_conflict' => array( 'error', __( 'Studio contact details changed since this form was loaded. Reload the settings and save again — the stale submission was refused.', 'aperture-core' ) ),
		);

		if ( ! isset( $notices[ $code ] ) ) {
			return;
		}
		[$type, $text] = $notices[ $code ];

		if ( 'upload_done' === $code || 'upload_partial' === $code || 'err_upload_failed' === $code ) {
			$ok   = isset( $_GET['ok'] ) ? absint( $_GET['ok'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display count for the flash notice.
			$fail = isset( $_GET['fail'] ) ? absint( $_GET['fail'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display count for the flash notice.
			if ( $ok > 0 || $fail > 0 ) {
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
