<?php
/**
 * Studio pages and forms.
 *
 * @package ApertureCore
 */

namespace ApertureCore\WordPress;

use ApertureCore\Upload\Uploads;

use ApertureCore\Projects\Access;
use ApertureCore\Projects\Audit;
use ApertureCore\Projects\Change;
use ApertureCore\Projects\Records;
use ApertureCore\Projects\FieldError;
use RuntimeException;

/** Render the studio workspace. */
final class Workspace {
	public const PAGE_SIZE = 20;
	private const HOME     = 'admin.php?page=aperture-core';

	/** Process an owner action. */
	public static function save(): void {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] || ! Setup::access()->can_manage_projects() ) {
			Audit::denied( 'workspace.denied' );
			wp_die( esc_html__( 'Only the studio owner can make changes.', 'aperture-core' ), '', 403 );
		}
		check_admin_referer( 'aperture_save' );
		try {
			$input = array();
			foreach ( array( 'operation', 'request_id', 'name', 'email', 'title', 'client_id', 'project_id', 'user_id', 'version' ) as $key ) {
				$input[ $key ] = filter_input( INPUT_POST, $key, FILTER_UNSAFE_RAW );
			}
			$change  = Change::parse( $input );
			$records = new Records( new Database() );
			$result  = $records->save( $change );
		} catch ( FieldError $error ) {
			Feedback::correct( $error->field, $input );
		} catch ( RuntimeException $error ) {
			$code = $error->getMessage();
			if ( 'denied' === $code ) {
				Audit::denied( 'workspace.denied' );
			}
			$message = match ( $code ) {
				'input' => __( 'Check the required fields, email address and field lengths.', 'aperture-core' ),
				'denied' => __( 'This account cannot perform that action.', 'aperture-core' ),
				'upload_active' => __( 'Cancel active transfers before changing this project’s client.', 'aperture-core' ),
				'member' => __( 'Choose a different account with project access.', 'aperture-core' ),
				'missing', 'stale', 'reused' => __( 'This form is out of date. Reload the page before saving.', 'aperture-core' ),
				'busy' => Admin::failure( $code ),
				default => __( 'The save could not be confirmed. Check the activity log before retrying.', 'aperture-core' ),
			};
			wp_die( esc_html( $message ), '', 'denied' === $code ? 403 : 409 );
		}
		$target = match ( $change->action ) {
			'client.created', 'client.updated' => '-clients',
			'owner.recovered' => '-health',
			default => '',
		};
		Feedback::redirect( 'aperture-core' . $target, $result['replayed'] ? 'replayed' : 'saved' );
	}

	/**
	 * Open a protected form.
	 *
	 * @param string               $operation Command.
	 * @param array<string,string> $fields Hidden values.
	 */
	private static function form( string $operation, array $fields = array() ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="aperture_save">
			<input type="hidden" name="operation" value="<?php echo esc_attr( $operation ); ?>">
			<input type="hidden" name="request_id" value="<?php echo esc_attr( bin2hex( random_bytes( 16 ) ) ); ?>">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'aperture_save' ) ); ?>">
			<?php foreach ( $fields as $name => $value ) : ?>
				<input type="hidden" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>">
			<?php endforeach; ?>
		<?php
	}

	/**
	 * Close a protected form.
	 *
	 * @param string $label Submit label.
	 */
	private static function submit( string $label ): void {
		?>
		<button type="submit" class="button button-primary"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/** Render client records. */
	public static function clients(): void {
		if ( ! Setup::access()->can_manage_projects() ) {
			wp_die( esc_html__( 'Only the owner can view clients.', 'aperture-core' ), '', 403 );
		}
		$db      = new Database();
		$page    = self::page();
		$clients = $db->rows( 'SELECT id,name,email,version FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', $db->prefix . 'clients', self::PAGE_SIZE + 1, ( $page - 1 ) * self::PAGE_SIZE );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Clients', 'aperture-core' ); ?></h1>
			<?php Feedback::notice(); ?>
			<p><?php esc_html_e( 'Save a client, then open their record to start a draft project.', 'aperture-core' ); ?></p>
			<div class="card">
				<h2><?php esc_html_e( 'New client', 'aperture-core' ); ?></h2>
				<?php self::client_form(); ?>
			</div>
			<?php foreach ( array_slice( $clients, 0, self::PAGE_SIZE ) as $client ) : ?>
				<div class="card">
					<h2><?php echo esc_html( $client['name'] . ' · #' . $client['id'] ); ?></h2>
					<?php self::client_form( $client ); ?>
					<hr>
					<?php self::form( 'project.created', array( 'client_id' => $client['id'] ) ); ?>
					<label><?php esc_html_e( 'Project title', 'aperture-core' ); ?>
						<input type="text" name="title" required maxlength="191">
					</label>
					<?php self::submit( __( 'Create draft', 'aperture-core' ) ); ?>
				</div>
			<?php endforeach; ?>
			<?php self::pages( '-clients', $page, count( $clients ) ); ?>
		</div>
		<?php
	}

	/**
	 * Render client fields.
	 *
	 * @param array<string,string> $client Existing client.
	 */
	private static function client_form( array $client = array() ): void {
		if ( $client ) {
			self::form(
				'client.updated',
				array(
					'client_id' => $client['id'],
					'version'   => $client['version'],
				)
			);
		} else {
			self::form( 'client.created' );
		}
		?>
		<p><label><?php esc_html_e( 'Name', 'aperture-core' ); ?><br>
			<input class="regular-text" name="name" required maxlength="191" value="<?php echo esc_attr( $client['name'] ?? '' ); ?>">
		</label></p>
		<p><label><?php esc_html_e( 'Email', 'aperture-core' ); ?><br>
			<input class="regular-text" type="email" name="email" required maxlength="254" value="<?php echo esc_attr( $client['email'] ?? '' ); ?>">
		</label></p>
		<?php
		self::submit( __( 'Save client', 'aperture-core' ) );
	}

	/**
	 * Show authorized drafts.
	 *
	 * @param Access $access Current account.
	 */
	public static function render( Access $access ): void {
		$db         = new Database();
		$page       = self::page();
		$offset     = ( $page - 1 ) * self::PAGE_SIZE;
		$owner      = $access->can_manage_projects();
		$projects   = $owner
			? $db->rows(
				'SELECT p.id,p.title,p.client_id,p.version,c.name FROM %i p JOIN %i c ON c.id=p.client_id ORDER BY p.id DESC LIMIT %d OFFSET %d',
				$db->prefix . 'projects',
				$db->prefix . 'clients',
				self::PAGE_SIZE + 1,
				$offset
			)
			: $db->rows(
				'SELECT p.id,p.title FROM %i p JOIN %i m ON m.project_id=p.id WHERE m.user_id=%d ORDER BY p.id DESC LIMIT %d OFFSET %d',
				$db->prefix . 'projects',
				$db->prefix . 'project_members',
				get_current_user_id(),
				self::PAGE_SIZE + 1,
				$offset
			);
		$uploads    = Uploads::screen( $db, $projects );
		$visible    = array_slice( $projects, 0, self::PAGE_SIZE );
		$staff      = $visible && $owner && $access->can_manage_settings() ? self::staff() : null;
		$pages      = array();
		$navigation = array(
			'paged'               => $page,
			'aperture_candidates' => self::batch( 'aperture_candidates' ),
		);
		if ( $staff ) {
			foreach ( $visible as $row ) {
				$key                       = 'aperture_members_' . $row['id'];
				$number                    = self::batch( $key );
				$pages[ (int) $row['id'] ] = $number;
				if ( $number > 1 ) {
					$navigation[ $key ] = $number;
				}
			}
		}
		$groups = $staff ? Memberships::read( $db, $pages, array_keys( $staff[0] ) ) : array();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Projects', 'aperture-core' ); ?></h1>
			<?php if ( $owner ) : ?>
				<?php Feedback::notice(); ?>
				<a class="button button-primary" href="<?php echo esc_url( admin_url( self::HOME . '-clients' ) ); ?>"><?php esc_html_e( 'Start a project with a client', 'aperture-core' ); ?></a>
			<?php endif; ?>
			<?php if ( $access->can_manage_settings() ) : ?>
				<?php Studio::summary(); ?>
			<?php endif; ?>
			<?php if ( ! $projects ) : ?>
				<h2><?php echo $owner ? esc_html__( 'No projects yet', 'aperture-core' ) : esc_html__( 'No assigned projects', 'aperture-core' ); ?></h2>
			<?php endif; ?>
			<?php foreach ( $visible as $project ) : ?>
				<div class="card">
					<h2><?php echo esc_html( $project['title'] ); ?></h2>
					<p><?php echo esc_html( '#' . $project['id'] . ' · ' . __( 'Draft', 'aperture-core' ) ); ?></p>
					<?php if ( $owner ) : ?>
						<?php self::edit( $project, $staff, $groups[ (int) $project['id'] ] ?? null, $navigation ); ?>
					<?php endif; ?>
					<?php Uploads::panel( (int) $project['id'], $uploads ); ?>
				</div>
			<?php endforeach; ?>
			<?php self::pages( '', $page, count( $projects ) ); ?>
		</div>
		<?php
	}

	/**
	 * List eligible assistants.
	 *
	 * @return array{array<int,string>,bool}
	 */
	private static function staff(): array {
		$batch = self::batch( 'aperture_candidates' );
		$users = get_users(
			array(
				'capability' => 'aperture_manage_projects',
				'exclude'    => array( get_current_user_id() ),
				'number'     => 101,
				'offset'     => ( $batch - 1 ) * 100,
				'orderby'    => 'ID',
				'order'      => 'ASC',
			)
		);
		$staff = array();
		foreach ( array_slice( $users, 0, 100 ) as $user ) {
			if ( user_can( $user, 'aperture_manage_projects' ) ) {
				$staff[ $user->ID ] = $user->display_name . ' (#' . $user->ID . ')';
			}
		}
		return array( $staff, count( $users ) > 100 );
	}

	/**
	 * Render draft controls.
	 *
	 * @param array<string,string>                                                    $project Draft.
	 * @param array{array<int,string>,bool}|null                                      $staff Available staff.
	 * @param array{members:list<array<string,string>>,assigned:array<int,true>}|null $group Project membership.
	 * @param array<string,int>                                                       $navigation List pages.
	 */
	private static function edit( array $project, ?array $staff, ?array $group, array $navigation ): void {
		$fields = array(
			'project_id' => $project['id'],
			'version'    => $project['version'],
		);
		?>
		<p><?php echo esc_html( $project['name'] . ' · #' . $project['client_id'] ); ?></p>
		<details>
			<summary><?php esc_html_e( 'Edit draft', 'aperture-core' ); ?></summary>
			<?php self::form( 'project.updated', $fields ); ?>
			<p><label><?php esc_html_e( 'Title', 'aperture-core' ); ?>
				<input name="title" required maxlength="191" value="<?php echo esc_attr( $project['title'] ); ?>">
			</label></p>
			<p><label><?php esc_html_e( 'Client ID', 'aperture-core' ); ?>
				<input type="number" name="client_id" min="1" required value="<?php echo esc_attr( $project['client_id'] ); ?>">
			</label></p>
			<?php self::submit( __( 'Save draft', 'aperture-core' ) ); ?>
		</details>
		<?php
		if ( null === $staff || null === $group ) {
			return;
		}
		list( $candidates, $more ) = $staff;
		$candidates                = array_diff_key( $candidates, $group['assigned'] );
		$members                   = $group['members'];
		$key                       = 'aperture_members_' . $project['id'];
		$batch                     = $navigation[ $key ] ?? 1;
		?>
		<h3><?php esc_html_e( 'Studio staff', 'aperture-core' ); ?></h3>
		<?php
		foreach ( array_slice( $members, 0, self::PAGE_SIZE ) as $member ) {
			$label = '' !== $member['display_name'] ? $member['display_name'] : '#' . $member['user_id'];
			self::form( 'member.removed', $fields + array( 'user_id' => $member['user_id'] ) );
			echo '<p>' . esc_html( $label ) . '</p>';
			self::submit( __( 'Remove assignment', 'aperture-core' ) . ' · ' . $label . ' · #' . $project['id'] );
		}
		self::batch_links( $key, $batch, count( $members ) > self::PAGE_SIZE, $navigation );
		self::batch_links( 'aperture_candidates', $navigation['aperture_candidates'], $more, $navigation );
		if ( ! $candidates ) {
			if ( ! $members && 1 === $batch && ! $more && 1 === $navigation['aperture_candidates'] ) {
				esc_html_e( 'Working solo. Add a Studio Staff account in Users to assign a helper.', 'aperture-core' );
			}
			return;
		}
		self::form( 'member.assigned', $fields );
		?>
		<p><label><?php esc_html_e( 'Choose a helper', 'aperture-core' ); ?>
			<select name="user_id" required>
				<option value=""><?php esc_html_e( 'Select staff', 'aperture-core' ); ?></option>
				<?php foreach ( $candidates as $id => $name ) : ?>
					<option value="<?php echo esc_attr( (string) $id ); ?>"><?php echo esc_html( $name ); ?></option>
				<?php endforeach; ?>
			</select>
		</label></p>
		<?php
		self::submit( __( 'Assign staff', 'aperture-core' ) );
	}

	/**
	 * Read a bounded list page.
	 *
	 * @param string $key List parameter.
	 */
	private static function batch( string $key ): int {
		return max( 1, min( 1000000, (int) filter_input( INPUT_GET, $key, FILTER_VALIDATE_INT ) ) );
	}

	/**
	 * Navigate the owner’s member and candidate pages.
	 *
	 * @param string            $key List parameter.
	 * @param int               $batch Current page.
	 * @param bool              $more Another page exists.
	 * @param array<string,int> $navigation Bounded page numbers.
	 */
	private static function batch_links( string $key, int $batch, bool $more, array $navigation ): void {
		$members = 'aperture_candidates' !== $key;
		unset( $navigation[ $key ] );
		$url = add_query_arg( $navigation, admin_url( self::HOME ) ) . '&' . $key . '=';
		if ( $batch > 1 ) {
			echo '<a class="button" href="' . esc_url( $url . ( $batch - 1 ) ) . '">' . esc_html( $members ? __( 'Previous members', 'aperture-core' ) : __( 'Previous candidates', 'aperture-core' ) ) . '</a> ';
		}
		if ( $more && $batch < 1000000 ) {
			echo '<a class="button" href="' . esc_url( $url . ( $batch + 1 ) ) . '">' . esc_html( $members ? __( 'Next members', 'aperture-core' ) : __( 'Next candidates', 'aperture-core' ) ) . '</a>';
		}
	}

	/** Render owner history. */
	public static function history(): void {
		if ( ! Setup::access()->can_manage_settings() ) {
			wp_die( esc_html__( 'Only the owner can view activity.', 'aperture-core' ), '', 403 );
		}
		$db     = new Database();
		$page   = self::page();
		$events = $db->rows(
			'SELECT id,created_at,actor_user_id,action,subject_id,project_id FROM %i ORDER BY id DESC LIMIT %d OFFSET %d',
			$db->prefix . 'audit_events',
			self::PAGE_SIZE + 1,
			( $page - 1 ) * self::PAGE_SIZE
		);
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Studio activity', 'aperture-core' ); ?></h1>
			<?php if ( ! $events ) : ?>
				<p><?php esc_html_e( 'No activity on this page.', 'aperture-core' ); ?></p>
			<?php endif; ?>
			<table class="widefat striped">
				<thead><tr>
					<th><?php esc_html_e( 'Time (UTC)', 'aperture-core' ); ?></th>
					<th><?php esc_html_e( 'User ID', 'aperture-core' ); ?></th>
					<th><?php esc_html_e( 'Action', 'aperture-core' ); ?></th>
					<th><?php esc_html_e( 'Subject ID', 'aperture-core' ); ?></th>
					<th><?php esc_html_e( 'Project ID', 'aperture-core' ); ?></th>
				</tr></thead>
				<tbody>
				<?php foreach ( array_slice( $events, 0, self::PAGE_SIZE ) as $event ) : ?>
					<tr>
					<?php foreach ( array( 'created_at', 'actor_user_id', 'action', 'subject_id', 'project_id' ) as $key ) : ?>
						<td><?php echo esc_html( $event[ $key ] ); ?></td>
					<?php endforeach; ?>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
			<?php self::pages( '-history', $page, count( $events ) ); ?>
		</div>
		<?php
	}

	/** Render owner recovery. */
	public static function recovery(): void {
		Feedback::notice();
		?>
		<h2><?php esc_html_e( 'Account recovery', 'aperture-core' ); ?></h2>
		<p><?php esc_html_e( 'Ask your site administrator to verify your identity, restore your original account and end old sessions. Sign in again before confirming recovery. This does not transfer ownership.', 'aperture-core' ); ?></p>
		<?php
		if ( Setup::can_recover() ) {
			self::form( 'owner.recovered' );
			self::submit( __( 'Confirm account recovery', 'aperture-core' ) );
		} else {
			esc_html_e( 'Ask your administrator to verify the original account and restore its required permissions.', 'aperture-core' );
		}
	}

	/** Read the current page. */
	private static function page(): int {
		return max( 1, min( 1000000, (int) filter_input( INPUT_GET, 'paged', FILTER_VALIDATE_INT ) ) );
	}

	/**
	 * Render page links.
	 *
	 * @param string $suffix Menu suffix.
	 * @param int    $page Current page.
	 * @param int    $count Fetched rows.
	 */
	private static function pages( string $suffix, int $page, int $count ): void {
		$url = admin_url( self::HOME . $suffix . '&paged=' );
		if ( $page > 1 ) {
			echo '<a class="button" href="' . esc_url( $url . ( $page - 1 ) ) . '">' . esc_html__( 'Previous', 'aperture-core' ) . '</a> ';
		}
		if ( $count > self::PAGE_SIZE ) {
			echo '<a class="button" href="' . esc_url( $url . ( $page + 1 ) ) . '">' . esc_html__( 'Next', 'aperture-core' ) . '</a>';
		}
	}
}
