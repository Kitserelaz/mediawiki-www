<?php
// These hooks apply per-user CentralAuth decisions after local group lookup.
if ( !defined( 'MEDIAWIKI' ) ) {
	exit;
}

$wgAvailableRights[] = 'enable-checkuser-locally';
$wgAvailableRights[] = 'non-blockable';

$wgHooks['UserGetRights'][] = static function ( $user, &$rights ) {
    $centralUser = MediaWiki\Extension\CentralAuth\User\CentralAuthUser::getInstance( $user );
    $localGroups = MediaWiki\MediaWikiServices::getInstance()
        ->getUserGroupManager()->getUserEffectiveGroups( $user );
    if ( $centralUser->hasGlobalPermission( 'non-blockable' ) ) {
        $rights[] = 'ipblock-exempt';
    }

    if ( in_array( 'bureaucrat', $localGroups, true )
        && $centralUser->hasGlobalPermission( 'enable-checkuser-locally' )
    ) {
        array_push( $rights, ...FarmPermissionPolicy::DELEGATED_CHECKUSER );
    }

    $rights = array_values( array_unique( $rights ) );
    return true;
};
$wgHooks['BlockIp'][] = static function ( $block, $performer, &$reason ) {
    $target = $block->getTargetUserIdentity();
    if ( $target && MediaWiki\Extension\CentralAuth\User\CentralAuthUser::getInstance( $target )
        ->hasGlobalPermission( 'non-blockable' )
    ) {
        $reason[] = 'block-non-blockable';
        return false;
    }

    return true;
};
$wgHooks['GetUserBlock'][] = static function ( $user, $ip, &$block ) {
    if ( !MediaWiki\Extension\CentralAuth\User\CentralAuthUser::getInstance( $user )
        ->hasGlobalPermission( 'non-blockable' ) || !$block
    ) {
        return true;
    }

    if ( $block instanceof MediaWiki\Block\CompositeBlock ) {
        $hiddenBlocks = array_filter(
            $block->getOriginalBlocks(),
            static fn ( $originalBlock ) => $originalBlock->getHideName()
        );
        $block = $hiddenBlocks
            ? MediaWiki\Block\CompositeBlock::createFromBlocks( ...$hiddenBlocks )
            : null;
    } elseif ( !$block->getHideName() ) {
        $block = null;
    }

    return true;
};

$wgHooks['UserGetRightsRemove'][] = static function ( $user, &$rights ) {
    $centralUser = MediaWiki\Extension\CentralAuth\User\CentralAuthUser::getInstance( $user );
    // Never re-add rights removed by a session, block or another extension.
    foreach ( array_intersect( $rights, [ 'userrights', ...FarmPermissionPolicy::CENTRAL_ONLY ] ) as $right ) {
        if ( !$centralUser->hasGlobalPermission( $right ) ) {
            $rights = array_values( array_diff( $rights, [ $right ] ) );
        }
    }

    // Group membership rules alone cannot cover individual or delegated grants.
    $protected = $GLOBALS['wgFarmTwoFactorRights'] ?? [ 'lookupuser' ];
    if ( array_intersect( $rights, $protected ) ) {
        $services = MediaWiki\MediaWikiServices::getInstance();
        if ( !$services->hasService( 'OATHAuth.UserRepository' ) ||
            !$services->getService( 'OATHAuth.UserRepository' )->userHas2FAEnabled( $user )
        ) {
            $rights = array_values( array_diff( $rights, $protected ) );
        }
    }

    return true;
};
