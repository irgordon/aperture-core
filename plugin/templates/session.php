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
 * @var array{title:string,scheduled_at:?string,location:?string} $project
 */
?>
<h1><?php echo esc_html( $project['title'] ); ?></h1>
<?php if ( ! empty( $project['scheduled_at'] ) ) : ?>
	<p class="ap-lead"><?php echo esc_html( \Aperture\Invitation::local_time( (int) strtotime( $project['scheduled_at'] . ' UTC' ) ) ); ?></p>
<?php endif; ?>
<?php if ( ! empty( $project['location'] ) ) : ?>
	<p class="ap-lead"><?php echo esc_html( $project['location'] ); ?></p>
<?php endif; ?>
