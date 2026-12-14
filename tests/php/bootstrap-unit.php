<?php
/**
 * Bootstrap for the unit suite.
 *
 * Unit tests cover code that does not need WordPress (the permissions and
 * workflow rules), so this only loads the Composer autoloader. That keeps the
 * suite fast enough for mutation testing, which runs it many times.
 *
 * @package SocialDispatch\Tests
 * @since   0.1.0
 */

declare( strict_types = 1 );

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
