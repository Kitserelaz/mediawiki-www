<?php
namespace CloudWiki\DomainAgeFilter;

use MediaWiki\Api\ApiMessage;
use MediaWiki\Content\Content;
use MediaWiki\Context\IContextSource;
use MediaWiki\ExternalLinks\ExternalLinksLookup;
use MediaWiki\ExternalLinks\LinkFilter;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Status\Status;
use MediaWiki\User\User;
use Wikimedia\Assert\PreconditionException;

final class Hooks {
	public static function onEdit(
		IContextSource $context, Content $content, Status $status, $summary, User $user, $minoredit
	): bool {
		$services = MediaWikiServices::getInstance();
		$config = $services->getMainConfig();
		$policy = new Policy( $config );
		if ( !$policy->applies(
			$user->isRegistered() && $user->isEmailConfirmed(),
			$services->getPermissionManager()->userHasRight( $user, 'domainagefilter-bypass' )
		) ) {
			return true;
		}

		$page = $context->getWikiPage();
		try {
			$output = $page->getCurrentUpdate()->getParserOutputForMetaData();
		} catch ( PreconditionException | \LogicException ) {
			$output = $services->getContentRenderer()->getParserOutput(
				$content, $page->getTitle(), null, null, [ 'generate-html' => false ]
			);
		}
		$links = LinkFilter::getIndexedUrlsNonReversed( array_keys( $output->getExternalLinks() ) );
		if ( !$links ) {
			return true;
		}
		$previous = $page->getId() ? ExternalLinksLookup::getExtLinksForPage(
			$page->getId(), $services->getConnectionProvider(), __METHOD__
		) : [];
		$roots = defined( 'FARM_DOMAINS' ) && $config->get( 'DomainAgeFilterExcludeFarmDomains' )
			? array_merge( ...array_values( FARM_DOMAINS ) ) : [];
		$registry = new Registry(
			$services->getObjectCacheFactory()->getLocalClusterInstance(),
			microtime( true ) + $config->get( 'DomainAgeFilterLookupTimeout' )
		);
		$now = time();
		$activity = new Activity();
		$decision = $policy->check(
			$links, $previous, $roots,
			static fn ( $hosts ) => $config->get( 'DomainAgeFilterExcludeCustomDomains' )
				? self::activeHosts( $services, $hosts ) : [],
			static fn ( $domain ) => $activity->record( $domain, $registry->lookup( $domain ) ), $now
		);
		$logOnly = $config->get( 'DomainAgeFilterLogOnly' );
		if ( $config->get( 'DomainAgeFilterJournal' ) &&
			( !$decision || $config->get( 'DomainAgeFilterLogBlockedEdits' ) )
		) {
			$activity->publish( $decision, $logOnly, $now, $config->get( 'DBname' ),
				$config->get( 'DomainAgeFilterMinimumAgeDays' ) );
		}
		if ( !$decision ) {
			return true;
		}
		[ $reason, $host ] = $decision;
		if ( $config->get( 'DomainAgeFilterLogBlockedEdits' ) ) {
			LoggerFactory::getInstance( 'DomainAgeFilter' )->notice(
				'DomainAgeFilter {mode} {reason} for {domain}',
				[ 'mode' => $logOnly ? 'observe' : 'block', 'reason' => $reason, 'domain' => $host ]
			);
		}
		if ( $logOnly ) {
			return true;
		}
		$message = wfMessage( 'domainagefilter-' . $reason, $host );
		if ( $reason === 'young' ) {
			$message->numParams( $config->get( 'DomainAgeFilterMinimumAgeDays' ) );
		}
		$status->fatal( new ApiMessage( $message, 'domainagefilter' ) );
		return false;
	}

	private static function activeHosts( MediaWikiServices $services, array $hosts ): array {
		if ( getenv( 'MW_CUSTOM_DOMAINS_ROUTING' ) !== '1' ) {
			return [];
		}
		// Match the active route predicate in docker/mediawiki/custom-domain-lookup.php.
		$db = $services->get( 'CreateWikiDatabaseUtils' )->getGlobalPrimaryDB();
		return $db->newSelectQueryBuilder()
			->select( 'cdc_host' )->from( 'cw_custom_domain_claims' )
			->join( 'cw_wikis', null, 'wiki_dbname = cdc_wiki' )
			->where( [ 'cdc_host' => $hosts, 'cdc_active' => 1, 'wiki_deleted' => 0,
				"wiki_url = CONCAT('https://', cdc_host)" ] )
			->caller( __METHOD__ )->fetchFieldValues();
	}
}
