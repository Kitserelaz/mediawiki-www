<?php

namespace MWStake\MediaWiki\Component\CommonUserInterface\Tests\Integration\Renderer;

use MediaWiki\Config\HashConfig;
use MediaWiki\Language\RawMessage;
use MediaWikiIntegrationTestCase;
use MWStake\MediaWiki\Component\CommonUserInterface\Component\ActionLink;
use MWStake\MediaWiki\Component\CommonUserInterface\Renderer\ActionLink as ActionLinkRenderer;

class ActionLinkRendererTest extends MediaWikiIntegrationTestCase {

	/**
	 * `rel` must be rendered as `rel` attribute, not as `role`
	 *
	 * @covers \MWStake\MediaWiki\Component\CommonUserInterface\Renderer\ActionLink::getHtml
	 */
	public function testGetHtmlRendersRel() {
		$renderer = new ActionLinkRenderer( new HashConfig( [
			'ExternalLinkTarget' => false
		] ) );
		$component = new ActionLink( [
			'id' => 'action-link-test',
			'href' => '/wiki/Main_Page',
			'rel' => 'nofollow',
			'aria-label' => new RawMessage( 'Action link' ),
			'action-aria-label' => new RawMessage( 'Action' ),
		] );
		$templateData = $renderer->getRendererDataTreeNode( $component, [] );
		$html = $renderer->getHtml( $templateData );

		$this->assertStringContainsString( ' rel="nofollow"', $html );
		$this->assertStringNotContainsString( 'role="nofollow"', $html );
	}
}
