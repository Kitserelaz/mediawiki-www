<?php

namespace MediaWiki\Skins\UTVector;

use MediaWiki\Skins\UTVector\Services\LanguageService;

/**
 * A service locator for services specific to Vector.
 *
 * @package Vector
 * @internal
 */
final class VectorServices {

	public static function getLanguageService(): LanguageService {
		return new LanguageService();
	}
}
