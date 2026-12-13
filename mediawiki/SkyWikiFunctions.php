<?php

use MediaWiki\Config\SiteConfiguration;
use MediaWiki\Context\IContextSource;
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\SpecialPage\RedirectSpecialPage;
use Miraheze\ManageWiki\Helpers\Factories\ModuleFactory;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\StaticArrayWriter;

// Docker supplies these constants before the farm class is loaded.
defined( 'FARM_DOMAINS' ) || define( 'FARM_DOMAINS', [ 'default' => [ 'cloudwiki.us' ], 'beta' => [ 'mirabeta.org', 'nexttide.org' ] ] );
defined( 'FARM_DEFAULT_SERVERS' ) || define( 'FARM_DEFAULT_SERVERS', [ 'default' => 'cloudwiki.us', 'beta' => 'mirabeta.org' ] );
defined( 'FARM_SHARED_DOMAINS' ) || define( 'FARM_SHARED_DOMAINS', [ 'default' => 'auth.cloudwiki.us', 'beta' => 'auth.mirabeta.org' ] );

class MirahezeFunctions {

	/** @var string */
	public $dbname;

	/** @var bool */
	public $missing;

	/** @var string */
	public $realm;

	/** @var string */
	public $server;

	/** @var string */
	public $sitename;

	/** @var string */
	public $version;

	/** @var array */
	public $wikiDBClusters;

	/** @var array */
	public static $disabledExtensions = [];

	private const ALLOWED_DOMAINS = FARM_DOMAINS;

	private const BETA_HOSTNAME = 'test151';

	private static function cacheDirectory(): string { return rtrim(getenv('MW_INSTALL_PATH') ?: '/var/www/mediawiki', '/') . '/cw_cache'; }

	private const CENTRAL_DATABASE = [
		'default' => 'metawiki',
		'beta' => 'metawikibeta',
	];

	private const DEFAULT_SERVER = FARM_DEFAULT_SERVERS;


	private const array SHARED_DOMAIN = FARM_SHARED_DOMAINS;

	private const GLOBAL_DATABASE = [
		'default' => 'wikidb',
		'beta' => 'testglobal',
	];

	private const INCIDENTS_DATABASE = [
		'default' => 'incidents',
		'beta' => 'testglobal',
	];

	private static function mediaWikiDirectory(): string { return rtrim(getenv('MW_INSTALL_PATH') ?: '/var/www/mediawiki', '/') . '/'; }

	private const TAGS = [
		'default' => 'default',
		'beta' => 'beta',
	];

	public const MEDIAWIKI_VERSIONS = [
		'alpha' => '1.46',
		'beta' => '1.47',
		'stable' => '1.47',
	];

	public const SUFFIXES = [
		'wiki' => self::ALLOWED_DOMAINS['default'],
		'wikibeta' => self::ALLOWED_DOMAINS['beta'],
	];

	public function __construct() {
		self::setupSiteConfiguration();

		$this->dbname = self::getCurrentDatabase();

		$expectedSuffix = ( getenv( 'MW_REALM' ) ? getenv( 'MW_REALM' ) === 'beta' : php_uname( 'n' ) === self::BETA_HOSTNAME ) ? 'wikibeta' : 'wiki';
		$identity = function_exists( 'farmWikiIdentity' ) ? farmWikiIdentity( $this->dbname ) : [];
		$matchesRealm = $identity ? $identity['realm'] === ( $expectedSuffix === 'wikibeta' ? 'beta' : 'default' )
			: str_ends_with( $this->dbname, $expectedSuffix );
		if ( !$matchesRealm ) {
			if ( MW_ENTRY_POINT === 'cli' ) {
				die( 'INVALID DATABASE! YOU CAN NOT USE THE DATABASE OF A DIFFERENT REALM!' . PHP_EOL );
			}

			require_once self::mediaWikiDirectory() . 'ErrorPages/MissingWiki.php';
		}

		$this->wikiDBClusters = self::getDatabaseClusters();

		$this->server = self::getServer();
		$this->sitename = self::getSiteName();
		$this->missing = self::isMissing();
		$this->realm = self::getRealm();
		$this->version = self::getMediaWikiVersion();

		$this->setDatabase();
		$this->setServers();
		$this->setSiteNames();
	}

	/** @var string */
	private static $currentDatabase;

	/**
	 * @return ?array
	 */
	public static function getLocalDatabases(): ?array {
		global $wgLocalDatabases;

		static $databases = null;

		self::$currentDatabase ??= self::getCurrentDatabase();

		// We need the CLI *and* the web to be able to access 'deleted' wikis
		$databases ??= array_merge( self::readDbListFile( 'databases' ), self::readDbListFile( 'deleted' ) );

		$wgLocalDatabases = $databases;
		return $databases;
	}

	/**
	 * @param string $dblist
	 * @param bool $onlyDBs
	 * @param ?string $database
	 * @param bool $fromServer
	 * @return array|string
	 */
	public static function readDbListFile( string $dblist, bool $onlyDBs = true, ?string $database = null, bool $fromServer = false ) {
		if ( $database && $onlyDBs && !$fromServer ) {
			return $database;
		}

		$filePath = self::cacheDirectory() . "/{$dblist}.php";

		if ( !file_exists( $filePath ) ) {
			return [];
		} else {
			$databasesArray = include $filePath;
            if ( (getenv('MW_FARM_RUNTIME') || getenv('MW_DOCKER')) && getenv( 'MW_ENV' ) !== 'production' ) {
                foreach ( array_keys( $databasesArray['databases'] ?? [] ) as $name ) {
                    if ( function_exists( 'farmWikiIdentity' ) && farmWikiIdentity( $name ) ) {
                        continue;
                    }
                    $suffix = str_ends_with( $name, 'wikibeta' ) ? 'wikibeta' : 'wiki';
                    $domain = self::DEFAULT_SERVER[$suffix === 'wikibeta' ? 'beta' : 'default'];
                    $databasesArray['databases'][$name]['d'] = $domain;
                    $host = parse_url( $databasesArray['databases'][$name]['u'] ?? '', PHP_URL_HOST );
                    if ( !$host || ( $host !== $domain && !str_ends_with( $host, '.' . $domain ) ) ) {
                        $databasesArray['databases'][$name]['u'] = 'https://' . substr( $name, 0, -strlen( $suffix ) ) . '.' . $domain;
                    }
                }
            }
            if ( function_exists( 'farmNumericIdsEnabled' ) && farmNumericIdsEnabled() ) {
                foreach ( $databasesArray['databases'] ?? [] as $name => $metadata ) {
                    $builtin = farmWikiBuiltinUrl( $name );
                    if ( empty( $metadata['u'] ) && $builtin !== null ) {
                        $databasesArray['databases'][$name]['u'] = $builtin;
                    }
                }
            }

		}

		if ( $database ) {
			if ( $fromServer ) {
				$server = $database;
				$database = '';
				foreach ( $databasesArray['databases'] as $key => $data ) {
					if ( isset( $data['u'] ) && $data['u'] === $server ) {
						$database = $key;
						break;
					}
				}

				if ( $onlyDBs ) {
					return $database;
				}
			}

			return $databasesArray['databases'][$database] ?? '';
		} else {
			global $wgDatabaseClustersMaintenance;

			$databases = $databasesArray['databases'] ?? [];

			if ( $wgDatabaseClustersMaintenance ) {
				$databases = array_filter( $databases, static function ( $data, $key ) {
					global $wgDBname, $wgDatabaseClustersMaintenance;

					if ( $wgDBname && $key === $wgDBname ) {
						if ( MW_ENTRY_POINT !== 'cli' && in_array( $data['c'], $wgDatabaseClustersMaintenance ) ) {
							require_once self::mediaWikiDirectory() . 'ErrorPages/databaseMaintenance.php';
						}
					}

					return true;
				}, ARRAY_FILTER_USE_BOTH );
			}
		}

		return $onlyDBs ? array_keys( $databases ) : $databases;
	}

	public static function setupSiteConfiguration() {
		global $wgConf;

		$wgConf = new SiteConfiguration();

		$wgConf->suffixes = array_keys( self::SUFFIXES );
		$wgConf->wikis = self::getLocalDatabases();
	}

	/**
	 * @param ?string $database
	 * @return string
	 */
	public static function getRealm( ?string $database = null ): string {
		$identity = function_exists( 'farmNumericIdsEnabled' ) && farmNumericIdsEnabled() ? farmWikiIdentity( $database ?? self::getCurrentDatabase() ) : [];
		if ( isset( $identity['realm'] ) ) {
			return $identity['realm'];
		}
		if ( $database ) {
			return ( substr( $database, -strlen( array_keys( self::SUFFIXES )[0] ) ) === array_keys( self::SUFFIXES )[0] ) ?
				self::TAGS['default'] : self::TAGS['beta'];
		}

		self::$currentDatabase ??= self::getCurrentDatabase();

		return ( substr( self::$currentDatabase, -strlen( array_keys( self::SUFFIXES )[0] ) ) === array_keys( self::SUFFIXES )[0] ) ?
			self::TAGS['default'] : self::TAGS['beta'];
	}

	/**
	 * @return string
	 */
	public static function getCurrentSuffix(): string {
		return array_keys( array_filter( self::SUFFIXES, static function ( $v ) {
			return in_array( self::DEFAULT_SERVER[self::getRealm()], $v );
		} ) )[0];
	}

	/**
	 * @param ?string $database
	 * @param bool $deleted
	 * @return array|string
	 */
	public static function getServers( ?string $database = null, bool $deleted = false ) {
		global $wgConf;

		if ( $database !== null ) {
			if ( $wgConf->get( 'wgServer', $database ) ) {
				return $wgConf->get( 'wgServer', $database );
			}

			if ( isset( $wgConf->settings['wgServer'] ) && count( $wgConf->settings['wgServer'] ) > 1 ) {
				return 'https://' . self::DEFAULT_SERVER[self::getRealm()];
			}
		}

		if ( isset( $wgConf->settings['wgServer'] ) && count( $wgConf->settings['wgServer'] ) > 1 ) {
			return $wgConf->settings['wgServer'];
		}

		$servers = [];

		static $default = null;
		static $list = null;

		self::$currentDatabase ??= self::getCurrentDatabase();

		$realm ??= self::getRealm();

		$databases = self::readDbListFile( 'databases', false, $database );

		if ( $deleted && $databases ) {
			$databases += self::readDbListFile( 'deleted', false, $database );
		}

		if ( $database !== null ) {
			if ( !empty( $databases['u'] ) ) {
				return $databases['u'];
			}
			if ( is_string( $database ) && $database !== 'default' ) {
				foreach ( array_keys( self::SUFFIXES ) as $suffix ) {
					if ( substr( $database, -strlen( $suffix ) ) === $suffix ) {
						$defaultServer = $databases['d'] ?? self::SUFFIXES[$suffix][ array_search( self::DEFAULT_SERVER[$realm], self::SUFFIXES[$suffix] ) ];
						return 'https://' . substr( $database, 0, -strlen( $suffix ) ) . '.' . $defaultServer;
					}
				}
			}

			$default ??= 'https://' . self::DEFAULT_SERVER[$realm];
			return $default;
		}

		foreach ( $databases as $db => $data ) {
			foreach ( array_keys( self::SUFFIXES ) as $suffix ) {
				if ( substr( $db, -strlen( $suffix ) ) === $suffix ) {
					$defaultServer = $data['d'] ?? self::SUFFIXES[$suffix][ array_search( self::DEFAULT_SERVER[$realm], self::SUFFIXES[$suffix] ) ];
					$servers[$db] = $data['u'] ?? 'https://' . substr( $db, 0, -strlen( $suffix ) ) . '.' . $defaultServer;
				}
			}
		}

		$default ??= 'https://' . self::DEFAULT_SERVER[$realm];
		$servers['default'] = $default;

		return $servers;
	}

	/**
	 * @param bool $ignorePrimary
	 * @return string
	 */
	public static function getCurrentDatabase( bool $ignorePrimary = false ): string {
		if ( defined( 'MW_DB' ) ) {
			return function_exists( 'farmWikiId' ) ? farmWikiId( MW_DB ) : MW_DB;
		}

		$customRoute = self::getCustomDomainRoute();
		if ( $customRoute ) {
			return function_exists( 'farmWikiId' ) ? farmWikiId( $customRoute[0] ) : $customRoute[0];
		}

		$hostname = $_SERVER['HTTP_HOST'] ?? 'undefined';
		if ( in_array( $hostname, self::SHARED_DOMAIN, true ) ) {
			$requestUri = $_SERVER['REQUEST_URI'];
			$pathBits = explode( '/', $requestUri, 3 );
			if ( count( $pathBits ) < 3 ) {
				print_r( "Invalid request URI (requestUri=$requestUri), can't determine language.\n" );
				exit( 1 );
			}
			[ , $dbname, ] = $pathBits;
			// No validation of $dbname at this point - if it's invalid, an error will be produced
			return function_exists( 'farmWikiIdFromAuthSegment' ) ? farmWikiIdFromAuthSegment( $dbname ) : $dbname;
		}

		if ( function_exists( 'farmWikiHostId' ) && ( $registered = farmWikiHostId( $hostname ) ) !== null ) {
			return $registered;
		}

		static $database = null;

		$database ??= self::readDbListFile( 'databases', true, 'https://' . $hostname, true );

		if ( $database ) {
			return $database;
		}

		// During a farm domain transition, a registered wiki can be reached
		// through either farm-owned suffix while its canonical URL is switched.
		[ $label, $requestedDomain ] = array_pad( explode( '.', $hostname, 2 ), 2, '' );
		if ( in_array( $requestedDomain, self::ALLOWED_DOMAINS['default'], true ) ) {
			foreach ( self::ALLOWED_DOMAINS['default'] as $domain ) {
				if ( $domain === $requestedDomain ) {
					continue;
				}
				$database = self::readDbListFile( 'databases', true, "https://$label.$domain", true );
				if ( $database ) {
					return $database;
				}
			}
		}

		if ( getenv( 'MW_WIKI_HOST_SUFFIX' ) && function_exists( 'farmWikiHostSuffix' ) ) {
			$hostSuffix = farmWikiHostSuffix();
			if ( !str_ends_with( $hostname, $hostSuffix ) ) {
				return '';
			}
			$label = substr( $hostname, 0, -strlen( $hostSuffix ) );
			return preg_match( '/^[a-z0-9][a-z0-9-]*$/D', $label ) ? $label . 'wiki' : '';
		}

		$explode = explode( '.', $hostname, 2 );

		if ( $explode[0] === 'www' ) {
			$explode = explode( '.', $explode[1], 2 );
		}

		if ( isset( $explode[1] ) ) {
			foreach ( self::SUFFIXES as $suffix => $sites ) {
				if ( in_array( $explode[1], $sites, true ) && ctype_digit( $explode[0] ) &&
					function_exists( 'farmNumericIdsEnabled' ) && farmNumericIdsEnabled()
				) {
					return '';
				}
				if ( in_array( $explode[1], $sites ) && ( $ignorePrimary || $explode[1] === self::getPrimaryDomain( $explode[0] . $suffix ) ) ) {
					return $explode[0] . $suffix;
				}
			}
		}

		return '';
	}

	/**
	 * @return array
	 */
	public function getAllowedDomains(): array {
		return self::ALLOWED_DOMAINS[$this->realm];
	}

	/**
	 * @return string
	 */
	public function getCentralDatabase(): string {
		$wiki = self::CENTRAL_DATABASE[ array_flip( self::TAGS )[$this->realm] ];
		return function_exists( 'farmWikiId' ) ? farmWikiId( $wiki ) : $wiki;
	}

	/**
	 * @return string
	 */
	public function getGlobalDatabase(): string {
		return self::GLOBAL_DATABASE[ array_flip( self::TAGS )[$this->realm] ];
	}

	/**
	 * @return string
	 */
	public function getIncidentsDatabase(): string {
		return self::INCIDENTS_DATABASE[ array_flip( self::TAGS )[$this->realm] ];
	}

	public function setDatabase() {
		global $wgConf, $wgDBname, $wgVirtualDomainsMapping;

		$wgConf->settings['wgDBname'][$this->dbname] = $this->dbname;
		$wgDBname = $this->dbname;

		$wgVirtualDomainsMapping['virtual-createwiki'] = [
			'db' => $this->getGlobalDatabase(),
		];

		$wgVirtualDomainsMapping['virtual-managewiki'] = [
			'db' => $this->getGlobalDatabase(),
		];
	}

	/**
	 * @return ?array
	 */
	public static function getDatabaseClusters(): ?array {
		static $allDatabases = null;
		static $deletedDatabases = null;

		$allDatabases ??= self::readDbListFile( 'databases', false );
		$deletedDatabases ??= self::readDbListFile( 'deleted', false );

		$databases = array_merge( $allDatabases, $deletedDatabases );

		$clusters = array_column( $databases, 'c' );

		return array_combine( array_keys( $databases ), $clusters );
	}

	/**
	 * @param string $database
	 * @return string
	 */
	public static function getPrimaryDomain( string $database ): string {
		$primaryDomain = self::readDbListFile( 'databases', false, $database )['d'] ?? null;
		return $primaryDomain ?? self::DEFAULT_SERVER[self::getRealm( $database )];
	}


	public function getSharedDomain(): string {
		return self::SHARED_DOMAIN[$this->realm];
	}

	/**
	 * @param ?string $database
	 * @return string
	 */
	public static function getDefaultServer( ?string $database = null ): string {
		static $realm = null;
		$realm ??= self::getRealm( $database );

		return self::DEFAULT_SERVER[$realm];
	}

	/**
	 * @return string
	 */
	public static function getServer(): string {
		$customRoute = self::getCustomDomainRoute();
		if ( $customRoute ) {
			return 'https://' . $customRoute[1];
		}
		self::$currentDatabase ??= self::getCurrentDatabase();

		return self::getServers( self::$currentDatabase ?: 'default' );
	}

	// ManageWiki can edit a different wiki, so use the target's canonical server.
	public static function mainPageRootDefault( string $dbname ): bool {
		return function_exists( 'farmWikiUsesShortArticlePath' )
			&& farmWikiUsesShortArticlePath( self::getServers( $dbname ) );
	}

	public static function getCustomDomainRoute(): ?array {
		if ( !(getenv('MW_FARM_RUNTIME') || getenv('MW_DOCKER')) || getenv( 'MW_CUSTOM_DOMAINS_ROUTING' ) !== '1' ) {
			return null;
		}
		// These are FastCGI parameters set by Caddy. Client headers get an HTTP_ prefix.
		$wiki = $_SERVER['CLOUDWIKI_CUSTOM_WIKI'] ?? '';
		$host = $_SERVER['CLOUDWIKI_CUSTOM_HOST'] ?? '';
		$requestHost = preg_replace( '/:443$/D', '', $_SERVER['HTTP_HOST'] ?? '' );
		if ( !preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}$/D', $wiki ) ||
			!preg_match( '/^[a-z0-9.-]+$/D', $host ) ||
			$host !== strtolower( rtrim( $requestHost, '.' ) )
		) {
			return null;
		}
		return [ $wiki, $host ];
	}

	public function setServers() {
		global $wgConf, $wgServer;

		$wgConf->settings['wgServer'] = self::getServers( null, true );
		if ( self::getCustomDomainRoute() ) {
			$wgConf->settings['wgServer'][$this->dbname] = $this->server;
		}
		$wgServer = $this->server;
	}

	public function setSiteNames() {
		global $wgConf, $wgSitename;

		$wgConf->settings['wgSitename'] = self::getSiteNames();
		$wgSitename = $this->sitename;
	}

	/**
	 * @return array
	 */
	public static function getSiteNames(): array {
		static $allDatabases = null;
		static $deletedDatabases = null;

		$allDatabases ??= self::readDbListFile( 'databases', false );
		$deletedDatabases ??= self::readDbListFile( 'deleted', false );

		$databases = array_merge( $allDatabases, $deletedDatabases );

		$siteNameColumn = array_column( $databases, 's' );

		$siteNames = array_combine( array_keys( $databases ), $siteNameColumn );
		$siteNames['default'] = 'No sitename set.';

		return $siteNames;
	}

	/**
	 * @return string
	 */
	public static function getSiteName(): string {
		self::$currentDatabase ??= self::getCurrentDatabase();

		return self::getSiteNames()[ self::$currentDatabase ] ?? self::getSiteNames()['default'];
	}

	/**
	 * @return string
	 */
	public static function getDefaultMediaWikiVersion(): string {
		return ( ( getenv( 'MW_REALM' ) ? getenv( 'MW_REALM' ) === 'beta' : php_uname( 'n' ) === self::BETA_HOSTNAME ) && isset( self::MEDIAWIKI_VERSIONS['beta'] ) ) ? 'beta' : 'stable';
	}

	/**
	 * @param ?string $database
	 * @return string
	 */
	public static function getMediaWikiVersion( ?string $database = null ): string {
		if ( getenv( 'MIRAHEZE_WIKI_VERSION' ) ) {
			return getenv( 'MIRAHEZE_WIKI_VERSION' );
		}

		if ( $database ) {
			$mwVersion = self::readDbListFile( 'databases', false, $database )['v'] ?? null;
			return $mwVersion ?? self::MEDIAWIKI_VERSIONS[self::getDefaultMediaWikiVersion()];
		}

		if ( PHP_SAPI === 'cli' ) {
			$version = explode( '/', $_SERVER['SCRIPT_NAME'] )[3] ?? null;
			if ( $version && in_array( $version, self::MEDIAWIKI_VERSIONS ) ) {
				return $version;
			}
		}

		static $version = null;

		self::$currentDatabase ??= self::getCurrentDatabase();
		$version ??= self::readDbListFile( 'databases', false, self::$currentDatabase )['v'] ?? null;

		return $version ?? self::MEDIAWIKI_VERSIONS[self::getDefaultMediaWikiVersion()];
	}

	/**
	 * @param string $file
	 * @return string
	 */
	public static function getMediaWiki( string $file ): string {
		global $IP;

		$IP = self::mediaWikiDirectory() . self::getMediaWikiVersion();

		chdir( $IP );
		putenv( "MW_INSTALL_PATH=$IP" );

		return $IP . '/' . $file;
	}

	/**
	 * @return bool
	 */
	public static function isMissing(): bool {
		global $wgConf;

		self::$currentDatabase ??= self::getCurrentDatabase();

		return !in_array( self::$currentDatabase, $wgConf->wikis );
	}

	/**
	 * @return array
	 */
	public static function getCacheArray(): array {
		self::$currentDatabase ??= self::getCurrentDatabase();

	                        // If we don't have a cache file, let us exit here
                if ( !file_exists( self::cacheDirectory() . '/' . self::$currentDatabase . '.php' ) ) {
                        return [];
                }

                $currentDatabaseFile = self::cacheDirectory() . '/' . self::$currentDatabase . '.php';
				$data = include $currentDatabaseFile;
				if (!is_array($data)) {
					return [];
				}
				return $data;
        }





	/** @var array */
	private static $activeExtensions;

	/**
	 * @return array
	 */
	public static function getConfigGlobals(): array {
        if ( (getenv('MW_FARM_RUNTIME') || getenv('MW_DOCKER')) ) {
            global $wgConf;
            $wgConf->settings = array_merge( $wgConf->settings, self::getManageWikiConfigCache() );
            farmSiteConfiguration();
            return self::getConfigForCaching();
        }
		global $wgDBname, $wgConf;

		// Try configuration cache
		$confCacheFileName = "config-$wgDBname.php";

		// To-Do: merge ManageWiki cache with main config cache,
		// to automatically update when ManageWiki is updated
		$confActualMtime = max(
			// When config files are updated
			filemtime( __DIR__ . '/LocalSettings.php' ),
			filemtime( __DIR__ . '/ConfigSettings.php' ),
			filemtime( __DIR__ . '/ManageWikiExtensions.php' ),
			filemtime( __DIR__ . '/ManageWikiNamespaces.php' ),
			filemtime( __DIR__ . '/ManageWikiSettings.php' ),

			// When MediaWiki is upgraded
			filemtime( MW_INSTALL_PATH . '/includes/Defines.php' ),

			// When ManageWiki is changed
			@filemtime( self::cacheDirectory() . '/' . $wgDBname . '.php' )
		);

		static $globals = null;
		$globals ??= self::readFromCache(
			self::cacheDirectory() . '/' . $confCacheFileName,
			$confActualMtime
		);

		if ( !$globals ) {
			$wgConf->settings = array_merge(
				$wgConf->settings,
				self::getManageWikiConfigCache()
			);

			self::$activeExtensions ??= self::getActiveExtensions();

			$globals = self::getConfigForCaching();

			$confCacheObject = [ 'mtime' => $confActualMtime, 'globals' => $globals, 'extensions' => self::$activeExtensions ];

			$minTime = $confActualMtime + intval( ini_get( 'opcache.revalidate_freq' ) );
			if ( time() > $minTime ) {
				self::writeToCache(
					$confCacheFileName, $confCacheObject
				);
			}
		}

		return $globals;
	}

	/**
	 * @return array
	 */
	public static function getConfigForCaching(): array {
		global $wgDBname, $wgConf;

		$wikiTags = [];
		if ( self::getRealm( $wgDBname ) !== 'default' ) {
			$wikiTags[] = self::getRealm( $wgDBname );
		}

		static $cacheArray = null;
		$cacheArray ??= self::getCacheArray();

		$wikiTags[] = self::getMediaWikiVersion();
		foreach ( $cacheArray['states'] ?? [] as $state => $value ) {
			if ( $value !== 'exempt' && (bool)$value ) {
				$wikiTags[] = $state;
			}
		}

		self::$activeExtensions ??= self::getActiveExtensions();
		$wikiTags = array_merge( preg_filter( '/^/', 'ext-',
				str_replace( ' ', '', self::$activeExtensions )
			), $wikiTags
		);

		[ $site, $lang ] = $wgConf->siteFromDB( $wgDBname );
		$dbSuffix = self::getCurrentSuffix();

		$confParams = [
			'lang' => $lang,
			'site' => $site,
		];

		$globals = $wgConf->getAll( $wgDBname, $dbSuffix, $confParams, $wikiTags );

		return $globals;
	}

	/**
	 * @param string $cacheShard
	 * @param array $configObject
	 */
	public static function writeToCache( string $cacheShard, array $configObject ) {
		@mkdir( self::cacheDirectory() );

		$tmpFile = tempnam( '/tmp/', $cacheShard );

		if ( $tmpFile ) {
			if ( file_put_contents( $tmpFile, '<?php return ' . var_export( $configObject, true ) . ';' ) ) {
				if ( rename( $tmpFile, self::cacheDirectory() . '/' . $cacheShard ) ) {
					return;
				}
			}

			unlink( $tmpFile );
		}
	}

	/**
	 * @param string $confCacheFile
	 * @param string $confActualMtime
	 * @param string $type
	 * @return ?array
	 */
	public static function readFromCache(
		string $confCacheFile,
		string $confActualMtime,
		string $type = 'globals'
	): ?array {
		$cacheRecord = @include $confCacheFile;

		if ( $cacheRecord !== false ) {
			if ( ( $cacheRecord['mtime'] ?? null ) == $confActualMtime ) {
				return $cacheRecord[$type] ?? null;
			}
		}

		return null;
	}

	/**
	 * @return array
	 */
	public static function getManageWikiConfigCache(): array {
		static $cacheArray = null;
		$cacheArray ??= self::getCacheArray();

		if ( !$cacheArray ) {
			return [];
		}

		$settings = [];

		// Assign language code
		$settings['wgLanguageCode']['default'] = $cacheArray['core']['wgLanguageCode'];

		// Assign states
		$settings['cwPrivate']['default'] = (bool)$cacheArray['states']['private'];
		$settings['cwClosed']['default'] = (bool)$cacheArray['states']['closed'];
		$settings['cwLocked']['default'] = (bool)$cacheArray['states']['locked'] ?? false;
		$settings['cwDeleted']['default'] = (bool)$cacheArray['states']['deleted'] ?? false;
		$settings['cwInactive']['default'] = ( $cacheArray['states']['inactive'] === 'exempt' ) ? 'exempt' : (bool)$cacheArray['states']['inactive'];
		$settings['cwExperimental']['default'] = (bool)( $cacheArray['states']['experimental'] ?? false );

		// Assign settings
		if ( isset( $cacheArray['settings'] ) ) {
			foreach ( $cacheArray['settings'] as $var => $val ) {
				$settings[$var]['default'] = $val;
			}
		}

		// Handle namespaces
		if ( isset( $cacheArray['namespaces'] ) ) {
			foreach ( $cacheArray['namespaces'] as $name => $ns ) {
				if ( (int)$ns['id'] === NS_PROJECT ) {
					$settings['wgMetaNamespace']['default'] = $name;
				} elseif ( (int)$ns['id'] === NS_PROJECT_TALK ) {
					$settings['wgMetaNamespaceTalk']['default'] = $name;
				} else {
					$settings['wgExtraNamespaces']['default'][(int)$ns['id']] = $name;
				}
				$settings['wgNamespacesToBeSearchedDefault']['default'][(int)$ns['id']] = $ns['searchable'];
				$settings['wgNamespacesWithSubpages']['default'][(int)$ns['id']] = $ns['subpages'];
				$settings['wgNamespaceContentModels']['default'][(int)$ns['id']] = $ns['contentmodel'];

				if ( $ns['content'] ) {
					$settings['wgContentNamespaces']['default'][] = (int)$ns['id'];
				}

				if ( $ns['protection'] ) {
					$settings['wgNamespaceProtection']['default'][(int)$ns['id']] = [ $ns['protection'] ];
				}

				foreach ( (array)$ns['aliases'] as $alias ) {
					$settings['wgNamespaceAliases']['default'][$alias] = (int)$ns['id'];
				}
			}
		}

		// Handle Permissions
		if ( isset( $cacheArray['permissions'] ) ) {
			foreach ( $cacheArray['permissions'] as $group => $perm ) {
				foreach ( (array)$perm['permissions'] as $id => $right ) {
					$settings['wgGroupPermissions']['default'][$group][$right] = true;
				}

				foreach ( (array)$perm['addgroups'] as $name ) {
					$settings['wgAddGroups']['default'][$group][] = $name;
				}

				foreach ( (array)$perm['removegroups'] as $name ) {
					$settings['wgRemoveGroups']['default'][$group][] = $name;
				}

				foreach ( (array)$perm['addself'] as $name ) {
					$settings['wgGroupsAddToSelf']['default'][$group][] = $name;
				}

				foreach ( (array)$perm['removeself'] as $name ) {
					$settings['wgGroupsRemoveFromSelf']['default'][$group][] = $name;
				}

				if ( (array)$perm['autopromote'] !== [] ) {
					$onceId = array_search( 'once', $perm['autopromote'] );

					if ( !is_bool( $onceId ) ) {
						unset( $perm['autopromote'][$onceId] );
						$promoteVar = 'wgAutopromoteOnce';
					} else {
						$promoteVar = 'wgAutopromote';
					}

					$settings[$promoteVar]['default'][$group] = $perm['autopromote'];
				}
			}
		}

		return $settings;
	}

	/**
	 * @param string $setting
	 * @param string $wiki
	 * @return mixed
	 */
	public function getSettingValue( string $setting, string $wiki = 'default' ) {
		global $wgConf;

		static $cacheArray = null;
		$cacheArray ??= self::getCacheArray();

		if ( !$cacheArray ) {
			return $wgConf->get( $setting, $wiki );
		}

		return $cacheArray['settings'][$setting] ?? $wgConf->get( $setting, $wiki );
	}

	/**
	 * Build the maximal conflict-free, non-disabled ManageWiki extension list for chaoswiki.
	 *
	 * @return string[]
	 */
	private static function getChaosWikiExtensions(): array {
		global $wgManageWikiExtensions;

		$included = [];
		foreach ( $wgManageWikiExtensions as $key => $ext ) {
			if ( ( $ext['alwaysEnabled'] ?? false ) || isset( static::$disabledExtensions[$key] ) || !empty( $ext['conflicts'] ) ) {
				continue;
			}
			$included[$key] = $ext;
		}

		// Drop extensions whose required extension dependencies were excluded above.
		do {
			$changed = false;
			foreach ( $included as $key => $ext ) {
				$required = $ext['requires']['extensions'] ?? [];
				foreach ( $required as $req ) {
					$satisfied = is_array( $req )
						? (bool)array_intersect( $req, array_keys( $included ) )
						: isset( $included[$req] );
					if ( !$satisfied ) {
						unset( $included[$key] );
						$changed = true;
						break;
					}
				}
			}
		} while ( $changed );

		return array_values( array_unique( array_filter( array_column( $included, 'name' ) ) ) );
	}

	/**
	 * @return array
	 */
	public static function getActiveExtensions(): array {
		global $wgDBname;

		if ( $wgDBname === 'chaoswiki' ) {
			static $chaosExtensions = null;
			return $chaosExtensions ??= self::getChaosWikiExtensions();
		}

		$confCacheFileName = "config-$wgDBname.php";

		// To-Do: merge ManageWiki cache with main config cache,
		// to automatically update when ManageWiki is updated
		$confActualMtime = max(
			// When config files are updated
			filemtime( __DIR__ . '/LocalSettings.php' ),
			filemtime( __DIR__ . '/ManageWikiExtensions.php' ),

			// When MediaWiki is upgraded
			filemtime( MW_INSTALL_PATH . '/includes/Defines.php' ),

			// When ManageWiki is changed
			@filemtime( self::cacheDirectory() . '/' . $wgDBname . '.php' )
		);

		static $extensions = null;
		$extensions ??= self::readFromCache(
			self::cacheDirectory() . '/' . $confCacheFileName,
			$confActualMtime,
			'extensions'
		);

		if ( $extensions ) {
			return self::filterLegacyExtensionConflicts( $extensions );
		}

		static $cacheArray = null;
		$cacheArray ??= self::getCacheArray();

		if ( !$cacheArray ) {
			return [];
		}

		global $wgManageWikiExtensions;

		$wikiExtensions = array_filter(
			$wgManageWikiExtensions,
			static fn ( array $extension ): bool => !( $extension['alwaysEnabled'] ?? false )
		);
		$allExtensions = array_filter( array_combine(
			array_column( $wikiExtensions, 'name' ),
			array_keys( $wikiExtensions )
		) );

		$enabledExtensions = array_keys(
			array_diff( $allExtensions, array_keys( static::$disabledExtensions ) )
		);

		return self::filterLegacyExtensionConflicts( array_intersect(
			$cacheArray['extensions'] ?? [],
			$enabledExtensions
		) );
	}

	private static function filterLegacyExtensionConflicts( array $extensions ): array {
		// Both versions register Special:EditCount. Keep the existing provider
		// on wikis that saved both keys before EditCountNeue was available.
		if ( in_array( 'Editcount', $extensions, true ) ) {
			$extensions = array_diff( $extensions, [ 'EditCountNeue' ] );
		}
		return array_values( $extensions );
	}

	public static function handleDisabledExtensions() {
		global $wgManageWikiExtensions;

		foreach ( static::$disabledExtensions as $name => $reason ) {
			$wgManageWikiExtensions[$name]['help'] = '<b>Note</b>: This extension has been globally disabled. The following reason was given: ' . $reason;
			$wgManageWikiExtensions[$name]['requires'] = [
				'permissions' => [
					'managewiki-restricted',
				],
			];
		}
	}

	/**
	 * @param string $extension
	 * @return bool
	 */
	public function isExtensionActive( string $extension ): bool {
		self::$activeExtensions ??= self::getActiveExtensions();
		return in_array( $extension, self::$activeExtensions );
	}

	/**
	 * @param string ...$extensions
	 * @return bool
	 */
	public function isAnyOfExtensionsActive( string ...$extensions ): bool {
		self::$activeExtensions ??= self::getActiveExtensions();
		return count( array_intersect( $extensions, self::$activeExtensions ) ) > 0;
	}

	/**
	 * @param string ...$extensions
	 * @return bool
	 */
	public function isAllOfExtensionsActive( string ...$extensions ): bool {
		self::$activeExtensions ??= self::getActiveExtensions();
		return count( array_intersect( $extensions, self::$activeExtensions ) ) === count( $extensions );
	}

	/** Build the name/path index without registering mutually exclusive extensions. */
	public static function rebuildExtensionListCache(): void {
		$paths = array_merge(
			glob( self::mediaWikiDirectory() . 'extensions/*/extension*.json' ),
			glob( self::mediaWikiDirectory() . 'skins/*/skin.json' )
		);
		$list = [];
		foreach ( $paths as $path ) {
			$manifest = json_decode( file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR );
			if ( !isset( $manifest['name'] ) || !is_string( $manifest['name'] ) ) {
				throw new RuntimeException( 'Missing component name in ' . $path );
			}
			$list[$manifest['name']] = $path;
		}
		if ( !is_dir( self::cacheDirectory() ) && !mkdir( self::cacheDirectory(), 0755, true ) ) {
			throw new RuntimeException( 'Cannot create farm metadata directory' );
		}
		$tmp = tempnam( self::cacheDirectory(), 'extension-list-' );
		if ( $tmp === false ) {
			throw new RuntimeException( 'Cannot create extension index temporary file' );
		}
		$target = self::cacheDirectory() . '/extension-list.php';
		try {
			if ( file_put_contents( $tmp, StaticArrayWriter::write( $list, 'Farm component path index.' ) ) === false ||
				!rename( $tmp, $target )
			) {
				throw new RuntimeException( 'Cannot publish extension index' );
			}
			if ( function_exists( 'opcache_invalidate' ) ) {
				opcache_invalidate( $target, true );
			}
		} finally {
			if ( file_exists( $tmp ) ) {
				unlink( $tmp );
			}
		}
	}

	public function loadExtensions() {
		global $wgDBname;

		if ( !file_exists( self::cacheDirectory() . '/' . $wgDBname . '.php' ) ) {
			global $wgConf;
			if ( self::getRealm( $wgDBname ) !== 'default' ) {
				$wgConf->siteParamsCallback = static function () {
					return [
						'suffix' => null,
						'lang' => 'en',
						'tags' => [ self::getRealm() ],
						'params' => [],
					];
				};
			}

			return;
		}

		if ( !file_exists( self::cacheDirectory() . '/extension-list.php' ) ) {
			self::rebuildExtensionListCache();
		}
		$list = include self::cacheDirectory() . '/extension-list.php';

		self::handleDisabledExtensions();

		self::$activeExtensions ??= self::getActiveExtensions();
		foreach ( self::$activeExtensions as $name ) {
			$path = $list[ $name ] ?? false;

			$pathInfo = pathinfo( $path )['extension'] ?? false;
			if ( $path && $pathInfo === 'json' ) {
				ExtensionRegistry::getInstance()->queue( realpath( $path ) ?: $path );
			}
		}
	}

	/**
	 * @param string $databaseName
	 * @return IReadableDatabase
	 */
	private static function getDatabaseConnection( string $databaseName ): IReadableDatabase {
		return MediaWikiServices::getInstance()->getConnectionProvider()
			->getReplicaDatabase( $databaseName );
	}

	/**
	 * @param string $globalDatabase
	 * @return array
	 */
	private static function generateDatabaseLists( string $globalDatabase ): array {
		$dbr = self::getDatabaseConnection( $globalDatabase );
		$allWikis = $dbr->newSelectQueryBuilder()
			->table( 'cw_wikis' )
			->fields( [
				 'wiki_dbcluster',
				 'wiki_dbname',
				 'wiki_url',
				 'wiki_sitename',
				 'wiki_deleted',
				 'wiki_closed',
				 'wiki_inactive',
				 'wiki_private',
				 'wiki_extra',
			] )
			->caller( __METHOD__ )
			->fetchResultSet();

		$activeList = [];
		$combiList = [];
		$deletedList = [];
		$publicList = [];
		$privateList = [];
		$versions = [];

		foreach ( self::MEDIAWIKI_VERSIONS as $name => $version ) {
			$versions[$version] = [];
		}

		foreach ( $allWikis as $wiki ) {
			if ( (int)$wiki->wiki_deleted === 1 ) {
				$deletedList[$wiki->wiki_dbname] = [
					's' => $wiki->wiki_sitename,
					'c' => $wiki->wiki_dbcluster,
				];
			} else {
				if ( (int)$wiki->wiki_closed === 0 && (int)$wiki->wiki_inactive === 0 ) {
					$activeList[$wiki->wiki_dbname] = [
						's' => $wiki->wiki_sitename,
						'c' => $wiki->wiki_dbcluster,
					];
				}

				$extraData = json_decode( $wiki->wiki_extra ?: '[]', true );

				$primaryDomain = ( $extraData['primary-domain'] ?? null ) ?: self::DEFAULT_SERVER[self::getRealm( $wiki->wiki_dbname )];
				$wikiVersion = ( $extraData['mediawiki-version'] ?? null ) ?: self::MEDIAWIKI_VERSIONS[self::getDefaultMediaWikiVersion()];

				$combiList[$wiki->wiki_dbname] = [
					's' => $wiki->wiki_sitename,
					'c' => $wiki->wiki_dbcluster,
					'd' => $primaryDomain,
					'v' => $wikiVersion,
				];

				if ( $wiki->wiki_url !== null ) {
					$combiList[$wiki->wiki_dbname]['u'] = $wiki->wiki_url;
				}

				if ( isset( $versions[$wikiVersion] ) ) {
					$versions[$wikiVersion][$wiki->wiki_dbname] = $combiList[$wiki->wiki_dbname];
				}
			}

			if ( (int)$wiki->wiki_private === 1 ) {
				$privateList[$wiki->wiki_dbname] = [
					's' => $wiki->wiki_sitename,
					'c' => $wiki->wiki_dbcluster,
				];
			} else {
				$publicList[$wiki->wiki_dbname] = [
					's' => $wiki->wiki_sitename,
					'c' => $wiki->wiki_dbcluster,
				];
			}
		}

		return [
			'active' => $activeList,
			'databases' => $combiList,
			'deleted' => $deletedList,
			'public' => $publicList,
			'private' => $privateList,
			'versions' => $versions,
		];
	}

	/**
	 * @param array &$databaseLists
	 * @return void
	 */
	public static function onGenerateDatabaseLists( array &$databaseLists ): void {
		$isBeta = ( getenv( 'MW_REALM' ) ? getenv( 'MW_REALM' ) === 'beta' : php_uname( 'n' ) === self::BETA_HOSTNAME );

		$databases = self::generateDatabaseLists(
			self::GLOBAL_DATABASE[ $isBeta ? 'beta' : 'default' ]
		);

		$databaseLists = [
			'active' => $databases['active'],
			'databases' => $databases['databases'],
			'deleted' => $databases['deleted'],
			'public' => $databases['public'],
			'private' => $databases['private'],
		];

		// Caddy opens the marker to test existence. Publish an empty, readable
		// file separately so the PHP database lists remain owner-only.
		if ( getenv( 'MW_FARM_RUNTIME' ) === 'native' && !$isBeta ) {
			foreach ( $databases['databases'] as $wiki => $entry ) {
				if ( farmWikiAliasTarget( $wiki, $entry['u'] ?? '' ) !== null ) {
					farmPublishAliasMarker( self::cacheDirectory(), $wiki );
				}
			}
		}

		foreach ( self::MEDIAWIKI_VERSIONS as $name => $version ) {
			$databaseLists += [
				$name . '-wikis' => $databases['versions'][$version],
			];
		}
	}

	/**
	 * @param IContextSource $context
	 * @param ModuleFactory $moduleFactory
	 * @param string $dbname
	 * @param bool $ceMW
	 * @param array &$formDescriptor
	 * @return void
	 */
	public static function onManageWikiCoreAddFormFields(
		IContextSource $context,
		ModuleFactory $moduleFactory,
		string $dbname,
		bool $ceMW,
		array &$formDescriptor
	): void {
		$mwVersion = self::getMediaWikiVersion( $dbname );
		$versions = array_unique( array_filter( self::MEDIAWIKI_VERSIONS, static function ( $version ) use ( $mwVersion ): bool {
			return $mwVersion === $version || is_dir( self::mediaWikiDirectory() . $version );
		} ) );

		asort( $versions );

		$formDescriptor['primary-domain'] = [
			'label-message' => 'miraheze-label-managewiki-primary-domain',
			'type' => 'select',
			'options' => array_combine( self::ALLOWED_DOMAINS[self::getRealm( $dbname )], self::ALLOWED_DOMAINS[self::getRealm( $dbname )] ),
			'default' => self::getPrimaryDomain( $dbname ),
			'disabled' => !$context->getAuthority()->isAllowed( 'managewiki-restricted' ),
			'cssclass' => 'ext-managewiki-infuse',
			'section' => 'main',
		];

		$mwSettings = $moduleFactory->settings( $dbname );
		$setList = $mwSettings->listAll();
		$formDescriptor['article-path'] = [
			'label-message' => 'miraheze-label-managewiki-article-path',
			'type' => 'select',
			'options-messages' => [
				'miraheze-label-managewiki-article-path-wiki' => '/wiki/$1',
				'miraheze-label-managewiki-article-path-root' => '/$1',
			],
			'default' => $setList['wgArticlePath'] ?? '/wiki/$1',
			'disabled' => !$context->getAuthority()->isAllowed( 'managewiki-restricted' ),
			'cssclass' => 'ext-managewiki-infuse',
			'section' => 'main',
		];

		$formDescriptor['mainpage-is-domain-root'] = [
			'label-message' => 'miraheze-label-managewiki-mainpage-is-domain-root',
			'type' => 'check',
			'default' => $setList['wgMainPageIsDomainRoot'] ?? self::mainPageRootDefault( $dbname ),
			'disabled' => !$context->getAuthority()->isAllowed( 'managewiki-restricted' ),
			'cssclass' => 'ext-managewiki-infuse',
			'section' => 'main',
		];

		$formDescriptor['mediawiki-version'] = [
			'label-message' => 'miraheze-label-managewiki-mediawiki-version',
			'type' => 'select',
			'options' => array_combine( $versions, $versions ),
			'default' => $mwVersion,
			'disabled' => !$context->getAuthority()->isAllowed( 'managewiki-restricted' ),
			'cssclass' => 'ext-managewiki-infuse',
			'section' => 'main',
		];
	}

	/**
	 * @param IContextSource $context
	 * @param ModuleFactory $moduleFactory
	 * @param string $dbname
	 * @param array $formData
	 * @return void
	 */
	public static function onManageWikiCoreFormSubmission(
		IContextSource $context,
		ModuleFactory $moduleFactory,
		string $dbname,
		array $formData
	): void {
		$version = self::getMediaWikiVersion( $dbname );
		$mediawikiVersion = $formData['mediawiki-version'] ?? $version;
		$mwCore = $moduleFactory->core( $dbname );
		if ( $mediawikiVersion !== $version && is_dir( self::mediaWikiDirectory() . $mediawikiVersion ) ) {
			$mwCore->setExtraFieldData(
				'mediawiki-version', $mediawikiVersion, default: $version
			);
		}

		$domain = self::getPrimaryDomain( $dbname );
		$primaryDomain = $formData['primary-domain'] ?? $domain;
		if ( $primaryDomain !== $domain ) {
			$mwCore->setExtraFieldData(
				'primary-domain', $primaryDomain, default: $domain
			);
		}

		$mwSettings = $moduleFactory->settings( $dbname );
		$articlePath = $mwSettings->list( 'wgArticlePath' ) ?? '/wiki/$1';
		if ( $formData['article-path'] !== $articlePath ) {
			$mwSettings->modify( [ 'wgArticlePath' => $formData['article-path'] ], default: '/wiki/$1' );
			$mwSettings->commit();

			$mwCore->trackChange( 'article-path', $articlePath, $formData['article-path'] );

			$server = self::getServer();
			$jobQueueGroupFactory = MediaWikiServices::getInstance()->getJobQueueGroupFactory();
			$jobQueueGroupFactory->makeJobQueueGroup( $dbname )->push(
				new CdnPurgeJob( [
					'urls' => [
						$server . '/wiki/',
						$server . '/wiki',
						$server . '/',
						$server,
					],
				] )
			);
		}

		$rootDefault = self::mainPageRootDefault( $dbname );
		$mainPageIsDomainRoot = $mwSettings->list( 'wgMainPageIsDomainRoot' ) ?? $rootDefault;
		if ( $formData['mainpage-is-domain-root'] !== $mainPageIsDomainRoot ) {
			$mwSettings->modify( [ 'wgMainPageIsDomainRoot' => $formData['mainpage-is-domain-root'] ], default: $rootDefault );
			$mwSettings->commit();

			$mwCore->trackChange( 'mainpage-is-domain-root',
				$mainPageIsDomainRoot,
				$formData['mainpage-is-domain-root']
			);
		}
	}

	public static function onSpecialPage_initList( array &$pages ): void {
		if ( !isset( $pages['CreateNewWiki'] ) ) {
			return;
		}

		foreach ( [ 'CreateWiki', 'RequestWiki' ] as $name ) {
			$pages[$name] = static fn () => new class( $name ) extends RedirectSpecialPage {
				public function getRedirect( $subpage ) {
					return self::getTitleFor( 'CreateNewWiki' );
				}
			};
		}
	}

	public static function onMediaWikiServices() {
		if ( isset( $GLOBALS['globals'] ) ) {
			foreach ( $GLOBALS['globals'] as $global => $value ) {
				if ( !isset( $GLOBALS['wgConf']->settings["+$global"] ) &&
					$global !== 'wgManageWikiPermissionsAdditionalRights'
				) {
					$GLOBALS[$global] = $value;
				}
			}

			// Don't need a global here
			unset( $GLOBALS['globals'] );
		}
	}
}
