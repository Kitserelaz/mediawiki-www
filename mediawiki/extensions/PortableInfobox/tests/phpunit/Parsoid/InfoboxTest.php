<?php

namespace PortableInfobox\Tests\Parsoid;

use MediaWiki\FileRepo\LocalRepo;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use PortableInfobox\Services\PortableInfoboxDataService;
use Wikimedia\FileBackend\FSFileBackend;
use Wikimedia\Parsoid\Parsoid;

/**
 * @group PortableInfobox
 * @group Database
 * @covers \PortableInfobox\Parsoid\InfoboxTag
 * @covers \PortableInfobox\Parsoid\PortableInfoboxDOMProcessor
 * @covers \PortableInfobox\Parsoid\ParsoidMediaWikiParser
 */
class InfoboxTest extends MediaWikiIntegrationTestCase {
	private const INFOBOX = '<infobox type="Character" theme-source="theme" name="hero">'
		. '<title source="name"><default>Unnamed</default></title>'
		. '<group collapse="open"><header>Details</header>'
		. '<data source="score"><label>Score</label></data>'
		. '<data source="speed"><label>Speed</label><format>{{{speed}}} km/h</format></data>'
		. '</group></infobox>';

	private function parse( string $text ): ParserOutput {
		$options = ParserOptions::newFromAnon();
		$options->setUseParsoid();
		return $this->getServiceContainer()->getParsoidParserFactory()->create()->parse(
			$text, Title::newFromText( 'Test infobox' ), $options
		);
	}

	public function testMultipleAndWrappedTransclusions(): void {
		$this->overrideConfigValue( 'PortableInfoboxUseHeadings', true );
		$this->insertPage( 'Template:Hero', self::INFOBOX );
		$this->insertPage( 'Template:Wrapped', '<div>' . self::INFOBOX . '</div>' );
		$output = $this->parse(
			"<div>{{Hero|name=[[Ada]]|theme=blue|score=0|speed=12}}</div>\n"
			. "{{Wrapped|name=Grace|score=5}}\n== Story ==\nText"
		);
		$html = $output->getContentHolderText();
		$this->assertSame( 2, substr_count( $html, '<aside ' ) );
		$this->assertStringContainsString( 'pi-theme-blue', $html );
		$this->assertStringContainsString( 'pi-type-Character', $html );
		$this->assertStringContainsString( '>Ada</a>', $html );
		$this->assertStringContainsString( '>0</div>', $html );
		$this->assertStringContainsString( '>12 km/h</div>', $html );
		$this->assertStringContainsString( '>Grace</div>', $html );
		$this->assertSame( 1, substr_count( $html, '<h2' ) );
		$this->assertStringNotContainsString( '<h3', $html );
		$this->assertStringContainsString( '>Story</h2>', $html );
		$this->assertContains( 'ext.PortableInfobox.scripts', $output->getModules() );
		$this->assertContains( 'ext.PortableInfobox.styles', $output->getModuleStyles() );
		$entries = json_decode(
			$output->getPageProperty( PortableInfoboxDataService::INFOBOXES_PROPERTY_NAME ), true
		);
		$this->assertCount( 2, $entries );
		$this->assertSame( 'Grace', $entries[1]['data'][0]['data']['value'] );
	}

	public function testStandaloneAndInvalidMarkup(): void {
		$html = $this->parse( self::INFOBOX . "\n<infobox><data></infobox>\n" . self::INFOBOX )
			->getContentHolderText();
		$this->assertSame( 2, substr_count( $html, '>Unnamed</div>' ) );
		$this->assertStringContainsString( 'class="error"', $html );
	}

	public function testTwoBoxesInOneTransclusion(): void {
		$this->insertPage( 'Template:Pair',
			'<span>Introduction</span><infobox><title source="first"/></infobox>'
			. '<infobox><title source="second"/></infobox>'
		);
		$html = $this->parse( '{{Pair|first=Left|second=Right}}' )->getContentHolderText();
		$this->assertStringContainsString( '>Left</div>', $html );
		$this->assertStringContainsString( '>Right</div>', $html );
	}

	public function testReferencesInParameters(): void {
		if ( !ExtensionRegistry::getInstance()->isLoaded( 'Cite' ) ) {
			$this->markTestSkipped( 'Cite required' );
		}
		$this->insertPage( 'Template:Hero', self::INFOBOX );
		$html = $this->parse( "{{Hero|score=1<ref>Score source</ref>}}\n<references/>" )->getContentHolderText();
		$this->assertStringContainsString( 'id="cite_ref-1"', $html );
		$this->assertStringContainsString( '>Score source</span>', $html );
		$this->assertStringNotContainsString( 'mw:DOMFragment/sealed/ref', $html );
	}

	private function setupImageTemplate( string ...$names ): void {
		$this->overrideConfigValue( 'LocalFileRepo', [
			'class' => LocalRepo::class,
			'name' => 'local',
			'url' => '/images',
			'backend' => new FSFileBackend( [
				'name' => 'infobox-test',
				'wikiId' => WikiMap::getCurrentWikiId(),
				'basePath' => $this->getNewTempDirectory(),
			] ),
		] );
		$repo = $this->getServiceContainer()->getRepoGroup()->getLocalRepo();
		foreach ( $names as $name ) {
			$this->assertStatusGood( $repo->newFile( $name )->upload(
				MW_INSTALL_PATH . '/tests/phpunit/data/filerepo/wiki.png',
				'Test image', 'Description', 0, false, false, $this->getTestUser()->getUser()
			) );
		}
		$this->insertPage( 'Template:Images', '<infobox><image source="image"/></infobox>' );
	}

	public function testArticleAndInfoboxImagesShareRanking(): void {
		if ( !ExtensionRegistry::getInstance()->isLoaded( 'PageImages' ) ) {
			$this->markTestSkipped( 'PageImages required' );
		}
		$this->overrideConfigValue( 'PageImagesLeadSectionOnly', true );
		$this->setupImageTemplate( 'Article.png', 'Box.png' );
		$article = '[[File:Article.png|135px]]';
		$box = '{{Images|image=Box.png}}';
		$preferred = '[[File:Article.png|135px|class=pageimage]]';

		$output = $this->parse( "$box\n$article" );
		$this->assertSame(
			[ 'Box.png', 'Article.png' ],
			array_column( $output->getExtensionData( 'pageImages' ), 'filename' )
		);
		$this->assertSame( 'Box.png', $output->getPageProperty( 'page_image_free' ) );
		$this->assertSame( 'Article.png', $this->parse( "$article\n$box" )->getPageProperty( 'page_image_free' ) );
		$this->assertSame( 'Article.png', $this->parse( "$box\n$preferred" )->getPageProperty( 'page_image_free' ) );
		$below = "$box\n== Section ==\n$preferred";
		$this->assertSame( 'Box.png', $this->parse( $below )->getPageProperty( 'page_image_free' ) );
		$noEdit = $this->parse( "__NOEDITSECTION__\n$below" );
		$this->assertSame( 'Article.png', $noEdit->getPageProperty( 'page_image_free' ) );
	}

	public function testGalleriesAndLeadImage(): void {
		$this->setupImageTemplate( 'Example.png' );
		$wiki = "{{Images|image=<gallery>\nFile:Example.png|Front\nExample.png|Back\n</gallery>}}";
		$output = $this->parse( "$wiki\n$wiki" );
		$html = $output->getContentHolderText();
		preg_match_all( '/id="(pi-tab-[^"]+)"/', $html, $panels );
		preg_match_all( '/data-pi-tab="([^"]+)"/', $html, $tabs );
		$this->assertCount( 4, array_unique( $panels[1] ) );
		$this->assertSame( $tabs[1], $panels[1] );
		$this->assertStringNotContainsString( 'MW-PAGEIMAGES-CANDIDATE', $html );
		if ( ExtensionRegistry::getInstance()->isLoaded( 'PageImages' ) ) {
			$this->assertSame( 'Example.png', $output->getPageProperty( 'page_image_free' ) );
			$this->overrideConfigValue( 'PageImagesLeadSectionOnly', true );
			$below = $this->parse( "== Content ==\n$wiki" );
			$this->assertNull( $below->getPageProperty( 'page_image_free' ) );
		}
	}

	public function testEditorRoundTrip(): void {
		$this->insertPage( 'Template:Hero', self::INFOBOX );
		$text = "{{Hero|name=Ada|score=1}}\n\nOriginal paragraph.";
		$page = $this->insertPage( 'Round trip', $text );
		$services = $this->getServiceContainer();
		$parsoid = new Parsoid( $services->getParsoidSiteConfig(), $services->getParsoidDataAccess() );
		$options = ParserOptions::newFromAnon();
		$options->setUseParsoid();
		$config = $services->getParsoidPageConfigFactory()->createFromParserOptions( $options, $page['title'] );
		$html = $parsoid->wikitext2html( $config );
		$this->assertStringContainsString( '>Ada</div>', $html );
		$edited = str_replace( 'Original paragraph.', 'Edited paragraph.', $html );
		$this->assertSame( "{{Hero|name=Ada|score=1}}\n\nEdited paragraph.", $parsoid->html2wikitext( $config, $edited ) );
	}
}
