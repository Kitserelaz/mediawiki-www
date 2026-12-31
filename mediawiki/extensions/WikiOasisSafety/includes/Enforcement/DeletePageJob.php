<?php
declare( strict_types=1 );

namespace MediaWiki\Extension\WikiOasisSafety\Enforcement;

use GenericParameterJob;
use Job;
use MediaWiki\Extension\WikiOasisSafety\Auth\CentralLock;
use MediaWiki\Extension\WikiOasisSafety\Portal\PortalClient;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWiki\WikiMap\WikiMap;
use RuntimeException;
use Throwable;

class DeletePageJob extends Job implements GenericParameterJob {

	private const REASON = 'Trust and Safety enforcement action. Direct inquiries to safety@wikioasis.org.';

	public function __construct( array $params ) {
		parent::__construct( 'WikiOasisSafetyDeletePage', $params );
		$this->removeDuplicates = true;
	}

	/** @inheritDoc */
	public function run(): bool {
		try {
			$failed = $this->apply();
		} catch ( Throwable $e ) {
			$this->setLastError( get_class( $e ) . ': ' . $e->getMessage() );
			$this->report( false, $e->getMessage() );

			return false;
		}

		if ( $failed !== [] ) {
			$error = implode( '; ', array_map(
				static fn ( string $title, string $why ) => "$title: $why",
				array_keys( $failed ),
				$failed
			) );

			$this->setLastError( $error );
			$this->report( false, $error );

			return true;
		}

		$this->report( true, null );

		return true;
	}

	/**
	 * @return array<string, string>
	 * @throws RuntimeException
	 */
	private function apply(): array {
		$services = MediaWikiServices::getInstance();

		$performer = User::newSystemUser( CentralLock::ACTOR, [ 'steal' => true ] );
		if ( !$performer ) {
			throw new RuntimeException( 'No system account is available' );
		}

		$undelete = ( $this->params['task'] ?? 'delete-page' ) === 'undelete-page';
		$reason = $this->reason();
		$failed = [];

		foreach ( (array)( $this->params['titles'] ?? [] ) as $text ) {
			$text = (string)$text;
			$title = $services->getTitleFactory()->newFromText( $text );

			if ( !$title || !$title->canExist() ) {
				$failed[ $text ] = 'not a title a page can have';
				continue;
			}

			try {
				$problem = $undelete
					? $this->undelete( $title, $performer, $reason )
					: $this->delete( $title, $performer, $reason );
			} catch ( Throwable $e ) {
				$problem = $e->getMessage();
			}

			if ( $problem !== null ) {
				$failed[ $text ] = $problem;
			}
		}

		return $failed;
	}

	private function delete( Title $title, User $performer, string $reason ): ?string {
		$services = MediaWikiServices::getInstance();

		if ( !$title->exists() ) {
			return null;
		}

		$page = $services->getWikiPageFactory()->newFromTitle( $title );

		$status = $services->getDeletePageFactory()
			->newDeletePage( $page, $performer )
			->deleteUnsafe( $reason );

		return $status->isOK() ? null : $this->describe( $status );
	}

	private function undelete( Title $title, User $performer, string $reason ): ?string {
		$services = MediaWikiServices::getInstance();

		if ( $title->exists() ) {
			return null;
		}

		$status = $services->getUndeletePageFactory()
			->newUndeletePage( $title->toPageIdentity(), $performer )
			->undeleteUnsafe( $reason );

		return $status->isOK() ? null : $this->describe( $status );
	}

	private function reason(): string {
		$given = trim( (string)( $this->params['reason'] ?? '' ) );
		$reference = (string)( $this->params['reference'] ?? '' );

		if ( $given === '' ) {
			return self::REASON;
		}

		return $reference !== ''
			? sprintf( '%s (Trust and Safety, %s)', $given, $reference )
			: $given;
	}

	private function report( bool $ok, ?string $error ): void {
		$reference = (string)( $this->params['reference'] ?? '' );
		if ( $reference === '' ) {
			return;
		}

		try {
			( new PortalClient() )->post(
				'/api/wiki/v1/actions/' . rawurlencode( $reference ) . '/progress',
				[
					'wiki' => WikiMap::getCurrentWikiId(),
					'ok' => $ok,
					'error' => $error !== null ? mb_substr( $error, 0, 2000 ) : null,
				]
			);
		} catch ( Throwable $e ) {
			wfLogWarning( 'WikiOasisSafety: could not report a page deletion to the portal: ' . $e->getMessage() );
		}
	}

	/**
	 * @param \StatusValue $status
	 * @return string
	 */
	private function describe( $status ): string {
		if ( method_exists( $status, 'getMessages' ) ) {
			$keys = array_map(
				static fn ( $message ) => $message->getKey(),
				$status->getMessages()
			);

			if ( $keys !== [] ) {
				return 'Wiki refused the change: ' . implode( ', ', $keys );
			}
		}

		return 'Wiki refused the change (no reason)';
	}
}
