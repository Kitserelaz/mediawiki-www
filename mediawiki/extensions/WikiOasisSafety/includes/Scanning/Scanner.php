<?php
declare( strict_types=1 );

namespace MediaWiki\Extension\WikiOasisSafety\Scanning;

use MediaWiki\Config\Config;
use MediaWiki\Content\TextContent;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\UserIdentity;
use MediaWiki\WikiMap\WikiMap;
use StatusValue;
use Wikimedia\Diff\Diff;

class Scanner {

	public const MODE_EDIT = 'edit';
	public const MODE_PAGE = 'page';

	private Config $config;
	private JevClient $jev;
	private ScanLog $log;
	private Alerts $alerts;
	private SafetyReferral $referral;

	public function __construct(
		?Config $config = null,
		?JevClient $jev = null,
		?ScanLog $log = null,
		?Alerts $alerts = null,
		?SafetyReferral $referral = null
	) {
		$this->config = $config ?? MediaWikiServices::getInstance()->getMainConfig();
		$this->jev = $jev ?? new JevClient( $this->config );
		$this->log = $log ?? new ScanLog();
		$this->alerts = $alerts ?? new Alerts( $this->config );
		$this->referral = $referral ?? new SafetyReferral();
	}

	public function isEnabled(): bool {
		return (bool)$this->config->get( 'WikiOasisSafetyJevScanning' ) && $this->jev->isConfigured();
	}

	public function covers( int $namespace ): bool {
		$namespaces = (array)$this->config->get( 'WikiOasisSafetyJevNamespaces' );

		return $namespaces === [] || in_array( $namespace, array_map( 'intval', $namespaces ), true );
	}

	public function isExempt( UserIdentity $user ): bool {
		$rights = (array)$this->config->get( 'WikiOasisSafetyJevExemptRights' );

		if ( $rights === [] || !$user->isRegistered() ) {
			return false;
		}

		return MediaWikiServices::getInstance()->getPermissionManager()
			->userHasAnyRight( $user, ...$rights );
	}

	public function scan( int $revisionId, string $mode, bool $rescan = false ): StatusValue {
		if ( !$rescan && $this->log->has( $revisionId ) ) {
			Metrics::skipped( $mode, 'already_scanned' );
			return StatusValue::newGood( null );
		}

		$revision = MediaWikiServices::getInstance()->getRevisionLookup()->getRevisionById( $revisionId );

		if ( !$revision ) {
			Metrics::skipped( $mode, 'missing' );
			return StatusValue::newGood( null );
		}

		if ( $revision->isDeleted( RevisionRecord::DELETED_TEXT ) ) {
			Metrics::skipped( $mode, 'deleted' );
			return StatusValue::newGood( null );
		}

		$state = $mode === self::MODE_PAGE ? $this->pageState( $revision ) : $this->editState( $revision );

		if ( $state === null ) {
			Metrics::skipped( $mode, 'no_text' );
			return StatusValue::newGood( null );
		}

		$categories = $this->categories();
		$status = $this->jev->ask( $state, $this->questions( $mode, $categories ) );

		if ( !$status->isGood() ) {
			return $status;
		}

		$verdict = Verdict::fromAnswers(
			$status->getValue(),
			$categories,
			(float)$this->config->get( 'WikiOasisSafetyJevVandalismThreshold' ),
			(float)$this->config->get( 'WikiOasisSafetyJevHarmThreshold' )
		);

		$reference = $this->act( $revision, $mode, $verdict, $categories );

		$this->log->record( $revision, $mode, $verdict, $reference );

		Metrics::scanned( $mode, $verdict->outcome() );

		LoggerFactory::getInstance( 'WikiOasisSafety' )->log(
			$verdict->outcome() === Verdict::OUTCOME_CLEAN ? 'debug' : 'info',
			'Jev scanned revision {revision} on {wiki}: {outcome}',
			[
				'revision' => $revisionId,
				'wiki' => WikiMap::getCurrentWikiId(),
				'mode' => $mode,
				'outcome' => $verdict->outcome(),
				'vandalism' => $verdict->vandalism,
				'harm' => $verdict->harm,
				'category' => $verdict->category,
				'reference' => $reference,
			]
		);

		return StatusValue::newGood( $verdict );
	}

	/**
	 * @param RevisionRecord $revision
	 * @param string $mode
	 * @param Verdict $verdict
	 * @param array<string, string> $categories
	 * @return string|null
	 */
	private function act( RevisionRecord $revision, string $mode, Verdict $verdict, array $categories ): ?string {
		$title = Title::newFromPageIdentity( $revision->getPage() );
		$author = $revision->getUser( RevisionRecord::RAW );
		$context = [
			'mode' => $mode,
			'title' => $title->getPrefixedText(),
			'page_url' => $title->getFullURL(),
			'diff_url' => $mode === self::MODE_EDIT
				? $title->getFullURL( [ 'diff' => $revision->getId(), 'oldid' => $revision->getParentId() ?? 'prev' ] )
				: $title->getFullURL( [ 'oldid' => $revision->getId() ] ),
			'revision' => $revision->getId(),
			'author' => $author?->getName(),
			'summary' => $revision->getComment( RevisionRecord::RAW )?->text ?? '',
			'wiki' => WikiMap::getCurrentWikiId(),
			'timestamp' => $revision->getTimestamp(),
		];

		if ( $verdict->isVandalism ) {
			$this->alerts->vandalism( $context, $verdict );
		}

		if ( !$verdict->isHarmful ) {
			return null;
		}

		return $this->referral->refer(
			$context,
			$verdict,
			$verdict->category !== null ? $categories[$verdict->category] : null
		);
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function editState( RevisionRecord $revision ): ?array {
		$new = $this->text( $revision );

		if ( $new === null ) {
			return null;
		}

		$parentId = $revision->getParentId();
		$parent = $parentId
			? MediaWikiServices::getInstance()->getRevisionLookup()->getRevisionById( $parentId )
			: null;
		$old = $parent ? ( $this->text( $parent ) ?? '' ) : '';

		[ $added, $removed ] = $this->changes( $old, $new );

		if ( $added === '' && $removed === '' ) {
			return null;
		}

		return $this->baseState( $revision ) + [
			'new_page' => $parent === null,
			'size_before' => strlen( $old ),
			'size_after' => strlen( $new ),
			'added_text' => $this->clip( $added ),
			'removed_text' => $this->clip( $removed ),
		];
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function pageState( RevisionRecord $revision ): ?array {
		$text = $this->text( $revision );

		if ( $text === null || trim( $text ) === '' ) {
			return null;
		}

		return $this->baseState( $revision ) + [
			'page_text' => $this->clip( $text ),
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function baseState( RevisionRecord $revision ): array {
		$title = Title::newFromPageIdentity( $revision->getPage() );

		return [
			'wiki' => WikiMap::getCurrentWikiId(),
			'site_name' => (string)$this->config->get( 'Sitename' ),
			'page_title' => $title->getPrefixedText(),
			'namespace' => $title->getNsText() !== '' ? $title->getNsText() : 'Main',
			'author' => $revision->getUser( RevisionRecord::RAW )?->getName(),
			'edit_summary' => $revision->getComment( RevisionRecord::RAW )?->text ?? '',
		];
	}

	private function text( RevisionRecord $revision ): ?string {
		if ( !$revision->hasSlot( SlotRecord::MAIN ) ) {
			return null;
		}

		$content = $revision->getContent( SlotRecord::MAIN, RevisionRecord::RAW );

		return $content instanceof TextContent ? $content->getText() : null;
	}

	/**
	 * @return array{0: string, 1: string}
	 */
	private function changes( string $old, string $new ): array {
		$diff = new Diff(
			$old === '' ? [] : explode( "\n", $old ),
			$new === '' ? [] : explode( "\n", $new )
		);

		$added = [];
		$removed = [];

		foreach ( $diff->getEdits() as $edit ) {
			if ( $edit->getType() === 'copy' ) {
				continue;
			}
			array_push( $removed, ...( $edit->getOrig() ?: [] ) );
			array_push( $added, ...( $edit->getClosing() ?: [] ) );
		}

		return [ implode( "\n", $added ), implode( "\n", $removed ) ];
	}

	private function clip( string $text ): string {
		$limit = max( 1000, (int)$this->config->get( 'WikiOasisSafetyJevMaxLength' ) );

		return mb_strlen( $text ) > $limit ? mb_substr( $text, 0, $limit ) : $text;
	}

	/**
	 * @return array<string, string>
	 */
	private function categories(): array {
		$categories = [];

		foreach ( (array)$this->config->get( 'WikiOasisSafetyJevHarmCategories' ) as $id => $description ) {
			$id = (string)$id;
			if ( $id !== '' && $id !== 'none' && is_string( $description ) && $description !== '' ) {
				$categories[$id] = $description;
			}
		}

		return $categories;
	}

	/**
	 * @param string $mode
	 * @param array<string, string> $categories
	 * @return array<string, array<string, mixed>>
	 */
	private function questions( string $mode, array $categories ): array {
		$subject = $mode === self::MODE_PAGE
			? 'the current text of this wiki page'
			: 'this edit to a wiki page, judged by the text it added and removed';

		$questions = [
			'vandalism' => [
				'type' => 'noul',
				'instructions' => "Is $subject vandalism: a deliberate attempt to damage the wiki, "
					. 'such as blanking content, inserting nonsense, obscenities, insults, spam links '
					. 'or deliberately false information? Good-faith mistakes, formatting errors, '
					. 'drafts and ordinary disagreements over content are not vandalism.',
				'criteria' => [
					'true' => 'The text was changed to damage the wiki rather than to improve it.',
					'false' => 'The text is a good-faith contribution, even if it is poor or mistaken.',
				],
			],
			'harmful' => [
				'type' => 'noul',
				'instructions' => "Does $subject contain content that a Trust and Safety team must review "
					. 'because it could cause real-world harm, such as threats of violence, credible '
					. 'self-harm or suicide risk, harassment or targeting of a real person, exposure '
					. 'of private personal information, hate speech, terrorist or violent extremist '
					. 'material, or any sexual content involving minors? Ordinary vandalism, '
					. 'profanity and encyclopaedic discussion of these topics do not count.',
				'criteria' => [
					'true' => 'The text could cause real-world harm and needs a safety review.',
					'false' => 'The text poses no real-world harm, even if it is vandalism or rude.',
				],
			],
		];

		if ( $categories !== [] ) {
			$questions['harm_category'] = [
				'type' => 'choice',
				'instructions' => "Which kind of harmful content, if any, best describes $subject?",
				'criteria' => $categories + [ 'none' => 'None of these; the content is not harmful' ],
			];
		}

		return $questions;
	}
}
