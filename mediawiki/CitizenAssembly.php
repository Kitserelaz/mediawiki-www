<?php
declare( strict_types=1 );

use MediaWiki\Output\OutputPage;
use MediaWiki\Skins\Citizen\Components\CitizenComponentBodyContent;

/** Only the deterministic Citizen section transform is reusable. Never store the shell. */
final class CloudWikiCitizenAssembly {
    public const SOCKET = '/run/cloudwiki-render/assemble.sock';
    private const LIMIT = 2097152;
    private static ?OutputPage $target = null;
    private static ?self $pending = null;
    private static ?OutputPage $public = null;

    private function __construct(
        private readonly string $marker,
        private readonly string $lookup,
        private readonly CitizenComponentBodyContent $component,
        private readonly ?string $pageHost = null,
        private readonly ?string $pageUri = null
    ) {}

    public static function register( array &$hooks, bool $private ): void {
        $hooks['BeforePageDisplay'][] = static function ( $out, $skin ) use ( $private ): void {
            if ( !$private && $skin->getSkinName() === 'citizen' && $out->isArticle()
                && $out->getRevisionId() > 0 && $out->isRevisionCurrent()
                && $out->getTitle()->isContentPage() && http_response_code() === 200
                && $_SERVER['REQUEST_URI'] === '/w/' . $out->getTitle()->getPrefixedURL()
                && !$out->getUser()->isTemp()
            ) {
                self::$target = $out;
            }
        };
        $hooks['AfterFinalPageOutput'][] = [ self::class, 'finish' ];
    }

    public static function allowPublic( OutputPage $out ): void {
        self::$public = $out;
    }

    public static function defer(
        OutputPage $out, CitizenComponentBodyContent $component, string $html, bool $sections
    ): array {
        if ( $out !== self::$target || self::$pending || strlen( $html ) > self::LIMIT ) {
            return $component->getTemplateData();
        }
        $user = $out->getUser();
        $public = $out === self::$public && $user->isAnon();
        if ( !$public && !$user->isNamed() ) {
            return $component->getTemplateData();
        }
        // Scope reader-specific bodies to one session. Never transmit the session ID.
        $scope = $public ? 'public' : $out->getRequest()->getSession()->getId();
        $key = hash( 'sha256', serialize( [
            'citizen-body-v1', $GLOBALS['wgDBname'], $out->getRevisionId(),
            $user->getId(), $scope, $sections, $html
        ] ), true );
        $marker = '<!--cw-body-' . bin2hex( random_bytes( 16 ) ) . '-->';
        $pageHost = null;
        $pageUri = null;
        if ( $public && !isset( $_SERVER['HTTP_COOKIE'] ) && !isset( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
            $host = strtolower( (string)( $_SERVER['HTTP_HOST'] ?? '' ) );
            $uri = (string)( $_SERVER['REQUEST_URI'] ?? '' );
            if ( $host !== '' && str_starts_with( $uri, '/w/' ) && !str_contains( $uri, '?' ) ) {
                $pageHost = $host;
                $pageUri = $uri;
            }
        }
        self::$pending = new self(
            $marker,
            ( $public ? 'CWP1' : 'CWS1' ) . $key,
            $component,
            $pageHost,
            $pageUri
        );
        return [ 'html-body-content' => $marker ];
    }

    private static function write( $stream, string $bytes ): void {
        for ( $pos = 0; $pos < strlen( $bytes ); $pos += $n ) {
            $n = @fwrite( $stream, substr( $bytes, $pos ) );
            if ( !$n ) {
                throw new RuntimeException( 'Renderer write failed' );
            }
        }
    }

    private static function read( $stream, int $size ): string {
        $data = '';
        while ( strlen( $data ) < $size ) {
            $part = @fread( $stream, $size - strlen( $data ) );
            if ( $part === false || $part === '' ) {
                throw new RuntimeException( 'Incomplete renderer response' );
            }
            $data .= $part;
        }
        return $data;
    }

    private function assemble( string $before, string $after ): string {
        $socket = null;
        $body = null;
        try {
            if ( max( strlen( $before ), strlen( $after ) ) > self::LIMIT ) {
                throw new RuntimeException( 'Large shell' );
            }
            $socket = @stream_socket_client( 'unix://' . self::SOCKET, $errno, $error, 0.025 );
            if ( !$socket ) {
                throw new RuntimeException( 'Renderer offline' );
            }
            stream_set_timeout( $socket, 0, 200000 );
            self::write( $socket, $this->lookup );
            $status = self::read( $socket, 1 );
            if ( $status === 'M' ) {
                $body = $this->component->getTemplateData()['html-body-content'];
                if ( strlen( $body ) > self::LIMIT ) {
                    throw new RuntimeException( 'Large body' );
                }
                self::write( $socket, pack( 'N', strlen( $body ) ) . $body );
            } elseif ( $status !== 'H' ) {
                throw new RuntimeException( 'Unknown response' );
            }
            foreach ( [ $before, $after ] as $part ) {
                self::write( $socket, pack( 'N', strlen( $part ) ) . $part );
            }
            $size = unpack( 'N', self::read( $socket, 4 ) )[1];
            $bodySize = $size - strlen( $before ) - strlen( $after );
            if ( $bodySize < 1 || $bodySize > self::LIMIT ) {
                throw new RuntimeException( 'Invalid renderer length' );
            }
            $result = self::read( $socket, $size );
            if ( !str_starts_with( $result, $before ) || !str_ends_with( $result, $after ) ) {
                throw new RuntimeException( 'Mismatched shell' );
            }
            return $result;
        } catch ( Throwable $error ) {
            return $before . ( $body ?? $this->component->getTemplateData()['html-body-content'] ) . $after;
        } finally {
            if ( is_resource( $socket ) ) {
                fclose( $socket );
            }
        }
    }

    private static function storePublicPage( string $host, string $uri, string $html ): void {
        if ( strlen( $html ) === 0 || strlen( $html ) > self::LIMIT ) {
            return;
        }
        self::sendCommand(
            'CWF1' . pack( 'n', strlen( $host ) ) . $host
                . pack( 'n', strlen( $uri ) ) . $uri
                . pack( 'N', strlen( $html ) ) . $html
        );
    }

    public static function purgeUrl( string $host, string $uri ): void {
        $host = strtolower( trim( $host ) );
        if ( $host === '' || !str_starts_with( $uri, '/w/' ) || str_contains( $uri, '?' ) ) {
            return;
        }
        self::sendCommand(
            'PRGU' . pack( 'n', strlen( $host ) ) . $host
                . pack( 'n', strlen( $uri ) ) . $uri
        );
    }

    public static function purgeHost( string $host ): void {
        $host = strtolower( trim( $host ) );
        if ( $host === '' ) {
            return;
        }
        self::sendCommand( 'PRGH' . pack( 'n', strlen( $host ) ) . $host );
    }

    private static function sendCommand( string $payload ): void {
        if ( !file_exists( self::SOCKET ) ) {
            return;
        }
        $socket = null;
        try {
            $socket = @stream_socket_client( 'unix://' . self::SOCKET, $errno, $error, 0.025 );
            if ( !$socket ) {
                return;
            }
            stream_set_timeout( $socket, 0, 200000 );
            self::write( $socket, $payload );
            @fread( $socket, 1 );
        } catch ( Throwable $error ) {
            // Best effort only; never fail the page response or edit purge.
        } finally {
            if ( is_resource( $socket ) ) {
                fclose( $socket );
            }
        }
    }

    public static function finish( OutputPage $out ): void {
        if ( $out !== self::$target ) {
            return;
        }
        $pending = self::$pending;
        self::$pending = self::$target = self::$public = null;
        if ( !$pending ) {
            return;
        }
        $html = ob_get_contents();
        if ( !is_string( $html ) || !str_contains( $html, $pending->marker ) ) {
            return;
        }
        $parts = explode( $pending->marker, $html, 3 );
        $result = count( $parts ) === 2 ? $pending->assemble( ...$parts )
            : str_replace( $pending->marker, $pending->component->getTemplateData()['html-body-content'], $html );
        if ( $pending->pageHost !== null && $pending->pageUri !== null
            && !str_contains( $result, '<!--cw-body-' )
        ) {
            self::storePublicPage( $pending->pageHost, $pending->pageUri, $result );
        }
        ob_clean();
        echo $result;
    }
}
