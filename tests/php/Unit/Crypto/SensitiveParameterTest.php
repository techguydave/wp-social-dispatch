<?php
/**
 * Unit tests that keep secrets out of stack traces.
 *
 * @package SocialDispatch\Tests
 * @since   2.4.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Tests\Unit\Crypto;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Protects threat 15: a parameter that carries a token, a password or a request that holds one is marked `#[\SensitiveParameter]`, so no stack trace prints it.
 *
 * PHP lists the arguments of every call in a trace when the server's
 * `zend.exception_ignore_args` setting is off, as it often is on development
 * and staging sites, and error tools keep them. A marked parameter shows a
 * placeholder there instead of its value (found in the fourth review).
 *
 * @since 2.4.0
 * @coversNothing
 */
final class SensitiveParameterTest extends TestCase {

	/**
	 * Parameter names that always carry a secret, or the headers of a request that holds one.
	 *
	 * @since 2.4.0
	 * @var list<string>
	 */
	private const NAMES = array( 'token', 'password', 'secret', 'code', 'verifier', 'credentials', 'headers' );

	/**
	 * Parameters that carry a secret under another name: a request's address (a Threads token travels in it), options, body or form fields.
	 *
	 * @since 2.4.0
	 * @var array<string, list<string>>
	 */
	private const ALSO = array(
		'SocialDispatch\Http\Client::request'             => array( 'url', 'options' ),
		'SocialDispatch\Http\Client::send'                => array( 'url', 'args' ),
		'SocialDispatch\Http\Response::__construct'       => array( 'body', 'url' ),
		'SocialDispatch\Adapters\Api::send'               => array( 'url', 'options' ),
		'SocialDispatch\Adapters\Api::json'               => array( 'url', 'payload' ),
		'SocialDispatch\Adapters\Meta\Graph::call'        => array( 'params' ),
		'SocialDispatch\Adapters\Meta\Graph::data'        => array( 'params' ),
		'SocialDispatch\Adapters\RideWithGps\RideWithGpsAdapter::headers' => array( 'key' ),
		'SocialDispatch\Adapters\Connection::update'      => array( 'changed' ),
		'SocialDispatch\Adapters\ConnectRequest::__construct' => array( 'input' ),
		'SocialDispatch\Accounts\ConnectService::start'   => array( 'input' ),
		'SocialDispatch\Accounts\ConnectService::choices' => array( 'input' ),
		'SocialDispatch\Crypto\KeyRing::__construct'      => array( 'current', 'previous', 'derived' ),
		'SocialDispatch\Crypto\Secret::__construct'       => array( 'value' ),
	);

	/**
	 * Threat 15: every parameter that carries a secret as text or in an array is marked, wherever it is in the plugin.
	 *
	 * An object such as a `Secret`, an `Account` or a `Connection` prints as
	 * its class name, so only text and arrays need the mark.
	 *
	 * @since 2.4.0
	 *
	 * @return void
	 */
	public function test_parameters_that_carry_secrets_are_kept_out_of_traces(): void {
		$unmarked = array();
		$checked  = 0;
		foreach ( self::classes() as $class ) {
			foreach ( $class->getMethods() as $method ) {
				// A method with no body never runs, so no trace has a frame of it: the mark belongs on the method that implements it.
				if ( $method->isAbstract() || $method->getDeclaringClass()->getName() !== $class->getName() ) {
					continue;
				}
				foreach ( self::carriers( $method ) as $parameter ) {
					++$checked;
					if ( array() === $parameter->getAttributes( \SensitiveParameter::class ) ) {
						$unmarked[] = $class->getName() . '::' . $method->getName() . '( $' . $parameter->getName() . ' )';
					}
				}
			}
		}
		$this->assertSame( array(), $unmarked, 'Mark these with #[\SensitiveParameter].' );
		$this->assertGreaterThan( 40, $checked, 'The plugin\'s classes were all read.' );
	}

	/**
	 * Threat 15: the parameters named in the list of other names exist, so renaming one cannot quietly take it off the list.
	 *
	 * @since 2.4.0
	 *
	 * @return void
	 */
	public function test_every_named_carrier_exists(): void {
		foreach ( self::ALSO as $where => $names ) {
			list( $class, $method ) = explode( '::', $where );
			$this->assertTrue( method_exists( $class, $method ), $where );
			$found = array_map( static fn ( ReflectionParameter $parameter ): string => $parameter->getName(), ( new ReflectionMethod( $class, $method ) )->getParameters() );
			foreach ( $names as $name ) {
				$this->assertContains( $name, $found, $where );
			}
		}
	}

	/**
	 * The parameters of a method that carry a secret as text or in an array.
	 *
	 * @since 2.4.0
	 *
	 * @param ReflectionMethod $method The method.
	 * @return list<ReflectionParameter> Its parameters that must be marked.
	 */
	private static function carriers( ReflectionMethod $method ): array {
		$also     = self::ALSO[ $method->getDeclaringClass()->getName() . '::' . $method->getName() ] ?? array();
		$carriers = array();
		foreach ( $method->getParameters() as $parameter ) {
			$type = $parameter->getType();
			$kind = $type instanceof ReflectionNamedType ? $type->getName() : 'mixed';
			if ( in_array( $kind, array( 'string', 'array', 'mixed' ), true ) && ( in_array( $parameter->getName(), self::NAMES, true ) || in_array( $parameter->getName(), $also, true ) ) ) {
				$carriers[] = $parameter;
			}
		}
		return $carriers;
	}

	/**
	 * Every class, interface and enum of the plugin that loads without WordPress.
	 *
	 * The two image editors extend WordPress's own and take no secrets.
	 *
	 * @since 2.4.0
	 *
	 * @return list<ReflectionClass<object>> The classes.
	 */
	private static function classes(): array {
		$root    = dirname( __DIR__, 4 ) . '/src/';
		$files   = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		$classes = array();
		foreach ( $files as $file ) {
			if ( ! $file instanceof \SplFileInfo || 'php' !== $file->getExtension() || str_starts_with( $file->getFilename(), 'Flattening' ) ) {
				continue;
			}
			$name = 'SocialDispatch\\' . str_replace( '/', '\\', substr( $file->getPathname(), strlen( $root ), -4 ) );
			if ( class_exists( $name ) || interface_exists( $name ) || enum_exists( $name ) ) {
				$classes[] = new ReflectionClass( $name );
			}
		}
		return $classes;
	}
}
