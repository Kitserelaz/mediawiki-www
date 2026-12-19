<?php
// Standalone CLI test. Exercise the real callbacks without contacting CentralAuth.
if ( PHP_SAPI !== 'cli' || defined( 'MEDIAWIKI' ) ) {
	exit( 1 );
}
define( 'MEDIAWIKI', true );
require_once dirname( __DIR__, 2 ) . '/mediawiki/FarmPermissionPolicy.php';
require_once dirname( __DIR__, 2 ) . '/mediawiki/FarmPermissionHooks.php';

class FarmHookTestServices {
	public static function getInstance( $user = null ) {
		return $user ?? new self();
	}

	public function getUserGroupManager() {
		return $this;
	}

	public function getUserEffectiveGroups( $user ) {
		return $user->groups;
	}

	public array $groups = [];
	public array $global = [];

	public function hasGlobalPermission( $right ) {
		return in_array( $right, $this->global, true );
	}
}
class_alias( FarmHookTestServices::class, MediaWiki\MediaWikiServices::class );
class_alias( FarmHookTestServices::class, MediaWiki\Extension\CentralAuth\User\CentralAuthUser::class );

$user = new FarmHookTestServices();
$wgGroupPermissions['checkuser-admin'] = [ 'investigate' => true, 'globalblock' => true ];
foreach ( [ false, true ] as $bureaucrat ) {
	foreach ( [ false, true ] as $authorized ) {
		$user->groups = $bureaucrat ? [ 'bureaucrat' ] : [ 'checkuser-admin' ];
		$user->global = $authorized ? [ 'enable-checkuser-locally' ] : [];
		$rights = [ 'edit' ];
		$wgHooks['UserGetRights'][0]( $user, $rights );
		$expected = [ 'edit' ];
		if ( $bureaucrat && $authorized ) {
			$expected = array_merge( $expected, [
				'checkuser', 'checkuser-log', 'checkuser-temporary-account',
				'checkuser-temporary-account-no-preference', 'checkuser-temporary-account-log',
			] );
		}
		if ( $rights !== $expected ) {
			throw new RuntimeException( 'Unexpected delegated CheckUser permissions' );
		}
	}
}
$user->global = [ 'userrights', 'globalblock', 'checkuser' ];
$rights = $user->global;
$wgHooks['UserGetRightsRemove'][0]( $user, $rights );
if ( $rights !== $user->global ) {
	throw new RuntimeException( 'Global rights changed' );
}
echo "Farm permission hooks passed\n";
