<?php
namespace CloudWiki\DomainAgeFilter;

use DateTimeImmutable;
use Wikimedia\ObjectCache\BagOStuff;

/** Cache timestamps, not threshold decisions. Zero means authoritative not-found, null means unknown. */
final class Registry {
	private static array $servers = [];
	private int $remaining = 8;

	public function __construct(
		private BagOStuff $cache,
		private float $deadline,
		private ?\Closure $transport = null
	) {
	}

	public function lookup( string $domain ): ?int {
		$key = $this->cache->makeGlobalKey( 'domain-age-v1', $domain );
		$cached = $this->cache->get( $key );
		if ( is_array( $cached ) ) {
			return $cached['registered'];
		}
		if ( !self::$servers ) {
			self::$servers = json_decode( file_get_contents( __DIR__ . '/../data/rdap.json' ), true, flags: JSON_THROW_ON_ERROR );
		}
		$tld = substr( $domain, strrpos( $domain, '.' ) + 1 );
		$base = self::$servers[$tld] ?? null;
		if ( !$base ) {
			return null;
		}
		$ms = (int)( ( $this->deadline - microtime( true ) ) * 1000 );
		if ( $ms < 50 || --$this->remaining < 0 ) {
			throw new \OverflowException();
		}
		$bucket = $this->cache->makeGlobalKey( 'domain-age-rate', (string)intdiv( time(), 60 ) );
		if ( $this->cache->incrWithInit( $bucket, 120 ) > 120 ) {
			return null;
		}
		if ( !$this->cache->add( "$key:busy", 1, 5 ) && $this->cache->get( "$key:busy" ) ) {
			throw new \OverflowException();
		}
		try {
			[ $code, $body ] = $this->transport
				? ( $this->transport )( $base . $domain, $ms )
				: self::fetch( $base . $domain, $ms );
			$result = self::parse( $domain, $code, $body );
			$ttl = match ( true ) {
				$result === null => $code === 200 ? 21600 : 300,
				$result === 0 => 900,
				$result > time() - 365 * 86400 => 86400,
				default => 30 * 86400,
			};
			$this->cache->set( $key, [ 'registered' => $result ], $ttl );
			return $result;
		} finally {
			$this->cache->delete( "$key:busy" );
		}
	}

	private static function fetch( string $url, int $ms ): array {
		$ch = curl_init( $url );
		$body = '';
		curl_setopt_array( $ch, [
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
			CURLOPT_TIMEOUT_MS => $ms,
			CURLOPT_CONNECTTIMEOUT_MS => min( 800, $ms ),
			CURLOPT_USERAGENT => 'CloudWiki-DomainAgeFilter/1.0',
			CURLOPT_HTTPHEADER => [ 'Accept: application/rdap+json, application/json' ],
			CURLOPT_WRITEFUNCTION => static function ( $ch, string $chunk ) use ( &$body ) {
				if ( strlen( $body ) + strlen( $chunk ) > 524288 ) {
					return 0;
				}
				$body .= $chunk;
				return strlen( $chunk );
			},
		] );
		if ( !curl_exec( $ch ) ) {
			return [ 0, '' ];
		}
		return [ curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ), $body ];
	}

	public static function parse( string $domain, int $code, string $body ): ?int {
		$data = json_decode( $body, true );
		if ( $code === 404 && ( $data['errorCode'] ?? null ) === 404 ) {
			return 0;
		}
		if ( $code !== 200 || !is_string( $data['ldhName'] ?? null ) ||
			strtolower( rtrim( $data['ldhName'], '.' ) ) !== $domain || !is_array( $data['events'] ?? null )
		) {
			return null;
		}
		$registered = null;
		foreach ( $data['events'] as $event ) {
			$date = $event['eventDate'] ?? null;
			if ( !in_array( $event['eventAction'] ?? '', [ 'registration', 'reregistration' ], true )
				|| !is_string( $date ) || !preg_match( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d)$/iD', $date )
			) {
				continue;
			}
			try {
				$timestamp = ( new DateTimeImmutable( $date ) )->getTimestamp();
				if ( !DateTimeImmutable::getLastErrors() && $timestamp > 0 && $timestamp <= time() ) {
					$registered = max( $timestamp, $registered ?? 0 );
				}
			} catch ( \Exception ) {
				continue;
			}
		}
		return $registered;
	}
}
