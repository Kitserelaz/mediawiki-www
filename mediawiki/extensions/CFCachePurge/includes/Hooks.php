<?php

namespace MediaWiki\Extension\CFCachePurge;

use MediaWiki\Config\Config;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

/**
 * Invalidate the edge cache after content changes.
 *
 * Only active when $wgUseCdn is true and purge credentials are configured, so
 * wikis without a CDN never make API calls. Private wikis keep $wgUseCdn false.
 *
 * Edits in the MediaWiki namespace change interface messages and site CSS/JS,
 * which appear on every page of that wiki. Those purge the wiki's whole host
 * instead of a single URL, scoped by hostname so other wikis in the same
 * Cloudflare zone keep their cached pages.
 */
final class Hooks {

	public static function onPageSaveComplete( $wikiPage, ...$unused ): bool {
		self::queue( $wikiPage->getTitle(), true, true );
		return true;
	}

	public static function onArticleDeleteComplete( $wikiPage, ...$unused ): bool {
		self::queue( $wikiPage->getTitle(), true, false );
		return true;
	}

	public static function onArticleRevisionVisibilitySet( $title, ...$unused ): void {
		self::queue( $title, true, false );
	}

	public static function onPageUndeleteComplete( $page, ...$unused ): void {
		self::queue( Title::newFromPageIdentity( $page ), true, true );
	}

	public static function onArticlePurge( $wikiPage ): void {
		// Public action=purge must never trigger a whole-host invalidation.
		$title = $wikiPage->getTitle();
		if ( $title->isContentPage() && self::articleHost( $title ) !== null ) {
			self::queue( $title, false, true );
		}
	}

	public static function onPageMoveComplete( $old, $new, ...$unused ): bool {
		self::queue( Title::newFromLinkTarget( $old ), true, true );
		self::queue( Title::newFromLinkTarget( $new ), true, true );
		return true;
	}

	public static function onLocalFilePurgeThumbnails( $file, $archiveName, $urls ): void {
		$services = MediaWikiServices::getInstance();
		$config = $services->getMainConfig();
		if ( !$config->get( 'UseCdn' ) || CachePurger::fromConfig( $config ) === null ) {
			return;
		}

		$purgeUrls = [];
		foreach ( $urls as $url ) {
			$purgeUrls[] = $services->getUrlUtils()->expand( $url, PROTO_CANONICAL );
		}
		if ( $archiveName === false ) {
			$purgeUrls[] = $file->getCanonicalUrl();
			$purgeUrls[] = $file->getTitle()->getFullURL();
		}

		self::queueUrls( $config, $purgeUrls );
	}

	private static function queue( ?Title $title, bool $allowHostPurge = true, bool $rewarm = false ): void {
		if ( !$title instanceof Title || !$title->canExist() ) {
			return;
		}
		$config = MediaWikiServices::getInstance()->getMainConfig();
		if ( !$config->get( 'UseCdn' ) || CachePurger::fromConfig( $config ) === null ) {
			return;
		}

		// Templates and Lua modules can affect many different article URLs.
		$affectsHost = in_array( $title->getNamespace(), [ NS_MEDIAWIKI, NS_TEMPLATE ], true )
			|| ( defined( 'NS_MODULE' ) && $title->inNamespace( NS_MODULE ) );
		if ( $allowHostPurge && $affectsHost ) {
			$host = self::hostOf( $title );
			if ( $host === null ) {
				return;
			}
			$isWikiCss = $title->inNamespace( NS_MEDIAWIKI )
				&& in_array( $title->getDBkey(), [ 'Common.css', 'Vector.css' ], true );
			DeferredUpdates::addCallableUpdate( static function () use ( $config, $host, $isWikiCss ): void {
				if ( $isWikiCss ) {
					self::exportAnubisWikiCss( $host );
				}
				self::purgeLocalHost( $host );
				$purger = CachePurger::fromConfig( $config );
				if ( $purger === null ) {
					return;
				}
				try {
					$purger->purgeHost( $host );
				} catch ( \Throwable $e ) {
					// Purge failures must never surface to editors.
					wfDebugLog( 'CFCachePurge', 'Host cache purge failed: ' . $e->getMessage() );
				}
			} );
			return;
		}

		// URL purges left cached Vary variants on Meta. Target the /w/ prefix
		// explicitly, including for the main page whose generated URL may be "/".
		$articleHost = self::articleHost( $title );
		if ( $title->isContentPage() && $articleHost !== null ) {
			$uri = '/w/' . $title->getPrefixedURL();
			$prefix = $articleHost . $uri;
			DeferredUpdates::addCallableUpdate( static function () use ( $config, $articleHost, $uri, $prefix, $rewarm ): void {
				self::purgeLocalUrl( $articleHost, $uri );
				if ( $rewarm ) {
					self::queueRewarm( $articleHost, $uri );
				}
				try {
					CachePurger::fromConfig( $config )?->purgePrefix( $prefix );
				} catch ( \Throwable $e ) {
					wfDebugLog( 'CFCachePurge', 'Prefix purge failed: ' . $e->getMessage() );
				}
			} );
			return;
		}
		self::queueUrls( $config, [ $title->getFullURL() ] );
	}

	private static function exportAnubisWikiCss( string $host ): void {
		$dir = '/var/lib/cloudwiki-drop/wiki-css';
		$host = strtolower( trim( $host ) );
		if ( !is_dir( $dir ) || !preg_match( '/^[a-z0-9.-]+$/D', $host ) || str_contains( $host, '..' ) ) {
			return;
		}
		try {
			$wikiPageFactory = MediaWikiServices::getInstance()->getWikiPageFactory();
			$parts = [];
			foreach ( [ 'Common.css', 'Vector.css' ] as $dbKey ) {
				$t = Title::makeTitleSafe( NS_MEDIAWIKI, $dbKey );
				if ( !$t || !$t->exists() ) {
					continue;
				}
				$content = $wikiPageFactory->newFromTitle( $t )->getContent();
				if ( $content instanceof \MediaWiki\Content\TextContent ) {
					$css = trim( $content->getText() );
					if ( $css !== '' ) {
						$parts[] = $css;
					}
				}
			}
			$target = $dir . '/' . $host . '.css';
			$combined = implode( "\n", $parts );
			if ( $combined === '' ) {
				if ( is_file( $target ) ) {
					@unlink( $target );
				}
				return;
			}
			if ( strlen( $combined ) > 65536 ) {
				$combined = substr( $combined, 0, 65536 );
			}
			$tmp = $target . '.tmp.' . getmypid();
			if ( @file_put_contents( $tmp, $combined ) !== false ) {
				@chmod( $tmp, 0644 );
				@rename( $tmp, $target );
			}
		} catch ( \Throwable $e ) {
			// Best effort only; never fail edits.
		}
	}

	private static function queueRewarm( string $host, string $uri ): void {
		if ( !class_exists( \Redis::class ) ) {
			return;
		}
		try {
			$redis = new \Redis();
			if ( !@$redis->connect( '127.0.0.1', 16381, 0.05, null, 0, 0.05 ) ) {
				return;
			}
			$redis->sAdd( 'cwrender:rewarm', "$host\n$uri" );
		} catch ( \Throwable $e ) {
			// Best-effort only; warmer background pass catches any missed page.
		}
	}

	private static function purgeLocalHost( string $host ): void {
		if ( !class_exists( \CloudWikiCitizenAssembly::class, false ) ) {
			$file = dirname( __DIR__, 3 ) . '/CitizenAssembly.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
		if ( class_exists( \CloudWikiCitizenAssembly::class, false ) ) {
			\CloudWikiCitizenAssembly::purgeHost( $host );
		}
	}

	private static function purgeLocalUrl( string $host, string $uri ): void {
		if ( !class_exists( \CloudWikiCitizenAssembly::class, false ) ) {
			$file = dirname( __DIR__, 3 ) . '/CitizenAssembly.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
		if ( class_exists( \CloudWikiCitizenAssembly::class, false ) ) {
			\CloudWikiCitizenAssembly::purgeUrl( $host, $uri );
		}
	}

	private static function articleHost( Title $title ): ?string {
		$host = self::hostOf( $title );
		return $host && function_exists( 'farmNozomiArticleHost' ) && farmNozomiArticleHost( $host )
			? $host : null;
	}

	private static function queueUrls( Config $config, array $urls ): void {
		DeferredUpdates::addCallableUpdate( static function () use ( $config, $urls ): void {
			$purger = CachePurger::fromConfig( $config );
			if ( $purger === null ) {
				return;
			}
			try {
				$purger->purgeUrls( $urls );
			} catch ( \Throwable $e ) {
				// Purge failures must never surface to editors.
				wfDebugLog( 'CFCachePurge', 'Cache purge failed: ' . $e->getMessage() );
			}
		} );
	}

	/**
	 * The canonical hostname this wiki is served on.
	 *
	 * Deriving it from the title keeps the purge scoped to one wiki in the
	 * shared Cloudflare zone; a zone-wide purge would drop every other wiki.
	 */
	private static function hostOf( Title $title ): ?string {
		$host = parse_url( $title->getFullURL(), PHP_URL_HOST );
		if ( !is_string( $host ) || !preg_match( '/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/i', $host ) ) {
			return null;
		}
		return strtolower( $host );
	}
}
