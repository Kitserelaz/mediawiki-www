<?php

namespace MediaWiki\Extension\SpeciallyCursed\Tests;

use ReflectionClass;

use MediaWiki\Api\ApiMain;
use MediaWiki\Context\RequestContext;
use MediaWiki\Json\FormatJson;
use MediaWiki\Title\Title;
use MediaWiki\Request\FauxRequest;
use MediaWiki\SpecialPage\SpecialPageFactory;

/**
 * @group Database
 * @group Standalone
 * @covers MediaWiki\Extension\SpeciallyCursed\SpeciallyCursedLuaLibrary
 * @todo Test the rest of request.get*
 */
class SpeciallyCursedLuaLibraryTest extends \SpecialPageTestBase {

	private \MediaWiki\Extension\SpeciallyCursed\SpeciallyCursedSpecialPage $specialPage;

	public function addDBData() {
		$config = [
			'EscapeHTML' => [
				'module' => 'SpeciallyCursed/EscapeHTML',
			],
			'Subpage' => [
				'module' => 'SpeciallyCursed/Subpage',
			],
			'DumpSpeciallyCursed' => [
				'module' => 'SpeciallyCursed/DumpSpeciallyCursed',
			],
			'GetText' => [
				'module' => 'SpeciallyCursed/GetText',
			],
			'OutputRedirect' => [
				'module' => 'SpeciallyCursed/OutputRedirect',
			],
		];
		$serialisedConfig = FormatJson::encode( $config );
		$this->insertPage( 'MediaWiki:Speciallycursed-config.json', $serialisedConfig );

		// FIXME: KILLME: Terrible hack to get the config system message "working"
		$fmcProperty = new ReflectionClass( \MediaWiki\Extension\SpeciallyCursed\SpeciallyCursedWikiConfigFactory::class )
			->getProperty( 'forceMessageConfig' );
		$fmcProperty->setAccessible( true );
		$fmcProperty->setValue( null, $serialisedConfig );

		// Add the special pages to the language special page aliases cache to prevent
		// the tests from failing due to the warning.
		$this->addToSpecialPageAliases( array_keys( $config ) );

		foreach ( $config as $specialPage => $configItem ) {
			$path = __DIR__ . '/SpeciallyCursedLuaLibraryTestLua/' . $specialPage . '.lua';
			$text = file_get_contents( $path );
			$this->insertPage( Title::makeTitle( NS_MODULE, $configItem['module'] ), $text );
		}
	}

	private function addToSpecialPageAliases( array $pages ) {
		$services = $this->getServiceContainer();
		$language = $services->getContentLanguage();

		foreach ( $pages as $page ) {
			$language->mExtendedSpecialPageAliases[ strtolower( $page ) ] = [ $page ];
		}

		// Purge the alias and special page list caches so that our changes take effect
		$aliasesProperty = new ReflectionClass( SpecialPageFactory::class )
			->getProperty( 'aliases' );
		$aliasesProperty->setAccessible( true );
		$aliasesProperty->setValue( $services->getSpecialPageFactory(), null );

		$listProperty = new ReflectionClass( SpecialPageFactory::class )
			->getProperty( 'list' );
		$listProperty->setAccessible( true );
		$listProperty->setValue( $services->getSpecialPageFactory(), null );
	}

	/**
	 * @return \MediaWiki\Special\SpecialPage
	 */
	protected function newSpecialPage() {
		return $this->specialPage;
	}

	/**
	 * Our wrapper for \SpecialPageTestBase::executeSpecialPage() that takes
	 * care of setting global state for us.
	 *
	 * @param string $specialPage
	 * @param ?string $subpage
	 * @param array $data The GET query parameters
	 * @param ?Title A custom title to set for the current request
	 * @return array [ string, \MediaWiki\Request\WebResponse ]
	 */
	private function simpleExecuteSpecialPage( string $specialPage, ?string $subpage, array $data, ?Title $title = null ): array {
		$specialPage = $this->getServiceContainer()->getSpecialPageFactory()->getPage( $specialPage );
		$this->specialPage = $specialPage;

		$request = new FauxRequest( $data );
		RequestContext::getMain()->setTitle( $title ?? $specialPage->getPageTitle( $subpage ) );

		return $this->executeSpecialPage( $subpage, $request );
	}

	/**
	 * Data provider to test retrieving the subpage
	 *
	 * @return array
	 */
	public static function provideSubpage(): array {
		return [
			[ null, 'nil' ],
			[ '', '""' ],
			[ 'https://ooo.eeeee.ooo/', '"https://ooo.eeeee.ooo/"' ],
		];
	}

	/**
	 * Test retrieving the subpage
	 *
	 * @dataProvider provideSubpage
	 * @param string $arg
	 * @param string $expected
	 */
	public function testSubpage( $arg, $expected ) {
		$output = $this->simpleExecuteSpecialPage( 'Subpage', $arg, [] )[0];
		$this->assertSame( $expected, $output );
	}

	/**
	 * Data provider to test the existence (or lack thereof) of mw.ext.SpeciallyCursed's children
	 *
	 * @return array
	 */
	public static function provideLuaChildren(): array {
		// $arg is a Title, and $expected is the output.
		// The output is isOurSpecialPage and the types of .request and .output
		return [
			[
				Title::makeTitle( NS_SPECIAL, 'DumpSpeciallyCursed' ),
				'true table table',
			],
			[
				Title::makeTitle( NS_SPECIAL, 'ExpandTemplates' ),
				'false nil nil',
			],
			[
				Title::makeTitle( NS_TEMPLATE, 'DumpSpeciallyCursed' ),
				'false nil nil',
			],
			[
				Title::makeTitle( NS_MAIN, 'Blahaj_is_love' ),
				'false nil nil',
			],
		];
	}

	/**
	 * Test the existence (or lack thereof) of mw.ext.SpeciallyCursed's children
	 *
	 * @dataProvider provideLuaChildren
	 * @param Title $arg
	 * @param string $expected
	 */
	public function testLuaChildren( $arg, $expected ) {
		$output = $this->simpleExecuteSpecialPage( 'DumpSpeciallyCursed', null, [], $arg )[0];
		$this->assertSame( $expected, $output );
	}

	/**
	 * Data provider to test that the request title is properly determined
	 *
	 * @return array
	 */
	public static function provideLuaChildrenThroughAPI(): array {
		return [
			[
				[
					'action' => 'scribunto-console',
					'title' => 'Special:DumpSpeciallyCursed',
					'question' => '=require("Module:SpeciallyCursed/DumpSpeciallyCursed").main()',
					'token' => '+\\',
				],
				static function ( $response ) {
					return $response['return'];
				},
				'false nil nil',
			],
			[
				[
					'action' => 'parse',
					'title' => 'Special:DumpSpeciallyCursed',
					'text' => '{{#invoke: SpeciallyCursed/DumpSpeciallyCursed | main}}',
					'prop' => 'text',
					'wrapoutputclass' => '',
					'disablelimitreport' => 1,
					'contentmodel' => 'wikitext',
				],
				static function ( $response ) {
					return $response['parse']['text'];
				},
				"<p>false nil nil\n</p>",
			],
			[
				[
					'action' => 'expandtemplates',
					'title' => 'Special:DumpSpeciallyCursed',
					'text' => '{{#invoke: SpeciallyCursed/DumpSpeciallyCursed | main}}',
					'prop' => 'wikitext',
				],
				static function ( $response ) {
					return $response['expandtemplates']['wikitext'];
				},
				'false nil nil',
			],
		];
	}

	/**
	 * Test that the request title is properly determined
	 *
	 * @dataProvider provideLuaChildrenThroughAPI
	 * @param array $data
	 * @param callable $outputCallback
	 * @param array $expected
	 */
	public function testLuaChildrenThroughAPI( $data, $outputCallback, $expected ) {
		$request = new FauxRequest( $data, true );
		$api = new APIMain( $request );
		$api->execute();

		$output = call_user_func_array( $outputCallback, [ $api->getResult()->getResultData() ] );
		$this->assertSame( $expected, $output );
	}

	/**
	 * Data provider to test mw.ext.SpeciallyCursed.escapeHtml()
	 *
	 * @return array
	 */
	public static function provideEscapeHtml(): array {
		$args = [
			'<script>alert("I\'m gay & trans!")</script>',
			'hehe me too',
		];
		return array_map( static function ( $arg ) {
			// Manually escaping here instead of using htmlspecialchars() because we
			// encode the single quote differently (and I don't wanna match them).
			$expected = strtr( $arg, [
				'<' => '&lt;',
				'>' => '&gt;',
				'&' => '&amp;',
				'"' => '&quot;',
				"'" => '&#x27;',
			] );
			return [ $arg, $expected ];
		}, $args );
	}

	/**
	 * Test mw.ext.SpeciallyCursed.escapeHtml()
	 *
	 * @dataProvider provideEscapeHtml
	 * @param string $arg
	 * @param string $expected
	 */
	public function testEscapeHtml( $arg, $expected ) {
		$output = $this->simpleExecuteSpecialPage( 'EscapeHTML', null, [ 'input' => $arg ] )[0];
		$this->assertSame( $expected, $output );
	}

	/**
	 * Data provider to test mw.ext.SpeciallyCursed.request.getText()
	 *
	 * @return array
	 */
	public static function provideGetText(): array {
		return [
			[ 'noDefault', [], '' ],
			[ 'noDefault', [ 'test' => 'meow' ], 'meow' ],
			[ 'noDefault', [ 'test' => '' ], '' ],
			[ 'defaultToDef', [], 'def' ],
			[ 'defaultToDef', [ 'test' => 'meow' ], 'meow' ],
			[ 'defaultToDef', [ 'test' => '' ], '' ],
		];
	}

	/**
	 * Test mw.ext.SpeciallyCursed.request.getText()
	 *
	 * @dataProvider provideGetText
	 * @param string $functionToCall
	 * @param array $queryParameters
	 * @param string $expected
	 */
	public function testGetText( $functionToCall, $queryParameters, $expected ) {
		$output = $this->simpleExecuteSpecialPage( 'GetText', $functionToCall, $queryParameters )[0];
		$this->assertSame( $expected, $output );
	}

	/**
	 * Data provider to test mw.ext.SpeciallyCursed.output.redirect()
	 *
	 * @return array
	 */
	public static function provideRedirect(): array {
		// MediaWiki only sets the response code for redirects if it's 301 or 303.
		// As for 302, PHP automatically sets it if there's a Location header.
		// Since it's PHP setting it, MediaWiki sees a null for its response code. Ugh.
		return [
			[ null, null, 'https://http.cat' ],
			[ 301, 301, 'https://blahajislife.test' ],
			[ 302, null, 'https://example.com' ],
			[ 303, 303, 'https://example.org' ],
		];
	}

	/**
	 * Test mw.ext.SpeciallyCursed.output.redirect()
	 *
	 * @dataProvider provideRedirect
	 * @param ?int $statusCode
	 * @param ?int $expectedStatusCode
	 * @param string $url
	 */
	public function testRedirect( $statusCode, $expectedStatusCode, $url ) {
		$subpage = $statusCode !== null ? (string)$statusCode : null;
		$response = $this->simpleExecuteSpecialPage( 'OutputRedirect', $subpage, [ 'url' => $url ] )[1];

		$this->assertSame( $expectedStatusCode, $response->getStatusCode() );
		$this->assertSame( $url, $response->getHeader( 'Location' ) );
	}

}
