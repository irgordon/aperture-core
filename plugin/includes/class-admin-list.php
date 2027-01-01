<?php
/**
 * Client and project lists.
 *
 * @package Aperture
 */

declare(strict_types=1);

namespace Aperture;

defined( 'ABSPATH' ) || exit;

/**
 * Search and page through records in wp-admin.
 */
final class Admin_List {

	private const LIMIT = 25;

	/**
	 * Whether to display the client list.
	 *
	 * @var bool
	 */
	private bool $clients;

	/**
	 * Number of results before pagination.
	 *
	 * @var int
	 */
	private int $total = 0;

	/**
	 * Select the columns for this page.
	 *
	 * @param \wpdb  $db   Site database.
	 * @param string $page Menu slug.
	 */
	public function __construct( private \wpdb $db, private string $page ) {
		$this->clients = 'aperture-clients' === $page;
	}

	/**
	 * Return one page of records. Count projects only for displayed clients.
	 *
	 * @param string $search Search term.
	 * @param int    $offset Number of records to skip.
	 * @return list<array<string,string>>
	 */
	private function rows( string $search, int $offset ): array {
		$clients  = $this->db->prefix . 'aperture_clients';
		$sessions = $this->db->prefix . 'aperture_sessions';
		$like     = '%' . $this->db->esc_like( $search ) . '%';
		if ( $this->clients ) {
			$from   = $this->db->prepare(
				"FROM %i c WHERE CONCAT_WS(' ', c.first_name, c.last_name) LIKE %s OR c.email LIKE %s",
				$clients,
				$like,
				$like
			);
			$select = $this->db->prepare(
				"SELECT c.id, CONCAT_WS(' ', c.first_name, c.last_name) AS name, c.email, COALESCE(c.phone, '—') AS phone,
				(SELECT COUNT(*) FROM %i p WHERE p.client_id = c.id) AS projects",
				$sessions
			);
			$order  = 'ORDER BY c.last_name, c.first_name, c.id';
		} else {
			$from   = $this->db->prepare(
				"FROM %i p INNER JOIN %i c ON c.id = p.client_id
				WHERE p.title LIKE %s OR p.reference LIKE %s OR CONCAT_WS(' ', c.first_name, c.last_name) LIKE %s OR c.email LIKE %s",
				$sessions,
				$clients,
				$like,
				$like,
				$like,
				$like
			);
			$select = "SELECT p.id, p.title, p.reference, CONCAT_WS(' ', c.first_name, c.last_name) AS client, p.stage, COALESCE(p.outcome, '') AS outcome";
			$order  = 'ORDER BY p.id DESC';
		}

		$this->total = (int) $this->db->get_var( 'SELECT COUNT(*) ' . $from );
		$limit       = $this->db->prepare( 'LIMIT %d OFFSET %d', self::LIMIT, $offset );
		/**
		 * Project and client list columns are text or numeric strings.
		 *
		 * @var list<array<string,string>> $rows
		 */
		$rows = $this->db->get_results( "$select $from $order $limit", ARRAY_A );
		return $rows;
	}

	/**
	 * Render the search, results and page links.
	 */
	public function render(): void {
		$search = Admin::query( 's' );
		$paged  = min( intdiv( PHP_INT_MAX, self::LIMIT ), max( 1, (int) Admin::query( 'paged' ) ) );
		$rows   = $this->rows( $search, ( $paged - 1 ) * self::LIMIT );
		$title  = $this->clients ? __( 'Clients', 'aperture' ) : __( 'Projects', 'aperture' );
		$add    = $this->clients ? __( 'Add New Client', 'aperture' ) : __( 'Add New Project', 'aperture' );
		$label  = $this->clients ? __( 'Search Clients', 'aperture' ) : __( 'Search Projects', 'aperture' );
		$url    = admin_url( 'admin.php?page=' . $this->page );
		?>
		<h1 class="wp-heading-inline"><?php echo esc_html( $title ); ?></h1>
		<a class="page-title-action" href="<?php echo esc_url( $url . '&action=add' ); ?>"><?php echo esc_html( $add ); ?></a>
		<hr class="wp-header-end">
		<?php
		if ( 'saved' === Admin::query( 'notice' ) ) {
			$message = $this->clients ? __( 'Client saved.', 'aperture' ) : __( 'Project saved.', 'aperture' );
			$count   = (int) Admin::query( 'revoked' );
			if ( $this->clients && $count > 0 ) {
				/* translators: %d: Number of revoked invitations. */
				$message .= ' ' . sprintf( _n( '%d active invitation was revoked because the email address changed.', '%d active invitations were revoked because the email address changed.', $count, 'aperture' ), $count );
			}
			wp_admin_notice( $message, array( 'type' => 'success' ) );
		}
		?>
		<form method="get" action="admin.php">
			<input type="hidden" name="page" value="<?php echo esc_attr( $this->page ); ?>">
			<p class="search-box">
				<label class="screen-reader-text" for="aperture-search"><?php echo esc_html( $label ); ?></label>
				<input type="search" id="aperture-search" name="s" value="<?php echo esc_attr( $search ); ?>">
				<?php submit_button( $label, 'secondary', '', false ); ?>
			</p>
		</form>
		<div class="tablenav top"></div>
		<table class="wp-list-table widefat fixed striped">
			<thead><?php $this->headings(); ?></thead>
			<tbody>
				<?php
				if ( ! $rows ) {
					echo '<tr><td colspan="4">' . esc_html__( 'No results found.', 'aperture' ) . '</td></tr>';
				}
				foreach ( $rows as $row ) {
					$this->row( $row, $url );
				}
				?>
			</tbody>
			<tfoot><?php $this->headings(); ?></tfoot>
		</table>
		<div class="tablenav bottom"><div class="tablenav-pages">
			<?php
			/* translators: %s: Number of results. */
			printf( esc_html( _n( '%s item', '%s items', $this->total, 'aperture' ) ), esc_html( number_format_i18n( $this->total ) ) );
			echo wp_kses_post(
				(string) paginate_links(
					array(
						'base'    => add_query_arg( 's', rawurlencode( $search ), $url ) . '&paged=%#%',
						'current' => $paged,
						'total'   => (int) ceil( $this->total / self::LIMIT ),
					)
				)
			);
			?>
		</div></div>
		<?php
	}

	/**
	 * Repeat the same labels at both ends of the table.
	 */
	private function headings(): void {
		$labels = $this->clients
			? array( __( 'Name', 'aperture' ), __( 'Email', 'aperture' ), __( 'Phone', 'aperture' ), __( 'Projects', 'aperture' ) )
			: array( __( 'Title', 'aperture' ), __( 'Reference', 'aperture' ), __( 'Client', 'aperture' ), __( 'Stage', 'aperture' ) );
		echo '<tr>';
		foreach ( $labels as $label ) {
			echo '<th scope="col">' . esc_html( $label ) . '</th>';
		}
		echo '</tr>';
	}

	/**
	 * Render the primary link and actions for a record.
	 *
	 * @param array<string,string> $row Record.
	 * @param string               $url List URL.
	 */
	private function row( array $row, string $url ): void {
		$edit = $url . '&action=edit&id=' . $row['id'];
		?>
		<tr>
			<td class="column-primary">
				<strong><a class="row-title" href="<?php echo esc_url( $edit ); ?>"><?php echo esc_html( $row[ $this->clients ? 'name' : 'title' ] ); ?></a></strong>
				<div class="row-actions">
					<a href="<?php echo esc_url( $edit ); ?>"><?php esc_html_e( 'Edit', 'aperture' ); ?></a>
					<?php if ( $this->clients ) : ?>
						| <a href="<?php echo esc_url( admin_url( 'admin.php?page=aperture&action=add&client_id=' . $row['id'] ) ); ?>"><?php esc_html_e( 'Add Project', 'aperture' ); ?></a>
					<?php endif; ?>
				</div>
			</td>
			<?php if ( $this->clients ) : ?>
				<td><?php echo esc_html( $row['email'] ); ?></td>
				<td><?php echo esc_html( $row['phone'] ); ?></td>
				<td><?php echo esc_html( $row['projects'] ); ?></td>
			<?php else : ?>
				<td><?php echo esc_html( $row['reference'] ); ?></td>
				<td><?php echo esc_html( $row['client'] ); ?></td>
				<td><?php echo esc_html( Admin_Booking::status( $row['stage'], $row['outcome'] ) ); ?></td>
			<?php endif; ?>
		</tr>
		<?php
	}
}
