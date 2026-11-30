/**
 * Capture WordPress.org listing screenshots of the real HealthWarden interface.
 *
 * Usage (from tests/e2e):
 *   WP_URL=http://localhost:8089 WP_USER=admin WP_PASS=admin node screenshots.js
 *
 * Writes ../../.wordpress-org/screenshot-1.png … screenshot-6.png, matching the
 * "Screenshots" section of readme.txt.
 */
const { chromium } = require( '@playwright/test' );
const path = require( 'path' );
const fs = require( 'fs' );

const base = ( process.env.WP_URL || 'http://localhost:8089' ).replace( /\/$/, '' );
const out = path.resolve( __dirname, '..', '..', '.wordpress-org' );

( async () => {
	fs.mkdirSync( out, { recursive: true } );
	const browser = await chromium.launch( { channel: process.env.PW_CHANNEL || 'chrome' } );
	const page = await browser.newPage( { viewport: { width: 1440, height: 1000 }, deviceScaleFactor: 1 } );

	await page.goto( `${ base }/wp-login.php` );
	await page.fill( '#user_login', process.env.WP_USER || 'admin' );
	await page.fill( '#user_pass', process.env.WP_PASS || 'admin' );
	await Promise.all( [ page.waitForURL( /wp-admin/ ), page.click( '#wp-submit' ) ] );

	const admin = ( slug ) => `${ base }/wp-admin/admin.php?page=${ slug }`;
	const shots = [
		{ name: 1, url: admin( 'healthwarden' ), full: true },
		{ name: 2, url: admin( 'healthwarden-issues' ) },
		{ name: 3, url: null }, // Issue detail: first issue in the list.
		{ name: 4, url: admin( 'healthwarden-settings' ) },
		{ name: 5, url: admin( 'healthwarden-logs' ) + '&tab=not_found&orderby=hits' },
		{ name: 6, url: null }, // Printable report.
	];

	for ( const shot of shots ) {
		if ( 3 === shot.name ) {
			await page.goto( admin( 'healthwarden-issues' ) );
			await page.locator( '#the-list .row-title' ).first().click();
		} else if ( 6 === shot.name ) {
			await page.goto( admin( 'healthwarden-reports' ) );
			const [ popup ] = await Promise.all( [ page.waitForEvent( 'popup' ), page.getByRole( 'link', { name: /Open printable report/ } ).click() ] );
			await popup.waitForLoadState();
			await popup.setViewportSize( { width: 1200, height: 1000 } );
			await popup.screenshot( { path: path.join( out, 'screenshot-6.png' ) } );
			await popup.close();
			continue;
		} else {
			await page.goto( shot.url );
		}
		await page.waitForLoadState( 'networkidle' );
		await page.screenshot( { path: path.join( out, `screenshot-${ shot.name }.png` ), fullPage: !! shot.full } );
	}

	await browser.close();
	console.log( `Screenshots written to ${ out }` );
} )().catch( ( error ) => {
	console.error( error );
	process.exit( 1 );
} );
