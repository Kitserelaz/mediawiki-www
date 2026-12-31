<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Viewer;

use MediaWiki\Context\RequestContext;
use MediaWiki\MainConfigNames;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use Miraheze\RequestImport\Request\RequestStatus;
use Miraheze\RequestImport\Tests\IsolatesManageWikiTrait;
use Miraheze\RequestImport\Viewer\RequestViewer;
use function wfMessage;

/**
 * @group RequestImport
 * @group Database
 * @group medium
 * @coversDefaultClass \Miraheze\RequestImport\Viewer\RequestViewer
 */
class RequestViewerTest extends MediaWikiIntegrationTestCase {

	use IsolatesManageWikiTrait;

	protected function setUp(): void {
		parent::setUp();

		$this->isolateFromManageWiki();
		$this->overrideConfigValues( [
			MainConfigNames::LocalDatabases => [ 'publicwiki' ],
			MainConfigNames::VirtualDomainsMapping => [
				'virtual-requestimport' => [ 'db' => WikiMap::getCurrentWikiId() ],
			],
		] );
	}

	/**
	 * @covers ::getForm
	 * @covers ::getFormDescriptor
	 */
	public function testPrivateRequestOnlyShowsTheError(): void {
		$dbw = $this->getDb();
		$dbw->newInsertQueryBuilder()
			->insertInto( 'import_requests' )
			->row( [
				'request_source' => 'https://requestimporttest.com',
				'request_target' => 'publicwiki',
				'request_reason' => 'test',
				'request_status' => RequestStatus::Pending->value,
				'request_actor' => $this->getMutableTestUser()->getUser()->getActorId(),
				'request_timestamp' => $dbw->timestamp(),
				'request_private' => 1,
			] )
			->caller( __METHOD__ )
			->execute();

		$id = $dbw->insertId();
		$services = $this->getServiceContainer();

		$context = new RequestContext();
		$context->setTitle( SpecialPage::getTitleFor( 'RequestImportQueue', (string)$id ) );
		$context->setUser( $this->getMutableTestUser()->getUser() );

		$viewer = new RequestViewer(
			$services->getService( 'RequestImport.Config' ),
			$context,
			$services->getService( 'RequestImport.ExtensionNames' ),
			$services->getService( 'RequestImport.RequestManager' )
		);

		$this->assertNull( $viewer->getForm( $id ) );
		$this->assertStringContainsString(
			wfMessage( 'requestimport-private' )->escaped(),
			$context->getOutput()->getHTML()
		);
	}
}
