<?php

use MediaWiki\Actions\ActionEntryPoint;
use MediaWiki\Linker\Linker;
use MediaWiki\Output\OutputPage;
use MediaWiki\Request\WebRequest;
use MediaWiki\SpecialPage\DisabledSpecialPage;
use MediaWiki\Title\Title;
use MediaWiki\User\User;

// Use the registry's canonical built-in host, including newly provisioned wikis.
// Only the shared auth host and these sites participate in the Nozomi hint.
if ( function_exists( 'farmWikiUsesShortArticlePath' ) && !$wi->missing
    && ( ( ( $_SERVER['HTTP_HOST'] ?? '' ) === 'auth.nozomi.wiki' && $wi->getSharedDomain() === 'auth.nozomi.wiki' )
        || ( farmWikiUsesShortArticlePath( $wi->server )
            && ( $_SERVER['HTTP_HOST'] ?? '' ) === parse_url( $wi->server, PHP_URL_HOST ) ) )
) {
    require __DIR__ . '/WikiAutoLogin.php';
}

// Per-wiki settings that are incompatible with LocalSettings.php
switch ( $wi->dbname ) {
    case 'metawiki':
    case 'loginwiki':
    case 'testwiki':
        if ( $wi->dbname === 'metawiki' ) {
            wfLoadExtension( 'MoeCounter' );
        }

        $wgAutoConfirmAge = 2 * 86400;
        $wgAutoConfirmCount = 5;
        $wgTempAccountCreationThrottle = [
            [ 'count' => 1, 'seconds' => 1800 ],
            [ 'count' => 6, 'seconds' => 86400 ],
        ];
        $wgAccountCreationThrottle = [
            [ 'count' => 3, 'seconds' => 3600 ],
            [ 'count' => 10, 'seconds' => 86400 ],
        ];
        // MediaWiki shares the newbie subnet limit across accounts on IPv4 /24 and IPv6 /64.
        $wgRateLimits['edit']['subnet'] = [ 12, 1800 ];

        $wgHooks['getUserPermissionsErrors'][] = static function (
            Title $title, User $user, string $action, &$result
        ) {
            if ( !in_array( $action, [ 'edit', 'create', 'move', 'move-target' ], true ) ) {
                return true;
            }

            // The noticeboard talk page remains open for reports.
            if ( $title->inNamespace( NS_MAIN ) ) {
                $requiredRight = match ( $title->getDBkey() ) {
                    'News', 'Admin_Noticeboard' => 'editsemiprotected',
                    'News/header', 'Admin_Noticeboard/header' => 'editprotected',
                    default => null,
                };
                if ( $requiredRight !== null && ( !$user->isNamed() || !$user->isAllowed( $requiredRight ) ) ) {
                    $result = 'protectedpagetext';
                    return false;
                }
            }

            // Reserve creation of a root user page for its owner or a moderator.
            if ( in_array( $action, [ 'create', 'move-target' ], true ) && $title->inNamespace( NS_USER )
                && !str_contains( $title->getDBkey(), '/' ) && $title->getText() !== $user->getName()
                && !$user->isAllowed( 'editprotected' )
            ) {
                $result = 'badaccess-group0';
                return false;
            }

            return true;
        };
        break;
}
