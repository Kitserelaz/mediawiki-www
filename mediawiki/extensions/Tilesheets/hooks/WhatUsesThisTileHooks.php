<?php

use MediaWiki\Deferred\Hook\LinksUpdateCompleteHook;
use MediaWiki\Hook\PageMoveCompleteHook;
use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\Page\Hook\PageDeleteCompleteHook;
use MediaWiki\Page\ProperPageIdentity;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\RevisionRecord;
use Wikimedia\Rdbms\ILoadBalancer;

/** Keep WhatUsesThisTile in sync with the page's parsed content. */
class WhatUsesThisTileHooks implements PageDeleteCompleteHook, PageMoveCompleteHook, LinksUpdateCompleteHook {
	public function __construct( private ILoadBalancer $dbLoadBalancer ) {
	}

	public function onPageDeleteComplete(
		ProperPageIdentity $page, Authority $deleter, string $reason, int $pageID,
		RevisionRecord $deletedRev, ManualLogEntry $logEntry, int $archivedRevisionCount
	) {
		$this->clearTileLinksForPage( $pageID );
	}

	public function onPageMoveComplete( $old, $new, $userIdentity, $pageID, $redirID, $reason, $revision ) {
		if ( $old->getNamespace() !== $new->getNamespace() ) {
			$this->dbLoadBalancer->getConnection( DB_PRIMARY )->newUpdateQueryBuilder()
				->update( 'ext_tilesheet_tilelinks' )
				->set( [ 'tl_from_namespace' => $new->getNamespace() ] )
				->where( [ 'tl_from' => $pageID ] )
				->caller( __METHOD__ )
				->execute();
		}
	}

	/** Also runs when rebuilding links after an import or undelete. */
	public function onLinksUpdateComplete( $linksUpdate, $ticket ) {
		$pageID = $linksUpdate->getPageId();
		$namespace = $linksUpdate->getTitle()->getNamespace();
		$tiles = $linksUpdate->getParserOutput()->getExtensionData( Tilesheets::TILE_LINKS ) ?? [];
		$this->clearTileLinksForPage( $pageID );
		if ( !$tiles ) {
			return;
		}

		$insert = $this->dbLoadBalancer->getConnection( DB_PRIMARY )->newInsertQueryBuilder()
			->insertInto( 'ext_tilesheet_tilelinks' )
			->caller( __METHOD__ );
		foreach ( $tiles as $tileID => $_ ) {
			$insert->row( [
				'tl_from' => $pageID,
				'tl_from_namespace' => $namespace,
				'tl_to' => $tileID,
			] );
		}
		$insert->execute();
	}

	private function clearTileLinksForPage( int $pageID ): void {
		$this->dbLoadBalancer->getConnection( DB_PRIMARY )->newDeleteQueryBuilder()
			->deleteFrom( 'ext_tilesheet_tilelinks' )
			->where( [ 'tl_from' => $pageID ] )
			->caller( __METHOD__ )
			->execute();
	}
}
