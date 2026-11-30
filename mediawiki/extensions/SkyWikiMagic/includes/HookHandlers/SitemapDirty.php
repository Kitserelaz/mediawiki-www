<?php

namespace WikiOasis\WikiOasisMagic\HookHandlers;

use MediaWiki\Config\Config;
use MediaWiki\MainConfigNames;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\LBFactory;

/** Queue native sitemap refreshes without doing any work in the edit request. */
final class SitemapDirty {
	public function __construct(
		private readonly Config $config,
		private readonly LBFactory $dbFactory
	) {
	}

	public function onPageSaveComplete( $page ): void {
		$this->mark( $page->getTitle() );
	}

	public function onPageMoveComplete( Title $old, Title $new ): void {
		$this->mark( $old->inNamespace( NS_MAIN ) ? $old : $new );
	}

	public function onPageDeleteComplete( $page ): void {
		$this->mark( Title::newFromPageIdentity( $page ) );
	}

	public function onPageUndeleteComplete( $page ): void {
		$this->mark( Title::newFromPageIdentity( $page ) );
	}

	public function onLinksUpdateComplete( $update ): void {
		// Parser changes can add or remove __NOINDEX__ without an edit to this page.
		$this->mark( $update->getTitle() );
	}

	private function mark( Title $title ): void {
		$directory = '/var/lib/cloudwiki-native/sitemaps/dirty';
		if ( !$title->inNamespace( NS_MAIN ) || getenv( 'MW_FARM_RUNTIME' ) !== 'native' || !is_dir( $directory ) ) {
			return;
		}
		$wiki = $this->config->get( MainConfigNames::DBname );
		if ( !preg_match( '/^[a-z0-9][a-z0-9_]{0,63}$/D', $wiki ) ) {
			return;
		}
		$this->dbFactory->getPrimaryDatabase()->onTransactionCommitOrIdle( static function () use ( $directory, $wiki ) {
			$tmp = @tempnam( $directory, '.event-' );
			if ( $tmp === false ) {
				error_log( 'Could not queue CloudWiki sitemap refresh.' );
				return;
			}
			if ( @file_put_contents( $tmp, bin2hex( random_bytes( 16 ) ) ) === false
				|| !@rename( $tmp, "$directory/$wiki" )
			) {
				@unlink( $tmp );
				error_log( 'Could not queue CloudWiki sitemap refresh.' );
			}
		}, __METHOD__ );
	}
}
