<?php
/**
 * Studio details.
 *
 * @package ApertureCore
 */

namespace ApertureCore\WordPress;

use ApertureCore\Projects\Audit;
use RuntimeException;
use Throwable;

/** Owner onboarding and settings. */
final class Studio {
	private const OPTION = 'aperture_studio';

	/** Render the studio form. */
	public static function render(): void {
		if ( ! Setup::access()->can_manage_settings() ) {
			wp_die( esc_html__( 'Only the studio owner can view these settings.', 'aperture-core' ), '', 403 );
		}
		$stored  = get_option( self::OPTION, '' );
		$details = self::details( $stored );
		$raw     = maybe_serialize( $stored );
		if ( ! is_string( $raw ) ) {
			wp_die( esc_html__( 'Studio settings could not be verified. Check the saved contact before retrying.', 'aperture-core' ), '', 409 );
		}
		$revision = wp_hash( $raw, 'auth', 'sha256' );
		?>
		<div class="wrap">
			<h1><?php echo $details ? esc_html__( 'Studio Settings', 'aperture-core' ) : esc_html__( 'Set up your studio', 'aperture-core' ); ?></h1>
			<p><?php esc_html_e( 'These details appear on your Projects screen.', 'aperture-core' ); ?></p>
			<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
				<input type="hidden" name="action" value="aperture_save_studio">
				<input type="hidden" name="aperture_revision" value="<?php echo esc_attr( $revision ); ?>">
				<input type="hidden" name="request_id" value="<?php echo esc_attr( bin2hex( random_bytes( 16 ) ) ); ?>">
				<?php wp_nonce_field( 'aperture_save_studio' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="aperture_studio_name"><?php esc_html_e( 'Studio name', 'aperture-core' ); ?></label></th>
						<td><input class="regular-text" id="aperture_studio_name" name="aperture_studio_name" type="text" autocomplete="organization" required maxlength="191" value="<?php echo esc_attr( $details['name'] ?? '' ); ?>"></td>
					</tr>
					<tr>
						<th scope="row"><label for="aperture_support_email"><?php esc_html_e( 'Support email', 'aperture-core' ); ?></label></th>
						<td>
							<input class="regular-text" id="aperture_support_email" name="aperture_support_email" type="email" autocomplete="email" required maxlength="254" aria-describedby="aperture_support_help" value="<?php echo esc_attr( $details['support_email'] ?? '' ); ?>">
							<p id="aperture_support_help" class="description"><?php esc_html_e( 'Use the address you check for client questions.', 'aperture-core' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( $details ? __( 'Save Changes', 'aperture-core' ) : __( 'Finish setup', 'aperture-core' ) ); ?>
			</form>
		</div>
		<?php
	}

	/** Save verified owner settings. */
	public static function save(): void {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] || ! Setup::access()->can_manage_settings() ) {
			Audit::denied( 'studio.denied' );
			wp_die( esc_html__( 'Only the studio owner can save these settings.', 'aperture-core' ), '', 403 );
		}
		check_admin_referer( 'aperture_save_studio' );
		$name     = filter_input( INPUT_POST, 'aperture_studio_name', FILTER_UNSAFE_RAW );
		$email    = filter_input( INPUT_POST, 'aperture_support_email', FILTER_UNSAFE_RAW );
		$request  = filter_input( INPUT_POST, 'request_id', FILTER_UNSAFE_RAW );
		$revision = filter_input( INPUT_POST, 'aperture_revision', FILTER_UNSAFE_RAW );
		if ( ! is_string( $revision ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $revision ) ) {
			wp_die( esc_html__( 'Reload Studio Settings before saving.', 'aperture-core' ), '', 409 );
		}
		$name = is_string( $name ) ? trim( $name, ' ' ) : '';
		if ( ! is_string( $request ) || 1 !== preg_match( '/^[a-f0-9]{32}$/D', $request ) ) {
			wp_die( esc_html__( 'Reload Studio Settings before saving.', 'aperture-core' ), '', 409 );
		}
		if ( ! is_string( $email ) || ! self::valid( $name, $email ) ) {
			Feedback::correct(
				self::valid_name( $name ) ? 'aperture_support_email' : 'aperture_studio_name',
				array(
					'operation'              => 'studio.updated',
					'aperture_studio_name'   => $name,
					'aperture_support_email' => $email,
					'aperture_revision'      => $revision,
					'request_id'             => $request,
				)
			);
		}
		try {
			$result = self::store( $name, $email, $request, $revision );
		} catch ( RuntimeException $error ) {
			if ( 'denied' === $error->getMessage() ) {
				Audit::denied( 'studio.denied' );
			}
			wp_die( esc_html__( 'Studio settings could not be saved. Reload the form and try again.', 'aperture-core' ), '', 409 );
		}
		Feedback::redirect( 'aperture-core', $result );
	}

	/**
	 * Check the studio name.
	 *
	 * @param string $name Display name.
	 */
	private static function valid_name( string $name ): bool {
		return trim( $name, ' ' ) === $name && 1 === preg_match( '/^[^<>\p{Cc}]{1,191}$/uD', $name );
	}

	/**
	 * Check submitted and stored details.
	 *
	 * @param string $name Studio name.
	 * @param string $email Support email.
	 */
	private static function valid( string $name, string $email ): bool {
		return self::valid_name( $name )
			&& strlen( $email ) <= 254 && false !== filter_var( $email, FILTER_VALIDATE_EMAIL ) && is_email( $email ) === $email;
	}

	/**
	 * Commit a changed contact and its receipt together.
	 *
	 * @param string $name Studio name.
	 * @param string $email Support email.
	 * @param string $request Form identifier.
	 * @param string $revision Contact revision when opened.
	 * @throws RuntimeException Invalid permission or storage.
	 * @throws Throwable Unconfirmed change.
	 */
	private static function store( string $name, string $email, string $request, string $revision ): string {
		$db = new Database();
		$db->acquire();
		try {
			Schema::require_current( $db );
			if ( ! Setup::access()->can_manage_settings() ) {
				throw new RuntimeException( 'denied' );
			}
			$engine = $db->rows( 'SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $db->options );
			if ( 'InnoDB' !== ( $engine[0]['engine'] ?? '' ) ) {
				throw new RuntimeException( 'engine' );
			}
			$next  = maybe_serialize(
				array(
					'name'          => $name,
					'support_email' => $email,
				)
			);
			$actor = get_current_user_id();
			$audit = new Audit( $db, $actor, 'studio.updated', $request, hash( 'sha256', $next ) );
			$db->run( 'START TRANSACTION' );
			$old      = $db->option( self::OPTION );
			$replayed = null !== $audit->receipt();
			if ( ! $replayed && $old !== $next ) {
				if ( ! hash_equals( wp_hash( (string) $old, 'auth', 'sha256' ), $revision ) ) {
					throw new RuntimeException( 'stale' );
				}
				$db->persist( self::OPTION, $old, $next );
				$audit->append( $actor );
			}
			$db->run( 'COMMIT' );
			return $replayed ? 'replayed' : ( $old === $next ? 'unchanged' : 'saved' );
		} catch ( Throwable $failure ) {
			$db->run( 'ROLLBACK' );
			throw $failure;
		} finally {
			wp_cache_delete( self::OPTION, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			$db->release();
		}
	}

	/** Show the owner’s studio contact. */
	public static function summary(): void {
		$details = self::details( get_option( self::OPTION ) );
		?>
		<div class="card">
			<?php if ( $details ) : ?>
				<h2><?php echo esc_html( $details['name'] ); ?></h2>
				<p><?php esc_html_e( 'Support email', 'aperture-core' ); ?> <a href="<?php echo esc_url( 'mailto:' . $details['support_email'] ); ?>"><?php echo esc_html( $details['support_email'] ); ?></a></p>
			<?php else : ?>
				<h2><?php esc_html_e( 'Set up your studio', 'aperture-core' ); ?></h2>
				<p><?php esc_html_e( 'Add your studio name and support email.', 'aperture-core' ); ?></p>
			<?php endif; ?>
			<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=aperture-core-settings' ) ); ?>"><?php echo $details ? esc_html__( 'Edit studio details', 'aperture-core' ) : esc_html__( 'Continue setup', 'aperture-core' ); ?></a></p>
		</div>
		<?php
	}

	/**
	 * Read saved details.
	 *
	 * @param mixed $details Stored option.
	 * @return array{name:string,support_email:string}|null
	 */
	private static function details( mixed $details ): ?array {
		if ( ! is_array( $details ) || ! is_string( $details['name'] ?? null ) || ! is_string( $details['support_email'] ?? null ) || ! self::valid( $details['name'], $details['support_email'] ) ) {
			return null;
		}
		return array(
			'name'          => $details['name'],
			'support_email' => $details['support_email'],
		);
	}
}
