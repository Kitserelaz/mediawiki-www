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

use MediaWiki\Title\TitleValue;

class SpeciallyCursedWikiConfigItem {

	/**
	 * The name of the special page.
	 */
	public string $name;

	/**
	 * The TitleValue of the Lua module that implements this special page.
	 * The namespace must be NS_MODULE.
	 */
	public TitleValue $moduleTitleValue;

	/**
	 * The group where the special page resides in.
	 * @see https://www.mediawiki.org/wiki/Special:MyLanguage/Manual:Special_pages#Changing_the_groups_on_Special:Specialpages
	 */
	public string $group;

	/**
	 * An array whose keys are languages and whose values are an array of strings.
	 *
	 * Example: [ 'en' => [ 'TheTruth', 'The Truth' ] ]
	 */
	public array $aliases;

	public function __construct( string $name, TitleValue $moduleTitleValue, string $group = "other", array $aliases = [] ) {
		$this->name = $name;
		$this->moduleTitleValue = $moduleTitleValue;
		$this->group = $group;
		$this->aliases = $aliases;
	}

}
