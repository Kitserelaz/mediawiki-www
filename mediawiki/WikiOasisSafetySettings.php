<?php
# WikiOasisSafety — farm-wide Trust & Safety bridge to TSPortal (https://ts.nozomi.wiki).
# Required from LocalSettings.php; the extension itself is loaded via GlobalExtensions.php.

# Shared safety tables live in their own database (created from sql/mysql/tables-generated.sql).
$wgVirtualDomainsMapping['virtual-wikioasissafety'] = [ 'db' => 'wikioasissafety' ];

$wgWikiOasisSafetyPortalUrl = 'https://ts.nozomi.wiki';
$wgWikiOasisSafetyPortalSecret = $farmSecrets['wiki_oasis_safety_portal_secret'] ?? '';
$wgWikiOasisSafetyPortalTimeout = 10;
$wgWikiOasisSafetyPortalTolerance = 300;

$wgWikiOasisSafetyNoticeboard = 'Project:Counter-vandalism unit';

# Edit scanning (Jev classifier) is deliberately off: it would send the text of every
# saved edit to an external AI provider. Leave off unless that is agreed.
$wgWikiOasisSafetyJevScanning = false;

# Send CheckUser check metadata (who, target kind, reason, when) to the portal.
# Targets default to 'accounts': IPs and ranges are reduced to keyed fingerprints.
$wgWikiOasisSafetyCheckUserTracking = true;

# Suggestion list for the report wizard's "which wikis" field (free text still allowed).
$wgWikiOasisSafetyWikis = [
	'7-brew-menu.nozomi.wiki',
	'aanmeldpunt-sterker.nozomi.wiki',
	'absurdopedia.nozomi.wiki',
	'admod.nozomi.wiki',
	'afterimage.nozomi.wiki',
	'ahmalhlat.nozomi.wiki',
	'algicosathlon.nozomi.wiki',
	'alivekey.nozomi.wiki',
	'alvadoblep.nozomi.wiki',
	'animephonecaseguide.nozomi.wiki',
	'another-hyphens-test.nozomi.wiki',
	'anothermijopediaexample.nozomi.wiki',
	'anotherwikicreationtest.nozomi.wiki',
	'arbeitszeitberechnen.nozomi.wiki',
	'arkistan.nozomi.wiki',
	'auspedia.nozomi.wiki',
	'azcabisssk.nozomi.wiki',
	'backrooms.nozomi.wiki',
	'backroomsint.nozomi.wiki',
	'backroomszh.nozomi.wiki',
	'bettyreich.nozomi.wiki',
	'binfluencer.nozomi.wiki',
	'bitcoinobama.nozomi.wiki',
	'bobby-swift-all-star-grudge-wiki.nozomi.wiki',
	'brainsait.nozomi.wiki',
	'brokenalgorithms.nozomi.wiki',
	'brokeneyeengine.nozomi.wiki',
	'bydfinotes.nozomi.wiki',
	'capdb.nozomi.wiki',
	'centralworldencyclopedia.nozomi.wiki',
	'chaos.nozomi.wiki',
	'chemicaldatabase.nozomi.wiki',
	'chriscomish.nozomi.wiki',
	'chromepathlab5d7b9a.nozomi.wiki',
	'chromepathreader5d7b9a.nozomi.wiki',
	'code-3-first-response.nozomi.wiki',
	'commander-land.nozomi.wiki',
	'comreal.nozomi.wiki',
	'conflicts.nozomi.wiki',
	'continuity-mod-guide.nozomi.wiki',
	'cosmo.nozomi.wiki',
	'cyber-trushbin.nozomi.wiki',
	'dayawiki.nozomi.wiki',
	'dear-lottery-results.nozomi.wiki',
	'defendersoftheearth.nozomi.wiki',
	'discord-anthology.nozomi.wiki',
	'dogmaoc.nozomi.wiki',
	'dread2tread.nozomi.wiki',
	'driverbo.nozomi.wiki',
	'driverbowiki.nozomi.wiki',
	'eemcrapedia.nozomi.wiki',
	'el-jardin.nozomi.wiki',
	'enterpriseremotesystems.nozomi.wiki',
	'epedia.nozomi.wiki',
	'faerjfretest.nozomi.wiki',
	'fassfdtest.nozomi.wiki',
	'fearofthedark.nozomi.wiki',
	'feiwonder.nozomi.wiki',
	'fictionaltornadoes.nozomi.wiki',
	'fictionalworldofzingo.nozomi.wiki',
	'fieldnotemathglossary.nozomi.wiki',
	'filhistoryaarkibo.nozomi.wiki',
	'filmpedia.nozomi.wiki',
	'filmyzilla-info-dec2026-k9x4.nozomi.wiki',
	'findthemewswiki.nozomi.wiki',
	'fixcode-guide.nozomi.wiki',
	'fixcode.nozomi.wiki',
	'fnaf.nozomi.wiki',
	'foridtia.nozomi.wiki',
	'free-ai-tools-guide.nozomi.wiki',
	'gimmickcellar.nozomi.wiki',
	'grissers.nozomi.wiki',
	'hin.nozomi.wiki',
	'hkdsehistory.nozomi.wiki',
	'hoi4-wiki.nozomi.wiki',
	'horsmurs.nozomi.wiki',
	'humanedrugpolicy.nozomi.wiki',
	'hypestake.nozomi.wiki',
	'hyphens-test.nozomi.wiki',
	'incomprehensible-interstellar-expanse.nozomi.wiki',
	'incomprehensible-interstellar-expanses.nozomi.wiki',
	'independentresearchinitiative.nozomi.wiki',
	'independentresearchinitiativewiki.nozomi.wiki',
	'jhmoviecollection.nozomi.wiki',
	'jrjrjr.nozomi.wiki',
	'karakoramroadnotes.nozomi.wiki',
	'kattsdeadlock.nozomi.wiki',
	'kattswikioflists.nozomi.wiki',
	'kjkseolocalseo.nozomi.wiki',
	'korevixsoveralls.nozomi.wiki',
	'lcu.nozomi.wiki',
	'leetcraft.nozomi.wiki',
	'levelupmc.nozomi.wiki',
	'lifeline.nozomi.wiki',
	'lmelectronics.nozomi.wiki',
	'locohaulage.nozomi.wiki',
	'logicledge.nozomi.wiki',
	'login.nozomi.wiki',
	'lostimageswiki.nozomi.wiki',
	'lowkeypedia.nozomi.wiki',
	'magis-guide.nozomi.wiki',
	'magsafestandguide.nozomi.wiki',
	'malworld.nozomi.wiki',
	'martes.nozomi.wiki',
	'marvel.nozomi.wiki',
	'mediawiki-1-47-1-test.nozomi.wiki',
	'mediawiki.nozomi.wiki',
	'menchokaan.nozomi.wiki',
	'meta.nozomi.wiki',
	'mijopedia.nozomi.wiki',
	'minecraftgameguide.nozomi.wiki',
	'missinginaction.nozomi.wiki',
	'morningstarpublishing.nozomi.wiki',
	'nesttest.nozomi.wiki',
	'newsuperworldroleplay.nozomi.wiki',
	'nintendo.nozomi.wiki',
	'nova-prime.nozomi.wiki',
	'nozomi-conflict-security-info.nozomi.wiki',
	'nrpd.nozomi.wiki',
	'objectsofterror.nozomi.wiki',
	'oitricks.nozomi.wiki',
	'oooo.nozomi.wiki',
	'openreference.nozomi.wiki',
	'orkut-revivals.nozomi.wiki',
	'osc.nozomi.wiki',
	'otaku.nozomi.wiki',
	'paper-mario-fanon.nozomi.wiki',
	'pflegemytestwik.nozomi.wiki',
	'physicalmediazone.nozomi.wiki',
	'planky.nozomi.wiki',
	'playgd.nozomi.wiki',
	'pppp.nozomi.wiki',
	'primordial.nozomi.wiki',
	'radqueercommunitywiki.nozomi.wiki',
	'ramblebymiles.nozomi.wiki',
	'repedia.nozomi.wiki',
	'republic-of-kativerse.nozomi.wiki',
	'rit.nozomi.wiki',
	'robloxia.nozomi.wiki',
	'secretstaycation.nozomi.wiki',
	'shrekistan.nozomi.wiki',
	'simpedia.nozomi.wiki',
	'sll.nozomi.wiki',
	'smallbusinessseo.nozomi.wiki',
	'sonapona.nozomi.wiki',
	'southpark.nozomi.wiki',
	'spaceengine-fan-catalogue.nozomi.wiki',
	'spacepedia.nozomi.wiki',
	'steadytradesglossary.nozomi.wiki',
	'steelballin.nozomi.wiki',
	'streampedia.nozomi.wiki',
	'stuyvesantengineering.nozomi.wiki',
	'sundev.nozomi.wiki',
	'templates.nozomi.wiki',
	'test.nozomi.wiki',
	'testwiki2.nozomi.wiki',
	'tesutoyou-otameshi.nozomi.wiki',
	'the-chess-archive.nozomi.wiki',
	'the-fan-zone.nozomi.wiki',
	'the-world-of-caton.nozomi.wiki',
	'theembarkancompendium.nozomi.wiki',
	'theembarkancompendiumwiki.nozomi.wiki',
	'thegirlwhodaredtothink.nozomi.wiki',
	'toolkistje.nozomi.wiki',
	'towersofbabble.nozomi.wiki',
	'trappedinadatingsimtheworldofotomegamesistoughformobstesting.nozomi.wiki',
	'tritos.nozomi.wiki',
	'trollsverse.nozomi.wiki',
	'ttga.nozomi.wiki',
	'tucbidg.nozomi.wiki',
	'types.nozomi.wiki',
	'ubl.nozomi.wiki',
	'ulinuli.nozomi.wiki',
	'unicpedia.nozomi.wiki',
	'unitarianbahai.nozomi.wiki',
	'united-anomalous-organisms.nozomi.wiki',
	'userpedia.nozomi.wiki',
	'utue.nozomi.wiki',
	'uubto.nozomi.wiki',
	'vbwiki.nozomi.wiki',
	'vector2022test.nozomi.wiki',
	'veeopedia.nozomi.wiki',
	'velaquantnexus.nozomi.wiki',
	'verycoolwikiplace.nozomi.wiki',
	'vozoldeutschland.nozomi.wiki',
	'vwtest.nozomi.wiki',
	'whobrokewikicreation.nozomi.wiki',
	'wiki-role-test.nozomi.wiki',
	'wikichrome.nozomi.wiki',
	'wikitheology.nozomi.wiki',
	'wiktars.nozomi.wiki',
	'world-of-skor.nozomi.wiki',
	'worldpedia.nozomi.wiki',
	'wrestling.nozomi.wiki',
	'yacine-tv-guide-wiki.nozomi.wiki',
	'yacine-tv-guide.nozomi.wiki',
	'youtuberevivals.nozomi.wiki',
	'zhiranhanese.nozomi.wiki',
];

# ---------------------------------------------------------------------------
# Report / data / contact wizard flows (message keys ship with the extension).
# Mirrors tests/php/ExampleConfiguration.php from the extension.
# ---------------------------------------------------------------------------
$wgWikiOasisSafetySteps = [

	'triage' => [
		'title-message' => 'wikioasissafety-flow-triage-title',
		'description-message' => 'wikioasissafety-flow-triage-description',

		'branches' => [
			[
				'when' => [ 'field' => 'help', 'op' => 'equals', 'value' => 'unacceptable' ],
				'goTo' => 'guidance',
			],
		],

		'fields' => [
			[
				'type' => 'radio',
				'name' => 'help',
				'label-message' => 'wikioasissafety-flow-help-label',
				'required' => true,
				'options' => [
					[
						'value' => 'unacceptable',
						'label-message' => 'wikioasissafety-flow-help-unacceptable',
						'description-message' => 'wikioasissafety-flow-help-unacceptable-description',
					],
				],
			],

			[
				'type' => 'radio',
				'name' => 'report',
				'label-message' => 'wikioasissafety-flow-report-label',
				'required' => true,
				'options' => [
					[
						'value' => 'threat-of-physical-harm',
						'label-message' => 'wikioasissafety-flow-report-threat',
						'description-message' => 'wikioasissafety-flow-report-threat-description',
					],
					[
						'value' => 'a-licensing-issue',
						'label-message' => 'wikioasissafety-flow-report-licensing',
						'description-message' => 'wikioasissafety-flow-report-licensing-description',
					],
					[
						'value' => 'a-child-protection-issue',
						'label-message' => 'wikioasissafety-flow-report-child',
						'description-message' => 'wikioasissafety-flow-report-child-description',
					],
					[
						'value' => 'harassment',
						'label-message' => 'wikioasissafety-flow-report-harassment',
						'description-message' => 'wikioasissafety-flow-report-harassment-description',
					],
					[
						'value' => 'underage-user',
						'label-message' => 'wikioasissafety-flow-report-underage',
						'description-message' => 'wikioasissafety-flow-report-underage-description',
					],
					[
						'value' => 'something-else',
						'label-message' => 'wikioasissafety-flow-report-other',
						'followUp' => [
							'type' => 'text',
							'name' => 'report-other',
							'label-message' => 'wikioasissafety-flow-report-other-followup',
						],
					],
				],
			],
		],
	],

	'report-subject' => [
		'title-message' => 'wikioasissafety-flow-subject-title',
		'fields' => [
			[
				'type' => 'checkboxGroup',
				'name' => 'concerns',
				'label-message' => 'wikioasissafety-flow-concerns-label',
				'required' => true,
				'options' => [
					[
						'value' => 'pages',
						'label-message' => 'wikioasissafety-flow-concerns-pages',
						'description-message' => 'wikioasissafety-flow-concerns-pages-description',
					],
					[
						'value' => 'users',
						'label-message' => 'wikioasissafety-flow-concerns-users',
						'description-message' => 'wikioasissafety-flow-concerns-users-description',
					],
					[
						'value' => 'wikis',
						'label-message' => 'wikioasissafety-flow-concerns-wikis',
						'description-message' => 'wikioasissafety-flow-concerns-wikis-description',
					],
				],
			],

			[
				'type' => 'chipInput',
				'name' => 'pages',
				'label-message' => 'wikioasissafety-flow-pages-label',
				'description-message' => 'wikioasissafety-flow-pages-description',
				'visibleWhen' => [ 'field' => 'concerns', 'op' => 'contains', 'value' => 'pages' ],
				'required' => true,
				'search' => 'pages',
				'searchNamespaces' => [ 0, 1, 2, 3, 4, 5 ],
			],

			[
				'type' => 'chipInput',
				'name' => 'users',
				'label-message' => 'wikioasissafety-flow-users-label',
				'description-message' => 'wikioasissafety-flow-users-description',
				'visibleWhen' => [ 'field' => 'concerns', 'op' => 'contains', 'value' => 'users' ],
				'required' => true,
				'search' => 'users',
			],

			[
				'type' => 'chipInput',
				'name' => 'wikis',
				'label-message' => 'wikioasissafety-flow-wikis-label',
				'description-message' => 'wikioasissafety-flow-wikis-description',
				'visibleWhen' => [ 'field' => 'concerns', 'op' => 'contains', 'value' => 'wikis' ],
				'required' => true,
				'search' => 'list',
				'searchOptions' => $wgWikiOasisSafetyWikis,
			],
		],
	],

	'report-details' => [
		'title-message' => 'wikioasissafety-flow-details-title',
		'fields' => [
			[
				'type' => 'textarea',
				'name' => 'details',
				'label-message' => 'wikioasissafety-flow-details-label',
				'description-message' => 'wikioasissafety-flow-details-description',
				'required' => true,
				'rows' => 6,
			],

			[
				'type' => 'radio',
				'name' => 'threat-immediacy',
				'label-message' => 'wikioasissafety-flow-threat-immediacy-label',
				'description-message' => 'wikioasissafety-flow-threat-immediacy-description',
				'visibleWhen' => [
					'field' => 'report', 'op' => 'equals', 'value' => 'threat-of-physical-harm',
				],
				'optional' => true,
				'options' => [
					[
						'value' => 'right-now',
						'label-message' => 'wikioasissafety-flow-threat-immediacy-now',
					],
					[
						'value' => 'threatened',
						'label-message' => 'wikioasissafety-flow-threat-immediacy-threatened',
					],
					[
						'value' => 'already-happened',
						'label-message' => 'wikioasissafety-flow-threat-immediacy-happened',
					],
				],
			],
			[
				'type' => 'radio',
				'name' => 'threat-authorities',
				'label-message' => 'wikioasissafety-flow-threat-authorities-label',
				'description-message' => 'wikioasissafety-flow-threat-authorities-description',
				'visibleWhen' => [
					'field' => 'report', 'op' => 'equals', 'value' => 'threat-of-physical-harm',
				],
				'optional' => true,
				'options' => [
					[ 'value' => 'yes', 'label-message' => 'wikioasissafety-flow-yes' ],
					[ 'value' => 'no', 'label-message' => 'wikioasissafety-flow-no' ],
					[ 'value' => 'unsure', 'label-message' => 'wikioasissafety-flow-unsure' ],
				],
			],
			[
				'type' => 'textarea',
				'name' => 'threat-where',
				'label-message' => 'wikioasissafety-flow-threat-where-label',
				'description-message' => 'wikioasissafety-flow-threat-where-description',
				'visibleWhen' => [
					'field' => 'report', 'op' => 'equals', 'value' => 'threat-of-physical-harm',
				],
				'optional' => true,
				'rows' => 3,
			],

			[
				'type' => 'radio',
				'name' => 'licensing-standing',
				'label-message' => 'wikioasissafety-flow-licensing-standing-label',
				'visibleWhen' => [
					'field' => 'report', 'op' => 'equals', 'value' => 'a-licensing-issue',
				],
				'optional' => true,
				'options' => [
					[
						'value' => 'rights-holder',
						'label-message' => 'wikioasissafety-flow-licensing-standing-holder',
					],
					[
						'value' => 'acting-for-holder',
						'label-message' => 'wikioasissafety-flow-licensing-standing-agent',
					],
					[
						'value' => 'neither',
						'label-message' => 'wikioasissafety-flow-licensing-standing-neither',
					],
				],
			],
			[
				'type' => 'textarea',
				'name' => 'licensing-source',
				'label-message' => 'wikioasissafety-flow-licensing-source-label',
				'description-message' => 'wikioasissafety-flow-licensing-source-description',
				'visibleWhen' => [
					'field' => 'report', 'op' => 'equals', 'value' => 'a-licensing-issue',
				],
				'optional' => true,
				'rows' => 3,
			],

			[
				'type' => 'message',
				'name' => 'child-notice',
				'messageType' => 'warning',
				'text-message' => 'wikioasissafety-flow-child-notice',
				'visibleWhen' => [
					'field' => 'report', 'op' => 'equals', 'value' => 'a-child-protection-issue',
				],
			],
			[
				'type' => 'radio',
				'name' => 'child-nature',
				'label-message' => 'wikioasissafety-flow-child-nature-label',
				'visibleWhen' => [
					'field' => 'report', 'op' => 'equals', 'value' => 'a-child-protection-issue',
				],
				'optional' => true,
				'options' => [
					[
						'value' => 'sexual-content',
						'label-message' => 'wikioasissafety-flow-child-nature-content',
					],
					[
						'value' => 'unwanted-contact',
						'label-message' => 'wikioasissafety-flow-child-nature-contact',
					],
					[
						'value' => 'personal-information',
						'label-message' => 'wikioasissafety-flow-child-nature-personal',
					],
					[
						'value' => 'other-risk',
						'label-message' => 'wikioasissafety-flow-child-nature-other',
					],
				],
			],
			[
				'type' => 'radio',
				'name' => 'child-authorities',
				'label-message' => 'wikioasissafety-flow-child-authorities-label',
				'description-message' => 'wikioasissafety-flow-child-authorities-description',
				'visibleWhen' => [
					'field' => 'report', 'op' => 'equals', 'value' => 'a-child-protection-issue',
				],
				'optional' => true,
				'options' => [
					[ 'value' => 'yes', 'label-message' => 'wikioasissafety-flow-yes' ],
					[ 'value' => 'no', 'label-message' => 'wikioasissafety-flow-no' ],
					[ 'value' => 'unsure', 'label-message' => 'wikioasissafety-flow-unsure' ],
				],
			],

			[
				'type' => 'radio',
				'name' => 'harassment-target',
				'label-message' => 'wikioasissafety-flow-harassment-target-label',
				'visibleWhen' => [ 'field' => 'report', 'op' => 'equals', 'value' => 'harassment' ],
				'optional' => true,
				'options' => [
					[ 'value' => 'me', 'label-message' => 'wikioasissafety-flow-harassment-target-me' ],
					[
						'value' => 'somebody-else',
						'label-message' => 'wikioasissafety-flow-harassment-target-other',
					],
					[
						'value' => 'several-people',
						'label-message' => 'wikioasissafety-flow-harassment-target-several',
					],
				],
			],
			[
				'type' => 'checkboxGroup',
				'name' => 'harassment-where',
				'label-message' => 'wikioasissafety-flow-harassment-where-label',
				'description-message' => 'wikioasissafety-flow-harassment-where-description',
				'visibleWhen' => [ 'field' => 'report', 'op' => 'equals', 'value' => 'harassment' ],
				'optional' => true,
				'options' => [
					[
						'value' => 'this-wiki',
						'label-message' => 'wikioasissafety-flow-harassment-where-thiswiki',
					],
					[
						'value' => 'another-wiki',
						'label-message' => 'wikioasissafety-flow-harassment-where-otherwiki',
					],
					[
						'value' => 'off-wiki',
						'label-message' => 'wikioasissafety-flow-harassment-where-offwiki',
					],
				],
			],
			[
				'type' => 'radio',
				'name' => 'harassment-ongoing',
				'label-message' => 'wikioasissafety-flow-harassment-ongoing-label',
				'visibleWhen' => [ 'field' => 'report', 'op' => 'equals', 'value' => 'harassment' ],
				'optional' => true,
				'options' => [
					[
						'value' => 'ongoing',
						'label-message' => 'wikioasissafety-flow-harassment-ongoing-yes',
					],
					[
						'value' => 'stopped',
						'label-message' => 'wikioasissafety-flow-harassment-ongoing-stopped',
					],
				],
			],

			[
				'type' => 'message',
				'name' => 'underage-notice',
				'text-message' => 'wikioasissafety-flow-underage-notice',
				'visibleWhen' => [ 'field' => 'report', 'op' => 'equals', 'value' => 'underage-user' ],
			],
			[
				'type' => 'radio',
				'name' => 'underage-basis',
				'label-message' => 'wikioasissafety-flow-underage-basis-label',
				'visibleWhen' => [ 'field' => 'report', 'op' => 'equals', 'value' => 'underage-user' ],
				'required' => true,
				'options' => [
					[
						'value' => 'said-on-wiki',
						'label-message' => 'wikioasissafety-flow-underage-basis-onwiki',
					],
					[
						'value' => 'said-elsewhere',
						'label-message' => 'wikioasissafety-flow-underage-basis-elsewhere',
					],
					[
						'value' => 'somebody-said-so',
						'label-message' => 'wikioasissafety-flow-underage-basis-someone',
					],
					[
						'value' => 'other',
						'label-message' => 'wikioasissafety-flow-underage-basis-other',
						'followUp' => [
							'type' => 'text',
							'name' => 'underage-basis-other',
							'label-message' => 'wikioasissafety-flow-underage-basis-other-followup',
							'required' => true,
						],
					],
				],
			],
			[
				'type' => 'textarea',
				'name' => 'underage-where',
				'label-message' => 'wikioasissafety-flow-underage-where-label',
				'description-message' => 'wikioasissafety-flow-underage-where-description',
				'visibleWhen' => [ 'field' => 'report', 'op' => 'equals', 'value' => 'underage-user' ],
				'optional' => true,
				'rows' => 3,
			],

			[
				'type' => 'fileUpload',
				'name' => 'attachments',
				'label-message' => 'wikioasissafety-flow-attachments-label',
				'optional' => true,
				'accept' => 'image/*,.pdf,.txt',
				'maxFiles' => 10,
				'maxSizeMb' => 25,
			],
		],
	],

	'report-final' => [
		'title-message' => 'wikioasissafety-flow-final-title',
		'isFinal' => true,
		'fields' => [
			[
				'type' => 'checkbox',
				'name' => 'threat-to-life',
				'label-message' => 'wikioasissafety-flow-threattolife-label',
				'optional' => true,
			],

			[
				'type' => 'toggle',
				'name' => 'anonymous',
				'label-message' => 'wikioasissafety-flow-anonymous-label',
				'description-message' => 'wikioasissafety-flow-anonymous-description',
			],
		],
	],

	'guidance' => [
		'title-message' => 'wikioasissafety-flow-guidance-title',
		'nextLabel-message' => 'wikioasissafety-flow-guidance-next',
		'backLabel-message' => 'wikioasissafety-flow-guidance-back',
		'fields' => [
			[
				'type' => 'card',
				'name' => 'guidance-sockpuppetry',
				'label-message' => 'wikioasissafety-flow-guidance-sockpuppetry',
				'description-message' => 'wikioasissafety-flow-guidance-sockpuppetry-description',
			],
			[
				'type' => 'card',
				'name' => 'guidance-spam',
				'label-message' => 'wikioasissafety-flow-guidance-spam',
				'description-message' => 'wikioasissafety-flow-guidance-spam-description',
			],
			[
				'type' => 'card',
				'name' => 'guidance-vandalism',
				'label-message' => 'wikioasissafety-flow-guidance-vandalism',
				'description-message' => 'wikioasissafety-flow-guidance-vandalism-description',
			],
		],
	],
];

$wgWikiOasisSafetyExclusiveFields = [
	[ 'help', 'report' ],
];

$wgWikiOasisSafetyFieldRoles = [
	'concerns' => 'concerns',
	'pages' => 'pages',
	'users' => 'users',
	'wikis' => 'wikis',
	'details' => 'details',
];

$wgWikiOasisSafetyCategories = [
	'threat-of-physical-harm' => [
		'label-message' => 'wikioasissafety-category-threat-of-physical-harm',
		'description-message' => 'wikioasissafety-category-threat-of-physical-harm-description',
		'group' => 'harm',
	],
	'a-child-protection-issue' => [
		'label-message' => 'wikioasissafety-category-a-child-protection-issue',
		'group' => 'harm',
	],
	'harassment' => [
		'label-message' => 'wikioasissafety-category-harassment',
		'group' => 'conduct',
	],
	'a-licensing-issue' => [
		'label-message' => 'wikioasissafety-category-a-licensing-issue',
		'group' => 'legal',
	],
	'underage-user' => [
		'label-message' => 'wikioasissafety-category-underage-user',
		'group' => 'eligibility',
	],
	'something-else' => [
		'label-message' => 'wikioasissafety-category-something-else',
	],
	'unacceptable' => [
		'label-message' => 'wikioasissafety-category-unacceptable',
		'group' => 'conduct',
	],
];

$wgWikiOasisSafetyDataWizard = [
	'title-message' => 'wikioasissafety-flow-data-title',
	'submitLabel-message' => 'wikioasissafety-flow-data-submit',
];

$wgWikiOasisSafetyDataSteps = [
	'erase' => [
		'title-message' => 'wikioasissafety-flow-data-erase-title',
		'description-message' => 'wikioasissafety-flow-data-erase-description',
		'isFinal' => true,
		'fields' => [
			[
				'type' => 'message',
				'name' => 'copy-elsewhere',
				'text-message' => 'wikioasissafety-flow-data-copy-elsewhere',
			],
			[
				'type' => 'textarea',
				'name' => 'erase-details',
				'label-message' => 'wikioasissafety-flow-data-erase-details-label',
				'description-message' => 'wikioasissafety-flow-data-erase-details-description',
				'optional' => true,
				'rows' => 4,
			],
			[
				'type' => 'checkbox',
				'name' => 'erase-confirm',
				'label-message' => 'wikioasissafety-flow-data-erase-confirm-label',
				'required' => true,
				'category' => 'erasure',
			],
		],
	],
];

$wgWikiOasisSafetyDataExclusiveFields = [];
$wgWikiOasisSafetyDataFieldRoles = [];

$wgWikiOasisSafetyDataCategories = [
	'erasure' => [
		'label-message' => 'wikioasissafety-category-data-erasure',
		'group' => 'data',
	],
	'rectification' => [
		'label-message' => 'wikioasissafety-category-data-rectification',
		'group' => 'data',
	],
	'other' => [
		'label-message' => 'wikioasissafety-category-data-other',
		'group' => 'data',
	],
];

$wgWikiOasisSafetyContactWizard = [
	'title-message' => 'wikioasissafety-flow-contact-title',
	'submitLabel-message' => 'wikioasissafety-flow-contact-submit',
];

$wgWikiOasisSafetyContactSteps = [

	'contact-reason' => [
		'title-message' => 'wikioasissafety-flow-contact-reason-title',
		'branches' => [
			[
				'when' => [ 'field' => 'contact-reason', 'op' => 'equals', 'value' => 'appeal' ],
				'goTo' => 'appeal',
			],
		],
		'fields' => [
			[
				'type' => 'radio',
				'name' => 'contact-reason',
				'label-message' => 'wikioasissafety-flow-contact-reason-label',
				'required' => true,
				'options' => [
					[
						'value' => 'general',
						'label-message' => 'wikioasissafety-flow-contact-reason-general',
						'description-message' => 'wikioasissafety-flow-contact-reason-general-description',
					],
					[
						'value' => 'appeal',
						'label-message' => 'wikioasissafety-flow-contact-reason-appeal',
						'description-message' => 'wikioasissafety-flow-contact-reason-appeal-description',
					],
					[
						'value' => 'other',
						'label-message' => 'wikioasissafety-flow-contact-reason-other',
						'description-message' => 'wikioasissafety-flow-contact-reason-other-description',
					],
				],
			],
		],
	],

	'contact-message' => [
		'title-message' => 'wikioasissafety-flow-contact-message-title',
		'isFinal' => true,
		'fields' => [
			[
				'type' => 'text',
				'name' => 'contact-subject',
				'label-message' => 'wikioasissafety-flow-contact-subject-label',
				'optional' => true,
				'maxLength' => 255,
			],
			[
				'type' => 'textarea',
				'name' => 'contact-message',
				'label-message' => 'wikioasissafety-flow-contact-message-label',
				'required' => true,
				'rows' => 6,
			],
			[
				'type' => 'fileUpload',
				'name' => 'contact-attachments',
				'label-message' => 'wikioasissafety-flow-contact-attachments-label',
				'optional' => true,
				'accept' => 'image/*,.pdf,.txt',
				'maxFiles' => 10,
				'maxSizeMb' => 25,
			],
		],
	],

	'appeal' => [
		'title-message' => 'wikioasissafety-flow-contact-appeal-title',
		'description-message' => 'wikioasissafety-flow-contact-appeal-description',
		'fields' => [
			[
				'type' => 'select',
				'name' => 'appeal-target',
				'label-message' => 'wikioasissafety-flow-contact-appeal-target-label',
				'defaultLabel-message' => 'wikioasissafety-flow-contact-appeal-target-default',
				'optionsFrom' => 'sanctions',
				'options' => [],
				'optional' => true,
			],
			[
				'type' => 'textarea',
				'name' => 'appeal-grounds',
				'label-message' => 'wikioasissafety-flow-contact-appeal-grounds-label',
				'description-message' => 'wikioasissafety-flow-contact-appeal-grounds-description',
				'required' => true,
				'rows' => 6,
			],
		],
	],
];

$wgWikiOasisSafetyContactExclusiveFields = [];
$wgWikiOasisSafetyContactFieldRoles = [];

$wgWikiOasisSafetyContactCategories = [
	'general' => [
		'label-message' => 'wikioasissafety-category-contact-general',
		'group' => 'contact',
	],
	'appeal' => [
		'label-message' => 'wikioasissafety-category-contact-appeal',
		'group' => 'contact',
	],
	'other' => [
		'label-message' => 'wikioasissafety-category-contact-other',
		'group' => 'contact',
	],
];
