/** Reuse the rendered menu, including the wiki's sidebar fallback, in both mobile headers. */
function init() {
	const menus = document.querySelectorAll( '.mw-header .vector-header-start .mw-portlet-navigation' );
	const navs = document.querySelectorAll( '.mobile-navigation' );
	const buttons = document.querySelectorAll( '.mobile-navigation-show-toggle' );
	for ( const nav of navs ) {
		for ( const menu of menus ) {
			nav.appendChild( menu.cloneNode( true ) );
		}
		nav.addEventListener( 'click', ( event ) => {
			const heading = event.target.closest( '.vector-menu-heading, .utw-navbar-parent > .utw-navbar-subitem-link' );
			if ( heading ) {
				heading.parentElement.classList.toggle( 'shown' );
			}
		} );
	}
	for ( const button of buttons ) {
		button.hidden = menus.length === 0;
		button.addEventListener( 'click', () => {
			const show = button.getAttribute( 'aria-expanded' ) !== 'true';
			for ( const toggle of buttons ) {
				toggle.setAttribute( 'aria-expanded', String( show ) );
			}
			for ( const nav of navs ) {
				nav.classList.toggle( 'shown', show );
			}
		} );
	}
}

module.exports = init;
