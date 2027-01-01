<?php
/**
 * Standalone portal page, independent of the active theme.
 *
 * @package Aperture
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

wp_enqueue_style( 'aperture-portal', plugins_url( 'assets/portal.css', \Aperture\FILE ), array(), \Aperture\VERSION );
if ( isset( $token ) || isset( $project ) ) {
	wp_enqueue_script( 'aperture-portal', plugins_url( 'assets/portal.js', \Aperture\FILE ), array(), \Aperture\VERSION, false );
}
?>
<!doctype html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<title><?php echo esc_html( __( 'Client galleries', 'aperture' ) . ' — ' . get_bloginfo( 'name' ) ); ?></title>
	<?php
	if ( isset( $token ) || isset( $project ) ) {
		wp_print_scripts( 'aperture-portal' );
	}
	wp_print_styles( 'aperture-portal' );
	?>
</head>
<body class="ap-portal">
	<main class="ap-entrance">
		<p class="ap-eyebrow"><?php echo esc_html( get_bloginfo( 'name' ) ); ?></p>
		<?php if ( isset( $token ) ) : ?>
			<?php require __DIR__ . '/access.php'; ?>
		<?php elseif ( isset( $project ) ) : ?>
			<?php require __DIR__ . '/session.php'; ?>
		<?php else : ?>
			<h1><?php esc_html_e( 'Client galleries', 'aperture' ); ?></h1>
			<p class="ap-lead"><?php esc_html_e( 'Open the private link in your invitation email.', 'aperture' ); ?></p>
		<?php endif; ?>
	</main>
</body>
</html>
