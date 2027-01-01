<?php
/**
 * Client routes on the clients subdomain and under /clients.
 *
 * @package Aperture
 */

declare(strict_types=1);

namespace Aperture;

defined( 'ABSPATH' ) || exit;

/**
 * Maps a request to a client route. Both entry points share one route table.
 */
final class Router {

	private const PREFIX = 'clients';

	private const ROUTES = array(
		'portal.home'    => '#^$#',
		'session.view'   => '#^session/[A-Za-z0-9_-]+$#',
		'session.cover'  => '#^session/[A-Za-z0-9_-]+/cover$#',
		'session.media'  => '#^session/[A-Za-z0-9_-]+/media/[1-9][0-9]*$#',
		'session.action' => '#^session/[A-Za-z0-9_-]+/action$#',
	);

	/**
	 * The clients hostname that belongs to the site's hostname.
	 *
	 * @param string $home_host Host of the site's home URL.
	 */
	public static function client_host( string $home_host ): string {
		return self::PREFIX . '.' . preg_replace( '/^www\./', '', strtolower( $home_host ) );
	}

	/**
	 * Build a trusted HTTPS origin from site configuration.
	 *
	 * @param bool $subdomain Use the dedicated client host.
	 */
	public static function origin( bool $subdomain ): string {
		$host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$port = wp_parse_url( home_url(), PHP_URL_PORT );
		$host = $subdomain ? self::client_host( $host ) : $host;
		return 'https://' . $host . ( $port && 443 !== $port ? ':' . $port : '' );
	}

	/**
	 * Scope cookies and links to the same public directory.
	 *
	 * @param bool $subdomain Use the dedicated client host.
	 */
	public static function session_path( bool $subdomain ): string {
		return $subdomain ? '/session/' : (string) wp_parse_url( home_url( '/clients/session/' ), PHP_URL_PATH );
	}

	/**
	 * Reduce a request to a portal path, or null when it is not a portal request.
	 *
	 * @param string $host      Requested host.
	 * @param string $path      Request path relative to the home URL.
	 * @param string $home_host Host of the site's home URL.
	 */
	public static function portal_path( string $host, string $path, string $home_host ): ?string {
		$path = trim( $path, '/' );

		if ( self::client_host( $home_host ) === strtolower( $host ) ) {
			// The subdomain root is the portal; it carries no /clients prefix.
			return 1 === preg_match( '#^($|session/)#', $path ) ? $path : null;
		}

		if ( self::PREFIX === $path ) {
			return '';
		}

		return str_starts_with( $path, self::PREFIX . '/' ) ? substr( $path, strlen( self::PREFIX ) + 1 ) : null;
	}

	/**
	 * Name the route for a portal path.
	 *
	 * @param string $portal_path Path inside the portal.
	 */
	public static function route( string $portal_path ): ?string {
		foreach ( self::ROUTES as $name => $pattern ) {
			if ( 1 === preg_match( $pattern, $portal_path ) ) {
				return $name;
			}
		}
		return null;
	}

	/**
	 * Handle portal requests before the theme and canonical redirects run.
	 *
	 * @param \WP $wp Current WordPress request.
	 */
	public static function dispatch( \WP $wp ): void {
		if ( is_admin() || isset( $wp->query_vars['rest_route'] ) ) {
			return;
		}

		$host      = isset( $_SERVER['HTTP_HOST'] ) && is_string( $_SERVER['HTTP_HOST'] )
			? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) )
			: '';
		$home_host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! is_string( $home_host ) ) {
			return;
		}

		$origin    = 'https://' . strtolower( $host );
		$subdomain = self::origin( true ) === $origin;
		$path      = self::portal_path( $subdomain ? self::client_host( $home_host ) : $home_host, $wp->request, $home_host );

		if ( null === $path ) {
			// The subdomain must not serve a second copy of the public site.
			if ( $subdomain ) {
				wp_safe_redirect( home_url( user_trailingslashit( '/' . $wp->request ) ), 302, 'Aperture' );
				exit;
			}
			return;
		}

		$route   = self::route( $path );
		$session = in_array( $route, array( 'session.view', 'session.action' ), true );
		self::send_private_headers( $session );
		if ( ! is_ssl() || ( ! $subdomain && self::origin( false ) !== $origin ) ) {
			status_header( 404 );
			exit;
		}
		if ( 'portal.home' === $route ) {
			status_header( 200 );
			require dirname( __DIR__ ) . '/templates/portal.php';
			exit;
		}

		if ( $session || 'session.cover' === $route ) {
			Access::serve( explode( '/', $path )[1], $subdomain, $route );
		}
		status_header( 404 );
		exit;
	}

	/**
	 * Keep portal responses out of caches and search indexes.
	 *
	 * @param bool $form Allow same-origin form submissions.
	 */
	private static function send_private_headers( bool $form ): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Shared cache-plugin convention.
		}
		header( 'Cache-Control: private, no-store' );
		header( 'X-Robots-Tag: noindex, nofollow, noarchive' );
		header( $form ? 'Referrer-Policy: same-origin' : 'Referrer-Policy: no-referrer' );
	}
}
