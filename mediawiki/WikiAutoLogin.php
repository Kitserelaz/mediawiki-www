<?php

use MediaWiki\Exception\ErrorPageError;
use MediaWiki\Extension\CentralAuth\CentralAuthServices;
use MediaWiki\Extension\CentralAuth\CentralDomainUtils;
use MediaWiki\Request\WebRequest;
use MediaWiki\WikiMap\WikiMap;

// A hint only. CentralAuth still validates the host-only session at auth.nozomi.wiki.
// No account identifier, local session or access decision is shared here.
$setNozomiHint = static function ( WebRequest $request, bool $present ): void {
    $options = [
        'prefix' => '', 'domain' => 'nozomi.wiki', 'path' => '/',
        'secure' => true, 'httpOnly' => true, 'sameSite' => 'Lax',
    ];
    if ( $present ) {
        $request->response()->setCookie( 'NozomiLoggedIn', '1', time() + 30 * 86400, $options );
    } else {
        $request->response()->clearCookie( 'NozomiLoggedIn', $options );
    }
};

$wgHooks['UserLoginComplete'][] = static function ( $user ) use ( $setNozomiHint ) {
    if ( $user->isNamed() ) {
        $setNozomiHint( $user->getRequest(), true );
    }
};
$wgHooks['UserLogoutComplete'][] = static function ( $user ) use ( $setNozomiHint ) {
    $setNozomiHint( $user->getRequest(), false );
};

if ( ( $_SERVER['HTTP_HOST'] ?? '' ) === 'auth.nozomi.wiki' ) {
    // Only the shared host can determine whether the global session expired.
    // A third-party check from a custom domain might have its cookies blocked.
    $wgHooks['SpecialPageBeforeExecute'][] = static function ( $special, $subPage ) use ( $setNozomiHint ) {
        if ( $special->getName() !== 'CentralAutoLogin'
            || !in_array( $subPage, [ 'checkLoggedIn', 'deleteCookies' ], true )
        ) {
            return true;
        }
        $request = $special->getRequest();
        // An external link can keep Sec-Fetch-Site: cross-site throughout
        // the redirect chain. Only the top-level check can rely on Lax cookies there.
        $navigation = $request->getHeader( 'Sec-Fetch-Dest' ) === 'document'
            && $request->getHeader( 'Sec-Fetch-Mode' ) === 'navigate'
            && $request->getVal( 'type' ) === 'redirect';
        if ( $navigation || $request->getHeader( 'Sec-Fetch-Site' ) !== 'cross-site' ) {
            $named = $special->getUser()->isNamed();
            if ( $named !== ( $request->getCookie( 'NozomiLoggedIn', '' ) === '1' ) ) {
                $setNozomiHint( $request, $named );
            }
        }
        return true;
    };
    return;
}

$wgCacheVaryCookies[] = 'NozomiLoggedIn';
// Run before ActionEntryPoint checks read access. A private wiki should check
// for a session before displaying its access notice, then enforce the normal
// read checks on return. Never infer a private page title for the return URL.
$wgHooks['BeforeInitialize'][] = static function ( $title, $unused, $out, $user, $request, $entry ) use ( $wi ) {
    // No anonymous script or no-JS pixel should race the server-side check.
    $out->addJsConfigVars( 'wgNozomiAutoLogin', false );
    $hint = $request->getCookie( 'NozomiLoggedIn', '' ) === '1';
    $anon = $user->isAnon();
    $returning = $request->getCheck( 'nozomiLoginCheck' );
    if ( !$returning && ( !$hint || !$anon ) ) {
        return true;
    }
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
    $checked = $request->getCookie( $cookie, '' ) === '1';
    // The auth host may have cleared the hint or established a local session.
    // Clean only the suffix we added, without re-encoding the original query.
    // If the attempt cookie was rejected and the hint remains, render the
    // marked page directly. Never trust the reported status as proof of login.
    if ( $returning ) {
        if ( ( $checked || !$hint || !$anon )
            && preg_match( '/[?&]nozomiLoginCheck=1&centralAuthError=[^&]*$/D', $uri, $match )
        ) {
            $redirect( $origin . substr( $uri, 0, -strlen( $match[0] ) ) );
        }
        return true;
    }

    if ( $checked || !CentralAuthServices::getSharedDomainUtils()->isSul3Enabled( $request ) ) {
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
    $request->response()->setCookie( $cookie, '1', time() + 60, [
        'prefix' => '', 'path' => '/', 'domain' => '', 'secure' => true,
        'httpOnly' => true, 'sameSite' => 'Lax',
    ] );
    $redirect( $url );
};
