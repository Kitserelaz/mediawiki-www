<?php

declare( strict_types=1 );

require_once __DIR__ . '/sitemap-support.php';

header( 'Cache-Control: private, no-store' );
header( 'X-Content-Type-Options: nosniff' );
$host = strtolower( $_SERVER['CLOUDWIKI_SITEMAP_HOST'] ?? '' );
$path = parse_url( $_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH );
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ( !sitemapHostname( $host ) || !in_array( $method, [ 'GET', 'HEAD' ], true )
	|| !is_string( $path ) || !preg_match( '~^/(robots\.txt|sitemap\.xml|sitemap-[a-f0-9]{16}-[0-9]+\.xml\.gz)$~D', $path )
) {
	http_response_code( 404 );
	return;
}

try {
	$sites = iterator_to_array( sitemapSites( sitemapDatabase(), $host ) );
} catch ( Throwable $error ) {
	error_log( 'CloudWiki sitemap eligibility lookup failed (' . get_class( $error ) . ').' );
	http_response_code( 503 );
	return;
}

$directory = count( $sites ) === 1 ? CLOUDWIKI_SITEMAPS . '/' . array_key_first( $sites ) : null;
$manifest = $directory === null ? [] : sitemapManifest( $directory );
$current = ( $manifest['canonical'] ?? null ) === "https://$host";
if ( $path === '/robots.txt' ) {
	header( 'Cloudflare-CDN-Cache-Control: public, max-age=3600, must-revalidate' );
	header( 'Content-Type: text/plain; charset=UTF-8' );
	if ( $method === 'GET' ) {
		echo "User-agent: *\n";
		if ( $directory === null ) {
			echo "Disallow: /\n";
		} else {
			echo "Crawl-delay: 5\n";
			// Named groups do not inherit the wildcard group's login restrictions.
			$loginRules = '';
			// Robots paths are case-sensitive. Cover article and index.php URLs.
			foreach ( [ 'UserLogin', 'Userlogin', 'Login' ] as $alias ) {
				foreach ( [ ':', '%3A' ] as $separator ) {
					$title = "Special$separator$alias";
					$loginRules .= "Disallow: /w/$title\n";
					$loginRules .= "Disallow: /wiki/$title\n";
					$loginRules .= "Disallow: /*index.php/$title\n";
					$loginRules .= "Disallow: /*index.php?*title=$title\n";
				}
			}
			echo $loginRules;
			if ( $current ) {
				echo "Sitemap: https://$host/sitemap.xml\n";
			}
			// Mirror deploy/native/drop/crawlers.py using robots product tokens.
			// Claude-SearchBot and meta-webindexer share the stricter group below.
			echo "\n";
			foreach ( [
				'Googlebot', 'Googlebot-Image', 'Googlebot-News', 'Googlebot-Video',
				'bingbot', 'DuckDuckBot', 'Applebot', 'Discordbot', 'OAI-SearchBot',
				'PerplexityBot', 'archive.org_bot', 'ia_archiver',
				'InternetArchiveBot', 'WaybackMachine', 'archive.org_bot_wayback',
				'Citoid', 'ZoteroTranslationServer',
			] as $agent ) {
				echo "User-agent: $agent\n";
			}
			echo $loginRules;
			echo "\nUser-agent: Claude-SearchBot\n";
			echo "User-agent: meta-webindexer\n";
			echo "Disallow: /w/Special:\n";
			echo "Disallow: /w/Special%3A\n";
			echo "Disallow: /wiki/Special:\n";
			echo "Disallow: /wiki/Special%3A\n";
			echo "Disallow: /*index.php/Special:\n";
			echo "Disallow: /*index.php/Special%3A\n";
			echo "Disallow: /*index.php?*title=Special:\n";
			echo "Disallow: /*index.php?*title=Special%3A\n";
		}
	}
	return;
}

$file = $path === '/sitemap.xml' ? ( $manifest['index'] ?? '' ) : substr( $path, 1 );
if ( !$current || !preg_match( '/^sitemap-(?:index-[a-f0-9]{16}\.xml|[a-f0-9]{16}-[0-9]+\.xml\.gz)$/D', $file )
	|| !in_array( $file, $manifest['files'] ?? [], true )
	|| !( $stream = @fopen( "$directory/$file", 'rb' ) )
) {
	http_response_code( 404 );
	return;
}
header( 'Content-Type: ' . ( str_ends_with( $file, '.gz' ) ? 'application/gzip' : 'application/xml; charset=UTF-8' ) );
header( 'Content-Length: ' . fstat( $stream )['size'] );
if ( $method === 'GET' ) {
	fpassthru( $stream );
}
fclose( $stream );
