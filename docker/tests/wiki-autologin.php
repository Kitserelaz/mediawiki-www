<?php
// Run via maintenance/run.php eval --wiki=testwiki with the native Nozomi configuration.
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
    public bool $enabled = false;
    public bool $private = false;
    public function getName() { return 'CentralAutoLogin'; }
    public function getUser() { return $this; }
    public function getRequest() { return $this->request; }
    public function isNamed() { return $this->named; }
    public function isAnon() { return !$this->named; }
    public function isExternal() { return false; }
    public function isSpecialPage() { return $this->special; }
    public function getAction() { return $this->action; }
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
$run = static function () use ( $wiki, $context, $request ) {
    $context->enabled = $context->private = false;
    $wiki['BeforeInitialize'][0]( $context, null, $context, $context, $request, $context );
    return $context->enabled;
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
$check( $run() && $context->private && $context->isAnon(), 'Background check only' );
$wiki['UserLogoutComplete'][0]( $context );
$check( $request->response()->getCookieData( $cookie )['expire'] < time(), 'Global logout' );
$context->named = true;
$auth['UserLoginComplete'][0]( $context );
$context->named = false;
$check( $request->response()->getCookie( $cookie ) === '1', 'New login' );
$auth['SpecialPageBeforeExecute'][0]( $context, 'checkLoggedIn' );
$check( $request->response()->getCookieData( $cookie )['expire'] < time(), 'Expired session' );
$context->action = 'edit';
$check( !$run(), 'Editing' );
$context->action = 'view';
$context->special = true;
$check( !$run(), 'Special page' );
$context->special = false;
$request->setHeader( 'Sec-Fetch-Dest', 'iframe' );
$check( !$run(), 'Embedded document' );
echo "Built-in wiki automatic login checks passed.\n";
