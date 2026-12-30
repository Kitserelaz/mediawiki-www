<?php
// This short-lived grant skips only the RecentChanges puzzle. MediaWiki still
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
        try {
            $redis = new Redis();
            if ( !@$redis->connect( '127.0.0.1', 16381, 0.1, null, 0, 0.1 ) ) {
                return;
            }
            if ( $logout ) {
                // Prevent an overlapping page render from reactivating this session.
                $redis->setex( $marker, self::TTL, 'revoked' );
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
        } catch ( RedisException $e ) {
            return;
        }

        $expires = time() + self::TTL;
        $payload = "$expires.$id";
        $signature = hash_hmac( 'sha256', "recent-v1\n$host\n$payload", $key );
        $request->response()->setCookie( self::COOKIE, "$payload.$signature", $expires, self::OPTIONS );
    }
}
