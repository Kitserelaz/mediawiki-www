<?php
// Standalone test. Never opens a network connection or reads a real purge credential.
namespace MediaWiki\Deferred {
    class DeferredUpdates {
        const POSTSEND = 2;
        public static $pending;
        public static function addCallableUpdate($callback, $stage, $db) {
            check($stage === self::POSTSEND && $db === \MediaWiki\MediaWikiServices::$db);
            self::$pending = $callback;
        }
    }
}
namespace MediaWiki\Extension\CFCachePurge {
    class CachePurger {
        public static array $hosts = [];
        public function purgeHost(string $host): void { self::$hosts[] = $host; }
    }
}
namespace MediaWiki {
    class MediaWikiServices {
        public static $db;
        public static function getInstance() { return self::$db; }
    }
}
namespace {
    use MediaWiki\Deferred\DeferredUpdates;
    use MediaWiki\Extension\CFCachePurge\CachePurger;
    use MediaWiki\MediaWikiServices;
    require __DIR__ . '/../mediawiki/wiki-identity.php';
    require __DIR__ . '/../mediawiki/nozomi-cache.php';
    function farmWikiDomain(): string { return 'nozomi.wiki'; }
    function farmEnv(string $key, string $default): string { return getenv($key) ?: $default; }
    function check(bool $condition): void {
        if (!$condition) { throw new RuntimeException('Nozomi cache assertion failed'); }
    }
    putenv('MW_FARM_RUNTIME=native');
    putenv('MW_CACHE_PURGE=1');
    $dir = sys_get_temp_dir() . '/nozomi-test-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    putenv("MW_SECRETS_DIRECTORY=$dir");
    $file = "$dir/nozomi-cache-purge-token";
    try {
        check(farmNozomiPurgeCredentials() === ['', '']);
        file_put_contents($file, 'dummy');
        $db = MediaWikiServices::$db = new class {
            public $callback;
            public $url = 'https://a-b.nozomi.wiki';
            public function __call($method, $args) { return $this; }
            public function where($filter) {
                check($filter === ['wiki_dbname'=>'abwiki','wiki_private'=>0,'wiki_deleted'=>0]
                    || $filter === ['wiki_dbname'=>'abwiki','wiki_deleted'=>0]);
                return $this;
            }
            public function fetchField() { return $this->url; }
            public function onTransactionCommitOrIdle($callback) { $this->callback = $callback; }
        };
        check(farmNozomiArticleHost('a-b.nozomi.wiki'));
        foreach (['login', 'auth', 'www', 'admin', 'x.y', 'grafana'] as $label) {
            check(!farmNozomiArticleHost("$label.nozomi.wiki"));
        }
        check(!farmNozomiArticleHost('a.nozomi.wiki.example.org'));
        check(farmNozomiPublicArticle('a-b.nozomi.wiki', 'abwiki'));
        check(!farmNozomiPublicArticle('ab.nozomi.wiki', 'abwiki'));
        $db->url = false;
        check(!farmNozomiPublicArticle('a-b.nozomi.wiki', 'abwiki'));
        farmNozomiInvalidateRegistryChange($db, 'https://a-b.nozomi.wiki', 'https://a-b.nozomi.wiki',
            'https://custom.example.org', 'https://auth.nozomi.wiki', 'https://second.nozomi.wiki');
        check(!CachePurger::$hosts);
        ($db->callback)();
        check(CachePurger::$hosts === ['a-b.nozomi.wiki', 'second.nozomi.wiki']);
        $db->url = 'https://a-b.nozomi.wiki';
        $db->callback = null;
        CachePurger::$hosts = [];
        farmQueueExtensionPurge($db, 'abwiki');
        check(!$db->callback && !CachePurger::$hosts);
        (DeferredUpdates::$pending)();
        ($db->callback)();
        check(CachePurger::$hosts === ['a-b.nozomi.wiki']);
        DeferredUpdates::$pending = null;
        putenv('MW_CACHE_PURGE=0');
        farmQueueExtensionPurge($db, 'abwiki');
        check(DeferredUpdates::$pending === null);
        $key = farmStartupKey(['jquery']);
        check($key === farmStartupKey(['jquery']));
        check($key !== farmStartupKey(['jquery', 'ext.visualEditor.desktopArticleTarget.init']));
        echo "Nozomi cache checks passed\n";
    } finally {
        if (is_file($file)) { unlink($file); }
        rmdir($dir);
    }
}
