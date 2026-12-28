<?php
/**
 * Studio access policy.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Projects;

/** Account permissions. */
final readonly class Access {
	/**
	 * Initialize account permissions.
	 *
	 * @param int  $actor_id    User requesting access.
	 * @param int  $owner_id    Designated studio owner.
	 * @param bool $projects    Project capability.
	 * @param bool $payments    Payment capability.
	 * @param bool $delivery    Delivery capability.
	 * @param bool $settings    Settings capability.
	 */
	public function __construct(
		private int $actor_id,
		private int $owner_id,
		private bool $projects,
		private bool $payments,
		private bool $delivery,
		private bool $settings
	) {}

	/** Check owner identity. */
	public function is_owner(): bool {
		return $this->actor_id > 0 && $this->owner_id === $this->actor_id;
	}

	/** Check Projects screen access. */
	public function can_open_projects(): bool {
		return $this->actor_id > 0 && $this->owner_id > 0 && $this->projects;
	}

	/**
	 * Check project preparation access.
	 *
	 * @param bool $assigned Assignment to this project.
	 */
	public function can_prepare( bool $assigned ): bool {
		return $this->can_open_projects() && ( $this->is_owner() || $assigned );
	}

	/** Check project management access. */
	public function can_manage_projects(): bool {
		return $this->is_owner() && $this->projects;
	}

	/**
	 * Check delivery access.
	 *
	 * @param bool $assigned Assignment to this project.
	 */
	public function can_deliver( bool $assigned ): bool {
		return $this->delivery && $this->can_prepare( $assigned );
	}

	/** Check payment management access. */
	public function can_manage_payments(): bool {
		return $this->is_owner() && $this->payments;
	}

	/** Check settings access. */
	public function can_manage_settings(): bool {
		return $this->is_owner() && $this->settings;
	}
}
