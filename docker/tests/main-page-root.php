<?php

use MediaWiki\Config\SiteConfiguration;

if ( PHP_SAPI !== 'cli' ) {
	exit;
}

$IP = dirname( __DIR__, 2 ) . '/mediawiki';
require "$IP/includes/Config/SiteConfiguration.php";
require __DIR__ . '/../mediawiki/wiki-identity.php';
require "$IP/SkyWikiFunctions.php";
define( 'CACHE_MEMCACHED', 1 );

$servers = [
	'newwiki' => 'https://brand-new.nozomi.wiki',
	'customwiki' => 'https://wiki.example.org',
	'betawiki' => 'https://new.beta.cloudwiki.us',
];

foreach ( [
	[ 'native', 'newwiki', true ],
	[ 'native', 'customwiki', false ],
	[ 'native', 'betawiki', false ],
	[ 'docker', 'newwiki', false ],
] as [ $runtime, $wgDBname, $expected ] ) {
	putenv( "MW_FARM_RUNTIME=$runtime" );
	$wgConf = new SiteConfiguration();
	$wgConf->settings['wgServer'] = $servers;
	$wi = (object)[ 'server' => $servers[$wgDBname], 'sitename' => 'New wiki' ];
	require "$IP/ConfigSettings.php";

	if ( $wgConf->get( 'wgMainPageIsDomainRoot', $wgDBname ) !== $expected ) {
		throw new RuntimeException( "Unexpected default for $runtime / $wgDBname" );
	}
	// The ManageWiki form may run on a different host from the target.
	foreach ( $servers as $target => $server ) {
		if ( MirahezeFunctions::mainPageRootDefault( $target ) !== ( $runtime === 'native' && $target === 'newwiki' ) ) {
			throw new RuntimeException( "Unexpected ManageWiki default for $target from $wgDBname" );
		}
	}
}

echo "Main Page defaults verified for new built-in, custom, beta and Docker wikis.\n";
