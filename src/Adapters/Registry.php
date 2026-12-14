<?php
/**
 * Finds platform adapters.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Adapters;

/**
 * The adapters available on this site (docs/ARCHITECTURE.md, section 6).
 *
 * @since 0.2.0
 */
final class Registry {

	/**
	 * Adapters built so far, by slug; null until the filter has run.
	 *
	 * @since 0.2.0
	 * @var array<string, Adapter>|null
	 */
	private ?array $adapters = null;

	/**
	 * Builds the registry.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, callable(): Adapter> $core The plugin's own adapters: slug to factory.
	 */
	public function __construct( private readonly array $core ) {
	}

	/**
	 * Every adapter, by slug.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, Adapter> The adapters, in registration order.
	 */
	public function all(): array {
		if ( null !== $this->adapters ) {
			return $this->adapters;
		}

		/**
		 * Filters the platform adapters.
		 *
		 * Add an entry to support another platform, or remove one to hide a
		 * platform on this site. Each value is a callable that returns an
		 * object implementing SocialDispatch\Adapters\Adapter, or the name of
		 * such a class with a constructor that needs no arguments. The key
		 * must equal the adapter's slug().
		 *
		 * @since 0.2.0
		 *
		 * @param array<string, callable|string> $factories Platform slug to adapter factory or class name.
		 */
		$factories = apply_filters( 'socdis_register_adapters', $this->core );

		$this->adapters = array();
		foreach ( is_array( $factories ) ? $factories : array() as $slug => $factory ) {
			$adapter = self::build( $factory );
			// An entry that is not what it claims is skipped, never trusted.
			if ( null !== $adapter && is_string( $slug ) && 1 === preg_match( '/^[a-z][a-z0-9_]{0,31}$/', $slug ) && $adapter->slug() === $slug ) {
				$this->adapters[ $slug ] = $adapter;
			}
		}
		return $this->adapters;
	}

	/**
	 * One adapter.
	 *
	 * @since 0.2.0
	 *
	 * @param string $slug Platform slug.
	 * @return Adapter|null The adapter; null when the platform is not available here.
	 */
	public function get( string $slug ): ?Adapter {
		return $this->all()[ $slug ] ?? null;
	}

	/**
	 * Forgets the built adapters, so the filter runs again.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function flush(): void {
		$this->adapters = null;
	}

	/**
	 * Builds one adapter from a filter entry.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $factory A callable or a class name.
	 * @return Adapter|null The adapter, or null when the entry is not usable.
	 */
	private static function build( mixed $factory ): ?Adapter {
		if ( is_string( $factory ) && class_exists( $factory ) && is_subclass_of( $factory, Adapter::class ) ) {
			return new $factory();
		}
		if ( $factory instanceof \Closure || ( is_callable( $factory ) && ! is_string( $factory ) ) ) {
			$adapter = $factory();
			return $adapter instanceof Adapter ? $adapter : null;
		}
		return null;
	}
}
