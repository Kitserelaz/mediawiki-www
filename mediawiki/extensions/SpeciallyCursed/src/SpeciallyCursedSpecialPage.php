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
use MediaWiki\Parser\ParserOptions;
use MediaWiki\SpecialPage\SpecialPage;

class SpeciallyCursedSpecialPage extends SpecialPage {

	private string $name;
	private SpeciallyCursedWikiConfigItem $configItem;
	public Parser $parser;

	/**
	 * @param string $name
	 * @param SpeciallyCursedWikiConfigItem $configItem
	 * @param Parser $parser
	 */
	public function __construct( $name, $configItem, $parser ) {
		parent::__construct( $name );
		$this->name = $name;
		$this->configItem = $configItem;
		$this->parser = $parser;
	}

	/**
	 * @return string
	 */
	public function getGroupName() {
		return $this->configItem->group;
	}

	/**
	 * @param string $subpage
	 */
	public function execute( $subpage ) {
		$this->checkPermissions();
		$this->setHeaders();

		if ( $this->configItem->moduleTitleValue->getNamespace() !== NS_MODULE ) {
			throw new \RuntimeException( 'The namespace of the backing Lua module is not NS_MODULE' );
		}

		$output = $this->getOutput();

		$parser = $this->parser;
		$parser->startExternalParse( $this->getPageTitle(), ParserOptions::newFromContext( $output->getContext() ), Parser::OT_HTML );

		$args = [
			1 => $subpage,
		];
		$frame = $parser->getPreprocessor()->newCustomFrame( $args );

		$result = $parser->callParserFunction( $frame, '#invoke', [ $this->configItem->moduleTitleValue->getText(), 'main' ] );
		if ( !$result['found'] ) {
			throw new \RuntimeException( 'Failed to find parser function "#invoke"' );
		}

		$output->addParserOutputMetadata( $parser->getOutput() );
		$output->addHTML( $result['text'] );
	}

}
