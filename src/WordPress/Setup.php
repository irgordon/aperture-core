<?php
/**
 * Studio setup.
 *
 * @package ApertureCore
 */

namespace ApertureCore\WordPress;

use ApertureCore\Projects\Access;
use ApertureCore\Projects\Audit;
use RuntimeException;

/** Roles and owner designation. */
final class Setup {
	private const OWNER = 'aperture_owner_id';
	public const STATE  = 'aperture_owner_state';
	private const CAPS  = array(
		'aperture_manage_projects',
		'aperture_manage_payments',
		'aperture_manage_delivery',
		'aperture_manage_settings',
	);

	private const STAFF_DEFAULTS = array(
		'read'                     => true,
		'aperture_manage_projects' => true,
	);

	/**
	 * Provision Studio Staff.
	 *
	 * @throws RuntimeException Incomplete role.
	 */
	public static function activate(): void {
		$role = get_role( 'aperture_staff' );
		if ( null === $role ) {
			$role = add_role( 'aperture_staff', __( 'Studio Staff', 'aperture-core' ), self::STAFF_DEFAULTS );
		}
		if ( null === $role ) {
			throw new RuntimeException( 'role' );
		}
		$missing = self::staff_role_status( $role->capabilities )['missing'];
		if ( $missing ) {
			throw new RuntimeException( 'role' );
		}
	}

	/**
	 * Compare role grants.
	 *
	 * @param array<string, bool> $capabilities WordPress role entries.
	 * @return array{missing: list<string>, extra: list<string>}
	 */
	public static function staff_role_status( array $capabilities ): array {
		$enabled = array_filter( $capabilities );
		$extra   = array_keys( array_diff_key( $enabled, self::STAFF_DEFAULTS ) );
		sort( $extra, SORT_STRING );

		return array(
			'missing' => array_keys( array_diff_key( self::STAFF_DEFAULTS, $enabled ) ),
			'extra'   => $extra,
		);
	}

	/**
	 * Initialize ownership before table creation.
	 *
	 * @param Database $db Site session.
	 * @param bool     $active Explicit activation.
	 * @throws RuntimeException Unverified owner.
	 */
	public static function initialize( Database $db, bool $active ): void {
		$state = $db->option( self::STATE );
		$owner = $db->option( self::OWNER );
		if ( null === $owner && ( 'unclaimed' === $state || ( null === $state && $active && null === get_role( 'aperture_staff' ) ) ) ) {
			$expected = 'unclaimed';
		} elseif ( self::valid_owner( $owner ) ) {
			$expected = 'claimed';
		} else {
			throw new RuntimeException( 'owner' );
		}
		if ( null === $state ) {
			$db->persist( self::STATE, null, $expected );
		} elseif ( $state !== $expected ) {
			throw new RuntimeException( 'owner' );
		}
	}

	/**
	 * Resolve an existing WordPress owner.
	 *
	 * @param string|null $value Stored ID.
	 */
	private static function valid_owner( ?string $value ): int {
		$id = (int) $value;
		return $id > 0 && (string) $id === $value && get_userdata( $id ) ? $id : 0;
	}

	/** Check native administration rights. */
	private static function administrator(): bool {
		return get_current_user_id() > 0 && current_user_can( 'manage_options' ) && current_user_can( 'promote_users' );
	}

	/** Check designation eligibility. */
	public static function can_designate(): bool {
		if ( ! self::administrator() ) {
			return false;
		}
		$db    = new Database();
		$state = $db->option( self::STATE );
		$owner = $db->option( self::OWNER );
		if ( 'unclaimed' === $state ) {
			return null === $owner && Schema::empty_studio( $db );
		}
		$id = get_current_user_id();
		return ( null === $owner || (string) $id === $owner )
			&& 1 === preg_match( '/^claiming:' . $id . ':[a-f0-9]{32}$/D', (string) $state );
	}

	/**
	 * Verify the owner mapping.
	 *
	 * @param Database $db Site database.
	 */
	public static function owner_id( Database $db ): int {
		return 'claimed' === $db->option( self::STATE ) ? self::valid_owner( $db->option( self::OWNER ) ) : 0;
	}

	/** Resolve current access. */
	public static function access(): Access {
		return new Access(
			get_current_user_id(),
			self::owner_id( new Database() ),
			current_user_can( 'aperture_manage_projects' ),
			current_user_can( 'aperture_manage_payments' ),
			current_user_can( 'aperture_manage_delivery' ) && ! empty( wp_get_current_user()->caps['aperture_manage_delivery'] ),
			current_user_can( 'aperture_manage_settings' )
		);
	}

	/** Check recovery eligibility. */
	public static function can_recover(): bool {
		return self::administrator() && self::access()->is_owner() && self::granted();
	}

	/** Verify individual and effective grants. */
	private static function granted(): bool {
		$stored = get_userdata( get_current_user_id() );
		foreach ( self::CAPS as $capability ) {
			if ( empty( $stored->caps[ $capability ] ) || ! current_user_can( $capability ) ) {
				return false;
			}
		}
		return true;
	}

	/** Handle owner confirmation. */
	public static function designate(): void {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] || ! self::can_designate() ) {
			wp_die( esc_html__( 'This account cannot set the studio owner.', 'aperture-core' ), '', 403 );
		}
		check_admin_referer( 'aperture_designate_owner' );
		try {
			$db = new Database();
			$db->acquire();
			try {
				self::claim( $db );
			} finally {
				$db->release();
			}
		} catch ( RuntimeException $error ) {
			wp_die( esc_html__( 'Setup could not finish. Check permissions and retry with the same account.', 'aperture-core' ), '', 409 );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=aperture-core-settings' ) );
		exit;
	}

	/**
	 * Resume a locked designation.
	 *
	 * @param Database $db Site session.
	 * @throws RuntimeException Incomplete claim.
	 */
	private static function claim( Database $db ): void {
		Schema::require_current( $db );
		if ( ! self::can_designate() ) {
			throw new RuntimeException( 'denied' );
		}
		$user  = wp_get_current_user();
		$state = (string) $db->option( self::STATE );
		if ( 'unclaimed' === $state ) {
			$state = 'claiming:' . $user->ID . ':' . bin2hex( random_bytes( 16 ) );
			$db->persist( self::STATE, 'unclaimed', $state );
		}
		$previous = $user->caps;
		foreach ( self::CAPS as $capability ) {
			$user->add_cap( $capability );
		}
		if ( ! self::granted() ) {
			foreach ( self::CAPS as $capability ) {
				if ( isset( $previous[ $capability ] ) ) {
					$user->add_cap( $capability, (bool) $previous[ $capability ] );
				} else {
					$user->remove_cap( $capability );
				}
			}
			throw new RuntimeException( 'grant' );
		}
		if ( null === $db->option( self::OWNER ) ) {
			$db->persist( self::OWNER, null, (string) $user->ID );
		}
		if ( (string) $user->ID !== $db->option( self::OWNER ) ) {
			throw new RuntimeException( 'owner' );
		}
		$audit = new Audit( $db, $user->ID, 'owner.claimed', substr( $state, -32 ), hash( 'sha256', 'owner.claimed:' . $user->ID ) );
		if ( null === $audit->receipt() ) {
			$audit->append( $user->ID );
		}
		$db->persist( self::STATE, $state, 'claimed' );
	}
}
