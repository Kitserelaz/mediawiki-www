<?php

$wgMainCacheType = CACHE_MEMCACHED;
$wgMessageCacheType = CACHE_MEMCACHED;

$wgParserCacheType = CACHE_MEMCACHED;

// MediaWiki 1.47 uses the shared post-processing cache for Parsoid by default.
// Allow all namespaces to store eligible output after the normal read check.
$wgParserCacheFilterConfig['postproc-pcache']['default']['minCpuTime'] = 0;

// Section-link hooks can vary by login state even with the same skin and language.
$wgHooks['ParserOptionsDefaults'][] = static function (
	&$defaults, &$inCacheKey, &$lazyLoad, &$postprocOpts
): void {
	$defaults['cwReaderType'] = null;
	$inCacheKey['cwReaderType'] = true;
	$postprocOpts[] = 'cwReaderType';
	$lazyLoad['cwReaderType'] = static function ( $options ): string {
		$user = $options->getUserIdentity();
		if ( !$user->isRegistered() ) {
			return 'anon';
		}
		$utils = \MediaWiki\MediaWikiServices::getInstance()->getUserIdentityUtils();
		return $utils->isTemp( $user ) ? 'temp' : 'named';
	};
};

$wgLanguageConverterCacheType = CACHE_ACCEL;

$wgQueryCacheLimit = 5000;

// 15 days
$wgParserCacheExpireTime = 86400 * 15;

// 10 days
$wgDiscussionToolsTalkPageParserCacheExpiry = 86400 * 10;

// 3 days
$wgRevisionCacheExpiry = 86400 * 3;

// 1 day
$wgObjectCacheSessionExpiry = 86400;

// 7 days
$wgDLPMaxCacheTime = 604800;

$wgDLPQueryCacheTime = 120;
$wgDplSettings['queryCacheTime'] = 120;

$wgSearchSuggestCacheExpiry = 10800;

$wgEnableSidebarCache = true;

$wgUseLocalMessageCache = true;
$wgInvalidateCacheOnLocalSettingsChange = false;

$wgResourceLoaderUseObjectCacheForDeps = true;

$wgCdnMatchParameterOrder = false;

if ( PHP_SAPI === 'cli' ) {
	// APC not available in CLI mode
	$wgLanguageConverterCacheType = CACHE_NONE;
}

$wgObjectCaches[CACHE_DB] = [
	'class' => SqlBagOStuff::class,
	'loggroup' => 'SQLBagOStuff',
	'server' => [
		'type' => $wgDBtype,
		'host' => $wgDBserver,
		'user' => $wgDBuser,
		'password' => $wgDBpassword,
		// or whatever database you use for central data
		'dbname' => 'centralauth',
	]
];

$wgUseGzip = true;
$wgSessionCacheType = CACHE_DB;
