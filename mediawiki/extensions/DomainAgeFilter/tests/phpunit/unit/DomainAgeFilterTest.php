<?php
namespace CloudWiki\DomainAgeFilter;

use MediaWiki\Config\HashConfig;
use Wikimedia\ObjectCache\HashBagOStuff;

/** @coversNothing */
final class DomainAgeFilterTest extends \MediaWikiUnitTestCase {
	private const NOW = 1800000000;
	private const LIMIT = self::NOW - 365 * 86400;

	private function policy( array $overrides = [] ): Policy {
		$config = json_decode( file_get_contents( __DIR__ . '/../../../extension.json' ), true )['config'];
		return new Policy( new HashConfig( $overrides + [ 'DomainAgeFilterEnabled' => true ] +
			array_map( static fn ( $v ) => $v['value'], $config ) ) );
	}

	public function testActivity(): void {
		$activity = new Activity();
		$this->assertNull( $activity->event( null, false, self::NOW ) );
		$ip = $activity->event( [ 'restricted', '192.0.2.1' ], false, self::NOW );
		$this->assertNull( $ip['domain'] );
		$this->assertSame( 'ip', $ip['reason'] );
		$activity->record( 'example.org', self::LIMIT );
		$this->assertSame( 365, $activity->event( null, false, self::NOW )['age'] );
		$activity->record( 'example.net', null );
		$this->assertSame( 'unavailable', $activity->event( null, false, self::NOW )['reason'] );
		$activity->record( 'example.com', self::NOW - 86400 );
		$decision = [ 'young', 'example.com' ];
		$this->assertSame( [
			'outcome' => 'blocked', 'reason' => 'young', 'domain' => 'example.com',
			'age' => 1, 'lookups' => 3, 'unknown' => 1,
		], $activity->event( $decision, false, self::NOW ) );
		$this->assertSame( 'observed', $activity->event( $decision, true, self::NOW )['outcome'] );
	}

	public function testUsers(): void {
		$p = $this->policy();
		$this->assertTrue( $p->applies( false, false ) );
		$this->assertFalse( $p->applies( true, false ) );
		$this->assertFalse( $p->applies( false, true ) );
		$this->assertFalse( $this->policy( [ 'DomainAgeFilterEnabled' => false ] )->applies( false, false ) );
	}

	public function testNames(): void {
		$this->assertSame( 'xn--bcher-kva.de', Domains::host( '//BÜCHER。de.:443/x' ) );
		$this->assertSame( 'example.co.uk', Domains::registrable( 'news.shop.example.co.uk' ) );
		$this->assertSame( 'www.ck', Domains::registrable( 'a.www.ck' ) );
		$this->assertSame( 'x.foo.ck', Domains::registrable( 'a.x.foo.ck' ) );
		$this->assertSame( 'github.io', Domains::registrable( 'site.github.io' ) );
		$this->assertNull( Domains::host( 'mailto:test@example.org' ) );
		$this->assertSame( 'example.com', Domains::host( 'https://nozomi.wiki@example.com/' ) );
		$this->assertSame( '::1', Domains::host( 'https://[::1]:443/' ) );
	}

	public function testAddedUrlsOnly(): void {
		$old = [ 'https://a.example.org/old', 'https://removed.example.com/' ];
		$new = [ $old[0], 'https://nozomi.wiki/', 'https://meta.NOZOMI.wiki./', 'https://wiki.custom.net/' ];
		$custom = static fn () => [ 'wiki.custom.net' ];
		$lookup = static fn () => throw new \LogicException( 'Unexpected network lookup' );
		$this->assertNull( $this->policy()->check( $new, $old, [ 'nozomi.wiki' ], $custom, $lookup, self::NOW ) );
		foreach ( [ 'a.example.org/new', 'sub.wiki.custom.net/', 'nozomi.wiki.example.net/', 'notnozomi.wiki/' ] as $host ) {
			$this->assertSame( 'young', $this->policy()->check( [ 'https://' . $host ], $old,
				[ 'nozomi.wiki' ], $custom, static fn () => self::NOW, self::NOW )[0] );
		}
	}

	public function testAgeAndFailurePolicy(): void {
		$check = fn ( ?int $date, array $options = [], string $host = 'example.org' ) =>
			$this->policy( $options )->check( [ "https://$host/" ], [], [], static fn () => [],
				static fn () => $date, self::NOW )[0] ?? null;
		$this->assertNull( $check( self::LIMIT ) );
		$this->assertNull( $check( self::LIMIT - 1 ) );
		$this->assertSame( 'young', $check( self::LIMIT + 1 ) );
		$this->assertNull( $check( self::NOW, [ 'DomainAgeFilterMinimumAgeDays' => 0 ] ) );
		$this->assertNull( $check( null ) );
		$this->assertSame( 'retry', $check( null, [ 'DomainAgeFilterFailOpen' => false ] ) );
		$this->assertSame( 'restricted', $check( 0 ) );
		$this->assertSame( 'restricted', $check( null, [], 'bit.ly' ) );
		$this->assertSame( 'restricted', $check( null, [], '192.0.2.1' ) );
	}

	public function testRegistry(): void {
		$count = 0;
		$body = json_encode( [ 'ldhName' => 'EXAMPLE.COM', 'events' => [
			[ 'eventAction' => 'registration', 'eventDate' => '2010-01-01T00:00:00Z' ],
			[ 'eventAction' => 'last changed', 'eventDate' => '2025-09-01T00:00:00Z' ],
		] ] );
		$lookup = function ( $url, $ms ) use ( &$count, $body ) {
			$this->assertSame( 'https://rdap.verisign.com/com/v1/domain/example.com', $url );
			$this->assertLessThanOrEqual( 2000, $ms );
			$count++;
			return [ 200, $body ];
		};
		$cache = new HashBagOStuff();
		for ( $i = 0; $i < 2; $i++ ) {
			$r = new Registry( $cache, microtime( true ) + 2, $lookup );
			$this->assertSame( 1262304000, $r->lookup( 'example.com' ) );
		}
		$this->assertSame( 1, $count );
		$this->assertNull( Registry::parse( 'example.net', 200, $body ) );
		$this->assertNull( Registry::parse( 'example.com', 429, $body ) );
		$this->assertNull( Registry::parse( 'example.com', 404, 'not found' ) );
		$this->assertSame( 0, Registry::parse( 'example.com', 404, '{"errorCode":404}' ) );
		$this->expectException( \OverflowException::class );
		( new Registry( $cache, 0, $lookup ) )->lookup( 'example.net' );
	}
}
