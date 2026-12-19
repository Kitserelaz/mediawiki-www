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
        foreach ( $GLOBALS['wgGroupPermissions']['checkuser-admin'] ?? [] as $right => $allowed ) {
            if ( $allowed ) {
                $rights[] = $right;
            }
        }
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
    if ( !$centralUser->hasGlobalPermission( 'userrights' ) ) {
        $rights = array_values( array_diff( $rights, [ 'userrights' ] ) );
    }

    return true;
};
