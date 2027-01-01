<?php
/**
 * Project cover controls.
 *
 * @package Aperture
 */

declare(strict_types=1);

namespace Aperture;

defined( 'ABSPATH' ) || exit;

/**
 * Manage one optional private JPEG and its focal point.
 */
final class Admin_Cover {

	/**
	 * Bind the cover to the project being edited.
	 *
	 * @param Session                   $session Saved project.
	 * @param array<string,string|null> $record  Saved cover fields.
	 */
	public function __construct( private Session $session, private array $record ) {}

	/**
	 * Identify the cover and framing the photographer reviewed.
	 */
	private function scope(): string {
		return Admin_Booking::nonce_action( $this->session, 'cover-' . $this->record['cover_file'] . '-' . $this->record['cover_x'] . '-' . $this->record['cover_y'] );
	}

	/**
	 * Validate both coordinates before handling a replacement.
	 *
	 * @param \wpdb $db Site database.
	 */
	public function submit( \wpdb $db ): true|\WP_Error {
		$nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, $this->scope() ) || null !== $this->session->state['outcome'] ) {
			return Session::conflict();
		}
		$limits = array(
			'options' => array(
				'min_range' => 0,
				'max_range' => 100,
			),
		);
		$data   = array();
		foreach ( array( 'cover_x', 'cover_y' ) as $field ) {
			$value = isset( $_POST[ $field ] ) && is_string( $_POST[ $field ] ) ? sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) : '';
			$point = filter_var( $value, FILTER_VALIDATE_INT, $limits );
			if ( false === $point ) {
				return new \WP_Error( 'aperture_focal', __( 'Enter a whole number from 0 to 100 for each focal point.', 'aperture' ) );
			}
			$data[ $field ] = $point;
		}
		$upload = isset( $_FILES['cover'] ) && is_array( $_FILES['cover'] ) ? $_FILES['cover'] : array();
		$error  = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
		if ( UPLOAD_ERR_NO_FILE !== $error ) {
			$tmp   = $upload['tmp_name'] ?? '';
			$bytes = UPLOAD_ERR_OK === $error && is_string( $tmp ) ? Jpeg::prepare( $tmp ) : false;
			if ( false === $bytes ) {
				return new \WP_Error( 'aperture_jpeg', __( 'Choose a valid JPEG within the site upload and memory limits.', 'aperture' ) );
			}
			$file = Media::store( $this->session->id, $bytes );
			if ( false === $file ) {
				return new \WP_Error( 'aperture_storage', __( 'Could not save the cover. Check the private storage folder.', 'aperture' ) );
			}
			$data['cover_file'] = $file;
		} elseif ( false === Media::file( $this->session->id, (string) $this->record['cover_file'] ) ) {
			return new \WP_Error( 'aperture_missing', __( 'Choose a JPEG for the session cover.', 'aperture' ) );
		}
		return $this->save( $db, $data );
	}

	/**
	 * Remove the previous file only after switching to the new one.
	 *
	 * @param \wpdb                    $db   Site database.
	 * @param array<string,int|string> $data New framing and optional filename.
	 */
	private function save( \wpdb $db, array $data ): true|\WP_Error {
		$id    = $this->session->id;
		$where = array(
			'id'         => $id,
			'outcome'    => null,
			'cover_file' => $this->record['cover_file'],
			'cover_x'    => $this->record['cover_x'],
			'cover_y'    => $this->record['cover_y'],
		);
		if ( ! array_diff_assoc( $data, $where ) ) {
			return true;
		}
		$data['updated_at'] = current_time( 'mysql', true );
		$result             = $db->update( $db->prefix . 'aperture_sessions', $data, $where );
		if ( isset( $data['cover_file'] ) ) {
			Media::remove( $id, (string) ( 1 === $result ? $where['cover_file'] : $data['cover_file'] ) );
		}
		return 1 === $result ? true : Session::conflict();
	}

	/**
	 * Display the saved crop using a capability-protected preview.
	 */
	public function render(): void {
		if ( null !== $this->session->state['outcome'] ) {
			return;
		}
		$limit  = size_format( wp_max_upload_size() );
		$url    = Admin_Booking::url( $this->session->id );
		$exists = false !== Media::file( $this->session->id, (string) $this->record['cover_file'] );
		?>
		<div class="postbox">
			<div class="inside">
				<h2><?php esc_html_e( 'Session Cover', 'aperture' ); ?></h2>
				<?php if ( false === Media::root( Media::configured_root() ) ) : ?>
					<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=aperture-settings' ) ); ?>"><?php esc_html_e( 'Set up private storage in Settings', 'aperture' ); ?></a></p>
				<?php else : ?>
					<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( $url . '&cover=save' ); ?>">
						<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( $this->scope() ) ); ?>">
						<?php if ( $exists ) : ?>
							<img class="ap-preview" alt="<?php esc_attr_e( 'Current session cover', 'aperture' ); ?>" src="<?php echo esc_url( $url . '&cover=preview' ); ?>" style="object-position: <?php echo esc_attr( (int) $this->record['cover_x'] . '% ' . (int) $this->record['cover_y'] . '%' ); ?>">
						<?php endif; ?>
						<p><label><?php echo $exists ? esc_html__( 'Replace JPEG', 'aperture' ) : esc_html__( 'Upload JPEG', 'aperture' ); ?>
							<input type="file" name="cover" accept="image/jpeg" aria-describedby="aperture-cover-limit" <?php echo $exists ? '' : 'required'; ?>></label>
							<span class="description" id="aperture-cover-limit">
								<?php
								if ( false !== $limit ) {
									/* translators: %s: Maximum file size for this site. */
									printf( esc_html__( 'Maximum upload size: %s', 'aperture' ), esc_html( $limit ) );
								}
								?>
							</span>
						</p>
						<fieldset>
							<legend><?php esc_html_e( 'Focal point (%)', 'aperture' ); ?></legend>
							<label><?php esc_html_e( 'Horizontal', 'aperture' ); ?> <input class="small-text" type="number" name="cover_x" min="0" max="100" value="<?php echo esc_attr( (string) $this->record['cover_x'] ); ?>" required></label>
							<label><?php esc_html_e( 'Vertical', 'aperture' ); ?> <input class="small-text" type="number" name="cover_y" min="0" max="100" value="<?php echo esc_attr( (string) $this->record['cover_y'] ); ?>" required></label>
						</fieldset>
						<?php submit_button( __( 'Save Cover', 'aperture' ), 'secondary' ); ?>
					</form>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}
}
