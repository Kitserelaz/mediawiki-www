<?php

namespace PortableInfobox\Services\Parser;

interface ExternalParser {

	public function parseRecursive( $text );

	public function replaceVariables( $text );

	public function addImage( $title, array $sizeParams ): ?string;

	/** Unique within the rendered page, even for several galleries in one infobox. */
	public function newMediaCollectionId(): string;
}
