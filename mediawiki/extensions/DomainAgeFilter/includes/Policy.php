<?php
namespace CloudWiki\DomainAgeFilter;

use MediaWiki\Config\Config;
use MediaWiki\Logger\LoggerFactory;

final class Policy {
	private const SHORTENERS = [
		'bit.ly', 'tinyurl.com', 't.co', 'is.gd', 'cutt.ly', 'rb.gy', 'goo.gl', 'ow.ly', 'shorturl.at',
	];

	public function __construct( private Config $config ) {
	}

	public function applies( bool $confirmed, bool $bypass ): bool {
		return $this->config->get( 'DomainAgeFilterEnabled' ) && !$bypass &&
			!( $confirmed && $this->config->get( 'DomainAgeFilterRequireVerifiedEmail' ) );
	}

	/** Returns the first rejection as [reason, host], or null. Inputs use MediaWiki's external link index format. */
	public function check(
		array $links, array $previous, array $platform, callable $customDomains, callable $lookup, int $now
	): ?array {
		$hosts = [];
		foreach ( array_diff( $links, $previous ) as $link ) {
			$host = Domains::host( $link );
			if ( $host !== null && !Domains::matches( $host, $platform ) ) {
				$hosts[$host] = true;
			}
		}
		if ( !$hosts ) {
			return null;
		}
		$custom = $customDomains( array_keys( $hosts ) );
		$days = (int)$this->config->get( 'DomainAgeFilterMinimumAgeDays' );
		$domains = [];
		foreach ( array_diff( array_keys( $hosts ), $custom ) as $host ) {
			if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
				if ( $this->config->get( 'DomainAgeFilterBlockIPAddresses' ) ) {
					return [ 'restricted', $host ];
				}
				continue;
			}
			if ( $this->config->get( 'DomainAgeFilterBlockShorteners' ) &&
				Domains::matches( $host, self::SHORTENERS )
			) {
				return [ 'restricted', $host ];
			}
			$domain = Domains::registrable( $host );
			if ( $domain && $days > 0 ) {
				$domains[$domain] = true;
			}
		}
		foreach ( array_keys( $domains ) as $domain ) {
			try {
				$registered = $lookup( $domain );
			} catch ( \OverflowException ) {
				// Cached results are checked before this limit. A retry can reuse earlier results.
				return [ 'retry', $domain ];
			}
			if ( $registered === null ) {
				LoggerFactory::getInstance( 'DomainAgeFilter' )->info( 'Registration unavailable for {domain}', [
					'domain' => $domain,
				] );
				if ( !$this->config->get( 'DomainAgeFilterFailOpen' ) ) {
					return [ 'retry', $domain ];
				}
			} elseif ( $registered === 0 ) {
				return [ 'restricted', $domain ];
			} elseif ( $registered > $now - $days * 86400 ) {
				return [ 'young', $domain ];
			}
		}
		return null;
	}
}
