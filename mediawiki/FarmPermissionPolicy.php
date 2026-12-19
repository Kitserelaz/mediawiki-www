<?php

/**
 * Local grants only. CentralAuth adds global rights after local group lookup.
 * Keep this narrower than ManageWiki's UI exclusions, which also protect
 * ordinary rights such as read, writeapi and personal account settings.
 */
final class FarmPermissionPolicy {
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
	}
}
