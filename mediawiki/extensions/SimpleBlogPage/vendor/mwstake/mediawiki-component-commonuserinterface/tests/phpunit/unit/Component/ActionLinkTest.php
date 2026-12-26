<?php

namespace MWStake\MediaWiki\Component\CommonUserInterface\Tests\Unit\Component;

use MediaWiki\Language\RawMessage;
use MediaWikiUnitTestCase;
use MWStake\MediaWiki\Component\CommonUserInterface\Component\ActionLink;

class ActionLinkTest extends MediaWikiUnitTestCase {

	/**
	 * Without explicit ARIA labels, the link text and the action title are used
	 *
	 * @covers \MWStake\MediaWiki\Component\CommonUserInterface\Component\ActionLink::getAriaLabel
	 * @covers \MWStake\MediaWiki\Component\CommonUserInterface\Component\ActionLink::getActionAriaLabel
	 */
	public function testAriaLabelFallbacks() {
		$text = new RawMessage( 'Link text' );
		$actionTitle = new RawMessage( 'Action title' );
		$actionLink = new ActionLink( [
			'text' => $text,
			'action-title' => $actionTitle
		] );

		$this->assertSame( $text, $actionLink->getAriaLabel() );
		$this->assertSame( $actionTitle, $actionLink->getActionAriaLabel() );
	}

	/**
	 * @covers \MWStake\MediaWiki\Component\CommonUserInterface\Component\ActionLink::getAriaLabel
	 * @covers \MWStake\MediaWiki\Component\CommonUserInterface\Component\ActionLink::getActionAriaLabel
	 */
	public function testExplicitAriaLabels() {
		$ariaLabel = new RawMessage( 'ARIA label' );
		$actionAriaLabel = new RawMessage( 'Action ARIA label' );
		$actionLink = new ActionLink( [
			'aria-label' => $ariaLabel,
			'action-aria-label' => $actionAriaLabel
		] );

		$this->assertSame( $ariaLabel, $actionLink->getAriaLabel() );
		$this->assertSame( $actionAriaLabel, $actionLink->getActionAriaLabel() );
	}
}
