<?php
// Run from maintenance/run.php eval on Meta after backing up mw_permissions.
// Dry run unless the operator explicitly sets $applyLocalPermissionCleanup = true.
use MediaWiki\MediaWikiServices;
use Miraheze\ManageWiki\Helpers\Factories\ModuleFactory;

if ( PHP_SAPI !== 'cli' || !defined( 'MEDIAWIKI' ) ) {
	exit( 1 );
}
require_once dirname( __DIR__ ) . '/mediawiki/FarmPermissionPolicy.php';

$services = MediaWikiServices::getInstance();
$config = $services->getMainConfig();
$protected = $config->get( 'ManageWikiPermissionsDisallowedGroups' );
$db = $services->get( 'ManageWikiDatabaseUtils' )->getGlobalPrimaryDB();
$stores = $services->get( 'ManageWikiDataStoreFactory' );
$apply = ( $applyLocalPermissionCleanup ?? false ) === true;
$changes = [];
$counts = [];
$refresh = [];

foreach ( $db->newSelectQueryBuilder()
	->select( [ 'perm_dbname', 'perm_group', 'perm_permissions' ] )
	->from( 'mw_permissions' )->caller( __FILE__ )->fetchResultSet() as $row
) {
	if ( in_array( $row->perm_group, $protected, true ) ) {
		continue;
	}
	$rights = json_decode( $row->perm_permissions, true, 512, JSON_THROW_ON_ERROR );
	if ( !array_is_list( $rights ) ) {
		throw new RuntimeException( 'Unexpected permission list' );
	}
	$removed = array_intersect( $rights, FarmPermissionPolicy::RESERVED );
	if ( !$removed ) {
		continue;
	}
	foreach ( $removed as $right ) {
		$counts[$right] = ( $counts[$right] ?? 0 ) + 1;
	}
	$changes[] = [ $row, array_values( array_diff( $rights, $removed ) ) ];
	if ( $row->perm_dbname !== ModuleFactory::DEFAULT_DBNAME ) {
		$refresh[$row->perm_dbname] = true;
	}
}

if ( $apply && $changes ) {
	// Only write the rights column. Abort the entire batch on concurrent changes.
	$db->doAtomicSection( __FILE__, static function () use ( $changes, $db ) {
		foreach ( $changes as [ $row, $remaining ] ) {
			$db->newUpdateQueryBuilder()
				->update( 'mw_permissions' )
				->set( [ 'perm_permissions' => json_encode( $remaining, JSON_THROW_ON_ERROR ) ] )
				->where( [
					'perm_dbname' => $row->perm_dbname,
					'perm_group' => $row->perm_group,
					'perm_permissions' => $row->perm_permissions,
				] )->caller( __FILE__ )->execute();
			if ( $db->affectedRows() !== 1 ) {
				throw new RuntimeException( 'Concurrent permission change. Review and retry.' );
			}
		}
	} );
	foreach ( array_keys( $refresh ) as $wiki ) {
		$stores->newInstance( $wiki )->resetWikiData( isNewChanges: true );
	}
}

ksort( $counts );
echo 'RESULT=' . json_encode( [
	'apply' => $apply, 'groups' => count( $changes ), 'wikis' => count( $refresh ),
	'grants' => array_sum( $counts ), 'rights' => $counts,
], JSON_THROW_ON_ERROR ) . PHP_EOL;
