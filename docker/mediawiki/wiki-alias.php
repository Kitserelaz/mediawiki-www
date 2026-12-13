<?php

// Private FastCGI lookup. Only the exact compact hostname is an alias.
require_once __DIR__ . '/wiki-identity.php';

$host = strtolower( $_SERVER['CLOUDWIKI_ALIAS_HOST'] ?? '' );
$uri = $_SERVER['CLOUDWIKI_ALIAS_URI'] ?? '';
if ( !preg_match( '/^([a-z0-9]{1,60})\.(?:nozomi\.wiki|cloudwiki\.us)$/D', $host, $match )
	|| !str_starts_with( $uri, '/' ) || preg_match( '/[\x00-\x20\x7f]/', $uri )
) {
	http_response_code( 400 );
	return;
}

$wiki = $match[1] . 'wiki';
$registry = require ( rtrim( getenv( 'MW_INSTALL_PATH' ) ?: '/var/www/mediawiki', '/' ) . '/cw_cache/databases.php' );
$canonical = farmWikiAliasTarget( $wiki, $registry['databases'][$wiki]['u'] ?? '' );
if ( $canonical === null ) {
	http_response_code( 204 );
	return;
}

// Preserve the original escaped path and query, folding the old article path
// into the same redirect on both farm domains.
if ( str_starts_with( $uri, '/wiki/' ) ) {
	$uri = '/w/' . substr( $uri, 6 );
}
header( 'Location: ' . $canonical . $uri, true, 308 );
