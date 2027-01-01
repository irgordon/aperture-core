<?php
/**
 * Private project details.
 *
 * @package Aperture
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

/**
 * Authorized project fields from Access::serve().
 *
 * @var array<string,string|null> $project
 * @var string|null $cover_url
 */
$aperture_stage = match ( $project['stage'] ) {
	'proposed'        => __( 'Session Proposal', 'aperture' ),
	'booking_pending' => __( 'Booking Pending', 'aperture' ),
	'booked'          => __( 'Booking Confirmed', 'aperture' ),
	default           => '',
};
?>
<?php if ( isset( $cover_url ) ) : ?>
	<img class="ap-cover" alt="" src="<?php echo esc_url( $cover_url ); ?>" style="object-position: <?php echo esc_attr( (int) $project['cover_x'] . '% ' . (int) $project['cover_y'] . '%' ); ?>">
<?php endif; ?>
<h1><?php echo esc_html( (string) $project['title'] ); ?></h1>
<p class="ap-stage"><?php echo esc_html( $aperture_stage ); ?></p>
<?php if ( ! empty( $project['session_type'] ) ) : ?>
	<p class="ap-lead"><?php echo esc_html( $project['session_type'] ); ?></p>
<?php endif; ?>
<?php if ( ! empty( $project['scheduled_at'] ) ) : ?>
	<p class="ap-lead"><?php echo esc_html( \Aperture\Invitation::local_time( (int) strtotime( $project['scheduled_at'] . ' UTC' ) ) ); ?></p>
<?php endif; ?>
<?php if ( ! empty( $project['location'] ) ) : ?>
	<p class="ap-lead"><?php echo esc_html( $project['location'] ); ?></p>
<?php endif; ?>
<?php if ( 'booking_pending' === $project['stage'] ) : ?>
	<?php
	$aperture_complete  = __( 'Complete', 'aperture' );
	$aperture_pending   = __( 'Pending', 'aperture' );
	$aperture_agreement = isset( $project['agreement_signed_at'] ) || isset( $project['agreement_waived_at'] );
	$aperture_deposit   = isset( $project['deposit_confirmed_at'] ) || isset( $project['deposit_waived_at'] );
	?>
	<dl class="ap-booking">
		<dt><?php esc_html_e( 'Agreement', 'aperture' ); ?></dt>
		<dd><?php echo esc_html( $aperture_agreement ? $aperture_complete : $aperture_pending ); ?></dd>
		<dt><?php esc_html_e( 'Deposit', 'aperture' ); ?></dt>
		<dd><?php echo esc_html( $aperture_deposit ? $aperture_complete : $aperture_pending ); ?></dd>
	</dl>
<?php endif; ?>
