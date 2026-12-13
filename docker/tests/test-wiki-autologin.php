<?php
// Run via maintenance/run.php eval --wiki=testwiki. Uses CentralAuth's real
// short-lived return URL store, without creating accounts or signing anyone in.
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
$load = static function ( $db, $host ) {
    $wi = (object)[ 'dbname' => $db ];
    $wgHooks = [];
    $_SERVER['HTTP_HOST'] = $host;
    require dirname( __DIR__, 2 ) . '/mediawiki/LocalWiki.php';
    return $wgHooks['MediaWikiPerformAction'][0] ?? null;
};
$check( !$load( 'loginwiki', 'test.nozomi.wiki' ), 'Wrong wiki' );
$check( !$load( 'testwiki', 'auth.cloudwiki.us' ), 'Shared auth host' );
$check( !$load( 'testwiki', 'test.cloudwiki.us' ), 'Legacy domain' );
$hook = $load( 'testwiki', 'test.nozomi.wiki' );
$context = new class {
    public bool $anon = true;
    public bool $special = false;
    public string $action = 'view';
    public ?string $url = null;
    public bool $private = false;
    public function isAnon() { return $this->anon; }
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
    return $hook( $context, null, $context, $context, $request, $context );
};
$check( !$run() && $context->private, 'Missing private redirect' );
parse_str( parse_url( $context->url, PHP_URL_QUERY ), $params );
$check( $params['type'] === 'redirect' && $params['wikiid'] === 'testwiki' &&
    str_contains( $context->url, 'Special:CentralAutoLogin/checkLoggedIn?' ), 'Expected CentralAuth' );
$target = CentralAuthServices::getTokenManager()->detokenizeAndDelete(
    $params['returnUrlToken'], 'centralautologin-returnurl'
);
$check( $target === "https://test.nozomi.wiki$uri&nozomiLoginCheck=1", 'Return URL' );
$cookie = '__Host-NozomiLoginChecked';
$request->setRequestURL( $uri . '&nozomiLoginCheck=1&centralAuthError=Not+centrally+logged+in' );
$check( $run(), 'Cookies blocked' );
$request->setCookie( $cookie, (string)time(), '' );
$check( !$run() && $context->url === "https://test.nozomi.wiki$uri", 'Anonymous return' );
$context->anon = false;
$request->setRequestURL( $uri . '&nozomiLoginCheck=1&centralAuthError=success' );
$check( !$run() && $context->url === "https://test.nozomi.wiki$uri", 'Signed-in return' );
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
echo "Test wiki automatic login checks passed.\n";
