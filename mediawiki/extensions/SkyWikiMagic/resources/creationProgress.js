const status = document.getElementById( 'skywiki-creation-status' );
const destination = mw.config.get( 'wgSkyWikiCreationDestination' );

if ( status && destination && window.EventSource ) {
	const events = new EventSource( mw.config.get( 'wgSkyWikiCreationEvents' ) );
	const delayNotice = window.setTimeout( () => {
		status.textContent = mw.msg( 'createnewwiki-progress-delayed' );
	}, 30000 );

	events.addEventListener( 'ready', () => {
		window.clearTimeout( delayNotice );
		events.close();
		window.location.replace( destination );
	} );
	events.addEventListener( 'expired', () => {
		window.clearTimeout( delayNotice );
		events.close();
		status.textContent = mw.msg( 'createnewwiki-progress-unavailable' );
	} );
	events.addEventListener( 'error', () => {
		if ( events.readyState === EventSource.CLOSED ) {
			window.setTimeout( () => window.location.reload(), 5000 );
		}
	} );
} else if ( status && destination ) {
	window.setTimeout( () => window.location.reload(), 5000 );
}
