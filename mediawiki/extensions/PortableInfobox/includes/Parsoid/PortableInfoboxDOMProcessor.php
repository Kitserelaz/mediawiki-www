<?php

namespace PortableInfobox\Parsoid;

use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Title\Title;
use PortableInfobox\Controllers\PortableInfoboxParserTagController;
use PortableInfobox\Services\Helpers\InfoboxParamsValidator;
use PortableInfobox\Services\Helpers\InvalidInfoboxParamsException;
use PortableInfobox\Services\Parser\Nodes\NodeFactory;
use PortableInfobox\Services\Parser\Nodes\UnimplementedNodeException;
use PortableInfobox\Services\Parser\XmlMarkupParseErrorException;
use PortableInfobox\Services\PortableInfoboxDataService;
use Wikimedia\Parsoid\Core\DOMCompat;
use Wikimedia\Parsoid\DOM\DocumentFragment;
use Wikimedia\Parsoid\DOM\Element;
use Wikimedia\Parsoid\Ext\DOMDataUtils;
use Wikimedia\Parsoid\Ext\DOMProcessor;
use Wikimedia\Parsoid\Ext\DOMUtils;
use Wikimedia\Parsoid\Ext\ParsoidExtensionAPI;

/** Populate each infobox once Parsoid has attached the enclosing template's arguments. */
class PortableInfoboxDOMProcessor extends DOMProcessor {

	public function wtPostprocess(
		ParsoidExtensionAPI $api, DocumentFragment|Element $root, array $options
	): void {
		$entries = [];
		$parser = null;
		foreach ( DOMCompat::querySelectorAll( $root, 'aside[typeof~="mw:Extension/infobox"]' ) as $aside ) {
			$source = $api->getTempNodeData( $aside, 'infobox' );
			if ( !$source ) {
				continue;
			}
			[ $content, $attrs ] = $source;
			$args = $this->getArguments( $aside );
			// Use a custom frame for triple-brace substitutions only. Parsoid parses the resulting wikitext.
			if ( !$parser ) {
				$parser = MediaWikiServices::getInstance()->getParserFactory()->create();
				$parser->startExternalParse(
					Title::newFromLinkTarget( $api->getPageConfig()->getLinkTarget() ),
					ParserOptions::newFromAnon(), Parser::OT_HTML
				);
			}
			$preprocessor = $parser->getPreprocessor();
			$frame = $preprocessor->newCustomFrame( $args );
			try {
				( new InfoboxParamsValidator() )->validateParams( $attrs );
				$node = NodeFactory::newFromXML( '<infobox>' . $content . '</infobox>', $args );
				$fields = new ParsoidMediaWikiParser( $api, $preprocessor, $frame );
				$node->setExternalParser( $fields );
				$entry = PortableInfoboxParserTagController::pagePropertyEntry( $node );
				$html = PortableInfoboxParserTagController::getInstance()->renderData(
					$entry['data'], $frame, $attrs
				);
				$entries[] = $entry;
			} catch ( XmlMarkupParseErrorException | InvalidInfoboxParamsException | UnimplementedNodeException $e ) {
				$message = match ( true ) {
					$e instanceof InvalidInfoboxParamsException => 'portable-infobox-xml-parse-error-infobox-tag-attribute-unsupported',
					$e instanceof UnimplementedNodeException => 'portable-infobox-unimplemented-infobox-tag',
					default => 'portable-infobox-xml-parse-error-info',
				};
				$aside->setAttribute( 'class', 'error' );
				$aside->textContent = wfMessage( $message, $e->getMessage() )->text();
				continue;
			}

			if ( $html !== '' ) {
				$rendered = $api->htmlToDom( $html )->firstChild;
				$this->prepareHeadings( $api, $rendered );
				foreach ( [ 'class', 'data-item-name' ] as $attr ) {
					if ( $rendered->hasAttribute( $attr ) ) {
						$aside->setAttribute( $attr, $rendered->getAttribute( $attr ) );
					}
				}
				DOMUtils::migrateChildren( $rendered, $aside );
				// Keep candidates on their own infobox so PageImages can rank them in document order.
				if ( $fields->getPageImages() ) {
					DOMDataUtils::getDataParsoid( $aside )->getTemp()->setTagData(
						'portableInfoboxImages', $fields->getPageImages()
					);
				}
			}
		}
		if ( $entries ) {
			$api->getMetadata()->setUnsortedPageProperty(
				PortableInfoboxDataService::INFOBOXES_PROPERTY_NAME, json_encode( $entries )
			);
		}
	}

	/** Keep infobox headings out of article sections and PageImages' lead section detection. */
	private function prepareHeadings( ParsoidExtensionAPI $api, Element $rendered ): void {
		$selector = 'h2.pi-title, h2.pi-header, h3.pi-data-label';
		foreach ( DOMCompat::querySelectorAll( $rendered, $selector ) as $heading ) {
			DOMDataUtils::getDataParsoid( $heading )->stx = 'html';
			// Parsoid still generates anchors for literal headings. Reserve the text-based IDs for the article.
			$heading->setAttribute( 'id', 'pi-heading-' . ltrim( $api->newAboutId(), '#' ) );
		}
	}

	/** Transclusion metadata lives on the first element of an about-group, sometimes on a parent. */
	private function getArguments( Element $aside ): array {
		for ( $node = $aside; $node instanceof Element; $node = $node->parentNode ) {
			$first = $node;
			$about = $node->getAttribute( 'about' );
			while ( $about ) {
				$prev = DOMCompat::getPreviousElementSibling( $first );
				if ( !$prev || $prev->getAttribute( 'about' ) !== $about ) {
					break;
				}
				$first = $prev;
			}
			foreach ( DOMDataUtils::getDataMwIfExists( $first )->parts ?? [] as $part ) {
				if ( !isset( $part->paramInfos ) ) {
					continue;
				}
				$args = [];
				foreach ( $part->paramInfos as $param ) {
					if ( isset( $param->k ) && isset( $param->valueWt ) ) {
						$args[$param->k] = $param->valueWt;
					}
				}
				return $args;
			}
		}
		return [];
	}
}
