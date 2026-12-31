<?php
declare( strict_types=1 );

namespace MediaWiki\Extension\WikiOasisSafety\Scanning;

use GenericParameterJob;
use Job;
use MediaWiki\JobQueue\JobSpecification;
use MediaWiki\Logger\LoggerFactory;
use Throwable;

class ScanJob extends Job implements GenericParameterJob {

	public const TYPE = 'WikiOasisSafetyScan';

	public function __construct( array $params ) {
		parent::__construct( self::TYPE, $params );
		$this->removeDuplicates = true;
	}

	public static function newSpec( int $revisionId, string $mode, bool $rescan = false ): JobSpecification {
		return new JobSpecification( self::TYPE, [
			'revision' => $revisionId,
			'mode' => $mode,
			'rescan' => $rescan,
		] );
	}

	/** @inheritDoc */
	public function run(): bool {
		$scanner = new Scanner();

		if ( !$scanner->isEnabled() ) {
			return true;
		}

		try {
			$status = $scanner->scan(
				(int)$this->params['revision'],
				(string)$this->params['mode'] === Scanner::MODE_PAGE ? Scanner::MODE_PAGE : Scanner::MODE_EDIT,
				(bool)( $this->params['rescan'] ?? false )
			);
		} catch ( Throwable $e ) {
			$this->setLastError( get_class( $e ) . ': ' . $e->getMessage() );

			LoggerFactory::getInstance( 'WikiOasisSafety' )->error(
				'Jev scan of revision {revision} failed: {message}',
				[
					'revision' => $this->params['revision'],
					'mode' => $this->params['mode'],
					'message' => $e->getMessage(),
					'exception' => $e,
				]
			);

			return false;
		}

		if ( !$status->isGood() ) {
			$this->setLastError( $status->getMessages()[0]->getKey() );

			return false;
		}

		return true;
	}
}
