// @ts-check
/**
 * Logs in once through the real WordPress login form and stores the session.
 */
const { chromium } = require( '@playwright/test' );
const fs = require( 'fs' );
const path = require( 'path' );

module.exports = async ( config ) => {
	const { baseURL, channel } = config.projects[ 0 ].use;
	const user = process.env.WP_USER || 'admin';
	const pass = process.env.WP_PASS || 'admin';

	fs.mkdirSync( path.join( __dirname, 'storage' ), { recursive: true } );
	const browser = await chromium.launch( { channel } );
	const page = await browser.newPage();
	if ( process.env.WP_LOGIN_URL ) {
		// One-click login URL provided by the local environment (e.g. Local's ?localwp_auto_login=1).
		await page.goto( process.env.WP_LOGIN_URL );
		await page.waitForURL( /wp-admin/ );
		await page.goto( `${ baseURL }/wp-admin/` );
		if ( page.url().includes( 'wp-login.php' ) ) {
			throw new Error( 'WP_LOGIN_URL did not log in.' );
		}
	} else {
		await page.goto( `${ baseURL }/wp-login.php` );
		await page.fill( '#user_login', user );
		await page.fill( '#user_pass', pass );
		await Promise.all( [ page.waitForURL( /wp-admin/ ), page.click( '#wp-submit' ) ] );
	}
	await page.context().storageState( { path: path.join( __dirname, 'storage', 'admin.json' ) } );
	await browser.close();
};
