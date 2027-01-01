<?php
/**
 * Aperture administration screens.
 *
 * @package Aperture
 */

declare(strict_types=1);

namespace Aperture;

defined( 'ABSPATH' ) || exit;

/**
 * Register the menu and process record changes before WordPress emits HTML.
 */
final class Admin {

	/**
	 * The active add or edit form, if any.
	 *
	 * @var Admin_Form|null
	 */
	private ?Admin_Form $form = null;

	/**
	 * Bind a list and its forms to one menu page.
	 *
	 * @param string $page Menu slug.
	 */
	private function __construct( private string $page ) {}

	/**
	 * Projects is the default Aperture screen.
	 */
	public static function menu(): void {
		$projects = __( 'Projects', 'aperture' );
		$clients  = __( 'Clients', 'aperture' );
		$settings = __( 'Settings', 'aperture' );
		add_menu_page( $projects, 'Aperture', 'manage_options', 'aperture', '', 'dashicons-camera' );
		foreach ( array(
			'aperture'         => $projects,
			'aperture-clients' => $clients,
		) as $slug => $label ) {
			$screen = new self( $slug );
			$hook   = add_submenu_page( 'aperture', $label, $label, 'manage_options', $slug, array( $screen, 'render' ) );
			if ( $hook ) {
				add_action( "load-{$hook}", array( $screen, 'load' ) );
			}
		}
		add_submenu_page( 'aperture', $settings, $settings, 'manage_options', 'aperture-settings', array( Settings::class, 'render' ) );
	}

	/**
	 * Require the configured HTTPS admin origin, including any nonstandard port.
	 */
	public static function require_origin(): void {
		$origin = wp_parse_url( admin_url(), PHP_URL_HOST );
		$port   = wp_parse_url( admin_url(), PHP_URL_PORT );
		if ( is_string( $origin ) && $port && 443 !== $port ) {
			$origin .= ':' . $port;
		}
		if ( ! current_user_can( 'manage_options' ) || ! is_ssl() || ! is_string( $origin ) || 'https://' . strtolower( $origin ) !== get_http_origin() ) {
			wp_die( esc_html__( 'This request could not be verified.', 'aperture' ), 403 );
		}
	}

	/**
	 * Read a display parameter. Record writes are separately nonce-checked.
	 *
	 * @param string $key Parameter name.
	 */
	public static function query( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen parameters.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
	}

	/**
	 * Keep invalid submissions in this request and redirect only on success.
	 */
	public function load(): void {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) || ! Database::is_current() || ! $wpdb instanceof \wpdb ) {
			wp_die( esc_html__( 'This page is unavailable.', 'aperture' ), 403 );
		}
		$action = self::query( 'action' );
		if ( ! in_array( $action, array( 'add', 'edit' ), true ) ) {
			return;
		}

		$id = 'edit' === $action ? (int) filter_var( self::query( 'id' ), FILTER_VALIDATE_INT ) : 0;
		if ( 'edit' === $action && $id < 1 ) {
			wp_die( esc_html__( 'Record not found.', 'aperture' ), 404 );
		}

		$this->form = new Admin_Form( $wpdb, $this->page, $id );
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			return;
		}

		self::require_origin();
		if ( $this->form->save() ) {
			$url = 'aperture' === $this->page && $id ? Admin_Booking::url( $id ) : admin_url( 'admin.php?page=' . $this->page );
			if ( $this->form->revoked ) {
				$url = add_query_arg( 'revoked', $this->form->revoked, $url );
			}
			wp_safe_redirect( $url . '&notice=saved' );
			exit;
		}
	}

	/**
	 * Render the requested screen.
	 */
	public function render(): void {
		global $wpdb;
		if ( ! current_user_can( 'manage_options' ) || ! $wpdb instanceof \wpdb ) {
			wp_die( esc_html__( 'This page is unavailable.', 'aperture' ), 403 );
		}

		echo '<div class="wrap">';
		if ( $this->form ) {
			$this->form->render();
		} else {
			$list = new Admin_List( $wpdb, $this->page );
			$list->render();
		}
		echo '</div>';
	}
}
