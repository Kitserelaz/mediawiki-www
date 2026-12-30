<?php
declare( strict_types=1 );

use MediaWiki\Output\OutputPage;
use MediaWiki\Skins\Citizen\Components\CitizenComponentBodyContent;

/**
 * Delegates Citizen's complete `skin.mustache` + partial tree (and cached body
 * transformation) to `cloudwiki-render` over `/run/cloudwiki-render/assemble.sock`,
 * falling back cleanly to MediaWiki's `TemplateParser` if unavailable.
 */
final class CloudWikiCitizenAssembly {
    public const SOCKET = '/run/cloudwiki-render/assemble.sock';
    private const LIMIT = 2097152;
    private const BUNDLE_LIMIT = 6291456;
    private static ?OutputPage $target = null;
    private static ?self $pending = null;
    private static ?OutputPage $public = null;

    private ?string $skinMarker = null;
    private ?array $templateData = null;
    private string $skinName = 'citizen';
    private ?string $rawBody = null;
    /** @var (callable(array): string)|null */
    private $skinFallback = null;

    private function __construct(
        private readonly string $bodyMarker,
        private readonly bool $isPublic,
        private readonly string $bodyKey,
        private readonly ?CitizenComponentBodyContent $component,
        private readonly ?string $pageHost = null,
        private readonly ?string $pageUri = null
    ) {}

    public static function register( array &$hooks, bool $private ): void {
        $hooks['BeforePageDisplay'][] = static function ( $out, $skin ) use ( $private ): void {
            $skinName = $skin->getSkinName();
            $eligibleSkin = $skinName === 'citizen'
                || ( ( $skinName === 'vector-2022' || $skinName === 'vector' ) && $out->getUser()->isAnon() );
            if ( !$private && $eligibleSkin && $out->isArticle()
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
            $public,
            $key,
            $component,
            $pageHost,
            $pageUri
        );
        return [ 'html-body-content' => $marker ];
    }

    /**
     * Capture the complete `SkinCitizen::getTemplateData()` tree so Rust renders
     * `skin.mustache` + all 43 partials instead of PHP's LightnCandy evaluator.
     *
     * @param callable(array): string $fallback
     */
    public static function deferSkin( OutputPage $out, array $data, callable $fallback ): ?string {
        if ( $out !== self::$target || self::$pending === null ) {
            return null;
        }
        $bodySlot = $data['data-body-content']['html-body-content'] ?? null;
        if ( $bodySlot !== self::$pending->bodyMarker ) {
            return null;
        }
        $skinMarker = '<!--cw-skin-' . bin2hex( random_bytes( 16 ) ) . '-->';
        $title = $out->getTitle();
        $restrictionStore = \MediaWiki\MediaWikiServices::getInstance()->getRestrictionStore();
        $nsProtection = $out->getConfig()->get( 'NamespaceProtection' )[$title->getNamespace()] ?? [];
        if ( is_string( $nsProtection ) ) {
            $nsProtection = [ $nsProtection ];
        }
        $data['cw-meta'] = [
            'no_edit_section' => (bool)$out->getOutputFlag( \MediaWiki\Parser\ParserOutputFlags::NO_SECTION_EDIT_LINKS ),
            'is_wikitext' => $title->getContentModel() === CONTENT_MODEL_WIKITEXT,
            'is_talk' => $title->isTalkPage(),
            'cascade_protected' => (bool)$restrictionStore->isCascadeProtected( $title ),
            'restriction_move' => array_values( $restrictionStore->getRestrictions( $title, 'move' ) ),
            'ns_protection' => array_values( array_filter( (array)$nsProtection, 'is_string' ) ),
        ];
        self::$pending->skinMarker = $skinMarker;
        self::$pending->templateData = $data;
        self::$pending->skinFallback = $fallback;
        return $skinMarker;
    }

    /**
     * Capture an anonymous public Vector 2022 template data tree so Rust renders
     * Vector's `skin.mustache` + partial tree natively, keeping PHP as fallback.
     *
     * @param callable(array): string $fallback
     */
    public static function deferVectorSkin( OutputPage $out, array $data, callable $fallback, string $skinName = 'vector-2022' ): ?string {
        if ( $out !== self::$target || self::$pending !== null ) {
            return null;
        }
        $user = $out->getUser();
        $public = $out === self::$public && $user->isAnon();
        if ( !$public || isset( $_SERVER['HTTP_COOKIE'] ) || isset( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
            return null;
        }
        $html = $data['html-body-content'] ?? null;
        if ( !is_string( $html ) || $html === '' || strlen( $html ) > self::LIMIT ) {
            return null;
        }
        $host = strtolower( (string)( $_SERVER['HTTP_HOST'] ?? '' ) );
        $uri = (string)( $_SERVER['REQUEST_URI'] ?? '' );
        if ( $host === '' || !str_starts_with( $uri, '/w/' ) || str_contains( $uri, '?' ) ) {
            return null;
        }
        $key = hash( 'sha256', serialize( [
            $skinName . '-body-v1', $GLOBALS['wgDBname'], $out->getRevisionId(), $html
        ] ), true );
        $skinMarker = '<!--cw-skin-' . bin2hex( random_bytes( 16 ) ) . '-->';
        $data['html-body-content'] = '';
        $data['cw-meta'] = [ 'skin' => $skinName ];
        $instance = new self( $skinMarker, true, $key, null, $host, $uri );
        $instance->skinMarker = $skinMarker;
        $instance->skinName = $skinName;
        $instance->rawBody = $html;
        $instance->templateData = $data;
        $instance->skinFallback = $fallback;
        self::$pending = $instance;
        return $skinMarker;
    }

    private static function normalizeValue( mixed $value ): mixed {
        if ( is_array( $value ) ) {
            $out = [];
            foreach ( $value as $k => $v ) {
                $out[$k] = self::normalizeValue( $v );
            }
            return $out;
        }
        if ( is_object( $value ) ) {
            if ( $value instanceof \Stringable || method_exists( $value, '__toString' ) ) {
                return (string)$value;
            }
            if ( $value instanceof \JsonSerializable ) {
                return self::normalizeValue( $value->jsonSerialize() );
            }
            return self::normalizeValue( get_object_vars( $value ) );
        }
        return $value;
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

    private function renderMustacheInRust( string $head, string $tail ): string {
        $socket = null;
        $body = null;
        try {
            if ( max( strlen( $head ), strlen( $tail ) ) > self::LIMIT ) {
                throw new RuntimeException( 'Large head/tail wrapper' );
            }
            $cleanData = self::normalizeValue( $this->templateData ?? [] );
            if ( $this->skinName === 'vector-2022' || $this->skinName === 'vector' ) {
                $cleanData['html-body-content'] = '';
            } else {
                $cleanData['data-body-content'] = [ 'html-body-content' => '' ];
            }
            $dataJson = json_encode(
                $cleanData,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            if ( strlen( $dataJson ) > self::BUNDLE_LIMIT ) {
                throw new RuntimeException( 'Large Mustache context' );
            }

            $socket = @stream_socket_client( 'unix://' . self::SOCKET, $errno, $error, 0.025 );
            if ( !$socket ) {
                throw new RuntimeException( 'Renderer offline' );
            }
            stream_set_timeout( $socket, 0, 300000 );
            $mode = $this->isPublic ? 'P' : 'S';
            self::write( $socket, 'CWM1' . $mode . $this->bodyKey );
            $status = self::read( $socket, 1 );
            if ( $status === 'M' ) {
                $body = $this->rawBody ?? $this->component?->getTemplateData()['html-body-content'] ?? '';
                if ( strlen( $body ) > self::LIMIT ) {
                    throw new RuntimeException( 'Large body' );
                }
                self::write( $socket, pack( 'N', strlen( $body ) ) . $body );
            } elseif ( $status !== 'H' ) {
                throw new RuntimeException( 'Unknown renderer status' );
            }

            $storeHost = $this->pageHost ?? '';
            $storeUri = $this->pageUri ?? '';
            self::write(
                $socket,
                pack( 'n', strlen( $storeHost ) ) . $storeHost
                    . pack( 'n', strlen( $storeUri ) ) . $storeUri
                    . pack( 'N', strlen( $head ) ) . $head
                    . pack( 'N', strlen( $tail ) ) . $tail
                    . pack( 'N', strlen( $dataJson ) ) . $dataJson
            );

            $size = unpack( 'N', self::read( $socket, 4 ) )[1];
            if ( $size <= strlen( $head ) + strlen( $tail ) || $size > self::BUNDLE_LIMIT ) {
                throw new RuntimeException( 'Invalid rendered document length' );
            }
            $result = self::read( $socket, $size );
            if ( !str_starts_with( $result, $head ) || !str_ends_with( $result, $tail ) ) {
                throw new RuntimeException( 'Mismatched head/tail wrapper' );
            }
            return $result;
        } catch ( Throwable $error ) {
            $fallbackData = $this->templateData ?? [];
            $resolvedBody = $body ?? $this->rawBody ?? $this->component?->getTemplateData()['html-body-content'] ?? '';
            if ( $this->skinName === 'vector-2022' || $this->skinName === 'vector' ) {
                $fallbackData['html-body-content'] = $resolvedBody;
            } else {
                $fallbackData['data-body-content'] = [
                    'html-body-content' => $resolvedBody,
                ];
            }
            $fallbackFn = $this->skinFallback;
            $skinHtml = $fallbackFn ? $fallbackFn( $fallbackData ) : '';
            return $head . $skinHtml . $tail;
        } finally {
            if ( is_resource( $socket ) ) {
                fclose( $socket );
            }
        }
    }

    private function assembleBodyOnly( string $before, string $after ): string {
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
            self::write( $socket, ( $this->isPublic ? 'CWP1' : 'CWS1' ) . $this->bodyKey );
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
        if ( !is_string( $html ) ) {
            return;
        }
        if ( $pending->skinMarker !== null && str_contains( $html, $pending->skinMarker ) ) {
            $parts = explode( $pending->skinMarker, $html, 3 );
            if ( count( $parts ) === 2 ) {
                $result = $pending->renderMustacheInRust( $parts[0], $parts[1] );
                ob_clean();
                echo $result;
                return;
            }
        }
        if ( !str_contains( $html, $pending->bodyMarker ) ) {
            return;
        }
        $parts = explode( $pending->bodyMarker, $html, 3 );
        $result = count( $parts ) === 2 ? $pending->assembleBodyOnly( ...$parts )
            : str_replace( $pending->bodyMarker, $pending->component->getTemplateData()['html-body-content'], $html );
        ob_clean();
        echo $result;
    }
}
