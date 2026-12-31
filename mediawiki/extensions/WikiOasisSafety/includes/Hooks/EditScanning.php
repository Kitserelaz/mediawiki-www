<?php
declare( strict_types=1 );

namespace MediaWiki\Extension\WikiOasisSafety\Hooks;

use MediaWiki\Extension\WikiOasisSafety\Scanning\Metrics;
use MediaWiki\Extension\WikiOasisSafety\Scanning\ScanJob;
use MediaWiki\Extension\WikiOasisSafety\Scanning\Scanner;
use MediaWiki\MediaWikiServices;
use MediaWiki\Storage\Hook\PageSaveCompleteHook;

class EditScanning implements PageSaveCompleteHook {

	/** @inheritDoc */
	public function onPageSaveComplete( $wikiPage, $user, $summary, $flags, $revisionRecord, $editResult ) {
		if ( $editResult->isNullEdit() ) {
			return;
		}

		$scanner = new Scanner();

		if (
			!$scanner->isEnabled()
			|| !$scanner->covers( $wikiPage->getNamespace() )
			|| $scanner->isExempt( $user )
		) {
			return;
		}

		MediaWikiServices::getInstance()->getJobQueueGroup()->lazyPush(
			ScanJob::newSpec( $revisionRecord->getId(), Scanner::MODE_EDIT )
		);

		Metrics::queued( Scanner::MODE_EDIT, 1 );
	}
}
