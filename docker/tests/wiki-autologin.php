<?php
// Run via maintenance/run.php eval --wiki=testwiki. Uses CentralAuth's real
// short-lived return URL store, without creating accounts or signing anyone in.
use MediaWiki\Exception\ErrorPageError;
use MediaWiki\Extension\CentralAuth\CentralAuthServices;
use MediaWiki\Request\FauxRequest;

if ( PHP_SAPI !== 'cli' || $GLOBALS['wgDBname'] !== 'testwiki' ) {
    throw new RuntimeException( 'Run from the testwiki maintenance console' );
}

$check = static function ( $result, $message ) {
    if ( !$result ) {
        throw new RuntimeException( $message );
    }
};
$load = static function ( $db, $host, $canonical, $missing = false ) {
    $wi = (object)[ 'dbname' => $db, 'server' => $canonical, 'missing' => $missing ];
    $wgHooks = [];
    $originalHost = $_SERVER['HTTP_HOST'] ?? null;
    $_SERVER['HTTP_HOST'] = $host;
    try {
        require dirname( __DIR__, 2 ) . '/mediawiki/LocalWiki.php';
        return $wgHooks['BeforeInitialize'][0] ?? null;
    } finally {
        $_SERVER['HTTP_HOST'] = $originalHost;
    }
};
$test = 'https://test.nozomi.wiki';
$check( !$load( 'loginwiki', 'test.nozomi.wiki', 'https://login.nozomi.wiki' ), 'Wrong wiki' );
$check( !$load( 'testwiki', 'auth.cloudwiki.us', $test ), 'Shared auth host' );
$check( !$load( 'testwiki', 'test.cloudwiki.us', $test ), 'Legacy domain' );
$check( !$load( 'customwiki', 'wiki.example.org', 'https://wiki.example.org' ), 'Custom domain' );
$check( !$load( 'newwiki', 'new.nozomi.wiki', 'https://new.nozomi.wiki', true ), 'Missing wiki' );
$check( is_callable( $load( 'testwiki', 'test.nozomi.wiki', $test ) ), 'Existing wiki' );
$check( is_callable( $load( 'newwiki', 'new.nozomi.wiki', 'https://new.nozomi.wiki' ) ), 'New wiki' );
$origin = 'https://brand-new.nozomi.wiki';
$check( !$load( 'brandnewwiki', 'brandnew.nozomi.wiki', $origin ), 'Compact alias' );
$hook = $load( 'brandnewwiki', 'brand-new.nozomi.wiki', $origin . '/' );
$context = new class {
    public bool $anon = true;
    public bool $special = false;
    public string $action = 'view';
    public ?string $url = null;
    public bool $private = false;
    public function isAnon() { return $this->anon; }
    public function isExternal() { return false; }
    public function isSpecialPage() { return $this->special; }
    public function getAction() { return $this->action; }
    public function disableClientCache() { $this->private = true; }
    public function redirect( $url ) { $this->url = $url; }
};
$uri = '/w/Main_Page?uselang=en&x=a%2Bb%26c';
$request = new FauxRequest();
$request->setRequestURL( $uri );
$request->setHeader( 'Sec-Fetch-Dest', 'document' );
$request->setHeader( 'Sec-Fetch-Mode', 'navigate' );
$request->setHeader( 'Sec-Fetch-Site', 'none' );
$run = static function () use ( $hook, $context, $request ) {
    $context->url = null;
    $context->private = false;
    try {
        return $hook( $context, null, $context, $context, $request, $context );
    } catch ( ErrorPageError $redirect ) {
        $redirect->report( ErrorPageError::STAGE_OUTPUT );
        return false;
    }
};
$check( !$run() && $context->private, 'Missing private redirect' );
parse_str( parse_url( $context->url, PHP_URL_QUERY ), $params );
$check( $params['type'] === 'redirect' && $params['wikiid'] === 'testwiki' &&
    str_contains( $context->url, 'Special:CentralAutoLogin/checkLoggedIn?' ), 'Expected CentralAuth' );
$target = CentralAuthServices::getTokenManager()->detokenizeAndDelete(
    $params['returnUrlToken'], 'centralautologin-returnurl'
);
$check( $target === "$origin$uri&nozomiLoginCheck=1", 'Return URL' );
$cookie = '__Host-NozomiLoginChecked';
$request->setRequestURL( $uri . '&nozomiLoginCheck=1&centralAuthError=Not+centrally+logged+in' );
$check( $run(), 'Cookies blocked' );
$request->setCookie( $cookie, (string)time(), '' );
$check( !$run() && $context->url === "$origin$uri", 'Anonymous return' );
$context->anon = false;
$request->setRequestURL( $uri . '&nozomiLoginCheck=1&centralAuthError=success' );
$check( !$run() && $context->url === "$origin$uri", 'Signed-in return' );
$request->setRequestURL( '/' );
$request->setCookie( $cookie, '', '' );
$check( $run(), 'Signed-in view' );
$context->anon = true;
$request->setCookie( $cookie, (string)time(), '' );
$check( $run(), 'Cooldown' );
$request->setCookie( $cookie, (string)( time() - 30 ), '' );
$request->setHeader( 'Sec-Fetch-Site', 'same-origin' );
$check( $run(), 'Repeated local navigation' );
$request->setHeader( 'Sec-Fetch-Site', 'same-site' );
$check( !$run(), 'New arrival from a sibling' );
$request->setCookie( $cookie, '', '' );
$context->action = 'edit';
$check( $run(), 'Editing' );
$context->action = 'view';
$context->special = true;
$check( $run(), 'Special page' );
$context->special = false;
$request->setHeader( 'Sec-Fetch-Dest', 'iframe' );
$check( $run(), 'Embedded document' );
echo "Built-in wiki automatic login checks passed.\n";
