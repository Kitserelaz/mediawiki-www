<?php

use MediaWiki\Extension\CFCachePurge\CachePurger;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\MediaWikiServices;

function farmStartupKey(array $modules): string {
    return substr(hash('sha256', implode('|', $modules)), 0, 16);
}

function farmQueueExtensionPurge($dbw, string $database): void {
    if (getenv('MW_FARM_RUNTIME') !== 'native' || getenv('MW_CACHE_PURGE') !== '1') {
        return;
    }
    DeferredUpdates::addCallableUpdate(static function () use ($database): void {
        try {
            $db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase('virtual-createwiki');
            $url = $db->newSelectQueryBuilder()->select('wiki_url')->from('cw_wikis')
                ->where(['wiki_dbname' => $database, 'wiki_deleted' => 0])
                ->caller(__METHOD__)->fetchField();
            if (is_string($url)) {
                farmNozomiInvalidateRegistryChange($db, $url);
            }
        } catch (Throwable $e) {
            error_log("Nozomi extension cache purge failed for $database");
        }
    }, DeferredUpdates::POSTSEND, $dbw);
}

function farmNozomiArticleHost(string $host): bool {
    return preg_match('/^[a-z0-9][a-z0-9-]{0,62}\.nozomi\.wiki$/D', $host) === 1
        && !in_array(explode('.', $host, 2)[0], [
            'admin', 'analytics', 'auth', 'code', 'count', 'counter', 'custom-domains',
            'diff', 'fallback', 'grafana', 'login', 'www',
        ], true);
}

function farmNozomiPurgeCredentials(): array {
    if (getenv('MW_FARM_RUNTIME') !== 'native' || getenv('MW_CACHE_PURGE') !== '1'
        || farmWikiDomain() !== 'nozomi.wiki'
    ) {
        return ['', ''];
    }
    $file = rtrim(farmEnv('MW_SECRETS_DIRECTORY', '/etc/cloudwiki/secrets'), '/')
        . '/nozomi-cache-purge-token';
    $token = is_readable($file) ? trim((string)file_get_contents($file)) : '';
    return $token !== '' && !preg_match('/\s/', $token)
        ? ['9321a6c537ad8e058a02aa2e9f1c3fdd', $token] : ['', ''];
}

// Recheck the authoritative registry on cache fills, independent of the local wiki metadata.
function farmNozomiPublicArticle(string $host, string $database): bool {
    try {
        $db = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase('virtual-createwiki');
        $url = $db->newSelectQueryBuilder()->select('wiki_url')->from('cw_wikis')
            ->where(['wiki_dbname' => $database, 'wiki_private' => 0, 'wiki_deleted' => 0])
            ->caller(__METHOD__)->fetchField();
        return is_string($url) && rtrim($url, '/') === 'https://' . $host;
    } catch (Throwable $e) {
        error_log('Nozomi cache eligibility lookup failed');
        return false;
    }
}

function farmRefreshAnubisVector22Hosts($db): void {
    $target = '/var/lib/cloudwiki-drop/vector22-hosts.txt';
    $dir = dirname($target);
    if (!is_dir($dir) || (!is_writable($dir) && !is_writable($target))) {
        return;
    }
    try {
        $res = $db->newSelectQueryBuilder()
            ->select(['wiki_url', 's_settings'])
            ->from('cw_wikis')
            ->leftJoin('mw_settings', null, 's_dbname = wiki_dbname')
            ->where(['wiki_deleted' => 0, 'wiki_private' => 0])
            ->caller(__FUNCTION__)
            ->fetchResultSet();
        $hosts = [];
        foreach ($res as $row) {
            $settings = is_string($row->s_settings) ? json_decode($row->s_settings, true) : [];
            $skin = strtolower((string)($settings['wgDefaultSkin'] ?? 'vector-2022'));
            if ($skin !== 'vector-2022') {
                continue;
            }
            $host = parse_url((string)$row->wiki_url, PHP_URL_HOST);
            if (is_string($host) && $host !== '') {
                $hosts[] = strtolower($host);
            }
        }
        $oldHosts = [];
        if (is_readable($target)) {
            foreach (file($target, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $h = strtolower(trim($line));
                if ($h !== '' && !str_starts_with($h, '#')) {
                    $oldHosts[$h] = true;
                }
            }
        }
        $hosts = array_values(array_unique($hosts));
        sort($hosts);
        $content = $hosts ? (implode("\n", $hosts) . "\n") : '';
        if (is_writable($dir)) {
            $tmp = $target . '.tmp.' . getmypid();
            if (@file_put_contents($tmp, $content) !== false) {
                @chmod($tmp, 0644);
                @rename($tmp, $target);
            }
        } else {
            @file_put_contents($target, $content, LOCK_EX);
        }
        // If the current wiki just switched to vector-2022, export any existing Common.css/Vector.css now.
        $currentHost = strtolower((string)parse_url((string)($GLOBALS['wgServer'] ?? ''), PHP_URL_HOST));
        if (
            $currentHost !== '' &&
            in_array($currentHost, $hosts, true) &&
            !isset($oldHosts[$currentHost]) &&
            !is_file('/var/lib/cloudwiki-drop/wiki-css/' . $currentHost . '.css') &&
            class_exists(\MediaWiki\Extension\CFCachePurge\Hooks::class)
        ) {
            \MediaWiki\Extension\CFCachePurge\Hooks::exportAnubisWikiCss($currentHost);
        }
    } catch (Throwable $e) {
        error_log('Anubis vector22-hosts refresh failed');
    }
}

// A change can originate on Meta or a customer domain. Always use the Nozomi
// credential and the affected registry URL, never the operator's request host.
function farmNozomiInvalidateRegistryChange($db, ?string ...$urls): void {
    if (getenv('MW_FARM_RUNTIME') !== 'native' || getenv('MW_CACHE_PURGE') !== '1') {
        return;
    }
    $hosts = [];
    foreach ($urls as $url) {
        if ($url && farmWikiUsesShortArticlePath($url)) {
            $host = parse_url($url, PHP_URL_HOST);
            if (farmNozomiArticleHost($host)) {
                $hosts[$host] = true;
            }
        }
    }
    if (!$hosts) {
        return;
    }
    $db->onTransactionCommitOrIdle(static function () use ($db, $hosts): void {
        farmRefreshAnubisVector22Hosts($db);
        [$zone, $token] = farmNozomiPurgeCredentials();
        foreach (array_keys($hosts) as $host) {
            if (!class_exists(CloudWikiCitizenAssembly::class, false)) {
                $assemblyFile = dirname(__DIR__, 2) . '/mediawiki/CitizenAssembly.php';
                if (is_file($assemblyFile)) {
                    require_once $assemblyFile;
                }
            }
            if (class_exists(CloudWikiCitizenAssembly::class, false)) {
                CloudWikiCitizenAssembly::purgeHost($host);
            }
            try {
                if (!$token) {
                    throw new RuntimeException('Missing purge credential');
                }
                (new CachePurger($zone, $token))->purgeHost($host);
            } catch (Throwable $e) {
                error_log("Nozomi registry cache purge failed for $host");
            }
        }
    }, __FUNCTION__);
}
