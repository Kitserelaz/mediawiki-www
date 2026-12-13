<?php
// Run via maintenance/run.php eval --wiki=testwiki with the native Nozomi configuration.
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
    $wi = new class {
        public string $dbname;
        public string $server;
        public bool $missing;
        public function getSharedDomain() { return 'auth.nozomi.wiki'; }
    };
    $wi->dbname = $db;
    $wi->server = $canonical;
    $wi->missing = $missing;
    $wgHooks = [];
    $originalHost = $_SERVER['HTTP_HOST'] ?? null;
    $_SERVER['HTTP_HOST'] = $host;
    try {
        require dirname( __DIR__, 2 ) . '/mediawiki/LocalWiki.php';
        return $wgHooks;
    } finally {
        $_SERVER['HTTP_HOST'] = $originalHost;
    }
};
$test = 'https://test.nozomi.wiki';
foreach ( [
    [ 'loginwiki', 'test.nozomi.wiki', 'https://login.nozomi.wiki' ],
    [ 'testwiki', 'auth.cloudwiki.us', $test ],
    [ 'testwiki', 'test.cloudwiki.us', $test ],
    [ 'customwiki', 'wiki.example.org', 'https://wiki.example.org' ],
    [ 'newwiki', 'new.nozomi.wiki', 'https://new.nozomi.wiki', true ],
    [ 'brandnewwiki', 'brandnew.nozomi.wiki', 'https://brand-new.nozomi.wiki' ],
] as $args ) {
    $hooks = $load( ...$args );
    $check( !isset( $hooks['BeforeInitialize'] ) && !isset( $hooks['UserLoginComplete'] ), 'Host exclusion' );
}
$check( isset( $load( 'testwiki', 'test.nozomi.wiki', $test )['BeforeInitialize'] ), 'Existing wiki' );
$check( isset( $load( 'newwiki', 'new.nozomi.wiki', 'https://new.nozomi.wiki' )['BeforeInitialize'] ), 'New wiki' );
$wiki = $load( 'brandnewwiki', 'brand-new.nozomi.wiki', 'https://brand-new.nozomi.wiki/' );
$auth = $load( 'testwiki', 'auth.nozomi.wiki', $test );
$check( !isset( $auth['BeforeInitialize'] ), 'No recursion on the auth domain' );
$context = new class {
    public FauxRequest $request;
    public bool $named = false;
    public bool $special = false;
    public string $action = 'view';
    public ?string $url = null;
    public bool $enabled = true;
    public bool $private = false;
    public function getName() { return 'CentralAutoLogin'; }
    public function getUser() { return $this; }
    public function getRequest() { return $this->request; }
    public function isNamed() { return $this->named; }
    public function isAnon() { return !$this->named; }
    public function isExternal() { return false; }
    public function isSpecialPage() { return $this->special; }
    public function getAction() { return $this->action; }
    public function redirect( $url ) { $this->url = $url; }
    public function disableClientCache() { $this->private = true; }
    public function addJsConfigVars( $key, $value ) {
        if ( $key === 'wgNozomiAutoLogin' ) {
            $this->enabled = $value;
        }
    }
};
$request = $context->request = new FauxRequest();
$request->setHeader( 'Sec-Fetch-Dest', 'document' );
$request->setHeader( 'Sec-Fetch-Mode', 'navigate' );
$uri = '/w/Main_Page?uselang=en&x=a%2Bb%26c';
$request->setRequestURL( $uri );
$run = static function () use ( $wiki, $context, $request, $check ) {
    $context->private = false;
    $context->enabled = true;
    $context->url = null;
    try {
        $wiki['BeforeInitialize'][0]( $context, null, $context, $context, $request, $context );
    } catch ( ErrorPageError $redirect ) {
        $redirect->report( ErrorPageError::STAGE_OUTPUT );
        $check( $context->private && $context->url, 'Expected uncacheable redirect' );
    }
    $check( !$context->enabled, 'Background login must stay disabled' );
    return $context->url;
};
$check( !$run() && !$context->private && !$request->response()->hasCookies(), 'Guest first visit' );
$cookie = 'NozomiLoggedIn';
$context->named = true;
$auth['UserLoginComplete'][0]( $context );
$data = $request->response()->getCookieData( $cookie );
$check( $data['value'] === '1' && $data['domain'] === 'nozomi.wiki' && $data['path'] === '/'
    && $data['secure'] && $data['httpOnly'] && $data['expire'] > time(), 'Only share a hint' );
$request->setCookie( $cookie, '1', '' );
$check( !$run(), 'Existing local session' );
$context->named = false;
$url = $run();
$check( $context->isAnon() && parse_url( $url, PHP_URL_HOST ) === 'auth.nozomi.wiki', 'Hint only initiates a check' );
parse_str( parse_url( $url, PHP_URL_QUERY ), $params );
$check( $params['type'] === 'redirect' && $params['wikiid'] === 'testwiki' &&
    str_contains( $url, 'Special:CentralAutoLogin/checkLoggedIn?' ), 'CentralAuth redirect' );
$target = CentralAuthServices::getTokenManager()->detokenizeAndDelete(
    $params['returnUrlToken'], 'centralautologin-returnurl'
);
$original = 'https://brand-new.nozomi.wiki' . $uri;
$check( $target === $original . '&nozomiLoginCheck=1', 'Exact canonical return URL' );
$attempt = '__Host-NozomiLoginChecked';
$guard = $request->response()->getCookieData( $attempt );
$check( $guard['domain'] === '' && $guard['secure'] && $guard['httpOnly'] && $guard['expire'] > time(),
    'Loop guard is short-lived and host-only' );
$request->setVal( 'nozomiLoginCheck', '1' );
$request->setRequestURL( $uri . '&nozomiLoginCheck=1&centralAuthError=success' );
$check( !$run() && $context->isAnon(), 'Blocked cookie or untrusted success flag' );
$request->setCookie( $attempt, '1', '' );
$context->named = true;
$check( $run() === $original, 'Signed-in return' );
$context->named = false;
$request->setCookie( $cookie, '', '' );
$request->setRequestURL( $uri . '&nozomiLoginCheck=1&centralAuthError=Not+centrally+logged+in' );
$check( $run() === $original && $context->isAnon(), 'Stale hint return' );
$request->unsetVal( 'nozomiLoginCheck' );
$request->setRequestURL( $uri );
$request->setCookie( $cookie, '1', '' );
$check( !$run(), 'No repeat while an attempt is pending' );
$request->setCookie( $attempt, '', '' );
$wiki['UserLogoutComplete'][0]( $context );
$check( $request->response()->getCookieData( $cookie )['expire'] < time(), 'Global logout' );
$context->named = true;
$auth['UserLoginComplete'][0]( $context );
$context->named = false;
$check( $request->response()->getCookie( $cookie ) === '1', 'New login' );
$request->setHeader( 'Sec-Fetch-Site', 'cross-site' );
$auth['SpecialPageBeforeExecute'][0]( $context, 'checkLoggedIn' );
$check( $request->response()->getCookie( $cookie ) === '1', 'Ignore third-party probes' );
$request->setVal( 'type', 'redirect' );
$auth['SpecialPageBeforeExecute'][0]( $context, 'checkLoggedIn' );
$check( $request->response()->getCookieData( $cookie )['expire'] < time(), 'Expired session' );
$context->action = 'edit';
$check( !$run(), 'Editing' );
$context->action = 'view';
$context->special = true;
$check( !$run(), 'Special page' );
$context->special = false;
$request->setHeader( 'Sec-Purpose', 'prefetch' );
$check( !$run(), 'Prefetch' );
$request->setHeader( 'Sec-Purpose', '' );
$request->setRequestURL( '/api.php?action=query' );
$check( !$run(), 'API' );
$request->setRequestURL( 'https://other.example/' );
$check( !$run(), 'Unexpected return origin' );
$request->setRequestURL( '/' );
$request->setHeader( 'Sec-Fetch-Dest', 'iframe' );
$check( !$run(), 'Embedded document' );
echo "Built-in wiki automatic login checks passed.\n";
