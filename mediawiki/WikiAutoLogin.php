<?php

use MediaWiki\Exception\ErrorPageError;
use MediaWiki\Extension\CentralAuth\CentralAuthServices;
use MediaWiki\Extension\CentralAuth\CentralDomainUtils;
use MediaWiki\WikiMap\WikiMap;

// Run before ActionEntryPoint checks read access. A private wiki should check
// for a session before displaying its access notice, then enforce the normal
// read checks on return. Never infer a private page title for the return URL.
$wgHooks['BeforeInitialize'][] = static function ( $title, $unused, $out, $user, $request, $entry ) use ( $wi ) {
    if ( $request->getMethod() !== 'GET' || $request->getHeader( 'Sec-Fetch-Dest' ) !== 'document'
        || $request->getHeader( 'Sec-Fetch-Mode' ) !== 'navigate'
        || $request->getHeader( 'Sec-Purpose' ) || $request->getHeader( 'Purpose' )
        || !$title || $title->isSpecialPage() || $title->isExternal()
        || $entry->getAction() !== 'view'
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

    // ActionEntryPoint ignores BeforeInitialize's return value. Use its staged
    // redirect path (as UserNotLoggedIn does) so normal request shutdown runs.
    $redirect = static function ( string $url ) use ( $out ): never {
        throw new class( $out, $url ) extends ErrorPageError {
            public function __construct( private $out, private string $url ) {
                parent::__construct( 'login', 'login' );
            }

            public function report( $action = self::SEND_OUTPUT ) {
                $this->out->disableClientCache();
                $this->out->redirect( $this->url );
                if ( $action === self::SEND_OUTPUT ) {
                    $this->out->output();
                }
            }
        };
    };

    $origin = rtrim( $wi->server, '/' );
    $cookie = '__Host-NozomiLoginChecked';
    $checkedAt = (int)$request->getCookie( $cookie, '' );
    // CentralAuth appends centralAuthError on both success and failure. Strip
    // only our suffix, preserving the original query exactly. Without cookies,
    // render the marked page directly so a blocked cookie cannot cause a loop.
    if ( preg_match( '/[?&]nozomiLoginCheck=1&centralAuthError=[^&]*$/D', $uri, $match ) ) {
        if ( !$checkedAt ) {
            return true;
        }
        $redirect( $origin . substr( $uri, 0, -strlen( $match[0] ) ) );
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
    $redirect( $url );
};
