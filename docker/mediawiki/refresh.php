<?php
require (rtrim(getenv('MW_INSTALL_PATH') ?: '/var/www/mediawiki', '/') . '/maintenance/Maintenance.php');
class RefreshFarmCache extends MediaWiki\Maintenance\Maintenance {
    public function execute() {
        $services = $this->getServiceContainer();
        MirahezeFunctions::rebuildExtensionListCache();
        $services->get('CreateWikiDataStore')->resetDatabaseLists(true, requirePublished: true);
        // Bootstrap has no ManageWiki modules. It can seed the shared lists,
        // but only the full runtime can publish settings and permissions.
        if (getenv('MW_BOOTSTRAP_DB')) {
            $this->output("Farm database lists rebuilt.\n");
            return;
        }
        $db = $services->getConnectionProvider()->getPrimaryDatabase('virtual-createwiki');
        $factory = $services->get('ManageWikiDataStoreFactory');
        foreach ($db->newSelectQueryBuilder()->select('wiki_dbname')->from('cw_wikis')->caller(__METHOD__)->fetchFieldValues() as $wiki) {
            $factory->newInstance($wiki)->resetWikiData(true);
        }
        $this->output("Farm metadata rebuilt.\n");
    }
}
return RefreshFarmCache::class;
