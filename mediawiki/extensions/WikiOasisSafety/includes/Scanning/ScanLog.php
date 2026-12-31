<?php
declare( strict_types=1 );

namespace MediaWiki\Extension\WikiOasisSafety\Scanning;

use MediaWiki\Extension\WikiOasisSafety\Store\SafetyDatabase;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IReadableDatabase;

class ScanLog {

	private IDatabase $primary;
	private IReadableDatabase $replica;
	private string $wiki;

	public function __construct(
		?IDatabase $primary = null,
		?IReadableDatabase $replica = null,
		?string $wiki = null
	) {
		$this->primary = $primary ?? SafetyDatabase::primary();
		$this->replica = $replica ?? SafetyDatabase::replica();
		$this->wiki = $wiki ?? WikiMap::getCurrentWikiId();
	}

	public function has( int $revisionId ): bool {
		return (bool)$this->primary->newSelectQueryBuilder()
			->select( 'wosn_rev' )
			->from( 'wos_scan' )
			->where( [ 'wosn_wiki' => $this->wiki, 'wosn_rev' => $revisionId ] )
			->caller( __METHOD__ )
			->fetchField();
	}

	/**
	 * @param list<int> $revisionIds
	 * @return array<int, true>
	 */
	public function scanned( array $revisionIds ): array {
		if ( $revisionIds === [] ) {
			return [];
		}

		$found = $this->replica->newSelectQueryBuilder()
			->select( 'wosn_rev' )
			->from( 'wos_scan' )
			->where( [ 'wosn_wiki' => $this->wiki, 'wosn_rev' => $revisionIds ] )
			->caller( __METHOD__ )
			->fetchFieldValues();

		return array_fill_keys( array_map( 'intval', $found ), true );
	}

	public function record( RevisionRecord $revision, string $mode, Verdict $verdict, ?string $reference ): void {
		$row = [
			'wosn_page' => $revision->getPageId(),
			'wosn_mode' => $mode,
			'wosn_vandalism' => $verdict->vandalism,
			'wosn_harm' => $verdict->harm,
			'wosn_category' => $verdict->category,
			'wosn_outcome' => $verdict->outcome(),
			'wosn_reference' => $reference,
			'wosn_scanned' => $this->primary->timestamp(),
		];

		$this->primary->newInsertQueryBuilder()
			->insertInto( 'wos_scan' )
			->row( [ 'wosn_wiki' => $this->wiki, 'wosn_rev' => $revision->getId() ] + $row )
			->onDuplicateKeyUpdate()
			->uniqueIndexFields( [ 'wosn_wiki', 'wosn_rev' ] )
			->set( $row )
			->caller( __METHOD__ )
			->execute();
	}
}
