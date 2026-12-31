<?php
declare( strict_types=1 );

namespace MediaWiki\Extension\WikiOasisSafety\Api;

use MediaWiki\Api\ApiBase;
use MediaWiki\Extension\WikiOasisSafety\Portal\Hmac;
use MediaWiki\Extension\WikiOasisSafety\Portal\SignedParameters;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\MalformedTitleException;
use Throwable;
use Wikimedia\ParamValidator\ParamValidator;
use Wikimedia\ParamValidator\TypeDef\IntegerDef;
use Wikimedia\Rdbms\IReadableDatabase;

class ApiSafetyPageInfo extends ApiBase {

	private const MAX_PAGES = 100;

	public function execute() {
		$this->authenticate();

		$params = $this->extractRequestParams();
		$requested = json_decode( (string)$params['pages'], true );

		if ( !is_array( $requested ) ) {
			$this->dieWithError(
				[ 'apierror-wikioasissafety-taskfailed', 'pages must be a JSON object of titles keyed by wiki' ],
				'taskfailed'
			);
		}

		$count = 0;
		foreach ( $requested as $titles ) {
			$count += is_array( $titles ) ? count( $titles ) : 0;
		}

		if ( $count > self::MAX_PAGES ) {
			$this->dieWithError(
				[ 'apierror-wikioasissafety-taskfailed', 'Ask about at most ' . self::MAX_PAGES . ' pages at once' ],
				'taskfailed'
			);
		}

		$known = array_flip( (array)$this->getConfig()->get( 'LocalDatabases' ) );
		$limit = (int)$params['editors'];
		$pages = [];

		foreach ( $requested as $wiki => $titles ) {
			$wiki = (string)$wiki;
			$titles = array_values( array_filter( array_map( 'strval', (array)$titles ), 'strlen' ) );

			if ( !isset( $known[ $wiki ] ) ) {
				foreach ( $titles as $title ) {
					$pages[] = [
						'wiki' => $wiki,
						'title' => $title,
						'ok' => false,
						'error' => 'No such wiki on the farm',
					];
				}
				continue;
			}

			try {
				$db = MediaWikiServices::getInstance()->getConnectionProvider()->getReplicaDatabase( $wiki );
			} catch ( Throwable $e ) {
				foreach ( $titles as $title ) {
					$pages[] = [ 'wiki' => $wiki, 'title' => $title, 'ok' => false, 'error' => $e->getMessage() ];
				}
				continue;
			}

			foreach ( $titles as $title ) {
				try {
					$pages[] = [ 'wiki' => $wiki, 'title' => $title, 'ok' => true ]
						+ $this->describe( $db, $title, $limit );
				} catch ( Throwable $e ) {
					$pages[] = [ 'wiki' => $wiki, 'title' => $title, 'ok' => false, 'error' => $e->getMessage() ];
				}
			}
		}

		$this->getResult()->addValue( null, $this->getModuleName(), [ 'pages' => $pages ] );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function describe( IReadableDatabase $db, string $text, int $limit ): array {
		try {
			$parsed = MediaWikiServices::getInstance()->getTitleParser()->parseTitle( $text );
		} catch ( MalformedTitleException ) {
			return [ 'exists' => false, 'error' => 'Not a title a page can have' ];
		}

		$namespace = $parsed->getNamespace();
		$dbKey = $parsed->getDBkey();

		$page = $db->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_latest', 'page_len', 'page_is_redirect' ] )
			->from( 'page' )
			->where( [ 'page_namespace' => $namespace, 'page_title' => $dbKey ] )
			->caller( __METHOD__ )
			->fetchRow();

		if ( $page ) {
			$history = $this->editors(
				$db, 'revision', 'rev_actor', 'rev_timestamp', 'rev_id',
				[ 'rev_page' => (int)$page->page_id ], $limit
			);

			return [
				'exists' => true,
				'deleted' => false,
				'page_id' => (int)$page->page_id,
				'namespace' => $namespace,
				'latest_revision' => (int)$page->page_latest,
				'length' => (int)$page->page_len,
				'redirect' => (bool)$page->page_is_redirect,
			] + $history;
		}

		$history = $this->editors(
			$db, 'archive', 'ar_actor', 'ar_timestamp', 'ar_rev_id',
			[ 'ar_namespace' => $namespace, 'ar_title' => $dbKey ], $limit
		);

		return [
			'exists' => false,
			'deleted' => $history['revisions'] > 0,
			'namespace' => $namespace,
		] + $history;
	}

	/**
	 * @param IReadableDatabase $db
	 * @param string $table
	 * @param string $actorField
	 * @param string $timeField
	 * @param string $idField
	 * @param array<string, mixed> $where
	 * @param int $limit
	 * @return array{revisions: int, creator: ?string, editors: list<array<string, mixed>>}
	 */
	private function editors(
		IReadableDatabase $db, string $table, string $actorField, string $timeField, string $idField,
		array $where, int $limit
	): array {
		$revisions = (int)$db->newSelectQueryBuilder()
			->select( 'COUNT(*)' )
			->from( $table )
			->where( $where )
			->caller( __METHOD__ )
			->fetchField();

		if ( $revisions === 0 ) {
			return [ 'revisions' => 0, 'creator' => null, 'editors' => [] ];
		}

		$creator = $db->newSelectQueryBuilder()
			->select( 'actor_name' )
			->from( $table )
			->join( 'actor', null, "$actorField = actor_id" )
			->where( $where )
			->orderBy( [ $timeField, $idField ] )
			->limit( 1 )
			->caller( __METHOD__ )
			->fetchField();

		$rows = $db->newSelectQueryBuilder()
			->select( [
				'actor_name',
				'actor_user',
				'edits' => 'COUNT(*)',
				'first_edit' => "MIN($timeField)",
				'last_edit' => "MAX($timeField)",
			] )
			->from( $table )
			->join( 'actor', null, "$actorField = actor_id" )
			->where( $where )
			->groupBy( [ 'actor_name', 'actor_user' ] )
			->orderBy( 'first_edit' )
			->limit( $limit )
			->caller( __METHOD__ )
			->fetchResultSet();

		$editors = [];
		foreach ( $rows as $row ) {
			$editors[] = [
				'username' => (string)$row->actor_name,
				'registered' => $row->actor_user !== null,
				'edits' => (int)$row->edits,
				'first' => wfTimestamp( TS_ISO_8601, $row->first_edit ),
				'last' => wfTimestamp( TS_ISO_8601, $row->last_edit ),
				'creator' => $creator !== false && (string)$row->actor_name === (string)$creator,
			];
		}

		return [
			'revisions' => $revisions,
			'creator' => $creator !== false ? (string)$creator : null,
			'editors' => $editors,
		];
	}

	/**
	 * @see ApiSafetySync::authenticate()
	 */
	private function authenticate(): void {
		$config = $this->getConfig();
		$secret = (string)$config->get( 'WikiOasisSafetyPortalSecret' );

		if ( $secret === '' ) {
			$this->dieWithError( 'apierror-wikioasissafety-nosecret', 'nosecret' );
		}

		$request = $this->getRequest();
		$hmac = new Hmac( $secret, (int)$config->get( 'WikiOasisSafetyPortalTolerance' ) );

		$nonce = (string)$request->getHeader( Hmac::HEADER_NONCE );
		$body = file_get_contents( 'php://input' );
		$body = $body === false ? '' : $body;

		$ok = $hmac->verify(
			'POST',
			$request->getRequestURL(),
			(string)$request->getHeader( Hmac::HEADER_TIMESTAMP ),
			$nonce,
			$body,
			(string)$request->getHeader( Hmac::HEADER_SIGNATURE )
		);

		if ( !$ok ) {
			$this->dieWithError( 'apierror-wikioasissafety-badsignature', 'badsignature' );
		}

		$unsigned = SignedParameters::unsigned(
			$body,
			$request->getQueryValues(),
			array_keys( $this->getAllowedParams() )
		);

		if ( $unsigned !== [] ) {
			$this->dieWithError(
				[
					'apierror-wikioasissafety-unsignedparam',
					wfEscapeWikiText( implode( ', ', $unsigned ) ),
				],
				'unsignedparam'
			);
		}

		$cache = MediaWikiServices::getInstance()->getMainObjectStash();
		$key = $cache->makeGlobalKey( 'wikioasissafety-nonce', hash( 'sha256', $nonce ) );

		if ( !$cache->add( $key, 1, (int)$config->get( 'WikiOasisSafetyPortalTolerance' ) * 2 ) ) {
			$this->dieWithError( 'apierror-wikioasissafety-replayed', 'replayed' );
		}
	}

	/** @inheritDoc */
	public function getAllowedParams() {
		return [
			'pages' => [
				ParamValidator::PARAM_TYPE => 'text',
				ParamValidator::PARAM_REQUIRED => true,
			],
			'editors' => [
				ParamValidator::PARAM_TYPE => 'integer',
				ParamValidator::PARAM_DEFAULT => 50,
				IntegerDef::PARAM_MIN => 1,
				IntegerDef::PARAM_MAX => 500,
			],
		];
	}

	/** @inheritDoc */
	public function mustBePosted() {
		return true;
	}

	/** @inheritDoc */
	public function isWriteMode() {
		return false;
	}

	/** @inheritDoc */
	public function needsToken() {
		return false;
	}

	/** @inheritDoc */
	public function isInternal() {
		return true;
	}
}
