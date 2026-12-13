/**
 * Playwright configuration for the end-to-end suite.
 *
 * Extends the WordPress defaults (login state, artefact paths, single worker)
 * and points them at this plugin's specs and its isolated test environment.
 *
 * @since 0.1.0
 */

const { defineConfig } = require( '@playwright/test' );
const baseConfig = require( '@wordpress/scripts/config/playwright.config.js' );

module.exports = defineConfig( {
	...baseConfig,
	testDir: './tests/e2e/specs',
	webServer: {
		...baseConfig.webServer,
		// The suite runs against the test environment so it never touches development data.
		command: 'npm run env:test:start',
	},
	use: {
		...baseConfig.use,
		// Traces are kept only when a test fails, which is enough to debug it and keeps runs fast.
		trace: 'retain-on-failure',
	},
} );
