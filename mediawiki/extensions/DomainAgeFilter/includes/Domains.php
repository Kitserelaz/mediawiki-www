<?php
namespace CloudWiki\DomainAgeFilter;

final class Domains {
	private static array $rules = [];

	public static function host( string $url ): ?string {
		// LinkFilter may have decoded the indexed hostname to Unicode.
		if ( !preg_match( '~^(?:[a-z][a-z0-9+.-]*:)?//([^/?#]+)~i', $url, $m ) ) {
			return null;
		}
		$at = strrpos( $m[1], '@' );
		$authority = $at === false ? $m[1] : substr( $m[1], $at + 1 );
		$host = rawurldecode( preg_replace( '/:[0-9]+$/D', '', $authority ) );
		if ( str_starts_with( $host, '[' ) && str_ends_with( $host, ']' ) ) {
			$ip = substr( $host, 1, -1 );
			return filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? strtolower( $ip ) : null;
		}
		if ( $host === '' || strlen( $host ) > 1024 || str_contains( $host, chr( 0 ) ) ) {
			return null;
		}
		$host = rtrim( idn_to_ascii( $host, IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_USE_STD3_RULES ) ?: '', '.' );
		return filter_var( $host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) ?: null;
	}

	public static function matches( string $host, array $roots ): bool {
		foreach ( $roots as $root ) {
			$root = strtolower( rtrim( $root, '.' ) );
			if ( $host === $root || str_ends_with( $host, '.' . $root ) ) {
				return true;
			}
		}
		return false;
	}

	// Only ICANN suffixes are relevant to registry age, not private hosting providers.
	public static function registrable( string $host ): ?string {
		if ( !self::$rules ) {
			self::$rules = array_fill_keys( file( __DIR__ . '/../data/suffixes.txt', FILE_IGNORE_NEW_LINES ), true );
		}
		$labels = explode( '.', $host );
		$suffix = end( $labels );
		$index = count( $labels ) - 2;
		// Find the longest matching rule, including wildcard exceptions.
		for ( $i = $index; $i >= 0; $i-- ) {
			$next = $labels[$i] . '.' . $suffix;
			if ( isset( self::$rules['!' . $next] ) ) {
				return $next;
			}
			if ( isset( self::$rules[$next] ) || isset( self::$rules['*.' . $suffix] ) ) {
				$index = $i - 1;
			}
			$suffix = $next;
		}
		return $index < 0 ? null : implode( '.', array_slice( $labels, $index ) );
	}
}
