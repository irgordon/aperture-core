<?php
/**
 * Project reference, invitation and storage settings.
 *
 * @package Aperture
 */

declare(strict_types=1);

namespace Aperture;

defined( 'ABSPATH' ) || exit;

/**
 * Manage the site settings through options.php.
 */
final class Settings {

	private const OPTION = 'aperture_settings';

	/**
	 * Register the single Aperture option.
	 */
	public static function register(): void {
		register_setting(
			self::OPTION,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( self::class, 'sanitize' ),
			)
		);
	}

	/**
	 * Return the prefix for new projects.
	 */
	public static function prefix(): string {
		$settings = get_option( self::OPTION );
		return is_array( $settings ) && is_string( $settings['reference_prefix'] ?? null ) ? $settings['reference_prefix'] : 'STUDIO';
	}

	/**
	 * Use the primary site until the studio enables the client subdomain.
	 */
	public static function subdomain(): bool {
		$settings = get_option( self::OPTION );
		return is_array( $settings ) && 'subdomain' === ( $settings['preferred_link_style'] ?? '' );
	}

	/**
	 * Keep the previous value for invalid settings.
	 *
	 * @param mixed $input Unslashed option value from the Settings API.
	 * @return array{reference_prefix:string,preferred_link_style:string,storage_root:string}
	 */
	public static function sanitize( mixed $input ): array {
		Admin::require_origin();
		$value  = is_array( $input ) ? $input['reference_prefix'] ?? null : null;
		$prefix = is_string( $value ) ? strtoupper( trim( $value ) ) : '';
		if ( ! preg_match( '/^[A-Z0-9][A-Z0-9-]{1,11}$/D', $prefix ) ) {
			add_settings_error( self::OPTION, 'invalid_prefix', __( 'Use 2–12 letters, numbers or hyphens. Start with a letter or number.', 'aperture' ) );
			$prefix = self::prefix();
		}
		$path = is_array( $input ) ? $input['storage_root'] ?? null : null;
		$path = is_string( $path ) ? trim( $path ) : Media::configured_root();
		$root = '' === $path ? '' : Media::root( $path );
		if ( false === $root || ( '' !== $root && ! wp_is_writable( $root ) ) ) {
			add_settings_error( self::OPTION, 'invalid_root', __( 'Choose an existing, writable folder outside all public web directories.', 'aperture' ) );
			$root = Media::configured_root();
		}
		$subdomain = is_array( $input ) && 'subdomain' === ( $input['preferred_link_style'] ?? '' );
		return array(
			'reference_prefix'     => $prefix,
			'storage_root'         => $root,
			'preferred_link_style' => $subdomain ? 'subdomain' : 'path',
		);
	}

	/**
	 * Display the reference format without assigning a new reference.
	 */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'This page is unavailable.', 'aperture' ), 403 );
		}
		$prefix = self::prefix();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Aperture Settings', 'aperture' ); ?></h1>
			<?php settings_errors(); ?>
			<form method="post" action="options.php">
				<?php settings_fields( self::OPTION ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="reference_prefix"><?php esc_html_e( 'Project reference prefix', 'aperture' ); ?></label></th>
						<td>
							<input class="regular-text" id="reference_prefix" name="aperture_settings[reference_prefix]" value="<?php echo esc_attr( $prefix ); ?>" required minlength="2" maxlength="12" aria-describedby="reference-example">
							<p class="description" id="reference-example">
								<?php
								/* translators: %s: Example project reference. */
								printf( esc_html__( 'New projects only. Example: %s', 'aperture' ), esc_html( $prefix . '-' . current_datetime()->format( 'Y' ) . '-0001' ) );
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="preferred_link_style"><?php esc_html_e( 'Invitation address', 'aperture' ); ?></label></th>
						<td>
							<select id="preferred_link_style" name="aperture_settings[preferred_link_style]">
								<option value="path"><?php echo esc_html( home_url( '/clients/' ) ); ?></option>
								<option value="subdomain" <?php selected( self::subdomain() ); ?>><?php echo esc_html( Router::origin( true ) . '/' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="storage_root"><?php esc_html_e( 'Private storage folder', 'aperture' ); ?></label></th>
						<td>
							<input class="regular-text" id="storage_root" name="aperture_settings[storage_root]" value="<?php echo esc_attr( Media::configured_root() ); ?>" aria-describedby="storage-help">
							<p class="description" id="storage-help"><?php esc_html_e( 'Enter the full path to a writable folder outside all public web directories. Changing this path does not move existing covers.', 'aperture' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
