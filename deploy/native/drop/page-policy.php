<?php
declare( strict_types=1 );

require rtrim( getenv( 'MW_INSTALL_PATH' ) ?: '/var/www/mediawiki', '/' ) . '/maintenance/Maintenance.php';

class ExportPagePolicy extends MediaWiki\Maintenance\Maintenance {
    public function execute() {
        $services = $this->getServiceContainer();
        $db = $services->getConnectionProvider()->getReplicaDatabase( 'virtual-createwiki' );
        $cache = $services->getLocalisationCache();
        $sites = [];
        $languageCodes = [ 'en' => true ];
        $rows = $db->newSelectQueryBuilder()
            ->select( [ 'wiki_dbname', 'wiki_url', 'wiki_language',
                'lang' => "JSON_UNQUOTE(JSON_EXTRACT(s_settings, '$.wgLanguageCode'))" ] )
            ->from( 'cw_wikis' )
            ->leftJoin( 'mw_settings', null, 's_dbname = wiki_dbname' )
            ->where( [ 'wiki_deleted' => 0 ] )->caller( __METHOD__ )->fetchResultSet();
        foreach ( $rows as $row ) {
            $code = strtolower( $row->lang ?: ( $row->wiki_language ?: 'en' ) );
            $host = parse_url( $row->wiki_url ?: '', PHP_URL_HOST )
                ?: preg_replace( '/wiki$/', '', $row->wiki_dbname ) . '.nozomi.wiki';
            $languageCodes[$code] = true;
            $sites[$row->wiki_dbname] = [ strtolower( $host ), $code, [] ];
        }
        $ids = [ NS_SPECIAL, NS_USER, NS_USER_TALK, NS_MEDIAWIKI ];
        $namespaces = $db->newSelectQueryBuilder()
            ->select( [ 'ns_dbname', 'ns_namespace_id', 'ns_namespace_name', 'ns_aliases' ] )
            ->from( 'mw_namespaces' )->where( [ 'ns_namespace_id' => $ids ] )
            ->caller( __METHOD__ )->fetchResultSet();
        foreach ( $namespaces as $row ) {
            if ( !isset( $sites[$row->ns_dbname] ) ) {
                continue;
            }
            $aliases = json_decode( $row->ns_aliases, true ) ?: [];
            foreach ( [ $row->ns_namespace_name, ...$aliases ] as $alias ) {
                if ( is_string( $alias ) && $alias !== '' ) {
                    $sites[$row->ns_dbname][2][$alias] = (int)$row->ns_namespace_id;
                }
            }
        }
        $languages = [];
        foreach ( array_keys( $languageCodes ) as $code ) {
            $names = [];
            foreach ( $cache->getItem( $code, 'namespaceNames' ) as $id => $name ) {
                if ( in_array( $id, $ids, true ) ) {
                    $names[$name] = $id;
                }
            }
            foreach ( (array)$cache->getItem( $code, 'namespaceAliases' ) as $name => $id ) {
                if ( in_array( $id, $ids, true ) ) {
                    $names[$name] = $id;
                }
            }
            foreach ( (array)$cache->getItem( $code, 'namespaceGenderAliases' ) as $id => $aliases ) {
                if ( in_array( $id, $ids, true ) ) {
                    foreach ( $aliases as $name ) {
                        $names[$name] = $id;
                    }
                }
            }
            $special = array_intersect_key(
                $cache->getItem( $code, 'specialPageAliases' ),
                array_flip( [ 'Userlogin', 'CreateAccount', 'Recentchanges', 'Recentchangeslinked',
                    'CentralLogin', 'CentralAutoLogin', 'DiscordCallback', 'OAuth', 'OAuthAuthorize' ] )
            );
            $languages[$code] = [ $names, $special ];
        }
        if ( !$sites || !$languages['en'][0] ) {
            throw new RuntimeException( 'Empty page policy' );
        }
        $json = json_encode( [ 'sites' => array_values( $sites ), 'languages' => $languages ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE );
        $path = '/var/lib/cloudwiki-page-policy/pages.json';
        if ( !is_file( $path ) || file_get_contents( $path ) !== $json ) {
            $tmp = tempnam( dirname( $path ), '.pages-' );
            if ( file_put_contents( $tmp, $json ) !== strlen( $json ) || !chmod( $tmp, 0644 )
                || !rename( $tmp, $path )
            ) {
                throw new RuntimeException( 'Cannot publish page policy' );
            }
        }
        $this->output( count( $sites ) . ' wikis, ' . count( $languages ) . " languages\n" );
    }
}
return ExportPagePolicy::class;
