<?php
// Generate offline lookup tables from the two published files. Never fetch user-provided endpoints.
if ( PHP_SAPI !== 'cli' || $argc !== 3 ) {
	exit( 1 );
}
$rules = [];
foreach ( file( $argv[1], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
	if ( str_contains( $line, 'END ICANN DOMAINS' ) ) {
		break;
	}
	if ( str_starts_with( $line, '//' ) ) {
		continue;
	}
	preg_match( '/^(!|\*\.)?(.+)$/', $line, $m );
	$name = idn_to_ascii( $m[2], IDNA_NONTRANSITIONAL_TO_ASCII );
	if ( !$name ) {
		throw new RuntimeException( $line );
	}
	$rules[] = $m[1] . $name;
}
$servers = [];
$bootstrap = json_decode( file_get_contents( $argv[2] ), true, flags: JSON_THROW_ON_ERROR );
foreach ( $bootstrap['services'] as [ $tlds, $urls ] ) {
	foreach ( $urls as $url ) {
		if ( preg_match( '~^https://[a-z0-9.-]+/[a-z0-9._/-]*$~iD', $url ) ) {
			foreach ( $tlds as $tld ) {
				$servers[strtolower( $tld )] = rtrim( $url, '/' ) . '/domain/';
			}
			break;
		}
	}
}
if ( count( $rules ) < 5000 || !isset( $servers['com'], $servers['org'] ) ) {
	throw new RuntimeException( 'Incomplete registry data' );
}
sort( $rules );
ksort( $servers );
file_put_contents( __DIR__ . '/suffixes.txt', implode( "\n", $rules ) . "\n" );
file_put_contents( __DIR__ . '/rdap.json', json_encode( $servers, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) . "\n" );
