// @ts-check
/**
 * Playwright configuration for HealthWarden end-to-end tests.
 *
 * Target site and credentials come from the environment (never hard-code real passwords):
 *   WP_URL   Base URL of a WordPress test site with HealthWarden active (default http://localhost:8089)
 *   WP_USER  Administrator user name (default "admin", the local test install's user)
 *   WP_PASS  Administrator password (default "admin", the local test install's password)
 *   PW_CHANNEL  Browser channel: "chrome" (installed Google Chrome, default), "msedge", or "chromium".
 */
const { defineConfig } = require( '@playwright/test' );

const baseURL = ( process.env.WP_URL || 'http://localhost:8089' ).replace( /\/$/, '' );

module.exports = defineConfig( {
	testDir: './specs',
	timeout: 180000,
	expect: { timeout: 15000 },
	fullyParallel: false,
	workers: 1,
	retries: 0,
	reporter: [ [ 'list' ], [ 'html', { open: 'never', outputFolder: 'report' } ] ],
	outputDir: 'test-results',
	globalSetup: require.resolve( './global-setup.js' ),
	use: {
		baseURL,
		storageState: 'storage/admin.json',
		channel: process.env.PW_CHANNEL || 'chrome',
		headless: true,
		viewport: { width: 1440, height: 1000 },
		screenshot: 'only-on-failure',
		trace: 'retain-on-failure',
	},
} );
