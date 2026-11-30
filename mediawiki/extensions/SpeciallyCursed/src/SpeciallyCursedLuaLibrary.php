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

use MediaWiki\Linker\LinkTarget;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Scribunto\Engines\LuaCommon\LibraryBase;

class SpeciallyCursedLuaLibrary extends LibraryBase {

	private string $name = "mw.ext.SpeciallyCursed";

	private static function phpToLuaTable( array $arr ): array {
		array_unshift( $arr, null );
		unset( $arr[0] );
		return $arr;
	}

	/**
	 * @param RequestContext $context
	 */
	private function getFunctions( $context ): array {
		$functions = [];

		$request = $context->getRequest();
		$functions['request.getArray'] = function ( $name = null, $default = null ) use ( $request ) {
			$this->checkType( "{$this->name}.request.getArray", 1, $name, 'string' );
			$this->checkTypeOptional( "{$this->name}.request.getArray", 2, $default, 'table', null );

			return [ static::phpToLuaTable( $request->getArray( $name, $default ) ) ];
		};
		$functions['request.getTable'] = function ( $name = null, $default = null ) use ( $request ) {
			$this->checkType( "{$this->name}.request.getTable", 1, $name, 'string' );
			$this->checkTypeOptional( "{$this->name}.request.getTable", 2, $default, 'table', null );

			return [ static::phpToLuaTable( $request->getArray( $name, $default ) ) ];
		};
		$functions['request.getBool'] = function ( $name = null, $default = false ) use ( $request ) {
			$this->checkType( "{$this->name}.request.getBool", 1, $name, 'string' );
			$this->checkType( "{$this->name}.request.getBool", 2, $default, 'boolean' );

			return [ $request->getBool( $name, $default ) ];
		};
		$functions['request.getCheck'] = function ( $name = null ) use ( $request ) {
			$this->checkType( "{$this->name}.request.getCheck", 1, $name, 'string' );

			return [ $request->getCheck( $name ) ];
		};
		$functions['request.getFuzzyBool'] = function ( $name = null, $default = false ) use ( $request ) {
			$this->checkType( "{$this->name}.request.getFuzzyBool", 1, $name, 'string' );
			$this->checkType( "{$this->name}.request.getFuzzyBool", 2, $default, 'boolean' );

			return [ $request->getFuzzyBool( $name, $default ) ];
		};
		$functions['request.getInt'] = function ( $name = null, $default = 0 ) use ( $request ) {
			$this->checkType( "{$this->name}.request.getInt", 1, $name, 'string' );
			$this->checkType( "{$this->name}.request.getInt", 2, $default, 'number' );

			return [ $request->getInt( $name, $default ) ];
		};
		$functions['request.getIntArray'] = function ( $name = null, $default = null ) use ( $request ) {
			$this->checkType( "{$this->name}.request.getIntArray", 1, $name, 'string' );
			$this->checkTypeOptional( "{$this->name}.request.getIntArray", 2, $default, 'table', null );

			return [ static::phpToLuaTable( $request->getIntArray( $name, $default ) ) ];
		};
		$functions['request.getIntTable'] = function ( $name = null, $default = null ) use ( $request ) {
			$this->checkType( "{$this->name}.request.getIntTable", 1, $name, 'string' );
			$this->checkTypeOptional( "{$this->name}.request.getIntTable", 2, $default, 'table', null );

			return [ static::phpToLuaTable( $request->getIntArray( $name, $default ) ) ];
		};
		$functions['request.getIntOrNull'] = function ( $name = null ) use ( $request ) {
			$this->checkType( "{$this->name}.request.getIntOrNull", 1, $name, 'string' );

			return [ $request->getIntOrNull( $name ) ];
		};
		$functions['request.getIntOrNil'] = function ( $name = null ) use ( $request ) {
			$this->checkType( "{$this->name}.request.getIntOrNil", 1, $name, 'string' );

			return [ $request->getIntOrNull( $name ) ];
		};
		$functions['request.getText'] = function ( $name = null, $default = '' ) use ( $request ) {
			$this->checkType( "{$this->name}.request.getText", 1, $name, 'string' );
			$this->checkType( "{$this->name}.request.getText", 2, $default, 'string' );

			return [ $request->getText( $name, $default ) ];
		};

		$output = $context->getOutput();
		$functions['output.redirect'] = function ( $url = null, $responseCode = 302 ) use ( $output ) {
			$this->checkType( "{$this->name}.output.redirect", 1, $url, 'string' );
			if ( is_int( $responseCode ) ) {
				$responseCode = (string)$responseCode;
			}
			$this->checkType( "{$this->name}.output.redirect", 2, $responseCode, 'string' );

			$output->redirect( $url, $responseCode );
		};

		return $functions;
	}

	/**
	 * @return array
	 */
	public function register() {
		$functions = [];
		$arguments = [];

		// Get the most authoritative source on what our current request is
		// (Just in case it's mocked by the Scribunto console or Special:ExpandTemplates)
		$title = RequestContext::getMain()->getTitle();
		$specialPage = null;

		// $title was null when I was running Scribunto tests. Probably shouldn't happen,
		// but we should cover our asses anyways.
		if ( $title && $title->getNamespace() === NS_SPECIAL ) {
			$specialPage = \MediaWiki\MediaWikiServices::getInstance()->getSpecialPageFactory()->getPage( $title->getText() );
		}

		// Check if we're on our special page, and if our parsers are the same juust in case
		$isOurSpecialPage = $specialPage && $specialPage instanceof SpeciallyCursedSpecialPage && $specialPage->parser === $this->getParser();

		$arguments['isOurSpecialPage'] = $isOurSpecialPage;
		if ( $isOurSpecialPage ) {
			$functions = $this->getFunctions( $specialPage->getContext() );
		}

		return $this->getEngine()->registerInterface( __DIR__ . '/mw.ext.SpeciallyCursed.lua', $functions, $arguments );
	}

}
