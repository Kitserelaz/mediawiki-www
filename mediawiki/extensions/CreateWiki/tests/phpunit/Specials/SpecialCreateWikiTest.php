<?php

namespace Miraheze\CreateWiki\Tests\Specials;

use MediaWiki\Context\DerivativeContext;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Status\Status;
use MediaWiki\Tests\Specials\SpecialPageTestBase;
use Miraheze\CreateWiki\Specials\SpecialCreateWiki;
use Wikimedia\TestingAccessWrapper;

/**
 * @group CreateWiki
 * @group Database
 * @coversDefaultClass \Miraheze\CreateWiki\Specials\SpecialCreateWiki
 */
class SpecialCreateWikiTest extends SpecialPageTestBase {

	private SpecialCreateWiki $specialCreateWiki;

	/** @inheritDoc */
	protected function newSpecialPage(): SpecialCreateWiki {
		$services = $this->getServiceContainer();
		return new SpecialCreateWiki(
			$services->get( 'CreateWikiDatabaseUtils' ),
			$services->get( 'CreateWikiValidator' ),
			$services->get( 'ConfirmEditCaptchaFactory' ),
			$services->get( 'WikiManagerFactory' )
		);
	}

	protected function setUp(): void {
		parent::setUp();
		$this->specialCreateWiki = $this->newSpecialPage();
	}

	/**
	 * @covers ::getFormFields
	 */
	public function testCaptchaFieldIsPresent(): void {
		$context = new DerivativeContext( $this->specialCreateWiki->getContext() );
		$context->setUser( $this->getMutableTestUser()->getUser() );
		$this->specialCreateWiki->setContext( $context );

		$formFields = TestingAccessWrapper::newFromObject( $this->specialCreateWiki )->getFormFields();

		$this->assertArrayHasKey( 'captcha', $formFields );
	}

	/**
	 * @covers ::onSubmit
	 */
	public function testMissingCaptchaPreventsWikiCreation(): void {
		$context = new DerivativeContext( $this->specialCreateWiki->getContext() );
		$context->setUser( $this->getMutableTestUser()->getUser() );
		$context->setRequest( new FauxRequest( [], true ) );
		$this->specialCreateWiki->setContext( $context );

		$status = $this->specialCreateWiki->onSubmit( [] );

		$this->assertInstanceOf( Status::class, $status );
		$this->assertStatusError( 'createwiki-error-captcha', $status );
	}
}