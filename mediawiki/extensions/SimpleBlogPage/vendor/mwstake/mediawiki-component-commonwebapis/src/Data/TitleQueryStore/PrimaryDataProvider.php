<?php

namespace MWStake\MediaWiki\Component\CommonWebAPIs\Data\TitleQueryStore;

use MediaWiki\Context\RequestContext;
use MediaWiki\HookContainer\HookContainer;
use MediaWiki\Language\Language;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\NamespaceInfo;
use MediaWiki\WikiMap\WikiMap;
use MWStake\MediaWiki\Component\DataStore\Filter;
use MWStake\MediaWiki\Component\DataStore\PrimaryDatabaseDataProvider;
use MWStake\MediaWiki\Component\DataStore\ReaderParams;
use MWStake\MediaWiki\Component\DataStore\Schema;
use MWStake\MediaWiki\Component\Utils\UtilityFactory;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ResultWrapper;

/**
 * @stable to extend
 */
class PrimaryDataProvider extends PrimaryDatabaseDataProvider {

	/** @var Language */
	protected $language;

	/** @var array */
	protected $contentNamespaces;

	/** @var NamespaceInfo */
	protected $nsInfo;

	/** @var UtilityFactory */
	protected $utilityFactory;

	/** @var HookContainer */
	protected $hookContainer;

	/**
	 * @param IDatabase $db
	 * @param Schema $schema
	 * @param Language $language
	 * @param NamespaceInfo $nsInfo
	 * @param UtilityFactory|null $utilityFactory
	 * @param HookContainer|null $hookContainer
	 */
	public function __construct(
		IDatabase $db, Schema $schema, Language $language, NamespaceInfo $nsInfo,
		?UtilityFactory $utilityFactory = null, ?HookContainer $hookContainer = null
	) {
		parent::__construct( $db, $schema );
		$this->language = $language;
		$this->nsInfo = $nsInfo;
		$this->contentNamespaces = $nsInfo->getContentNamespaces();
		if ( !$utilityFactory ) {
			$utilityFactory = MediaWikiServices::getInstance()->getService( 'MWStakeCommonUtilsFactory' );
		}
		$this->utilityFactory = $utilityFactory;

		if ( !$hookContainer ) {
			$hookContainer = MediaWikiServices::getInstance()->getHookContainer();
		}
		$this->hookContainer = $hookContainer;
	}

	/**
	 * @inheritDoc
	 */
	public function makeData( $params ) {
		$this->data = [];

		$query = $this->db->newSelectQueryBuilder()
			->tables( $this->getTableNames() )
			->fields( $this->getFields() )
			->conds( $this->makePreFilterConds( $params ) )
			->options( $this->makePreOptionConds( $params ) )
			->joinConds( $this->getJoinConds( $params ) )
			->caller( __METHOD__ );

		$this->hookContainer->run( 'MWStakeCommonWebAPIsTitleStoreQuery', [ $query, $params ] );

		$res = $query->fetchResultSet();

		if ( $params->getQuery() !== '' ) {
			$res = $this->rerank( $params->getQuery(), $res );
		}
		foreach ( $res as $row ) {
			$this->appendRowToData( $row );
		}

		return $this->data;
	}

	/**
	 * @param string $query
	 * @param ResultWrapper $res
	 * @return array
	 */
	protected function rerank( string $query, ResultWrapper $res ) {
		$query = mb_strtolower( str_replace( '_', ' ', $query ) );
		/**
		 * First determine the "main" field to match against
		 * - displaytitle if exists
		 * - subpage title if exists
		 * - non-prefixed title
		 *
		 * We are boosting results on these three criteria:
		 * - Exact match
		 * - Starts with query ( whatever the match field is )
		 * - Has query in match field
		 * - Has query in non-prefixed title
		 */
		$ranked = [];
		foreach ( $res as $row ) {
			$row->_score = 0.0;
			$title = $row->mti_title;
			$displayTitle = $row->mti_displaytitle;
			$leafTitle = $row->mti_leaf_title;
			$fieldToMatch = $displayTitle ?: $leafTitle ?: $title;
			$hasPrimaryMatch = true;

			if ( $fieldToMatch === $query ) {
				$row->_score = 4;
			} elseif ( mb_strpos( $fieldToMatch, $query ) === 0 ) {
				$row->_score = 3;
			} elseif ( mb_strpos( $fieldToMatch, $query ) !== false ) {
				$row->_score = 2;
			} elseif ( mb_strpos( $title, $query ) !== false ) {
				$hasPrimaryMatch = false;
				$row->_score = 1;
			} else {
				continue;
			}
			// Determine how much of the query is matched in title/displaytitle/leaftitle
			$lenMatchField = $hasPrimaryMatch ? mb_strlen( $fieldToMatch ) : mb_strlen( $title );
			$queryLen = mb_strlen( $query );
			$matchPercent = min( $queryLen / $lenMatchField, 1.0 );
			// Half the boost for match is base title
			$row->_score += $hasPrimaryMatch ? $matchPercent : $matchPercent / 2;
			if ( (int)$row->mti_namespace === NS_MAIN ) {
				// Slight boost NS_MAIN
				$row->_score += 0.1;
			}
			if ( $row->mti_wiki_id === WikiMap::getCurrentWikiId() ) {
				// 20% boost
				$row->_score += ( $row->_score * 0.2 );
			}
			$ranked[] = $row;
		}
		usort( $ranked, static function ( $a, $b ) {
			return $b->_score <=> $a->_score;
		} );

		return $ranked;
	}

	/**
	 * @param ReaderParams $params
	 *
	 * @return array
	 */
	protected function makePreFilterConds( ReaderParams $params ) {
		$filters = $params->getFilter();
		$query = $params->getQuery();
		$nsFilter = [];
		foreach ( $filters as $filter ) {
			if (
				in_array( $filter->getField(), [
					TitleRecord::PAGE_DBKEY, TitleRecord::PAGE_DISPLAY_TITLE, TitleRecord::PAGE_TITLE
				] )
			) {
				$filter->setApplied( true );
				if ( !$query && $filter->getComparison() === Filter::COMPARISON_CONTAINS ) {
					$query = $filter->getValue();
				}
			} elseif ( $filter->getField() === TitleRecord::PAGE_NAMESPACE ) {
				if ( !( $filter instanceof Filter\ListValue ) ) {
					$filter = new Filter\StringValue( [
						Filter::KEY_FIELD => TitleRecord::PAGE_NAMESPACE,
						Filter::KEY_VALUE => [ $filter->getValue() ],
						Filter::KEY_COMPARISON => 'in'
					] );
				}
				$nsFilter = array_merge( $nsFilter, $filter->getValue() );
				$filter->setApplied( true );
			} elseif ( $filter->getField() === TitleRecord::PAGE_NAMESPACE_TEXT && !$filter->isApplied() ) {
				$filterValue = $filter->getValue();

				if ( !is_array( $filterValue ) ) {
					$filterValue = [ $filterValue ];
				}

				foreach ( $filterValue as $value ) {
					$nsIndex = $this->language->getLocalNsIndex( $value );
					if ( !$nsIndex ) {
						$nsIndex = $this->nsInfo->getCanonicalIndex( strtolower( $value ) );
					}

					$filter->setApplied( true );

					if ( $nsIndex === false ) {
						continue;
					}

					$filter = new Filter\StringValue( [
						Filter::KEY_FIELD => TitleRecord::PAGE_NAMESPACE,
						Filter::KEY_VALUE => [ (string)$nsIndex ],
						Filter::KEY_COMPARISON => 'in'
					] );
				}

				$nsFilter = array_merge( $nsFilter, $filter->getValue() );
			} elseif ( $filter->getField() === TitleRecord::IS_CONTENT_PAGE ) {
				if ( $filter->getValue() ) {
					$nsFilter = array_merge( $nsFilter, $this->contentNamespaces );
				} elseif ( !empty( $this->contentNamespaces ) ) {
					$conds[] = 'mti_namespace NOT IN (' . $this->db->makeList( $this->contentNamespaces ) . ')';
				}
			} elseif ( $filter->getField() === TitleRecord::PAGE_CONTENT_MODEL ) {
				if ( !( $filter instanceof Filter\ListValue ) ) {
					$filter = new Filter\StringValue( [
						Filter::KEY_FIELD => 'mti_content_model',
						Filter::KEY_VALUE => [ $filter->getValue() ],
						Filter::KEY_COMPARISON => 'in'
					] );
				}
				$filter->setApplied( true );
				if ( !empty( $filter->getValue() ) ) {
					$conds[] = 'mti_content_model IN (' . $this->db->makeList( $filter->getValue() ) . ')';
				}
			} elseif ( $filter->getField() === 'sortkey' ) {
				$filter->setApplied( true );
				$conds['mti_first_letter'] = $filter->getValue();
			} else {
				parent::appendPreFilterCond( $conds, $filter );
			}
		}

		// Check for namespace text filter in query
		if ( $query !== '' ) {
			$colonPos = mb_strpos( $query, ':' );
			if ( $colonPos !== false ) {
				$queryParts = explode( ':', $query, 2 );
				$nsText = $queryParts[0] ?? '';
				$queryText = $query;
				$nsIndex = $this->language->getLocalNsIndex( $nsText );
				if ( $nsIndex !== false ) {
					if ( empty( $nsFilter ) || in_array( $nsIndex, $nsFilter ) ) {
						$nsFilter = [ $nsIndex ];
						$query = $queryParts[1] ?? $queryParts[0];
					}
				}
			}
			$conds[] = $this->processQuery( $query );
		}

		$restrictedNamespaces = $this->utilityFactory->getReadableNamespacesHelper()->getRestrictedNamespaces(
			RequestContext::getMain()->getUser()
		);

		if ( !empty( $nsFilter ) ) {
			$nsFilter = array_diff( $nsFilter, $restrictedNamespaces );
			if ( !empty( $nsFilter ) ) {
				$conds[] = 'mti_namespace IN (' . $this->db->makeList( $nsFilter ) . ')';
			}
		} elseif ( !empty( $restrictedNamespaces ) ) {
			$conds[] = 'mti_namespace NOT IN (' . $this->db->makeList( $restrictedNamespaces ) . ')';
		}

		$wikisToSearchIn = $this->getWikisToSearchIn();
		$filteredWikiIds = $this->getFilteredWikiIds( $filters );
		if ( $filteredWikiIds !== null ) {
			$wikisToSearchIn = array_values( array_intersect( $wikisToSearchIn, $filteredWikiIds ) );
		}
		if ( empty( $wikisToSearchIn ) ) {
			$conds[] = '1=0';
		} else {
			$conds['mti_wiki_id'] = $wikisToSearchIn;
		}

		return $conds;
	}

	/**
	 * @param Filter[] $filters
	 * @return string[]|null
	 */
	private function getFilteredWikiIds( array $filters ): ?array {
		$wikiIds = [];
		foreach ( $filters as $filter ) {
			if ( $filter->getField() !== TitleRecord::WIKI_ID ) {
				continue;
			}

			$filterValue = $filter->getValue();
			if ( !is_array( $filterValue ) ) {
				$filterValue = [ $filterValue ];
			}
			foreach ( $filterValue as $wikiId ) {
				if ( $wikiId === '_local' ) {
					$wikiId = WikiMap::getCurrentWikiId();
				}
				$wikiIds[] = (string)$wikiId;
			}
			$filter->setApplied( true );
		}

		if ( empty( $wikiIds ) ) {
			return null;
		}

		return array_values( array_unique( $wikiIds ) );
	}

	/**
	 * @param ReaderParams $params
	 * @return array
	 */
	protected function makePreOptionConds( ReaderParams $params ) {
		$options = parent::makePreOptionConds( $params );
		foreach ( $params->getSort() as $sort ) {
			if ( $sort->getProperty() === 'sortkey' ) {
				if ( !isset( $options['ORDER BY'] ) ) {
					$options['ORDER BY'] = "";
				} else {
					$options['ORDER BY'] .= ",";
				}
				$options['ORDER BY'] = 'mti_first_letter ' . $sort->getDirection();
			}
		}
		return $options;
	}

	/**
	 * @param string $query
	 * @return string
	 */
	protected function processQuery( string $query ) {
		$query = mb_strtolower( str_replace( '_', ' ', $query ) );
		$titleQuery = 'mti_title ' . $this->db->buildLike(
				$this->db->anyString(), $query, $this->db->anyString()
			);
		$displayTitleQuery = 'mti_displaytitle ' . $this->db->buildLike(
				$this->db->anyString(), $query, $this->db->anyString()
			);
		$leafQuery = 'mti_leaf_title ' . $this->db->buildLike(
				$this->db->anyString(), $query, $this->db->anyString()
			);
		return "($titleQuery OR $displayTitleQuery OR $leafQuery)";
	}

	/**
	 * Replace filters for page title with normalized field
	 *
	 * @param array &$conds
	 * @param Filter $filter
	 *
	 * @return void
	 */
	protected function appendPreFilterCond( &$conds, Filter $filter ) {
		if ( in_array( $filter->getField(), [ TitleRecord::PAGE_DBKEY, TitleRecord::PAGE_TITLE ] ) ) {
			$filter = new Filter\StringValue( [
				Filter::KEY_FIELD => 'mti_title',
				Filter::KEY_VALUE => mb_strtolower( str_replace( '_', ' ', $filter->getValue() ) ),
				Filter::KEY_COMPARISON => $filter->getComparison()
			] );
		}
		parent::appendPreFilterCond( $conds, $filter );
	}

	/**
	 * @inheritDoc
	 */
	protected function getFields() {
		return [
			'mti_page_id', 'mti_title', 'mti_displaytitle', 'mti_leaf_title', 'mti_namespace', 'mti_db_key',
			'mti_content_model', 'mti_page_lang', 'mti_first_letter', 'mti_wiki_id'
		];
	}

	/**
	 * @inheritDoc
	 */
	protected function skipPreFilter( Filter $filter ) {
		return in_array( $filter->getField(), [
			TitleRecord::PAGE_NAMESPACE, TitleRecord::PAGE_NAMESPACE_TEXT,
			TitleRecord::IS_CONTENT_PAGE, TitleRecord::WIKI_ID
		] );
	}

	/**
	 * @param \stdClass $row
	 *
	 * @return void
	 */
	protected function appendRowToData( \stdClass $row ) {
		$this->data[] = new TitleRecord( (object)[
			TitleRecord::PAGE_ID => (int)$row->mti_page_id,
			TitleRecord::PAGE_NAMESPACE => (int)$row->mti_namespace,
			TitleRecord::PAGE_DBKEY => $row->mti_db_key,
			TitleRecord::PAGE_CONTENT_MODEL => $row->mti_content_model,
			// B/C
			'content_model' => $row->mti_content_model,
			TitleRecord::IS_CONTENT_PAGE => in_array( $row->mti_namespace, $this->contentNamespaces ),
			TitleRecord::PAGE_EXISTS => true,
			TitleRecord::LEAF_TITLE => '',
			TitleRecord::BASE_TITLE => '',
			'_score' => $row->_score ?? 0,
			TitleRecord::SORTKEY => $row->mti_first_letter,
			TitleRecord::WIKI_ID => $row->mti_wiki_id,
		] );
	}

	/**
	 * @return string[]
	 */
	protected function getTableNames() {
		return [ 'mws_title_index' ];
	}

	/**
	 * @return array
	 */
	protected function getWikisToSearchIn(): array {
		return [ WikiMap::getCurrentWikiId() ];
	}
}
