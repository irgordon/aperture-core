<?php
/**
 * Compatibility tests.
 *
 * @package ApertureCore
 */

namespace ApertureCore\Tests;

use ApertureCore\Requirements;
use PHPUnit\Framework\TestCase;

/** Runtime checks. */
final class RequirementsTest extends TestCase {
	/** Test minimum versions. */
	public function test_minimum_pair(): void {
		self::assertSame( '', Requirements::problem( '8.3.0', '7.2', false ) );
		self::assertSame( '', Requirements::problem( '8.3.38', '7.2.1', false ) );
	}

	/** Test studio versions. */
	public function test_studio_pair(): void {
		self::assertSame( '', Requirements::problem( '8.6.1', '7.2', false ) );
		self::assertSame( '', Requirements::problem( '8.6.2', '7.2.1', false ) );
	}

	/** Test unsupported PHP. */
	public function test_old_php_is_refused(): void {
		self::assertSame( 'php', Requirements::problem( '8.2.99', '7.2', false ) );
	}

	/** Test unsupported WordPress. */
	public function test_old_wordpress_is_refused(): void {
		self::assertSame( 'wp', Requirements::problem( '8.6.1', '7.1.99', false ) );
		self::assertSame( 'wp', Requirements::problem( '8.6.1', '0', false ) );
	}

	/** Test multisite. */
	public function test_multisite_is_refused(): void {
		self::assertSame( 'multisite', Requirements::problem( '8.6.1', '7.2', true ) );
	}
}
