<?php

namespace MediaWiki\Extension\SpeciallyCursed\Tests;

use ReflectionClass;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleValue;

use MediaWiki\Extension\SpeciallyCursed\Hooks;
use MediaWiki\Extension\SpeciallyCursed\SpeciallyCursedWikiConfigItem;
use MediaWiki\Extension\SpeciallyCursed\SpeciallyCursedWikiConfigFactory;

// No Scribunto in unit tests
if ( !defined( 'NS_MODULE' ) ) {
	define( 'NS_MODULE', 828 );
}

/**
 * @coversDefaultClass MediaWiki\Extension\SpeciallyCursed\Hooks
 */
class HooksTest extends \MediaWikiUnitTestCase {

	protected function getHooks(): Hooks {
		$parserFactoryMock = $this->getMockBuilder( \ParserFactory::class )
			->disableOriginalConstructor()
			->getMock();

		$titleParserMock = $this->getMockBuilder( \MediaWiki\Title\TitleParser::class )
			->disableOriginalConstructor()
			->getMock();

		$hooks = new Hooks( $parserFactoryMock, $titleParserMock );

		$wikiConfig = [
			'sharkfriend' => new SpeciallyCursedWikiConfigItem(
				'sharkfriend',
				new TitleValue( NS_MODULE, 'SpeciallyCursed/SharkFriend' ),
				'other',
				[
					'en' => [ 'SharkFriend', 'Shark_Friend' ],
					'ja' => [ 'サメの友' ],
				],
			),
			'thetruth' => new SpeciallyCursedWikiConfigItem(
				'thetruth',
				new TitleValue( NS_MODULE, 'SpeciallyCursed/TheTruth' ),
				'other',
				[
					'en' => [ 'thetruth' ],
				],
			),
		];
		$wikiConfigFactoryMock = $this->getMockBuilder( SpeciallyCursedWikiConfigFactory::class )
			->disableOriginalConstructor()
			->getMock();
		$wikiConfigFactoryMock->method( 'getFromWiki' )
			->willReturn( $wikiConfig );

		$reflection = new ReflectionClass( Hooks::class );
		$wikiConfigFactoryProperty = $reflection->getProperty( 'wikiConfigFactory' );
		$wikiConfigFactoryProperty->setAccessible( true );
		$wikiConfigFactoryProperty->setValue( $hooks, $wikiConfigFactoryMock );

		return $hooks;
	}

	/**
	 * Ensures that the special page hook is actually given the custom special pages.
	 *
	 * @covers ::onSpecialPage_initList
	 */
	public function testOnSpecialPage_initList() {
		$hooks = $this->getHooks();

		$specialPages = [];
		$this->assertTrue( $hooks->onSpecialPage_initList( $specialPages ) );
		$this->assertSame( array_keys( $specialPages ), [ 'sharkfriend', 'thetruth' ] );
	}

}
