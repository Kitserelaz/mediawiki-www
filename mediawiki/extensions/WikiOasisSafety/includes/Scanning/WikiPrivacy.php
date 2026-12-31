<?php
declare( strict_types=1 );

namespace MediaWiki\Extension\WikiOasisSafety\Scanning;

use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\WikiMap\WikiMap;
use Throwable;

final class WikiPrivacy {

	public static function isPrivate(): bool {
		if ( isset( $GLOBALS['cwPrivate'] ) ) {
			return (bool)$GLOBALS['cwPrivate'];
		}

		if ( !ExtensionRegistry::getInstance()->isLoaded( 'CreateWiki' ) ) {
			return false;
		}

		try {
			$services = MediaWikiServices::getInstance();

			return $services->getService( 'RemoteWikiFactory' )
				->newInstance( WikiMap::getCurrentWikiId() )
				->isPrivate();
		} catch ( Throwable ) {
			return true;
		}
	}
}
