<?php
declare( strict_types=1 );

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../../includes/Scanning/Verdict.php';

use MediaWiki\Extension\WikiOasisSafety\Scanning\Verdict;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass( Verdict::class )]
class VerdictTest extends TestCase {
	private const CATEGORIES = [
		'threats' => 'Threats of violence',
		'harassment' => 'Harassment of a real person',
	];

	private static function verdict( array $answers ): Verdict {
		return Verdict::fromAnswers( $answers, self::CATEGORIES, 0.85, 0.75 );
	}

	public static function provideOutcomes(): array {
		return [
			'nothing flagged' => [ 0.1, 0.1, Verdict::OUTCOME_CLEAN ],
			'vandalism at the threshold' => [ 0.85, 0.1, Verdict::OUTCOME_VANDALISM ],
			'vandalism just under it' => [ 0.849, 0.1, Verdict::OUTCOME_CLEAN ],
			'harmful at the threshold' => [ 0.1, 0.75, Verdict::OUTCOME_HARMFUL ],
			'both' => [ 0.9, 0.9, Verdict::OUTCOME_BOTH ],
		];
	}

	#[DataProvider( 'provideOutcomes' )]
	#[TestDox( 'thresholds decide the outcome' )]
	public function testOutcome( float $vandalism, float $harm, string $expected ): void {
		$verdict = self::verdict( [
			'vandalism' => [ 'noul' => $vandalism ],
			'harmful' => [ 'noul' => $harm ],
		] );

		$this->assertSame( $expected, $verdict->outcome() );
	}

	#[TestDox( 'a category Jev chose is kept only when it is one that was offered' )]
	public function testCategory(): void {
		$this->assertSame( 'threats', self::verdict( [
			'harm_category' => [ 'choice' => 'threats' ],
		] )->category );

		$this->assertNull( self::verdict( [ 'harm_category' => [ 'choice' => 'none' ] ] )->category );
		$this->assertNull( self::verdict( [ 'harm_category' => [ 'choice' => 'invented' ] ] )->category );
	}

	#[TestDox( 'a missing or malformed answer counts as nothing found, never as a flag' )]
	public function testMalformedAnswers(): void {
		$verdict = self::verdict( [
			'vandalism' => [ 'noul' => 'high' ],
			'harmful' => 'yes',
		] );

		$this->assertSame( 0.0, $verdict->vandalism );
		$this->assertSame( 0.0, $verdict->harm );
		$this->assertSame( Verdict::OUTCOME_CLEAN, $verdict->outcome() );
	}

	#[TestDox( 'probabilities outside 0 to 1 are clamped' )]
	public function testClamped(): void {
		$verdict = self::verdict( [
			'vandalism' => [ 'noul' => 4 ],
			'harmful' => [ 'noul' => -1 ],
		] );

		$this->assertSame( 1.0, $verdict->vandalism );
		$this->assertSame( 0.0, $verdict->harm );
	}
}
