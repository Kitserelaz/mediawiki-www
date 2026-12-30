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
		'moderator' => [
			'block' => true,
			'delete' => true,
		],
	];

	// Only granted via CentralAuth's enable-checkuser-locally + local bureaucrat.
	// Never derive these rights from a local group or an extension's defaults.
	public const DELEGATED_CHECKUSER = [
		'checkuser', 'checkuser-log', 'checkuser-temporary-account',
		'checkuser-temporary-account-no-preference', 'checkuser-temporary-account-log',
	];

	// AbuseFilter treats modify as permission to read private filters and logs.
	public const CENTRAL_ONLY = [
		'lookupuser', 'massmessage', 'logentryimport', 'checkuser-hashed',
		'abusefilter-modify', 'abusefilter-modify-global', 'abusefilter-modify-restricted',
		'abusefilter-view-private', 'abusefilter-log-private',
	];

	public const BROAD_GROUPS = [ '*', 'user', 'autoconfirmed', 'confirmed' ];
	public const BROAD_GROUP_EXCLUSIONS = [
		'managewiki-core', 'managewiki-extensions', 'managewiki-namespaces',
		'managewiki-permissions', 'managewiki-settings', 'noratelimit', 'ipblock-exempt',
		'skipcaptcha', 'interwiki', 'unblockself', 'upload_by_url',
	];

	public const RESERVED = [
		...self::CENTRAL_ONLY,
		'abusefilter-access-protected-vars', 'abusefilter-protected-vars-log',
		'abusefilter-hidden-log', 'abusefilter-hide-log',
		'abusefilter-privatedetails', 'abusefilter-privatedetails-log',
		'abusefilter-bypass-blocked-external-domains', 'abusefilter-globalblock',
		'bypasstoscheck', 'centralauth-createlocal', 'centralauth-lock',
		'centralauth-rename', 'centralauth-suppress', 'centralauth-unmerge',
		'centralnotice-admin', ...self::DELEGATED_CHECKUSER, 'checkuser-shared-device',
		'checkuser-suggested-investigations', 'checkuser-temporary-account-auto-reveal',
		'close-account', 'editothersprofiles-private', 'flow-suppress', 'hideuser',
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
		'suppressionlog', 'suppressrevision', 'viewsuppressed',
		'upgrade-mediawiki', 'userrights', 'userrights-interwiki',
		'viewanalytics', 'viewglobalblocks', 'viewincidents',
	];

	public static function apply( array &$permissions, array $protectedGroups, array $additional ): void {
		// Include roles introduced by extensions after this file runs. Do not
		// materialize unrelated protected names (e.g. staff) on every wiki.
		$groups = array_unique( array_merge( [
			...self::BROAD_GROUPS, 'sysop', 'bureaucrat', 'bot', 'moderator', 'suppress',
			'checkuser', 'checkuser-admin', 'temporary-account-viewer', 'push-subscription-manager',
		], array_keys( $permissions ) ) );
		foreach ( $groups as $group ) {
			// Protected names constrain assignment. They do not authorize local
			// access, even when old ManageWiki caches still contain grants.
			$protected = in_array( $group, $protectedGroups, true );
			foreach ( self::RESERVED as $right ) {
				$permissions[$group][$right] = !$protected &&
					!in_array( $right, self::CENTRAL_ONLY, true ) &&
					( $additional[$group][$right] ?? false );
			}
			if ( in_array( $group, self::BROAD_GROUPS, true ) ) {
				foreach ( self::BROAD_GROUP_EXCLUSIONS as $right ) {
					$permissions[$group][$right] = false;
				}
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
