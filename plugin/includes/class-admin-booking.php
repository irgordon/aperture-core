<?php
/**
 * Project lifecycle and booking controls.
 *
 * @package Aperture
 */

declare(strict_types=1);

namespace Aperture;

defined( 'ABSPATH' ) || exit;

/**
 * Render independent, project-scoped actions on Edit Project.
 */
final class Admin_Booking {

	/**
	 * Canonical destination for project updates.
	 *
	 * @param int $id Project ID.
	 */
	public static function url( int $id ): string {
		return admin_url( 'admin.php?page=aperture&action=edit&id=' . $id );
	}

	/**
	 * Show the last stage alongside any terminal outcome.
	 *
	 * @param string $stage   Current stage.
	 * @param string $outcome Terminal outcome, if any.
	 */
	public static function status( string $stage, string $outcome ): string {
		$labels = array(
			'inquiry'         => __( 'Inquiry', 'aperture' ),
			'proposed'        => __( 'Proposed', 'aperture' ),
			'booking_pending' => __( 'Booking pending', 'aperture' ),
			'booked'          => __( 'Booked', 'aperture' ),
			'declined'        => __( 'Declined', 'aperture' ),
			'cancelled'       => __( 'Cancelled', 'aperture' ),
		);
		$label  = $labels[ $stage ] ?? $stage;
		return isset( $labels[ $outcome ] ) ? $label . ' — ' . $labels[ $outcome ] : $label;
	}

	/**
	 * Bind the nonce to the decisions and date the photographer saw.
	 *
	 * @param Session $session Saved project.
	 * @param string  $action  Project action.
	 */
	public static function nonce_action( Session $session, string $action ): string {
		return 'aperture-' . $session->id . '-' . $action . '-' . implode( '|', $session->state );
	}

	/**
	 * Verify the specific decision before changing any lifecycle fields.
	 *
	 * @param Session $session Saved project.
	 * @param string  $action  Submitted action.
	 */
	public static function submit( Session $session, string $action ): true|\WP_Error {
		$nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::nonce_action( $session, $action ) ) ) {
			return Session::conflict();
		}
		if ( Session::terminal( $action ) && '1' !== ( $_POST['confirm_outcome'] ?? '' ) ) {
			return new \WP_Error( 'aperture_confirm_outcome', __( 'Confirm that you want to stop this project.', 'aperture' ) );
		}
		return $session->transition( $action );
	}

	/**
	 * Display saved state separately from unsaved project details.
	 *
	 * @param Session $session Saved project.
	 */
	public static function render( Session $session ): void {
		$state   = $session->state;
		$actions = $session->actions();
		$labels  = array(
			'proposed'             => __( 'Mark Proposed', 'aperture' ),
			'booking_pending'      => __( 'Move to Booking Pending', 'aperture' ),
			'booked'               => __( 'Confirm Booking', 'aperture' ),
			'declined'             => __( 'Decline Project', 'aperture' ),
			'cancelled'            => __( 'Cancel Booking', 'aperture' ),
			'agreement_signed_at'  => __( 'Record Agreement Signed', 'aperture' ),
			'agreement_waived_at'  => __( 'Waive Agreement', 'aperture' ),
			'deposit_confirmed_at' => __( 'Confirm Deposit', 'aperture' ),
			'deposit_waived_at'    => __( 'Waive Deposit', 'aperture' ),
		);
		?>
		<div class="postbox">
			<div class="inside">
				<h2><?php esc_html_e( 'Lifecycle & Booking', 'aperture' ); ?></h2>
				<p><strong><?php echo esc_html( self::status( (string) $state['stage'], (string) $state['outcome'] ) ); ?></strong></p>
				<?php
				foreach ( $actions as $action ) {
					if ( str_ends_with( $action, '_at' ) ) {
						self::button( $session, $action, $labels[ $action ] );
					}
				}
				if ( in_array( $state['stage'], array( 'booking_pending', 'booked' ), true ) ) {
					self::checklist( $state );
				}
				foreach ( $actions as $action ) {
					if ( ! str_ends_with( $action, '_at' ) ) {
						self::button( $session, $action, $labels[ $action ] );
					}
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * Distinguish verified events from booking-only waivers.
	 *
	 * @param array<string,string|null> $state Saved lifecycle fields.
	 */
	private static function checklist( array $state ): void {
		$missing   = __( 'Required', 'aperture' );
		$waived    = __( 'Waived for booking', 'aperture' );
		$date      = $state['scheduled_at'] ? get_date_from_gmt( $state['scheduled_at'], 'Y-m-d H:i' ) : __( 'Set a session date in Project Details first.', 'aperture' );
		$agreement = $state['agreement_waived_at'] ? $waived : $missing;
		$deposit   = $state['deposit_waived_at'] ? $waived : $missing;
		?>
		<ul class="ul-disc">
			<li><strong><?php esc_html_e( 'Session date', 'aperture' ); ?></strong> — <?php echo esc_html( $date ); ?></li>
			<li><strong><?php esc_html_e( 'Agreement', 'aperture' ); ?></strong> — <?php echo esc_html( $state['agreement_signed_at'] ? __( 'Signed', 'aperture' ) : $agreement ); ?></li>
			<li><strong><?php esc_html_e( 'Deposit', 'aperture' ); ?></strong> — <?php echo esc_html( $state['deposit_confirmed_at'] ? __( 'Confirmed', 'aperture' ) : $deposit ); ?></li>
		</ul>
		<?php
	}

	/**
	 * Give each decision its own form and require explicit terminal confirmation.
	 *
	 * @param Session $session Saved project.
	 * @param string  $action  Project action.
	 * @param string  $label   Button text.
	 */
	private static function button( Session $session, string $action, string $label ): void {
		$terminal = Session::terminal( $action );
		$class    = 'booked' === $action ? 'button button-primary' : 'button';
		?>
		<form method="post" action="<?php echo esc_url( self::url( $session->id ) . '&booking=' . $action ); ?>">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( self::nonce_action( $session, $action ) ) ); ?>">
			<?php if ( $terminal ) : ?>
				<p><label><input type="checkbox" name="confirm_outcome" value="1" required> <?php esc_html_e( 'I understand this permanently stops the project and revokes any active invitation.', 'aperture' ); ?></label></p>
			<?php endif; ?>
			<p><button type="submit" class="<?php echo esc_attr( $terminal ? 'button-link button-link-delete' : $class ); ?>" <?php disabled( 'booked' === $action && ! $session->ready() ); ?>><?php echo esc_html( $label ); ?></button></p>
		</form>
		<?php
	}
}
