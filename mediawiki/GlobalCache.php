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

// Temporary timing audit. Only active for five minutes after local operator opt-in.
$cwAuditFile = '/run/cloudwiki-php/cw-audit-71d8';
if ( PHP_SAPI === 'fpm-fcgi' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET'
    && str_starts_with( $_SERVER['REQUEST_URI'] ?? '', '/w/' )
    && !str_contains( $_SERVER['REQUEST_URI'], '?' )
    && is_file( $cwAuditFile ) && is_file( $cwAuditFile . '.start' ) && time() - filemtime( $cwAuditFile . '.start' ) < 300
    && filesize( $cwAuditFile ) < 4194304
) {
    $wgProfiler = [ 'class' => \MediaWiki\Profiler\ProfilerSectionOnly::class ];
    $cwAuditTimes = [];
    foreach ( [ 'SetupAfterCache', 'BeforeInitialize', 'MediaWikiPerformAction',
        'ArticleViewHeader', 'RejectParserCacheValue', 'OutputPageParserOutput',
        'BeforePageDisplay', 'SkinTemplateNavigation::Universal', 'SkinBuildSidebar',
        'SidebarBeforeOutput', 'AfterFinalPageOutput' ] as $cwAuditHook ) {
        $wgHooks[$cwAuditHook][] = static function ( $first = null ) use (
            $cwAuditHook, &$cwAuditTimes, $cwAuditFile
        ): void {
            $cwAuditTimes[$cwAuditHook] ??= round( ( microtime( true ) - $_SERVER['REQUEST_TIME_FLOAT'] ) * 1000, 3 );
            if ( $cwAuditHook !== 'AfterFinalPageOutput' || http_response_code() !== 200
                || !isset( $cwAuditTimes['ArticleViewHeader'], $cwAuditTimes['OutputPageParserOutput'] )
            ) {
                return;
            }
            try {
                $user = $first->getUser();
                if ( $user->isTemp() ) {
                    return;
                }
                $row = $cwAuditTimes + [ 'named' => (int)$user->isNamed(), 'queries' => 0, 'sql' => 0 ];
                foreach ( \MediaWiki\Profiler\Profiler::instance()->getFunctionStats() as $section ) {
                    if ( str_starts_with( $section['name'], 'role' ) ) {
                        $row['queries'] += $section['calls'];
                        $row['sql'] += $section['real'];
                    }
                }
                @file_put_contents( $cwAuditFile, json_encode( $row ) . "\n", FILE_APPEND | LOCK_EX );
            } catch ( \Throwable $ignored ) {
                // Diagnostics must never interrupt rendering.
            }
        };
    }
}
