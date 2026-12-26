<?php

namespace MWStake\MediaWiki\Component\CommonUserInterface\Tests\Unit\Component;

use MediaWikiUnitTestCase;
use MWStake\MediaWiki\Component\CommonUserInterface\Component\SimpleSeparator;

class SimpleSeparatorTest extends MediaWikiUnitTestCase {

	/**
	 * @covers \MWStake\MediaWiki\Component\CommonUserInterface\Component\SimpleSeparator::getClasses
	 */
	public function testGetClasses() {
		$separator = new SimpleSeparator( 'my-separator' );
		$this->assertSame( [ 'my-separator' ], $separator->getClasses() );
	}

	/**
	 * @covers \MWStake\MediaWiki\Component\CommonUserInterface\Component\SimpleSeparator::getHtml
	 */
	public function testGetHtml() {
		$separator = new SimpleSeparator( 'my-separator' );
		$this->assertSame( '', $separator->getHtml() );
	}
}
