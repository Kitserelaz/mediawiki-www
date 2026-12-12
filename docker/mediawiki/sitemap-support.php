<?php

declare( strict_types=1 );

require_once __DIR__ . '/wiki-identity.php';

const CLOUDWIKI_SITEMAPS = '/var/lib/cloudwiki-native/sitemaps';

function sitemapDatabase(): PDO {
	$secrets = json_decode( file_get_contents( getenv( 'MW_SECRETS_FILE' )
		?: '/etc/cloudwiki/secrets/farm.json' ), true, 512, JSON_THROW_ON_ERROR );
	return new PDO(
		'mysql:host=' . ( getenv( 'MW_DB_HOST' ) ?: '127.0.0.1' ) .
			';port=' . ( getenv( 'MW_DB_PORT' ) ?: '3307' ) . ';dbname=wikidb;charset=utf8mb4',
		getenv( 'MW_DB_USER' ) ?: 'mediawiki',
		$secrets['db_password'],
		[ PDO::ATTR_TIMEOUT => 2, PDO::ATTR_EMULATE_PREPARES => false ]
	);
}

function sitemapHostname( string $host ): bool {
	return preg_match( '/^[a-z0-9.-]+$/D', $host )
		&& filter_var( $host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) !== false;
}

/** The live registry is authoritative for public visibility and the canonical host. */
function sitemapSites( PDO $db, ?string $host = null ): Generator {
	$query = "SELECT w.wiki_dbname, w.wiki_url,
		JSON_UNQUOTE(JSON_EXTRACT(s.s_settings, '$.wgDefaultRobotPolicy')) AS robots,
		COALESCE(JSON_UNQUOTE(JSON_EXTRACT(s.s_settings, '$.wgNamespaceRobotPolicies.\"0\"')),
			JSON_UNQUOTE(JSON_EXTRACT(s.s_settings, '$.wgNamespaceRobotPolicies[0]'))) AS main_robots
		FROM cw_wikis w LEFT JOIN mw_settings s ON s.s_dbname = w.wiki_dbname
		WHERE w.wiki_deleted = 0 AND w.wiki_private = 0";
	$params = [];
	$domain = getenv( 'MW_WIKI_DOMAIN' ) ?: ( getenv( 'MW_DOMAIN' ) ?: 'cloudwiki.us' );
	if ( $host !== null ) {
		$legacy = str_ends_with( $host, ".$domain" ) ? substr( $host, 0, -strlen( ".$domain" ) ) . 'wiki' : '';
		$query .= " AND (w.wiki_url IN (?, ?) OR
			((w.wiki_url IS NULL OR w.wiki_url = '') AND w.wiki_dbname IN (?, ?)))";
		$params = [ "https://$host", "https://$host/", $legacy, farmWikiHostId( $host ) ?? '' ];
	}
	$statement = $db->prepare( $query );
	$statement->execute( $params );
	foreach ( $statement->fetchAll( PDO::FETCH_ASSOC ) as $row ) {
		$wiki = $row['wiki_dbname'];
		if ( !preg_match( '/^[a-z0-9][a-z0-9_]{0,63}$/D', $wiki )
			|| preg_match( '/\bnoindex\b/i', ( $row['robots'] ?? '' ) . ',' . ( $row['main_robots'] ?? '' ) )
		) {
			continue;
		}
		$url = rtrim( $row['wiki_url'] ?: ( farmWikiBuiltinUrl( $wiki )
			?? 'https://' . preg_replace( '/wiki$/D', '', $wiki ) . ".$domain" ), '/' );
		$canonical = parse_url( $url, PHP_URL_HOST );
		if ( is_string( $canonical ) && sitemapHostname( $canonical )
			&& $url === "https://$canonical" && ( $host === null || $host === $canonical )
		) {
			yield $wiki => $url;
		}
	}
}

function sitemapManifest( string $directory ): array {
	$contents = @file_get_contents( "$directory/current.json" );
	return is_string( $contents ) ? (array)json_decode( $contents, true ) : [];
}
