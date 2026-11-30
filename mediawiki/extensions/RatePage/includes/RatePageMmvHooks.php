<?php

use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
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
		$manifestPath = ExtensionRegistry::getInstance()->getAllThings()['MultimediaViewer']['path'];
		$manifest = json_decode( file_get_contents( $manifestPath ), true, 512, JSON_THROW_ON_ERROR );
		$spec = $manifest['HookHandlers']['main'];
		$spec['class'] = self::class;
		$instance = MediaWikiServices::getInstance()->getObjectFactory()->createObject( $spec );
		return $instance->shouldHandleClicks( $user );
	}
}
