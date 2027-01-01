<?php
/**
 * Anonymous invitation entry.
 *
 * @package Aperture
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

/**
 * Anonymous form values from Access::prompt().
 *
 * @var string $action
 * @var string $token
 * @var bool   $invalid
 */
?>
<h1><?php esc_html_e( 'Private Client Session', 'aperture' ); ?></h1>
<p id="ap-opening" class="ap-lead" role="status" hidden><?php esc_html_e( 'Opening your session…', 'aperture' ); ?></p>
<form method="post" id="ap-access" action="<?php echo esc_url( $action ); ?>">
	<?php if ( $invalid ) : ?>
		<p class="ap-lead" id="ap-help" role="alert">
			<?php
			/* translators: %s: Studio name. */
			printf( esc_html__( 'This session link is no longer active, or the access key was not recognized. Check the key in your latest email or contact %s for a new invitation.', 'aperture' ), esc_html( get_bloginfo( 'name' ) ) );
			?>
		</p>
	<?php else : ?>
		<p class="ap-lead" id="ap-help"><?php esc_html_e( 'Enter the access key from your invitation email to open your session.', 'aperture' ); ?></p>
	<?php endif; ?>
	<input type="hidden" name="token" value="<?php echo esc_attr( $token ); ?>">
	<label for="ap-key"><?php esc_html_e( 'Access key', 'aperture' ); ?></label>
	<input id="ap-key" name="key" type="text" autocomplete="off" autocapitalize="none" spellcheck="false" aria-describedby="ap-help" required>
	<button type="submit"><?php esc_html_e( 'View Session', 'aperture' ); ?></button>
</form>
