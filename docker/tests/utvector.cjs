// Run on a Test Wiki where ManageWiki has enabled UTVector.
// Usage: node docker/tests/utvector.cjs https://test.nozomi.wiki
const assert = require( 'node:assert/strict' );
const { chromium, expect } = require( '@playwright/test' );

// Exercise typical article markup and a wiki stylesheet in this tab only.
async function testTheme( page ) {
	await page.locator( '#mw-content-text' ).evaluate( content => {
		const sample = document.createElement( 'div' );
		sample.id = 'utvector-sample';
		sample.className = 'mw-parser-output';
		sample.innerHTML = `
			<a href="#example">Link</a>
			<button class="cdx-button cdx-button--action-progressive cdx-button--weight-primary" disabled>Disabled</button>
			<table class="wikitable">
				<tr><th scope="col">Heading</th><th scope="col">Values</th></tr>
				<tr><th scope="row">Row</th><td><ul><li>List item</li></ul>
					<div style="width: 580px">Wide content</div></td></tr>
			</table>
			<span class="bg-on-dark outline-on-dark"><img alt=""></span>
			<aside class="pi-theme-bg-on-light pi-theme-outline-on-light">
				<figure class="pi-image"><img alt=""></figure>
			</aside>
			<ul class="gallery"><li class="gallerybox"><div class="thumb"><img alt=""></div></li></ul>
			<ol class="references"><li>Source</li></ol>
			<div class="utvector-scroll-references"><ol class="references"><li>Source</li></ol></div>`;
		const logo = document.querySelector( '.mw-logo-icon' );
		if ( logo ) {
			for ( const img of sample.querySelectorAll( 'img' ) ) {
				img.src = logo.src;
				img.width = 32;
			}
		}
		content.prepend( sample );
	} );

	const sample = page.locator( '#utvector-sample' );
	const css = ( locator, property ) => locator.evaluate( ( element, key ) => getComputedStyle( element )[ key ], property );
	const heading = sample.locator( 'th[scope=col]' ).first();
	const button = page.locator( '#p-search .cdx-search-input__end-button' ).first();
	await page.mouse.move( 0, 0 );
	await expect( button ).toHaveCSS( 'background-color', await css( heading, 'backgroundColor' ) );
	await expect( sample.locator( 'td ul' ) ).not.toHaveCSS( 'list-style-type', 'none' );
	await expect( sample.locator( 'ol' ).first() ).toHaveCSS( 'max-height', 'none' );
	await expect( sample.locator( '.utvector-scroll-references' ) ).toHaveCSS( 'overflow-y', 'auto' );

	const override = await page.addStyleTag( { content: `
		body.skin-utvector {
			--color-progressive: light-dark(#613597, #cfadff);
			--background-color-progressive: #503070;
			--background-color-progressive--hover: #351557;
			--background-color-body: #403050;
			--background-image: linear-gradient(#eee, #fff);
			--night-art: linear-gradient(#403050, #110522);
			--background-size: cover;
			--file-bg: #cdf0ff;
			--utvector-references-max-height: 24px;
		}
		html.skin-theme-clientpref-day { --background-color-base: #fffaf0; }
		html.skin-theme-clientpref-night { --background-color-base: #201028; }
		html.skin-theme-clientpref-night body.skin-utvector { --background-image: var(--night-art); }
		@media (prefers-color-scheme: dark) {
			html.skin-theme-clientpref-os body.skin-utvector { --background-image: var(--night-art); }
		}
	` } );
	const theme = async mode => {
		await page.locator( '#vector-appearance input[value="' + mode + '"]' ).evaluate( input => input.click() );
		await page.locator( 'html.skin-theme-clientpref-' + mode ).waitFor( { state: 'attached' } );
	};
	const surface = page.locator( '.mw-page-container' );
	const body = page.locator( 'body' );
	await theme( 'night' );
	const nightArt = await css( body, 'backgroundImage' );
	assert.match( nightArt, /linear-gradient/ );
	await expect( surface ).toHaveCSS( 'background-color', 'rgb(32, 16, 40)' );
	await expect( sample.locator( 'a' ) ).toHaveCSS( 'color', 'rgb(207, 173, 255)' );
	await expect( heading ).toHaveCSS( 'background-color', 'rgb(80, 48, 112)' );
	await expect( sample.locator( 'th[scope=row]' ) ).not.toHaveCSS( 'background-color', 'rgb(80, 48, 112)' );
	await expect( button ).toHaveCSS( 'background-color', 'rgb(80, 48, 112)' );
	await expect( sample.locator( 'button' ) ).not.toHaveCSS( 'background-color', 'rgb(80, 48, 112)' );
	await expect( sample.locator( '.utvector-scroll-references' ) ).toHaveCSS( 'max-height', '24px' );
	await button.hover();
	await expect( button ).toHaveCSS( 'background-color', 'rgb(53, 21, 87)' );
	await page.mouse.move( 0, 0 );
	await expect( sample.locator( '.thumb img' ) ).toHaveCSS( 'background-color', 'rgb(205, 240, 255)' );
	await expect( sample.locator( '.outline-on-dark img' ) ).toHaveCSS( 'filter', /drop-shadow/ );
	await theme( 'day' );
	await expect( surface ).toHaveCSS( 'background-color', 'rgb(255, 250, 240)' );
	await expect( sample.locator( 'a' ) ).toHaveCSS( 'color', 'rgb(97, 53, 151)' );
	const dayArt = await css( body, 'backgroundImage' );
	assert.notEqual( dayArt, nightArt );
	await expect( sample.locator( '.outline-on-dark img' ) ).toHaveCSS( 'filter', 'none' );
	await expect( sample.locator( '.pi-image' ) ).toHaveCSS( 'background-color', 'rgb(205, 240, 255)' );
	await theme( 'os' );
	await page.emulateMedia( { colorScheme: 'light' } );
	await expect( body ).toHaveCSS( 'background-image', dayArt );
	await expect( sample.locator( '.pi-image img' ) ).toHaveCSS( 'filter', /drop-shadow/ );
	const light = await css( surface, 'backgroundColor' );
	await page.emulateMedia( { colorScheme: 'dark' } );
	await expect( surface ).not.toHaveCSS( 'background-color', light );
	await expect( sample.locator( '.pi-image img' ) ).toHaveCSS( 'filter', 'none' );
	await expect( sample.locator( '.outline-on-dark img' ) ).toHaveCSS( 'filter', /drop-shadow/ );
	await expect( body ).toHaveCSS( 'background-color', 'rgb(64, 48, 80)' );
	await expect( body ).toHaveCSS( 'background-image', nightArt );
	await expect( body ).toHaveCSS( 'background-size', 'cover' );

	await page.setViewportSize( { width: 390, height: 844 } );
	assert.ok( await sample.locator( 'table' ).evaluate( table =>
		table.scrollWidth > table.clientWidth && getComputedStyle( table ).overflowX === 'auto'
	), 'Wide tables scroll within the article' );
	assert.ok( await heading.evaluate( cell => {
		const range = document.createRange();
		range.selectNodeContents( cell );
		return range.getClientRects().length === 1;
	} ), 'Keep a single-word heading intact beside a wide cell' );
	assert.ok( await page.evaluate( () => document.documentElement.scrollWidth <= window.innerWidth + 1 ), 'Article overflow' );
	await override.evaluate( node => node.remove() );
	await sample.evaluate( node => node.remove() );
	console.log( 'Passed UTVector theme, per-wiki overrides and responsive content checks' );
}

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
			assert.equal( await page.evaluate( () => mw.loader.getState( 'skins.utvector.theme' ) ), 'ready' );
			await page.waitForFunction( () => mw.loader.getState( 'skins.utvector.js' ) === 'ready' );
			await page.locator( '#vector-appearance input[type=radio]' ).first().waitFor( { state: 'attached' } );
			assert.equal( await page.locator( 'body.skin-vector' ).count(), 0 );
			const heading = page.locator( '.mw-header .mw-portlet-navigation .vector-menu-heading' ).first();
			assert.ok( ( await heading.textContent() ).trim(), 'Navigation heading is empty' );
			assert.ok( await page.locator( '[id="p-cactions"]' ).count() <= 1, 'Duplicate actions menu' );
		} else {
			assert.notEqual( await page.evaluate( () => mw.loader.getState( 'skins.utvector.theme' ) ), 'ready' );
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
	await testTheme( page );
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
