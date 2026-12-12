<?php
/**
 * Tests for how the sitemap service obtains the core sitemap server.
 *
 * @package Saman\SEO\Tests\Unit\Service
 */

namespace Saman\SEO\Tests\Unit\Service;

use Saman\SEO\Service\Sitemap_Enhancer;
use Saman\SEO\Tests\TestCase;

use function Brain\Monkey\Functions\when;

/**
 * Core providers must be present even when another provider was registered first.
 */
class SitemapServerTest extends TestCase {

	/**
	 * A fake WP_Sitemaps with a registry and a register_sitemaps() that adds the core providers.
	 *
	 * @param array<string,object> $providers Providers already registered.
	 * @return object
	 */
	private function fake_server( array $providers ) {
		$registry = new class( $providers ) {
			/** @var array<string,object> */
			public $providers;

			public function __construct( array $providers ) {
				$this->providers = $providers;
			}

			public function get_providers() {
				return $this->providers;
			}

			public function get_provider( $name ) {
				return $this->providers[ $name ] ?? null;
			}
		};

		return new class( $registry ) {
			public $registry;
			public $registered = 0;

			public function __construct( $registry ) {
				$this->registry = $registry;
			}

			public function register_sitemaps() {
				++$this->registered;
				foreach ( array( 'posts', 'taxonomies', 'users' ) as $name ) {
					$this->registry->providers[ $name ] = (object) array( 'name' => $name );
				}
			}
		};
	}

	/**
	 * Calls the private getter.
	 *
	 * @param Sitemap_Enhancer $enhancer Service.
	 * @return mixed
	 */
	private function server( Sitemap_Enhancer $enhancer ) {
		$method = new \ReflectionMethod( $enhancer, 'get_sitemaps_server' );
		$method->setAccessible( true );

		return $method->invoke( $enhancer );
	}

	/**
	 * A custom provider registered before the core ones does not hide them.
	 */
	public function test_core_providers_registered_when_a_custom_provider_exists(): void {
		$fake = $this->fake_server( array( 'custom' => (object) array( 'name' => 'custom' ) ) );
		when( 'wp_sitemaps_get_server' )->justReturn( $fake );

		$this->server( new Sitemap_Enhancer() );

		$this->assertSame( 1, $fake->registered );
		$this->assertSame( array( 'custom', 'posts', 'taxonomies', 'users' ), array_keys( $fake->registry->get_providers() ) );
	}

	/**
	 * With the core providers already there nothing is registered again.
	 */
	public function test_core_providers_not_registered_twice(): void {
		$fake = $this->fake_server( array( 'posts' => (object) array( 'name' => 'posts' ) ) );
		when( 'wp_sitemaps_get_server' )->justReturn( $fake );

		$this->server( new Sitemap_Enhancer() );

		$this->assertSame( 0, $fake->registered );
	}

	/**
	 * An empty registry still gets the core providers.
	 */
	public function test_empty_registry_gets_core_providers(): void {
		$fake = $this->fake_server( array() );
		when( 'wp_sitemaps_get_server' )->justReturn( $fake );

		$this->server( new Sitemap_Enhancer() );

		$this->assertSame( 1, $fake->registered );
	}
}
