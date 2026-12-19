<?php
require_once dirname( __DIR__, 2 ) . '/mediawiki/FarmPermissionPolicy.php';

$permissions = [
	'sysop' => [ 'edit' => true, 'oathauth-recover-for-user' => true, 'deleterevision' => true ],
	'custom' => [ 'checkuser-temporary-account' => true, 'read' => true ],
	'checkuser-admin' => [ 'checkuser' => true ],
];
$additional = [ 'user' => [ 'createnewwiki' => true ] ];
FarmPermissionPolicy::apply( $permissions, [ 'checkuser-admin' ], $additional );
foreach ( [ 'sysop', 'custom', 'bureaucrat', 'bot', '*', 'user' ] as $group ) {
	foreach ( FarmPermissionPolicy::RESERVED as $right ) {
		if ( ( $permissions[$group][$right] ?? null ) !== ( $additional[$group][$right] ?? false ) ) {
			throw new RuntimeException( "Unexpected grant: $group $right" );
		}
	}
}
if ( !$permissions['sysop']['edit'] || !$permissions['sysop']['deleterevision']
	|| !$permissions['custom']['read'] || $permissions['checkuser-admin'] !== [ 'checkuser' => true ]
) {
	throw new RuntimeException( 'Unrelated or protected rights changed' );
}
echo "Farm permission policy passed\n";
