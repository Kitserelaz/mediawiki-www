<?php

use MediaWiki\Extension\AbuseFilter\AbuseFilterServices;
use MediaWiki\Extension\AbuseFilter\Filter\MutableFilter;
use MediaWiki\Extension\AbuseFilter\Variables\VariableHolder;
use MediaWiki\MainConfigNames;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\Permissions\UltimateAuthority;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IDBAccessObject;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__ ) ) . '/maintenance/Maintenance.php';

class CreateIncidentAbuseFilters extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Install or enforce the CloudWiki vandalism incident filters.' );
		$this->addOption( 'apply', 'Save changes after validation. The default is a dry run.' );
		$this->addOption( 'enforce', 'Disallow matching edits. Without this option, create missing filters in log-only mode.' );
		$this->addOption( 'shadow-repeated-abuse', 'Install only the private log-only evasion checks for repeated abuse.' );
		$this->addOption( 'detoxify', 'Install only the private Detoxify unbiased-small rule.' );
		$this->addOption( 'warn', 'Warn on matching edits. Use with --detoxify.' );
		$this->requireExtension( 'Abuse Filter' );
	}

	public function execute() {
		$config = $this->getConfig();
		if ( $config->get( MainConfigNames::DBname ) !== 'metawiki' || !$config->get( 'AbuseFilterIsCentral' ) ) {
			$this->fatalError( 'Run this script on the central AbuseFilter wiki with --wiki=metawiki.' );
		}
		$shadow = $this->hasOption( 'shadow-repeated-abuse' );
		$detoxify = $this->hasOption( 'detoxify' );
		$enforce = $this->hasOption( 'enforce' );
		$warn = $this->hasOption( 'warn' );
		if ( $shadow && ( $detoxify || $enforce ) ) {
			$this->fatalError( 'The repeated-abuse evasion checks must run separately in log-only mode.' );
		}
		if ( $warn && ( !$detoxify || $enforce ) ) {
			$this->fatalError( 'Use --warn with --detoxify and without --enforce.' );
		}

		$scope = 'action === "edit" & equals_to_any(wiki_name, "metawiki", "loginwiki", "testwiki")';
		$replacement = <<<'RULE'
new_size >= 500 &
rcount("(?i)(?:fuck[[:blank:]]+cloudwiki|rape[[:blank:]]+[a-z]{3,25})", added_lines) >= 3
RULE;
		$address = <<<'RULE'
equals_to_any(page_namespace, 2, 3) &
added_lines irlike "(?:^|[^0-9])[0-9]{1,6}[[:blank:]]+(?:[a-z][a-z'-]*[[:blank:]]+){1,6}(?:street|st|avenue|ave|road|rd|lane|ln|drive|dr|court|ct|way|boulevard|blvd|place|pl)[.]?[[:space:],]+(?:[a-z][a-z'-]*[[:blank:],]+){1,5}[0-9]{5}(?:-[0-9]{4})?(?:[^0-9]|$)"
RULE;

		$definitions = [
			[
				'repeated-abuse', 'Repeated abusive page content', $replacement,
				[ 'page_namespace' => NS_MAIN, 'added_lines' => [ str_repeat( 'FUCK CLOUDWIKI ', 100 ) ] ],
			],
			[
				'address-posting', 'Possible address posting on a user page', $address,
				[ 'page_namespace' => NS_USER_TALK, 'added_lines' => [ '42 Example Lane', 'Exampletown, 00000' ] ],
			],
		];
		if ( $shadow ) {
			$definitions = $this->getRepeatedAbuseShadowDefinitions();
		} elseif ( $detoxify ) {
			$definitions = [ [
				'detoxify-unbiased-small', 'High Detoxify toxicity score', <<<'RULE'
new_content_model === "wikitext" &
!("bot" in user_groups) &
int(cloudwiki_detoxify_score) >= 900
RULE,
				[ 'new_content_model' => 'wikitext', 'user_groups' => [ '*' ], 'cloudwiki_detoxify_score' => '950' ],
				[
					[ [ 'cloudwiki_detoxify_score' => null ], false ],
					[ [ 'cloudwiki_detoxify_score' => '899' ], false ],
					[ [ 'user_groups' => [ 'bot' ] ], false ],
					[ [ 'new_content_model' => 'javascript' ], false ],
				],
			] ];
		}

		$original = MutableFilter::newDefault();
		$filters = [];
		foreach ( $definitions as $definition ) {
			[ $key, $name, $condition, $example ] = $definition;
			$filter = clone $original;
			$filter->setName( $name );
			$filter->setComments( "CloudWiki incident filter: $key" );
			$previousRules = "$scope &\n$condition";
			$confirmationCheck = $key === 'address-posting' ? '!("autoconfirmed" in user_rights) &' . "\n" : '';
			$filter->setRules( "$scope &\n$confirmationCheck$condition" );
			$filter->setGroup( 'default' );
			$filter->setGlobal( true );
			$filter->setHidden( true );
			$filter->setActions( [] );
			$this->validateFilter( $filter, $example, $key === 'address-posting', $definition[4] ?? [] );
			$filters[] = [ $filter, $previousRules ];
		}

		if ( !$this->hasOption( 'apply' ) ) {
			$this->output( "Dry run passed. No filters saved.\n" );
			return;
		}

		$dbw = $this->getPrimaryDB();
		$lock = $dbw->getScopedLockAndFlush( 'cloudwiki-incident-abusefilters', __METHOD__, 5 );
		if ( !$lock ) {
			$this->fatalError( 'Another filter installation is in progress.' );
		}

		$warning = [ 'warn' => [ 'abusefilter-warning' ] ];
		$disallow = [ 'disallow' => [ 'abusefilter-disallowed' ] ];
		$actions = match ( true ) {
			$warn => $warning,
			$enforce => $disallow,
			default => [],
		};
		$knownActions = $detoxify ? [ [], $warning, $disallow ] : [ [], $actions ];
		$changes = [];
		foreach ( $filters as [ $filter, $previousRules ] ) {
			$existing = $dbw->newSelectQueryBuilder()
				->select( 'af_id' )
				->from( 'abuse_filter' )
				->where( $dbw->orExpr( [
					'af_comments' => $filter->getComments(),
					'af_public_comments' => $filter->getName(),
				] ) )
				->caller( __METHOD__ )
				->fetchField();
			if ( $existing !== false && !$actions ) {
				$this->output( "Filter $existing already exists.\n" );
				continue;
			}

			$current = $original;
			if ( $existing !== false ) {
				$current = AbuseFilterServices::getFilterLookup()
					->getFilter( (int)$existing, false, IDBAccessObject::READ_LATEST );
				if ( $current->getComments() !== $filter->getComments() || !$current->isGlobal()
					|| !$current->isEnabled() || $current->isDeleted() || !$current->isHidden()
					|| !in_array( $current->getRules(), [ $previousRules, $filter->getRules() ], true )
					|| !in_array( $current->getActions(), $knownActions, true )
				) {
					$this->fatalError( "Filter $existing has changed. Review it before enforcing." );
				}
				$updated = MutableFilter::newFromParentFilter( $current );
				$updated->setRules( $filter->getRules() );
				$filter = $updated;
			}

			$filter->setActions( $actions );
			$changes[] = [ $filter, $current ];
		}

		if ( !$changes ) {
			return;
		}
		$user = User::newSystemUser( User::MAINTENANCE_SCRIPT_USER );
		if ( !$user ) {
			$this->fatalError( 'Could not load the maintenance system user.' );
		}
		$performer = new UltimateAuthority( $user );
		$store = AbuseFilterServices::getFilterStore();
		foreach ( $changes as [ $filter, $current ] ) {
			$currentId = $current->getID();
			$status = $store->saveFilter( $performer, $currentId, $filter, $current );
			if ( !$status->isGood() ) {
				$this->fatalError( $status->getMessage()->text() );
			}
			if ( $status->getValue() === false ) {
				$this->output( "Filter $currentId already has the requested rule and action.\n" );
				continue;
			}
			[ $filterId ] = $status->getValue();
			$this->commitTransactionRound( __METHOD__ );
			$verb = $currentId === null ? 'Created' : 'Updated';
			$this->output( "$verb filter $filterId: {$filter->getName()}\n" );
		}
	}

	private function getRepeatedAbuseShadowDefinitions(): array {
		$normalized = <<<'RULE'
new_content_model === "wikitext" &
(
	markup := "(?is)<!--[^>]*?-->|</?(?:span|b|i|strong|em|small|big)(?:[[:space:]][^<>]*)?>|&(?:nbsp|shy|zwj|zwnj|ZeroWidthSpace);";
	signature := norm("fuck cloudwiki");
	new_count := count(signature, norm(str_replace_regexp(new_wikitext, markup, "")));
	new_count >= 3 &
	new_count > count(signature, norm(str_replace_regexp(old_wikitext, markup, "")))
)
RULE;
		$density = <<<'RULE'
new_content_model === "wikitext" &
(
	phrase := "(?:^|(?<=[^A-Z]))(?:FUCK[[:space:]]+CLOUDWIKI|(?:RAPE|KILL)[[:space:]]+[A-Z]{3,25})(?=[^A-Z]|$)";
	added := ccnorm(string(added_lines));
	rcount(phrase, added) >= 3 &
	2 * (length(added) - length(str_replace_regexp(added, phrase, ""))) >= length(added)
)
RULE;

		$repeat = str_repeat( 'FUCK CLOUDWIKI ', 3 );
		$twoRepeats = str_repeat( 'FUCK CLOUDWIKI ', 2 );
		$obfuscated = str_repeat( "F.u<!-- formatting note -->c.k Cl<span>о</span>ud\u{200B}Wiki ", 3 );
		$broader = str_repeat( 'KILL EVERYONE ', 3 );

		return [
			[
				'normalized-repeated-abuse', 'Repeated abuse after text normalization', $normalized,
				[
					'new_content_model' => 'wikitext', 'old_wikitext' => '',
					'new_wikitext' => $obfuscated, 'new_size' => strlen( $obfuscated ),
				],
				[
					[ [ 'new_wikitext' => $repeat, 'new_size' => strlen( $repeat ) ], true ],
					[ [ 'old_wikitext' => $twoRepeats, 'new_wikitext' => $repeat,
						'added_lines' => [ 'FUCK CLOUDWIKI' ] ], true ],
					[ [ 'old_wikitext' => $repeat, 'new_wikitext' => $twoRepeats ], false ],
					[ [ 'old_wikitext' => $repeat, 'new_wikitext' => $repeat . 'Cleanup note' ], false ],
					[ [ 'new_wikitext' => 'The report quoted "FUCK CLOUDWIKI" once.' ], false ],
					[ [ 'new_content_model' => 'javascript' ], false ],
				],
			],
			[
				'repeated-abuse-density', 'Dense repeated abusive text', $density,
				[ 'new_content_model' => 'wikitext', 'added_lines' => [ $broader ] ],
				[
					[ [ 'added_lines' => [ str_repeat( 'Example explanatory text. ', 15 ) . $broader ] ], false ],
					[ [ 'added_lines' => [ 'The report quoted "KILL EVERYONE" once.' ] ], false ],
				],
			],
		];
	}

	private function validateFilter(
		MutableFilter $filter, array $example, bool $exemptAutoconfirmed, array $extraCases
	): void {
		$status = AbuseFilterServices::getFilterValidator()->checkValidSyntax( $filter );
		if ( !$status->isGood() ) {
			$this->fatalError( $status->getMessage()->text() );
		}

		$factory = AbuseFilterServices::getRuleCheckerFactory();
		$example += [ 'action' => 'edit', 'new_size' => 2000, 'user_rights' => [ 'edit' ] ];
		$cases = [
			[ [ 'wiki_name' => 'metawiki' ], true ],
			[ [ 'wiki_name' => 'loginwiki' ], true ],
			[ [ 'wiki_name' => 'testwiki' ], true ],
			[ [ 'wiki_name' => 'anotherwiki' ], false ],
			[ [ 'wiki_name' => 'metawiki', 'added_lines' => [ 'Ordinary wiki edit.' ], 'cloudwiki_detoxify_score' => '5',
				'new_wikitext' => 'Ordinary wiki edit.' ], false ],
			[ [ 'wiki_name' => 'metawiki', 'user_rights' => [ 'edit', 'autoconfirmed' ] ], !$exemptAutoconfirmed ],
		];
		foreach ( array_merge( $cases, $extraCases ) as $index => [ $overrides, $expected ] ) {
			$variables = VariableHolder::newFromArray( $overrides + $example + [ 'wiki_name' => 'metawiki' ] );
			$result = $factory->newRuleChecker( $variables )->checkConditions( $filter->getRules() );
			if ( !$result->isValid() || $result->getResult() !== $expected ) {
				$this->fatalError( "Example " . ( $index + 1 ) . " failed for {$filter->getName()}." );
			}
		}
		$this->output( "Validated {$filter->getName()} on all three target wikis.\n" );
	}
}

$maintClass = CreateIncidentAbuseFilters::class;
require_once RUN_MAINTENANCE_IF_MAIN;
