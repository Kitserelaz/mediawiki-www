<?php

namespace PortableInfobox\Parsoid;

use Wikimedia\Parsoid\Core\ContentMetadataCollectorStringSets as CMCSS;
use Wikimedia\Parsoid\DOM\DocumentFragment;
use Wikimedia\Parsoid\Ext\ExtensionTagHandler;
use Wikimedia\Parsoid\Ext\ParsoidExtensionAPI;

/** Adapted from utdrwiki/PortableInfobox. The enclosing transclusion is available after DOM construction. */
class InfoboxTag extends ExtensionTagHandler {

	public function sourceToDom( ParsoidExtensionAPI $api, string $content, array $args ): DocumentFragment {
		$doc = $api->getTopLevelDoc();
		$fragment = $doc->createDocumentFragment();
		$aside = $doc->createElement( 'aside' );
		// Keep the XML out of the wikitext pipeline. Parsoid owns the wrapper and its round-trip data.
		$api->setTempNodeData( $aside, [ $content, $api->extArgsToArray( $args ) ] );
		$fragment->appendChild( $aside );
		$api->getMetadata()->appendOutputStrings( CMCSS::MODULE_STYLE, [ 'ext.PortableInfobox.styles' ] );
		$api->getMetadata()->appendOutputStrings( CMCSS::MODULE, [ 'ext.PortableInfobox.scripts' ] );
		return $fragment;
	}
}
