<?php
wfLoadSkins( [
        'Vector',
] );

$farmExtensions = [
    'ArchiveWikiImport',
    'AbuseFilter',
    'AntiSpoof',
    'BetaFeatures',
    'CentralAuth',
    'GlobalAccountClosure',
    'CentralNotice',
    'CheckUser',
    'CFCachePurge',
    'CreateWiki',
    'CookieWarning',
    'ConfirmEdit',
    'ConfirmEdit/hCaptcha',
    'DataDump',
    'DiscordNotifications',
    'DiscordAuth',
    'DismissableSiteNotice',
    'Echo',
    //'EventBus',
    'EventLogging',
    //'EventStreamConfig',
    'GlobalBlocking',
    'GlobalCssJs',
    'GlobalPreferences',
    'GlobalContributions',
    //'GlobalNewFiles',
    // 'GlobalUserPage',
    'ImportDump', // RequestImport retains its existing installation path.
    'InterwikiDispatcher',
    //'IPInfo',
    //'LoginNotify',
    'ManageWiki',
    'MatomoAnalytics',
    // 'MirahezeMagic',
    //'MobileDetect',
    //'MultiPurge',
    'NativeSvgHandler',
    'OATHAuth',
    'OAuth',
    'ParserFunctions',
    //'ParserMigration',
    'QuickInstantCommons',
    'RemovePII',
    // 'ReportIncident',
    //'RottenLinks',
    'Scribunto',
    // 'SecureLinkFixer',
    'SkyWikiMagic',
    'SpamBlacklist',
    'DomainAgeFilter',
    // 'StopForumSpam',
    'TitleBlacklist',
    'TorBlock',
    'WikiDiscover',
    'WikiEditor',
    'cldr',
    'WikiOasisSafety',
];
if ((getenv('MW_FARM_RUNTIME') || getenv('MW_DOCKER'))) {
    foreach (['MW_CACHE_PURGE' => 'CFCachePurge', 'MW_NOTIFICATIONS' => 'DiscordNotifications', 'MW_ANALYTICS' => 'MatomoAnalytics'] as $flag => $extension) {
        if (getenv($flag) !== '1') { $farmExtensions = array_values(array_diff($farmExtensions, [$extension])); }
    }
}
if ((getenv('MW_FARM_RUNTIME') || getenv('MW_DOCKER')) && getenv('MW_SEARCH') === '1') { $farmExtensions = array_merge($farmExtensions, ['Elastica', 'CirrusSearch']); }
wfLoadExtensions($farmExtensions);

