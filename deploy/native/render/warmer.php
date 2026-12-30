<?php
declare( strict_types=1 );

/**
 * Load-gated, checkpointed origin warmer for public Citizen Nozomi articles.
 *
 * Warms only anonymous public content pages eligible for CloudWikiCitizenAssembly
 * (CWP1 disk cache + MediaWiki Memcached parser/post-processing caches) by speaking
 * FastCGI directly to php-fpm over its Unix socket, bypassing HAProxy/Caddy/Anubis
 * so loopback rate counters are never polluted.
 */

const CW_RENDER_RESERVED_NOZOMI_HOSTS = [
    'admin', 'analytics', 'auth', 'code', 'count', 'counter', 'custom-domains',
    'diff', 'fallback', 'grafana', 'login', 'www',
];

function cwRenderIsNozomiArticleHost( string $host ): bool {
    return preg_match( '/^[a-z0-9][a-z0-9-]{0,62}\.nozomi\.wiki$/D', $host ) === 1
        && !in_array( explode( '.', $host, 2 )[0], CW_RENDER_RESERVED_NOZOMI_HOSTS, true );
}

/** Match MediaWiki's wfUrlencode() in includes/GlobalFunctions.php. */
function cwRenderMwUrlencode( string $title ): string {
    return str_ireplace(
        [ '%3B', '%40', '%24', '%21', '%2A', '%28', '%29', '%2C', '%2F', '%7E', '%3A' ],
        [ ';', '@', '$', '!', '*', '(', ')', ',', '/', '~', ':' ],
        urlencode( $title )
    );
}

function cwRenderArticleUri( int $namespace, string $namespacePrefix, string $dbTitle ): string {
    $title = str_replace( ' ', '_', $dbTitle );
    $prefixed = ( $namespace === 0 || $namespacePrefix === '' )
        ? $title
        : ( str_replace( ' ', '_', $namespacePrefix ) . ':' . $title );
    return '/w/' . cwRenderMwUrlencode( $prefixed );
}

/** Exact unsigned 64-bit wrapping multiply by FNV-1a prime 0x100000001b3. */
function cwRenderMulFnvPrime( int $h ): int {
    // 0x100000001b3 = (1 << 40) + 0x1b3
    $low = $h & 0xFFFFFFFF;
    $high = ( $h >> 32 ) & 0xFFFFFFFF;
    $pLow = $low * 0x1b3;
    $pHigh = ( $high * 0x1b3 ) + ( ( $pLow >> 32 ) & 0xFFFFFFFF ) + ( ( $low << 8 ) & 0xFFFFFFFF );
    return ( ( $pHigh & 0xFFFFFFFF ) << 32 ) | ( $pLow & 0xFFFFFFFF );
}

/** Match cloudwiki-render's page_stem() exactly (128-bit FNV-1a hex). */
function cwRenderPageStem( string $uri ): string {
    // 0xcbf29ce484222325 and 0x84222325cbf29ce4 as signed 64-bit ints
    $h1 = -3750763034362895579;
    $h2 = -8925532866252464924;
    $len = strlen( $uri );
    for ( $i = 0; $i < $len; $i++ ) {
        $b = ord( $uri[$i] );
        $h1 = cwRenderMulFnvPrime( $h1 ^ $b );
        $h2 = cwRenderMulFnvPrime( $h2 ^ $b ^ $i );
    }
    return sprintf( '%016x%016x', $h1, $h2 );
}

function cwRenderBundleExists( string $cacheDir, string $host, string $uri, string $renderSocket = '/run/cloudwiki-render/assemble.sock' ): bool {
    if ( $renderSocket !== '' && file_exists( $renderSocket ) ) {
        $sock = @stream_socket_client( 'unix://' . $renderSocket, $errno, $errstr, 0.25 );
        if ( is_resource( $sock ) ) {
            try {
                stream_set_timeout( $sock, 0, 250000 );
                $host = strtolower( $host );
                $payload = 'HAS ' . pack( 'n', strlen( $host ) ) . $host . pack( 'n', strlen( $uri ) ) . $uri;
                if ( @fwrite( $sock, $payload ) === strlen( $payload ) ) {
                    $reply = @fread( $sock, 1 );
                    if ( $reply === '1' || $reply === '0' ) {
                        return $reply === '1';
                    }
                }
            } finally {
                fclose( $sock );
            }
        }
    }
    if ( $cacheDir === '' || !is_dir( $cacheDir ) ) {
        return true; // Do not force re-warm when running in tests without cache dir or socket.
    }
    $path = rtrim( $cacheDir, '/' ) . '/pages/' . $host . '/' . cwRenderPageStem( $uri ) . '.cwmb';
    return is_file( $path ) && filesize( $path ) > 0;
}

/** Drain up to $max entries from Redis cwrender:rewarm (queued by CFCachePurge on edit/move/etc). */
function cwRenderDrainRewarmQueue( int $max = 25 ): array {
    if ( !class_exists( Redis::class ) ) {
        return [];
    }
    try {
        $redis = new Redis();
        if ( !@$redis->connect( '127.0.0.1', 16381, 0.1, null, 0, 0.1 ) ) {
            return [];
        }
        $raw = $redis->sPop( 'cwrender:rewarm', $max );
        if ( !is_array( $raw ) ) {
            return [];
        }
        $out = [];
        foreach ( $raw as $entry ) {
            if ( !is_string( $entry ) || !str_contains( $entry, "\n" ) ) {
                continue;
            }
            [ $host, $uri ] = explode( "\n", $entry, 2 );
            $host = strtolower( trim( $host ) );
            $uri = trim( $uri );
            if ( cwRenderIsNozomiArticleHost( $host ) && str_starts_with( $uri, '/w/' ) ) {
                $out[] = [ 'host' => $host, 'uri' => $uri ];
            }
        }
        return $out;
    } catch ( Throwable $e ) {
        return [];
    }
}

function cwRenderReadStat( string $renderSocket ): ?array {
    if ( !file_exists( $renderSocket ) ) {
        return null;
    }
    $sock = @stream_socket_client( 'unix://' . $renderSocket, $errno, $errstr, 0.25 );
    if ( !is_resource( $sock ) ) {
        return null;
    }
    try {
        stream_set_timeout( $sock, 0, 250000 );
        if ( @fwrite( $sock, 'STAT' ) !== 4 ) {
            return null;
        }
        $raw = '';
        while ( !feof( $sock ) && strlen( $raw ) < 4096 ) {
            $chunk = @fread( $sock, 1024 );
            if ( $chunk === false || $chunk === '' ) {
                break;
            }
            $raw .= $chunk;
            if ( str_contains( $raw, "\n" ) ) {
                break;
            }
        }
        $raw = trim( $raw );
        if ( $raw === '' ) {
            return null;
        }
        $parsed = [ 'raw' => $raw ];
        foreach ( preg_split( '/\s+/', $raw ) ?: [] as $pair ) {
            $parts = explode( '=', $pair, 2 );
            if ( count( $parts ) === 2 ) {
                $val = $parts[1];
                $parsed[$parts[0]] = ctype_digit( $val ) ? (int)$val : $val;
            }
        }
        return $parsed;
    } finally {
        fclose( $sock );
    }
}

final class CwLoadGate {
    public function __construct(
        private readonly string $procRoot = '/proc',
        private readonly string $fpmPidFile = '/run/cloudwiki-native/php-fpm.pid',
        private readonly string $fpmSocket = '/run/cloudwiki-php/wiki.sock',
        private readonly string $renderSocket = '/run/cloudwiki-render/assemble.sock',
        private readonly string $maintenanceFile = '/var/lib/cloudwiki/native-maintenance.caddy',
        private readonly int $maxBusyFpm = 1,
        private readonly float $maxCpuPsi = 35.0,
        private readonly float $maxMemPsi = 2.0,
        private readonly int $minMemAvailMb = 384,
        private readonly float $maxLoad = 3.5,
        private readonly int $sampleWindowUs = 150000,
        private readonly string $poolMatch = 'pool wiki'
    ) {}

    public function assess(): array {
        $metrics = [];

        if ( $this->maintenanceFile !== '' && is_readable( $this->maintenanceFile ) ) {
            $maint = trim( (string)@file_get_contents( $this->maintenanceFile ) );
            if ( $maint !== '' && $maint !== '# online' ) {
                return [ 'ok' => false, 'reason' => 'maintenance', 'metrics' => $metrics ];
            }
        }

        if ( !file_exists( $this->renderSocket ) ) {
            return [ 'ok' => false, 'reason' => 'render_socket_missing', 'metrics' => $metrics ];
        }
        if ( !file_exists( $this->fpmSocket ) ) {
            return [ 'ok' => false, 'reason' => 'fpm_socket_missing', 'metrics' => $metrics ];
        }

        $memAvailKb = $this->readMemAvailableKb();
        if ( $memAvailKb !== null ) {
            $metrics['mem_avail_mb'] = round( $memAvailKb / 1024, 1 );
            if ( $memAvailKb < $this->minMemAvailMb * 1024 ) {
                return [ 'ok' => false, 'reason' => 'low_memory', 'metrics' => $metrics ];
            }
        }

        $memPsi = $this->readPsiAvg10( $this->procRoot . '/pressure/memory', 'full' );
        if ( $memPsi !== null ) {
            $metrics['mem_psi_full10'] = $memPsi;
            if ( $memPsi > $this->maxMemPsi ) {
                return [ 'ok' => false, 'reason' => 'memory_psi', 'metrics' => $metrics ];
            }
        }

        $cpuPsi = $this->readPsiAvg10( $this->procRoot . '/pressure/cpu', 'some' );
        if ( $cpuPsi !== null ) {
            $metrics['cpu_psi_some10'] = $cpuPsi;
            if ( $cpuPsi > $this->maxCpuPsi ) {
                return [ 'ok' => false, 'reason' => 'cpu_psi', 'metrics' => $metrics ];
            }
        }

        $load1 = $this->readLoad1();
        if ( $load1 !== null ) {
            $metrics['load1'] = $load1;
            if ( $load1 > $this->maxLoad ) {
                return [ 'ok' => false, 'reason' => 'loadavg', 'metrics' => $metrics ];
            }
        }

        $fpm = $this->sampleFpmPool();
        if ( $fpm === null ) {
            return [ 'ok' => false, 'reason' => 'fpm_pid_missing', 'metrics' => $metrics ];
        }
        $metrics['fpm_total'] = $fpm['total'];
        $metrics['fpm_busy'] = $fpm['busy'];
        if ( $fpm['busy'] > $this->maxBusyFpm ) {
            return [
                'ok' => false,
                'reason' => sprintf( 'fpm_busy:%d/%d', $fpm['busy'], $fpm['total'] ),
                'metrics' => $metrics,
            ];
        }

        return [ 'ok' => true, 'reason' => 'ready', 'metrics' => $metrics ];
    }

    private function readMemAvailableKb(): ?int {
        $raw = @file_get_contents( $this->procRoot . '/meminfo' );
        if ( !is_string( $raw ) ) {
            return null;
        }
        if ( preg_match( '/^MemAvailable:\s+([0-9]+)\s+kB$/m', $raw, $m ) === 1 ) {
            return (int)$m[1];
        }
        return null;
    }

    private function readPsiAvg10( string $path, string $kind ): ?float {
        $raw = @file_get_contents( $path );
        if ( !is_string( $raw ) ) {
            return null;
        }
        $pattern = '/^' . preg_quote( $kind, '/' ) . '\s+avg10=([0-9]+(?:\.[0-9]+)?)\b/m';
        if ( preg_match( $pattern, $raw, $m ) === 1 ) {
            return (float)$m[1];
        }
        return null;
    }

    private function readLoad1(): ?float {
        $raw = @file_get_contents( $this->procRoot . '/loadavg' );
        if ( !is_string( $raw ) ) {
            return null;
        }
        $parts = preg_split( '/\s+/', trim( $raw ) );
        return isset( $parts[0] ) && is_numeric( $parts[0] ) ? (float)$parts[0] : null;
    }

    private function sampleFpmPool(): ?array {
        if ( !is_readable( $this->fpmPidFile ) ) {
            return null;
        }
        $masterPid = (int)trim( (string)@file_get_contents( $this->fpmPidFile ) );
        if ( $masterPid <= 0 ) {
            return null;
        }
        $snap1 = $this->snapshotChildren( $masterPid );
        if ( $this->sampleWindowUs > 0 && $snap1 !== [] ) {
            usleep( $this->sampleWindowUs );
            $snap2 = $this->snapshotChildren( $masterPid );
        } else {
            $snap2 = $snap1;
        }
        $busy = 0;
        foreach ( $snap2 as $pid => $info ) {
            $activeState = in_array( $info['state'], [ 'R', 'D' ], true );
            $cpuAdvanced = isset( $snap1[$pid] ) && $info['ticks'] > $snap1[$pid]['ticks'];
            if ( $activeState || $cpuAdvanced ) {
                $busy++;
            }
        }
        return [ 'total' => count( $snap2 ), 'busy' => $busy ];
    }

    private function snapshotChildren( int $masterPid ): array {
        $entries = @scandir( $this->procRoot );
        if ( !is_array( $entries ) ) {
            return [];
        }
        $children = [];
        foreach ( $entries as $entry ) {
            if ( !ctype_digit( $entry ) ) {
                continue;
            }
            $stat = @file_get_contents( $this->procRoot . '/' . $entry . '/stat' );
            if ( !is_string( $stat ) ) {
                continue;
            }
            $rparen = strrpos( $stat, ')' );
            if ( $rparen === false ) {
                continue;
            }
            $fields = preg_split( '/\s+/', trim( substr( $stat, $rparen + 2 ) ) );
            if ( !is_array( $fields ) || count( $fields ) < 13 ) {
                continue;
            }
            if ( (int)$fields[1] !== $masterPid ) {
                continue;
            }
            $cmdline = @file_get_contents( $this->procRoot . '/' . $entry . '/cmdline' );
            if ( !is_string( $cmdline ) ) {
                continue;
            }
            $cmdline = str_replace( "\0", ' ', $cmdline );
            if ( $this->poolMatch !== '' && !str_contains( $cmdline, $this->poolMatch ) ) {
                continue;
            }
            $children[(int)$entry] = [
                'state' => $fields[0],
                'ticks' => (int)$fields[11] + (int)$fields[12],
            ];
        }
        return $children;
    }
}

final class CwFastCgiClient {
    private const VERSION_1 = 1;
    private const BEGIN_REQUEST = 1;
    private const END_REQUEST = 3;
    private const PARAMS = 4;
    private const STDIN = 5;
    private const STDOUT = 6;
    private const STDERR = 7;
    private const RESPONDER = 1;
    private const MAX_RESPONSE_BYTES = 8388608;

    public function __construct(
        private readonly string $socketPath,
        private readonly string $mediaWikiRoot = '/srv/cloudwiki/current/mediawiki',
        private readonly float $timeoutSeconds = 15.0
    ) {}

    public function getArticle( string $host, string $uri ): array {
        $resp = $this->requestOnce( $host, $uri );
        if ( in_array( $resp['status'], [ 301, 302, 307, 308 ], true ) ) {
            $loc = $resp['headers']['location'] ?? '';
            $prefix = 'https://' . $host . '/w/';
            if ( str_starts_with( $loc, $prefix )
                && !str_contains( $loc, '?' )
                && !str_contains( $loc, '#' )
            ) {
                $nextUri = substr( $loc, strlen( 'https://' . $host ) );
                if ( $nextUri !== $uri ) {
                    return $this->requestOnce( $host, $nextUri );
                }
            }
        }
        return $resp;
    }

    public function requestOnce( string $host, string $uri ): array {
        $start = microtime( true );
        $sock = @stream_socket_client(
            'unix://' . $this->socketPath,
            $errno,
            $errstr,
            min( 2.0, $this->timeoutSeconds )
        );
        if ( !is_resource( $sock ) ) {
            throw new RuntimeException( "FastCGI connect failed ($errno): $errstr" );
        }
        $sec = (int)$this->timeoutSeconds;
        $usec = (int)( ( $this->timeoutSeconds - $sec ) * 1_000_000 );
        stream_set_timeout( $sock, $sec, $usec );

        try {
            $docRoot = rtrim( $this->mediaWikiRoot, '/' );
            $params = [
                'GATEWAY_INTERFACE' => 'CGI/1.1',
                'REQUEST_METHOD' => 'GET',
                'SCRIPT_FILENAME' => $docRoot . '/index.php',
                'SCRIPT_NAME' => '/index.php',
                'DOCUMENT_ROOT' => $docRoot,
                'DOCUMENT_URI' => '/index.php',
                'REQUEST_URI' => $uri,
                'QUERY_STRING' => '',
                'SERVER_PROTOCOL' => 'HTTP/1.1',
                'SERVER_SOFTWARE' => 'cloudwiki-render-warmer',
                'REMOTE_ADDR' => '127.0.0.1',
                'REMOTE_PORT' => '0',
                'SERVER_ADDR' => '127.0.0.1',
                'SERVER_PORT' => '443',
                'SERVER_NAME' => $host,
                'HTTP_HOST' => $host,
                'HTTPS' => 'on',
                'HTTP_X_FORWARDED_PROTO' => 'https',
                'HTTP_USER_AGENT' => 'CloudWikiRenderWarmer/1.0',
            ];

            $payload = self::buildRecord( self::BEGIN_REQUEST, 1, pack( 'nCCCCCC', self::RESPONDER, 0, 0, 0, 0, 0, 0 ) );
            $encodedParams = self::encodeParams( $params );
            foreach ( str_split( $encodedParams, 32768 ) as $chunk ) {
                if ( $chunk !== '' ) {
                    $payload .= self::buildRecord( self::PARAMS, 1, $chunk );
                }
            }
            $payload .= self::buildRecord( self::PARAMS, 1, '' );
            $payload .= self::buildRecord( self::STDIN, 1, '' );

            self::writeAll( $sock, $payload );

            $stdout = '';
            $stderr = '';
            $ended = false;
            while ( !$ended && !feof( $sock ) ) {
                $hdr = self::readExact( $sock, 8, true );
                if ( $hdr === '' ) {
                    break;
                }
                $u = unpack( 'Cver/Ctype/nreq/nlen/Cpad/Cres', $hdr );
                if ( !is_array( $u ) ) {
                    throw new RuntimeException( 'Malformed FastCGI header' );
                }
                $content = $u['len'] > 0 ? self::readExact( $sock, (int)$u['len'], false ) : '';
                if ( $u['pad'] > 0 ) {
                    self::readExact( $sock, (int)$u['pad'], false );
                }
                if ( $u['type'] === self::STDOUT ) {
                    if ( strlen( $stdout ) + strlen( $content ) > self::MAX_RESPONSE_BYTES ) {
                        throw new RuntimeException( 'FastCGI response exceeded 8 MiB safety cap' );
                    }
                    $stdout .= $content;
                } elseif ( $u['type'] === self::STDERR ) {
                    if ( strlen( $stderr ) < 16384 ) {
                        $stderr .= $content;
                    }
                } elseif ( $u['type'] === self::END_REQUEST ) {
                    $ended = true;
                }
            }

            $parsed = self::parseCgiOutput( $stdout );
            $parsed['uri'] = $uri;
            $parsed['stderr'] = trim( $stderr );
            $parsed['duration_ms'] = (int)round( ( microtime( true ) - $start ) * 1000 );
            return $parsed;
        } finally {
            fclose( $sock );
        }
    }

    public static function encodeParams( array $params ): string {
        $out = '';
        foreach ( $params as $name => $value ) {
            $n = (string)$name;
            $v = (string)$value;
            $out .= self::encodeLength( strlen( $n ) ) . self::encodeLength( strlen( $v ) ) . $n . $v;
        }
        return $out;
    }

    public static function encodeLength( int $len ): string {
        return $len < 128 ? chr( $len ) : pack( 'N', $len | 0x80000000 );
    }

    public static function buildRecord( int $type, int $requestId, string $content ): string {
        $len = strlen( $content );
        $pad = ( 8 - ( $len % 8 ) ) % 8;
        return pack( 'CCnnCC', self::VERSION_1, $type, $requestId, $len, $pad, 0 )
            . $content
            . ( $pad > 0 ? str_repeat( "\0", $pad ) : '' );
    }

    public static function parseCgiOutput( string $stdout ): array {
        $sep = strpos( $stdout, "\r\n\r\n" );
        $sepLen = 4;
        if ( $sep === false ) {
            $sep = strpos( $stdout, "\n\n" );
            $sepLen = 2;
        }
        if ( $sep === false ) {
            return [
                'status' => 502,
                'headers' => [],
                'bytes' => strlen( $stdout ),
                'has_marker' => str_contains( $stdout, '<!--cw-body-' ),
                'public_cache' => false,
            ];
        }
        $rawHeaders = substr( $stdout, 0, $sep );
        $body = substr( $stdout, $sep + $sepLen );
        $status = 200;
        $headers = [];
        foreach ( preg_split( '/\r?\n/', $rawHeaders ) ?: [] as $line ) {
            $colon = strpos( $line, ':' );
            if ( $colon === false ) {
                if ( preg_match( '/^HTTP\/[0-9.]+\s+([0-9]{3})\b/', $line, $m ) === 1 ) {
                    $status = (int)$m[1];
                }
                continue;
            }
            $k = strtolower( trim( substr( $line, 0, $colon ) ) );
            $v = trim( substr( $line, $colon + 1 ) );
            if ( $k === 'status' && preg_match( '/^([0-9]{3})\b/', $v, $m ) === 1 ) {
                $status = (int)$m[1];
            }
            $headers[$k] = isset( $headers[$k] ) ? ( $headers[$k] . ', ' . $v ) : $v;
        }
        $cc = strtolower( $headers['cache-control'] ?? '' );
        return [
            'status' => $status,
            'headers' => $headers,
            'bytes' => strlen( $body ),
            'has_marker' => str_contains( $body, '<!--cw-body-' ),
            'public_cache' => str_contains( $cc, 's-maxage=' ),
        ];
    }

    private static function writeAll( $stream, string $bytes ): void {
        $len = strlen( $bytes );
        for ( $pos = 0; $pos < $len; $pos += $n ) {
            $n = @fwrite( $stream, substr( $bytes, $pos ) );
            if ( $n === false || $n === 0 ) {
                throw new RuntimeException( 'FastCGI socket write failed' );
            }
        }
    }

    private static function readExact( $stream, int $size, bool $allowCleanEof ): string {
        $buf = '';
        while ( strlen( $buf ) < $size ) {
            $chunk = @fread( $stream, $size - strlen( $buf ) );
            if ( $chunk === false || $chunk === '' ) {
                if ( $allowCleanEof && $buf === '' && feof( $stream ) ) {
                    return '';
                }
                $meta = stream_get_meta_data( $stream );
                if ( !empty( $meta['timed_out'] ) ) {
                    throw new RuntimeException( 'FastCGI read timed out' );
                }
                throw new RuntimeException( 'Incomplete FastCGI read' );
            }
            $buf .= $chunk;
        }
        return $buf;
    }
}

final class CwWarmerCheckpoint {
    public static function load( string $path ): array {
        if ( !is_file( $path ) ) {
            return self::empty();
        }
        $raw = @file_get_contents( $path );
        if ( !is_string( $raw ) || $raw === '' ) {
            return self::empty();
        }
        $decoded = json_decode( $raw, true );
        if ( !is_array( $decoded ) || ( $decoded['version'] ?? null ) !== 1 ) {
            return self::empty();
        }
        $decoded['cursor_wiki'] = is_string( $decoded['cursor_wiki'] ?? null ) ? $decoded['cursor_wiki'] : '';
        $decoded['cursor_page_id'] = is_int( $decoded['cursor_page_id'] ?? null ) ? $decoded['cursor_page_id'] : 0;
        $decoded['warmed'] = is_array( $decoded['warmed'] ?? null ) ? $decoded['warmed'] : [];
        $decoded['last_full_sweep_at'] = is_int( $decoded['last_full_sweep_at'] ?? null ) ? $decoded['last_full_sweep_at'] : 0;
        $decoded['last_summary'] = is_array( $decoded['last_summary'] ?? null ) ? $decoded['last_summary'] : [];
        return $decoded;
    }

    public static function save( string $path, array $state ): void {
        $dir = dirname( $path );
        if ( !is_dir( $dir ) && !mkdir( $dir, 0750, true ) && !is_dir( $dir ) ) {
            throw new RuntimeException( "Could not create state directory: $dir" );
        }
        $tmp = $path . '.tmp.' . getmypid();
        $json = json_encode( $state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );
        if ( file_put_contents( $tmp, $json ) === false || !rename( $tmp, $path ) ) {
            @unlink( $tmp );
            throw new RuntimeException( "Could not atomically write checkpoint: $path" );
        }
    }

    public static function empty(): array {
        return [
            'version' => 1,
            'cursor_wiki' => '',
            'cursor_page_id' => 0,
            'warmed' => [],
            'last_full_sweep_at' => 0,
            'last_summary' => [],
        ];
    }

    /** Order wiki keys cyclically starting at $cursorWiki. */
    public static function cyclicOrder( array $wikis, string $cursorWiki ): array {
        $names = array_keys( $wikis );
        sort( $names, SORT_STRING );
        if ( $cursorWiki === '' || $names === [] ) {
            return $names;
        }
        $split = 0;
        foreach ( $names as $idx => $name ) {
            if ( strcmp( $name, $cursorWiki ) >= 0 ) {
                $split = $idx;
                break;
            }
        }
        return array_merge( array_slice( $names, $split ), array_slice( $names, 0, $split ) );
    }

    public static function needsWarm(
        ?array $entry,
        int $pageLatest,
        int $now,
        int $ttlSeconds,
        bool $force,
        string $pass
    ): bool {
        if ( $force ) {
            return $pass === 'changed';
        }
        $revMismatch = !is_array( $entry ) || (int)( $entry['rev'] ?? 0 ) !== $pageLatest;
        if ( $pass === 'changed' ) {
            return $revMismatch;
        }
        if ( $revMismatch ) {
            return true;
        }
        $warmedAt = (int)( $entry['at'] ?? 0 );
        return ( $now - $warmedAt ) >= $ttlSeconds;
    }
}

function cwRenderDatabase(): PDO {
    $secretsPath = getenv( 'MW_SECRETS_FILE' ) ?: '/etc/cloudwiki/secrets/farm.json';
    $secrets = json_decode( (string)file_get_contents( $secretsPath ), true, 512, JSON_THROW_ON_ERROR );
    return new PDO(
        'mysql:host=' . ( getenv( 'MW_DB_HOST' ) ?: '127.0.0.1' ) .
            ';port=' . ( getenv( 'MW_DB_PORT' ) ?: '3307' ) . ';dbname=wikidb;charset=utf8mb4',
        getenv( 'MW_DB_USER' ) ?: 'mediawiki',
        (string)$secrets['db_password'],
        [
            PDO::ATTR_TIMEOUT => 3,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
}

/**
 * Return eligible public Citizen Nozomi wikis:
 *   [ dbname => [ 'host' => 'meta.nozomi.wiki', 'namespaces' => [ 0 => '', 10 => 'Template', ... ] ] ]
 */
function cwRenderDiscoverWikis( PDO $db, string $mediaWikiRoot, ?string $onlyWiki = null ): array {
    $sql = "SELECT w.wiki_dbname, w.wiki_url,
                   JSON_UNQUOTE(JSON_EXTRACT(s.s_settings, '$.wgDefaultSkin')) AS default_skin
            FROM cw_wikis w
            LEFT JOIN mw_settings s ON s.s_dbname = w.wiki_dbname
            WHERE w.wiki_deleted = 0 AND w.wiki_private = 0";
    $params = [];
    if ( $onlyWiki !== null && $onlyWiki !== '' ) {
        $sql .= ' AND w.wiki_dbname = ?';
        $params[] = $onlyWiki;
    }
    $sql .= ' ORDER BY w.wiki_dbname ASC';
    $stmt = $db->prepare( $sql );
    $stmt->execute( $params );

    $wikis = [];
    $mwRoot = rtrim( $mediaWikiRoot, '/' );
    foreach ( $stmt->fetchAll( PDO::FETCH_ASSOC ) as $row ) {
        $dbname = (string)$row['wiki_dbname'];
        if ( preg_match( '/^[a-z0-9][a-z0-9_]{0,63}$/D', $dbname ) !== 1 ) {
            continue;
        }
        if ( !in_array( strtolower( (string)( $row['default_skin'] ?? '' ) ), [ 'citizen', 'vector-2022', 'vector' ], true ) ) {
            continue;
        }
        $url = rtrim( (string)( $row['wiki_url'] ?? '' ), '/' );
        $host = parse_url( $url, PHP_URL_HOST );
        if ( !is_string( $host ) || $url !== 'https://' . $host || !cwRenderIsNozomiArticleHost( $host ) ) {
            continue;
        }
        if ( is_file( "$mwRoot/cw_cache/.provision-$dbname" ) ) {
            continue;
        }
        $wikis[$dbname] = [
            'host' => $host,
            'namespaces' => [ 0 => '' ],
        ];
    }

    if ( $wikis === [] ) {
        return [];
    }

    $nsRows = $db->query(
        'SELECT ns_dbname, ns_namespace_id, ns_namespace_name, ns_content
         FROM mw_namespaces
         WHERE ns_content = 1 OR ns_namespace_id = 0'
    )->fetchAll( PDO::FETCH_ASSOC );

    foreach ( $nsRows as $nsRow ) {
        $dbname = (string)$nsRow['ns_dbname'];
        if ( !isset( $wikis[$dbname] ) ) {
            continue;
        }
        $nsId = (int)$nsRow['ns_namespace_id'];
        $isContent = (int)$nsRow['ns_content'] === 1;
        if ( $nsId === 0 ) {
            if ( !$isContent ) {
                unset( $wikis[$dbname]['namespaces'][0] );
            }
        } elseif ( $isContent ) {
            $wikis[$dbname]['namespaces'][$nsId] = str_replace( ' ', '_', (string)$nsRow['ns_namespace_name'] );
        }
    }

    return array_filter( $wikis, static fn ( array $info ): bool => $info['namespaces'] !== [] );
}

function cwRenderFetchWikiPages( PDO $db, string $wiki, array $namespaceIds, int $afterPageId, int $limit = 500 ): array {
    if ( $namespaceIds === [] ) {
        return [];
    }
    $inList = implode( ',', array_map( 'intval', $namespaceIds ) );
    $sql = sprintf(
        'SELECT page_id, page_namespace, page_title, page_latest
         FROM `%s`.page
         WHERE page_is_redirect = 0 AND page_latest > 0 AND page_namespace IN (%s) AND page_id > %d
         ORDER BY page_id ASC
         LIMIT %d',
        $wiki,
        $inList,
        $afterPageId,
        $limit
    );
    return $db->query( $sql )->fetchAll( PDO::FETCH_ASSOC );
}

function cwRenderRunMain( array $argv ): int {
    $opts = getopt( '', [
        'state-dir:',
        'fpm-socket:',
        'render-socket:',
        'fpm-pid:',
        'maintenance-file:',
        'mediawiki-root:',
        'budget-seconds:',
        'ttl-seconds:',
        'error-cooldown-seconds:',
        'max-busy-fpm:',
        'max-cpu-psi:',
        'max-mem-psi:',
        'min-mem-avail-mb:',
        'max-load:',
        'pace-ms:',
        'wiki:',
        'limit:',
        'force',
        'dry-run',
        'status',
    ] );

    $stateDir = rtrim( (string)( $opts['state-dir'] ?? '/var/lib/cloudwiki-render-warmer' ), '/' );
    $checkpointPath = $stateDir . '/checkpoint.json';
    $lockPath = $stateDir . '/warmer.lock';
    $fpmSocket = (string)( $opts['fpm-socket'] ?? '/run/cloudwiki-php/wiki.sock' );
    $renderSocket = (string)( $opts['render-socket'] ?? '/run/cloudwiki-render/assemble.sock' );
    $fpmPid = (string)( $opts['fpm-pid'] ?? '/run/cloudwiki-native/php-fpm.pid' );
    $maintFile = (string)( $opts['maintenance-file'] ?? '/var/lib/cloudwiki/native-maintenance.caddy' );
    $mwRoot = (string)( $opts['mediawiki-root'] ?? ( getenv( 'MW_INSTALL_PATH' ) ?: '/srv/cloudwiki/current/mediawiki' ) );
    $budgetSeconds = max( 5, (int)( $opts['budget-seconds'] ?? 120 ) );
    $ttlSeconds = max( 60, (int)( $opts['ttl-seconds'] ?? 64800 ) );
    $errorCooldown = max( 60, (int)( $opts['error-cooldown-seconds'] ?? 3600 ) );
    $maxBusyFpm = max( 0, (int)( $opts['max-busy-fpm'] ?? 1 ) );
    $maxCpuPsi = (float)( $opts['max-cpu-psi'] ?? 35.0 );
    $maxMemPsi = (float)( $opts['max-mem-psi'] ?? 2.0 );
    $minMemAvailMb = max( 64, (int)( $opts['min-mem-avail-mb'] ?? 384 ) );
    $maxLoad = (float)( $opts['max-load'] ?? 3.5 );
    $paceMs = max( 0, (int)( $opts['pace-ms'] ?? 400 ) );
    $onlyWiki = isset( $opts['wiki'] ) ? (string)$opts['wiki'] : null;
    $limit = isset( $opts['limit'] ) ? max( 1, (int)$opts['limit'] ) : null;
    $force = isset( $opts['force'] );
    $dryRun = isset( $opts['dry-run'] );

    $gate = new CwLoadGate(
        '/proc',
        $fpmPid,
        $fpmSocket,
        $renderSocket,
        $maintFile,
        $maxBusyFpm,
        $maxCpuPsi,
        $maxMemPsi,
        $minMemAvailMb,
        $maxLoad
    );

    if ( isset( $opts['status'] ) ) {
        $cp = CwWarmerCheckpoint::load( $checkpointPath );
        $warmedCount = 0;
        foreach ( $cp['warmed'] as $pages ) {
            if ( is_array( $pages ) ) {
                $warmedCount += count( $pages );
            }
        }
        echo json_encode( [
            'gate' => $gate->assess(),
            'render_stat' => cwRenderReadStat( $renderSocket ),
            'checkpoint' => [
                'cursor_wiki' => $cp['cursor_wiki'],
                'cursor_page_id' => $cp['cursor_page_id'],
                'tracked_wikis' => count( $cp['warmed'] ),
                'tracked_pages' => $warmedCount,
                'last_full_sweep_at' => $cp['last_full_sweep_at'],
                'last_summary' => $cp['last_summary'],
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) . "\n";
        return 0;
    }

    $lockHandle = null;
    if ( !$dryRun ) {
        if ( !is_dir( $stateDir ) && !mkdir( $stateDir, 0750, true ) && !is_dir( $stateDir ) ) {
            fwrite( STDERR, "Could not create warmer state directory: $stateDir\n" );
            return 1;
        }
        $lockHandle = fopen( $lockPath, 'c' );
        if ( !$lockHandle || !flock( $lockHandle, LOCK_EX | LOCK_NB ) ) {
            echo json_encode( [ 'status' => 'skipped_locked' ], JSON_THROW_ON_ERROR ) . "\n";
            return 0;
        }
    }

    $stop = false;
    if ( function_exists( 'pcntl_async_signals' ) ) {
        pcntl_async_signals( true );
        $onSignal = static function () use ( &$stop ): void {
            $stop = true;
        };
        pcntl_signal( SIGTERM, $onSignal );
        pcntl_signal( SIGINT, $onSignal );
    }

    $startedAt = microtime( true );
    $deadline = $startedAt + $budgetSeconds;
    $checkpoint = CwWarmerCheckpoint::load( $checkpointPath );
    $db = cwRenderDatabase();
    $wikis = cwRenderDiscoverWikis( $db, $mwRoot, $onlyWiki );

    if ( $onlyWiki === null ) {
        foreach ( array_keys( $checkpoint['warmed'] ) as $trackedWiki ) {
            if ( !isset( $wikis[$trackedWiki] ) ) {
                unset( $checkpoint['warmed'][$trackedWiki] );
            }
        }
    }

    $statBefore = cwRenderReadStat( $renderSocket );
    $fcgi = new CwFastCgiClient( $fpmSocket, $mwRoot, 15.0 );

    $summary = [
        'eligible_wikis' => count( $wikis ),
        'scanned_pages' => 0,
        'already_warm' => 0,
        'candidates' => 0,
        'warmed_ok' => 0,
        'warmed_non200' => 0,
        'marker_fallbacks' => 0,
        'errors' => 0,
        'gate_pauses' => 0,
        'last_gate_reason' => 'ready',
        'stopped_reason' => 'completed',
    ];

    $startCursorWiki = $onlyWiki !== null ? $onlyWiki : $checkpoint['cursor_wiki'];
    $startCursorPage = $onlyWiki !== null ? 0 : $checkpoint['cursor_page_id'];
    $interrupted = false;
    $resumeWiki = '';
    $resumePageId = 0;
    $unsavedWarms = 0;

    $passes = $force ? [ 'changed' ] : [ 'changed', 'expiring' ];
    $cacheDir = '/var/cache/private/cloudwiki-render';

    // Drain immediate re-warm queue (populated by CFCachePurge on edit/move/undelete/purge).
    $summary['rewarm_drained'] = 0;
    if ( !$dryRun && $onlyWiki === null ) {
        $queued = cwRenderDrainRewarmQueue( 25 );
        foreach ( $queued as $item ) {
            if ( $stop || microtime( true ) >= $deadline ) {
                break;
            }
            $gateState = $gate->assess();
            $summary['last_gate_reason'] = $gateState['reason'];
            if ( !$gateState['ok'] ) {
                $summary['gate_pauses']++;
                break;
            }
            try {
                $resp = $fcgi->getArticle( $item['host'], $item['uri'] );
                $summary['rewarm_drained']++;
                if ( $resp['status'] === 200 && !$resp['has_marker'] ) {
                    $summary['warmed_ok']++;
                } elseif ( $resp['has_marker'] ) {
                    $summary['marker_fallbacks']++;
                } else {
                    $summary['warmed_non200']++;
                }
            } catch ( Throwable $err ) {
                $summary['errors']++;
            }
        }
    }

    foreach ( $passes as $passIndex => $pass ) {
        $order = CwWarmerCheckpoint::cyclicOrder( $wikis, $startCursorWiki );
        foreach ( $order as $orderIdx => $wiki ) {
            $info = $wikis[$wiki];
            $nsMap = $info['namespaces'];
            $nsIds = array_keys( $nsMap );
            $initialAfter = ( $orderIdx === 0 && $wiki === $startCursorWiki ) ? $startCursorPage : 0;
            $afterId = $initialAfter;
            $seenIds = [];
            $fullWikiScan = ( $initialAfter === 0 );

            while ( true ) {
                if ( $stop ) {
                    $interrupted = true;
                    $resumeWiki = $wiki;
                    $resumePageId = $afterId;
                    $summary['stopped_reason'] = 'signal';
                    break 3;
                }
                if ( microtime( true ) >= $deadline ) {
                    $interrupted = true;
                    $resumeWiki = $wiki;
                    $resumePageId = $afterId;
                    $summary['stopped_reason'] = 'budget_reached';
                    break 3;
                }

                $rows = cwRenderFetchWikiPages( $db, $wiki, $nsIds, $afterId, 500 );
                if ( $rows === [] ) {
                    break;
                }

                foreach ( $rows as $row ) {
                    $pageId = (int)$row['page_id'];
                    $ns = (int)$row['page_namespace'];
                    $title = (string)$row['page_title'];
                    $rev = (int)$row['page_latest'];
                    $seenIds[$pageId] = true;

                    if ( $passIndex === 0 ) {
                        $summary['scanned_pages']++;
                    }

                    $existing = $checkpoint['warmed'][$wiki][(string)$pageId] ?? null;
                    $now = time();
                    $uri = cwRenderArticleUri( $ns, $nsMap[$ns] ?? '', $title );
                    $bundleMissing = ( $passIndex === 0 && !cwRenderBundleExists( $cacheDir, $info['host'], $uri ) );
                    if ( !$bundleMissing && !CwWarmerCheckpoint::needsWarm( $existing, $rev, $now, $ttlSeconds, $force, $pass ) ) {
                        if ( $passIndex === 0 && is_array( $existing ) && (int)( $existing['rev'] ?? 0 ) === $rev && ( $now - (int)( $existing['at'] ?? 0 ) ) < $ttlSeconds ) {
                            $summary['already_warm']++;
                        }
                        $afterId = $pageId;
                        continue;
                    }

                    $summary['candidates']++;

                    if ( $dryRun ) {
                        $gateNow = $gate->assess();
                        $summary['last_gate_reason'] = $gateNow['reason'];
                        echo json_encode( [
                            'dry_run' => true,
                            'pass' => $pass,
                            'wiki' => $wiki,
                            'page_id' => $pageId,
                            'rev' => $rev,
                            'url' => 'https://' . $info['host'] . $uri,
                            'gate' => $gateNow,
                        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) . "\n";
                        $afterId = $pageId;
                        if ( $limit !== null && $summary['candidates'] >= $limit ) {
                            $interrupted = true;
                            $resumeWiki = $wiki;
                            $resumePageId = $afterId;
                            $summary['stopped_reason'] = 'limit_reached';
                            break 4;
                        }
                        continue;
                    }

                    // Wait until load gate clears or run budget expires.
                    $backoffSeconds = 1;
                    $savedOnPause = false;
                    while ( true ) {
                        if ( $stop ) {
                            $interrupted = true;
                            $resumeWiki = $wiki;
                            $resumePageId = $afterId;
                            $summary['stopped_reason'] = 'signal';
                            break 5;
                        }
                        $gateState = $gate->assess();
                        $summary['last_gate_reason'] = $gateState['reason'];
                        if ( $gateState['ok'] ) {
                            break;
                        }
                        $summary['gate_pauses']++;
                        if ( !$savedOnPause ) {
                            $checkpoint['cursor_wiki'] = $wiki;
                            $checkpoint['cursor_page_id'] = $afterId;
                            CwWarmerCheckpoint::save( $checkpointPath, $checkpoint );
                            $unsavedWarms = 0;
                            $savedOnPause = true;
                        }
                        if ( microtime( true ) + $backoffSeconds >= $deadline ) {
                            $interrupted = true;
                            $resumeWiki = $wiki;
                            $resumePageId = $afterId;
                            $summary['stopped_reason'] = 'paused_until_budget:' . $gateState['reason'];
                            break 5;
                        }
                        sleep( $backoffSeconds );
                        $backoffSeconds = min( 5, $backoffSeconds * 2 );
                    }

                    try {
                        $resp = $fcgi->getArticle( $info['host'], $uri );
                        if ( $resp['status'] === 200 && !$resp['has_marker'] ) {
                            $summary['warmed_ok']++;
                            $checkpoint['warmed'][$wiki][(string)$pageId] = [
                                'rev' => $rev,
                                'at' => time(),
                            ];
                        } else {
                            if ( $resp['has_marker'] ) {
                                $summary['marker_fallbacks']++;
                            } else {
                                $summary['warmed_non200']++;
                            }
                            $checkpoint['warmed'][$wiki][(string)$pageId] = [
                                'rev' => $rev,
                                'at' => time() - $ttlSeconds + $errorCooldown,
                                'status' => $resp['status'],
                            ];
                        }
                        $unsavedWarms++;
                        $afterId = $pageId;

                        if ( $unsavedWarms >= 10 ) {
                            $checkpoint['cursor_wiki'] = $wiki;
                            $checkpoint['cursor_page_id'] = $afterId;
                            CwWarmerCheckpoint::save( $checkpointPath, $checkpoint );
                            $unsavedWarms = 0;
                        }

                        if ( $limit !== null && ( $summary['warmed_ok'] + $summary['warmed_non200'] + $summary['marker_fallbacks'] ) >= $limit ) {
                            $interrupted = true;
                            $resumeWiki = $wiki;
                            $resumePageId = $afterId;
                            $summary['stopped_reason'] = 'limit_reached';
                            break 4;
                        }

                        $sleepMs = min( 3000, max( $paceMs, $resp['duration_ms'] * 2 ) );
                        if ( $sleepMs > 0 && microtime( true ) + ( $sleepMs / 1000 ) < $deadline ) {
                            usleep( $sleepMs * 1000 );
                        }
                    } catch ( Throwable $err ) {
                        $summary['errors']++;
                        fwrite( STDERR, sprintf( "warmer error on %s#%d (%s): %s\n", $wiki, $pageId, $uri, $err->getMessage() ) );
                        $afterId = $pageId;
                        sleep( 1 );
                    }
                }

                // If we started mid-wiki on the first wiki, wrap around to 0..initialAfter for that wiki too.
                if ( count( $rows ) < 500 ) {
                    break;
                }
            }

            // If we started at page_id > 0 on the starting wiki, also check 0..initialAfter so no page is missed.
            if ( !$interrupted && $initialAfter > 0 ) {
                $wrapAfter = 0;
                while ( $wrapAfter < $initialAfter ) {
                    if ( $stop || microtime( true ) >= $deadline ) {
                        $interrupted = true;
                        $resumeWiki = $wiki;
                        $resumePageId = $wrapAfter;
                        $summary['stopped_reason'] = $stop ? 'signal' : 'budget_reached';
                        break 3;
                    }
                    $rows = cwRenderFetchWikiPages( $db, $wiki, $nsIds, $wrapAfter, 500 );
                    if ( $rows === [] ) {
                        break;
                    }
                    foreach ( $rows as $row ) {
                        $pageId = (int)$row['page_id'];
                        if ( $pageId > $initialAfter ) {
                            break 2;
                        }
                        $ns = (int)$row['page_namespace'];
                        $title = (string)$row['page_title'];
                        $rev = (int)$row['page_latest'];
                        if ( $passIndex === 0 ) {
                            $summary['scanned_pages']++;
                        }
                        $existing = $checkpoint['warmed'][$wiki][(string)$pageId] ?? null;
                        $now = time();
                        $uri = cwRenderArticleUri( $ns, $nsMap[$ns] ?? '', $title );
                        $bundleMissing = ( $passIndex === 0 && !cwRenderBundleExists( $cacheDir, $info['host'], $uri ) );
                        if ( !$bundleMissing && !CwWarmerCheckpoint::needsWarm( $existing, $rev, $now, $ttlSeconds, $force, $pass ) ) {
                            if ( $passIndex === 0 && is_array( $existing ) && (int)( $existing['rev'] ?? 0 ) === $rev && ( $now - (int)( $existing['at'] ?? 0 ) ) < $ttlSeconds ) {
                                $summary['already_warm']++;
                            }
                            $wrapAfter = $pageId;
                            continue;
                        }
                        $summary['candidates']++;
                        if ( $dryRun ) {
                            $wrapAfter = $pageId;
                            continue;
                        }
                        $backoffSeconds = 1;
                        while ( true ) {
                            $gateState = $gate->assess();
                            $summary['last_gate_reason'] = $gateState['reason'];
                            if ( $gateState['ok'] ) {
                                break;
                            }
                            $summary['gate_pauses']++;
                            if ( microtime( true ) + $backoffSeconds >= $deadline ) {
                                $interrupted = true;
                                $resumeWiki = $wiki;
                                $resumePageId = $wrapAfter;
                                $summary['stopped_reason'] = 'paused_until_budget:' . $gateState['reason'];
                                break 5;
                            }
                            sleep( $backoffSeconds );
                            $backoffSeconds = min( 5, $backoffSeconds * 2 );
                        }
                        try {
                            $resp = $fcgi->getArticle( $info['host'], $uri );
                            if ( $resp['status'] === 200 && !$resp['has_marker'] ) {
                                $summary['warmed_ok']++;
                                $checkpoint['warmed'][$wiki][(string)$pageId] = [ 'rev' => $rev, 'at' => time() ];
                            } else {
                                $summary['warmed_non200']++;
                                $checkpoint['warmed'][$wiki][(string)$pageId] = [
                                    'rev' => $rev,
                                    'at' => time() - $ttlSeconds + $errorCooldown,
                                    'status' => $resp['status'],
                                ];
                            }
                            $wrapAfter = $pageId;
                            if ( $limit !== null && ( $summary['warmed_ok'] + $summary['warmed_non200'] + $summary['marker_fallbacks'] ) >= $limit ) {
                                $interrupted = true;
                                $resumeWiki = $wiki;
                                $resumePageId = $wrapAfter;
                                $summary['stopped_reason'] = 'limit_reached';
                                break 4;
                            }
                            $sleepMs = min( 3000, max( $paceMs, $resp['duration_ms'] * 2 ) );
                            if ( $sleepMs > 0 && microtime( true ) + ( $sleepMs / 1000 ) < $deadline ) {
                                usleep( $sleepMs * 1000 );
                            }
                        } catch ( Throwable $err ) {
                            $summary['errors']++;
                            $wrapAfter = $pageId;
                        }
                    }
                    if ( count( $rows ) < 500 ) {
                        break;
                    }
                }
            }

            // Prune deleted/redirected page IDs when we scanned the entire wiki cleanly.
            if ( $fullWikiScan && !$dryRun && isset( $checkpoint['warmed'][$wiki] ) && is_array( $checkpoint['warmed'][$wiki] ) ) {
                foreach ( array_keys( $checkpoint['warmed'][$wiki] ) as $trackedPageId ) {
                    if ( !isset( $seenIds[(int)$trackedPageId] ) ) {
                        unset( $checkpoint['warmed'][$wiki][$trackedPageId] );
                    }
                }
            }
        }
        // Pass 2 starts clean if Pass 1 completed uninterrupted.
        $startCursorWiki = '';
        $startCursorPage = 0;
    }

    $statAfter = cwRenderReadStat( $renderSocket );
    if ( is_array( $statBefore ) && is_array( $statAfter ) ) {
        $summary['render_public_hits_delta'] = (int)( $statAfter['public_hits'] ?? 0 ) - (int)( $statBefore['public_hits'] ?? 0 );
        $summary['render_public_misses_delta'] = (int)( $statAfter['public_misses'] ?? 0 ) - (int)( $statBefore['public_misses'] ?? 0 );
    }
    $summary['duration_ms'] = (int)round( ( microtime( true ) - $startedAt ) * 1000 );
    $summary['updated_at'] = time();

    if ( !$dryRun ) {
        if ( $interrupted ) {
            $checkpoint['cursor_wiki'] = $resumeWiki;
            $checkpoint['cursor_page_id'] = $resumePageId;
        } else {
            $checkpoint['cursor_wiki'] = '';
            $checkpoint['cursor_page_id'] = 0;
            if ( $onlyWiki === null && !$force && $limit === null ) {
                $checkpoint['last_full_sweep_at'] = time();
            }
        }
        $checkpoint['last_summary'] = $summary;
        CwWarmerCheckpoint::save( $checkpointPath, $checkpoint );
        if ( is_resource( $lockHandle ) ) {
            flock( $lockHandle, LOCK_UN );
            fclose( $lockHandle );
        }
    }

    echo json_encode( $summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES ) . "\n";
    return 0;
}

if ( isset( $argv ) && realpath( $_SERVER['SCRIPT_FILENAME'] ?? '' ) === __FILE__ ) {
    exit( cwRenderRunMain( $argv ) );
}
