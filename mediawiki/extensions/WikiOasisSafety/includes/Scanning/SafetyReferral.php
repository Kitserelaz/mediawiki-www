<?php
declare( strict_types=1 );

namespace MediaWiki\Extension\WikiOasisSafety\Scanning;

use MediaWiki\Extension\WikiOasisSafety\Portal\PortalClient;
use MediaWiki\Logger\LoggerFactory;

class SafetyReferral {

	private PortalClient $portal;

	public function __construct( ?PortalClient $portal = null ) {
		$this->portal = $portal ?? new PortalClient();
	}

	/**
	 * @param array<string, mixed> $context
	 */
	public function refer( array $context, Verdict $verdict, ?string $categoryLabel ): ?string {
		$what = $context['mode'] === Scanner::MODE_PAGE ? 'the page' : 'an edit to';
		$details = sprintf(
			'Jev flagged %s %s on %s as possibly needing safety review (%s, likelihood %d%%). '
				. 'Revision %d%s. %s',
			$what,
			$context['title'],
			$context['wiki'],
			$categoryLabel ?? 'unclassified',
			(int)round( $verdict->harm * 100 ),
			$context['revision'],
			$context['author'] !== null ? ' by ' . $context['author'] : '',
			$context['diff_url']
		);

		$answers = [
			'page' => [ $context['title'] ],
			'wiki' => [ $context['wiki'] ],
			'details' => $details,
			'revision' => $context['revision'],
			'revision_url' => $context['diff_url'],
			'scan_mode' => $context['mode'],
			'edit_summary' => $context['summary'],
			'jev' => [
				'harm' => $verdict->harm,
				'vandalism' => $verdict->vandalism,
			],
		];

		$roles = [ 'pages' => 'page', 'wikis' => 'wiki', 'details' => 'details' ];

		if ( $context['author'] !== null ) {
			$answers['user'] = [ $context['author'] ];
			$roles['users'] = 'user';
		}

		$status = $this->portal->submit( [
			'type' => 'report',
			'flow' => 'jev',
			'wiki' => $context['wiki'],
			'anonymous' => true,
			'automated' => true,
			'reporter' => null,
			'subject' => mb_substr( sprintf( 'Automated safety flag: %s', $context['title'] ), 0, 200 ),
			'summary' => $details,
			'answers' => $answers,
			'roles' => $roles,
			'categories' => $verdict->category !== null
				? [ [ 'id' => $verdict->category, 'label' => $categoryLabel, 'group' => 'automated' ] ]
				: [],
		] );

		if ( !$status->isGood() ) {
			Metrics::referral( 'failed' );

			LoggerFactory::getInstance( 'WikiOasisSafety' )->error(
				'Could not refer revision {revision} to TSPortal: {reason}',
				[
					'revision' => $context['revision'],
					'reason' => $status->getMessages()[0]->getKey(),
				]
			);

			return null;
		}

		$reference = $status->getValue()['reference'] ?? null;

		Metrics::referral( !empty( $status->getValue()['queued'] ) ? 'queued' : 'filed' );

		return is_string( $reference ) && $reference !== '' ? $reference : null;
	}
}
