<?php

declare( strict_types=1 );

require_once __DIR__ . '/sitemap-support.php';

function verifyXml( string $contents, string $root ): DOMDocument {
	$document = new DOMDocument();
	if ( !@$document->loadXML( $contents, LIBXML_NONET ) || $document->doctype
		|| $document->documentElement?->localName !== $root
		|| $document->documentElement->namespaceURI !== 'http://www.sitemaps.org/schemas/sitemap/0.9'
	) {
		throw new RuntimeException( 'Invalid sitemap XML.' );
	}
	return $document;
}

function verifySitemap( string $stage, string $id, string $canonical, ?string $articlePrefix ): array {
	$index = "sitemap-index-$id.xml";
	$document = verifyXml( file_get_contents( "$stage/$index" ), 'sitemapindex' );
	$files = [ $index ];
	foreach ( $document->getElementsByTagName( 'loc' ) as $entry ) {
		$url = $entry->textContent;
		$shard = basename( $url );
		if ( $url !== "$canonical/$shard" || !preg_match( "/^sitemap-$id-[0-9]+\.xml\.gz$/D", $shard )
			|| !is_file( "$stage/$shard" ) || in_array( $shard, $files, true )
		) {
			throw new RuntimeException( 'Unexpected sitemap index link.' );
		}
		$contents = gzdecode( file_get_contents( "$stage/$shard" ), 50_000_000 );
		if ( !is_string( $contents ) ) {
			throw new RuntimeException( 'Invalid sitemap gzip file.' );
		}
		foreach ( verifyXml( $contents, 'urlset' )->getElementsByTagName( 'loc' ) as $link ) {
			if ( !str_starts_with( $link->textContent, $canonical . ( $articlePrefix ?? '/' ) )
				&& $link->textContent !== "$canonical/"
			) {
				throw new RuntimeException( 'Page URL does not use the canonical host and article path.' );
			}
		}
		$files[] = $shard;
	}
	if ( count( $files ) < 2 ) {
		throw new RuntimeException( 'The sitemap index has no shards.' );
	}
	return $files;
}

function sitemapFingerprint( PDO $db, string $wiki, string $canonical, ?string $articlePrefix ): string {
	// The catalog validates database identifiers. Ignore page_touched because purges update it.
	$rows = $db->query( "SELECT p.page_id, p.page_title, p.page_latest
		FROM `$wiki`.page p LEFT JOIN `$wiki`.page_props props
		ON props.pp_page = p.page_id AND props.pp_propname = 'noindex'
		WHERE p.page_namespace = 0 AND p.page_is_redirect = 0 AND props.pp_page IS NULL
		ORDER BY p.page_id" );
	$hash = hash_init( 'sha256' );
	hash_update( $hash, "v1\n$canonical\n" );
	if ( $articlePrefix !== null ) {
		hash_update( $hash, "$articlePrefix\n" );
	}
	while ( $row = $rows->fetch( PDO::FETCH_NUM ) ) {
		hash_update( $hash, serialize( $row ) );
	}
	return hash_final( $hash );
}

function storeManifest( string $directory, array $manifest ): void {
	$tmp = tempnam( $directory, '.manifest-' );
	if ( $tmp === false ) {
		throw new RuntimeException( 'Could not allocate a sitemap manifest.' );
	}
	try {
		if ( file_put_contents( $tmp, json_encode( $manifest, JSON_THROW_ON_ERROR ) ) === false
			|| !rename( $tmp, "$directory/current.json" )
		) {
			throw new RuntimeException( 'Could not publish the sitemap manifest.' );
		}
	} finally {
		if ( is_file( $tmp ) ) {
			unlink( $tmp );
		}
	}
}

function refreshSitemap( PDO $db, string $wiki, string $canonical, bool $reconcile, bool $rebuild ): string {
	$directory = CLOUDWIKI_SITEMAPS . "/$wiki";
	$manifest = sitemapManifest( $directory );
	$articlePrefix = farmWikiUsesShortArticlePath( $canonical ) ? '/w/' : null;
	$dirty = @file_get_contents( CLOUDWIKI_SITEMAPS . "/dirty/$wiki" ) ?: '';
	if ( !$reconcile && ( $manifest['canonical'] ?? null ) === $canonical
		&& ( $manifest['articlePrefix'] ?? null ) === $articlePrefix
		&& ( $manifest['dirty'] ?? null ) === $dirty && ( $manifest['checked'] ?? 0 ) > time() - 7 * 86400
	) {
		return 'clean';
	}
	$digest = sitemapFingerprint( $db, $wiki, $canonical, $articlePrefix );
	if ( !$rebuild && ( $manifest['fingerprint'] ?? null ) === $digest ) {
		$manifest['dirty'] = $dirty;
		$manifest['checked'] = time();
		storeManifest( $directory, $manifest );
		return 'unchanged';
	}

	if ( !is_dir( $directory ) && !mkdir( $directory, 0750 ) ) {
		throw new RuntimeException( 'Could not create the wiki sitemap directory.' );
	}
	$id = bin2hex( random_bytes( 8 ) );
	$stage = "$directory/.build-$id";
	if ( !mkdir( $stage, 0750 ) ) {
		throw new RuntimeException( 'Could not create the build directory.' );
	}
	try {
		$install = rtrim( getenv( 'MW_INSTALL_PATH' ) ?: '/srv/cloudwiki/current/mediawiki', '/' );
		$process = proc_open( [
			PHP_BINARY, "$install/maintenance/run.php", 'generateSitemap',
			"--wiki=$wiki", "--server=$canonical", "--identifier=$id", "--fspath=$stage",
			'--urlpath=/', '--namespaces=0', '--skip-redirects', '--limit=5000', '--quiet',
		], [ 0 => [ 'file', '/dev/null', 'r' ], 1 => STDOUT, 2 => STDERR ], $pipes );
		if ( !is_resource( $process ) || proc_close( $process ) !== 0 ) {
			throw new RuntimeException( 'MediaWiki sitemap generation failed.' );
		}
		$files = verifySitemap( $stage, $id, $canonical, $articlePrefix );
		// If a save, deletion, move or private toggle raced the build, do not publish that snapshot.
		if ( ( iterator_to_array( sitemapSites( $db, parse_url( $canonical, PHP_URL_HOST ) ) )[$wiki] ?? null ) !== $canonical
			|| sitemapFingerprint( $db, $wiki, $canonical, $articlePrefix ) !== $digest
		) {
			return 'changed during build';
		}
		foreach ( $files as $file ) {
			if ( !rename( "$stage/$file", "$directory/$file" ) ) {
				throw new RuntimeException( 'Could not install a generated file.' );
			}
		}
		storeManifest( $directory, [
			'canonical' => $canonical,
			'articlePrefix' => $articlePrefix,
			'index' => $files[0],
			'files' => $files,
			'fingerprint' => $digest,
			'dirty' => $dirty,
			'checked' => time(),
		] );
		foreach ( glob( "$directory/sitemap-*" ) ?: [] as $file ) {
			if ( !in_array( basename( $file ), $files, true ) ) {
				@unlink( $file );
			}
		}
		return 'published';
	} finally {
		foreach ( glob( "$stage/*" ) ?: [] as $file ) {
			@unlink( $file );
		}
		rmdir( $stage );
	}
}

$options = getopt( '', [ 'wiki:', 'reconcile', 'rebuild' ] );
$only = $options['wiki'] ?? null;
$rebuild = isset( $options['rebuild'] );
if ( $rebuild && ( !is_string( $only ) || $only === '' ) ) {
	fwrite( STDERR, "Pass --wiki to rebuild one wiki's sitemap.\n" );
	exit( 1 );
}
$lock = fopen( CLOUDWIKI_SITEMAPS . '/build.lock', 'c' );
if ( !$lock || !flock( $lock, LOCK_EX | LOCK_NB ) ) {
	fwrite( STDERR, "Another sitemap job holds the lock.\n" );
	exit( 1 );
}
$db = sitemapDatabase();
$summary = [];
foreach ( sitemapSites( $db ) as $wiki => $canonical ) {
	if ( $only !== null && $wiki !== $only ) {
		continue;
	}
	try {
		$result = refreshSitemap( $db, $wiki, $canonical, $rebuild || isset( $options['reconcile'] ), $rebuild );
	} catch ( Throwable $error ) {
		$result = 'failed';
		fwrite( STDERR, "$wiki: " . $error->getMessage() . "\n" );
	}
	$summary[$result] = ( $summary[$result] ?? 0 ) + 1;
	if ( !in_array( $result, [ 'clean', 'unchanged' ], true ) ) {
		echo "$wiki: $result\n";
	}
}
echo json_encode( $summary, JSON_THROW_ON_ERROR ) . "\n";
exit( !$summary || isset( $summary['failed'] ) ? 1 : 0 );
