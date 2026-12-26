<?php
require '/var/www/mediawiki/maintenance/Maintenance.php';

use MediaWiki\Api\ApiMain;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\RequestContext;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\DataMaps\Migration\Fandom\FandomMapContentHandler;
use MediaWiki\Extension\DataMaps\Migration\ForeignMapContent;
use MediaWiki\Extension\Phonos\Engine\AudioParams;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\Page\WikiPage;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Storage\PageUpdater;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWiki\WikiMap\WikiMap;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx as XlsxReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use SMW\DataItems\Property;
use SMW\DataItems\WikiPage as SemanticPage;
use SMW\StoreFactory;

/** Exercise real writes and deferred updates in the disposable development farm only. */
class ExtensionRepairs extends Maintenance {
    private User $admin;
    private string $name;

    public function execute() {
        if ( !getenv( 'MW_DOCKER' ) || getenv( 'MW_ENV' ) !== 'development' ||
            getenv( 'MW_TESTWIKI_EXTENSION_SUITE' ) !== '1' || $this->getConfig()->get( 'DBname' ) !== 'testwiki'
        ) {
            throw new RuntimeException( 'Requires a disposable development testwiki.' );
        }
        $services = $this->getServiceContainer();
        $this->name = 'Extension test ' . bin2hex( random_bytes( 5 ) );
        $this->admin = $services->getUserFactory()->newFromName( getenv( 'ADMIN_USER' ) ?: 'Admin' );
        $this->check( $this->admin->getId() > 0, 'Local admin missing' );
        $context = RequestContext::getMain();
        $context->setUser( $this->admin );
        $context->setTitle( Title::newFromText( $this->name ) );
        $registry = ExtensionRegistry::getInstance();
        $this->check( !$registry->isLoaded( 'Score' ) && !isset( $GLOBALS['wgManageWikiExtensions']['score'] ),
            'Score is still offered or registered' );
        if ( $registry->isLoaded( 'CommentStreams' ) ) {
            $this->comments();
            return;
        }
        if ( $registry->isLoaded( 'SimpleBlogPage' ) ) {
            $this->indexes();
            $this->mapsAndSheets();
            return;
        }
        if ( $registry->isLoaded( 'SemanticMediaWiki' ) ) {
            $this->semanticLink();
            return;
        }
        $this->requestImport();
        $this->tiles();
        $this->parsers();
        $this->video();
        $this->phonos();
        $this->moderation();
    }

    private function check( bool $condition, string $message ): void {
        if ( !$condition ) {
            throw new RuntimeException( $message );
        }
    }

    private function flush(): void {
        DeferredUpdates::doUpdates();
        $this->getServiceContainer()->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
    }

    private function save( string $title, string $text ): WikiPage {
        $page = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( Title::newFromText( $title ) );
        $update = $page->newPageUpdater( $this->admin );
        $update->setContent( 'main', new WikitextContent( $text ) );
        $update->saveRevision( CommentStoreComment::newUnsavedComment( 'Test Wiki fixture' ) );
        $this->check( $update->wasSuccessful(), "Failed to save $title" );
        $this->flush();
        return $page;
    }

    private function requestImport(): void {
        $services = $this->getServiceContainer();
        foreach ( [ 'RequestImport', 'RequestImportQueue' ] as $name ) {
            $this->check( (bool)$services->getSpecialPageFactory()->getPage( $name ), "Special:$name missing" );
        }
        $db = $services->getConnectionProvider()->getPrimaryDatabase( 'virtual-requestimport' );
        $db->newSelectQueryBuilder()
            ->select( [
                'request_stage', 'request_history', 'request_requirements', 'request_skipped', 'request_type',
                'request_linked_id', 'request_file_count', 'request_file_size', 'request_overwrite', 'request_skip_dupes',
            ] )
            ->from( 'import_requests' )->limit( 1 )->caller( __METHOD__ )->fetchRow();
        $db->newSelectQueryBuilder()->select( [ 'request_id', 'request_handler_actor' ] )
            ->from( 'import_request_handlers' )->limit( 1 )->caller( __METHOD__ )->fetchRow();

        $storage = $services->get( 'RequestImport.Storage' );
        $backend = $storage->getBackend();
        $key = bin2hex( random_bytes( 12 ) ) . '.xml';
        $dest = $storage->getPath( $key );
        $archive = $storage->getArchivePath( $key );
        $tmp = tempnam( sys_get_temp_dir(), 'request-import-' );
        try {
            foreach ( [ 'first', 'second' ] as $text ) {
                file_put_contents( $tmp, $text );
                $status = $storage->publishLocalFile( $tmp, $dest, $archive );
                $this->check( $status->isOK(), 'Could not store the private import fixture' );
            }
            $this->check( $backend->getFileContents( [ 'src' => $dest ] ) === 'second', 'Incorrect import file' );
            $this->check( $backend->getFileContents( [ 'src' => $archive ] ) === 'first', 'Incorrect archive' );
        } finally {
            unlink( $tmp );
            foreach ( [ $dest, $archive ] as $path ) {
                $backend->delete( [ 'src' => $path, 'ignoreMissingSource' => true ] );
            }
        }
        $this->output( "PASS RequestImport pages, shared schema and private file replacement with archival\n" );
    }

    private function tiles(): void {
        $db = $this->getServiceContainer()->getConnectionProvider()->getPrimaryDatabase();
        $mod = bin2hex( random_bytes( 4 ) );
        $db->newInsertQueryBuilder()->insertInto( 'ext_tilesheet_images' )
            ->row( [ $db->addIdentifierQuotes( 'mod' ) => $mod, 'sizes' => '32' ] )->caller( __METHOD__ )->execute();
        $db->newInsertQueryBuilder()->insertInto( 'ext_tilesheet_items' )->row( [
            'item_name' => $this->name, 'mod_name' => $mod, 'x' => 0, 'y' => 0, 'z' => 0,
        ] )->caller( __METHOD__ )->execute();
        $id = (int)$db->insertId();
        $icon = '{{#icon:item=' . $this->name . '|mod=' . $mod . '|size=32}}';
        $page = $this->save( $this->name, $icon . $icon );
        $links = static fn () => $db->newSelectQueryBuilder()->select( 'tl_to' )
            ->from( 'ext_tilesheet_tilelinks' )->where( [ 'tl_from' => $page->getId() ] )
            ->caller( __METHOD__ )->fetchFieldValues();
        $this->check( array_map( 'intval', $links() ) === [ $id ], 'Repeated tile links must be deduplicated' );
        $this->save( $this->name . '/Plain', 'No tile' );
        $this->check( count( $links() ) === 1, 'An unrelated page removed the tile link' );
        $this->save( $this->name, 'No tiles left.' );
        $this->check( $links() === [], 'Removing a tile must clear the old link' );
        $this->output( "PASS Tilesheets and OreDict link updates\n" );
    }

    private function parsers(): void {
        $services = $this->getServiceContainer();
        $title = Title::newFromText( $this->name );
        $child = $this->name . '/Child';
        $this->save( $this->name . '/Parent', '{{#createpageifnotex:' . $child . '|Created automatically}}' );
        $rev = $services->getRevisionLookup()->getRevisionByTitle( Title::newFromText( $child ) );
        $this->check( $rev?->getContent( 'main' )->getText() === 'Created automatically', 'AutoCreatePage failed' );
        $template = 'Template:' . $this->name;
        $this->save( $template, '<noinclude>Hidden</noinclude><includeonly>Included</includeonly>' );
        $this->check( Preloader::sourceText( $template ) === 'Included' &&
            Preloader::sourceText( 'Bad[title' ) === false, 'Preloader failed' );
        $markup = [
            '{{#linkcard:Main Page|title=Test|perrow=0}}' => 'ext-linkcards-card',
            '<spotify>playlist/test</spotify>' => 'open.spotify.com/embed/playlist/test',
            "{{#tree:class=test|\n* Node\n** Leaf\n}}" => 'fancytree',
        ];
        foreach ( $markup as $source => $expected ) {
            $html = $services->getParser()->parse( $source, $title, ParserOptions::newFromUser( $this->admin ) )
                ->getContentHolderText();
            $this->check( str_contains( $html, $expected ), 'Parser output missing ' . $expected );
        }
        $this->output( "PASS AutoCreatePage, Preloader, LinkCards, EmbedSpotify and TreeAndMenu\n" );
    }

    private function video(): void {
        $context = RequestContext::getMain();
        $category = $this->save( 'Category:' . $this->name, 'Video category' );
        $video = Video::newFromName( $this->name, $context );
        $video->addVideo( 'https://www.youtube.com/watch?v=00000000000', 'youtube', $this->name );
        $this->flush();
        $html = ( new CategoryWithVideoViewer( $category, $context ) )->getHTML();
        $this->check( str_contains( $html, 'mw-category-videos' ) && str_contains( $html, '00000000000' ),
            'Video gallery did not return the categorized video' );
        $services = $this->getServiceContainer();
        $query = $services->getSpecialPageFactory()->getPage( 'UnusedVideos' )->getQueryInfo();
        $unused = static fn () => $services->getConnectionProvider()->getPrimaryDatabase()
            ->newSelectQueryBuilder()->queryInfo( $query )->where( [ 'video_name' => $video->getName() ] )
            ->caller( __METHOD__ )->fetchRow();
        $this->save( $this->name . '/Link', '[[' . $this->name . ']]' );
        $this->check( (bool)$unused(), 'A same-name article link hid an unused video' );
        $this->save( $this->name . '/Link', '[[:' . $video->getTitle()->getPrefixedText() . ']]' );
        $this->check( !$unused(), 'A linked video was still listed as unused' );
        $this->output( "PASS Video creation and category gallery\n" );
    }

    private function phonos(): void {
        $engine = $this->getServiceContainer()->getService( 'Phonos.Engine' );
        $this->check( in_array( 'en', $engine->getSupportedLanguages(), true ), 'Phonos language lookup failed' );
        $params = new AudioParams( 'tɛst', 'test', 'en' );
        $audio = $engine->getAudioData( $params );
        $this->check( strlen( $audio ) > 1000 && $engine->getPersistedAudio( $params ) === $audio,
            'Failed to produce and retrieve the Phonos clip' );
        $this->output( "PASS Phonos speech generation and cache\n" );
    }

    private function indexes(): void {
        $services = $this->getServiceContainer();
        $db = $services->getConnectionProvider()->getPrimaryDatabase();
        foreach ( [ 'simpleblogpage', 'standarddialogs' ] as $key ) {
            $tables = $GLOBALS['wgManageWikiExtensions'][$key]['install']['sql'];
            $this->check( count( $tables ) === 3, "Missing index definitions for $key" );
            foreach ( $tables as $table => $source ) {
                $this->check( is_file( $source ) && $db->tableExists( $table ), "Missing index $table" );
            }
        }
        $page = $this->save( $this->name . '/Test', 'Test page for title indexing' );
        $row = $db->newSelectQueryBuilder()->select( [ 'mti_db_key', 'mti_leaf_title', 'mti_content_model' ] )
            ->from( 'mws_title_index' )
            ->where( [ 'mti_page_id' => $page->getId(), 'mti_wiki_id' => WikiMap::getCurrentWikiId() ] )
            ->caller( __METHOD__ )->fetchRow();
        $this->check( $row && $row->mti_db_key === $page->getTitle()->getDBkey() &&
            $row->mti_leaf_title === 'test' && $row->mti_content_model === 'wikitext', 'Title was not indexed' );
        $this->output( "PASS SimpleBlogPage and StandardDialogs title indexing\n" );
    }

    private function mapsAndSheets(): void {
        $map = ( new FandomMapContentHandler() )->makeEmptyContent();
        $this->check( $map instanceof ForeignMapContent && $map->getModel() === 'interactivemap',
            'DataMaps foreign content model did not load' );
        $sheet = new Spreadsheet();
        $sheet->getActiveSheet()->setCellValue( 'A1', $this->name );
        $file = tempnam( sys_get_temp_dir(), 'data-transfer-' );
        try {
            ( new XlsxWriter( $sheet ) )->save( $file );
            $result = ( new XlsxReader() )->load( $file );
            $this->check( $result->getActiveSheet()->getCell( 'A1' )->getValue() === $this->name,
                'Data Transfer spreadsheet readback failed' );
        } finally {
            unlink( $file );
        }
        $this->output( "PASS DataMaps content and Data Transfer spreadsheet round trip\n" );
    }

    private function semanticLink(): void {
        // A successful edit alone doesn't tell us whether Parsoid indexed the annotation.
        $target = Title::newFromText( $this->name . ' target' );
        $source = $this->save( $this->name, '[[Test fixture link::' . $target->getText() . ']]' );
        $values = StoreFactory::getStore()->getPropertyValues(
            SemanticPage::newFromTitle( $source->getTitle() ),
            Property::newFromUserLabel( 'Test fixture link' )
        );
        $this->check( count( $values ) === 1 && SemanticPage::newFromTitle( $target )->equals( reset( $values ) ),
            'Semantic MediaWiki did not store the annotated page link' );
        $this->output( "PASS Semantic MediaWiki link annotation and store lookup\n" );
    }

    private function comments(): void {
        $services = $this->getServiceContainer();
        $page = $this->save( $this->name, 'Comment target' );
        $scope = $services->getPermissionManager()->addTemporaryUserRights( $this->admin, [ 'cs-comment' ] );
        $ctx = RequestContext::getMain();
        $req = new FauxRequest( [
            'action' => 'cspostcomment', 'commenttitle' => 'Test comment', 'associatedid' => $page->getId(),
            'wikitext' => 'Test body.',
        ], true );
        $ctx->setRequest( $req );
        $req->setVal( 'token', $this->admin->getEditToken() );
        $api = new ApiMain( $ctx, true );
        $api->execute();
        $id = (int)$api->getResult()->getResultData( [ 'cspostcomment' ] );
        $this->flush();
        $store = $services->getService( 'CommentStreamsStore' );
        $this->check( $id > 0 && $store->getComment( $id )?->getTitle() === 'Test comment' &&
            count( $store->getAssociatedComments( $page ) ) === 1, 'Could not read back the new comment' );
        $this->output( "PASS CommentStreams API post and associated comment lookup\n" );
    }

    private function moderation(): void {
        $services = $this->getServiceContainer();
        $user = User::newSystemUser( 'Extension test user ' . bin2hex( random_bytes( 4 ) ) );
        $this->check( $user && !$user->isAllowed( 'skip-moderation' ), 'Expected an unprivileged editor' );
        $page = $this->save( $this->name . '/Import', 'Imported revision' );
        $db = $services->getConnectionProvider()->getPrimaryDatabase();
        $queued = static fn () => $db->newSelectQueryBuilder()->select( 'mod_id' )->from( 'moderation' )
            ->where( [ 'mod_title' => $page->getTitle()->getDBkey() ] )->caller( __METHOD__ )->fetchField();
        $summary = CommentStoreComment::newUnsavedComment( 'Import summary' );
        $dummy = $page->newPageUpdater( $user )->setCause( PageUpdater::CAUSE_IMPORT )
            ->saveDummyRevision( $summary, EDIT_SILENT | EDIT_MINOR );
        $this->flush();
        $this->check( $dummy->getId() && !$queued(), 'ImportReporter dummy revision was moderated' );
        $update = $page->newPageUpdater( $user );
        $update->setContent( 'main', new WikitextContent( 'A genuine change' ) );
        $rev = $update->saveRevision( $summary, EDIT_UPDATE | EDIT_INTERNAL | EDIT_IMPLICIT | EDIT_SILENT | EDIT_MINOR );
        $this->flush();
        $this->check( !$rev && $queued(), 'A real edit escaped Moderation with the same flags' );
        $this->output( "PASS import summary saved and content-changing edit queued\n" );
    }
}
return ExtensionRepairs::class;
