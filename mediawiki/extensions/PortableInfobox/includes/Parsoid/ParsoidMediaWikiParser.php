<?php

namespace PortableInfobox\Parsoid;

use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\PPFrame;
use MediaWiki\Parser\Preprocessor;
use MediaWiki\Title\Title;
use PageImages\PageImageCandidate;
use PortableInfobox\Services\Parser\ExternalParser;
use Wikimedia\Parsoid\Ext\ParsoidExtensionAPI;

/** Parse infobox fields with their own source offsets, without modifying Parsoid's page frame. */
class ParsoidMediaWikiParser implements ExternalParser {

	/** @var PageImageCandidate[] */
	private array $pageImages = [];

	public function __construct(
		private readonly ParsoidExtensionAPI $api,
		private readonly Preprocessor $preprocessor,
		private readonly PPFrame $frame
	) {
	}

	public function parseRecursive( $text ) {
		if ( $text === null || $text === '' ) {
			return $text;
		}
		$fragment = $this->api->wikitextToDOM( $this->replaceVariables( $text ), [
			'processInNewFrame' => true,
			'clearDSROffsets' => true,
			'parseOpts' => [ 'context' => 'inline', 'extTag' => 'infobox' ],
		], true );
		return $this->api->domToHtml( $fragment );
	}

	public function replaceVariables( $text ) {
		if ( !str_contains( $text, '{{{' ) ) {
			return $text;
		}
		return $this->frame->expand(
			$this->preprocessor->preprocessToObj( $text ),
			PPFrame::NO_TEMPLATES | PPFrame::NO_TAGS
		);
	}

	public function addImage( $title, array $sizeParams ): ?string {
		$services = MediaWikiServices::getInstance();
		$file = $services->getRepoGroup()->findFile( $title );
		if ( $file ) {
			$this->api->getMetadata()->addImage( $title, $file->getTimestamp(), $file->getSha1() );
			if ( $services->hasService( 'PageImages.PageImageCandidateProcessor' ) ) {
				$params = [ 'handler' => $sizeParams ];
				$services->getService( 'PageImages.PageImageCandidateProcessor' )
					->calcWidth( $params, (int)$file->getWidth(), (int)$file->getHeight() );
				$this->pageImages[] = PageImageCandidate::newFromFileAndParams( $file, $params );
			}
		}
		return null;
	}

	/** @return PageImageCandidate[] */
	public function getPageImages(): array {
		return $this->pageImages;
	}

	public function newMediaCollectionId(): string {
		return ltrim( $this->api->newAboutId(), '#' );
	}

	/** Parsoid gives us the original gallery or tabber wikitext instead of parser strip markers. */
	public function extractMediaItems( string $value ): array {
		$items = [];
		preg_match_all( '/<(gallery|tabber)\b[^>]*>(.*?)<\/\1>/is', $value, $blocks, PREG_SET_ORDER );
		foreach ( $blocks as [ , $tag, $body ] ) {
			$gallery = strtolower( $tag ) === 'gallery';
			foreach ( explode( $gallery ? "\n" : '|-|', $body ) as $line ) {
				if ( $gallery ) {
					[ $file, $label ] = array_pad( explode( '|', $line, 2 ), 2, '' );
				} elseif ( preg_match( '/^\s*(.*?)=\s*\[\[([^|\]]+)/s', $line, $tab ) ) {
					[ , $label, $file ] = $tab;
				} else {
					continue;
				}
				$title = Title::newFromText( trim( $file ), NS_FILE );
				if ( $title && $title->inNamespace( NS_FILE ) && !$title->isExternal() ) {
					$items[] = [
						'title' => $title,
						'label' => $this->parseRecursive( trim( $label ) ),
						'alt' => $title->getText(),
					];
				}
			}
		}
		return $items;
	}
}
