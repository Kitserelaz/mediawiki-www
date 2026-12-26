<?php

declare( strict_types=1 );

namespace MediaWiki\Extension\CheckUser\CheckUser;

use MediaWiki\Block\DatabaseBlockStore;
use MediaWiki\CommentFormatter\CommentFormatter;
use MediaWiki\CommentStore\CommentStore;
use MediaWiki\Exception\PermissionsError;
use MediaWiki\Exception\UserBlockedError;
use MediaWiki\Extension\CheckUser\CheckUser\Pagers\AbstractCheckUserPager;
use MediaWiki\Extension\CheckUser\CheckUser\Pagers\CheckUserGetActionsPager;
use MediaWiki\Extension\CheckUser\CheckUser\Pagers\CheckUserGetIPsPager;
use MediaWiki\Extension\CheckUser\CheckUser\Pagers\CheckUserGetUsersPager;
use MediaWiki\Extension\CheckUser\CheckUser\Widgets\CIDRCalculator;
use MediaWiki\Extension\CheckUser\Hook\HookRunner;
use MediaWiki\Extension\CheckUser\Services\CheckUserLogService;
use MediaWiki\Extension\CheckUser\Services\CheckUserLookupUtils;
use MediaWiki\Extension\CheckUser\Services\CheckUserMultiLockUrlLookup;
use MediaWiki\Extension\CheckUser\Services\CheckUserUtilityService;
use MediaWiki\Extension\CheckUser\Services\TokenManager;
use MediaWiki\Extension\CheckUser\Services\TokenQueryManager;
use MediaWiki\Extension\CheckUser\Services\UserAgentClientHintsFormatter;
use MediaWiki\Extension\CheckUser\Services\UserAgentClientHintsLookup;
use MediaWiki\Extension\CheckUser\SuggestedInvestigations\Services\SuggestedInvestigationsCaseLookupService;
use MediaWiki\Extension\CheckUser\SuggestedInvestigations\Services\SuggestedInvestigationsMessageRenderer;
use MediaWiki\Html\FormOptions;
use MediaWiki\Html\Html;
use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\Logging\LogFormatterFactory;
use MediaWiki\Message\Message;
use MediaWiki\Page\LinkBatchFactory;
use MediaWiki\Permissions\PermissionManager;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFormatter;
use MediaWiki\User\CentralId\CentralIdLookup;
use MediaWiki\User\CentralId\CentralIdLookupFactory;
use MediaWiki\User\Options\UserOptionsLookup;
use MediaWiki\User\TempUser\TempUserConfig;
use MediaWiki\User\UserEditTracker;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserGroupManager;
use MediaWiki\User\UserIdentity;
use MediaWiki\User\UserIdentityLookup;
use MediaWiki\User\UserIdentityValue;
use MediaWiki\User\UserNamePrefixSearch;
use MediaWiki\User\UserNameUtils;
use MediaWiki\Utils\MWTimestamp;
use OOUI\IconWidget;
use Wikimedia\IPUtils;
use Wikimedia\Rdbms\IConnectionProvider;

class SpecialCheckUser extends SpecialPage {
	/**
	 * The possible subtypes represented as constants.
	 * The constants represent the old string values
	 * for backwards compatibility.
	 */
	public const SUBTYPE_GET_IPS = 'subuserips';

	public const SUBTYPE_GET_ACTIONS = 'subactions';

	public const SUBTYPE_GET_USERS = 'subipusers';

	public const SUBTYPE_GET_USERS_BY_AGENT = 'subagentusers';

	public const SUBTYPE_GET_USERS_BY_SHARED_DEVICE = 'subshareddevices';

	/**
	 * @var FormOptions the form parameters.
	 */
	protected $opts;

	private readonly CentralIdLookup $centralIdLookup;

	public function __construct(
		private readonly LinkBatchFactory $linkBatchFactory,
		private readonly UserGroupManager $userGroupManager,
		CentralIdLookupFactory $centralIdLookupFactory,
		private readonly PermissionManager $permissionManager,
		private readonly UserIdentityLookup $userIdentityLookup,
		private readonly TokenQueryManager $tokenQueryManager,
		private readonly IConnectionProvider $dbProvider,
		private readonly UserFactory $userFactory,
		private readonly CheckUserLogService $checkUserLogService,
		private readonly CommentFormatter $commentFormatter,
		private readonly UserEditTracker $userEditTracker,
		private readonly UserNamePrefixSearch $userNamePrefixSearch,
		private readonly UserNameUtils $userNameUtils,
		private readonly HookRunner $hookRunner,
		private readonly CheckUserUtilityService $checkUserUtilityService,
		private readonly CommentStore $commentStore,
		private readonly UserAgentClientHintsLookup $clientHintsLookup,
		private readonly UserAgentClientHintsFormatter $clientHintsFormatter,
		private readonly CheckUserLookupUtils $checkUserLookupUtils,
		private readonly LogFormatterFactory $logFormatterFactory,
		private readonly UserOptionsLookup $userOptionsLookup,
		private readonly DatabaseBlockStore $blockStore,
		private readonly TempUserConfig $tempUserConfig,
		private readonly SuggestedInvestigationsMessageRenderer $suggestedInvestigationsMessageRenderer,
		private readonly SuggestedInvestigationsCaseLookupService $siCaseLookupService,
		private readonly CheckUserMultiLockUrlLookup $multiLockUrlLookup,
		private readonly ExtensionRegistry $extensionRegistry,
		private readonly TitleFormatter $titleFormatter,
	) {
		parent::__construct( 'CheckUser' );

		$this->centralIdLookup = $centralIdLookupFactory->getLookup();
	}

	/** @inheritDoc */
	public function getRestriction(): string {
		return 'checkuser';
	}

	/** @inheritDoc */
	public function doesWrites() {
		// logging
		return true;
	}

	/** @inheritDoc */
	public function execute( $subPage ) {
		$this->setHeaders();
		$this->addHelpLink( 'Help:Extension:CheckUser' );
		$this->checkPermissions();
		// Logging and blocking requires writing so stop from here if read-only mode
		$this->checkReadOnly();

		// Blocked users are not allowed to run checkuser queries (bug T157883)
		$block = $this->getUser()->getBlock();
		if ( $block && $block->isSitewide() ) {
			throw new UserBlockedError( $block );
		}

		$request = $this->getRequest();

		$opts = new FormOptions();
		$opts->add( 'reason', '' );
		$opts->add( 'checktype', '' );
		$opts->add( 'period', 0 );
		$opts->add( 'offset', '' );
		$opts->add( 'limit', 0 );
		$opts->add( 'dir', '' );
		$opts->add( 'token', '' );
		$opts->add( 'useragent', '' );
		$opts->add( 'shared_device_ip', '' );
		$opts->add( 'shared_device_useragent', '' );
		foreach ( AbstractCheckUserPager::FILTER_FIELDS as $field => $default ) {
			$opts->add( $field, $default );
		}
		$opts->fetchValuesFromRequest( $request );

		// If the client has provided a token, they are trying to paginate.
		//  If the token is valid, then use the values from this and later
		//  don't log this as a new check.
		$tokenData = $this->tokenQueryManager->getDataFromRequest(
			$this->getRequest(),
			TokenManager::AUDIENCE_CHECKUSER
		);
		$validatedRequest = $this->getRequest();
		$user = '';
		if ( $tokenData ) {
			foreach (
				array_diff( AbstractCheckUserPager::TOKEN_MANAGED_FIELDS, array_keys( $tokenData ) ) as $key
			) {
				$opts->reset( $key );
				$validatedRequest->unsetVal( $key );
			}
			foreach ( $tokenData as $key => $value ) {
				// Update the FormOptions
				if ( $key === 'user' ) {
					$user = $value;
				} else {
					$opts->setValue( $key, $value, true );
				}
				// Update the actual request so that IndexPager.php reads the validated values.
				//  (used for dir, offset and limit)
				$validatedRequest->setVal( $key, $value );
			}
		} else {
			$user = trim(
				$request->getText( 'user', $request->getText( 'ip', $subPage ?? '' ) )
			);
		}
		$this->getContext()->setRequest( $validatedRequest );
		$this->opts = $opts;

		// Normalise 'user' parameter and ignore if not valid (T217713)
		// It must be valid when making a link to Special:CheckUserLog/<user>.
		$userTitle = Title::makeTitleSafe( NS_USER, $user );
		$user = $userTitle ? $userTitle->getText() : '';

		$out = $this->getOutput();
		$links = [];
		$out->enableOOUI();
		$out->addModuleStyles( 'oojs-ui.styles.icons-interactions' );
		$icon = new IconWidget( [ 'icon' => 'lightbulb' ] );
		$investigateLink = $this->getLinkRenderer()->makeKnownLink(
			SpecialPage::getTitleFor( 'Investigate' ),
			$this->msg( 'checkuser-link-investigate-label' )->text()
		);
		$out->setIndicators( [ 'investigate-link' => $icon . $investigateLink ] );
		$query = [];
		if ( $user !== '' ) {
			$query['targets'] = $user;
		}
		$links[] = Html::rawElement(
			'span',
			[],
			$this->getLinkRenderer()->makeKnownLink(
				SpecialPage::getTitleFor( 'Investigate' ),
				$this->msg( $user ? 'checkuser-investigate-this-user' : 'checkuser-show-investigate' )->text(),
				[],
				$query
			)
		);
		if ( $this->permissionManager->userHasRight( $this->getUser(), 'checkuser-log' ) ) {
			$links[] = Html::rawElement(
				'span',
				[],
				$this->getLinkRenderer()->makeKnownLink(
					SpecialPage::getTitleFor( 'CheckUserLog' ),
					$this->msg( 'checkuser-showlog' )->text()
				)
			);
			if ( $user !== '' ) {
				$links[] = Html::rawElement(
					'span',
					[],
					$this->getLinkRenderer()->makeKnownLink(
						SpecialPage::getTitleFor( 'CheckUserLog', $user ),
						$this->msg( 'checkuser-recent-checks' )->text()
					)
				);
			}
		}
		if (
			$this->getConfig()->get( 'CheckUserSuggestedInvestigationsEnabled' ) &&
			!$this->getConfig()->get( 'CheckUserSuggestedInvestigationsHidden' )
		) {
			$links[] = Html::rawElement(
				'span',
				[],
				$this->getLinkRenderer()->makeKnownLink(
					SpecialPage::getTitleFor( 'SuggestedInvestigations' ),
					$this->msg( 'checkuser-show-suggestedinvestigations' )->text()
				)
			);
		}

		$html = '';
		foreach ( $links as $link ) {
			$html .= Html::rawElement( 'span', [], $link );
		}
		$out->addSubtitle( Html::rawElement(
			'span',
			[ 'class' => 'mw-checkuser-links-no-parentheses' ],
			$html
		) );

		$userIdentity = null;
		$isIP = false;
		$xfor = false;
		$m = [];
		if ( IPUtils::isIPAddress( $user ) ) {
			// A single IP address or an IP range
			$userIdentity = UserIdentityValue::newAnonymous( IPUtils::sanitizeIP( $user ) );
			$isIP = true;
		} elseif ( preg_match( '/^(.+)\/xff$/', $user, $m ) && IPUtils::isIPAddress( $m[1] ) ) {
			// A single IP address or range with XFF string included
			$userIdentity = UserIdentityValue::newAnonymous( IPUtils::sanitizeIP( $m[1] ) );
			$xfor = true;
			$isIP = true;
		} else {
			// A user?
			if ( $user ) {
				$userIdentity = $this->userIdentityLookup->getUserIdentityByName( $user );
			}
		}

		$this->showIntroductoryText();
		$this->showForm( $user, $isIP );

		// Perform one of the various submit operations...
		if ( $request->wasPosted() ) {
			$checkType = $this->opts->getValue( 'checktype' );
			if ( !$this->getContext()->getCsrfTokenSet()->matchTokenField() ) {
				$out->wrapWikiMsg( '<div class="error">$1</div>', 'checkuser-token-fail' );
			} elseif ( !$this->checkReason() ) {
				$out->addWikiMsg( 'checkuser-noreason' );
			} elseif ( $checkType == self::SUBTYPE_GET_IPS ) {
				if ( $isIP || !$user ) {
					$out->addWikiMsg( 'nouserspecified' );
				} elseif ( !$userIdentity || !$userIdentity->getId() ) {
					$out->addWikiMsg( 'nosuchusershort', $user );
				} else {
					$pager = $this->getPager( self::SUBTYPE_GET_IPS, $userIdentity, 'userips' );
					$out->addHtml( $pager->getBody() );
				}
			} elseif ( $checkType == self::SUBTYPE_GET_ACTIONS ) {
				if ( $isIP && $userIdentity ) {
					// Target is a IP or range
					if ( !$this->checkUserLookupUtils->isValidIPOrRange( $userIdentity->getName() ) ) {
						$out->addWikiMsg( 'checkuser-range-outside-limit', $userIdentity->getName() );
					} else {
						$logType = $xfor ? 'ipedits-xff' : 'ipedits';

						// Ordered in descent by timestamp. Can cause large filesorts on range scans.
						$pager = $this->getPager( self::SUBTYPE_GET_ACTIONS, $userIdentity, $logType, $xfor );
						$pagerBody = $pager->getBody();
						$out->addHTML(
							$this->suggestedInvestigationsMessageRenderer->getOpenCasesNotice(
								$pager,
								$this->getContext(),
								$this->getLinkRenderer()
							) . $pagerBody
						);
					}
				} else {
					// Target is a username
					if ( !$user ) {
						$out->addWikiMsg( 'nouserspecified' );
					} elseif ( !$userIdentity || !$userIdentity->getId() ) {
						$out->addHTML( $this->msg( 'nosuchusershort', $user )->parseAsBlock() );
					} else {
						// Sorting might take some time
						// phpcs:ignore Generic.PHP.NoSilencedErrors.Discouraged
						@set_time_limit( 60 );

						$pager = $this->getPager( self::SUBTYPE_GET_ACTIONS, $userIdentity, 'useredits' );
						$out->addHTML( $pager->getBody() );
					}
				}
			} elseif ( $checkType == self::SUBTYPE_GET_USERS_BY_SHARED_DEVICE ) {
				if ( !$this->permissionManager->userHasRight( $this->getUser(), 'checkuser-shared-device' ) ) {
					throw new PermissionsError( 'checkuser-shared-device' );
				}
				$ip = trim( $request->getText( 'shared_device_ip', '' ) );
				$userAgent = trim( $request->getText( 'shared_device_useragent', '' ) );
				if ( $ip === '' || $userAgent === '' ) {
					$out->addWikiMsg( 'checkuser-shared-device-empty' );
				} elseif ( !IPUtils::isValid( $ip ) ) {
					$out->addWikiMsg( 'checkuser-shared-device-invalid-ip' );
				} else {
					$this->checkUserLogService->addLogEntry(
						$this->getUser(),
						'checkuser-shared-device',
						'ip',
						$ip,
						$this->opts->getValue( 'reason' )
					);
					$out->addHTML( $this->getAccountsBySharedDevice( $ip, $userAgent ) );
				}
			} elseif ( $checkType == self::SUBTYPE_GET_USERS_BY_AGENT ) {
				$userAgent = trim( $request->getText( 'useragent', '' ) );
				if ( $userAgent === '' ) {
					$out->addWikiMsg( 'checkuser-useragent-empty' );
				} else {
					$this->checkUserLogService->addLogEntry(
						$this->getUser(),
						'checkuser-agent-users',
						'useragent',
						$userAgent,
						$this->opts->getValue( 'reason' )
					);
					$out->addHTML( $this->getAccountsByUserAgent( $userAgent ) );
				}
			} elseif ( $checkType == self::SUBTYPE_GET_USERS ) {
				if ( !$isIP || !$userIdentity ) {
					$out->addWikiMsg( 'badipaddress' );
				} elseif ( !$this->checkUserLookupUtils->isValidIPOrRange( $userIdentity->getName() ) ) {
					$out->addWikiMsg( 'checkuser-range-outside-limit', $userIdentity->getName() );
				} else {
					$logType = $xfor ? 'ipusers-xff' : 'ipusers';

					$pager = $this->getPager( self::SUBTYPE_GET_USERS, $userIdentity, $logType, $xfor );
					$pagerBody = $pager->getBody();
					$out->addHTML(
						$this->suggestedInvestigationsMessageRenderer->getOpenCasesNotice(
							$pager,
							$this->getContext(),
							$this->getLinkRenderer()
						) . $pagerBody
					);
				}
			}
		}
		// Add CIDR calculation convenience JS form
		$this->addJsCIDRForm();
		$out->addModules( 'ext.checkUser' );
		$out->addModuleStyles( [
			'mediawiki.interface.helpers.styles',
			'ext.checkUser.styles',
		] );
	}

	protected function showIntroductoryText() {
		$config = $this->getConfig();
		$cidrLimit = $config->get( 'CheckUserCIDRLimit' );
		$maximumRowCount = $config->get( 'CheckUserMaximumRowCount' );
		$this->getOutput()->addWikiMsg(
			'checkuser-summary',
			$cidrLimit['IPv4'],
			$cidrLimit['IPv6'],
			Message::numParam( $maximumRowCount )
		);
	}

	/**
	 * Show the CheckUser query form
	 *
	 * @param string $user
	 * @param bool $isIP
	 */
	protected function showForm( string $user, bool $isIP ) {
		// Fill in requested type if it makes sense
		$ipAllowed = true;
		$checktype = $this->opts->getValue( 'checktype' );
		if ( $checktype == self::SUBTYPE_GET_USERS && $isIP ) {
			$checkTypeValidated = $checktype;
			$ipAllowed = false;
		} elseif ( $checktype == self::SUBTYPE_GET_IPS && !$isIP ) {
			$checkTypeValidated = $checktype;
		} elseif ( $checktype == self::SUBTYPE_GET_ACTIONS ) {
			$checkTypeValidated = $checktype;
		} elseif ( $checktype == self::SUBTYPE_GET_USERS_BY_AGENT ) {
			$checkTypeValidated = $checktype;
		} elseif ( $checktype == self::SUBTYPE_GET_USERS_BY_SHARED_DEVICE ) {
			$checkTypeValidated = $checktype;
		// Defaults otherwise
		} elseif ( $isIP ) {
			$checkTypeValidated = self::SUBTYPE_GET_ACTIONS;
		} else {
			$checkTypeValidated = self::SUBTYPE_GET_IPS;
			$ipAllowed = false;
		}

		$fields = [
			'target' => [
				'type' => 'user',
				// validation in execute() currently
				'exists' => false,
				'ipallowed' => $ipAllowed,
				'iprange' => $ipAllowed,
				'name' => 'user',
				'label-message' => 'checkuser-target',
				'default' => $user,
				'id' => 'checktarget',
			],
			'radiooptions' => [
				'type' => 'radio',
				'options-messages' => [
					'checkuser-ips' => self::SUBTYPE_GET_IPS,
					'checkuser-actions' => self::SUBTYPE_GET_ACTIONS,
					'checkuser-users' => self::SUBTYPE_GET_USERS,
					'checkuser-users-by-agent' => self::SUBTYPE_GET_USERS_BY_AGENT,
					'checkuser-users-by-shared-device' => self::SUBTYPE_GET_USERS_BY_SHARED_DEVICE,
				],
				'id' => 'checkuserradios',
				'default' => $checkTypeValidated,
				'name' => 'checktype',
				'nodata' => 'yes',
				'flatlist' => true,
			],
			'period' => [
				'type' => 'select',
				'id' => 'period',
				'label-message' => 'checkuser-period',
				'options-messages' => [
					'checkuser-week-1' => 7,
					'checkuser-week-2' => 14,
					'checkuser-month' => 30,
					'checkuser-month-2' => 60,
					'checkuser-all' => 0,
				],
				'default' => $this->opts->getValue( 'period' ),
				'name' => 'period',
			],
			'shared_device_ip' => [
				'type' => 'text',
				'default' => $this->opts->getValue( 'shared_device_ip' ),
				'label-message' => 'checkuser-shared-device-ip',
				'size' => 46,
				'name' => 'shared_device_ip',
				'id' => 'checkusershareddeviceip',
			],
			'shared_device_useragent' => [
				'type' => 'text',
				'default' => $this->opts->getValue( 'shared_device_useragent' ),
				'label-message' => 'checkuser-shared-device-useragent',
				'size' => 46,
				'name' => 'shared_device_useragent',
				'id' => 'checkusershareddeviceuseragent',
			],
			'useragent' => [
				'type' => 'text',
				'default' => $this->opts->getValue( 'useragent' ),
				'label-message' => 'checkuser-useragent',
				'size' => 46,
				'name' => 'useragent',
				'id' => 'checkuseragent',
			],
			'reason' => [
				'type' => 'text',
				'default' => $this->opts->getValue( 'reason' ),
				'label-message' => 'checkuser-reason',
				'size' => 46,
				'maxlength' => CommentStore::COMMENT_CHARACTER_LIMIT,
				'id' => 'checkreason',
				'name' => 'reason',
			],
			// Persist the "Hide temporary accounts" filter when changing things like the check type or period
			// in the main search form
			'HideTemporaryAccounts' => [
				'type' => 'hidden',
				'default' => $this->opts->getValue( 'wpHideTemporaryAccounts' ),
			],
		];

		$form = HTMLForm::factory( 'ooui', $fields, $this->getContext() );
		$form->setMethod( 'post' )
			->setWrapperLegendMsg( 'checkuser-query' )
			->setSubmitTextMsg( 'checkuser-check' )
			->setId( 'checkuserform' )
			->setSubmitId( 'checkusersubmit' )
			->setSubmitName( 'checkusersubmit' )
			->prepareForm()
			->displayForm( false );
	}

	/**
	 * Find registered accounts associated with an exact user-agent string.
	 */
	protected function getAccountsByUserAgent( string $userAgent ): string {
		$dbr = $this->dbProvider->getReplicaDatabase();
		$agentIds = $dbr->selectFieldValues(
			'cu_useragent',
			'cuua_id',
			[ 'cuua_text' => $userAgent ],
			__METHOD__
		);
		if ( !$agentIds ) {
			return Html::element( 'p', [], $this->msg( 'checkuser-useragent-no-matches' )->text() );
		}

		$cutoff = '';
		$period = (int)$this->opts->getValue( 'period' );
		if ( $period > 0 ) {
			$cutoffTime = MWTimestamp::getInstance();
			$cutoffTime->timestamp->setTime( 0, 0 )->modify( "-$period day" );
			$cutoff = $cutoffTime->getTimestamp();
		}

		$accounts = [];
		$queryConfigs = [
			[ 'cu_changes', 'cuc_timestamp', 'cuc_actor', 'cuc_agent_id', 'actor_cuc_actor' ],
			[ 'cu_log_event', 'cule_timestamp', 'cule_actor', 'cule_agent_id', 'actor_cule_actor' ],
			[ 'cu_private_event', 'cupe_timestamp', 'cupe_actor', 'cupe_agent_id', 'actor_cupe_actor' ],
		];

		foreach ( $queryConfigs as [ $table, $timestampField, $actorField, $agentField, $actorAlias ] ) {
			$conds = [
				"$agentField" => $agentIds,
				"$actorAlias.actor_user != 0",
			];
			if ( $cutoff !== '' ) {
				$conds[] = "$timestampField >= " . $dbr->addQuotes( $cutoff );
			}

			$res = $dbr->newSelectQueryBuilder()
				->select( [
					'user_id' => "$actorAlias.actor_user",
					'user_name' => "$actorAlias.actor_name",
					'timestamp' => $timestampField,
				] )
				->distinct()
				->from( $table )
				->join( $actorAlias, null, "$actorAlias.actor_id = $actorField" )
				->where( $conds )
				->caller( __METHOD__ )
				->fetchResultSet();

			foreach ( $res as $row ) {
				$name = (string)$row->user_name;
				if ( $name === '' ) {
					continue;
				}
				if ( !isset( $accounts[$name] ) || $row->timestamp > $accounts[$name]['timestamp'] ) {
					$accounts[$name] = [
					'user_id' => (int)$row->user_id,
					'timestamp' => $row->timestamp,
				];
				}
			}
		}

		$header = Html::element(
			'h2',
			[],
			$this->msg( 'checkuser-useragent-results' )->text() . ' ' . $userAgent
		);
		if ( !$accounts ) {
			return $header . Html::element( 'p', [], $this->msg( 'checkuser-useragent-no-matches' )->text() );
		}

		uasort( $accounts, static function ( array $a, array $b ): int {
			return strcmp( $b['timestamp'], $a['timestamp'] );
		} );
		$accounts = array_slice( $accounts, 0, (int)$this->getConfig()->get( 'CheckUserMaximumRowCount' ), true );

		$rows = '';
		foreach ( $accounts as $name => $details ) {
			$link = $this->getLinkRenderer()->makeKnownLink(
				SpecialPage::getTitleFor( 'Contributions', $name ),
				$name
			);
			$rows .= Html::rawElement( 'tr', [],
				Html::rawElement( 'td', [], $link ) .
				Html::element( 'td', [],
					$this->getLanguage()->userTimeAndDate( $details['timestamp'], $this->getUser() )
				)
			);
		}

		$table = Html::rawElement( 'table', [ 'class' => 'wikitable sortable' ],
			Html::rawElement( 'thead', [], Html::rawElement( 'tr', [],
				Html::element( 'th', [], $this->msg( 'checkuser-useragent-account' )->text() ) .
				Html::element( 'th', [], $this->msg( 'checkuser-useragent-last-used' )->text() )
			) ) . Html::rawElement( 'tbody', [], $rows )
		);
		return $header . $table;
	}

	/**
	 * Find registered accounts associated with the exact IP address and user-agent pair.
	 */
	protected function getAccountsBySharedDevice( string $ip, string $userAgent ): string {
		$dbr = $this->dbProvider->getReplicaDatabase();
		$ipHex = IPUtils::toHex( IPUtils::sanitizeIP( $ip ) );
		$agentIds = $dbr->selectFieldValues(
			'cu_useragent',
			'cuua_id',
			[ 'cuua_text' => $userAgent ],
			__METHOD__
		);
		if ( !$agentIds ) {
			return Html::element( 'p', [], $this->msg( 'checkuser-shared-device-no-matches' )->text() );
		}

		$cutoff = '';
		$period = (int)$this->opts->getValue( 'period' );
		if ( $period > 0 ) {
			$cutoffTime = MWTimestamp::getInstance();
			$cutoffTime->timestamp->setTime( 0, 0 )->modify( "-$period day" );
			$cutoff = $cutoffTime->getTimestamp();
		}

		$accounts = [];
		$queryConfigs = [
			[ 'cu_changes', 'cuc_timestamp', 'cuc_actor', 'cuc_agent_id', 'cuc_ip_hex', 'actor_cuc_actor' ],
			[ 'cu_log_event', 'cule_timestamp', 'cule_actor', 'cule_agent_id', 'cule_ip_hex', 'actor_cule_actor' ],
			[ 'cu_private_event', 'cupe_timestamp', 'cupe_actor', 'cupe_agent_id', 'cupe_ip_hex', 'actor_cupe_actor' ],
		];

		foreach ( $queryConfigs as [ $table, $timestampField, $actorField, $agentField, $ipField, $actorAlias ] ) {
			$conds = [
				"$agentField" => $agentIds,
				"$ipField" => $ipHex,
				"$actorAlias.actor_user != 0",
			];
			if ( $cutoff !== '' ) {
				$conds[] = "$timestampField >= " . $dbr->addQuotes( $cutoff );
			}

			$res = $dbr->newSelectQueryBuilder()
				->select( [
					'user_id' => "$actorAlias.actor_user",
					'user_name' => "$actorAlias.actor_name",
					'timestamp' => $timestampField,
				] )
				->distinct()
				->from( $table )
				->join( $actorAlias, null, "$actorAlias.actor_id = $actorField" )
				->where( $conds )
				->caller( __METHOD__ )
				->fetchResultSet();

			foreach ( $res as $row ) {
				$name = (string)$row->user_name;
				if ( $name === '' ) {
					continue;
				}
				if ( !isset( $accounts[$name] ) || $row->timestamp > $accounts[$name]['timestamp'] ) {
					$accounts[$name] = [
					'user_id' => (int)$row->user_id,
					'timestamp' => $row->timestamp,
				];
				}
			}
		}

		$header = Html::element( 'h2', [], $this->msg( 'checkuser-shared-device-results' )->text() );
		if ( !$accounts ) {
			return $header . Html::element( 'p', [], $this->msg( 'checkuser-shared-device-no-matches' )->text() );
		}

		uasort( $accounts, static function ( array $a, array $b ): int {
			return strcmp( $b['timestamp'], $a['timestamp'] );
		} );
		$accounts = array_slice( $accounts, 0, (int)$this->getConfig()->get( 'CheckUserMaximumRowCount' ), true );

		$rows = '';
		foreach ( $accounts as $name => $details ) {
			$link = $this->getLinkRenderer()->makeKnownLink(
				SpecialPage::getTitleFor( 'Contributions', $name ),
				$name
			);
			$rows .= Html::rawElement( 'tr', [],
				Html::rawElement( 'td', [], $link ) .
				Html::element( 'td', [],
					$this->getLanguage()->userTimeAndDate( $details['timestamp'], $this->getUser() )
				)
			);
		}

		$table = Html::rawElement( 'table', [ 'class' => 'wikitable sortable' ],
			Html::rawElement( 'thead', [], Html::rawElement( 'tr', [],
				Html::element( 'th', [], $this->msg( 'checkuser-shared-device-account' )->text() ) .
				Html::element( 'th', [], $this->msg( 'checkuser-shared-device-last-used' )->text() )
			) ) . Html::rawElement( 'tbody', [], $rows )
		);
		return $header . $table;
	}

	/**
	 * Make a quick JS form for admins to calculate block ranges
	 */
	protected function addJsCIDRForm() {
		$out = $this->getOutput();
		$out->addHTML( ( new CIDRCalculator( $out ) )->getHtml() );
	}

	protected function checkReason(): bool {
		return ( !$this->getConfig()->get( 'CheckUserForceSummary' ) ||
			strlen( (string)$this->opts->getValue( 'reason' ) ) );
	}

	/**
	 * Gets the pager for the specific check type.
	 * Returns null if the checktype is not recognised.
	 *
	 * @param string $checkType
	 * @param UserIdentity $userIdentity
	 * @param string $logType
	 * @param bool|null $xfor
	 * @return AbstractCheckUserPager|null
	 */
	public function getPager( string $checkType, UserIdentity $userIdentity, string $logType, ?bool $xfor = null ) {
		return match ( $checkType ) {
			self::SUBTYPE_GET_IPS => new CheckUserGetIPsPager(
				$this->opts,
				$userIdentity,
				$logType,
				$this->tokenQueryManager,
				$this->userGroupManager,
				$this->centralIdLookup,
				$this->dbProvider,
				$this->getSpecialPageFactory(),
				$this->checkUserLogService,
				$this->userFactory,
				$this->checkUserLookupUtils,
				$this->userOptionsLookup,
				$this->blockStore,
				$this->tempUserConfig,
				$this->extensionRegistry,
				$this->titleFormatter,
			),
			self::SUBTYPE_GET_USERS => new CheckUserGetUsersPager(
				$this->opts,
				$userIdentity,
				$xfor ?? false,
				$logType,
				$this->tokenQueryManager,
				$this->permissionManager,
				$this->userGroupManager,
				$this->centralIdLookup,
				$this->dbProvider,
				$this->getSpecialPageFactory(),
				$this->userFactory,
				$this->checkUserLogService,
				$this->checkUserLookupUtils,
				$this->userEditTracker,
				$this->checkUserUtilityService,
				$this->clientHintsLookup,
				$this->clientHintsFormatter,
				$this->userOptionsLookup,
				$this->blockStore,
				$this->linkBatchFactory,
				$this->tempUserConfig,
				$this->siCaseLookupService,
				$this->multiLockUrlLookup,
				$this->extensionRegistry,
				$this->titleFormatter,
			),
			self::SUBTYPE_GET_ACTIONS => new CheckUserGetActionsPager(
				$this->opts,
				$userIdentity,
				$xfor,
				$logType,
				$this->tokenQueryManager,
				$this->userGroupManager,
				$this->centralIdLookup,
				$this->linkBatchFactory,
				$this->dbProvider,
				$this->getSpecialPageFactory(),
				$this->userFactory,
				$this->checkUserLookupUtils,
				$this->checkUserLogService,
				$this->commentFormatter,
				$this->userEditTracker,
				$this->hookRunner,
				$this->checkUserUtilityService,
				$this->commentStore,
				$this->clientHintsLookup,
				$this->clientHintsFormatter,
				$this->logFormatterFactory,
				$this->userOptionsLookup,
				$this->blockStore,
				$this->tempUserConfig,
				$this->extensionRegistry,
				$this->titleFormatter,
			),
			default => null
		};
	}

	/**
	 * Return an array of subpages beginning with $search that this special page will accept.
	 *
	 * @param string $search Prefix to search for
	 * @param int $limit Maximum number of results to return (usually 10)
	 * @param int $offset Number of results to skip (usually 0)
	 * @return string[] Matching subpages
	 */
	public function prefixSearchSubpages( $search, $limit, $offset ) {
		if ( !$this->userNameUtils->isValid( $search ) ) {
			// No prefix suggestion for invalid user
			return [];
		}
		// Autocomplete subpage as user list - public to allow caching
		return $this->userNamePrefixSearch->search( UserNamePrefixSearch::AUDIENCE_PUBLIC, $search, $limit, $offset );
	}

	/**
	 * @codeCoverageIgnore Merely declarative
	 * @inheritDoc
	 */
	protected function getGroupName() {
		return 'users';
	}
}
