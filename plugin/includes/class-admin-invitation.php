<?php
/**
 * Private invitation controls.
 *
 * @package Aperture
 */

declare(strict_types=1);

namespace Aperture;

defined( 'ABSPATH' ) || exit;

/**
 * Keep the plaintext invitation in the issuing request only.
 */
final class Admin_Invitation {

	/**
	 * One-time display values.
	 *
	 * @var array{key:string,link:string,expires:string,sent:bool}|null
	 */
	private ?array $copy = null;

	/**
	 * Bind the panel to its project and recipient.
	 *
	 * @param array<string,string|null> $project Saved project with client details.
	 */
	public function __construct( private array $project ) {}

	/**
	 * Reject resubmission after replacement, revocation or recipient changes.
	 *
	 * @param string $action Invitation operation.
	 */
	private function scope( string $action ): string {
		$row = $this->project;
		return implode( '|', array( 'aperture-invite', $action, $row['id'], $row['client_id'], $row['email'], $row['stage'], $row['access_hash'], $row['access_revoked_at'] ) );
	}

	/**
	 * Redirect revocations only. The new key cannot survive a redirect.
	 *
	 * @param string $action Invitation operation.
	 * @return bool|\WP_Error Whether to redirect, or an error.
	 */
	public function submit( string $action ): bool|\WP_Error {
		$nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, $this->scope( $action ) ) ) {
			return Session::conflict();
		}
		if ( 'revoke' === $action ) {
			return Invitation::revoke( $this->project ) ? true : Session::conflict();
		}
		if ( 'issue' !== $action ) {
			return Session::conflict();
		}

		$days   = isset( $_POST['days'] ) && is_string( $_POST['days'] ) ? sanitize_text_field( wp_unslash( $_POST['days'] ) ) : '';
		$result = Invitation::issue( $this->project, (int) filter_var( $days, FILTER_VALIDATE_INT ) );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		header( 'Cache-Control: private, no-store' );
		wp_enqueue_script( 'aperture-copy', plugins_url( 'assets/admin.js', FILE ), array(), VERSION, true );
		$this->copy = $result;
		return false;
	}

	/**
	 * Display recipient, expiry and available actions.
	 */
	public function render(): void {
		$row = $this->project;
		if ( ! Invitation::eligible( $row ) ) {
			return;
		}
		$url = Admin_Booking::url( (int) $row['id'] );
		?>
		<div class="postbox">
			<div class="inside">
				<h2><?php esc_html_e( 'Private Access', 'aperture' ); ?></h2>
				<p><?php echo esc_html( $row['first_name'] . ' ' . $row['last_name'] . ' — ' . $row['email'] ); ?></p>
				<?php
				if ( $this->copy ) {
					$this->display_copy( $url, $this->copy );
				} else {
					$this->controls( $url );
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render a separate form for revocation so expiry validation never blocks it.
	 *
	 * @param string $url Project edit URL.
	 */
	private function controls( string $url ): void {
		$row    = $this->project;
		$active = Invitation::active( $row );
		$status = match ( true ) {
			empty( $row['access_hash'] ) => __( 'Not issued', 'aperture' ),
			isset( $row['access_revoked_at'] ) => __( 'Revoked', 'aperture' ),
			! $active => __( 'Expired', 'aperture' ),
			default => __( 'Active until', 'aperture' ) . ' ' . Invitation::local_time( (int) strtotime( $row['access_expires_at'] . ' UTC' ) ),
		};
		?>
		<p><strong><?php echo esc_html( $status ); ?></strong></p>
		<form method="post" action="<?php echo esc_url( $url . '&invitation=issue' ); ?>">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( $this->scope( 'issue' ) ) ); ?>">
			<label><?php esc_html_e( 'Expires in', 'aperture' ); ?> <input name="days" class="small-text" type="number" min="1" max="365" value="30" required> <?php esc_html_e( 'days', 'aperture' ); ?></label>
			<?php submit_button( $active ? __( 'Regenerate & Send', 'aperture' ) : __( 'Send Invitation', 'aperture' ), 'secondary', '', false ); ?>
			<?php if ( $active ) : ?>
				<p class="description"><?php esc_html_e( 'Sends a new email and deactivates the previous link immediately.', 'aperture' ); ?></p>
			<?php endif; ?>
		</form>
		<?php if ( $active ) : ?>
			<form method="post" action="<?php echo esc_url( $url . '&invitation=revoke' ); ?>">
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( $this->scope( 'revoke' ) ) ); ?>">
				<p><button type="submit" class="button-link button-link-delete"><?php esc_html_e( 'Revoke Access', 'aperture' ); ?></button></p>
			</form>
		<?php endif; ?>
		<?php
	}

	/**
	 * Provide manual sharing even when mail delivery could not start.
	 *
	 * @param string                                                 $url  Project edit URL.
	 * @param array{key:string,link:string,expires:string,sent:bool} $copy Issue result.
	 */
	private function display_copy( string $url, array $copy ): void {
		$message = $copy['sent']
			/* translators: %s: Client email. */
			? sprintf( __( 'Invitation accepted for sending to %s.', 'aperture' ), $this->project['email'] )
			: __( 'Email could not be sent. Copy the invitation below to share it manually.', 'aperture' );
		wp_admin_notice(
			esc_html( $message ),
			array(
				'type'               => $copy['sent'] ? 'success' : 'warning',
				'additional_classes' => array( 'inline' ),
			)
		);
		?>
		<div data-aperture-copy="<?php echo esc_url( $url ); ?>">
			<p><?php esc_html_e( 'Copy the link or access key now. They are shown only once.', 'aperture' ); ?></p>
			<?php
			foreach ( array(
				'link' => __( 'Private link', 'aperture' ),
				'key'  => __( 'Access key', 'aperture' ),
			) as $field => $label ) :
				?>
				<p>
					<label><?php echo esc_html( $label ); ?> <input type="text" class="regular-text" readonly value="<?php echo esc_attr( $copy[ $field ] ); ?>"></label>
					<button type="button" class="button hide-if-no-js" data-copied="<?php esc_attr_e( 'Copied', 'aperture' ); ?>"><?php esc_html_e( 'Copy', 'aperture' ); ?></button>
				</p>
			<?php endforeach; ?>
			<p><?php echo esc_html( __( 'Expires', 'aperture' ) . ' ' . $copy['expires'] ); ?></p>
			<a href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'Done', 'aperture' ); ?></a>
		</div>
		<?php
	}
}
