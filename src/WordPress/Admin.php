<?php
/**
 * Studio administration.
 *
 * @package ApertureCore
 */

namespace ApertureCore\WordPress;

use RuntimeException;

/** Admin screens. */
final class Admin {
	/**
	 * Verified studio character set.
	 *
	 * @var string
	 */
	private static string $charset = '';

	/**
	 * Register handlers on a verified schema.
	 *
	 * @throws RuntimeException Unverified owner.
	 */
	public static function start(): void {
		if ( wp_doing_ajax() ) {
			return;
		}
		$install = current_user_can( 'activate_plugins' ) && current_user_can( 'manage_options' );
		if ( $install ) {
			add_action( 'admin_post_aperture_retry', array( self::class, 'retry' ) );
		}
		try {
			$db      = new Database();
			$page    = filter_input( INPUT_GET, 'page', FILTER_UNSAFE_RAW );
			$studio  = is_string( $page ) && str_starts_with( $page, 'aperture-core' );
			$version = get_option( 'aperture_schema_version' );
			if ( $studio || ! in_array( $version, array( '1', '2' ), true ) || false !== get_option( 'aperture_schema_upgrade', false ) || 'claimed' !== get_option( Setup::STATE ) ) {
				Schema::ensure( $db );
				self::$charset = $db->charset;
			}
			if ( $install && '1' === $version ) {
				add_action(
					'admin_notices',
					static function () {
						?>
						<div class="notice notice-info">
							<p><?php esc_html_e( 'Back up the site and verify the restore before upgrading the studio database. You can keep working until you upgrade.', 'aperture-core' ); ?></p>
							<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
								<input type="hidden" name="action" value="aperture_retry">
								<?php wp_nonce_field( 'aperture_retry' ); ?>
								<?php submit_button( __( 'Upgrade studio database', 'aperture-core' ), 'secondary' ); ?>
							</form>
						</div>
						<?php
					}
				);
			}
			if ( $install && ! Setup::owner_id( $db ) && ! Setup::can_designate() ) {
				throw new RuntimeException( 'owner' );
			}
		} catch ( RuntimeException $error ) {
			if ( $install ) {
				$message = self::failure( $error->getMessage() );
				add_action(
					'admin_notices',
					static function () use ( $message ) {
						?>
						<div class="notice notice-error"><p><?php echo esc_html( $message ); ?></p>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="aperture_retry">
							<?php wp_nonce_field( 'aperture_retry' ); ?>
							<?php submit_button( __( 'Retry studio setup', 'aperture-core' ), 'secondary' ); ?>
						</form></div>
						<?php
					}
				);
			}
			return;
		}
		add_action( 'admin_menu', array( self::class, 'register' ) );
		foreach ( array( 'aperture_designate_owner', 'aperture_save_studio', 'aperture_save' ) as $action ) {
			add_action( 'admin_post_' . $action, array( self::class, 'check_action' ), 1 );
		}
		add_action( 'admin_post_aperture_designate_owner', array( Setup::class, 'designate' ) );
		add_action( 'admin_post_aperture_save_studio', array( Studio::class, 'save' ) );
		add_action( 'admin_post_aperture_save', array( Workspace::class, 'save' ) );
	}

	/** Inspect the schema only on a dispatched studio action. */
	public static function check_action(): void {
		if ( '' !== self::$charset ) {
			return;
		}
		try {
			Schema::ensure( new Database() );
		} catch ( RuntimeException ) {
			wp_die( esc_html__( 'Studio access is paused. Ask the site administrator to check setup.', 'aperture-core' ), '', 503 );
		}
	}

	/** Retry setup explicitly. */
	public static function retry(): void {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] || ! current_user_can( 'activate_plugins' ) || ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Studio setup requires a site administrator.', 'aperture-core' ), '', 403 );
		}
		check_admin_referer( 'aperture_retry' );
		try {
			Schema::ensure( new Database(), true );
		} catch ( RuntimeException $error ) {
			wp_die( esc_html( self::failure( $error->getMessage() ) ), '', 409 );
		}
		wp_safe_redirect( admin_url() );
		exit;
	}

	/**
	 * Explain setup failures.
	 *
	 * @param string $code Failure code.
	 */
	public static function failure( string $code ): string {
		if ( 'role' === $code ) {
			$role    = get_role( 'aperture_staff' );
			$missing = Setup::staff_role_status( $role->capabilities ?? array() )['missing'];
			return sprintf(
				/* translators: %s: Missing capabilities. */
				__( 'Studio Staff is missing required permissions (%s). Restore them before activation.', 'aperture-core' ),
				implode( ', ', $missing )
			);
		}
		return match ( $code ) {
			'pending' => __( 'Studio setup is incomplete. Check your backup and use Retry studio setup to continue.', 'aperture-core' ),
			'owner' => __( 'Aperture Core cannot verify ownership. Ask the site administrator to restore the original account and settings. Resume an interrupted claim with the original administrator.', 'aperture-core' ),
			'charset' => __( 'Aperture Core could not determine the database character set and collation. Ask the site administrator to verify DB_CHARSET, DB_COLLATE and the database defaults.', 'aperture-core' ),
			'collation' => __( 'The existing studio tables use a different collation. Ask the site administrator to compare the database defaults and WordPress settings with the original installation before retrying.', 'aperture-core' ),
			'busy' => __( 'Another studio update is running. Retry shortly.', 'aperture-core' ),
			'version' => __( 'The saved schema version is invalid or newer than this plugin. Check the installed release.', 'aperture-core' ),
			default => __( 'Aperture Core paused access. Verify the database and matching backup before retrying setup.', 'aperture-core' ),
		};
	}

	/** Register menus. */
	public static function register(): void {
		$access = Setup::access();
		$setup  = Setup::can_designate();
		if ( ! $setup && ! $access->can_open_projects() ) {
			return;
		}
		$capability = $setup ? 'manage_options' : 'aperture_manage_projects';
		add_menu_page(
			__( 'Projects', 'aperture-core' ),
			__( 'Aperture Core', 'aperture-core' ),
			$capability,
			'aperture-core',
			array( self::class, 'projects' ),
			'dashicons-camera'
		);
		add_submenu_page(
			'aperture-core',
			__( 'Projects', 'aperture-core' ),
			__( 'Projects', 'aperture-core' ),
			$capability,
			'aperture-core',
			array( self::class, 'projects' )
		);
		if ( $access->can_manage_projects() ) {
			add_submenu_page(
				'aperture-core',
				__( 'Clients', 'aperture-core' ),
				__( 'Clients', 'aperture-core' ),
				'aperture_manage_projects',
				'aperture-core-clients',
				array( self::class, 'clients' )
			);
		}
		if ( $access->can_manage_settings() ) {
			add_submenu_page(
				'aperture-core',
				__( 'Studio Settings', 'aperture-core' ),
				__( 'Studio Settings', 'aperture-core' ),
				'aperture_manage_settings',
				'aperture-core-settings',
				array( self::class, 'settings' )
			);
			add_submenu_page(
				'aperture-core',
				__( 'Studio activity', 'aperture-core' ),
				__( 'Activity', 'aperture-core' ),
				'aperture_manage_settings',
				'aperture-core-history',
				array( self::class, 'history' )
			);
			add_submenu_page(
				'aperture-core',
				__( 'Health', 'aperture-core' ),
				__( 'Health', 'aperture-core' ),
				'aperture_manage_settings',
				'aperture-core-health',
				array( self::class, 'health' )
			);
		}
	}

	/** Render Projects. */
	public static function projects(): void {
		if ( Setup::can_designate() ) {
			self::setup_form();
			return;
		}
		$access = Setup::access();
		if ( ! $access->can_open_projects() ) {
			wp_die( esc_html__( 'You cannot view studio projects.', 'aperture-core' ), '', 403 );
		}
		self::screen( static fn() => Workspace::render( $access ) );
	}

	/** Render Clients. */
	public static function clients(): void {
		self::screen( array( Workspace::class, 'clients' ) );
	}

	/** Render Studio Settings. */
	public static function settings(): void {
		self::screen( array( Studio::class, 'render' ) );
	}

	/** Render Activity. */
	public static function history(): void {
		self::screen( array( Workspace::class, 'history' ) );
	}

	/**
	 * Explain a failed studio read instead of ending in a fatal error.
	 *
	 * @param callable $render Screen renderer.
	 */
	private static function screen( callable $render ): void {
		try {
			$render();
		} catch ( RuntimeException $error ) {
			status_header( 503 );
			wp_die( esc_html( self::failure( $error->getMessage() ) ), '', 503 );
		}
	}

	/** Render owner confirmation. */
	private static function setup_form(): void {
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Set up Aperture Core', 'aperture-core' ); ?></h1>
			<div class="card">
				<h2><?php esc_html_e( 'Choose the studio owner', 'aperture-core' ); ?></h2>
				<p>
					<?php
					printf(
						/* translators: %s: Account login of the administrator. */
						esc_html__( 'You are signed in as %s. This account will manage your studio settings and projects.', 'aperture-core' ),
						esc_html( wp_get_current_user()->user_login )
					);
					?>
				</p>
				<p><?php esc_html_e( 'To choose someone else, sign in with their administrator account first. This version cannot transfer ownership.', 'aperture-core' ); ?></p>
				<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
					<input type="hidden" name="action" value="aperture_designate_owner">
					<?php wp_nonce_field( 'aperture_designate_owner' ); ?>
					<?php submit_button( __( 'Make this account the studio owner', 'aperture-core' ) ); ?>
				</form>
			</div>
		</div>
		<?php
	}

	/** Render Health. */
	public static function health(): void {
		if ( ! Setup::access()->can_manage_settings() ) {
			wp_die( esc_html__( 'Only the studio owner can view Health.', 'aperture-core' ), '', 403 );
		}
		$staff = get_role( 'aperture_staff' );
		$roles = Setup::staff_role_status( $staff->capabilities ?? array() );
		$rows  = array(
			__( 'WordPress', 'aperture-core' )         => get_bloginfo( 'version' ),
			__( 'PHP', 'aperture-core' )               => PHP_VERSION,
			__( 'PHP memory limit', 'aperture-core' )  => ini_get( 'memory_limit' ),
			__( 'HTTPS for this request', 'aperture-core' ) => is_ssl() ? __( 'Yes', 'aperture-core' ) : __( 'No', 'aperture-core' ),
			__( 'Studio Staff role', 'aperture-core' ) => $staff ? __( 'Registered', 'aperture-core' ) : __( 'Missing', 'aperture-core' ),
		);
		foreach ( array( 'imagick', 'sodium', 'mbstring', 'fileinfo', 'zip' ) as $extension ) {
			$rows[ $extension ] = extension_loaded( $extension ) ? __( 'Available', 'aperture-core' ) : __( 'Missing', 'aperture-core' );
		}
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Studio health', 'aperture-core' ); ?></h1>
			<?php if ( 'latin1' === strtolower( self::$charset ) ) : ?>
				<div class="notice notice-warning inline">
					<p><strong><?php esc_html_e( 'Limited character support', 'aperture-core' ); ?></strong></p>
					<p><?php esc_html_e( 'The studio tables use latin1. Some client names and project titles cannot be saved accurately. Ask your site administrator to back up the site and test a conversion to utf8mb4 before entering those names.', 'aperture-core' ); ?></p>
				</div>
			<?php endif; ?>
			<?php if ( $roles['missing'] ) : ?>
				<div class="notice notice-error inline">
					<p><?php esc_html_e( 'Restore these required Studio Staff permissions before reactivation.', 'aperture-core' ); ?></p>
					<p><code><?php echo esc_html( implode( ', ', $roles['missing'] ) ); ?></code></p>
				</div>
			<?php endif; ?>
			<?php if ( $roles['extra'] ) : ?>
				<div class="notice notice-warning inline">
					<p><strong><?php esc_html_e( 'Additional Studio Staff permissions', 'aperture-core' ); ?></strong></p>
					<p><code><?php echo esc_html( implode( ', ', $roles['extra'] ) ); ?></code></p>
					<p><?php esc_html_e( 'These permissions apply to the whole role. Review them with your site administrator. Aperture Core leaves them unchanged.', 'aperture-core' ); ?></p>
				</div>
			<?php endif; ?>
			<table class="widefat striped">
				<thead><tr><th scope="col"><?php esc_html_e( 'Requirement', 'aperture-core' ); ?></th><th scope="col"><?php esc_html_e( 'Current value', 'aperture-core' ); ?></th></tr></thead>
				<tbody>
					<?php foreach ( $rows as $name => $value ) : ?>
						<tr><th scope="row"><?php echo esc_html( $name ); ?></th><td><?php echo esc_html( (string) $value ); ?></td></tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php Workspace::recovery(); ?>
		</div>
		<?php
	}
}
