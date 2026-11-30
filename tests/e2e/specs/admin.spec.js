// @ts-check
/**
 * HealthWarden admin UI, end to end, in a real browser against a real WordPress site.
 */
const { test, expect } = require( '@playwright/test' );

const PAGES = {
	dashboard: 'healthwarden',
	issues: 'healthwarden-issues',
	scans: 'healthwarden-scans',
	logs: 'healthwarden-logs',
	reports: 'healthwarden-reports',
	settings: 'healthwarden-settings',
	tools: 'healthwarden-tools',
};
const admin = ( slug, extra = '' ) => `/wp-admin/admin.php?page=${ slug }${ extra }`;

/**
 * Fail the test on any JavaScript error or failed HealthWarden REST call.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {string[]} Collected problems.
 */
function watchErrors( page ) {
	const problems = [];
	page.on( 'pageerror', ( error ) => problems.push( `JS error: ${ error.message }` ) );
	page.on( 'console', ( msg ) => {
		if ( msg.type() === 'error' && ! /favicon|net::ERR_/.test( msg.text() ) ) {
			problems.push( `console: ${ msg.text() }` );
		}
	} );
	page.on( 'response', ( res ) => {
		if ( res.url().includes( 'healthwarden' ) && res.status() >= 500 ) {
			problems.push( `HTTP ${ res.status() } ${ res.url() }` );
		}
	} );
	return problems;
}

test.describe( 'HealthWarden admin', () => {
	test( 'every page renders without PHP or JavaScript errors and has one h1', async ( { page } ) => {
		const problems = watchErrors( page );
		for ( const [ name, slug ] of Object.entries( PAGES ) ) {
			const response = await page.goto( admin( slug ) );
			expect( response?.status(), name ).toBe( 200 );
			await expect( page.locator( '.wrap.healthwarden' ), name ).toBeVisible();
			await expect( page.locator( '.wrap.healthwarden h1' ), name ).toHaveCount( 1 );
			const body = await page.content();
			expect( body, `${ name } contains a PHP error` ).not.toMatch( /<b>(Fatal error|Warning|Notice|Deprecated)<\/b>|critical error on this website/ );
		}
		expect( problems ).toEqual( [] );
	} );

	test( 'a scan started in the browser runs to completion with live progress', async ( { page } ) => {
		const problems = watchErrors( page );
		await page.goto( admin( PAGES.scans ) );
		const panel = page.locator( '.sp-scan-panel' );

		// If a scan is already running, let it finish first.
		await expect( panel.locator( '.sp-scan-idle' ) ).toBeVisible( { timeout: 170000 } );
		// A fresh site has no history table yet: count first instead of waiting for a row that never appears.
		const historyCells = page.locator( '.sp-card table tbody tr td:first-child' );
		const previousTop = ( await historyCells.count() ) > 0 ? await historyCells.first().textContent() : '0';

		await panel.locator( 'summary' ).click();
		for ( const box of await panel.locator( 'input[name="modules[]"]' ).all() ) {
			const value = await box.getAttribute( 'value' );
			await box.setChecked( value === 'plugins' || value === 'themes' );
		}
		await panel.getByRole( 'button', { name: 'Start full scan' } ).click();

		await expect( panel.locator( '.sp-scan-running' ) ).toBeVisible();
		await expect( panel.getByRole( 'progressbar' ) ).toBeVisible();
		// The page reloads itself when the scan completes.
		await page.waitForLoadState( 'load' );
		await expect( page.locator( '.sp-scan-panel .sp-scan-idle' ) ).toBeVisible( { timeout: 150000 } );

		const topRow = page.locator( '.sp-card table tbody tr' ).first();
		await expect( topRow ).toContainText( 'Completed' );
		expect( Number( await topRow.locator( 'td' ).first().textContent() ) ).toBeGreaterThan( Number( previousTop ) );
		expect( problems ).toEqual( [] );
	} );

	test( 'issues can be filtered, searched, bulk-updated and viewed', async ( { page } ) => {
		await page.goto( admin( PAGES.issues, '&status=all' ) );
		const rows = page.locator( '#the-list tr' );
		test.skip( ( await rows.count() ) === 0 || ( await page.locator( '#the-list .no-items' ).count() ) > 0, 'No issues on this site yet.' );

		// Filter by category.
		await page.selectOption( '#healthwarden-filter-scanner', 'themes' );
		await page.click( '#post-query-submit, input[name="filter_action"]' );
		await expect( page ).toHaveURL( /scanner=themes/ );
		for ( const cell of await page.locator( '#the-list td.column-scanner' ).all() ) {
			await expect( cell ).toHaveText( 'Themes' );
		}

		// Search box.
		await page.goto( admin( PAGES.issues, '&status=all' ) );
		const firstTitle = ( await page.locator( '#the-list .row-title' ).first().textContent() ) || '';
		const term = firstTitle.split( /\s+/ ).slice( 0, 2 ).join( ' ' );
		await page.fill( '#healthwarden-issue-search-input', term );
		await page.click( '#search-submit' );
		await expect( page.locator( '#the-list .row-title' ).first() ).toContainText( term );

		// Bulk: mark the first issue "in progress", then back to "open".
		await page.goto( admin( PAGES.issues, '&status=all' ) );
		const firstRow = page.locator( '#the-list tr' ).first();
		const id = await firstRow.locator( 'input[name="issue[]"]' ).getAttribute( 'value' );
		await firstRow.locator( 'input[name="issue[]"]' ).check();
		await page.selectOption( '#bulk-action-selector-top', 'mark_in_progress' );
		await page.click( '#doaction' );
		await expect( page.locator( '.notice-success' ) ).toContainText( '1 issue updated' );
		await page.goto( admin( PAGES.issues, `&issue=${ id }` ) );
		await expect( page.locator( '.sp-detail-badges' ) ).toContainText( 'In progress' );

		// Detail page: change status back via the form.
		await page.selectOption( '#sp-status-select', 'open' );
		await page.getByRole( 'button', { name: 'Update status' } ).click();
		await expect( page.locator( '.sp-detail-badges' ) ).toContainText( 'Open' );

		// Recheck shows an inline result without leaving the page.
		await page.getByRole( 'button', { name: 'Recheck now' } ).click();
		await expect( page.locator( '.sp-recheck-result' ) ).toHaveText( /Rechecked|only be verified|could not/, { timeout: 60000 } );
	} );

	test( 'settings tabs are keyboard accessible and values are validated server-side', async ( { page } ) => {
		await page.goto( admin( PAGES.settings ) );
		const tabs = page.getByRole( 'tab' );
		await expect( tabs ).toHaveCount( 7 );
		await tabs.first().click();
		await page.keyboard.press( 'ArrowRight' );
		await expect( page.getByRole( 'tab', { name: 'Links & images' } ) ).toHaveAttribute( 'aria-selected', 'true' );
		await expect( page.locator( '#sp-section-links' ) ).toBeVisible();
		await expect( page.locator( '#sp-section-scanning' ) ).toBeHidden();

		// Out-of-range values are clamped by the server (validation does not trust the browser).
		await page.getByRole( 'tab', { name: 'Scanning' } ).click();
		const original = await page.inputValue( '#sp-batch-size' );
		await page.locator( '#sp-batch-size' ).evaluate( ( el ) => {
			el.removeAttribute( 'max' );
			el.value = '9999';
		} );
		await page.getByRole( 'button', { name: 'Save settings' } ).click();
		await expect( page.locator( '#setting-error-settings_updated, .notice-success' ).first() ).toBeVisible();
		await page.getByRole( 'tab', { name: 'Scanning' } ).click();
		await expect( page.locator( '#sp-batch-size' ) ).toHaveValue( '50' );

		await page.fill( '#sp-batch-size', original );
		await page.getByRole( 'button', { name: 'Save settings' } ).click();
		await page.getByRole( 'tab', { name: 'Scanning' } ).click();
		await expect( page.locator( '#sp-batch-size' ) ).toHaveValue( original );
	} );

	test( 'destructive tools ask for confirmation and do nothing when cancelled', async ( { page } ) => {
		await page.goto( admin( PAGES.tools ) );
		const before = await page.locator( '#sp-sysinfo' ).inputValue();
		await page.getByRole( 'button', { name: 'Delete data' } ).click();
		const dialog = page.locator( '#sp-confirm-dialog' );
		await expect( dialog ).toBeVisible();
		await expect( dialog ).toContainText( 'cannot be undone' );
		await dialog.getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( dialog ).toBeHidden();
		await expect( page ).toHaveURL( /page=healthwarden-tools$/ );
		expect( await page.locator( '#sp-sysinfo' ).inputValue() ).toBe( before );

		await page.goto( admin( PAGES.dashboard ) );
		await expect( page.locator( '.sp-score-card' ) ).toBeVisible();
	} );

	test( 'reports: printable HTML report and CSV export', async ( { page } ) => {
		await page.goto( admin( PAGES.reports ) );
		const [ popup ] = await Promise.all( [
			page.waitForEvent( 'popup' ),
			page.getByRole( 'link', { name: /Open printable report/ } ).click(),
		] );
		await popup.waitForLoadState();
		await expect( popup.locator( 'h1' ) ).toContainText( 'Website health report' );
		await expect( popup.getByRole( 'button', { name: 'Print or save as PDF' } ) ).toBeVisible();
		await expect( popup.locator( 'h2', { hasText: 'Website configuration' } ) ).toBeVisible();
		await popup.close();

		const [ download ] = await Promise.all( [
			page.waitForEvent( 'download' ),
			page.getByRole( 'link', { name: 'All issues' } ).click(),
		] );
		expect( download.suggestedFilename() ).toMatch( /^healthwarden-issues-\d{4}-\d{2}-\d{2}\.csv$/ );
		const csv = require( 'fs' ).readFileSync( await download.path(), 'utf8' );
		expect( csv.replace( /^﻿/, '' ).split( '\n' )[ 0 ] ).toContain( 'Recommended action' );
	} );

	test( 'export and admin-post actions reject requests without a valid nonce', async ( { page } ) => {
		const response = await page.goto( '/wp-admin/admin-post.php?action=healthwarden_export_csv&status=all' );
		expect( response?.status() ).toBe( 403 );
		const tools = await page.request.post( '/wp-admin/admin-post.php', { form: { action: 'healthwarden_tools', tool: 'delete_all_data' } } );
		expect( tools.status() ).toBe( 403 );
	} );

	test( 'dashboard fits a phone screen without horizontal scrolling', async ( { page } ) => {
		await page.setViewportSize( { width: 390, height: 844 } );
		await page.goto( admin( PAGES.dashboard ) );
		const overflow = await page.evaluate( () => document.querySelector( '.wrap.healthwarden' ).scrollWidth - document.querySelector( '.wrap.healthwarden' ).clientWidth );
		expect( overflow ).toBeLessThanOrEqual( 1 );
	} );
} );

test.describe( 'Front end', () => {
	test.use( { storageState: { cookies: [], origins: [] } } );

	test( 'a visitor 404 is logged without query string, and HealthWarden adds nothing to the page', async ( { page, browser } ) => {
		const path = `/healthwarden-e2e-missing-${ Date.now() }`;
		const response = await page.goto( `${ path }?token=secret123&utm_source=x` );
		expect( response?.status() ).toBe( 404 );
		const html = await page.content();
		expect( html ).not.toContain( 'healthwarden' );

		const home = await page.goto( '/' );
		expect( home?.status() ).toBeLessThan( 400 );
		expect( await page.content() ).not.toMatch( /healthwarden/i );

		const adminContext = await browser.newContext( { storageState: 'storage/admin.json' } );
		const adminPage = await adminContext.newPage();
		await adminPage.goto( admin( PAGES.logs, `&tab=not_found&s=${ encodeURIComponent( path ) }` ) );
		const row = adminPage.locator( 'table tbody tr', { hasText: path } );
		await expect( row ).toHaveCount( 1 );
		await expect( row ).not.toContainText( 'secret123' );
		// Clean up the test entry.
		await row.getByRole( 'button', { name: 'Delete' } ).click();
		await expect( adminPage.locator( '.notice-success' ) ).toBeVisible();
		await adminContext.close();
	} );
} );
