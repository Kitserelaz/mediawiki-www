<?php
require_once dirname( __DIR__, 2 ) . '/mediawiki/FarmPermissionPolicy.php';

$permissions = [
	'sysop' => [ 'edit' => true, 'oathauth-recover-for-user' => true, 'deleterevision' => true ],
	'custom' => [ 'checkuser-temporary-account' => true, 'read' => true ],
	'checkuser-admin' => [ 'checkuser-temporary-account-auto-reveal' => true ],
	'checkuser' => [ 'checkuser' => true, 'checkuser-temporary-account-auto-reveal' => true ],
	'moderator' => [ 'moderation' => true ],
	'staff' => [ 'globalblock' => true, 'editothersprofiles-private' => true, 'giftadmin' => true ],
	'suppress' => [ 'hideuser' => true, 'deleterevision' => true, 'viewsuppressed' => true ],
];
$additional = [
	'user' => [ 'createnewwiki' => true ],
	'checkuser' => [ 'checkuser-temporary-account-auto-reveal' => true ],
];
$protected = [
	'checkuser', 'checkuser-admin', 'moderator', 'staff', 'suppress',
	'temporary-account-viewer', 'push-subscription-manager',
];
$central = [
	'lookupuser', 'massmessage', 'logentryimport', 'abusefilter-modify',
	'abusefilter-modify-global', 'abusefilter-view-private', 'abusefilter-log-private',
	'abusefilter-modify-restricted',
];
foreach ( [ 'custom', 'sysop', 'bureaucrat', 'staff' ] as $group ) {
	$permissions[$group] = ( $permissions[$group] ?? [] ) + array_fill_keys( $central, true );
}
$additional['sysop'] = array_fill_keys( $central, true );
foreach ( [ '*', 'user', 'confirmed', 'autoconfirmed' ] as $group ) {
	$permissions[$group] = array_fill_keys( FarmPermissionPolicy::BROAD_GROUP_EXCLUSIONS, true );
}
$permissions['sysop']['upload_by_url'] = true;
$permissions['sysop']['editsitejs'] = true;
FarmPermissionPolicy::apply( $permissions, $protected, $additional );
foreach ( [ 'sysop', 'custom', 'bureaucrat', 'bot', '*', 'user', ...$protected ] as $group ) {
	foreach ( FarmPermissionPolicy::RESERVED as $right ) {
		if ( ( $permissions[$group][$right] ?? null ) !== ( $group === 'user' && $right === 'createnewwiki' ) ) {
			throw new RuntimeException( "Unexpected grant: $group $right" );
		}
	}
}
foreach ( [ '*', 'user', 'confirmed', 'autoconfirmed' ] as $group ) {
	if ( array_intersect( array_keys( array_filter( $permissions[$group] ) ), FarmPermissionPolicy::BROAD_GROUP_EXCLUSIONS ) ) {
		throw new RuntimeException( "Broad local grant leaked to $group" );
	}
}
if ( array_diff( $central, FarmPermissionPolicy::RESERVED ) ||
	!$permissions['sysop']['upload_by_url'] || !$permissions['sysop']['editsitejs']
) {
	throw new RuntimeException( 'Unexpected change to local administration' );
}
if ( !$permissions['sysop']['edit'] || !$permissions['sysop']['deleterevision']
	|| !$permissions['custom']['read'] || !$permissions['staff']['giftadmin']
) {
	throw new RuntimeException( 'Unrelated or protected rights changed' );
}
$expected = [
	'checkuser-admin' => [],
	'checkuser' => [],
	'suppress' => [ 'deleterevision' ],
	'moderator' => [ 'moderation', 'block', 'delete' ],
	'bureaucrat' => [ 'userrights-limited', 'managewiki-settings' ],
];
foreach ( $expected as $group => $rights ) {
	$actual = array_keys( array_filter( $permissions[$group] ) );
	sort( $rights );
	sort( $actual );
	if ( $actual !== $rights ) {
		throw new RuntimeException( "Unexpected effective permissions for $group" );
	}
}
$matrix = [
	'bureaucrat' => [ 'editor', 'staff', 'reviewer' ],
	'sysop' => [ 'moderator' ],
	'custom' => [ 'checkuser', 'editor', 'checkuser-admin' ],
];
$filtered = FarmPermissionPolicy::filterAssignments( $matrix, $protected );
if ( $filtered !== [ 'bureaucrat' => [ 'editor', 'reviewer' ], 'sysop' => [], 'custom' => [ 'editor' ] ]
	|| FarmPermissionPolicy::filterAssignments( $filtered, $protected ) !== $filtered
) {
	throw new RuntimeException( 'Protected group assignment filter failed' );
}
define( 'MEDIAWIKI', true );
$wgHooks = $wgAvailableRights = [];
require dirname( __DIR__, 2 ) . '/mediawiki/FarmPermissionHooks.php';
foreach ( [ 'BlockIp', 'GetUserBlock', 'UserGetRights', 'UserGetRightsRemove' ] as $hook ) {
	if ( count( $wgHooks[$hook] ?? [] ) !== 1 || !is_callable( $wgHooks[$hook][0] ) ) {
		throw new RuntimeException( "Missing or duplicate hook: $hook" );
	}
}
echo "Farm permission policy passed\n";
