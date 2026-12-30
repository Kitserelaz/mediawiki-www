<?php
declare( strict_types=1 );

namespace WikiOasis\WikiOasisMagic;

use ManualLogEntry;
use MediaWiki\Html\Html;
use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use Wikimedia\IPUtils;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * Privacy-preserving CheckUser view showing only keyed HMAC-SHA256 hashes of
 * IP addresses, IPv4 /24 subnets, IPv6 /64 and /48 subnets, and User-Agents.
 * No plaintext IP addresses or raw IPv6 subnets are ever rendered.
 */
class SpecialCheckUserHashed extends SpecialPage {
    private const KEY_FILE = '/etc/cloudwiki/secrets/cu-hash-key';
    private const MAX_RESULTS = 200;

    public function __construct(
        private readonly IConnectionProvider $connectionProvider
    ) {
        parent::__construct( 'CheckUserHashed' );
    }

    public function getRestriction(): string {
        return 'checkuser-hashed';
    }

    public function isListed(): bool {
        return true;
    }

    protected function getGroupName(): string {
        return 'users';
    }

    public function execute( $subPage ): void {
        $this->setHeaders();
        $this->checkPermissions();
        $this->outputHeader();

        $out = $this->getOutput();
        $request = $this->getRequest();

        $targetInput = trim( (string)$request->getVal( 'target', $subPage ?? '' ) );
        $reason = trim( (string)$request->getVal( 'reason', '' ) );

        $form = HTMLForm::factory( 'ooui', [
            'target' => [
                'type' => 'text',
                'name' => 'target',
                'label-message' => 'checkuserhashed-target',
                'default' => $targetInput,
                'required' => true,
            ],
            'reason' => [
                'type' => 'text',
                'name' => 'reason',
                'label-message' => 'checkuserhashed-reason',
                'default' => $reason,
                'required' => true,
            ],
        ], $this->getContext() );
        $form->setMethod( 'post' )
            ->setSubmitTextMsg( 'checkuserhashed-submit' )
            ->prepareForm()
            ->displayForm( false );

        if ( !$request->wasPosted() ) {
            return;
        }
        if ( $targetInput === '' || $reason === '' ) {
            $out->addHTML( Html::errorBox( $this->msg( 'checkuserhashed-missing-fields' )->text() ) );
            return;
        }

        $dbr = $this->connectionProvider->getReplicaDatabase();
        if ( !$dbr->tableExists( 'cu_changes', __METHOD__ ) ) {
            $out->addHTML( Html::errorBox( $this->msg( 'checkuserhashed-no-table' )->text() ) );
            return;
        }

        $key = $this->loadHmacKey();
        if ( $key === '' ) {
            $out->addHTML( Html::errorBox( $this->msg( 'checkuserhashed-no-key' )->text() ) );
            return;
        }

        $userName = str_replace( '_', ' ', $targetInput );
        $targetTitle = Title::makeTitleSafe( NS_USER, $userName );
        if ( !$targetTitle ) {
            $out->addHTML( Html::errorBox( $this->msg( 'checkuserhashed-invalid-target' )->text() ) );
            return;
        }

        // Record audit entry without ever logging raw IPs.
        $logEntry = new ManualLogEntry( 'checkuser-hashed', 'check' );
        $logEntry->setPerformer( $this->getUser() );
        $logEntry->setTarget( $targetTitle );
        $logEntry->setComment( $reason );
        $logId = $logEntry->insert();
        $logEntry->publish( $logId );

        $hasUaTable = $dbr->tableExists( 'cu_useragent', __METHOD__ );
        $qb = $dbr->newSelectQueryBuilder()
            ->select( [
                'cuc_timestamp',
                'cuc_namespace',
                'cuc_title',
                'cuc_ip_hex',
                'actor_name',
            ] )
            ->from( 'cu_changes' )
            ->join( 'actor', null, 'actor_id = cuc_actor' )
            ->where( [ 'actor_name' => $targetTitle->getText() ] )
            ->orderBy( 'cuc_timestamp', 'DESC' )
            ->limit( self::MAX_RESULTS )
            ->caller( __METHOD__ );
        if ( $hasUaTable ) {
            $qb->select( 'cuua_text' )
                ->leftJoin( 'cu_useragent', null, 'cuua_id = cuc_agent_id' );
        }
        $rows = iterator_to_array( $qb->fetchResultSet() );

        if ( !$rows ) {
            $out->addHTML( Html::noticeBox( $this->msg( 'checkuserhashed-no-results' )->text() ) );
            return;
        }

        $lang = $this->getLanguage();
        $html = Html::openElement( 'table', [ 'class' => 'wikitable sortable' ] )
            . Html::rawElement( 'thead', [],
                Html::rawElement( 'tr', [],
                    Html::element( 'th', [], $this->msg( 'checkuserhashed-col-time' )->text() )
                    . Html::element( 'th', [], $this->msg( 'checkuserhashed-col-user' )->text() )
                    . Html::element( 'th', [], $this->msg( 'checkuserhashed-col-page' )->text() )
                    . Html::element( 'th', [], $this->msg( 'checkuserhashed-col-ip-hash' )->text() )
                    . Html::element( 'th', [], $this->msg( 'checkuserhashed-col-subnet-hash' )->text() )
                    . Html::element( 'th', [], $this->msg( 'checkuserhashed-col-ua-hash' )->text() )
                )
            )
            . Html::openElement( 'tbody' );

        foreach ( $rows as $row ) {
            $ipHex = (string)( $row->cuc_ip_hex ?? '' );
            [ $ipHash, $subnetHash ] = $this->hashIpHex( $ipHex, $key );
            $uaRaw = $hasUaTable ? (string)( $row->cuua_text ?? '' ) : '';
            $uaHash = $uaRaw !== '' ? ( 'ua:' . $this->shortHmac( "cu-ua\n" . $uaRaw, $key ) ) : '—';
            $ts = $lang->userTimeAndDate( (string)$row->cuc_timestamp, $this->getUser() );
            $pageTitle = Title::makeTitleSafe( (int)$row->cuc_namespace, (string)$row->cuc_title );
            $pageText = $pageTitle ? $pageTitle->getPrefixedText() : (string)$row->cuc_title;

            $html .= Html::rawElement( 'tr', [],
                Html::element( 'td', [], $ts )
                . Html::element( 'td', [], (string)$row->actor_name )
                . Html::element( 'td', [], $pageText )
                . Html::rawElement( 'td', [], Html::element( 'code', [], $ipHash ) )
                . Html::rawElement( 'td', [], Html::element( 'code', [], $subnetHash ) )
                . Html::rawElement( 'td', [], Html::element( 'code', [], $uaHash ) )
            );
        }

        $html .= Html::closeElement( 'tbody' ) . Html::closeElement( 'table' );
        $out->addHTML( $html );
    }

    /** @return array{0: string, 1: string} */
    private function hashIpHex( string $ipHex, string $key ): array {
        if ( $ipHex === '' ) {
            return [ '—', '—' ];
        }
        $ip = IPUtils::formatHex( $ipHex );
        if ( !is_string( $ip ) || $ip === '' ) {
            return [ '—', '—' ];
        }
        if ( IPUtils::isIPv6( $ip ) ) {
            $r64 = IPUtils::sanitizeRange( "$ip/64" );
            $r48 = IPUtils::sanitizeRange( "$ip/48" );
            return [
                'v6/64:' . $this->shortHmac( "cu-v6-64\n" . $r64, $key ),
                'v6/48:' . $this->shortHmac( "cu-v6-48\n" . $r48, $key ),
            ];
        }
        if ( IPUtils::isIPv4( $ip ) ) {
            $r24 = IPUtils::sanitizeRange( "$ip/24" );
            return [
                'v4:' . $this->shortHmac( "cu-v4\n" . $ip, $key ),
                'v4/24:' . $this->shortHmac( "cu-v4-24\n" . $r24, $key ),
            ];
        }
        return [ '—', '—' ];
    }

    private function shortHmac( string $msg, string $key ): string {
        return substr( hash_hmac( 'sha256', $msg, $key ), 0, 8 );
    }

    private function loadHmacKey(): string {
        if ( is_readable( self::KEY_FILE ) ) {
            $raw = @file_get_contents( self::KEY_FILE );
            if ( is_string( $raw ) && strlen( $raw ) >= 16 ) {
                return $raw;
            }
        }
        $secret = (string)( $this->getConfig()->get( 'SecretKey' ) ?? '' );
        if ( $secret === '' ) {
            return '';
        }
        return hash_hmac( 'sha256', 'cloudwiki-checkuser-hashed-v1', $secret, true );
    }
}
