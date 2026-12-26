<?php

namespace Tilesheets\Hooks;

use MediaWiki\Installer\Hook\LoadExtensionSchemaUpdatesHook;

/**
 * Handler for the "LoadExtensionSchemaUpdates" hook. 
 * 
 * This cannot use dependency injection as this hook is used in a context where the global service locator is not yet initialized.
 * 
 * @author elifoster
 */
class LoadExtensionSchemaUpdatesHookHandler implements LoadExtensionSchemaUpdatesHook {
	/**
	 * Setups and Modifies Database Information
	 *
	 * @access	public
	 * @param	DatabaseUpdater $updater
	 * @return	boolean	true
	 */
	public function onLoadExtensionSchemaUpdates($updater) {
		foreach ( [ 'items', 'images', 'languages', 'tilelinks' ] as $suffix ) {
			$table = 'ext_tilesheet_' . $suffix;
			$updater->addExtensionTable( $table, dirname( __DIR__ ) . "/install/sql/$table.sql" );
		}
		return true;
	}
}
