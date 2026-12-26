<?php

namespace MWStake\MediaWiki\Component\CommonUserInterface\Tests\Integration;

use MediaWiki\Language\RawMessage;
use MediaWiki\Message\Message;
use MediaWikiIntegrationTestCase;
use MWStake\MediaWiki\Component\CommonUserInterface\LinkFormatter;
use MWStake\MediaWiki\Component\Utils\MessageHelper;

class LinkFormatterTest extends MediaWikiIntegrationTestCase {

	/**
	 * @param bool|string $externalLinkTarget
	 * @param bool $noFollowLinks
	 * @param array $unformattedLinks
	 * @param array $expectedLinks
	 * @covers \MWStake\MediaWiki\Component\CommonUserInterface\LinkFormatter::formatLinks
	 * @return void
	 * @dataProvider provideFormatLinksData
	 */
	public function testFormatLinks( $externalLinkTarget, $noFollowLinks,
		$unformattedLinks, $expectedLinks ) {
		$linkFormatter = new LinkFormatter( $externalLinkTarget, $noFollowLinks );
		$actualLinks = $linkFormatter->formatLinks( $unformattedLinks );

		$this->assertEquals( $expectedLinks, $actualLinks );
	}

	/**
	 * @return array
	 */
	public function provideFormatLinksData() {
		return [
			'external-link-1' => [
				'_blank',
				true,
				[
					'link-1' => [
						'text' => 'Link 1',
						'class' => 'link-1-class',
						'href' => 'https://test.com/test-me'
					]
				],
				[
					[
						'text' => 'Link 1',
						'class' => 'link-1-class',
						'href' => 'https://test.com/test-me',
						'target' => '_blank',
						'rel' => 'nofollow noreferrer noopener'
					]
				]
			],
			'inernal-link-1' => [
				'_blank',
				true,
				[
					'link-2' => [
						'text' => 'Link 2',
						'href' => '/test-me'
					]
				],
				[
					[
						'text' => 'Link 2',
						'href' => '/test-me',
						'rel' => 'nofollow'
					]
				]
			],
			'internal-link-2' => [
				'_blank',
				true,
				[
					'link-3' => [
						'text' => 'Link 3',
						'href' => '/test-me',
						'class' => [
							0 => 'mw-echo-notifications-badge',
							1 => 'mw-echo-notification-badge-nojs'
						]
					]
				],
				[
					[
						'text' => 'Link 3',
						'href' => '/test-me',
						'class' => 'mw-echo-notifications-badge mw-echo-notification-badge-nojs',
						'rel' => 'nofollow'
					]
				]
			]
		];
	}

	/**
	 * Message objects must be resolved to their plain text, not parsed and
	 * then looked up as message keys
	 *
	 * @param bool $withMessageHelper
	 * @covers \MWStake\MediaWiki\Component\CommonUserInterface\LinkFormatter::formatLinks
	 * @dataProvider provideMessageHelperUsage
	 */
	public function testFormatLinksWithMessageObjects( bool $withMessageHelper ) {
		$this->setUserLang( 'en' );
		$mainPage = Message::newFromKey( 'mainpage' )->text();
		$messageHelper = null;
		if ( $withMessageHelper ) {
			$messageHelper = $this->createMock( MessageHelper::class );
			$messageHelper->method( 'msgExistsQuick' )->willReturnCallback(
				static fn ( string $key ) => $key === 'mainpage'
			);
		}
		$linkFormatter = new LinkFormatter( false, false, $messageHelper );

		$actualLinks = $linkFormatter->formatLinks( [
			'link-1' => [
				'text' => Message::newFromKey( 'mainpage' ),
				'title' => new RawMessage( "''Raw'' title" ),
				'href' => '/link-1'
			],
			'link-2' => [
				'text' => 'mainpage',
				'title' => 'Plain title',
				'href' => '/link-2'
			]
		] );

		$this->assertSame( $mainPage, $actualLinks[0]['text'] );
		$this->assertSame( "''Raw'' title", $actualLinks[0]['title'] );
		$this->assertSame( $mainPage, $actualLinks[1]['text'] );
		$this->assertSame( 'Plain title', $actualLinks[1]['title'] );
	}

	/**
	 * @return array
	 */
	public static function provideMessageHelperUsage() {
		return [
			'without MessageHelper' => [ false ],
			'with MessageHelper' => [ true ]
		];
	}
}
