<?php
// Run via maintenance/run.php eval on the native farm. No account data is needed.
use MediaWiki\MediaWikiServices;

if ( PHP_SAPI !== 'cli' || !defined( 'MEDIAWIKI' ) ) {
	exit( 1 );
}

( static function () {
	$reader = MediaWikiServices::getInstance()->getRestrictedUserGroupConfigReader();
	$meta = [ 'global-admin', 'interface-admin', 'techteam', 'trustandsafety' ];
	foreach ( [
		'testwiki' => [],
		'metawiki' => [ 'electionadmin', ...$meta ],
		'metawikibeta' => $meta,
	] as $wiki => $extra ) {
		$wiki = function_exists( 'farmWikiId' ) ? farmWikiId( $wiki ) : $wiki;
		$rules = $reader->getConfig( $wiki );
		$expected = [ 'checkuser', 'suppress', ...$extra ];
		foreach ( $expected as $name ) {
			$rule = $rules[$name] ?? null;
			if ( !$rule || $rule->getMemberConditions() !== [ APCOND_OATH_HAS2FA ]
				|| !$rule->continuouslyEnforced() || $rule->allowsAutomaticDemotion()
			) {
				throw new RuntimeException( "Incorrect 2FA policy for $wiki / $name" );
			}
		}
		foreach ( array_diff( [ 'user', 'sysop', 'electionadmin', ...$meta ], $expected ) as $name ) {
			if ( isset( $rules[$name] ) && in_array( APCOND_OATH_HAS2FA, $rules[$name]->getMemberConditions(), true ) ) {
				throw new RuntimeException( "Unexpected 2FA policy for $wiki / $name" );
			}
		}
	}
	echo "Farm 2FA group checks passed\n";
} )();
