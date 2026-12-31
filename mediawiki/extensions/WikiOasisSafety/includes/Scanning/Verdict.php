<?php
declare( strict_types=1 );

namespace MediaWiki\Extension\WikiOasisSafety\Scanning;

final class Verdict {

	public const OUTCOME_CLEAN = 'clean';
	public const OUTCOME_VANDALISM = 'vandalism';
	public const OUTCOME_HARMFUL = 'harmful';
	public const OUTCOME_BOTH = 'both';

	public function __construct(
		public readonly float $vandalism,
		public readonly float $harm,
		public readonly ?string $category,
		public readonly bool $isVandalism,
		public readonly bool $isHarmful
	) {
	}

	public function outcome(): string {
		return match ( true ) {
			$this->isVandalism && $this->isHarmful => self::OUTCOME_BOTH,
			$this->isVandalism => self::OUTCOME_VANDALISM,
			$this->isHarmful => self::OUTCOME_HARMFUL,
			default => self::OUTCOME_CLEAN,
		};
	}

	/**
	 * @param array<string, mixed> $answers
	 * @param array<string, string> $categories
	 */
	public static function fromAnswers(
		array $answers,
		array $categories,
		float $vandalismThreshold,
		float $harmThreshold
	): self {
		$vandalism = self::probability( $answers['vandalism'] ?? null );
		$harm = self::probability( $answers['harmful'] ?? null );

		$choice = $answers['harm_category']['choice'] ?? null;
		$category = is_string( $choice ) && isset( $categories[$choice] ) ? $choice : null;

		return new self(
			$vandalism,
			$harm,
			$category,
			$vandalism >= $vandalismThreshold,
			$harm >= $harmThreshold
		);
	}

	private static function probability( mixed $answer ): float {
		$value = is_array( $answer ) ? ( $answer['noul'] ?? null ) : null;

		return is_numeric( $value ) ? max( 0.0, min( 1.0, (float)$value ) ) : 0.0;
	}
}
