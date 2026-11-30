<?php

namespace MediaWiki\Extension\SpeciallyCursed\Tests;

use MediaWiki\Title\TitleValue;

use MediaWiki\Extension\SpeciallyCursed\SpeciallyCursedWikiConfigItem;
use MediaWiki\Extension\SpeciallyCursed\SpeciallyCursedWikiConfigFactory;

/**
 * @coversDefaultClass MediaWiki\Extension\SpeciallyCursed\SpeciallyCursedWikiConfigFactory
 */
class SpeciallyCursedWikiConfigFactoryTest extends \MediaWikiIntegrationTestCase {

	/**
	 * Data provider to test SpeciallyCursedWikiConfigFactory::getFromArray()
	 *
	 * @return array
	 */
	public static function provideGetFromArray(): array {
		$args = [];
		$expecteds = [];

		// Happy path: totally normal registration
		$args[] = [
			'SharkFriend' => [
				'module' => 'SpeciallyCursed/SharkFriend',
				'group' => 'maintenance',
				'aliases' => [
					'en' => [ 'SharkFriend', 'Shark Friend' ],
					'ja' => [ 'サメの友' ],
				],
			],
			'TheTruth' => [
				'module' => 'SpeciallyCursed/TheTruth',
			],
		];
		$expecteds[] = [
			'sharkfriend' => new SpeciallyCursedWikiConfigItem(
				'sharkfriend',
				new TitleValue( NS_MODULE, 'SpeciallyCursed/SharkFriend' ),
				'maintenance',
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

		// Sad path: array instead of object
		$args[] = [
			[ 'module' => 'SpeciallyCursed/0' ],
		];
		$expecteds[] = [];

		// Sad path: no module
		$args[] = [
			'QuickModsAreAsleep' => [
				'group' => 'redirects',
				'aliases' => [
					'en' => [ 'QuickModsAreAsleep', 'Quick Mods Are Asleep' ],
				],
			],
		];
		$expecteds[] = [];

		// Sad path: invalid special page name
		$args[] = [
			'i luv u <3' => [
				'module' => 'sweetheart',
			],
		];
		$expecteds[] = [];

		// Sad path: invalid module name
		$args[] = [
			'ILoveYouToo' => [
				'module' => '<3',
			],
		];
		$expecteds[] = [];

		// Spaces -> Underscores and auto-lowercasing
		$args[] = [
			'Sleep Central' => [
				'module' => 'SpeciallyCursed/Sleep Central',
				'aliases' => [
					'en' => [ 'Sleep Central', 'Sleep Center', 'Sleep Centre' ],
				],
			],
		];
		$expecteds[] = [
			'sleep_central' => new SpeciallyCursedWikiConfigItem(
				'sleep_central',
				new TitleValue( NS_MODULE, 'SpeciallyCursed/Sleep_Central' ),
				'other',
				[
					'en' => [ 'Sleep_Central', 'Sleep_Center', 'Sleep_Centre' ],
				],
			),
		];

		// Non-string aliases to strings
		$args[] = [
			'Integer' => [
				'module' => 'SpeciallyCursed/Integer',
				'aliases' => [
					'en' => [ 'Integer', 42 ],
				],
			],
			'Boolean' => [
				'module' => 'SpeciallyCursed/Boolean',
				'aliases' => [
					'en' => [ 'Boolean', true ],
				],
			],
		];
		$expecteds[] = [
			'integer' => new SpeciallyCursedWikiConfigItem(
				'integer',
				new TitleValue( NS_MODULE, 'SpeciallyCursed/Integer' ),
				'other',
				[
					'en' => [ 'Integer', '42' ],
				],
			),
			'boolean' => new SpeciallyCursedWikiConfigItem(
				'boolean',
				new TitleValue( NS_MODULE, 'SpeciallyCursed/Boolean' ),
				'other',
				[
					'en' => [ 'Boolean', '1' ],
				],
			),
		];

		// Same special name when lowercased
		$args[] = [
			'TiredButWired' => [
				'module' => 'A',
			],
			'tIREDbUTwIRED' => [
				'module' => 'B',
			],
		];
		$expecteds[] = [
			'tiredbutwired' => new SpeciallyCursedWikiConfigItem(
				'tiredbutwired',
				new TitleValue( NS_MODULE, 'B' ),
				'other',
				[
					'en' => [ 'tiredbutwired' ],
				],
			),
		];

		return array_map( static function ( $arg, $expected ) {
			return [ $arg, $expected ];
		}, $args, $expecteds );
	}

	/**
	 * Test SpeciallyCursedWikiConfigFactory::getFromArray()
	 *
	 * @dataProvider provideGetFromArray
	 * @param array $arg
	 * @param array $expected
	 * @covers ::getFromArray
	 */
	public function testGetFromArray( $arg, $expected ) {
		$titleParser = $this->getServiceContainer()->getTitleParser();

		$wikiConfigFactory = new SpeciallyCursedWikiConfigFactory( $titleParser );

		$reflection = new \ReflectionClass( SpeciallyCursedWikiConfigFactory::class );
		$method = $reflection->getMethod( 'getFromArray' );
		$method->setAccessible( true );
		$output = $method->invoke( $wikiConfigFactory, $arg );
		$this->assertEquals( $expected, $output );
	}

}
