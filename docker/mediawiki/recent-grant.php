<?php
// This short-lived grant skips the RecentChanges and PHP pressure puzzles. MediaWiki still
// authenticates the request and enforces all wiki permissions.
final class FarmRecentGrant {
    private const COOKIE = '__Host-cw-verified';
    private const TTL = 300;
    private const OPTIONS = [
        'prefix' => '', 'path' => '/', 'domain' => '', 'secure' => true,
        'httpOnly' => true, 'sameSite' => 'Lax',
    ];

    public static function register(): void {
        $GLOBALS['wgHooks']['BeforePageDisplay'][] = static function ( $out ): void {
            self::update( $out->getUser(), $out->getRequest() );
        };
        $GLOBALS['wgHooks']['UserLoggedIn'][] = static function ( $user ): void {
            self::update( $user, $user->getRequest() );
        };
        $GLOBALS['wgHooks']['UserLogout'][] = static function ( $user ): void {
            self::update( $user, $user->getRequest(), true );
        };
    }

    public static function update( $user, $request, bool $logout = false ): void {
        if ( !$user->isNamed() || $logout ) {
            if ( isset( $_COOKIE[self::COOKIE] ) ) {
                $request->response()->clearCookie( self::COOKIE, self::OPTIONS );
            }
            if ( !$logout ) {
                return;
            }
        }

        $session = $request->getSession();
        if ( !$logout && ( !$session->isPersistent() || !$session->getUser()->equals( $user ) ) ) {
            return;
        }
        $host = strtolower( explode( ':', $_SERVER['HTTP_HOST'] ?? '' )[0] );
        $key = @file_get_contents( '/etc/cloudwiki/secrets/recent-key' );
        if ( $host === '' || $key === false || strlen( $key ) !== 32 ) {
            return;
        }

        $id = hash_hmac( 'sha256', "session\n$host\n" . $session->getId(), $key );
        $marker = "recent:$id";
        $profileKey = "cwrender:user:$id";
        $menuKey = "cwrender:menu:$id";
        $watchKey = "cwrender:wl:$id:$host";
        try {
            $redis = new Redis();
            if ( !@$redis->connect( '127.0.0.1', 16381, 0.1, null, 0, 0.1 ) ) {
                return;
            }
            if ( $logout ) {
                // Prevent an overlapping page render from reactivating this session.
                $redis->setex( $marker, self::TTL, 'revoked' );
                $redis->del( $profileKey, $menuKey, "cwrender:sidebar:$id", "cwrender:vec:$id", $watchKey );
                return;
            }
            $active = $redis->eval(
                "if redis.call('GET', KEYS[1]) == 'revoked' then return 0 end
                 redis.call('SETEX', KEYS[1], ARGV[1], 'active')
                 return 1",
                [ $marker, self::TTL ], 1
            );
            if ( $active !== 1 ) {
                return;
            }
            self::syncRenderProfile( $redis, $profileKey, $watchKey, $user );
        } catch ( RedisException $e ) {
            return;
        }

        $expires = time() + self::TTL;
        $payload = "$expires.$id";
        $signature = hash_hmac( 'sha256', "recent-v1\n$host\n$payload", $key );
        $request->response()->setCookie( self::COOKIE, "$payload.$signature", $expires, self::OPTIONS );
    }

    /**
     * Capture the exact post-hook, post-Citizen-decorator user-menu array so Rust
     * renders every extension link (AdminLinks, etc.) in the exact real order and
     * with the exact real icon without hardcoding any extension-specific entries.
     */
    public static function captureUserMenu( $skin, array $menuLinks ): void {
        try {
            $user = $skin->getUser();
            $request = $skin->getRequest();
            if ( !$user->isNamed() ) {
                return;
            }
            $session = $request->getSession();
            if ( !$session->isPersistent() || !$session->getUser()->equals( $user ) ) {
                return;
            }
            $host = strtolower( explode( ':', $_SERVER['HTTP_HOST'] ?? '' )[0] );
            $key = @file_get_contents( '/etc/cloudwiki/secrets/recent-key' );
            if ( $host === '' || $key === false || strlen( $key ) !== 32 ) {
                return;
            }
            $id = hash_hmac( 'sha256', "session\n$host\n" . $session->getId(), $key );
            $items = [];
            foreach ( $menuLinks as $k => $entry ) {
                if ( !is_array( $entry ) || !isset( $entry['href'] ) ) {
                    continue;
                }
                $text = (string)( $entry['text'] ?? '' );
                if ( $text === '' && isset( $entry['msg'] ) ) {
                    $text = $skin->msg( (string)$entry['msg'] )->text();
                }
                if ( $text === '' ) {
                    $text = $skin->msg( (string)$k )->text();
                }
                $itemId = (string)( $entry['id'] ?? ( 'pt-' . $k ) );
                $class = $entry['class'] ?? 'mw-list-item';
                if ( is_array( $class ) ) {
                    $class = implode( ' ', $class );
                }
                $attrs = [];
                if ( isset( $entry['single-id'] ) || $itemId !== '' ) {
                    $singleId = (string)( $entry['single-id'] ?? $itemId );
                    $attrs = \MediaWiki\Linker\Linker::tooltipAndAccesskeyAttribs(
                        $singleId,
                        [],
                        [],
                        $skin
                    );
                }
                $items[] = [
                    'id' => $itemId,
                    'class' => trim( (string)$class ) ?: 'mw-list-item',
                    'href' => (string)$entry['href'],
                    'text' => $text,
                    'icon' => isset( $entry['icon'] ) ? (string)$entry['icon'] : '',
                    'title' => (string)( $entry['title'] ?? ( $attrs['title'] ?? '' ) ),
                    'accesskey' => (string)( $entry['accesskey'] ?? ( $attrs['accesskey'] ?? '' ) ),
                ];
            }
            if ( !$items ) {
                return;
            }
            $redis = new Redis();
            if ( !@$redis->connect( '127.0.0.1', 16381, 0.1, null, 0, 0.1 ) ) {
                return;
            }
            $payload = json_encode( $items, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
            $redis->setex( "cwrender:menu:$id", self::TTL, $payload );
        } catch ( Throwable $e ) {
            // Never break page rendering; Rust falls back to default items if missing.
        }
    }

    /**
     * Capture the exact post-hook sidebar portlets (e.g. ManageWiki Administration
     * portlet and Upload file link) so Rust renders identical signed-in sidebars
     * with zero extension-specific hardcoding.
     */
    public static function captureSidebar( $skin, array $sidebarData ): void {
        try {
            $user = $skin->getUser();
            $request = $skin->getRequest();
            if ( !$user->isNamed() || $user->isTemp() ) {
                return;
            }
            $session = $request->getSession();
            if ( !$session->isPersistent() || !$session->getUser()->equals( $user ) ) {
                return;
            }
            $host = strtolower( explode( ':', $_SERVER['HTTP_HOST'] ?? '' )[0] );
            $key = @file_get_contents( '/etc/cloudwiki/secrets/recent-key' );
            if ( $host === '' || $key === false || strlen( $key ) !== 32 ) {
                return;
            }
            $id = hash_hmac( 'sha256', "session\n$host\n" . $session->getId(), $key );
            $redis = new Redis();
            if ( !@$redis->connect( '127.0.0.1', 16381, 0.1, null, 0, 0.1 ) ) {
                return;
            }
            $payload = json_encode( $sidebarData, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
            if ( strlen( $payload ) <= 65536 ) {
                $redis->setex( "cwrender:sidebar:$id", self::TTL, $payload );
            }
        } catch ( Throwable $e ) {
            // Never break page rendering.
        }
    }

    private static function normalizeJson( mixed $value ): mixed {
        if ( is_array( $value ) ) {
            $out = [];
            foreach ( $value as $k => $v ) {
                $out[$k] = self::normalizeJson( $v );
            }
            return $out;
        }
        if ( is_object( $value ) ) {
            if ( $value instanceof \Stringable || method_exists( $value, '__toString' ) ) {
                return (string)$value;
            }
            if ( $value instanceof \JsonSerializable ) {
                return self::normalizeJson( $value->jsonSerialize() );
            }
            return self::normalizeJson( get_object_vars( $value ) );
        }
        return $value;
    }

    /**
     * Capture Vector 2022's signed-in user-links and main menu chrome verbatim so Rust
     * renders Echo, AdminLinks, ULS, ManageWiki, and Upload links without hardcoding.
     */
    public static function captureVectorChrome( $skin, array $data ): void {
        try {
            $user = $skin->getUser();
            $request = $skin->getRequest();
            if ( !$user->isNamed() || $user->isTemp() ) {
                return;
            }
            $session = $request->getSession();
            if ( !$session->isPersistent() || !$session->getUser()->equals( $user ) ) {
                return;
            }
            $host = strtolower( explode( ':', $_SERVER['HTTP_HOST'] ?? '' )[0] );
            $key = @file_get_contents( '/etc/cloudwiki/secrets/recent-key' );
            if ( $host === '' || $key === false || strlen( $key ) !== 32 ) {
                return;
            }
            $id = hash_hmac( 'sha256', "session\n$host\n" . $session->getId(), $key );
            $snapshot = [];
            foreach ( [ 'data-vector-user-links', 'data-main-menu', 'data-main-menu-dropdown', 'data-page-tools', 'data-page-tools-dropdown', 'data-portlets-main-menu' ] as $k ) {
                if ( isset( $data[$k] ) ) {
                    $snapshot[$k] = self::normalizeJson( $data[$k] );
                }
            }
            if ( isset( $data['data-portlets'] ) && is_array( $data['data-portlets'] ) ) {
                $legacyPortlets = [];
                foreach ( [ 'data-personal', 'data-user-menu', 'data-notifications', 'data-user-page', 'data-vector-user-menu-overflow' ] as $pk ) {
                    if ( isset( $data['data-portlets'][$pk] ) ) {
                        $legacyPortlets[$pk] = self::normalizeJson( $data['data-portlets'][$pk] );
                    }
                }
                if ( $legacyPortlets ) {
                    $snapshot['legacy_portlets'] = $legacyPortlets;
                }
            }
            $htmlAttrs = $skin->getHtmlElementAttributes();
            if ( isset( $htmlAttrs['class'] ) && is_string( $htmlAttrs['class'] ) && $htmlAttrs['class'] !== '' ) {
                $snapshot['html_class'] = $htmlAttrs['class'];
            }
            if ( !$snapshot ) {
                return;
            }
            $redis = new Redis();
            if ( !@$redis->connect( '127.0.0.1', 16381, 0.1, null, 0, 0.1 ) ) {
                return;
            }
            $payload = json_encode( $snapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
            if ( strlen( $payload ) <= 131072 ) {
                $redis->setex( "cwrender:vec:$id", self::TTL, $payload );
            }
        } catch ( Throwable $e ) {
            // Never break page rendering.
        }
    }

    private static function syncRenderProfile( Redis $redis, string $profileKey, string $watchKey, $user ): void {
        try {
            if ( !$user->isNamed() || $user->getBlock() !== null ) {
                $redis->del( $profileKey, $watchKey );
                return;
            }
            $services = \MediaWiki\MediaWikiServices::getInstance();
            $options = $services->getUserOptionsLookup();
            $config = $services->getMainConfig();
            $skin = (string)$options->getOption( $user, 'skin' );
            $defaultSkin = (string)$config->get( 'DefaultSkin' );
            $lang = (string)$options->getOption( $user, 'language' );
            $defaultLang = (string)$config->get( 'LanguageCode' );
            $allowedSkins = [ 'citizen', 'vector-2022', 'vector' ];
            if ( !in_array( $skin, $allowedSkins, true ) || $skin !== $defaultSkin || $lang !== $defaultLang ) {
                $redis->del( $profileKey, $watchKey );
                return;
            }
            $contLang = $services->getContentLanguage();
            $groupMgr = $services->getUserGroupManager();
            $groups = array_values( array_unique( $groupMgr->getUserEffectiveGroups( $user ) ) );
            $groupBadges = [];
            foreach ( $groupMgr->getUserGroups( $user ) as $explicitGroup ) {
                $memberLabel = $contLang->ucfirst( $contLang->getGroupMemberName( $explicitGroup, $user ) );
                if ( $memberLabel === '' ) {
                    continue;
                }
                $groupTitle = \MediaWiki\User\UserGroupMembership::getGroupPage( $explicitGroup );
                $groupBadges[] = [
                    'group' => (string)$explicitGroup,
                    'label' => $memberLabel,
                    'href' => $groupTitle ? $groupTitle->getLinkURL() : '',
                ];
            }
            $stats = [];
            $editCount = $user->getEditCount();
            if ( $editCount !== null ) {
                $stats[] = [
                    'label' => wfMessage( 'citizen-user-info-edits-label' )->inContentLanguage()->text(),
                    'value' => $contLang->formatNum( $editCount ),
                ];
            }
            $regTs = $user->getRegistration();
            $regMs = null;
            if ( is_string( $regTs ) && $regTs !== '' ) {
                $regUnix = wfTimestamp( TS_UNIX, $regTs );
                if ( is_numeric( $regUnix ) && (int)$regUnix > 0 ) {
                    $regMs = (int)$regUnix * 1000;
                }
                $dateText = $contLang->date( $regTs, true );
                $stats[] = [
                    'label' => wfMessage( 'citizen-user-info-joined-label' )->inContentLanguage()->text(),
                    'value' => \MediaWiki\Html\Html::element(
                        'time',
                        [
                            'class' => 'citizen-user-regdate',
                            'datetime' => wfTimestamp( TS_ISO_8601, $regTs ),
                        ],
                        $dateText
                    ),
                ];
            }
            $hasNewTalk = false;
            try {
                $hasNewTalk = (bool)$services->getTalkPageNotificationManager()->userHasNewMessages( $user );
            } catch ( Throwable $e ) {
                $hasNewTalk = false;
            }
            $hasCustomAssets = false;
            try {
                $uPage = $user->getName();
                foreach ( [ 'common.css', 'common.js', 'citizen.css', 'citizen.js' ] as $subpage ) {
                    $subTitle = \MediaWiki\Title\Title::makeTitleSafe( NS_USER, "$uPage/$subpage" );
                    if ( $subTitle && $subTitle->exists() ) {
                        $hasCustomAssets = true;
                        break;
                    }
                }
            } catch ( Throwable $e ) {
                $hasCustomAssets = false;
            }
            $perm = $services->getPermissionManager();
            $rights = [];
            foreach ( [ 'edit', 'editsemiprotected', 'editprotected', 'move', 'protect', 'delete', 'purge', 'adminlinks', 'pagetranslation', 'translate-manage' ] as $right ) {
                if ( $perm->userHasRight( $user, $right ) ) {
                    $rights[] = $right;
                }
            }
            $unread = 0;
            if ( class_exists( \MediaWiki\Extension\Notifications\NotifUser::class ) ) {
                try {
                    $notifUser = \MediaWiki\Extension\Notifications\NotifUser::newFromUser( $user );
                    $unread = max( 0, (int)$notifUser->getNotificationCount() );
                } catch ( Throwable $e ) {
                    $unread = 0;
                }
            }
            $watched = [];
            try {
                $dbr = $services->getConnectionProvider()->getReplicaDatabase();
                $nsInfo = $services->getNamespaceInfo();
                $rows = $dbr->newSelectQueryBuilder()
                    ->select( [ 'wl_namespace', 'wl_title' ] )
                    ->from( 'watchlist' )
                    ->where( [ 'wl_user' => $user->getId() ] )
                    ->limit( 200 )
                    ->caller( __METHOD__ )
                    ->fetchResultSet();
                foreach ( $rows as $row ) {
                    $ns = (int)$row->wl_namespace;
                    if ( !$nsInfo->isContent( $ns ) ) {
                        continue;
                    }
                    $prefix = $ns === 0 ? '' : ( $contLang->getNsText( $ns ) . ':' );
                    $watched[] = '/w/' . wfUrlencode( $prefix . (string)$row->wl_title );
                }
            } catch ( Throwable $e ) {
                $watched = [];
            }
            $cookieDismissed = false;
            try {
                $cookieDismissed = (bool)$options->getBoolOption( $user, 'cookiewarning_dismissed' );
            } catch ( Throwable $e ) {
                $cookieDismissed = false;
            }
            $hasCentralAuth = class_exists( \MediaWiki\Extension\CentralAuth\User\CentralAuthUser::class );
            $globalGroups = [];
            $firstRegMs = $regMs;
            if ( $hasCentralAuth ) {
                try {
                    $caUser = \MediaWiki\Extension\CentralAuth\User\CentralAuthUser::getInstance( $user );
                    if ( $caUser->exists() && $caUser->isAttached() ) {
                        $globalGroups = array_values( $caUser->getGlobalGroups() );
                        $caReg = $caUser->getRegistration();
                        if ( is_string( $caReg ) && $caReg !== '' ) {
                            $caUnix = wfTimestamp( TS_UNIX, $caReg );
                            if ( is_numeric( $caUnix ) && (int)$caUnix > 0 ) {
                                $firstRegMs = (int)$caUnix * 1000;
                            }
                        }
                    }
                } catch ( Throwable $e ) {
                    $globalGroups = [];
                }
            }
            $hasEcho = class_exists( \MediaWiki\Extension\Notifications\SeenTime::class );
            $echoSeenTime = null;
            if ( $hasEcho ) {
                try {
                    $st = \MediaWiki\Extension\Notifications\SeenTime::newFromUser( $user );
                    $alertTs = $st->getTime( 'alert', TS_ISO_8601 );
                    $msgTs = $st->getTime( 'message', TS_ISO_8601 );
                    $echoSeenTime = [
                        'alert' => $alertTs ?: '1970-01-01T00:00:01Z',
                        'message' => $msgTs ?: '1970-01-01T00:00:01Z',
                    ];
                } catch ( Throwable $e ) {
                    $echoSeenTime = [
                        'alert' => '1970-01-01T00:00:01Z',
                        'message' => '1970-01-01T00:00:01Z',
                    ];
                }
            }
            $hasUls = \MediaWiki\Registration\ExtensionRegistry::getInstance()->isLoaded( 'UniversalLanguageSelector' );
            $payload = json_encode( [
                'id' => (int)$user->getId(),
                'u' => (string)$user->getName(),
                'realname' => (string)$user->getRealName(),
                'edit_count' => $editCount !== null ? (int)$editCount : 0,
                'registration' => is_string( $regTs ) ? $regTs : '',
                'registration_ms' => $regMs,
                'first_registration_ms' => $firstRegMs,
                'has_centralauth' => $hasCentralAuth,
                'global_groups' => $globalGroups,
                'has_echo' => $hasEcho,
                'echo_seen_time' => $echoSeenTime,
                'has_uls' => $hasUls,
                'uls_babel_languages' => [],
                'new_talk' => $hasNewTalk,
                'custom_assets' => $hasCustomAssets,
                'cookie_dismissed' => $cookieDismissed,
                'groups' => $groups,
                'group_badges' => $groupBadges,
                'stats' => $stats,
                'rights' => $rights,
                'unread' => $unread,
                'watched' => $watched,
                'skin' => $skin,
                'lang' => $lang,
                'blocked' => false,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
            $redis->setex( $profileKey, self::TTL, $payload );
        } catch ( Throwable $e ) {
            // Never break login or page rendering; Rust will simply fall back to PHP.
            @$redis->del( $profileKey, $watchKey );
        }
    }
}
