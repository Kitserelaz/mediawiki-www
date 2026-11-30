<?php
/**
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License along
 * with this program; if not, write to the Free Software Foundation, Inc.,
 * 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA.
 *
 * @file
 */

namespace MediaWiki\Extension\SpeciallyCursed;

use MediaWiki\Parser\Parser;
use MediaWiki\Parser\ParserFactory;
use MediaWiki\Title\TitleParser;

use MediaWiki\SpecialPage\Hook\SpecialPage_initListHook;
use MediaWiki\Extension\Scribunto\Hooks\ScribuntoExternalLibrariesHook;

class Hooks implements SpecialPage_initListHook, ScribuntoExternalLibrariesHook {

	private ParserFactory $parserFactory;
	private TitleParser $titleParser;
	private SpeciallyCursedWikiConfigFactory $wikiConfigFactory;

	private ?Parser $parser = null;

	/**
	 * @param ParserFactory $parserFactory
	 * @param TitleParser $titleParser
	 */
	public function __construct( $parserFactory, $titleParser ) {
		$this->parserFactory = $parserFactory;
		$this->titleParser = $titleParser;
		$this->wikiConfigFactory = new SpeciallyCursedWikiConfigFactory( $titleParser );
	}

	/**
	 * @see https://www.mediawiki.org/wiki/Extension:Scribunto/Hooks/ScribuntoExternalLibraries
	 * @param string $engine
	 * @param array &$externalLibraries
	 * @return bool
	 */
	public function onScribuntoExternalLibraries( $engine, &$externalLibraries ) {
		if ( $engine === 'lua' ) {
			$externalLibraries['mw.ext.SpeciallyCursed'] = SpeciallyCursedLuaLibrary::class;
		}

		return true;
	}

	/**
	 * @see https://www.mediawiki.org/wiki/Manual:Hooks/SpecialPage_initList
	 * @param array &$specialPages
	 * @return bool
	 */
	public function onSpecialPage_initList( &$specialPages ) {
		$this->parser ??= $this->parserFactory->create();

		foreach ( $this->wikiConfigFactory->getFromWiki() as $name => $configItem ) {
			$specialPage = new SpeciallyCursedSpecialPage( $name, $configItem, $this->parser );
			$specialPages[$name] = static function () use ( $specialPage ) {
				return $specialPage;
			};
		}

		return true;
	}

}
