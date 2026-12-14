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
use Wikimedia\Parsoid\Core\DOMCompat;
use Wikimedia\Parsoid\Ext\DOMUtils;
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
		$this->overrideConfigValue( 'PortableInfoboxUseHeadings', false );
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
		$this->assertStringContainsString( '>Details</div>', $html );
		$this->assertStringContainsString( '>Score</div>', $html );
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

	public function testInfoboxHeadingsLeaveArticleSectionsAndAnchorsIntact(): void {
		$this->overrideConfigValue( 'PortableInfoboxUseHeadings', true );
		$this->insertPage( 'Template:Hero', self::INFOBOX );
		$box = '{{Hero|name=Story|score=5}}';
		$output = $this->parse( "$box\n$box\n__TOC__\n== Story ==\n=== Score ===\n== Details ==" );
		$doc = DOMUtils::parseHTML( $output->getContentHolderText() );
		$ids = [];
		$expected = [ 'h2.pi-title' => 'Story', 'h2.pi-header' => 'Details', 'h3.pi-data-label' => 'Score' ];
		foreach ( $expected as $selector => $text ) {
			foreach ( DOMCompat::querySelectorAll( $doc, "aside $selector" ) as $heading ) {
				$this->assertSame( $text, $heading->textContent );
				$ids[] = $heading->getAttribute( 'id' );
			}
		}
		$this->assertCount( 6, array_unique( $ids ) );
		$this->assertNull( DOMCompat::querySelector( $doc, 'aside [data-mw-section-id]' ) );
		$sections = $output->getTOCData()->getSections();
		$this->assertSame( [ 'Story', 'Score', 'Details' ], array_column( $sections, 'anchor' ) );
		$this->assertSame( [ '1', '2', '3' ], array_column( $sections, 'index' ) );
	}

	public static function provideHeadingModes(): array {
		return [
			'headings' => [ true, 'h2', 'h3' ],
			'divs' => [ false, 'div', 'div' ],
		];
	}

	/** @dataProvider provideHeadingModes */
	public function testHeadingMarkupIsSanitized( bool $enabled, string $titleTag, string $labelTag ): void {
		$this->overrideConfigValue( 'PortableInfoboxUseHeadings', $enabled );
		$this->insertPage( 'Template:Headings',
			'<infobox><title source="name"/><group><header>{{{header}}}</header>'
			. '<data source="value"><label>{{{label}}}</label></data></group>'
			. '<group row-items="2"><data source="value"><label>{{{label}}}</label></data></group></infobox>'
		);
		$input = '<span onclick="">A &amp; B</span> <script type="text/plain">inert</script> [[Example]]';
		$output = $this->parse( '{{Headings|name=' . $input . '|header=' . $input . '|label=' . $input . '|value=1}}' );
		$doc = DOMUtils::parseHTML( $output->getContentHolderText() );
		$this->assertNull( DOMCompat::querySelector( $doc, 'script, [onclick]' ) );
		$selectors = [
			"$titleTag.pi-title", "$titleTag.pi-header", "$labelTag.pi-data-label", "$labelTag.pi-smart-data-label",
		];
		foreach ( $selectors as $selector ) {
			$heading = DOMCompat::querySelector( $doc, $selector );
			$this->assertNotNull( $heading );
			if ( $enabled ) {
				$this->assertMatchesRegularExpression( '/^pi-heading-[a-zA-Z0-9_-]+$/D', $heading->getAttribute( 'id' ) );
			}
			$this->assertStringContainsString( 'A & B', $heading->textContent );
			$this->assertNotNull( DOMCompat::querySelector( $heading, 'a' ) );
		}
	}

	public function testStandaloneAndInvalidMarkup(): void {
		$this->overrideConfigValue( 'PortableInfoboxUseHeadings', true );
		$html = $this->parse( self::INFOBOX . "\n<infobox><data></infobox>\n" . self::INFOBOX )
			->getContentHolderText();
		$this->assertSame( 2, substr_count( $html, '>Unnamed</h2>' ) );
		$this->assertStringContainsString( 'class="error"', $html );
	}

	public function testTwoBoxesInOneTransclusion(): void {
		$this->overrideConfigValue( 'PortableInfoboxUseHeadings', true );
		$this->insertPage( 'Template:Pair',
			'<span>Introduction</span><infobox><title source="first"/></infobox>'
			. '<infobox><title source="second"/></infobox>'
		);
		$html = $this->parse( '{{Pair|first=Left|second=Right}}' )->getContentHolderText();
		$this->assertStringContainsString( '>Left</h2>', $html );
		$this->assertStringContainsString( '>Right</h2>', $html );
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
		$this->overrideConfigValue( 'PortableInfoboxUseHeadings', true );
		$this->setupImageTemplate( 'Article.png', 'Box.png' );
		$this->insertPage( 'Template:Hero', self::INFOBOX );
		$article = '[[File:Article.png|135px]]';
		$box = '{{Images|image=Box.png}}';
		$preferred = '[[File:Article.png|135px|class=pageimage]]';

		$lead = $this->parse( "{{Hero|name=Story|score=1}}\n$article\n== Story ==\nText" );
		$this->assertSame( 'Article.png', $lead->getPageProperty( 'page_image_free' ) );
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
		$this->overrideConfigValue( 'PortableInfoboxUseHeadings', true );
		$this->insertPage( 'Template:Hero', self::INFOBOX );
		$text = "{{Hero|name=Ada|score=1}}\n\nOriginal paragraph.";
		$page = $this->insertPage( 'Round trip', $text );
		$services = $this->getServiceContainer();
		$parsoid = new Parsoid( $services->getParsoidSiteConfig(), $services->getParsoidDataAccess() );
		$options = ParserOptions::newFromAnon();
		$options->setUseParsoid();
		$config = $services->getParsoidPageConfigFactory()->createFromParserOptions( $options, $page['title'] );
		$html = $parsoid->wikitext2html( $config );
		$this->assertStringContainsString( '>Ada</h2>', $html );
		$edited = str_replace( 'Original paragraph.', 'Edited paragraph.', $html );
		$this->assertSame( "{{Hero|name=Ada|score=1}}\n\nEdited paragraph.", $parsoid->html2wikitext( $config, $edited ) );
	}
}
