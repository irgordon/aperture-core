<?php
/**
 * Client and project editing.
 *
 * @package Aperture
 */

declare(strict_types=1);

namespace Aperture;

defined( 'ABSPATH' ) || exit;

/**
 * Keep values, validation errors and any duplicate warning in the current request.
 */
final class Admin_Form {

	/**
	 * Saved project state, independent of the editable fields.
	 *
	 * @var Session|null
	 */
	private ?Session $session = null;

	/**
	 * Private access controls for the current project.
	 *
	 * @var Admin_Invitation|null
	 */
	private ?Admin_Invitation $invitation = null;

	/**
	 * Optional cover for an existing project.
	 *
	 * @var Admin_Cover|null
	 */
	private ?Admin_Cover $cover = null;

	/**
	 * Original email for stale client edits.
	 *
	 * @var string
	 */
	private string $saved_email = '';

	/**
	 * Number of invitations revoked by a client email change.
	 *
	 * @var int
	 */
	public int $revoked = 0;

	/**
	 * Whether this form edits a client.
	 *
	 * @var bool
	 */
	private bool $client;

	/**
	 * Prefixed table for the record.
	 *
	 * @var string
	 */
	private string $table;

	/**
	 * Screen title.
	 *
	 * @var string
	 */
	private string $heading;

	/**
	 * Primary action.
	 *
	 * @var string
	 */
	private string $button;

	/**
	 * Duplicate email notice.
	 *
	 * @var string
	 */
	private string $warning = '';

	/**
	 * Label, maximum length and required flag.
	 *
	 * @var array<string,array{string,int,bool}>
	 */
	private array $fields;

	/**
	 * Editable values for this request.
	 *
	 * @var array<string,string|null>
	 */
	private array $values = array();

	/**
	 * Validation errors by field.
	 *
	 * @var array<string,string>
	 */
	private array $errors = array();

	/**
	 * Load only fields editable on this screen.
	 *
	 * @param \wpdb  $db   Site database.
	 * @param string $page Menu slug.
	 * @param int    $id   Existing record ID, or zero for a new record.
	 */
	public function __construct( private \wpdb $db, private string $page, private int $id ) {
		$this->client = 'aperture-clients' === $page;
		$this->table  = $db->prefix . ( $this->client ? 'aperture_clients' : 'aperture_sessions' );
		if ( $this->client ) {
			$this->heading = $id ? __( 'Edit Client', 'aperture' ) : __( 'Add New Client', 'aperture' );
			$this->button  = __( 'Add Client', 'aperture' );
			$this->fields  = array(
				'first_name' => array( __( 'First name', 'aperture' ), 100, true ),
				'last_name'  => array( __( 'Last name', 'aperture' ), 100, true ),
				'email'      => array( __( 'Email', 'aperture' ), 254, true ),
				'phone'      => array( __( 'Phone', 'aperture' ), 32, false ),
			);
		} else {
			$this->heading             = $id ? __( 'Edit Project', 'aperture' ) : __( 'Add New Project', 'aperture' );
			$this->button              = __( 'Add Project', 'aperture' );
			$this->fields              = $this->project_fields();
			$this->values['client_id'] = Admin::query( 'client_id' );
		}
		if ( $id ) {
			$this->button = __( 'Save Changes', 'aperture' );
			$this->load_record();
		}
	}

	/**
	 * A new inquiry needs only a client and title. Ownership stays fixed on edit.
	 *
	 * @return array<string,array{string,int,bool}>
	 */
	private function project_fields(): array {
		$title = array( __( 'Project title', 'aperture' ), 200, true );
		if ( ! $this->id ) {
			return array(
				'client_id' => array( __( 'Client', 'aperture' ), 20, true ),
				'title'     => $title,
			);
		}
		return array(
			'title'             => $title,
			'session_type'      => array( __( 'Session type', 'aperture' ), 100, false ),
			'scheduled_at'      => array( __( 'Session date and time', 'aperture' ), 16, false ),
			'location'          => array( __( 'Location', 'aperture' ), 255, false ),
			'inquiry_source'    => array( __( 'Inquiry source', 'aperture' ), 100, false ),
			'inquiry_reference' => array( __( 'Inquiry reference', 'aperture' ), 191, false ),
			'notes'             => array( __( 'Private notes', 'aperture' ), 65535, false ),
		);
	}

	/**
	 * Convert stored UTC to local form time.
	 */
	private function load_record(): void {
		$sql = $this->client
			? $this->db->prepare( 'SELECT first_name, last_name, email, phone FROM %i WHERE id = %d', $this->table, $this->id )
			: $this->db->prepare(
				'SELECT p.id, p.client_id, p.slug, p.title, p.session_type, p.scheduled_at, p.location, p.inquiry_source, p.inquiry_reference, p.notes,
				p.stage, p.outcome, p.agreement_signed_at, p.agreement_waived_at, p.deposit_confirmed_at, p.deposit_waived_at,
				p.cover_file, p.cover_x, p.cover_y, p.access_hash, p.access_revoked_at, p.access_expires_at, c.first_name, c.last_name, c.email
				FROM %i p INNER JOIN %i c ON c.id = p.client_id WHERE p.id = %d',
				$this->table,
				$this->db->prefix . 'aperture_clients',
				$this->id
			);
		/**
		 * Editable fields and saved booking state.
		 *
		 * @var array<string,string|null>|null $record
		 */
		$record = $this->db->get_row( $sql, ARRAY_A );
		if ( ! $record ) {
			wp_die( esc_html__( 'Record not found.', 'aperture' ), 404 );
		}
		if ( ! $this->client ) {
			$this->session    = new Session( $this->id, $record );
			$this->invitation = new Admin_Invitation( $record );
			$this->cover      = new Admin_Cover( $this->session, $record );
			if ( 'preview' === Admin::query( 'cover' ) && is_ssl() && 'GET' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
				Media::stream( $this->id, (string) $record['cover_file'] );
			}
			wp_enqueue_style( 'aperture-project', plugins_url( 'assets/admin.css', FILE ), array(), VERSION );
			$this->fields['scheduled_at'][2] = 'booked' === $record['stage'];
		}
		$this->saved_email = $record['email'] ?? '';
		$this->values      = array_intersect_key( $record, $this->fields );
		if ( ! empty( $record['scheduled_at'] ) ) {
			$this->values['scheduled_at'] = get_date_from_gmt( $record['scheduled_at'], 'Y-m-d\TH:i' );
		}
	}

	/**
	 * Bind the form nonce to its screen and record.
	 */
	private function nonce_action(): string {
		return $this->session ? Admin_Booking::nonce_action( $this->session, 'details' ) : $this->page . '-save-' . $this->id . '-' . $this->saved_email;
	}

	/**
	 * Validate before writing any field.
	 */
	public function save(): bool {
		$invite = Admin::query( 'invitation' );
		$action = Admin::query( 'booking' );
		$cover  = Admin::query( 'cover' );
		if ( $this->cover && in_array( $cover, array( 'save', 'remove' ), true ) ) {
			$result = $this->cover->submit( $this->db, $cover );
		} elseif ( $this->invitation && '' !== $invite ) {
			$result = $this->invitation->submit( $invite );
		} elseif ( $this->session && '' !== $action ) {
			$result = Admin_Booking::submit( $this->session, $action );
		} else {
			return $this->save_details();
		}
		if ( is_wp_error( $result ) ) {
			$this->errors['form'] = $result->get_error_message();
			return false;
		}
		return $result;
	}

	/**
	 * Process only editable fields, never lifecycle columns.
	 */
	private function save_details(): bool {
		$nonce = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, $this->nonce_action() ) || isset( $this->session->state['outcome'] ) ) {
			$this->errors['form'] = $this->session ? Session::conflict()->get_error_message() : __( 'This form has expired. Refresh the page and try again.', 'aperture' );
			return false;
		}
		$original = $this->values;

		foreach ( $this->fields as $key => [ , $max, $required ] ) {
			$raw   = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? trim( wp_unslash( $_POST[ $key ] ) ) : '';
			$value = $this->validate( $key, $raw );
			if ( $required && '' === $value ) {
				$this->errors[ $key ] = __( 'This field is required.', 'aperture' );
			} elseif ( mb_strlen( $value ) > $max || ( 'notes' === $key && strlen( $value ) > $max ) ) {
				$this->errors[ $key ] = __( 'Shorten this entry.', 'aperture' );
			}
			$this->values[ $key ] = '' === $value ? null : $value;
		}
		if ( $this->errors ) {
			return false;
		}

		if ( $this->client ) {
			$confirmed = isset( $_POST['confirmed_duplicate_email'] ) && is_string( $_POST['confirmed_duplicate_email'] ) ? trim( wp_unslash( $_POST['confirmed_duplicate_email'] ) ) : '';
			if ( ( $original['email'] ?? null ) !== $this->values['email'] && strtolower( $confirmed ) !== $this->values['email'] && $this->duplicate_email() ) {
				return false;
			}
		}

		return ( $this->id && $original === $this->values ) || $this->write();
	}

	/**
	 * Check the original address before normalizing. Sanitize text for redisplay.
	 *
	 * @param string $key Field name.
	 * @param string $raw Unslashed input.
	 */
	private function validate( string $key, string $raw ): string {
		if ( 'email' === $key ) {
			if ( '' === $raw || ! is_email( $raw ) || sanitize_email( $raw ) !== $raw ) {
				$this->errors[ $key ] = __( 'Enter a valid email address.', 'aperture' );
				return sanitize_text_field( $raw );
			}
			return strtolower( $raw );
		}
		if ( 'client_id' === $key && ( ! ctype_digit( $raw ) || (int) $raw < 1 || (string) (int) $raw !== $raw ) ) {
			$this->errors[ $key ] = __( 'Select a client.', 'aperture' );
		}
		if ( 'scheduled_at' === $key && '' !== $raw ) {
			$raw  = sanitize_text_field( $raw );
			$date = \DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $raw, wp_timezone() );
			if ( ! $date || \DateTimeImmutable::getLastErrors() || $date->format( 'Y-m-d\TH:i' ) !== $raw ) {
				$this->errors[ $key ] = __( 'Enter a valid session date and time.', 'aperture' );
			}
		}
		return 'notes' === $key ? sanitize_textarea_field( $raw ) : sanitize_text_field( $raw );
	}

	/**
	 * Show the first full-address match and count other clients sharing it.
	 */
	private function duplicate_email(): bool {
		/**
		 * First matching client and total matches.
		 *
		 * @var array{id:string,name:string,matches:string}|null $match
		 */
		$match = $this->db->get_row(
			$this->db->prepare(
				"SELECT c.id, CONCAT_WS(' ', c.first_name, c.last_name) AS name, m.matches
				FROM %i c INNER JOIN (SELECT MIN(id) AS id, COUNT(*) AS matches FROM %i WHERE email = %s AND id <> %d) m ON c.id = m.id",
				$this->table,
				$this->table,
				$this->values['email'],
				$this->id
			),
			ARRAY_A
		);
		if ( ! $match ) {
			return false;
		}
		$others  = (int) $match['matches'] - 1;
		$message = $others
			/* translators: 1: Client name, 2: Number of additional clients. */
			? sprintf( _n( '%1$s and %2$d other client use this email address.', '%1$s and %2$d other clients use this email address.', $others, 'aperture' ), $match['name'], $others )
			/* translators: %s: Existing client name. */
			: sprintf( __( '%s already uses this email address.', 'aperture' ), $match['name'] );
		$link          = admin_url( 'admin.php?page=aperture-clients&action=edit&id=' . $match['id'] );
		$this->warning = esc_html( $message ) . ' <a href="' . esc_url( $link ) . '">' . esc_html__( 'View client', 'aperture' ) . '</a>';
		$this->button  = $this->id ? __( 'Save Shared Email', 'aperture' ) : __( 'Add Separate Client', 'aperture' );
		return true;
	}

	/**
	 * Save an existing record, insert a client or create an inquiry transactionally.
	 */
	private function write(): bool {
		$data = $this->values;
		if ( ! $this->client && ! $this->id ) {
			$result = Session::create( (int) $data['client_id'], (string) $data['title'], Settings::prefix() );
			if ( is_wp_error( $result ) ) {
				$this->errors['form'] = $result->get_error_message();
				return false;
			}
			return true;
		}
		if ( ! empty( $data['scheduled_at'] ) ) {
			$data['scheduled_at'] = get_gmt_from_date( str_replace( 'T', ' ', $data['scheduled_at'] ) . ':00' );
		}
		$data['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		if ( $this->client && $this->id && strtolower( $this->saved_email ) !== $data['email'] ) {
			$result        = Invitation::change_email( $this->id, $this->saved_email, $data );
			$this->revoked = (int) $result;
		} elseif ( $this->id ) {
			$where  = array( 'id' => $this->id ) + ( $this->session->state ?? array( 'email' => $this->saved_email ) );
			$result = $this->db->update( $this->table, $data, $where );
			if ( 0 === $result ) {
				$this->errors['form'] = $this->session ? Session::conflict()->get_error_message() : __( 'This client has changed. Refresh the page and try again.', 'aperture' );
				return false;
			}
		} else {
			$data['created_at'] = $data['updated_at'];
			$result             = $this->db->insert( $this->table, $data );
		}
		if ( false === $result ) {
			$this->errors['form'] = __( 'Changes could not be saved.', 'aperture' );
			return false;
		}
		return true;
	}

	/**
	 * Render in place after a failed submission.
	 */
	public function render(): void {
		echo '<h1>' . esc_html( $this->heading ) . '</h1>';
		$this->notices();
		if ( $this->session ) {
			Admin_Booking::render( $this->session );
			$this->invitation?->render();
			$this->cover?->render();
			echo '<h2>' . esc_html__( 'Project Details', 'aperture' ) . '</h2>';
		}
		$choices = array();
		if ( isset( $this->fields['client_id'] ) ) {
			$choices = $this->clients();
			if ( ! $choices ) {
				echo '<p>' . esc_html__( 'Create a client before adding a project.', 'aperture' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=aperture-clients&action=add' ) ) . '">' . esc_html__( 'Add New Client', 'aperture' ) . '</a></p>';
				return;
			}
		}
		$this->details( $choices );
	}

	/**
	 * Show the result above the relevant forms.
	 */
	private function notices(): void {
		if ( $this->session && ! $this->errors && 'saved' === Admin::query( 'notice' ) ) {
			wp_admin_notice( __( 'Project saved.', 'aperture' ), array( 'type' => 'success' ) );
		}
		if ( $this->errors ) {
			$message = $this->client ? __( 'Client not saved. Check the highlighted fields.', 'aperture' ) : __( 'Project not saved. Check the highlighted fields.', 'aperture' );
			wp_admin_notice( $this->errors['form'] ?? $message, array( 'type' => 'error' ) );
		}
		if ( $this->warning ) {
			wp_admin_notice( $this->warning, array( 'type' => 'warning' ) );
		}
	}

	/**
	 * Leave closed projects available for reference only.
	 *
	 * @param list<array{id:string,name:string,email:string}> $choices Available clients.
	 */
	private function details( array $choices ): void {
		$closed = isset( $this->session->state['outcome'] );
		?>
		<form method="post" action="<?php echo esc_url( $this->session ? Admin_Booking::url( $this->id ) : '' ); ?>">
			<fieldset <?php disabled( $closed ); ?>>
			<?php wp_nonce_field( $this->nonce_action(), '_wpnonce', false ); ?>
			<?php if ( $this->warning ) : ?>
				<input type="hidden" name="confirmed_duplicate_email" value="<?php echo esc_attr( $this->values['email'] ?? '' ); ?>">
			<?php endif; ?>
			<table class="form-table" role="presentation">
				<?php foreach ( $this->fields as $key => [ $label, $max, $required ] ) : ?>
					<tr>
						<th scope="row"><label for="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?> <?php echo $required ? esc_html__( '(required)', 'aperture' ) : ''; ?></label></th>
						<td class="<?php echo isset( $this->errors[ $key ] ) ? 'form-invalid form-required' : ''; ?>">
							<?php $this->control( $key, $choices ); ?>
							<?php if ( isset( $this->errors[ $key ] ) ) : ?>
								<p class="error-message" id="<?php echo esc_attr( $key ); ?>-error"><?php echo esc_html( $this->errors[ $key ] ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
				<?php endforeach; ?>
			</table>
			</fieldset>
			<?php if ( ! $closed ) : ?>
			<p class="submit">
				<?php submit_button( $this->button, 'primary', 'submit', false ); ?>
				<a class="button-link" href="<?php echo esc_url( admin_url( 'admin.php?page=' . $this->page ) ); ?>"><?php esc_html_e( 'Cancel', 'aperture' ); ?></a>
			</p>
			<?php endif; ?>
		</form>
		<?php
	}

	/**
	 * Keep the selected client visible, including links from later result pages.
	 *
	 * @return list<array{id:string,name:string,email:string}>
	 */
	private function clients(): array {
		/**
		 * Choices for project creation.
		 *
		 * @var list<array{id:string,name:string,email:string}> $clients
		 */
		$clients = $this->db->get_results(
			$this->db->prepare(
				"SELECT id, CONCAT_WS(' ', first_name, last_name) AS name, email FROM %i
				ORDER BY id = %d DESC, last_name, first_name, id LIMIT 26",
				$this->db->prefix . 'aperture_clients',
				(int) $this->values['client_id']
			),
			ARRAY_A
		);
		return $clients;
	}

	/**
	 * Associate each invalid control with its own message.
	 *
	 * @param string                                          $key     Field name.
	 * @param list<array{id:string,name:string,email:string}> $choices Available clients.
	 */
	private function control( string $key, array $choices ): void {
		[, $max, $required] = $this->fields[ $key ];
		$value              = $this->values[ $key ] ?? '';
		$types              = array(
			'email'        => 'email',
			'phone'        => 'tel',
			'scheduled_at' => 'datetime-local',
		);
		$tag                = match ( $key ) {
			'client_id' => 'select',
			'notes'     => 'textarea',
			default     => 'input',
		};
		echo '<' . esc_attr( $tag ) . ' class="regular-text" name="' . esc_attr( $key ) . '" id="' . esc_attr( $key ) . '"';
		if ( $required ) {
			echo ' required';
		}
		if ( isset( $this->errors[ $key ] ) ) {
			echo ' aria-invalid="true" aria-describedby="' . esc_attr( $key ) . '-error"';
			if ( array_key_first( $this->errors ) === $key ) {
				echo ' autofocus';
			}
		}
		if ( 'select' === $tag ) {
			echo '><option value="">' . esc_html__( 'Select a client', 'aperture' ) . '</option>';
			foreach ( array_slice( $choices, 0, 25 ) as $choice ) {
				echo '<option value="' . esc_attr( $choice['id'] ) . '" ' . selected( $value, $choice['id'], false ) . '>' . esc_html( $choice['name'] . ' — ' . $choice['email'] ) . '</option>';
			}
			echo '</select>';
			if ( count( $choices ) > 25 ) {
				echo ' <a href="' . esc_url( admin_url( 'admin.php?page=aperture-clients' ) ) . '">' . esc_html__( 'Find a client', 'aperture' ) . '</a>';
			}
		} elseif ( 'textarea' === $tag ) {
			echo ' rows="5">' . esc_textarea( $value ) . '</textarea>';
		} else {
			echo ' type="' . esc_attr( $types[ $key ] ?? 'text' ) . '" value="' . esc_attr( $value ) . '" maxlength="' . esc_attr( (string) $max ) . '">';
		}
	}
}
