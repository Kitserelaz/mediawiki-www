// Run on a Test Wiki where ManageWiki has enabled UTVector.
// Usage: node docker/tests/utvector.cjs https://test.nozomi.wiki
const assert = require( 'node:assert/strict' );
const { chromium } = require( '@playwright/test' );

async function testSkin( browser, base ) {
	const context = await browser.newContext( { viewport: { width: 1440, height: 900 } } );
	const page = await context.newPage();
	const errors = [];
	page.on( 'pageerror', error => errors.push( error.message ) );
	page.on( 'response', response => {
		const { pathname } = new URL( response.url() );
		if ( response.status() >= 400 && ( pathname.endsWith( '/load.php' ) || pathname.includes( '/skins/UTVector/' ) ) ) {
			errors.push( pathname + ' returned ' + response.status() );
		}
	} );

	const result = await context.request.get( new URL( '/api.php', base ).href, {
		params: { action: 'query', meta: 'siteinfo', siprop: 'general|skins', format: 'json' }
	} );
	assert.ok( result.ok(), 'siteinfo returned ' + result.status() );
	const { general, skins } = ( await result.json() ).query;
	for ( const key of [ 'utvector', 'vector', 'vector-2022', 'citizen' ] ) {
		assert.ok( skins.some( skin => skin.code === key ), 'Missing skin ' + key );
	}
	const defaultSkin = skins.find( skin => 'default' in skin ).code;
	const article = new URL( general.base, base );
	async function visit( key, path ) {
		const url = new URL( path || article, base );
		if ( key ) {
			url.searchParams.set( 'useskin', key );
		}
		const response = await page.goto( url.href, { waitUntil: 'domcontentloaded' } );
		assert.equal( response.status(), 200 );
		await page.waitForFunction( () => window.mw && mw.config && mw.config.get( 'skin' ) && mw.loader );
		const skin = key || defaultSkin;
		assert.equal( await page.evaluate( () => mw.config.get( 'skin' ) ), skin );
		await page.locator( 'body.skin-' + skin + ' #mw-content-text' ).waitFor( { state: 'attached' } );
		if ( skin === 'utvector' ) {
			await page.waitForFunction( () => mw.loader.getState( 'skins.utvector.js' ) === 'ready' );
			await page.locator( '#vector-appearance input[type=radio]' ).first().waitFor( { state: 'attached' } );
			assert.equal( await page.locator( 'body.skin-vector' ).count(), 0 );
			const heading = page.locator( '.mw-header .mw-portlet-navigation .vector-menu-heading' ).first();
			assert.ok( ( await heading.textContent() ).trim(), 'Navigation heading is empty' );
			assert.ok( await page.locator( '[id="p-cactions"]' ).count() <= 1, 'Duplicate actions menu' );
		} else {
			assert.equal( await page.locator( '.utw-navbar-menu, .vector-primary-action-nav' ).count(), 0 );
			assert.notEqual( await page.evaluate( () => mw.loader.getState( 'skins.utvector.js' ) ), 'ready' );
		}
		console.log( 'Rendered', skin );
	}

	await visit();
	await visit( 'vector-2022' );
	const vectorAppearance = () => page.evaluate( () =>
		Array.from( document.documentElement.classList ).filter( name => /^(skin-theme|vector-feature-.*)-clientpref-/.test( name ) ).sort()
	);
	const original = await vectorAppearance();
	// The fork intentionally hides page tools on the main page.
	await visit( 'utvector', '/w/Special:Version' );
	assert.ok( await page.locator( '.mw-header .utw-navbar-menu a[href]' ).count() > 0 );
	await page.locator( '.sidebar-toggle' ).first().click();
	const isCollapsed = () => page.evaluate( () => mw.user.clientPrefs.get( 'utvector-feature-page-tools-pinned' ) === '0' );
	assert.ok( await isCollapsed() );
	const nextTheme = await page.evaluate( () => mw.user.clientPrefs.get( 'skin-theme' ) === 'os' ? 'day' : 'os' );
	await page.locator( '#vector-appearance input[value="' + nextTheme + '"]' ).evaluate( input => input.click() );
	await visit( 'vector-2022' );
	assert.deepEqual( await vectorAppearance(), original );
	await visit( 'vector' );
	await visit( 'utvector' );
	assert.ok( await isCollapsed() );
	assert.equal( await page.evaluate( () => mw.user.clientPrefs.get( 'skin-theme' ) ), nextTheme );
	await page.locator( '#p-cactions-checkbox' ).click();
	await page.locator( '#p-cactions .vector-menu-content a' ).first().waitFor( { state: 'visible' } );
	await page.locator( '#p-cactions-checkbox' ).click();
	await page.setViewportSize( { width: 390, height: 844 } );
	await page.locator( '.mw-header .mobile-navigation-show-toggle' ).click();
	const menu = page.locator( '.vector-header-container:not(.vector-sticky-header-container) .mobile-navigation' );
	await menu.locator( '.vector-menu-heading' ).first().click();
	await menu.locator( '.utw-navbar-menu a[href]' ).first().waitFor( { state: 'visible' } );
	assert.ok( await page.evaluate( () => document.documentElement.scrollWidth <= window.innerWidth + 1 ), 'Mobile overflow' );
	assert.deepEqual( errors, [] );
	console.log( 'Passed desktop, mobile navigation and preference isolation checks' );
}

(async () => {
	const browser = await chromium.launch();
	try {
		await testSkin( browser, new URL( process.argv[2] ) );
	} finally {
		await browser.close();
	}
})().catch( error => {
	console.error( error );
	process.exitCode = 1;
} );
