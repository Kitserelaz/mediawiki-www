<?php
require '/var/www/mediawiki/maintenance/Maintenance.php';

use MediaWiki\Api\ApiMain;
use MediaWiki\Context\RequestContext;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Request\FauxRequest;
use MediaWiki\TimedMediaHandler\TimedText\VttReader;

class TestWikiExtensions extends Maintenance {
    private const SUCCESS = 'Test Wiki extension smoke check passed';

    public function __construct() {
        parent::__construct();
        $this->addOption( 'extension', 'ManageWiki key to test', false, true, false, true );
        $this->addOption( 'install-tables', 'Apply the ManageWiki SQL steps on the disposable test wiki' );
        $this->addOption( 'check', 'Component names to verify in a child process', false, true );
        $this->addOption( 'expect-absent', 'A component that must stay unloaded', false, true );
    }

    public function execute() {
        if ( !getenv( 'MW_DOCKER' ) || getenv( 'MW_ENV' ) !== 'development' ||
            getenv( 'MW_TESTWIKI_EXTENSION_SUITE' ) !== '1' || $this->getConfig()->get( 'DBname' ) !== 'testwiki'
        ) {
            $this->fatalError( 'This suite requires a disposable Compose development Test Wiki.' );
        }
        if ( $this->hasOption( 'check' ) ) {
            $this->checkLoaded(
                json_decode( $this->getOption( 'check' ), true, 512, JSON_THROW_ON_ERROR ),
                $this->getOption( 'expect-absent' )
            );
            return;
        }

        global $wgManageWikiExtensions;
        $disabled = MirahezeFunctions::$disabledExtensions;
        $catalogue = array_filter( $wgManageWikiExtensions, static fn ( array $entry ): bool =>
            ( $entry['section'] ?? '' ) !== 'skins'
        );
        // Keep skins in the dependency index, even though they are not extension cases.
        $keys = array_combine( array_column( $wgManageWikiExtensions, 'name' ), array_keys( $wgManageWikiExtensions ) );
        $cacheDir = MW_INSTALL_PATH . '/cw_cache';
        $index = require "$cacheDir/extension-list.php";
        $path = "$cacheDir/testwiki.php";
        $original = file_get_contents( $path );
        $baseline = MirahezeFunctions::getCacheArray();
        if ( $original === false || !isset( $baseline['extensions'] ) ) {
            $this->fatalError( 'Test Wiki has no initialized ManageWiki cache.' );
        }

        $selected = array_unique( $this->getOption( 'extension', [] ) ?: array_keys( $catalogue ) );
        $unknown = array_diff( $selected, array_keys( $catalogue ) );
        if ( $unknown ) {
            $this->fatalError( 'Unknown ManageWiki extension keys: ' . implode( ', ', $unknown ) );
        }

        $passed = $failed = $skipped = 0;
        try {
            foreach ( $selected as $key ) {
                if ( isset( $disabled[$key] ) ) {
                    $this->output( "SKIP $key: $disabled[$key]\n" );
                    $skipped++;
                    continue;
                }
                try {
                    $names = $this->resolve( $key, [], $index, $keys, $baseline['extensions'] );
                    $this->checkInstaller( $key, $catalogue[$key] );
                    $cache = $baseline;
                    // Use the same extension list consumed by the farm loader. Start
                    // every case from the baseline, including when the previous boot failed.
                    $cache['extensions'] = array_values( array_unique( array_merge( $baseline['extensions'], $names ) ) );
                    $this->writeCache( $path, '<?php return ' . var_export( $cache, true ) . ';' );
                    $this->runCase( $names );
                    $this->output( "PASS $key (" . implode( ', ', $names ) . ")\n" );
                    $passed++;
                } catch ( RuntimeException | JsonException $error ) {
                    $this->error( "FAIL $key: " . $error->getMessage() );
                    $failed++;
                }
            }
            if ( array_intersect( $selected, [ 'editcount', 'editcountneue' ] ) ) {
                $cache = $baseline;
                $cache['extensions'] = array_merge( $baseline['extensions'], [ 'Editcount', 'EditCountNeue' ] );
                $this->writeCache( $path, '<?php return ' . var_export( $cache, true ) . ';' );
                $this->runCase( [ 'Editcount' ], 'EditCountNeue' );
                $this->output( "PASS existing wikis with both EditCount variants\n" );
            }
        } finally {
            $this->writeCache( $path, $original );
        }
        $this->output( "$passed passed, $failed failed, $skipped disabled\n" );
        if ( $failed ) {
            $this->fatalError( 'Test Wiki extension suite failed.' );
        }
    }

    private function resolve( string $key, array $selected, array $index, array $keys, array $baseline ): array {
        global $wgManageWikiExtensions;
        $entry = $wgManageWikiExtensions[$key] ?? null;
        if ( !$entry || isset( MirahezeFunctions::$disabledExtensions[$key] ) ) {
            throw new RuntimeException( "Dependency $key is unavailable or disabled" );
        }
        if ( isset( $selected[$key] ) ) {
            return $selected;
        }
        foreach ( array_keys( $selected ) as $other ) {
            if ( ( $entry['conflicts'] ?? false ) === $other || ( $wgManageWikiExtensions[$other]['conflicts'] ?? false ) === $key ) {
                throw new RuntimeException( "$key conflicts with $other" );
            }
        }
        $name = $entry['name'];
        $selected[$key] = $name;
        $requires = $entry['requires']['extensions'] ?? [];
        if ( isset( $index[$name] ) ) {
            $manifest = json_decode( file_get_contents( $index[$name] ), true, 512, JSON_THROW_ON_ERROR );
            foreach ( [ 'extensions', 'skins' ] as $type ) {
                foreach ( array_keys( $manifest['requires'][$type] ?? [] ) as $dependency ) {
                    // The core registry checks non-ManageWiki dependencies and all version constraints.
                    if ( isset( $keys[$dependency] ) ) {
                        $requires[] = $keys[$dependency];
                    }
                }
            }
        }
        foreach ( $requires as $requirement ) {
            $alternatives = (array)$requirement;
            // Prefer an alternative already selected or enabled by default.
            usort( $alternatives, static fn ( string $a, string $b ): int =>
                ((int)( isset( $selected[$b] ) || in_array( $wgManageWikiExtensions[$b]['name'] ?? '', $baseline, true ) )) <=>
                ((int)( isset( $selected[$a] ) || in_array( $wgManageWikiExtensions[$a]['name'] ?? '', $baseline, true ) ))
            );
            $errors = [];
            foreach ( $alternatives as $dependency ) {
                try {
                    $selected = $this->resolve( $dependency, $selected, $index, $keys, $baseline );
                    continue 2;
                } catch ( RuntimeException $error ) {
                    $errors[] = $error->getMessage();
                }
            }
            throw new RuntimeException( "$name requires " . implode( ' or ', $alternatives ) .
                ': ' . implode( '; ', $errors ) );
        }
        // Queue providers before the component that uses them.
        unset( $selected[$key] );
        $selected[$key] = $name;
        return $selected;
    }

    private function checkInstaller( string $key, array $entry ): void {
        foreach ( [ 'install', 'remove' ] as $action ) {
            foreach ( array_keys( $entry[$action]['mwscript'] ?? [] ) as $script ) {
                if ( str_ends_with( $script, '.php' ) && !is_file( $script ) ) {
                    throw new RuntimeException( "Missing maintenance script for $key: $script" );
                }
            }
        }
        $sql = $entry['install']['sql'] ?? [];
        foreach ( $sql as $table => $definition ) {
            $paths = is_array( $definition )
                ? [ $definition['patch'] ?? null, ...array_values( $definition['indexes'] ?? [] ) ]
                : [ $definition ];
            foreach ( array_filter( $paths ) as $path ) {
                $file = str_starts_with( $path, '/' ) ? $path : MW_INSTALL_PATH . '/' . $path;
                if ( !is_file( $file ) || !is_readable( $file ) ) {
                    throw new RuntimeException( "Missing SQL for $key.$table: $file" );
                }
            }
        }
        if ( !$sql || !$this->hasOption( 'install-tables' ) ) {
            return;
        }

        // Run only the SQL action. Enabling every component together would
        // persist conflicting settings and queue unrelated maintenance jobs.
        $services = $this->getServiceContainer();
        $installer = $services->get( 'ManageWikiInstallerFactory' )->getInstaller( 'testwiki' );
        if ( !$installer->execute( [ 'sql' => $sql ], true ) ) {
            throw new RuntimeException( "ManageWiki could not install tables for $key" );
        }
        $db = $services->getConnectionProvider()->getPrimaryDatabase();
        foreach ( array_keys( $sql ) as $table ) {
            if ( !$db->tableExists( $table, __METHOD__ ) ) {
                throw new RuntimeException( "ManageWiki did not create $key.$table" );
            }
        }
    }

    private function runCase( array $names, ?string $absent = null ): void {
        $output = tmpfile();
        if ( $output === false ) {
            throw new RuntimeException( 'Could not create a log for the child process' );
        }
        $env = getenv();
        // Search is globally loaded when its profile is active. Keep it out
        // of unrelated cases, including the mutually exclusive TitleKey case.
        $env['MW_SEARCH'] = isset( $names['cirrussearch'] ) ? '1' : '0';
        $command = [
            'timeout', '--kill-after=5s', '90s', PHP_BINARY, '-d', 'opcache.enable_cli=0',
            MW_INSTALL_PATH . '/maintenance/run.php', __FILE__, '--wiki=testwiki',
            '--check=' . json_encode( array_values( $names ), JSON_THROW_ON_ERROR ),
        ];
        if ( $absent !== null ) {
            $command[] = '--expect-absent=' . $absent;
        }
        $process = proc_open(
            $command,
            [ STDIN, $output, $output ],
            $pipes,
            MW_INSTALL_PATH,
            $env
        );
        if ( !is_resource( $process ) ) {
            fclose( $output );
            throw new RuntimeException( 'Could not start the MediaWiki child process' );
        }
        $status = proc_close( $process );
        rewind( $output );
        $log = stream_get_contents( $output );
        fclose( $output );
        if ( $status !== 0 || !in_array( self::SUCCESS, explode( "\n", $log ), true ) ) {
            throw new RuntimeException( "MediaWiki smoke check exited $status\n" . trim( $log ) );
        }
    }

    private function checkLoaded( array $names, ?string $absent ): void {
        $registered = ExtensionRegistry::getInstance()->getAllThings();
        foreach ( $GLOBALS['wgExtensionCredits'] ?? [] as $credits ) {
            foreach ( $credits as $credit ) {
                $registered[$credit['name']] ??= $credit;
            }
        }
        $missing = array_diff( $names, array_keys( $registered ) );
        if ( $missing ) {
            $this->fatalError( 'Missing registered components: ' . implode( ', ', $missing ) );
        }
        if ( $absent !== null && isset( $registered[$absent] ) ) {
            $this->fatalError( 'Unexpected registered component: ' . $absent );
        }
        if ( in_array( 'TimedMediaHandler', $names, true ) ) {
            $reader = new VttReader();
            $reader->read( "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nTest subtitle\n" );
            $cues = $reader->getCues();
            if ( $reader->getErrors() || count( $cues ) !== 1 ||
                $cues[0]->start !== 1.0 || $cues[0]->end !== 2.0 ||
                !str_contains( $reader->toVtt(), 'Test subtitle' )
            ) {
                $this->fatalError( 'TimedMediaHandler could not round-trip a WebVTT cue.' );
            }
        }
        if ( in_array( 'Phonos', $names, true ) && str_ends_with( $this->getConfig()->get( 'UploadPath' ), '/img_auth.php' ) ) {
            $services = $this->getServiceContainer();
            $uri = $this->getConfig()->get( 'ImgAuthUrlPathMap' )['/phonos-render/'] ?? null;
            $backend = $uri ? $services->getFileBackendGroup()->backendFromPath( $uri ) : null;
            if ( !$backend || $backend->getName() !== $this->getConfig()->get( 'PhonosFileBackend' ) ||
                $uri !== $backend->getRootStoragePath() . '/phonos-render/'
            ) {
                $this->fatalError( 'Phonos playback must use the same authenticated backend as synthesis.' );
            }
        }

        $context = new RequestContext();
        $context->setRequest( new FauxRequest( [
            'action' => 'query', 'meta' => 'siteinfo', 'siprop' => 'general',
        ] ) );
        $api = new ApiMain( $context );
        $api->execute();
        $site = $api->getResult()->getResultData( [ 'query', 'general' ] );
        if ( ( $site['wikiid'] ?? null ) !== 'testwiki' ) {
            $this->fatalError( 'Test Wiki siteinfo did not return the expected wiki ID.' );
        }
        $this->output( self::SUCCESS . "\n" );
    }

    private function writeCache( string $path, string $content ): void {
        if ( file_put_contents( $path, $content ) !== strlen( $content ) ) {
            throw new RuntimeException( 'Could not update the disposable Test Wiki cache' );
        }
    }
}

return TestWikiExtensions::class;
