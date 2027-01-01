<?php
/**
 * Project invitation credentials and delivery.
 *
 * @package Aperture
 */

declare(strict_types=1);

namespace Aperture;

defined( 'ABSPATH' ) || exit;

/**
 * One reusable credential per active project.
 */
final class Invitation {

	/**
	 * Only projects with a proposal or booking can be shared.
	 *
	 * @param array<string,string|null> $project Current session row.
	 */
	public static function eligible( array $project ): bool {
		return null === $project['outcome'] && in_array( $project['stage'], array( 'proposed', 'booking_pending', 'booked' ), true );
	}

	/**
	 * Check the live row on each private request.
	 *
	 * @param array<string,string|null> $project Current session row.
	 */
	public static function active( array $project ): bool {
		return self::eligible( $project ) && ! empty( $project['access_hash'] ) && null === $project['access_revoked_at']
			&& $project['access_expires_at'] > gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Replace the credential before sending a single copy to the confirmed client.
	 *
	 * @param array<string,string|null> $project Project and recipient.
	 * @param int                       $days    Lifetime in days.
	 * @return array{key:string,link:string,expires:string,sent:bool}|\WP_Error
	 */
	public static function issue( array $project, int $days ): array|\WP_Error {
		$email = (string) $project['email'];
		if ( ! self::eligible( $project ) || ! is_email( $email ) || sanitize_email( $email ) !== $email ) {
			return Session::conflict();
		}
		if ( $days < 1 || $days > 365 ) {
			return new \WP_Error( 'aperture_days', __( 'Enter a lifetime of 1 to 365 days.', 'aperture' ) );
		}

		$key     = sodium_bin2base64( random_bytes( 32 ), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING );
		$expiry  = time() + $days * DAY_IN_SECONDS;
		$changes = array(
			'access_hash'       => hash( 'sha256', $key ),
			'access_expires_at' => gmdate( 'Y-m-d H:i:s', $expiry ),
			'access_revoked_at' => null,
			'updated_at'        => gmdate( 'Y-m-d H:i:s' ),
		);
		if ( ! self::replace( $project, $changes ) ) {
			return Session::conflict();
		}

		$subdomain = Settings::subdomain();
		$link      = Router::origin( $subdomain ) . Router::session_path( $subdomain ) . $project['slug'] . '/#access=' . $key;
		$expires   = self::local_time( $expiry );
		$sent      = self::send( $project, $link, $key, $expires );
		return compact( 'key', 'link', 'expires', 'sent' );
	}

	/**
	 * Serialize issuance with client email edits. Never hold a lock during mail delivery.
	 *
	 * @param array<string,string|null> $project Project and confirmed recipient.
	 * @param array<string,string|null> $changes Replacement credential fields.
	 */
	private static function replace( array $project, array $changes ): bool {
		global $wpdb;
		if ( ! $wpdb instanceof \wpdb || false === $wpdb->query( 'START TRANSACTION' ) ) {
			return false;
		}
		$committed = false;
		try {
			$email = $wpdb->get_var( $wpdb->prepare( 'SELECT email FROM %i WHERE id = %d FOR UPDATE', $wpdb->prefix . 'aperture_clients', $project['client_id'] ) );
			if ( $email !== $project['email'] ) {
				return false;
			}
			$updated   = $wpdb->update( $wpdb->prefix . 'aperture_sessions', $changes, self::guard( $project ) );
			$committed = 1 === $updated && false !== $wpdb->query( 'COMMIT' );
			return $committed;
		} finally {
			if ( ! $committed ) {
				$wpdb->query( 'ROLLBACK' );
			}
		}
	}

	/**
	 * Bind writes to the project and credential seen by the photographer.
	 *
	 * @param array<string,string|null> $project Saved project.
	 * @return array<string,string|null>
	 */
	private static function guard( array $project ): array {
		return array_intersect_key( $project, array_flip( array( 'id', 'client_id', 'stage', 'outcome', 'access_hash', 'access_revoked_at' ) ) );
	}

	/**
	 * Revoke a current invitation without changing the project stage.
	 *
	 * @param array<string,string|null> $project Saved project.
	 */
	public static function revoke( array $project ): bool {
		global $wpdb;
		if ( ! $wpdb instanceof \wpdb || ! self::active( $project ) ) {
			return false;
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		return 1 === $wpdb->update(
			$wpdb->prefix . 'aperture_sessions',
			array(
				'access_revoked_at' => $now,
				'updated_at'        => $now,
			),
			self::guard( $project )
		);
	}

	/**
	 * Update the client and revoke outstanding invitations together.
	 *
	 * @param int                       $id    Client ID.
	 * @param string                    $email Previous address.
	 * @param array<string,string|null> $data  Validated client fields.
	 * @return int|false Revocation count or failure.
	 */
	public static function change_email( int $id, string $email, array $data ): int|false {
		global $wpdb;
		if ( ! $wpdb instanceof \wpdb || false === $wpdb->query( 'START TRANSACTION' ) ) {
			return false;
		}
		$committed = false;
		try {
			$where = array(
				'id'    => $id,
				'email' => $email,
			);
			if ( 1 !== $wpdb->update( $wpdb->prefix . 'aperture_clients', $data, $where ) ) {
				return false;
			}
			$count     = $wpdb->query(
				(string) $wpdb->prepare(
					'UPDATE %i SET access_revoked_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()
					WHERE client_id = %d AND access_hash IS NOT NULL AND access_revoked_at IS NULL
					AND outcome IS NULL AND access_expires_at > UTC_TIMESTAMP()',
					$wpdb->prefix . 'aperture_sessions',
					$id
				)
			);
			$committed = is_int( $count ) && false !== $wpdb->query( 'COMMIT' );
			return $committed ? $count : false;
		} finally {
			if ( ! $committed ) {
				$wpdb->query( 'ROLLBACK' );
			}
		}
	}

	/**
	 * Show the studio timezone at the given date, including daylight saving.
	 *
	 * @param int $timestamp UTC timestamp.
	 */
	public static function local_time( int $timestamp ): string {
		/* translators: Date, local time and timezone. */
		return (string) wp_date( __( 'F j, Y \\a\\t g:i a T', 'aperture' ), $timestamp );
	}

	/**
	 * Scope the display name to this message. Keep the configured sender address.
	 *
	 * @param array<string,string|null> $project Project and recipient.
	 * @param string                    $link    Full invitation link.
	 * @param string                    $key     Same credential for manual entry.
	 * @param string                    $expires Local expiry.
	 */
	private static function send( array $project, string $link, string $key, string $expires ): bool {
		$studio = sanitize_text_field( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) );
		$title  = sanitize_text_field( wp_specialchars_decode( (string) $project['title'], ENT_QUOTES ) );
		/* translators: 1: Studio name, 2: Project title. */
		$subject = sprintf( __( 'Your Session with %1$s — %2$s', 'aperture' ), $studio, $title );
		$body    = array(
			/* translators: %s: Client first name. */
			sprintf( __( 'Hi %s,', 'aperture' ), wp_specialchars_decode( (string) $project['first_name'], ENT_QUOTES ) ),
			/* translators: %s: Project title. */
			sprintf( __( 'Your private page for %s is ready. Open it on your phone or computer to review your session details and follow each step as your project comes together.', 'aperture' ), $title ),
			__( 'View Your Session', 'aperture' ) . "\n" . $link,
			__( 'If your browser asks for an access key, paste this code.', 'aperture' ) . "\n" . $key,
			/* translators: %s: Local expiry with timezone. */
			sprintf( __( 'Your link expires on %s. Anyone with this link can view your session page, so please share it only with people you would like included.', 'aperture' ), $expires ),
			__( 'Warmly,', 'aperture' ) . "\n" . $studio,
		);
		$sender  = static fn(): string => $studio;
		add_filter( 'wp_mail_from_name', $sender );
		try {
			return wp_mail( (string) $project['email'], $subject, implode( "\n\n", $body ) );
		} finally {
			remove_filter( 'wp_mail_from_name', $sender );
		}
	}
}
