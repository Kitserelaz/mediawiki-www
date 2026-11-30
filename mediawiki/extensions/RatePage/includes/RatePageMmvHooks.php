<?php

use MediaWiki\MediaWikiServices;
use MediaWiki\User\User;

/**
 * Enables access to MMV's internal functionality.
 * Class RatePage\MultimediaViewer\RatePageMmvHooks
 *
 * No namespace because it apparently breaks the autoloader (???).
 */
class RatePageMmvHooks extends \MediaWiki\Extension\MultimediaViewer\Hooks {
	/**
	 * Returns whether MMV should be enabled for this user.
	 *
	 * @param User $user
	 *
	 * @return bool
	 */
	public static function isMmvEnabled( User $user ) : bool {
		$services = MediaWikiServices::getInstance();
		$instance = new self(
			$services->getMainConfig(),
			$services->getSpecialPageFactory(),
			$services->getUserOptionsLookup(),
			$services->getPageProps(),
			$services->hasService( 'MobileFrontend.Context' )
				? $services->getService( 'MobileFrontend.Context' )
				: null
		);
		return $instance->shouldHandleClicks( $user );
	}
}
