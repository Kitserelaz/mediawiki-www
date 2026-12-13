<?php

use MediaWiki\Extension\CentralAuth\CentralAuthServices;
use MediaWiki\Request\WebRequest;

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
        if ( $request->getHeader( 'Sec-Fetch-Site' ) !== 'cross-site' ) {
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
// BeforeInitialize also covers a private wiki's access notice. The visitor
// gets the normal anonymous response until CentralAuth verifies a local login.
$wgHooks['BeforeInitialize'][] = static function ( $title, $unused, $out, $user, $request, $entry ) {
    if ( !$user->isAnon() ) {
        return true;
    }
    $out->addJsConfigVars( 'wgNozomiAutoLogin', false );
    if ( $request->getCookie( 'NozomiLoggedIn', '' ) !== '1'
        || $request->getMethod() !== 'GET' || $request->getHeader( 'Sec-Fetch-Dest' ) !== 'document'
        || $request->getHeader( 'Sec-Fetch-Mode' ) !== 'navigate'
        || $request->getHeader( 'Sec-Purpose' ) || $request->getHeader( 'Purpose' )
        || !$title || $title->isSpecialPage() || $title->isExternal()
        || $entry->getAction() !== 'view' || $request->getCheck( 'veaction' )
        || $request->getCheck( 'diff' ) || $request->getHeader( 'Authorization' )
        || !CentralAuthServices::getSharedDomainUtils()->isSul3Enabled( $request )
    ) {
        return true;
    }

    $out->disableClientCache();
    $out->addJsConfigVars( 'wgNozomiAutoLogin', true );
    return true;
};
