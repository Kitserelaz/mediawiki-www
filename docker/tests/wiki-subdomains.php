<?php

// Run via maintenance/run.php eval --wiki=metawiki. Uses only in-memory fixtures.
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Context\RequestContext;
use MediaWiki\MainConfigNames;
use Miraheze\CreateWiki\ConfigNames;
use Miraheze\CreateWiki\Services\CreateWikiValidator;
use WikiOasis\WikiOasisMagic\SubdomainSuggester;
use WikiOasis\WikiOasisMagic\SubdomainValidator;

if ( PHP_SAPI !== 'cli' || !defined( 'MEDIAWIKI' ) ) {
	exit( 1 );
}

$makeValidator = static function ( array $databases ): SubdomainValidator {
	$disallowed = [ 'admin', 'custom-domains', 'customdomains', 'db\d+' ];
	$options = new ServiceOptions( CreateWikiValidator::CONSTRUCTOR_OPTIONS, [
		ConfigNames::Subdomain => 'nozomi.wiki',
		ConfigNames::SubdomainSuffix => '',
		ConfigNames::DatabaseSuffix => 'wiki',
		ConfigNames::DisallowedSubdomains => $disallowed,
		ConfigNames::RequestWikiMinimumLength => 0,
		MainConfigNames::LocalDatabases => $databases,
	] );
	$validator = new CreateWikiValidator( RequestContext::getMain(), $options );
	return new SubdomainValidator( $validator, 'nozomi.wiki', $disallowed );
};

$available = $makeValidator( [] );
foreach ( [ 'example-url', 'EXAMPLE-URL.nozomi.wiki', 'one-2-three', 'plain', str_repeat( 'a', 58 ) . '-b' ] as $label ) {
	if ( $available->validate( $label ) !== true ) {
		throw new RuntimeException( "Valid subdomain rejected: $label" );
	}
}
foreach ( [ 'a', '-bad', 'bad-', 'bad--label', 'xn--test', 'bad.name', 'bad_name', 'ad-min', 'customdo-mains',
	'd-b42', '12-34', 'abc.nozomi.wiki.nozomi.wiki', str_repeat( 'a', 59 ) . '-b' ] as $label ) {
	if ( $available->validate( $label ) === true ) {
		throw new RuntimeException( "Invalid subdomain accepted: $label" );
	}
}
if ( ( new SubdomainSuggester( $available ) )->suggest( 'Example URL Wiki', 'en' ) !== 'example-url' ) {
	throw new RuntimeException( 'Unexpected subdomain suggestion' );
}

$database = SubdomainValidator::databaseLabel( 'example-url' ) . 'wiki';
$taken = $makeValidator( [ $database, 'plainwiki' ] );
foreach ( [ 'example-url', 'exampleurl', 'e-x-a-m-p-l-e-u-r-l', 'ex-ample-URL.nozomi.wiki', 'pl-ain' ] as $label ) {
	$check = $taken->validate( $label );
	if ( $check === true || $check->getKey() !== 'createwiki-error-subdomaintaken' ) {
		throw new RuntimeException( "Duplicate not recognized: $label" );
	}
}
$canonical = 'https://example-url.nozomi.wiki';
if ( $database !== 'exampleurlwiki' || farmWikiAliasTarget( $database, $canonical ) !== $canonical ) {
	throw new RuntimeException( 'Compact database name or alias mismatch' );
}
foreach ( [ 'https://exampleurl.nozomi.wiki', 'https://example-url.example.org', 'https://other-wiki.nozomi.wiki',
	$canonical . '/path', $canonical . '.example.org', 'https://example--url.nozomi.wiki' ] as $url ) {
	if ( farmWikiAliasTarget( $database, $url ) !== null ) {
		throw new RuntimeException( "Invalid redirect target: $url" );
	}
}
// Caddy runs as a different user and must be able to open only the empty marker.
$directory = sys_get_temp_dir() . '/alias-test-' . bin2hex( random_bytes( 8 ) );
mkdir( $directory, 0700 );
$marker = "$directory/.alias-$database";
$mask = umask( 0077 );
try {
	farmPublishAliasMarker( $directory, $database );
	farmPublishAliasMarker( $directory, $database );
	if ( filesize( $marker ) !== 0 || ( fileperms( $marker ) & 0777 ) !== 0644 ) {
		throw new RuntimeException( 'Expected an empty marker readable by Caddy' );
	}
} finally {
	umask( $mask );
	if ( is_file( $marker ) ) {
		unlink( $marker );
	}
	rmdir( $directory );
}
echo "Subdomain checks passed.\n";
