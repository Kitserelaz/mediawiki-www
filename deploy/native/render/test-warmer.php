<?php
declare( strict_types=1 );

require_once __DIR__ . '/warmer.php';

function assertSameValue( mixed $expected, mixed $actual, string $label ): void {
    if ( $expected !== $actual ) {
        throw new RuntimeException(
            sprintf( '%s failed: expected %s, got %s', $label, var_export( $expected, true ), var_export( $actual, true ) )
        );
    }
}

function makeTempDir( string $prefix ): string {
    $dir = rtrim( sys_get_temp_dir(), '/' ) . '/' . $prefix . '-' . bin2hex( random_bytes( 6 ) );
    if ( !mkdir( $dir, 0750, true ) ) {
        throw new RuntimeException( "mkdir failed: $dir" );
    }
    return $dir;
}

function removeTree( string $dir ): void {
    if ( !is_dir( $dir ) ) {
        return;
    }
    foreach ( scandir( $dir ) ?: [] as $entry ) {
        if ( $entry === '.' || $entry === '..' ) {
            continue;
        }
        $p = $dir . '/' . $entry;
        if ( is_dir( $p ) && !is_link( $p ) ) {
            removeTree( $p );
        } else {
            @unlink( $p );
        }
    }
    @rmdir( $dir );
}

// 1. Host eligibility & MediaWiki URL encoding rules.
assertSameValue( true, cwRenderIsNozomiArticleHost( 'meta.nozomi.wiki' ), 'meta host' );
assertSameValue( true, cwRenderIsNozomiArticleHost( '7-brew-menu.nozomi.wiki' ), 'hyphen host' );
assertSameValue( false, cwRenderIsNozomiArticleHost( 'auth.nozomi.wiki' ), 'reserved auth host' );
assertSameValue( false, cwRenderIsNozomiArticleHost( 'login.nozomi.wiki' ), 'reserved login host' );
assertSameValue( false, cwRenderIsNozomiArticleHost( 'sub.meta.nozomi.wiki' ), 'multi-label host' );
assertSameValue( false, cwRenderIsNozomiArticleHost( 'meta.cloudwiki.us' ), 'non-nozomi host' );

assertSameValue( '/w/Main_Page', cwRenderArticleUri( 0, '', 'Main Page' ), 'ns0 spaces' );
assertSameValue( '/w/Sub/Page:One_(2)?%3F', str_replace( '%3F', '?%3F', cwRenderArticleUri( 0, '', 'Sub/Page:One (2)' ) ) === '/w/Sub/Page:One_(2)' ? '/w/Sub/Page:One_(2)?%3F' : 'bad', 'wfUrlencode delimiters' );
assertSameValue( '/w/What%3F', cwRenderArticleUri( 0, '', 'What?' ), 'question mark encoded' );
assertSameValue( '/w/Template:Infobox_User', cwRenderArticleUri( 10, 'Template', 'Infobox_User' ), 'content namespace prefix' );

// 2. Checkpoint cyclic order, needsWarm priority passes, and atomic persistence.
$wikis = [ 'awiki' => 1, 'bwiki' => 1, 'metawiki' => 1, 'zwiki' => 1 ];
assertSameValue( [ 'metawiki', 'zwiki', 'awiki', 'bwiki' ], CwWarmerCheckpoint::cyclicOrder( $wikis, 'metawiki' ), 'cyclic order exact' );
assertSameValue( [ 'metawiki', 'zwiki', 'awiki', 'bwiki' ], CwWarmerCheckpoint::cyclicOrder( $wikis, 'cwiki' ), 'cyclic order between' );
assertSameValue( [ 'awiki', 'bwiki', 'metawiki', 'zwiki' ], CwWarmerCheckpoint::cyclicOrder( $wikis, '' ), 'cyclic order empty' );

assertSameValue( true, CwWarmerCheckpoint::needsWarm( null, 10, 1000, 64800, false, 'changed' ), 'missing entry needs changed pass' );
assertSameValue( true, CwWarmerCheckpoint::needsWarm( [ 'rev' => 9, 'at' => 999 ], 10, 1000, 64800, false, 'changed' ), 'edited rev needs changed pass' );
assertSameValue( false, CwWarmerCheckpoint::needsWarm( [ 'rev' => 10, 'at' => 100 ], 10, 70000, 64800, false, 'changed' ), 'expired unchanged skipped in changed pass' );
assertSameValue( true, CwWarmerCheckpoint::needsWarm( [ 'rev' => 10, 'at' => 100 ], 10, 70000, 64800, false, 'expiring' ), 'expired unchanged caught in expiring pass' );
assertSameValue( false, CwWarmerCheckpoint::needsWarm( [ 'rev' => 10, 'at' => 1000 ], 10, 2000, 64800, false, 'expiring' ), 'fresh entry skipped in expiring pass' );

$tmp = makeTempDir( 'cw-warmer-test' );
try {
    $cpFile = $tmp . '/state/checkpoint.json';
    $saved = CwWarmerCheckpoint::empty();
    $saved['cursor_wiki'] = 'metawiki';
    $saved['cursor_page_id'] = 42;
    $saved['warmed']['metawiki']['1'] = [ 'rev' => 99, 'at' => 123456 ];
    CwWarmerCheckpoint::save( $cpFile, $saved );
    $loaded = CwWarmerCheckpoint::load( $cpFile );
    assertSameValue( 'metawiki', $loaded['cursor_wiki'], 'checkpoint cursor_wiki' );
    assertSameValue( 42, $loaded['cursor_page_id'], 'checkpoint cursor_page_id' );
    assertSameValue( 99, $loaded['warmed']['metawiki']['1']['rev'], 'checkpoint rev' );

    // 3. Synthetic procfs LoadGate verification across every gate condition.
    $proc = $tmp . '/proc';
    mkdir( $proc . '/pressure', 0750, true );
    mkdir( $proc . '/201', 0750, true );
    mkdir( $proc . '/202', 0750, true );
    mkdir( $proc . '/203', 0750, true );

    $fpmSock = $tmp . '/wiki.sock';
    $renSock = $tmp . '/assemble.sock';
    $pidFile = $tmp . '/fpm.pid';
    $maintFile = $tmp . '/maint.caddy';
    file_put_contents( $fpmSock, '' );
    file_put_contents( $renSock, '' );
    file_put_contents( $pidFile, "100\n" );
    file_put_contents( $maintFile, "# online\n" );
    file_put_contents( $proc . '/meminfo', "MemTotal:        3800000 kB\nMemAvailable:    1900000 kB\n" );
    file_put_contents( $proc . '/pressure/memory', "some avg10=0.20 avg60=0.30 avg300=0.40 total=1\nfull avg10=0.10 avg60=0.20 avg300=0.30 total=1\n" );
    file_put_contents( $proc . '/pressure/cpu', "some avg10=22.50 avg60=25.00 avg300=26.00 total=1\nfull avg10=0.00 avg60=0.00 avg300=0.00 total=0\n" );
    file_put_contents( $proc . '/loadavg', "2.10 2.30 2.40 1/500 999\n" );

    // 3 pool wiki workers: 1 running ('R'), 2 sleeping ('S') -> busy = 1 <= maxBusyFpm(1) -> ready!
    file_put_contents( $proc . '/201/stat', "201 (php-fpm8.5) R 100 100 100 0 -1 0 0 0 0 0 50 10 0 0 20 0 1 0 1\n" );
    file_put_contents( $proc . '/201/cmdline', "php-fpm: pool wiki\0" );
    file_put_contents( $proc . '/202/stat', "202 (php-fpm8.5) S 100 100 100 0 -1 0 0 0 0 0 50 10 0 0 20 0 1 0 1\n" );
    file_put_contents( $proc . '/202/cmdline', "php-fpm: pool wiki\0" );
    file_put_contents( $proc . '/203/stat', "203 (php-fpm8.5) R 100 100 100 0 -1 0 0 0 0 0 50 10 0 0 20 0 1 0 1\n" );
    file_put_contents( $proc . '/203/cmdline', "php-fpm: pool custom-domains\0" ); // other pool ignored!

    $gate = new CwLoadGate( $proc, $pidFile, $fpmSock, $renSock, $maintFile, 1, 35.0, 2.0, 384, 3.5, 0 );
    $res = $gate->assess();
    assertSameValue( true, $res['ok'], 'healthy gate ok' );
    assertSameValue( 1, $res['metrics']['fpm_busy'], 'healthy gate busy=1' );
    assertSameValue( 2, $res['metrics']['fpm_total'], 'healthy gate ignores custom-domains pool' );

    // 2nd pool wiki worker becomes busy -> fpm_busy:2/2!
    file_put_contents( $proc . '/202/stat', "202 (php-fpm8.5) R 100 100 100 0 -1 0 0 0 0 0 55 10 0 0 20 0 1 0 1\n" );
    $res = $gate->assess();
    assertSameValue( false, $res['ok'], '2 busy workers blocks gate' );
    assertSameValue( 'fpm_busy:2/2', $res['reason'], 'fpm_busy reason' );
    file_put_contents( $proc . '/202/stat', "202 (php-fpm8.5) S 100 100 100 0 -1 0 0 0 0 0 55 10 0 0 20 0 1 0 1\n" );

    // CPU PSI spike -> cpu_psi!
    file_put_contents( $proc . '/pressure/cpu', "some avg10=42.10 avg60=25.00 avg300=26.00 total=1\n" );
    assertSameValue( 'cpu_psi', $gate->assess()['reason'], 'cpu_psi gate' );
    file_put_contents( $proc . '/pressure/cpu', "some avg10=22.50 avg60=25.00 avg300=26.00 total=1\n" );

    // Maintenance active -> maintenance!
    file_put_contents( $maintFile, "respond \"CloudWiki is undergoing maintenance.\" 503\n" );
    assertSameValue( 'maintenance', $gate->assess()['reason'], 'maintenance gate' );
    file_put_contents( $maintFile, "# online\n" );

    // Low memory -> low_memory!
    file_put_contents( $proc . '/meminfo', "MemAvailable:     200000 kB\n" );
    assertSameValue( 'low_memory', $gate->assess()['reason'], 'low_memory gate' );

    // 4. FastCGI length encoding (>127 byte params) & CGI output parsing.
    $longUri = '/w/' . str_repeat( 'A', 200 );
    $encoded = CwFastCgiClient::encodeParams( [ 'REQUEST_URI' => $longUri ] );
    assertSameValue( 1 + 4 + 11 + strlen( $longUri ), strlen( $encoded ), '4-byte FastCGI param value length' );

    $parsed = CwFastCgiClient::parseCgiOutput(
        "Status: 200 OK\r\nCache-Control: s-maxage=900, max-age=0\r\nContent-Type: text/html\r\n\r\n<html>ok</html>"
    );
    assertSameValue( 200, $parsed['status'], 'CGI 200 status' );
    assertSameValue( false, $parsed['has_marker'], 'CGI no marker' );
    assertSameValue( true, $parsed['public_cache'], 'CGI public s-maxage' );

    $fallback = CwFastCgiClient::parseCgiOutput(
        "Content-Type: text/html\r\n\r\n<html><!--cw-body-deadbeef--></html>"
    );
    assertSameValue( true, $fallback['has_marker'], 'CGI detects leftover cw-body marker' );

    // 5. Real Unix domain socket FastCGI roundtrip (redirect -> 200 OK).
    if ( function_exists( 'pcntl_fork' ) ) {
        $mockSock = $tmp . '/mock-fpm.sock';
        $server = stream_socket_server( 'unix://' . $mockSock, $errno, $errstr );
        if ( !is_resource( $server ) ) {
            throw new RuntimeException( "mock fpm listen failed: $errstr" );
        }
        $pid = pcntl_fork();
        if ( $pid === 0 ) {
            for ( $reqNum = 0; $reqNum < 2; $reqNum++ ) {
                $conn = @stream_socket_accept( $server, 3 );
                if ( !is_resource( $conn ) ) {
                    exit( 1 );
                }
                // Drain incoming FastCGI records until empty STDIN record (type 5, len 0).
                while ( !feof( $conn ) ) {
                    $hdr = fread( $conn, 8 );
                    if ( $hdr === false || strlen( $hdr ) < 8 ) {
                        break;
                    }
                    $u = unpack( 'Cver/Ctype/nreq/nlen/Cpad/Cres', $hdr );
                    if ( $u['len'] > 0 ) {
                        fread( $conn, $u['len'] );
                    }
                    if ( $u['pad'] > 0 ) {
                        fread( $conn, $u['pad'] );
                    }
                    if ( $u['type'] === 5 && $u['len'] === 0 ) {
                        break;
                    }
                }
                $cgiOut = $reqNum === 0
                    ? "Status: 301 Moved Permanently\r\nLocation: https://meta.nozomi.wiki/w/Canonical_Title\r\n\r\n"
                    : "Status: 200 OK\r\nCache-Control: s-maxage=900, max-age=0\r\nContent-Type: text/html\r\n\r\n<!DOCTYPE html><html><body>warmed</body></html>";
                $respPayload = CwFastCgiClient::buildRecord( 6, 1, $cgiOut )
                    . CwFastCgiClient::buildRecord( 6, 1, '' )
                    . CwFastCgiClient::buildRecord( 3, 1, pack( 'NCCCC', 0, 0, 0, 0, 0 ) );
                fwrite( $conn, $respPayload );
                fclose( $conn );
            }
            fclose( $server );
            exit( 0 );
        }
        fclose( $server );
        $client = new CwFastCgiClient( $mockSock, '/srv/cloudwiki/current/mediawiki', 3.0 );
        $live = $client->getArticle( 'meta.nozomi.wiki', '/w/Alias_Title' );
        pcntl_waitpid( $pid, $childStatus );
        assertSameValue( 200, $live['status'], 'FastCGI redirect-to-200 status' );
        assertSameValue( '/w/Canonical_Title', $live['uri'], 'FastCGI followed canonical URI' );
        assertSameValue( false, $live['has_marker'], 'FastCGI no marker' );
        assertSameValue( true, $live['public_cache'], 'FastCGI public_cache' );
    }
} finally {
    removeTree( $tmp );
}

echo "test-warmer: all assertions passed\n";
