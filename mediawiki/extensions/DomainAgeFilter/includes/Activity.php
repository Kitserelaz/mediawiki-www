<?php
namespace CloudWiki\DomainAgeFilter;

/** One record per evaluated edit. Never pass raw URLs, titles or editor identifiers to the journal. */
final class Activity {
	private array $dates = [];

	public function record( string $domain, ?int $registered ): ?int {
		$this->dates[$domain] = $registered;
		return $registered;
	}

	public function event( ?array $decision, bool $logOnly, int $now ): ?array {
		if ( !$decision && !$this->dates ) {
			return null;
		}
		if ( $decision ) {
			[ $reason, $domain ] = $decision;
			$outcome = $logOnly ? 'observed' : 'blocked';
			if ( $reason === 'restricted' ) {
				$reason = isset( $this->dates[$domain] ) ? 'unregistered' : 'shortener';
				if ( filter_var( $domain, FILTER_VALIDATE_IP ) ) {
					$domain = null;
					$reason = 'ip';
				} else {
					$domain = Domains::registrable( $domain );
				}
			}
		} else {
			// Report the first missing date, otherwise the youngest domain.
			$outcome = 'allowed';
			$unknown = array_search( null, $this->dates, true );
			$reason = $unknown === false ? 'established' : 'unavailable';
			$domain = $unknown === false ? array_search( max( $this->dates ), $this->dates, true ) : $unknown;
		}
		$date = $domain === null ? null : ( $this->dates[$domain] ?? null );
		return [
			'outcome' => $outcome, 'reason' => $reason, 'domain' => $domain,
			'age' => $date ? intdiv( max( 0, $now - $date ), 86400 ) : null,
			'lookups' => count( $this->dates ),
			'unknown' => count( array_filter( $this->dates, static fn ( $value ) => $value === null ) ),
		];
	}

	public function publish( ?array $decision, bool $logOnly, int $now, string $wiki, int $days ): void {
		$event = $this->event( $decision, $logOnly, $now );
		if ( !$event || !function_exists( 'openlog' ) ) {
			return;
		}
		$event += [ 'v' => 1, 'wiki' => $wiki, 'minimum' => $days ];
		// Reporting must never change the result of an edit.
		try {
			if ( openlog( 'cloudwiki-domain-age', LOG_NDELAY, LOG_LOCAL0 ) ) {
				try {
					syslog( LOG_INFO, json_encode( $event, JSON_THROW_ON_ERROR ) );
				} finally {
					closelog();
				}
			}
		} catch ( \Throwable ) {
			// The normal MediaWiki log channel remains independent of the panel.
		}
	}
}
