<?php
if (!defined('MEDIAWIKI')) {
        die('Not an entry point.');
}

$wgManageWikiCacheDirectory = $wgCreateWikiCacheDirectory;
require_once "$IP/FarmSiteConfiguration.php";
$wgManageWikiSiteConfiguration = new FarmManageWikiSiteConfiguration($wgConf);

$wgDomainAgeFilterEnabled = true;
$wgDomainAgeFilterJournal = getenv( 'MW_FARM_RUNTIME' ) === 'native';
$wgDomainAgeFilterMinimumAgeDays = 365;

// Share the self-service creation limit across the farm, including privileged accounts.
$wgRateLimits['createnewwiki'] = [
        'user-global' => [ 3, 86400 ],
        '&can-bypass' => false,
];

if ($wi->isExtensionActive('SocialProfile')) {
        require_once "$IP/extensions/SocialProfile/SocialProfile.php";

        #$wgSocialProfileFileBackend = 'miraheze-swift';
        if ($wi->isExtensionActive('UserWelcome')) {
                wfLoadExtension('SocialProfile/UserWelcome');
        }
}

if ($wi->isExtensionActive('chameleon')) {
        wfLoadExtension('Bootstrap');
}

if ($wi->isExtensionActive('CirrusSearch')) {
    wfLoadExtension('Elastica');
    $wgCirrusSearchServers = ['localhost'];
    $wgSearchType = 'CirrusSearch';  

}

if ($wi->isExtensionActive('EasyTimeline')) {
	$wgTimelineFontDirectory = "/usr/share/fonts/truetype/freefont";
}

if ( $wi->isAnyOfExtensionsActive( 'SimpleBlogPage', 'StandardDialogs', 'EnhancedUpload' ) ) {
        wfLoadExtension( 'OOJSPlus' );
}

if ( $wi->isExtensionActive( 'GrowthExperiments' ) ) {
        wfLoadExtension( 'CommunityConfiguration' );
}

// UniversalLanguageSelector (2026-02-25) still reads VectorLanguageInMainMenu,
// which was removed from Vector >= 1.45.
$wgVectorLanguageInMainMenu ??= [
        'logged_in' => false,
        'logged_out' => false,
];

$wgGlobalPreferencesDB = "centralauth";
$wgJobTypeConf['default'] = [
    'class'          => 'JobQueueRedis',
    'redisServer'    => '127.0.0.1:6379',
    'redisConfig'    => [],
    'daemonized'     => true
 ];

$wgCaptchaClass = MediaWiki\Extension\ConfirmEdit\hCaptcha\HCaptcha::class;
// wgHCaptchaSiteKey is supplied by PrivateSettings.php.
// wgHCaptchaSecretKey is supplied by PrivateSettings.php.

$articlePath = str_replace( '$1', '', $wgArticlePath );
$wgDiscordNotificationWikiUrl = $wi->server . $articlePath;
$wgDiscordNotificationWikiUrlEnding = '';
$wgDiscordNotificationWikiUrlEndingDeleteArticle = '?action=delete';
$wgDiscordNotificationWikiUrlEndingDiff = '?diff=prev&oldid=';
$wgDiscordNotificationWikiUrlEndingEditArticle = '?action=edit';
$wgDiscordNotificationWikiUrlEndingHistory = '?action=history';
$wgDiscordNotificationWikiUrlEndingUserRights = 'Special:UserRights?user=';

// The Nozomi edge rule only admits anonymous, query-free /w/ requests. Bound
// the lifetime at the origin and reject aliases that a canonical URL purge misses.
if ( function_exists( 'farmNozomiArticleHost' ) && farmNozomiArticleHost( $_SERVER['HTTP_HOST'] ?? '' )
    && str_starts_with( $_SERVER['REQUEST_URI'] ?? '', '/w/' )
) {
    if ( PHP_SAPI === 'fpm-fcgi' && ( $_SERVER['REQUEST_METHOD'] ?? '' ) === 'GET'
        && !isset( $_SERVER['HTTP_AUTHORIZATION'] ) && !str_contains( $_SERVER['REQUEST_URI'], '?' )
        && file_exists( '/run/cloudwiki-render/assemble.sock' )
    ) {
        require_once __DIR__ . '/CitizenAssembly.php';
        CloudWikiCitizenAssembly::register( $wgHooks, (bool)$cwPrivate );
    }
    $wgHooks['BeforePageDisplay'][] = static function ( $out ) use ( $cwPrivate, $wgDBname ): void {
        $title = $out->getTitle();
        $request = $out->getRequest();
        $config = $out->getConfig();
        if ( $cwPrivate || http_response_code() !== 200 || !$out->isArticle() || !$title->isContentPage()
            || !$out->getUser()->isAnon() || $request->getMethod() !== 'GET'
            || isset( $_SERVER['HTTP_COOKIE'] ) || isset( $_SERVER['HTTP_AUTHORIZATION'] )
            || ( $_SERVER['REQUEST_URI'] ?? '' ) !== '/w/' . $title->getPrefixedURL()
            || !class_exists( \MediaWiki\Extension\CFCachePurge\CachePurger::class )
            || !\MediaWiki\Extension\CFCachePurge\CachePurger::fromConfig( $config )
            || !farmNozomiPublicArticle( $_SERVER['HTTP_HOST'], $wgDBname )
        ) {
            $out->lowerCdnMaxage( 0 );
            return;
        }
        if ( class_exists( CloudWikiCitizenAssembly::class, false ) ) {
            CloudWikiCitizenAssembly::allowPublic( $out );
        }
        $out->lowerCdnMaxage( 15 * 60 );
    };
}

if ( !$cwPrivate ) {
        // Public wikis only. Private wikis must never be edge-cached.
        // Matches MediaWiki's default; edits rely on purge-on-save to stay fresh.
        $wgUseCdn = true;
        $wgCdnMaxAge = 18000;

        // ResourceLoader sets both max-age and s-maxage from these values.
        // Versioned URLs carry a content hash, so they may cache for 30 days.
        // Unversioned ones are shared entrypoints (startup module, site CSS/JS),
        // where the 5 minute default is shorter than needed at the edge.
        $wgResourceLoaderMaxage = [
                'versioned' => 30 * 24 * 60 * 60,
                'unversioned' => 18000,
        ];

        $wgDiscordIncomingWebhookUrl = $wmgGlobalDiscordWebhookUrl ?? '';
        if ( $wgDiscordIncomingWebhookUrl === '' ) {
                $wgDiscordIncomingWebhookUrl = function_exists( 'farmEnv' )
                        ? farmEnv( 'MW_DISCORD_WEBHOOK', '' )
                        : ( getenv( 'MW_DISCORD_WEBHOOK' ) ?: '' );
        }
}

$wgDiscordNotificationIncludeAutocreatedUsers = true;
$wgDiscordNotificationEnabledActions = [
        'AddedArticle' => true,
        'EditedArticle' => true,
        'MovedArticle' => true,
        'ProtectedArticle' => true,
        'RemovedArticle' => true,
        'UnremovedArticle' => true,
        'AfterImportPage' => true,
        'FileUpload' => true,
        'BlockedUser' => true,
        'NewUser' => true,
        'UserGroupsChanged' => true,
        'ModerationPending' => true,
];
$wgDiscordEnableExperimentalCVTFeatures = true;
$wgDiscordExperimentalWebhook = $wgDiscordIncomingWebhookUrl;
$wgDiscordExperimentalCVTSendAllIPEdits = true;
$wgDiscordExperimentalCVTSendAllNewUsers = true;
$wgDiscordExperimentalCVTSendAllUserBlocks = true;

require_once __DIR__ . '/FarmPermissionPolicy.php';
// CentralNotice assigns its admin group dynamically after manifest loading.
$wgCentralNoticeAdminGroup = false;
FarmPermissionPolicy::apply(
	$wgGroupPermissions,
	$wgManageWikiPermissionsDisallowedGroups,
	$wgManageWikiPermissionsAdditionalRights
);
foreach ( [ 'wgAddGroups', 'wgRemoveGroups', 'wgGroupsAddToSelf', 'wgGroupsRemoveFromSelf' ] as $matrixName ) {
	$GLOBALS[$matrixName] = FarmPermissionPolicy::filterAssignments(
		$GLOBALS[$matrixName] ?? [], $wgManageWikiPermissionsDisallowedGroups
	);
}
unset( $matrixName );

if ($cwClosed) {
        // Closure restrictions must not replace farm-wide revocations.
        $wgRevokePermissions['*'] = array_replace( $wgRevokePermissions['*'] ?? [], [
                'block' => true,
                'createaccount' => true,
                'delete' => true,
                'edit' => true,
                'protect' => true,
                'import' => true,
                'upload' => true,
                'undelete' => true,
        ] );

        if ($wi->isExtensionActive('Comments')) {
                $wgRevokePermissions['*']['comment'] = true;
        }
}

$wgDataDumpDirectory = '/var/www/dumps/';

$wgDataDump = [
        'xml' => [
                'file_ending' => '.xml.gz',
                'useBackendTempStore' => true,
                'generate' => [
                        'type' => 'mwscript',
                        'script' => "$IP/maintenance/dumpBackup.php",
                        'options' => [
                                '--full',
                                '--logs',
                                '--uploads',
                                '--output',
                                'gzip:/tmp/${filename}',
                        ],
                        'arguments' => [
                                '--namespaces'
                        ],
                ],
                'limit' => 1,
                'permissions' => [
                        'view' => 'view-dump',
                        'generate' => 'generate-dump',
                        'delete' => 'delete-dump',
                ],
                'htmlform' => [
                        'name' => 'namespaceselect',
                        'type' => 'namespaceselect',
                        'exists' => true,
                        'noArgsValue' => 'all',
                        'hide-if' => ['!==', 'generatedumptype', 'xml'],
                        'label-message' => 'datadump-namespaceselect-label'
                ],
        ],
        'zip' => [
                'file_ending' => '.zip',
                'generate' => [
                        'type' => 'script',
                        'script' => '/usr/bin/zip',
                        'options' => [
                                '-r',
                                "{$wgDataDumpDirectory}" . '${filename}',
                                ($cwPrivate ? "/var/www/images/{$wgDBname}" : "$IP/images/{$wgDBname}"),  // 条件による切り替え
                        ],
                ],
                'limit' => 1,
                'permissions' => [
                        'view' => 'view-dump',
                        'generate' => 'generate-dump',
                        'delete' => 'delete-dump',
                ],
        ],

        /*'managewiki_backup' => [
                'file_ending' => '.json',
                'generate' => [
                        'type' => 'mwscript',
                        'script' => "$IP/extensions/WikiOasisMagic/maintenance/generateManageWikiBackup.php",
                        'options' => [
                                '--filename',
                                '${filename}'
                        ],
                ],
                'limit' => 1,
                'permissions' => [
                        'view' => 'view-dump',
                        'generate' => 'generate-dump',
                        'delete' => 'delete-dump',
                ],
        ],*/
];

// $wgLogos
$wgLogos = [
        '1x' => $wgLogo,
];

$wgApexLogo = [
        '1x' => $wgLogos['1x'],
        '2x' => $wgLogos['1x'],
];

if ( $wgIcon ) {
        $wgLogos['icon'] = $wgIcon;
} elseif ( function_exists( 'farmUsesStockBranding' ) && farmUsesStockBranding()
        && $wgLogo === farmDefaultLogo()
) {
        $wgLogos['icon'] = '/resources/assets/mediawiki_compact.svg';
}

if ( $wgWordmark ) {
        $wgLogos['wordmark'] = [
                'src' => $wgWordmark,
                'width' => $wgWordmarkWidth,
                'height' => $wgWordmarkHeight,
        ];
}

$wgRightsIcon = '/resources/assets/licenses/cc-by-sa.png';
$wgRightsText = 'Creative Commons Attribution Share Alike';
$wgRightsUrl = 'https://creativecommons.org/licenses/by-sa/4.0/';

/**
 * Override values from ManageWiki.
 * If set in LocalSettings.php, this will be overridden
 * by wiki values there, due to caching forcing SiteConfiguration
 * values to be absolute overrides. This is however how licensing should
 * be forced. LocalSettings.php values should take priority, which they do.
 */
switch ($wmgWikiLicense) {
        case 'arr':
                $wgRightsIcon = 'https://static.miraheze.org/commonswiki/6/67/License_icon-copyright-88x31.svg';
                $wgRightsText = 'All Rights Reserved';
                $wgRightsUrl = false;
                break;
        case 'cc-by':
                $wgRightsIcon = '/resources/assets/licenses/cc-by.png';
                $wgRightsText = 'Creative Commons Attribution 4.0 International (CC BY 4.0)';
                $wgRightsUrl = 'https://creativecommons.org/licenses/by/4.0';
                break;
        case 'cc-by-nc':
                $wgRightsIcon = 'https://mirrors.creativecommons.org/presskit/buttons/88x31/png/by-nc.png';
                $wgRightsText = 'Creative Commons Attribution-NonCommercial 4.0 International (CC BY-NC 4.0)';
                $wgRightsUrl = 'https://creativecommons.org/licenses/by-nc/4.0/';
                break;
        case 'cc-by-nd':
                $wgRightsIcon = 'https://mirrors.creativecommons.org/presskit/buttons/88x31/png/by-nd.png';
                $wgRightsText = 'Creative Commons Attribution-NoDerivatives 4.0 International (CC BY-ND 4.0)';
                $wgRightsUrl = 'https://creativecommons.org/licenses/by-nd/4.0/';
                break;
        case 'cc-by-sa':
                $wgRightsIcon = '/resources/assets/licenses/cc-by-sa.png';
                $wgRightsText = 'Creative Commons Attribution-ShareAlike 4.0 International (CC BY-SA 4.0)';
                $wgRightsUrl = 'https://creativecommons.org/licenses/by-sa/4.0/';
                break;
        case 'cc-by-sa-2-0-kr':
                $wgRightsIcon = '/resources/assets/licenses/cc-by-sa.png';
                $wgRightsText = 'Creative Commons BY-SA 2.0 Korea';
                $wgRightsUrl = 'https://creativecommons.org/licenses/by-sa/2.0/kr';
                break;
        case 'cc-by-sa-nc':
                $wgRightsIcon = '/resources/assets/licenses/cc-by-nc-sa.png';
                $wgRightsText = 'Creative Commons Attribution-NonCommercial-ShareAlike 4.0 International (CC BY-NC-SA 4.0)';
                $wgRightsUrl = 'https://creativecommons.org/licenses/by-nc-sa/4.0/';
                break;
        case 'cc-by-nc-nd':
                $wgRightsIcon = 'https://mirrors.creativecommons.org/presskit/buttons/88x31/png/by-nc-nd.png';
                $wgRightsText = 'Creative Commons Attribution-NonCommercial-NoDerivatives 4.0 International (CC BY-NC-ND 4.0)';
                $wgRightsUrl = 'https://creativecommons.org/licenses/by-nc-nd/4.0/';
                break;
        case 'cc-pd':
                $wgRightsIcon = '/resources/assets/licenses/cc-0.png';
                $wgRightsText = 'CC0 Public Domain';
                $wgRightsUrl = 'https://creativecommons.org/publicdomain/zero/1.0/';
                break;
        case 'gpl-v3':
                $wgRightsIcon = 'https://www.gnu.org/graphics/gplv3-or-later.png';
                $wgRightsText = 'GPLv3';
                $wgRightsUrl = 'https://www.gnu.org/licenses/gpl-3.0-standalone.html';
                break;
        case 'gfdl':
                $wgRightsIcon = 'https://www.gnu.org/graphics/gfdl-logo-tiny.png';
                $wgRightsText = 'GNU Free Document License 1.3';
                $wgRightsUrl = 'https://www.gnu.org/licenses/fdl-1.3.en.html';
                break;
        case 'empty':
                $wgRightsIcon = '';
                $wgRightsText = '';
                $wgRightsUrl = false;
                break;
}

// Honor explicit farm license overrides before building the copyright badge.
$configuredRightsIcon = $wgConf->get( 'wgRightsIcon', $wi->dbname );
if ( $configuredRightsIcon ) {
        $wgRightsIcon = $configuredRightsIcon;
        $wgRightsUrl = $wgConf->get( 'wgRightsUrl', $wi->dbname ) ?? $wgRightsUrl;
        $wgRightsText = $wgConf->get( 'wgRightsText', $wi->dbname ) ?? $wgRightsText;
}
if ( $wgRightsIcon ) {
        $wgFooterIcons['copyright']['copyright'] = [
                'url' => $wgRightsUrl,
                'src' => $wgRightsIcon,
                'alt' => $wgRightsText,
        ];
}


/* CentralAuth */

// Only allow users with global accounts to login
$wgCentralAuthStrict = true;
$wgCentralAuthEnableSul3 = true;

$wgPasswordResetRoutes = [
        'username' => true,
        'email' => true,
];

$wgCentralAuthAutoLoginWikis = $wmgCentralAuthAutoLoginWikis;

if ( isset( $wgAuthManagerAutoConfig['primaryauth'][LocalPasswordPrimaryAuthenticationProvider::class] ) ) {
        $wgAuthManagerAutoConfig['primaryauth'][LocalPasswordPrimaryAuthenticationProvider::class]['args'][0]['loginOnly'] = true;
}

$wgPasswordConfig['null'] = [ 'class' => InvalidPassword::class ];

$wgLoginNotifyUseCentralId = true;
$wgOATHPasswordlessLogin = true;
$wgWebAuthnNewCredsDisabled = true;
$wgCentralAuthSharedDomainCallback = static fn ( $dbname ) =>
        "https://{$wi->getSharedDomain()}/" . ( function_exists( 'farmWikiAuthSegment' ) ? farmWikiAuthSegment( $dbname ) : $dbname );

$farmLoginHost = function_exists( 'farmWikiHost' ) ? farmWikiHost( 'login' ) : 'login.cloudwiki.us';
if ( ( $_SERVER['HTTP_HOST'] ?? '' ) === $farmLoginHost ) {
        $wgCentralAuthEnableSul3 = false;
        $wgCentralAuthLoginWiki = $wgDBname;

        $wgCentralAuthCookieDomain = '';
        $wgCookiePrefix = 'login';
        $wgSessionName = 'authSession';
        $wgWebAuthnNewCredsDisabled = false;

        $wgCheckUserClientHintsEnabled = true;
        $wgCheckUserAlwaysSetClientHintHeaders = true;
}
