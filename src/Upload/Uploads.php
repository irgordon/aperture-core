<?php
/**
 * Connect the Projects screen to the private transfer service.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Upload;

use ApertureCore\WordPress\Database;
use ApertureCore\WordPress\Schema;
use ApertureCore\WordPress\Setup;
use RuntimeException;
use Throwable;
use WP_REST_Request;
use WP_REST_Response;

/** Limit the JPEG transfer UI and routes to explicitly configured test sites. */
final class Uploads {
	/** Check the disposable site opt-in. */
	public static function enabled(): bool {
		return defined( 'APERTURE_UPLOAD_LAB' ) && in_array( wp_get_environment_type(), array( 'local', 'development' ), true );
	}

	/** Register the internal transfer routes. */
	public static function routes(): void {
		$base = '/uploads/(?P<ref>[a-f0-9]{32})';
		foreach ( array(
			'/projects/(?P<project>[1-9][0-9]*)/uploads'   => 'POST',
			$base                                          => 'GET,DELETE',
			$base . '/chunks/(?P<index>0|[1-9][0-9]{0,2})' => 'PUT',
			$base . '/complete'                            => 'POST',
		) as $route => $methods ) {
			register_rest_route(
				'aperture-core/v1',
				$route,
				array(
					'methods'             => $methods,
					'callback'            => array( self::class, 'dispatch' ),
					'permission_callback' => array( self::class, 'permission' ),
				)
			);
		}
	}

	/**
	 * Require a signed-in studio session before resolving the target.
	 *
	 * @param WP_REST_Request $request REST request.
	 */
	public static function permission( WP_REST_Request $request ): bool|\WP_Error {
		$nonce = $request->get_header( 'X-WP-Nonce' );
		if ( is_user_logged_in() && current_user_can( 'aperture_manage_projects' ) && wp_get_session_token()
			&& is_string( $nonce ) && wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return true;
		}
		return new \WP_Error( 'not_found', '', array( 'status' => 404 ) );
	}

	/**
	 * Read only route captures, raw binary payloads and explicitly typed JSON.
	 *
	 * @param WP_REST_Request $request REST request.
	 * @throws RuntimeException Malformed payload.
	 */
	public static function dispatch( WP_REST_Request $request ): WP_REST_Response {
		$headers = array( 'Cache-Control' => 'private, no-store' );
		try {
			$db = new Database();
			Schema::ensure( $db );
			if ( '2' !== $db->option( 'aperture_schema_version' ) ) {
				throw new RuntimeException( 'blocked' );
			}
			$host    = new Host();
			$service = new Sessions( $db, $host );
			$path    = $request->get_url_params();
			$ref     = $path['ref'] ?? '';
			if ( ! is_string( $ref ) ) {
				throw new RuntimeException( 'input' );
			}
			$method = $request->get_method();
			$status = 200;
			if ( 'POST' === $method ) {
				$input = $request->get_json_params();
				if ( ! is_array( $input ) || strlen( (string) $request->get_body() ) > 80000 ) {
					throw new RuntimeException( 'input' );
				}
				if ( isset( $path['project'] ) ) {
					if ( ! is_string( $path['project'] ) || (string) (int) $path['project'] !== $path['project'] || array_diff( array_keys( $input ), array( 'request_id', 'display_name', 'total_bytes', 'chunk_bytes', 'digests' ) ) ) {
						throw new RuntimeException( 'input' );
					}
					$data = $service->start( (int) $path['project'], $input );
				} else {
					$fields = Request_Fields::completion( $input['expected_step'] ?? null, $input['expected_attempts'] ?? null );
					if ( 2 !== count( $input ) || 'seal' !== $fields->expected_step ) {
						throw new RuntimeException( 'input' );
					}
					$data   = $service->update( $ref, null, '', false );
					$status = 'committed' === $data['state'] ? 200 : 202;
					if ( 202 === $status ) {
						Cron::wake();
					}
				}
			} elseif ( 'PUT' === $method ) {
				$body = $request->get_body();
				if ( 'application/octet-stream' !== $request->get_header( 'Content-Type' ) || ! is_string( $body ) || strlen( $body ) > $host->chunk ) {
					throw new RuntimeException( 'input' );
				}
				$data = $service->update( $ref, Request_Fields::chunk_index( $path['index'] ), $body, false );
			} elseif ( 'DELETE' === $method ) {
				$data = $service->update( $ref, null, '', true );
			} else {
				$data = $service->status( $ref, true );
			}
			return new WP_REST_Response( $data, $status, $headers );
		} catch ( Throwable $error ) {
			$reason = $error->getMessage();
			try {
				$status = 'quota' === $reason ? 409 : Request_Fields::error_status( $reason );
			} catch ( RuntimeException ) {
				$reason = 'blocked';
				$status = 503;
			}
			return new WP_REST_Response( array( 'code' => $reason ), $status, $headers );
		}
	}

	/**
	 * Prepare the uploader only on Projects with an eligible site and account.
	 *
	 * @param Database                   $db Current site.
	 * @param list<array<string,string>> $projects Visible project rows.
	 * @throws RuntimeException Missing migration.
	 * @return array{chunk:int,file:int,rows:list<array<string,string>>}|null
	 */
	public static function screen( Database $db, array $projects ): ?array {
		if ( ! self::enabled() || ! $projects ) {
			return null;
		}
		try {
			$host = new Host();
			if ( '2' !== $db->option( 'aperture_schema_version' ) ) {
				throw new RuntimeException( 'blocked' );
			}
			$actor = get_current_user_id();
			$owner = Setup::access()->can_manage_projects();
			$ids   = array_map( 'intval', array_column( $projects, 'id' ) );
			$rows  = $db->rows(
				"SELECT s.project_id,s.uploader_id,s.display_name,s.reserved_bytes,LOWER(HEX(s.upload_ref)) AS ref,IF(s.expires_at<=UTC_TIMESTAMP() AND s.state IN ('receiving','validating'),'expired',s.state) AS state,s.total_bytes FROM %i s JOIN %i p ON p.id=s.project_id LEFT JOIN %i m ON s.membership_id=m.id AND m.user_id=%d AND m.project_id=p.id WHERE FIND_IN_SET(p.id,%s) AND (s.reserved_bytes>0 OR s.state IN ('committed','rejected')) AND (%d=1 OR (s.uploader_id=%d AND s.client_id=p.client_id AND m.id IS NOT NULL)) ORDER BY (s.reserved_bytes>0) DESC,s.id DESC LIMIT 100",
				$db->prefix . 'upload_sessions',
				$db->prefix . 'projects',
				$db->prefix . 'project_members',
				$actor,
				implode( ',', $ids ),
				(int) $owner,
				$actor
			);
			wp_enqueue_script( 'aperture-upload', plugins_url( 'upload.js', __FILE__ ), array(), '0.3.0', true );
			return array(
				'chunk' => $host->chunk,
				'file'  => $host->file,
				'rows'  => $rows,
			);
		} catch ( Throwable ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Uploads paused. Check the private folder, site limits and database upgrade.', 'aperture-core' ) . '</p></div>';
			return null;
		}
	}

	/**
	 * Render controls in each project card.
	 *
	 * @param int                                                            $project Draft identifier.
	 * @param array{chunk:int,file:int,rows:list<array<string,string>>}|null $profile Verified setup.
	 */
	public static function panel( int $project, ?array $profile ): void {
		if ( ! $profile ) {
			return;
		}
		$labels = array(
			'receiving'  => __( 'Interrupted upload', 'aperture-core' ),
			'validating' => __( 'Awaiting validation', 'aperture-core' ),
			'expired'    => __( 'Expired upload', 'aperture-core' ),
			'committed'  => __( 'Accepted', 'aperture-core' ),
			'rejected'   => __( 'Rejected', 'aperture-core' ),
		);
		?>
		<fieldset class="aperture-upload" data-project="<?php echo esc_attr( (string) $project ); ?>" data-actor="<?php echo esc_attr( (string) get_current_user_id() ); ?>"
			data-base="<?php echo esc_url( rest_url( 'aperture-core/v1/' ) ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'wp_rest' ) ); ?>"
			data-chunk="<?php echo esc_attr( (string) $profile['chunk'] ); ?>" data-limit="<?php echo esc_attr( (string) $profile['file'] ); ?>"
			data-paused="<?php esc_attr_e( 'Paused. Choose Upload or retry to continue.', 'aperture-core' ); ?>" data-pending="<?php esc_attr_e( 'Uploaded. Awaiting validation.', 'aperture-core' ); ?>" data-error="<?php esc_attr_e( 'Transfer paused. Check access and storage, then retry.', 'aperture-core' ); ?>"
			data-mismatch="<?php esc_attr_e( 'Choose the same JPEG to resume.', 'aperture-core' ); ?>" data-warning="<?php esc_attr_e( 'Storage is at least 80% reserved.', 'aperture-core' ); ?>"
			data-quota="<?php esc_attr_e( 'Not enough private storage or project space. Contact the studio owner.', 'aperture-core' ); ?>"
			data-committed="<?php esc_attr_e( 'Accepted', 'aperture-core' ); ?>" data-rejected="<?php esc_attr_e( 'Rejected', 'aperture-core' ); ?>"
			data-cancelled="<?php esc_attr_e( 'Transfer cancelled.', 'aperture-core' ); ?>" data-confirm="<?php esc_attr_e( 'Cancel this private transfer?', 'aperture-core' ); ?>">
			<legend><strong><?php esc_html_e( 'Upload a JPEG', 'aperture-core' ); ?></strong></legend>
			<p><?php echo esc_html( sprintf( /* translators: %d: Maximum chunk bytes. */ __( 'Maximum bytes per chunk: %d', 'aperture-core' ), $profile['chunk'] ) ); ?></p>
			<label><?php esc_html_e( 'Choose a photograph', 'aperture-core' ); ?> <input type="file" accept=".jpg,.jpeg,image/jpeg"></label>
			<button type="button" class="button" data-start><?php esc_html_e( 'Upload or retry', 'aperture-core' ); ?></button>
			<button type="button" data-pause hidden><?php esc_html_e( 'Pause', 'aperture-core' ); ?></button>
			<progress value="0" max="1" aria-label="<?php esc_attr_e( 'Confirmed upload', 'aperture-core' ); ?>"></progress>
			<p role="status" aria-live="polite"></p>
			<template>
				<p><span></span> <button type="button" class="button" data-cancel><?php esc_html_e( 'Cancel upload', 'aperture-core' ); ?></button></p>
			</template>
			<?php foreach ( $profile['rows'] as $row ) : ?>
				<?php if ( $project === (int) $row['project_id'] ) : ?>
					<p data-ref="<?php echo esc_attr( $row['ref'] ); ?>" data-state="<?php echo esc_attr( $row['state'] ); ?>">
						<?php echo esc_html( $row['display_name'] ); ?>
						<span aria-live="polite"><?php echo esc_html( $labels[ $row['state'] ] ?? __( 'Cleanup pending', 'aperture-core' ) ); ?></span>
						<?php echo esc_html( (string) size_format( (int) $row['total_bytes'] ) ); ?>
						<?php if ( 'receiving' === $row['state'] && get_current_user_id() === (int) $row['uploader_id'] ) : ?>
							<button type="button" class="button" data-resume><?php esc_html_e( 'Resume', 'aperture-core' ); ?></button>
						<?php endif; ?>
						<?php if ( (int) $row['reserved_bytes'] > 0 ) : ?>
							<button type="button" class="button" data-cancel><?php esc_html_e( 'Cancel upload', 'aperture-core' ); ?></button>
						<?php endif; ?>
					</p>
				<?php endif; ?>
			<?php endforeach; ?>
		</fieldset>
		<?php
	}
}
