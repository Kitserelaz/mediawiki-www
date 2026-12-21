<?php
declare( strict_types=1 );

namespace MediaWiki\Extension\OATHAuth\Tests\Integration;

use MediaWiki\Extension\OATHAuth\OATHUserRepository;
use MediaWiki\Extension\OATHAuth\WebAuthnAuthenticator;
use MediaWiki\User\User;
use MediaWikiIntegrationTestCase;

/**
 * @covers \MediaWiki\Extension\OATHAuth\WebAuthnAuthenticator
 * @covers \MediaWiki\Extension\OATHAuth\OATHAuthServices
 * @group Database
 */
class WebAuthnAuthenticatorTest extends MediaWikiIntegrationTestCase {

	private function getMockUser() {
		$user = $this->createMock( User::class );
		$user->method( 'getId' )
			->willReturn( 1 );
		$user->method( 'getName' )
			->willReturn( 'User' );
		return $user;
	}

	public function testFirstWebAuthnSecondFactorEnrollmentOptions(): void {
		$this->setGroupPermissions( 'user', 'oathauth-enable', true );
		$services = $this->getServiceContainer();
		$authenticator = $services->getService( 'OATHAuth.WebAuthnAuthenticator' );
		$user = $services->getService( 'OATHAuth.UserRepository' )
			->findByUser( $this->getTestUser()->getUser() );
		$this->assertFalse( $user->isTwoFactorAuthEnabled() );

		$status = $authenticator->startRegistration( $user );
		$this->assertStatusGood( $status );
		$options = json_decode( $status->getValue()['json'], true )['authenticatorSelection'];
		$this->assertNull( $options['authenticatorAttachment'] ?? null );
		$this->assertSame( 'preferred', $options['residentKey'] );

		$passwordless = $authenticator->startRegistration( $user, true );
		$this->assertStatusGood( $passwordless );
		$options = json_decode( $passwordless->getValue()['json'], true )['authenticatorSelection'];
		$this->assertSame( 'required', $options['residentKey'] );
		$this->assertSame( 'required', $options['userVerification'] );
	}

	public function testIsEnabled() {
		/** @var WebAuthnAuthenticator $authenticator */
		$authenticator = $this->getServiceContainer()->getService( 'OATHAuth.WebAuthnAuthenticator' );
		/** @var OATHUserRepository $oathUser */
		$repo = $this->getServiceContainer()->getService( 'OATHAuth.UserRepository' );

		$this->assertFalse(
			$authenticator->isEnabled( $repo->findByUser( $this->getMockUser() ) )
		);
	}
}
