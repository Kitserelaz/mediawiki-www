<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Hooks\Handlers;

use MediaWiki\Installer\Hook\LoadExtensionSchemaUpdatesHook;
use Miraheze\RequestImport\Maintenance\MigrateEchoTypes;
use Miraheze\RequestImport\Maintenance\MigrateLogParams;
use Miraheze\RequestImport\Maintenance\MigrateLogTypes;
use Miraheze\RequestImport\Request\RequestManager;

class Installer implements LoadExtensionSchemaUpdatesHook {

	/** @inheritDoc */
	public function onLoadExtensionSchemaUpdates( $updater ) {
		$dbType = $updater->getDB()->getType();
		$dir = __DIR__ . '/../../../sql';

		$updater->addExtensionUpdateOnVirtualDomain( [
			RequestManager::VIRTUAL_DOMAIN,
			'addTable',
			'import_requests',
			"$dir/$dbType/tables-generated.sql",
			true,
		] );

		// Early farm installations have a nine-column queue and no handler table.
		// Run on the shared queue only. Fresh installs already have both changes.
		if ( $dbType === 'mysql' ) {
			$updater->addExtensionUpdateOnVirtualDomain( [
				RequestManager::VIRTUAL_DOMAIN,
				'addField',
				'import_requests',
				'request_stage',
				"$dir/mysql/patches/patch-import_requests-legacy-queue.sql",
				true,
			] );
			$updater->addExtensionUpdateOnVirtualDomain( [
				RequestManager::VIRTUAL_DOMAIN,
				'addTable',
				'import_request_handlers',
				"$dir/mysql/patches/patch-import_request_handlers.sql",
				true,
			] );
		}

		$updater->addExtensionUpdateOnVirtualDomain( [
			RequestManager::VIRTUAL_DOMAIN,
			'addField',
			'import_requests',
			'request_history',
			"$dir/$dbType/patches/patch-import_requests-add-request_history.sql",
			true,
		] );

		$updater->addPostDatabaseUpdateMaintenance( MigrateLogParams::class );
		$updater->addPostDatabaseUpdateMaintenance( MigrateLogTypes::class );
		$updater->addPostDatabaseUpdateMaintenance( MigrateEchoTypes::class );
	}
}
