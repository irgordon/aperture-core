<?php
/**
 * Privacy exporter, eraser, and retention maintenance for Aperture Core.
 *
 * @package ApertureCore
 */

declare(strict_types=1);

namespace ApertureCore;

defined( 'ABSPATH' ) || exit;

/**
 * WordPress personal-data exporter/eraser integration and daily retention maintenance.
 */
final class Privacy {

	/** Rows of client comments cleared per eraser page. */
	private const ERASER_PAGE_SIZE = 50;

	/** Days a terminal (expired/consumed/revoked) token row is kept before purge. */
	private const TOKEN_RETENTION_DAYS = 30;

	/**
	 * Register.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'register_eraser' ) );
		add_action( 'aperture_core_daily_maintenance', array( self::class, 'daily_maintenance' ) );
		add_action( 'admin_init', array( self::class, 'register_policy_content' ) );
	}

	// ------------------------------------------------------------------
	// Registration (shapes verified against WP 7.2 core: the registration
	// arrays mirror wp_register_comment_personal_data_exporter() /
	// wp_register_comment_personal_data_eraser() in wp-includes/comment.php).
	// ------------------------------------------------------------------

	/**
	 * Register exporter.
	 *
	 * @param array<string, mixed> $exporters Exporters.
	 * @return array<string, mixed>
	 */
	public static function register_exporter( array $exporters ): array {
		$exporters['aperture-core'] = array(
			'exporter_friendly_name' => 'Aperture Core',
			'callback'               => array( self::class, 'export_personal_data' ),
		);
		return $exporters;
	}

	/**
	 * Register eraser.
	 *
	 * @param array<string, mixed> $erasers Erasers.
	 * @return array<string, mixed>
	 */
	public static function register_eraser( array $erasers ): array {
		$erasers['aperture-core'] = array(
			'eraser_friendly_name' => 'Aperture Core',
			'callback'             => array( self::class, 'erase_personal_data' ),
		);
		return $erasers;
	}

	/**
	 * Register policy content.
	 *
	 * @return void
	 */
	public static function register_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$text = '<p>' . __( 'Aperture Core stores photography project records for the studio. Original photographs are kept in a private directory outside the public web root; clients only ever receive watermarked proofs and, after release, metadata-stripped copies. Invitation, session, and download links are stored only as cryptographic hashes and expire automatically. Expired access-token records are purged during daily maintenance after a short retention window. When a client asks for their personal data to be erased, their name, email address, and free-text comments are removed or pseudonymized and any outstanding access is revoked. Approval and payment records are retained without the client identity because the studio must keep its financial and approval history.', 'aperture-core' ) . '</p>';

		wp_add_privacy_policy_content( 'Aperture Core', $text );
	}

	// ------------------------------------------------------------------
	// Exporter. Callback signature per WP core: ($email_address, $page = 1)
	// returning array{data: array, done: bool}. Item shape (group_id,
	// group_label, item_id, data[] of name/value) is the shape consumed by
	// wp_privacy_process_personal_data_export_page() in
	// wp-admin/includes/privacy-tools.php.
	//
	// Never exported (SEC-012 / OP-5): token values or hashes, CSRF hashes,
	// storage paths (original_rel_path / derivative_rel_path / zip_rel_path),
	// asset SHA-256 digests, audit rows or correlation IDs, staff identities,
	// and any other client's data.
	// ------------------------------------------------------------------

	/**
	 * Export personal data.
	 *
	 * @param string $email_address Email address.
	 * @param int    $page Page.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export_personal_data( string $email_address, int $page = 1 ): array {
		$client = self::find_client_by_email( $email_address );
		if ( null === $client ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		// The full record set for one client is small (one studio, one
		// client); everything is returned on the first page.
		if ( $page > 1 ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		global $wpdb;
		$client_id = (int) $client->id;
		$data      = array();

		$data[] = array(
			'group_id'    => 'aperture-client',
			'group_label' => __( 'Aperture Core Client', 'aperture-core' ),
			'item_id'     => 'client-' . $client_id,
			'data'        => array(
				array(
					'name'  => __( 'Client Name', 'aperture-core' ),
					'value' => (string) $client->client_name,
				),
				array(
					'name'  => __( 'Client Email', 'aperture-core' ),
					'value' => (string) $client->client_email,
				),
				array(
					'name'  => __( 'Client Since', 'aperture-core' ),
					'value' => (string) $client->created_at,
				),
			),
		);

		$projects    = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE client_id = %d ORDER BY id ASC',
				Schema::table( 'projects' ),
				$client_id
			)
		);
		$project_ids = array();

		foreach ( $projects as $project ) {
			$project_ids[] = (int) $project->id;
			$data[]        = array(
				'group_id'    => 'aperture-projects',
				'group_label' => __( 'Aperture Core Projects', 'aperture-core' ),
				'item_id'     => 'project-' . (int) $project->id,
				'data'        => array(
					array(
						'name'  => __( 'Project ID', 'aperture-core' ),
						'value' => (string) (int) $project->id,
					),
					array(
						'name'  => __( 'Title', 'aperture-core' ),
						'value' => (string) $project->title,
					),
					array(
						'name'  => __( 'Status', 'aperture-core' ),
						'value' => (string) $project->status,
					),
					array(
						'name'  => __( 'Proofing Revision', 'aperture-core' ),
						'value' => (string) (int) $project->proofing_revision,
					),
					array(
						'name'  => __( 'Created', 'aperture-core' ),
						'value' => (string) $project->created_at,
					),
					array(
						'name'  => __( 'Last Updated', 'aperture-core' ),
						'value' => (string) $project->updated_at,
					),
				),
			);
		}

		if ( array() !== $project_ids ) {
			$placeholders = implode( ',', array_fill( 0, count( $project_ids ), '%d' ) );

			$selections = $wpdb->get_results(
				$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The interpolated {$placeholders} is a generated list of %d/%s tokens, one per bound ID; every value is bound through $wpdb->prepare() arguments, and the table name is bound via %i.
					"SELECT * FROM %i WHERE project_id IN ({$placeholders}) ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The interpolated {$placeholders} is a generated list of %d/%s tokens, one per bound ID; every value is bound through $wpdb->prepare() arguments, and the table name is bound via %i.
					Schema::table( 'selections' ),
					...$project_ids
				)
			);
			foreach ( $selections as $selection ) {
				$data[] = array(
					'group_id'    => 'aperture-selections',
					'group_label' => __( 'Aperture Core Selections and Comments', 'aperture-core' ),
					'item_id'     => 'selection-' . (int) $selection->id,
					'data'        => array(
						array(
							'name'  => __( 'Project ID', 'aperture-core' ),
							'value' => (string) (int) $selection->project_id,
						),
						array(
							'name'  => __( 'Proofing Revision', 'aperture-core' ),
							'value' => (string) (int) $selection->proofing_revision,
						),
						array(
							'name'  => __( 'Asset ID', 'aperture-core' ),
							'value' => (string) (int) $selection->asset_id,
						),
						array(
							'name'  => __( 'Selected', 'aperture-core' ),
							'value' => 1 === (int) $selection->is_selected ? __( 'Yes', 'aperture-core' ) : __( 'No', 'aperture-core' ),
						),
						array(
							'name'  => __( 'Client Comment', 'aperture-core' ),
							'value' => (string) ( $selection->client_comment ?? '' ),
						),
						array(
							'name'  => __( 'Last Updated', 'aperture-core' ),
							'value' => (string) $selection->updated_at,
						),
					),
				);
			}

			$approvals = $wpdb->get_results(
				$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The interpolated {$placeholders} is a generated list of %d/%s tokens, one per bound ID; every value is bound through $wpdb->prepare() arguments, and the table name is bound via %i.
					"SELECT * FROM %i WHERE project_id IN ({$placeholders}) ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The interpolated {$placeholders} is a generated list of %d/%s tokens, one per bound ID; every value is bound through $wpdb->prepare() arguments, and the table name is bound via %i.
					Schema::table( 'approvals' ),
					...$project_ids
				)
			);
			foreach ( $approvals as $approval ) {
				$data[] = array(
					'group_id'    => 'aperture-approvals',
					'group_label' => __( 'Aperture Core Approvals', 'aperture-core' ),
					'item_id'     => 'approval-' . (int) $approval->id,
					'data'        => array(
						array(
							'name'  => __( 'Project ID', 'aperture-core' ),
							'value' => (string) (int) $approval->project_id,
						),
						array(
							'name'  => __( 'Proofing Revision', 'aperture-core' ),
							'value' => (string) (int) $approval->proofing_revision,
						),
						array(
							'name'  => __( 'Selected Count', 'aperture-core' ),
							'value' => (string) (int) $approval->selected_count,
						),
						array(
							'name'  => __( 'Total (cents)', 'aperture-core' ),
							'value' => (string) (int) $approval->total_price_cents,
						),
						array(
							'name'  => __( 'Currency', 'aperture-core' ),
							'value' => (string) $approval->currency,
						),
						array(
							'name'  => __( 'Approved At', 'aperture-core' ),
							'value' => (string) $approval->approved_at,
						),
					),
				);
			}

			$payments = $wpdb->get_results(
				$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The interpolated {$placeholders} is a generated list of %d/%s tokens, one per bound ID; every value is bound through $wpdb->prepare() arguments, and the table name is bound via %i.
					"SELECT * FROM %i WHERE project_id IN ({$placeholders}) ORDER BY id ASC", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The interpolated {$placeholders} is a generated list of %d/%s tokens, one per bound ID; every value is bound through $wpdb->prepare() arguments, and the table name is bound via %i.
					Schema::table( 'payments' ),
					...$project_ids
				)
			);
			foreach ( $payments as $payment ) {
				$data[] = array(
					'group_id'    => 'aperture-payments',
					'group_label' => __( 'Aperture Core Payments', 'aperture-core' ),
					'item_id'     => 'payment-' . (int) $payment->id,
					'data'        => array(
						array(
							'name'  => __( 'Project ID', 'aperture-core' ),
							'value' => (string) (int) $payment->project_id,
						),
						array(
							'name'  => __( 'Entry Type', 'aperture-core' ),
							'value' => (string) $payment->entry_type,
						),
						array(
							'name'  => __( 'Amount (cents)', 'aperture-core' ),
							'value' => (string) (int) $payment->amount_cents,
						),
						array(
							'name'  => __( 'Currency', 'aperture-core' ),
							'value' => (string) $payment->currency,
						),
						array(
							'name'  => __( 'Payment Date', 'aperture-core' ),
							'value' => (string) $payment->payment_date,
						),
					),
				);
			}
		}

		return array(
			'data' => $data,
			'done' => true,
		);
	}

	// ------------------------------------------------------------------
	// Eraser. Callback signature per WP core: ($email_address, $page = 1)
	// returning array{items_removed, items_retained, messages, done} —
	// the keys consumed by wp_privacy_process_personal_data_erasure_page()
	// in wp-admin/includes/privacy-tools.php.
	//
	// Eligible data is removed; required history is preserved (OP-5):
	// approvals, payments, and audit rows are never modified. The client
	// row itself is pseudonymized LAST, after every batched step that
	// still needs to find the client by their original email hash.
	// ------------------------------------------------------------------

	/**
	 * Erase personal data.
	 *
	 * @param string $email_address Email address.
	 * @param int    $page Page.
	 * @return array{items_removed: int, items_retained: int, messages: array<int, string>, done: bool}
	 */
	public static function erase_personal_data( string $email_address, int $page = 1 ): array {
		$response = array(
			'items_removed'  => 0,
			'items_retained' => 0,
			'messages'       => array(),
			'done'           => true,
		);

		$client = self::find_client_by_email( $email_address );
		if ( null === $client ) {
			return $response;
		}

		global $wpdb;
		$client_id = (int) $client->id;
		$now       = Security::utc_now();

		// Erasure ends access: revoke every outstanding token for this
		// client. Idempotent, so it is safe to repeat on later pages.
		$revoked = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET revoked_at = %s WHERE client_id = %d AND revoked_at IS NULL',
				Schema::table( 'tokens' ),
				$now,
				$client_id
			)
		);
		if ( is_int( $revoked ) && $revoked > 0 ) {
			$response['items_removed'] += $revoked;
		}

		// Clear free-text client comments in bounded batches. (MySQL does
		// not allow LIMIT on a multi-table UPDATE, so the batch is first
		// selected by ID, then updated by ID.) Comments are keyed through
		// the client's projects; the client row still holds the original
		// email hash at this point, so later pages can find the same
		// client again.
		$comment_ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT s.id FROM %i s
             INNER JOIN %i p ON p.id = s.project_id
             WHERE p.client_id = %d AND s.client_comment IS NOT NULL
             ORDER BY s.id ASC LIMIT %d',
				Schema::table( 'selections' ),
				Schema::table( 'projects' ),
				$client_id,
				self::ERASER_PAGE_SIZE
			)
		);

		$cleared_count = 0;
		if ( array() !== $comment_ids ) {
			$ids           = array_map( 'intval', $comment_ids );
			$placeholders  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$cleared       = $wpdb->query(
				$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The interpolated {$placeholders} is a generated list of %d/%s tokens, one per bound ID; every value is bound through $wpdb->prepare() arguments, and the table name is bound via %i.
					"UPDATE %i SET client_comment = NULL WHERE id IN ({$placeholders})", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The interpolated {$placeholders} is a generated list of %d/%s tokens, one per bound ID; every value is bound through $wpdb->prepare() arguments, and the table name is bound via %i.
					Schema::table( 'selections' ),
					...$ids
				)
			);
			$cleared_count = is_int( $cleared ) ? $cleared : 0;
		}
		$response['items_removed'] += $cleared_count;

		if ( $cleared_count >= self::ERASER_PAGE_SIZE ) {
			// A full batch suggests more comments may remain.
			$response['done'] = false;
			return $response;
		}

		// All batched work is finished: count the history that must be
		// retained, then pseudonymize the identity mapping itself.
		$project_ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE client_id = %d',
				Schema::table( 'projects' ),
				$client_id
			)
		);

		$retained = 0;
		if ( array() !== $project_ids ) {
			$ids          = array_map( 'intval', $project_ids );
			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$retained     = (int) $wpdb->get_var(
				$wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The interpolated {$placeholders} is a generated list of %d/%s tokens, one per bound ID; every value is bound through $wpdb->prepare() arguments, and the table name is bound via %i.
					"SELECT (SELECT COUNT(*) FROM %i WHERE project_id IN ({$placeholders}))" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The interpolated {$placeholders} is a generated list of %d/%s tokens, one per bound ID; every value is bound through $wpdb->prepare() arguments, and the table name is bound via %i.
					. " + (SELECT COUNT(*) FROM %i WHERE project_id IN ({$placeholders}))", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The interpolated {$placeholders} is a generated list of %d/%s tokens, one per bound ID; every value is bound through $wpdb->prepare() arguments, and the table name is bound via %i.
					Schema::table( 'approvals' ),
					Schema::table( 'payments' ),
					...array_merge( $ids, $ids )
				)
			);
		}
		$response['items_retained'] = $retained;
		if ( $retained > 0 ) {
			$response['messages'][] = __( 'Aperture Core retained approval and payment records for this client without their identity, as required for the studio\'s financial and approval history.', 'aperture-core' );
		}

		if ( null === $client->erased_at ) {
			$erased_email = 'erased-' . $client_id . '@invalid';
			$updated      = $wpdb->update(
				Schema::table( 'clients' ),
				array(
					'client_name'  => sprintf( /* translators: %d: Client ID. */ __( 'Erased Client %d', 'aperture-core' ), $client_id ),
					'client_email' => $erased_email,
					'email_hash'   => hash( 'sha256', $erased_email ),
					'erased_at'    => $now,
				),
				array( 'id' => $client_id ),
				array( '%s', '%s', '%s', '%s' ),
				array( '%d' )
			);
			if ( 1 === $updated ) {
				$response['items_removed'] += 1;
			}
		}

		Security::audit( 'system:privacy', 'privacy.erasure', 'client:' . $client_id, 'commit', 'pseudonymized' );

		return $response;
	}

	// ------------------------------------------------------------------
	// Daily maintenance (aperture_core_daily_maintenance, scheduled by
	// aperture.php). Deliberately conservative: the only destructive
	// step is purging terminal token rows past their retention window.
	// Records, approvals, payments, audit history, releases, and media
	// are never touched here; full data destruction happens only through
	// the confirmed uninstall path.
	// ------------------------------------------------------------------

	/**
	 * Daily maintenance.
	 *
	 * @return void
	 */
	public static function daily_maintenance(): void {
		global $wpdb;

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( self::TOKEN_RETENTION_DAYS * DAY_IN_SECONDS ) );

		// A token whose expiry is past the cutoff can never grant access
		// again, whether it ended consumed, revoked, or simply expired.
		$purged       = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE expires_at < %s',
				Schema::table( 'tokens' ),
				$cutoff
			)
		);
		$purged_count = is_int( $purged ) ? $purged : 0;

		Security::audit(
			'system:cron',
			'privacy.maintenance',
			'tokens:expired',
			'commit',
			'tokens_purged_' . $purged_count
		);
	}

	// ------------------------------------------------------------------

	/**
	 * Find client by email.
	 *
	 * @param string $email_address Email address.
	 * @return object|null Result.
	 */
	private static function find_client_by_email( string $email_address ): ?object {
		$email = strtolower( trim( $email_address ) );
		if ( '' === $email ) {
			return null;
		}

		global $wpdb;
		$client = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE email_hash = %s',
				Schema::table( 'clients' ),
				hash( 'sha256', $email )
			)
		);

		return is_object( $client ) ? $client : null;
	}
}
