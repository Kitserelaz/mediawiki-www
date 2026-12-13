/* eslint-disable mediawiki/no-storage, mediawiki/no-cookie -- Consistency with inline/anon-set.js */
( function () {
	// Are we already logged in?
	if ( mw.config.get( 'wgUserName' ) !== null ) {
		return;
	}

	// If we are on Special:Userlogin and logged out, type=redirect autologin failed.
	// No point in trying the less reliable type=script version.
	if ( mw.config.get( 'wgCanonicalSpecialPageName' ) === 'Userlogin' ) {
		return;
	}

	// A recent login on a sibling wiki supersedes the per-wiki anonymous cache.
	// Keep the normal CentralAuth script handshake, including its session proof.
	if ( mw.config.get( 'wgNozomiAutoLogin' ) === true ) {
		const start = require( './data.json' ).startURL;
		if ( start ) {
			const original = location.href;
			let edited = false;
			document.addEventListener( 'input', () => {
				edited = true;
			}, { once: true } );
			mw.hook( 'centralauth.nozomiSessionReady' ).add( () => {
				if ( edited || location.href !== original || document.querySelector( '[contenteditable=true]:focus' ) ) {
					return;
				}
				// Reload once after the local account is verified. Citizen and
				// private access notices cannot be updated via #p-personal.
				try {
					const key = 'nozomiLoginReload';
					if ( +sessionStorage.getItem( key ) > Date.now() ) {
						return;
					}
					sessionStorage.setItem( key, Date.now() + 15000 );
				} catch ( e ) {
					return;
				}
				location.reload();
			} );
			mw.loader.load( start + '&_=' + Date.now() );
		}
		return;
	}

	// Do we already know we're logged out centrally?
	try {
		if ( +localStorage.getItem( 'CentralAuthAnon' ) > Date.now() ) {
			return;
		}
	} catch ( e ) {}

	// Optimisation: Avoid $.cookie() to reduce depencency cost for all pages.
	try {
		if ( /(^|; )CentralAuthAnon=1/.test( document.cookie ) ) {
			return;
		}
	} catch ( e ) {
		// If we can't read cookies, we can't write cookies either.
		// Don't even try autologin.
		return;
	}

	// Perform the actual logged-in check via a <script> tag.
	// The referenced URL will redirect a few times (HTTP 302) and then respond
	// with JavaScript code that completes the login.
	// The data comes from CentralAuthHooks::getCentralautologinJsData().
	let url = require( './data.json' ).startURL;

	if ( url ) {
		if ( mw.config.get( 'wgCanonicalSpecialPageName' ) === 'Userlogin' ) {
			url += '&return=1';

			const params = location.search.slice( 1 ).split( '&' );
			for ( let i = 0, len = params.length; i < len; i++ ) {
				const paramParts = params[ i ].split( '=' );
				const param = decodeURIComponent( paramParts[ 0 ] );
				if ( param === 'returnto' || param === 'returntoquery' ) {
					url += '&' + params[ i ];
				}
			}
		}
		mw.loader.load( url );
	}
}() );
