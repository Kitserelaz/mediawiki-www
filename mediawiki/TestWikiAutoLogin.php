<?php

use MediaWiki\Extension\CentralAuth\CentralAuthServices;
use MediaWiki\Extension\CentralAuth\CentralDomainUtils;
use MediaWiki\WikiMap\WikiMap;

// Test-only pilot. Let CentralAuth check the existing session in a first-party
// navigation before the skin renders. No credentials are shared across sites.
$wgHooks['MediaWikiPerformAction'][] = static function ( $out, $article, $title, $user, $request, $entry ) {
    if ( $request->getMethod() !== 'GET' || $request->getHeader( 'Sec-Fetch-Dest' ) !== 'document'
        || $request->getHeader( 'Sec-Fetch-Mode' ) !== 'navigate'
        || $request->getHeader( 'Sec-Purpose' ) || $request->getHeader( 'Purpose' )
        || $entry->getAction() !== 'view' || $title->isSpecialPage()
        || $request->getCheck( 'veaction' ) || $request->getCheck( 'diff' )
        || $request->getHeader( 'Authorization' )
    ) {
        return true;
    }

    $uri = $request->getRequestURL();
    if ( !preg_match( '~^/(?:w/[^?]+|index\.php)?(?:\?|$)~D', $uri )
        || preg_match( '/[\x00-\x20\x7f]/', $uri )
    ) {
        return true;
    }

    $origin = 'https://test.nozomi.wiki';
    $cookie = '__Host-NozomiLoginChecked';
    $checkedAt = (int)$request->getCookie( $cookie, '' );
    // CentralAuth appends centralAuthError on both success and failure. Strip
    // only our suffix, preserving the original query exactly. Without cookies,
    // render the marked page directly so a blocked cookie cannot cause a loop.
    if ( preg_match( '/[?&]nozomiLoginCheck=1&centralAuthError=[^&]*$/D', $uri, $match ) ) {
        if ( !$checkedAt ) {
            return true;
        }
        $out->disableClientCache();
        $out->redirect( $origin . substr( $uri, 0, -strlen( $match[0] ) ) );
        return false;
    }

    // An arrival from a sibling wiki or a fresh address-bar visit may follow a
    // login elsewhere. Even there, throttle redirects across tabs and reloads.
    $arrival = in_array( $request->getHeader( 'Sec-Fetch-Site' ), [ 'same-site', 'none' ], true );
    if ( !$user->isAnon() || $request->getCheck( 'nozomiLoginCheck' )
        || ( $checkedAt && ( !$arrival || time() - $checkedAt < 15 ) )
        || !CentralAuthServices::getSharedDomainUtils()->isSul3Enabled( $request )
    ) {
        return true;
    }

    // Use the same short-lived, server-side return URL token as Special:UserLogin.
    $target = wfAppendQuery( $origin . $uri, [ 'nozomiLoginCheck' => 1 ] );
    $token = CentralAuthServices::getTokenManager()->tokenize( $target, 'centralautologin-returnurl' );
    $url = CentralAuthServices::getCentralDomainUtils()->getUrl(
        CentralDomainUtils::AUTOLOGIN_CENTRAL_DOMAIN_ID,
        'Special:CentralAutoLogin/checkLoggedIn',
        $request,
        [
            'type' => 'redirect',
            'returnUrlToken' => $token,
            'wikiid' => WikiMap::getCurrentWikiId(),
            'usesul3' => 1,
        ]
    );
    $request->response()->setCookie( $cookie, (string)time(), time() + 600, [
        'prefix' => '', 'path' => '/', 'domain' => '', 'secure' => true,
        'httpOnly' => true, 'sameSite' => 'Lax',
    ] );
    $out->disableClientCache();
    $out->redirect( $url );
    return false;
};
