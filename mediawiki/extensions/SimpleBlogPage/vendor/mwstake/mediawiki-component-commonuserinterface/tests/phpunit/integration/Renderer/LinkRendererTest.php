<?php

namespace MWStake\MediaWiki\Component\CommonUserInterface\Tests\Integration\Renderer;

use MediaWiki\Config\HashConfig;
use MediaWiki\Language\RawMessage;
use MediaWikiIntegrationTestCase;
use MWStake\MediaWiki\Component\CommonUserInterface\Component\SimpleLink;
use MWStake\MediaWiki\Component\CommonUserInterface\IComponent;
use MWStake\MediaWiki\Component\CommonUserInterface\IComponentRenderer;
use MWStake\MediaWiki\Component\CommonUserInterface\Renderer\Link as LinkRenderer;

class LinkRendererTest extends MediaWikiIntegrationTestCase {

	/**
	 * * This is not the regular call of getHtml. This test should confirm DataAttributeBuilder
	 * output and AriaAttributeBuilder output together with the renderer method
	 * getRendererDataTreeNode.
	 *
	 * The html is easier to compare.
	 *
	 * @covers \MWStake\MediaWiki\Component\CommonUserInterface\Renderer\Link::getHtml
	 *
	 * @return void
	 */
	public function testGetHtml() {
		$renderer = $this->getRenderer();
		$component = $this->getComponent();
		$subComponentNodes = $this->getSubComponentNodes();
		$templateData = $renderer->getRendererDataTreeNode( $component, $subComponentNodes );

		$html = $renderer->getHtml( $templateData );
		$expectedHtml = $this->getExpectedHtml();
		$this->assertEquals( $expectedHtml, trim( $html ) );
	}

	/**
	 * External links with a `rel` must keep it and get the attributes for
	 * external links appended. Before, the string `rel` was passed to
	 * `implode()`, which threw a TypeError.
	 *
	 * @covers \MWStake\MediaWiki\Component\CommonUserInterface\Renderer\Link::getRendererDataTreeNode
	 * @covers \MWStake\MediaWiki\Component\CommonUserInterface\Renderer\Link::getHtml
	 */
	public function testGetHtmlExternalLinkWithRel() {
		$renderer = new LinkRenderer( new HashConfig( [
			'ExternalLinkTarget' => '_blank'
		] ) );
		$component = new SimpleLink( [
			'id' => 'external',
			'href' => 'https://example.com/',
			'rel' => 'nofollow',
		] );
		$templateData = $renderer->getRendererDataTreeNode( $component, [] );

		$this->assertSame( 'nofollow external noreferrer noopener', $templateData['rel'] );
		$html = $renderer->getHtml( $templateData );
		$this->assertStringContainsString( ' rel="nofollow external noreferrer noopener"', $html );
		$this->assertStringContainsString( ' target="_blank"', $html );
		$this->assertStringNotContainsString( 'role=', $html );
	}

	/**
	 * @return IComponentRenderer
	 */
	private function getRenderer(): IComponentRenderer {
		$config = new HashConfig( [
			'ExternalLinkTarget' => true
		] );
		return new LinkRenderer( $config );
	}

	/**
	 * @return IComponent
	 */
	private function getComponent(): IComponent {
		return new SimpleLink( [
			'id' => 'dummy',
			'role' => '',
			'classes' => [ 'renderer-test', 'link-renderer' ],
			'href' => '',
			'title' => new RawMessage( 'SimpleLink" onmouseover="alert( \"Should not work\" )"' ),
			'aria-label' => new RawMessage( 'SimpleLink" onmouseover="alert( \"Should not work\" )"' ),
			'rel' => '',
			'data' => [
				'good' => 'okay',
				'evil' => '" onmouseover="alert( \"Should not work\" )"'
			],
			'items' => [],
			'aria' => [
				'good' => 'okay',
				'evil' => '" onmouseover="alert( \"Should not work\" )"'
			]
		] );
	}

	/**
	 * @return array
	 */
	private function getSubComponentNodes(): array {
		return [];
	}

	/**
	 * @return string
	 */
	private function getExpectedHtml(): string {
		$expectedHtml = file_get_contents( __DIR__ . '/results/link.html' );
		if ( !$expectedHtml ) {
			$expectedHtml = 'NO RESULT FILE';
		}
		return $expectedHtml;
	}
}
