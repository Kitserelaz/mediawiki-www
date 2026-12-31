<?php
declare( strict_types=1 );

namespace MediaWiki\Extension\WikiOasisSafety\Scanning;

use MediaWiki\MediaWikiServices;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Stats\StatsFactory;

final class Metrics {

	private const COMPONENT = 'WikiOasisSafety';
	private const STATSD = 'WikiOasisSafety.jev.';

	public static function queued( string $mode, int $count ): void {
		if ( $count <= 0 ) {
			return;
		}

		self::stats()->getCounter( 'jev_scans_queued_total' )
			->setLabel( 'wiki', self::wiki() )
			->setLabel( 'mode', $mode )
			->copyToStatsdAt( self::STATSD . "queued.$mode" )
			->incrementBy( $count );
	}

	public static function scanned( string $mode, string $outcome ): void {
		self::stats()->getCounter( 'jev_scans_total' )
			->setLabel( 'wiki', self::wiki() )
			->setLabel( 'mode', $mode )
			->setLabel( 'outcome', $outcome )
			->copyToStatsdAt( self::STATSD . "scanned.$mode.$outcome" )
			->increment();
	}

	public static function skipped( string $mode, string $reason ): void {
		self::stats()->getCounter( 'jev_scans_skipped_total' )
			->setLabel( 'wiki', self::wiki() )
			->setLabel( 'mode', $mode )
			->setLabel( 'reason', $reason )
			->copyToStatsdAt( self::STATSD . "skipped.$mode.$reason" )
			->increment();
	}

	public static function request( float $seconds, string $result ): void {
		self::stats()->getTiming( 'jev_request_seconds' )
			->setLabel( 'result', $result )
			->copyToStatsdAt( self::STATSD . "request.$result" )
			->observe( $seconds * 1000 );
	}

	public static function cost( float $dollars ): void {
		self::stats()->getCounter( 'jev_cost_dollars_total' )
			->setLabel( 'wiki', self::wiki() )
			->copyToStatsdAt( self::STATSD . 'cost' )
			->incrementBy( $dollars );
	}

	public static function alert( string $platform, bool $delivered ): void {
		$result = $delivered ? 'delivered' : 'failed';

		self::stats()->getCounter( 'jev_alerts_total' )
			->setLabel( 'wiki', self::wiki() )
			->setLabel( 'platform', $platform )
			->setLabel( 'result', $result )
			->copyToStatsdAt( self::STATSD . "alert.$platform.$result" )
			->increment();
	}

	public static function referral( string $result ): void {
		self::stats()->getCounter( 'jev_referrals_total' )
			->setLabel( 'wiki', self::wiki() )
			->setLabel( 'result', $result )
			->copyToStatsdAt( self::STATSD . "referral.$result" )
			->increment();
	}

	private static function stats(): StatsFactory {
		return MediaWikiServices::getInstance()->getStatsFactory()->withComponent( self::COMPONENT );
	}

	private static function wiki(): string {
		return WikiMap::getCurrentWikiId();
	}
}
