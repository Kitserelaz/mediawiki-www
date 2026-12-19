<?php

/**
 * Local grants only. CentralAuth adds global rights after local group lookup.
 * Keep this narrower than ManageWiki's UI exclusions, which also protect
 * ordinary rights such as read, writeapi and personal account settings.
 */
final class FarmPermissionPolicy {
	// Override only the specified rights. Other extension grants (including
	// Moderation's local moderator tools) must continue to merge normally.
	private const GROUP_OVERRIDES = [
		'bureaucrat' => [
			'userrights-limited' => true,
			'managewiki-settings' => true,
		],
		'checkuser' => [
			'checkuser' => false,
			'checkuser-log' => false,
			'investigate' => false,
			'checkuser-temporary-account' => false,
			'checkuser-temporary-account-no-preference' => false,
			'checkuser-temporary-account-log' => false,
			'abusefilter-privatedetails' => false,
			'abusefilter-privatedetails-log' => false,
		],
		'checkuser-admin' => [
			'checkuser' => true,
			'checkuser-log' => true,
			'investigate' => false,
			'checkuser-temporary-account' => true,
			'checkuser-temporary-account-no-preference' => true,
			'checkuser-temporary-account-log' => true,
			'checkuser-temporary-account-auto-reveal' => false,
		],
		'moderator' => [
			'block' => true,
			'globalblock' => true,
			'delete' => true,
			'viewglobalblocks' => true,
		],
	];

	public const RESERVED = [
		'abusefilter-access-protected-vars', 'abusefilter-protected-vars-log',
		'abusefilter-privatedetails', 'abusefilter-privatedetails-log',
		'abusefilter-bypass-blocked-external-domains', 'abusefilter-globalblock',
		'bypasstoscheck', 'centralauth-createlocal', 'centralauth-lock',
		'centralauth-rename', 'centralauth-suppress', 'centralauth-unmerge',
		'centralnotice-admin', 'checkuser', 'checkuser-log', 'checkuser-shared-device',
		'checkuser-suggested-investigations', 'checkuser-temporary-account',
		'checkuser-temporary-account-auto-reveal', 'checkuser-temporary-account-log',
		'checkuser-temporary-account-no-preference', 'close-account',
		'createnewwiki', 'createpreviouslyrenamedaccount', 'disable-account',
		'domainagefilter-bypass', 'enable-checkuser-locally', 'globalblock',
		'globalblock-exempt', 'globalblock-whitelist', 'globalgroupmembership',
		'globalgrouppermissions', 'handle-custom-domain-requests', 'ignore-restricted-groups',
		'investigate', 'ipinfo', 'ipinfo-view-arbitrary-ip', 'ipinfo-view-basic',
		'ipinfo-view-full', 'ipinfo-view-log', 'manage-all-push-subscriptions',
		'moderation-checkuser', 'non-blockable', 'oathauth-api-all',
		'oathauth-disable-for-user', 'oathauth-recover-for-user', 'oathauth-verify-user',
		'oathauth-view-log', 'override-antispoof', 'renameuser', 'renameuser-global',
		'request-custom-domain', 'sboverride', 'sfsblock-bypass', 'tboverride-account',
		'upgrade-mediawiki', 'userrights', 'userrights-interwiki',
		'viewanalytics', 'viewglobalblocks', 'viewincidents',
	];

	public static function apply( array &$permissions, array $protectedGroups, array $additional ): void {
		// Explicit false entries take precedence over extension manifest defaults.
		// Also handle stale ManageWiki caches and custom groups during migration.
		$groups = array_unique( array_merge( [ '*', 'user', 'sysop', 'bureaucrat', 'bot' ], array_keys( $permissions ) ) );
		foreach ( array_diff( $groups, $protectedGroups ) as $group ) {
			foreach ( self::RESERVED as $right ) {
				// Retain centrally configured grants, including Meta wiki creation.
				$permissions[$group][$right] = $additional[$group][$right] ?? false;
			}
		}
		foreach ( self::GROUP_OVERRIDES as $group => $overrides ) {
			$permissions[$group] = $overrides + ( $permissions[$group] ?? [] );
		}
	}

	/** Filter ManageWiki's explicit target lists before UserGroupManager reads them. */
	public static function filterAssignments( array $matrix, array $protectedGroups ): array {
		foreach ( $matrix as $actor => $targets ) {
			if ( is_array( $targets ) ) {
				$matrix[$actor] = array_values( array_diff( $targets, $protectedGroups ) );
			}
		}
		return $matrix;
	}
}
