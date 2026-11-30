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

use MediaWiki\Json\FormatJson;
use MediaWiki\Title\TitleValue;
use MediaWiki\Title\TitleParser;

class SpeciallyCursedWikiConfigFactory {

	// FIXME: KILLME: This is an UGLY hack to get integration tests working. Please
	// remove this once a masochist manages to find an elegant way to fix it.
	private static ?string $forceMessageConfig = null;

	private TitleParser $titleParser;

	const CONFIG_MESSAGE_KEY = 'speciallycursed-config.json';

	public function __construct( TitleParser $titleParser ) {
		$this->titleParser = $titleParser;
	}

	/**
	 * Parse the config for all SpeciallyCursed special pages from an array.
	 *
	 * @param array $raw
	 * @return SpeciallyCursedWikiConfigItem[] The parsed config. Its keys
	 * are the lowercase, canonical special page names.
	 */
	private function getFromArray( $raw ) {
		$result = [];

		foreach ( $raw as $specialPage => $values ) {
			if ( !is_string( $specialPage ) || !is_array( $values ) ) {
				continue;
			}

			$specialPage = strtr( mb_strtolower( $specialPage ), ' ', '_' );
			$module = is_string( $values['module'] ?? null )
				? $this->titleParser->makeTitleValueSafe( NS_MODULE, $values['module'] )
				: null;
			if ( $module === null || $this->titleParser->makeTitleValueSafe( NS_SPECIAL, $specialPage ) === null ) {
				continue;
			}

			$configItem = new SpeciallyCursedWikiConfigItem( $specialPage, $module );

			if ( is_string( $values['group'] ?? null ) ) {
				$configItem->group = $values['group'];
			}

			if ( is_array( $values['aliases'] ?? null ) ) {
				foreach ( $values['aliases'] as $lang => $aliases ) {
					if ( !is_string( $lang ) || !is_array( $aliases ) ) {
						continue;
					}

					// Convert spaces to underscores because LocalisationCache does that internally
					$aliasesAsStrings = array_map( static function ( $alias ) {
						return strtr( (string)$alias, ' ', '_' );
					}, $aliases );
					$configItem->aliases[$lang] = $aliasesAsStrings;
				}
			}

			// Ensure there is one English entry. Rationale:
			// "Also note, the first element of $specialPageAliases['en']['MyExtension']
			// must be the same as the key ('MyExtension')! Otherwise Special:Specialpages
			// will not list the page."
			// - https://www.mediawiki.org/wiki/Manual:Special_page#The_aliases_file
			if ( empty( $configItem->aliases['en'] ?? null ) ) {
				$configItem->aliases['en'] = [ $specialPage ];
			}

			$result[$specialPage] = $configItem;
		}

		return $result;
	}

	/**
	 * Parse the config for all SpeciallyCursed special pages from the system message
	 * "speciallycursed-config.json"
	 *
	 * @return array The parsed config. Its keys are the lowercase, canonical
	 * special page names, and its values are SpeciallyCursedWikiConfigItem.
	 */
	public function getFromWiki(): array {
		// TODO: Should wfMessage() be dependency injected?
		$text = static::$forceMessageConfig ?? wfMessage( self::CONFIG_MESSAGE_KEY )->inContentLanguage()->plain();
		$status = FormatJson::parse( $text, FormatJson::FORCE_ASSOC );

		if ( !$status->isGood() ) {
			return [];
		}

		$raw = $status->getValue();
		if ( !is_array( $raw ) ) {
			return [];
		}

		return $this->getFromArray( $raw );
	}

}
