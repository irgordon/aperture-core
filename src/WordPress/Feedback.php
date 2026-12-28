<?php
/**
 * Studio form feedback.
 *
 * @package ApertureCore
 */

namespace ApertureCore\WordPress;

/** Return a private correction form or a one-use outcome. */
final class Feedback {
	/**
	 * Redirect after the transaction has finished.
	 *
	 * @param string $page Destination slug.
	 * @param string $result Committed outcome.
	 */
	public static function redirect( string $page, string $result ): never {
		$token = bin2hex( random_bytes( 16 ) );
		$url   = admin_url( 'admin.php?page=' . $page );
		if ( set_transient( self::key( $token ), $result, 120 ) ) {
			$url = add_query_arg( 'aperture_notice', $token, $url );
		}
		wp_safe_redirect( $url, 303 );
		exit;
	}

	/**
	 * Bind a random notice to this user and login.
	 *
	 * @param string $token Redirect token.
	 */
	private static function key( string $token ): string {
		return 'aperture_notice_' . wp_hash( get_current_user_id() . ':' . wp_get_session_token() . ':' . $token );
	}

	/** Show only a server-recorded result once. */
	public static function notice(): void {
		$token = filter_input( INPUT_GET, 'aperture_notice', FILTER_UNSAFE_RAW );
		if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9]{32}$/D', $token ) ) {
			return;
		}
		$key     = self::key( $token );
		$message = match ( get_transient( $key ) ) {
			'saved' => __( 'Studio change recorded.', 'aperture-core' ),
			'unchanged' => __( 'No changes were needed.', 'aperture-core' ),
			'replayed' => __( 'This request was already processed. No new change was made.', 'aperture-core' ),
			default => '',
		};
		if ( '' !== $message && delete_transient( $key ) ) {
			echo '<div class="notice notice-success inline" role="status"><p>' . esc_html( $message ) . '</p></div>';
		}
	}

	/**
	 * Keep corrections in the response and retain the original concurrency checks.
	 *
	 * @param string              $field Rejected field.
	 * @param array<string,mixed> $input Submitted values.
	 */
	public static function correct( string $field, array $input ): never {
		$operation = $input['operation'] ?? '';
		$studio    = 'studio.updated' === $operation;
		$visible   = match ( $operation ) {
			'client.created', 'client.updated' => array( 'name', 'email' ),
			'project.created' => array( 'title' ),
			'project.updated' => array( 'title', 'client_id' ),
			'studio.updated' => array( 'aperture_studio_name', 'aperture_support_email' ),
			default => array(),
		};
		if ( ! in_array( $field, $visible, true ) ) {
			wp_die( esc_html__( 'The form reference is invalid. Reload the studio page and select the record again.', 'aperture-core' ), '', 409 );
		}
		$hidden = match ( $operation ) {
			'client.updated' => array( 'client_id', 'version' ),
			'project.created' => array( 'client_id' ),
			'project.updated' => array( 'project_id', 'version' ),
			'studio.updated' => array( 'aperture_revision' ),
			default => array(),
		};
		$hidden[] = 'request_id';
		$action   = $studio ? 'aperture_save_studio' : 'aperture_save';
		$labels   = array(
			'name'                   => __( 'Client name', 'aperture-core' ),
			'email'                  => __( 'Client email', 'aperture-core' ),
			'title'                  => __( 'Project title', 'aperture-core' ),
			'client_id'              => __( 'Client ID', 'aperture-core' ),
			'aperture_studio_name'   => __( 'Studio name', 'aperture-core' ),
			'aperture_support_email' => __( 'Support email', 'aperture-core' ),
		);
		$help     = match ( $field ) {
			'email', 'aperture_support_email' => __( 'Enter a valid email address without surrounding spaces, up to 254 bytes.', 'aperture-core' ),
			'client_id' => __( 'Enter an existing client ID from Clients. Use a positive number without spaces or leading zeros.', 'aperture-core' ),
			default => __( 'Enter 1 to 191 characters without angle brackets or control characters.', 'aperture-core' ),
		};
		status_header( $studio ? 400 : 409 );
		nocache_headers();
		?>
		<!doctype html>
		<html <?php language_attributes(); ?>>
		<head>
			<meta charset="<?php bloginfo( 'charset' ); ?>">
			<meta name="viewport" content="width=device-width, initial-scale=1">
			<title><?php esc_html_e( 'Correct the studio form', 'aperture-core' ); ?></title>
		</head>
		<body>
		<main>
			<h1><?php esc_html_e( 'Review your changes', 'aperture-core' ); ?></h1>
			<p id="aperture-error" role="alert"><strong><?php echo esc_html( $labels[ $field ] ); ?></strong> <?php echo esc_html( $help ); ?></p>
			<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
				<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
				<?php wp_nonce_field( $action, '_wpnonce', false ); ?>
				<?php if ( ! $studio ) : ?>
					<input type="hidden" name="operation" value="<?php echo esc_attr( (string) $operation ); ?>">
				<?php endif; ?>
				<?php foreach ( $hidden as $key ) : ?>
					<input type="hidden" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( self::value( $input[ $key ] ?? null ) ); ?>">
				<?php endforeach; ?>
				<?php foreach ( $visible as $key ) : ?>
					<?php $email = in_array( $key, array( 'email', 'aperture_support_email' ), true ); ?>
					<p><label><?php echo esc_html( $labels[ $key ] ); ?><br>
						<input name="<?php echo esc_attr( $key ); ?>" type="<?php echo $email ? 'email' : 'text'; ?>"
							required maxlength="<?php echo $email ? '254' : '191'; ?>"
							value="<?php echo esc_attr( self::value( $input[ $key ] ?? null ) ); ?>"
							<?php if ( $key === $field ) : ?>
								aria-invalid="true" aria-describedby="aperture-error" autofocus
							<?php endif; ?>>
					</label></p>
				<?php endforeach; ?>
				<button type="submit"><?php esc_html_e( 'Save corrections', 'aperture-core' ); ?></button>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=aperture-core' ) ); ?>"><?php esc_html_e( 'Cancel', 'aperture-core' ); ?></a>
			</form>
		</main>
		</body>
		</html>
		<?php
		exit;
	}

	/**
	 * Limit reflected text before attribute escaping.
	 *
	 * @param mixed $value Submitted field.
	 */
	private static function value( mixed $value ): string {
		return is_string( $value ) && strlen( $value ) <= 764 && ! preg_match( '/\p{Cc}/u', $value ) ? $value : '';
	}
}
