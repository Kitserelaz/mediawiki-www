<?php
declare( strict_types=1 );

namespace MediaWiki\Extension\WikiOasisSafety\Maintenance;

use MediaWiki\Extension\WikiOasisSafety\Scanning\Metrics;
use MediaWiki\Extension\WikiOasisSafety\Scanning\ScanJob;
use MediaWiki\Extension\WikiOasisSafety\Scanning\ScanLog;
use MediaWiki\Extension\WikiOasisSafety\Scanning\Scanner;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;

$IP = getenv( 'MW_INSTALL_PATH' ) ?: __DIR__ . '/../../..';
require_once "$IP/maintenance/Maintenance.php";

class ScanPages extends Maintenance {

	public function __construct() {
		parent::__construct();

		$this->addDescription(
			'Queue a Jev scan of the current revision of every page, so existing pages are reviewed '
			. 'for vandalism and harmful content. Pages whose current revision has already been scanned are skipped.'
		);
		$this->addOption( 'namespace', 'Only scan these namespaces, comma separated.', false, true );
		$this->addOption( 'start', 'Page ID to start from, for resuming.', false, true );
		$this->addOption( 'end', 'Page ID to stop at.', false, true );
		$this->addOption( 'limit', 'Queue at most this many scans.', false, true );
		$this->addOption( 'include-redirects', 'Scan redirects as well.' );
		$this->addOption( 'rescan', 'Scan pages again even if their current revision was scanned before.' );
		$this->addOption(
			'max-queued',
			'Wait while more than this many scans are waiting in the job queue. Default 5000; 0 never waits.',
			false,
			true
		);
		$this->addOption( 'sleep', 'Seconds to wait between batches.', false, true );
		$this->addOption( 'dry-run', 'Count what would be queued and queue nothing.' );
		$this->setBatchSize( 200 );
		$this->requireExtension( 'WikiOasisSafety' );
	}

	public function execute() {
		$scanner = new Scanner();

		if ( !$scanner->isEnabled() && !$this->hasOption( 'dry-run' ) ) {
			$this->fatalError(
				'Scanning is off, or Jev is not configured. '
				. 'Set $wgWikiOasisSafetyJevScanning and $wgWikiOasisSafetyOpenRouterApiKey.'
			);
		}

		$services = MediaWikiServices::getInstance();
		$db = $this->getReplicaDB();
		$log = new ScanLog();
		$queue = $services->getJobQueueGroup();

		$namespaces = $this->namespaces();
		$start = (int)$this->getOption( 'start', 0 );
		$end = $this->hasOption( 'end' ) ? (int)$this->getOption( 'end' ) : null;
		$limit = $this->hasOption( 'limit' ) ? (int)$this->getOption( 'limit' ) : null;
		$maxQueued = (int)$this->getOption( 'max-queued', 5000 );
		$sleep = (int)$this->getOption( 'sleep', 0 );
		$rescan = $this->hasOption( 'rescan' );
		$dryRun = $this->hasOption( 'dry-run' );

		$queued = 0;
		$skipped = 0;
		$last = $start - 1;

		do {
			$query = $db->newSelectQueryBuilder()
				->select( [ 'page_id', 'page_latest' ] )
				->from( 'page' )
				->where( $db->expr( 'page_id', '>', $last ) )
				->orderBy( 'page_id' )
				->limit( $this->getBatchSize() )
				->caller( __METHOD__ );

			if ( $end !== null ) {
				$query->andWhere( $db->expr( 'page_id', '<=', $end ) );
			}
			if ( $namespaces !== null ) {
				$query->andWhere( [ 'page_namespace' => $namespaces ] );
			}
			if ( !$this->hasOption( 'include-redirects' ) ) {
				$query->andWhere( [ 'page_is_redirect' => 0 ] );
			}

			$rows = iterator_to_array( $query->fetchResultSet() );

			if ( $rows === [] ) {
				break;
			}

			$revisions = array_map( static fn ( $row ) => (int)$row->page_latest, $rows );
			$done = $rescan ? [] : $log->scanned( $revisions );

			$jobs = [];
			foreach ( $rows as $row ) {
				if ( $limit !== null && $queued + count( $jobs ) >= $limit ) {
					break;
				}
				$last = (int)$row->page_id;
				if ( isset( $done[(int)$row->page_latest] ) ) {
					$skipped++;
					continue;
				}
				$jobs[] = ScanJob::newSpec( (int)$row->page_latest, Scanner::MODE_PAGE, $rescan );
			}

			if ( $jobs !== [] && !$dryRun ) {
				$this->waitForQueue( $maxQueued );
				$queue->push( $jobs );
				Metrics::queued( Scanner::MODE_PAGE, count( $jobs ) );
			}

			$queued += count( $jobs );
			$this->output( "Queued $queued, skipped $skipped, up to page ID $last.\n" );

			if ( $limit !== null && $queued >= $limit ) {
				break;
			}

			if ( $sleep > 0 ) {
				sleep( $sleep );
			}
		} while ( count( $rows ) === $this->getBatchSize() );

		$this->output( ( $dryRun ? 'Would have queued' : 'Queued' )
			. " $queued scan(s); $skipped page(s) were already scanned. Last page ID: $last.\n" );
	}

	/**
	 * @return list<int>|null
	 */
	private function namespaces(): ?array {
		if ( $this->hasOption( 'namespace' ) ) {
			return array_map( 'intval', explode( ',', (string)$this->getOption( 'namespace' ) ) );
		}

		$configured = (array)$this->getConfig()->get( 'WikiOasisSafetyJevNamespaces' );

		return $configured === [] ? null : array_map( 'intval', $configured );
	}

	private function waitForQueue( int $maxQueued ): void {
		if ( $maxQueued <= 0 ) {
			return;
		}

		$queue = MediaWikiServices::getInstance()->getJobQueueGroup()->get( ScanJob::TYPE );

		while ( $queue->getSize() > $maxQueued ) {
			$this->output( "More than $maxQueued scans are waiting; pausing.\n" );
			sleep( 10 );
		}
	}
}

$maintClass = ScanPages::class;
require_once RUN_MAINTENANCE_IF_MAIN;
