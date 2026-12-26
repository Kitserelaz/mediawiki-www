<?php
require '/var/www/mediawiki/maintenance/Maintenance.php';
class CheckFreshProduction extends MediaWiki\Maintenance\Maintenance {
    public function execute() {
        if (getenv('MW_ENV') !== 'production') { throw new RuntimeException('This check requires production configuration'); }
        $config = $this->getConfig();
        $domain = getenv('MW_DOMAIN');
        $wiki = $config->get('DBname');
        $expected = 'https://' . preg_replace('/wiki$/', '', $wiki) . '.' . $domain;
        if ($config->get('Server') !== $expected || $config->get('GlobalUserPageAPIUrl') !== 'https://meta.' . $domain . '/api.php') {
            throw new RuntimeException('Production canonical URLs do not use the configured domain');
        }
        if ($config->get('EnableEmail')) { throw new RuntimeException('Fresh production email must remain disabled until SMTP is configured'); }
        $name = getenv('ADMIN_USER') ?: 'Admin';
        $central = MediaWiki\Extension\CentralAuth\User\CentralAuthUser::getPrimaryInstanceByName($name);
        if (!$central->exists() || count(array_intersect(array_keys($central->queryAttachedBasic()), ['metawiki','loginwiki','testwiki'])) !== 3) {
            throw new RuntimeException('Production administrator is not attached to all seed wikis');
        }
        $user = $this->getServiceContainer()->getUserFactory()->newFromName($name);
        if (!$user || !$this->getServiceContainer()->getPermissionManager()->userHasRight($user, 'edit')) {
            throw new RuntimeException('Production administrator lacks persisted editing rights');
        }
        if (in_array('steward', $this->getServiceContainer()->getUserGroupManager()->getUserGroups($user), true)
            || array_key_exists('steward', $config->get('GroupPermissions'))) {
            throw new RuntimeException('Fresh production recreated the retired steward role');
        }
        $rules = $this->getServiceContainer()->getRestrictedUserGroupConfigReader()->getConfig();
        $protected = ['checkuser', 'suppress'];
        if ($wiki === $config->get('CreateWikiGlobalWiki')) {
            array_push($protected, 'electionadmin', 'global-admin', 'interface-admin', 'techteam', 'trustandsafety');
        }
        foreach ($protected as $group) {
            $rule = $rules[$group] ?? null;
            if (!$rule || $rule->getMemberConditions() !== [APCOND_OATH_HAS2FA]
                || !$rule->continuouslyEnforced() || $rule->allowsAutomaticDemotion()) {
                throw new RuntimeException("Incorrect two-factor requirement for $wiki / $group");
            }
        }
        if (!is_file('/var/www/mediawiki/cw_cache/.fresh-production-complete')) { throw new RuntimeException('Production initialization has no completion marker'); }
        $this->output("Fresh production domains, disabled email, attached administrator and editing permissions verified.\n");
    }
}
return CheckFreshProduction::class;
