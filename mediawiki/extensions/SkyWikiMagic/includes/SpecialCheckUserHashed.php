<?php
declare( strict_types=1 );

namespace WikiOasis\WikiOasisMagic;

use ManualLogEntry;
use MediaWiki\Html\Html;
use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use Wikimedia\IPUtils;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Timestamp\ConvertibleTimestamp;

/**
 * Privacy-preserving CheckUser-style special page showing only keyed
 * HMAC-SHA256 hashes of IP addresses, IPv4 /24 subnets, IPv6 /64 and /48
 * subnets, and User-Agents. No plaintext IP addresses, raw IPv6 subnets,
 * XFF headers, or raw User-Agent strings are ever accepted or rendered.
 */
class SpecialCheckUserHashed extends SpecialPage {
	private const KEY_FILE = '/etc/cloudwiki/secrets/cu-hash-key';
	private const MAX_RESULTS = 250;
	private const SCAN_LIMIT = 5000;

	private const HASH_TOKEN_PATTERN = '/^(v4|v4\/24|v6\/64|v6\/48|ua):([0-9a-f]{8})$/';

	private const MODE_USER_IPS = 'subuserips';
	private const MODE_ACTIONS = 'subactions';
	private const MODE_USERS = 'subipusers';

	private const PERIOD_OPTIONS = [
		7 => 'checkuserhashed-period-7',
		14 => 'checkuserhashed-period-14',
		30 => 'checkuserhashed-period-30',
		90 => 'checkuserhashed-period-90',
		0 => 'checkuserhashed-period-0',
	];

	public function __construct(
		private readonly IConnectionProvider $connectionProvider
	) {
		parent::__construct( 'CheckUserHashed' );
	}

	public function getRestriction(): string {
		return 'checkuser-hashed';
	}

	public function isListed(): bool {
		return true;
	}

	protected function getGroupName(): string {
		return 'users';
	}

	public function execute( $subPage ): void {
		$this->setHeaders();
		$this->checkPermissions();
		$this->outputHeader();

		$out = $this->getOutput();
		$request = $this->getRequest();

		$targetInput = trim( (string)$request->getVal( 'target', $subPage ?? '' ) );
		$checkType = (string)$request->getVal( 'checktype', self::MODE_USER_IPS );
		if ( !in_array( $checkType, [ self::MODE_USER_IPS, self::MODE_ACTIONS, self::MODE_USERS ], true ) ) {
			$checkType = self::MODE_USER_IPS;
		}
		$periodDays = $request->getInt( 'period', 14 );
		if ( !array_key_exists( $periodDays, self::PERIOD_OPTIONS ) ) {
			$periodDays = 14;
		}
		$reason = trim( (string)$request->getVal( 'reason', '' ) );

		$periodDropdown = [];
		foreach ( self::PERIOD_OPTIONS as $days => $msgKey ) {
			$periodDropdown[$this->msg( $msgKey )->text()] = $days;
		}

		$form = HTMLForm::factory( 'ooui', [
			'target' => [
				'type' => 'text',
				'name' => 'target',
				'label-message' => 'checkuserhashed-target',
				'help-message' => 'checkuserhashed-target-help',
				'default' => $targetInput,
				'required' => true,
			],
			'checktype' => [
				'type' => 'radio',
				'name' => 'checktype',
				'label-message' => 'checkuserhashed-mode',
				'options' => [
					$this->msg( 'checkuserhashed-mode-ips' )->text() => self::MODE_USER_IPS,
					$this->msg( 'checkuserhashed-mode-actions' )->text() => self::MODE_ACTIONS,
					$this->msg( 'checkuserhashed-mode-users' )->text() => self::MODE_USERS,
				],
				'default' => $checkType,
			],
			'period' => [
				'type' => 'select',
				'name' => 'period',
				'label-message' => 'checkuserhashed-period',
				'options' => $periodDropdown,
				'default' => $periodDays,
			],
			'reason' => [
				'type' => 'text',
				'name' => 'reason',
				'label-message' => 'checkuserhashed-reason',
				'default' => $reason,
				'required' => true,
			],
		], $this->getContext() );
		$form->setMethod( 'post' )
			->setWrapperLegendMsg( 'checkuserhashed' )
			->setSubmitTextMsg( 'checkuserhashed-submit' )
			->prepareForm()
			->displayForm( false );

		if ( !$request->wasPosted() ) {
			return;
		}

		if ( $targetInput === '' || $reason === '' ) {
			$out->addHTML( Html::errorBox( $this->msg( 'checkuserhashed-missing-fields' )->text() ) );
			return;
		}

		// Explicitly forbid raw IP addresses and CIDR ranges so users cannot
		// dictionary-probe an IP to recover its hash.
		if ( IPUtils::isIPAddress( $targetInput ) || IPUtils::isValidRange( $targetInput ) ) {
			$out->addHTML( Html::errorBox( $this->msg( 'checkuserhashed-no-raw-ip' )->text() ) );
			return;
		}

		$dbr = $this->connectionProvider->getReplicaDatabase();
		if ( !$dbr->tableExists( 'cu_changes', __METHOD__ ) ) {
			$out->addHTML( Html::errorBox( $this->msg( 'checkuserhashed-no-table' )->text() ) );
			return;
		}

		$key = $this->loadHmacKey();
		if ( $key === '' ) {
			$out->addHTML( Html::errorBox( $this->msg( 'checkuserhashed-no-key' )->text() ) );
			return;
		}

		$isHashTarget = preg_match( self::HASH_TOKEN_PATTERN, $targetInput, $tokenMatch ) === 1;
		$userTarget = null;
		$logTarget = SpecialPage::getTitleFor( 'CheckUserHashed' );
		$auditComment = "[$checkType" . ( $periodDays > 0 ? ", {$periodDays}d" : ', all' ) . "] ";

		if ( $isHashTarget ) {
			$auditComment .= "token={$tokenMatch[1]}:{$tokenMatch[2]} — $reason";
			if ( $checkType === self::MODE_USER_IPS ) {
				$checkType = self::MODE_USERS;
			}
		} else {
			$userName = str_replace( '_', ' ', $targetInput );
			$userTarget = Title::makeTitleSafe( NS_USER, $userName );
			if ( !$userTarget ) {
				$out->addHTML( Html::errorBox( $this->msg( 'checkuserhashed-invalid-target' )->text() ) );
				return;
			}
			$logTarget = $userTarget;
			$auditComment .= $reason;
		}

		// Record audit entry without ever logging raw IPs.
		$logEntry = new ManualLogEntry( 'checkuser-hashed', 'check' );
		$logEntry->setPerformer( $this->getUser() );
		$logEntry->setTarget( $logTarget );
		$logEntry->setComment( $auditComment );
		$logId = $logEntry->insert();
		$logEntry->publish( $logId );

		$cutoff = null;
		if ( $periodDays > 0 ) {
			$cutoffTs = new ConvertibleTimestamp( time() - ( $periodDays * 86400 ) );
			$cutoff = $dbr->timestamp( $cutoffTs->getTimestamp() );
		}

		$hasUaTable = $dbr->tableExists( 'cu_useragent', __METHOD__ );
		$hasCommentTable = $dbr->tableExists( 'comment', __METHOD__ );

		if ( $isHashTarget ) {
			$targetToken = $tokenMatch[1] . ':' . $tokenMatch[2];
			$rawRows = $this->fetchRows( $dbr, null, $cutoff, $hasUaTable, $hasCommentTable, self::SCAN_LIMIT );
			$rows = [];
			foreach ( $rawRows as $row ) {
				$hashes = $this->computeRowHashes( $row, $hasUaTable, $key );
				if ( in_array( $targetToken, $hashes['all'], true ) ) {
					$row->_hashes = $hashes;
					$rows[] = $row;
					if ( count( $rows ) >= self::MAX_RESULTS ) {
						break;
					}
				}
			}
		} else {
			$rawRows = $this->fetchRows(
				$dbr,
				$userTarget->getText(),
				$cutoff,
				$hasUaTable,
				$hasCommentTable,
				self::MAX_RESULTS
			);
			$rows = [];
			foreach ( $rawRows as $row ) {
				$row->_hashes = $this->computeRowHashes( $row, $hasUaTable, $key );
				$rows[] = $row;
			}
		}

		if ( !$rows ) {
			$out->addHTML( Html::noticeBox( $this->msg( 'checkuserhashed-no-results' )->text() ) );
			return;
		}

		if ( $checkType === self::MODE_USER_IPS ) {
			$out->addHTML( $this->renderIpsMode( $rows ) );
		} elseif ( $checkType === self::MODE_USERS ) {
			if ( !$isHashTarget ) {
				$userHashes = [];
				foreach ( $rows as $row ) {
					foreach ( [ $row->_hashes['ip'], $row->_hashes['subnet'] ] as $h ) {
						if ( $h !== '—' ) {
							$userHashes[$h] = true;
						}
					}
				}
				if ( !$userHashes ) {
					$out->addHTML( Html::noticeBox( $this->msg( 'checkuserhashed-no-results' )->text() ) );
					return;
				}
				$allRows = $this->fetchRows( $dbr, null, $cutoff, $hasUaTable, false, self::SCAN_LIMIT );
				$matchedRows = [];
				foreach ( $allRows as $r ) {
					$h = $this->computeRowHashes( $r, $hasUaTable, $key );
					if ( isset( $userHashes[$h['ip']] ) || isset( $userHashes[$h['subnet']] ) ) {
						$r->_hashes = $h;
						$matchedRows[] = $r;
					}
				}
				$out->addHTML( $this->renderUsersMode( $matchedRows, $userHashes ) );
			} else {
				$out->addHTML( $this->renderUsersMode( $rows, [ $targetToken => true ] ) );
			}
		} else {
			$out->addHTML( $this->renderActionsMode( $rows, $hasCommentTable ) );
		}

		$out->addHTML(
			Html::element(
				'p',
				[ 'class' => 'mw-checkuserhashed-note', 'style' => 'margin-top:0.75em;font-size:0.9em;opacity:0.85;' ],
				$this->msg( 'checkuserhashed-footer-note', count( $rows ) )->text()
			)
		);
	}

	/**
	 * @return list<\stdClass>
	 */
	private function fetchRows(
		$dbr,
		?string $userName,
		?string $cutoff,
		bool $hasUaTable,
		bool $hasCommentTable,
		int $limit
	): array {
		$qb = $dbr->newSelectQueryBuilder()
			->select( [
				'cuc_timestamp',
				'cuc_namespace',
				'cuc_title',
				'cuc_ip_hex',
				'cuc_minor',
				'cuc_this_oldid',
				'cuc_last_oldid',
				'cuc_type',
				'actor_name',
			] )
			->from( 'cu_changes' )
			->join( 'actor', null, 'actor_id = cuc_actor' )
			->orderBy( 'cuc_timestamp', 'DESC' )
			->limit( $limit )
			->caller( __METHOD__ );

		if ( $userName !== null ) {
			$qb->where( [ 'actor_name' => $userName ] );
		}
		if ( $cutoff !== null ) {
			$qb->where( $dbr->expr( 'cuc_timestamp', '>=', $cutoff ) );
		}
		if ( $hasUaTable ) {
			$qb->select( 'cuua_text' )
				->leftJoin( 'cu_useragent', null, 'cuua_id = cuc_agent_id' );
		}
		if ( $hasCommentTable ) {
			$qb->select( 'comment_text' )
				->leftJoin( 'comment', null, 'comment_id = cuc_comment_id' );
		}

		return iterator_to_array( $qb->fetchResultSet() );
	}

	/**
	 * @param list<\stdClass> $rows
	 */
	private function renderIpsMode( array $rows ): string {
		$groups = [];
		foreach ( $rows as $row ) {
			$ipHash = $row->_hashes['ip'];
			$subnetHash = $row->_hashes['subnet'];
			$uaHash = $row->_hashes['ua'];
			$ts = (string)$row->cuc_timestamp;

			if ( !isset( $groups[$ipHash] ) ) {
				$groups[$ipHash] = [
					'ip' => $ipHash,
					'subnet' => $subnetHash,
					'count' => 0,
					'first' => $ts,
					'last' => $ts,
					'uas' => [],
				];
			}
			$groups[$ipHash]['count']++;
			if ( $ts < $groups[$ipHash]['first'] ) {
				$groups[$ipHash]['first'] = $ts;
			}
			if ( $ts > $groups[$ipHash]['last'] ) {
				$groups[$ipHash]['last'] = $ts;
			}
			if ( $uaHash !== '—' ) {
				$groups[$ipHash]['uas'][$uaHash] = ( $groups[$ipHash]['uas'][$uaHash] ?? 0 ) + 1;
			}
		}

		$lang = $this->getLanguage();
		$user = $this->getUser();

		$html = Html::element( 'h3', [], $this->msg( 'checkuserhashed-mode-ips' )->text() );
		$html .= Html::openElement( 'table', [ 'class' => 'wikitable sortable' ] )
			. Html::rawElement( 'thead', [],
				Html::rawElement( 'tr', [],
					Html::element( 'th', [], $this->msg( 'checkuserhashed-col-ip-hash' )->text() )
					. Html::element( 'th', [], $this->msg( 'checkuserhashed-col-subnet-hash' )->text() )
					. Html::element( 'th', [], $this->msg( 'checkuserhashed-col-edits' )->text() )
					. Html::element( 'th', [], $this->msg( 'checkuserhashed-col-first' )->text() )
					. Html::element( 'th', [], $this->msg( 'checkuserhashed-col-last' )->text() )
					. Html::element( 'th', [], $this->msg( 'checkuserhashed-col-ua-hash' )->text() )
				)
			)
			. Html::openElement( 'tbody' );

		foreach ( $groups as $g ) {
			$uaChips = [];
			foreach ( $g['uas'] as $ua => $cnt ) {
				$uaChips[] = Html::element( 'code', [], $ua ) . " ($cnt)";
			}
			$html .= Html::rawElement( 'tr', [],
				Html::rawElement( 'td', [], Html::element( 'code', [], $g['ip'] ) )
				. Html::rawElement( 'td', [], Html::element( 'code', [], $g['subnet'] ) )
				. Html::element( 'td', [], (string)$g['count'] )
				. Html::element( 'td', [], $lang->userTimeAndDate( $g['first'], $user ) )
				. Html::element( 'td', [], $lang->userTimeAndDate( $g['last'], $user ) )
				. Html::rawElement( 'td', [], $uaChips ? implode( '<br>', $uaChips ) : '—' )
			);
		}

		return $html . Html::closeElement( 'tbody' ) . Html::closeElement( 'table' );
	}

	/**
	 * @param list<\stdClass> $rows
	 * @param array<string, bool> $highlightHashes
	 */
	private function renderUsersMode( array $rows, array $highlightHashes ): string {
		$users = [];
		foreach ( $rows as $row ) {
			$name = (string)$row->actor_name;
			$ts = (string)$row->cuc_timestamp;
			if ( !isset( $users[$name] ) ) {
				$users[$name] = [
					'name' => $name,
					'count' => 0,
					'first' => $ts,
					'last' => $ts,
					'ips' => [],
					'subnets' => [],
					'uas' => [],
				];
			}
			$users[$name]['count']++;
			if ( $ts < $users[$name]['first'] ) {
				$users[$name]['first'] = $ts;
			}
			if ( $ts > $users[$name]['last'] ) {
				$users[$name]['last'] = $ts;
			}
			if ( $row->_hashes['ip'] !== '—' ) {
				$users[$name]['ips'][$row->_hashes['ip']] = true;
			}
			if ( $row->_hashes['subnet'] !== '—' ) {
				$users[$name]['subnets'][$row->_hashes['subnet']] = true;
			}
			if ( $row->_hashes['ua'] !== '—' ) {
				$users[$name]['uas'][$row->_hashes['ua']] = true;
			}
		}

		uasort( $users, static fn ( array $a, array $b ): int => strcmp( $b['last'], $a['last'] ) );

		$lang = $this->getLanguage();
		$viewer = $this->getUser();
		$linkRenderer = $this->getLinkRenderer();

		$html = Html::element( 'h3', [], $this->msg( 'checkuserhashed-mode-users' )->text() );
		$html .= Html::openElement( 'table', [ 'class' => 'wikitable sortable' ] )
			. Html::rawElement( 'thead', [],
				Html::rawElement( 'tr', [],
					Html::element( 'th', [], $this->msg( 'checkuserhashed-col-user' )->text() )
					. Html::element( 'th', [], $this->msg( 'checkuserhashed-col-edits' )->text() )
					. Html::element( 'th', [], $this->msg( 'checkuserhashed-col-first' )->text() )
					. Html::element( 'th', [], $this->msg( 'checkuserhashed-col-last' )->text() )
					. Html::element( 'th', [], $this->msg( 'checkuserhashed-col-ip-hash' )->text() )
					. Html::element( 'th', [], $this->msg( 'checkuserhashed-col-subnet-hash' )->text() )
					. Html::element( 'th', [], $this->msg( 'checkuserhashed-col-ua-hash' )->text() )
				)
			)
			. Html::openElement( 'tbody' );

		foreach ( $users as $u ) {
			$userLink = $this->formatUserLinks( $u['name'], $linkRenderer );
			$ipChips = $this->formatHashChips( array_keys( $u['ips'] ), $highlightHashes );
			$subnetChips = $this->formatHashChips( array_keys( $u['subnets'] ), $highlightHashes );
			$uaChips = $this->formatHashChips( array_keys( $u['uas'] ), $highlightHashes );

			$html .= Html::rawElement( 'tr', [],
				Html::rawElement( 'td', [], $userLink )
				. Html::element( 'td', [], (string)$u['count'] )
				. Html::element( 'td', [], $lang->userTimeAndDate( $u['first'], $viewer ) )
				. Html::element( 'td', [], $lang->userTimeAndDate( $u['last'], $viewer ) )
				. Html::rawElement( 'td', [], $ipChips )
				. Html::rawElement( 'td', [], $subnetChips )
				. Html::rawElement( 'td', [], $uaChips )
			);
		}

		return $html . Html::closeElement( 'tbody' ) . Html::closeElement( 'table' );
	}

	/**
	 * @param list<\stdClass> $rows
	 */
	private function renderActionsMode( array $rows, bool $hasCommentTable ): string {
		$lang = $this->getLanguage();
		$viewer = $this->getUser();
		$linkRenderer = $this->getLinkRenderer();

		$html = Html::element( 'h3', [], $this->msg( 'checkuserhashed-mode-actions' )->text() );
		$html .= Html::openElement( 'ul', [ 'class' => 'mw-checkuser-actions-list', 'style' => 'list-style:none;margin-left:0;' ] );

		foreach ( $rows as $row ) {
			$ts = $lang->userTimeAndDate( (string)$row->cuc_timestamp, $viewer );
			$pageTitle = Title::makeTitleSafe( (int)$row->cuc_namespace, (string)$row->cuc_title );

			$diffPart = '';
			if ( $pageTitle && (int)$row->cuc_this_oldid > 0 ) {
				$diffPart = '('
					. $linkRenderer->makeKnownLink(
						$pageTitle,
						$this->msg( 'diff' )->text(),
						[],
						[ 'diff' => (int)$row->cuc_this_oldid, 'oldid' => (int)$row->cuc_last_oldid ]
					)
					. ' | '
					. $linkRenderer->makeKnownLink(
						$pageTitle,
						$this->msg( 'hist' )->text(),
						[],
						[ 'action' => 'history' ]
					)
					. ') ';
			}

			$flags = '';
			if ( (int)$row->cuc_type === RC_NEW ) {
				$flags .= Html::element( 'abbr', [ 'class' => 'newpage', 'title' => 'New page' ], 'N' ) . ' ';
			}
			if ( (int)$row->cuc_minor === 1 ) {
				$flags .= Html::element( 'abbr', [ 'class' => 'minoredit', 'title' => 'Minor edit' ], 'm' ) . ' ';
			}

			$pageLink = $pageTitle
				? $linkRenderer->makeLink( $pageTitle )
				: Html::element( 'span', [], (string)$row->cuc_title );
			$userLinks = $this->formatUserLinks( (string)$row->actor_name, $linkRenderer );

			$commentText = $hasCommentTable ? trim( (string)( $row->comment_text ?? '' ) ) : '';
			$commentPart = $commentText !== ''
				? ' ' . Html::element( 'span', [ 'class' => 'comment' ], "($commentText)" )
				: '';

			$hashesLine = Html::rawElement( 'div', [ 'style' => 'font-size:0.88em;margin-left:1.5em;opacity:0.9;' ],
				Html::element( 'code', [], $row->_hashes['ip'] ) . ' · '
				. Html::element( 'code', [], $row->_hashes['subnet'] ) . ' · '
				. Html::element( 'code', [], $row->_hashes['ua'] )
			);

			$html .= Html::rawElement( 'li', [ 'style' => 'margin-bottom:0.45em;padding-bottom:0.35em;border-bottom:1px solid var(--border-color-subtle, #eaecf0);' ],
				Html::element( 'span', [ 'class' => 'mw-checkuser-time' ], $ts )
				. ' . . ' . $diffPart . $flags . $pageLink . ' . . ' . $userLinks . $commentPart
				. $hashesLine
			);
		}

		return $html . Html::closeElement( 'ul' );
	}

	private function formatUserLinks( string $userName, $linkRenderer ): string {
		$userTitle = Title::makeTitleSafe( NS_USER, $userName );
		$talkTitle = Title::makeTitleSafe( NS_USER_TALK, $userName );
		$contribsTitle = SpecialPage::getTitleFor( 'Contributions', $userName );

		$mainLink = $userTitle ? $linkRenderer->makeLink( $userTitle, $userName ) : Html::element( 'span', [], $userName );
		$tools = [];
		if ( $talkTitle ) {
			$tools[] = $linkRenderer->makeLink( $talkTitle, $this->msg( 'talkpagelinktext' )->text() );
		}
		$tools[] = $linkRenderer->makeKnownLink( $contribsTitle, $this->msg( 'contribslink' )->text() );

		return $mainLink . ' (' . implode( ' | ', $tools ) . ')';
	}

	/**
	 * @param list<string> $hashes
	 * @param array<string, bool> $highlight
	 */
	private function formatHashChips( array $hashes, array $highlight ): string {
		if ( !$hashes ) {
			return '—';
		}
		$parts = [];
		foreach ( $hashes as $h ) {
			$attrs = isset( $highlight[$h] ) ? [ 'style' => 'font-weight:bold;' ] : [];
			$parts[] = Html::element( 'code', $attrs, $h );
		}
		return implode( '<br>', $parts );
	}

	/**
	 * @return array{ip: string, subnet: string, ua: string, all: list<string>}
	 */
	private function computeRowHashes( \stdClass $row, bool $hasUaTable, string $key ): array {
		$ipHex = (string)( $row->cuc_ip_hex ?? '' );
		[ $ipHash, $subnetHash ] = $this->hashIpHex( $ipHex, $key );
		$uaRaw = $hasUaTable ? (string)( $row->cuua_text ?? '' ) : '';
		$uaHash = $uaRaw !== '' ? ( 'ua:' . $this->shortHmac( "cu-ua\n" . $uaRaw, $key ) ) : '—';

		$all = [];
		foreach ( [ $ipHash, $subnetHash, $uaHash ] as $h ) {
			if ( $h !== '—' ) {
				$all[] = $h;
			}
		}

		return [
			'ip' => $ipHash,
			'subnet' => $subnetHash,
			'ua' => $uaHash,
			'all' => $all,
		];
	}

	/** @return array{0: string, 1: string} */
	private function hashIpHex( string $ipHex, string $key ): array {
		if ( $ipHex === '' ) {
			return [ '—', '—' ];
		}
		$ip = IPUtils::formatHex( $ipHex );
		if ( !is_string( $ip ) || $ip === '' ) {
			return [ '—', '—' ];
		}
		if ( IPUtils::isIPv6( $ip ) ) {
			$r64 = IPUtils::sanitizeRange( "$ip/64" );
			$r48 = IPUtils::sanitizeRange( "$ip/48" );
			return [
				'v6/64:' . $this->shortHmac( "cu-v6-64\n" . $r64, $key ),
				'v6/48:' . $this->shortHmac( "cu-v6-48\n" . $r48, $key ),
			];
		}
		if ( IPUtils::isIPv4( $ip ) ) {
			$r24 = IPUtils::sanitizeRange( "$ip/24" );
			return [
				'v4:' . $this->shortHmac( "cu-v4\n" . $ip, $key ),
				'v4/24:' . $this->shortHmac( "cu-v4-24\n" . $r24, $key ),
			];
		}
		return [ '—', '—' ];
	}

	private function shortHmac( string $msg, string $key ): string {
		return substr( hash_hmac( 'sha256', $msg, $key ), 0, 8 );
	}

	private function loadHmacKey(): string {
		if ( is_readable( self::KEY_FILE ) ) {
			$raw = @file_get_contents( self::KEY_FILE );
			if ( is_string( $raw ) && strlen( $raw ) >= 16 ) {
				return $raw;
			}
		}
		$secret = (string)( $this->getConfig()->get( 'SecretKey' ) ?? '' );
		if ( $secret === '' ) {
			return '';
		}
		return hash_hmac( 'sha256', 'cloudwiki-checkuser-hashed-v1', $secret, true );
	}
}
