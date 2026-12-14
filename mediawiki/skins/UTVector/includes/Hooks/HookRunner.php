<?php

namespace MediaWiki\Skins\UTVector\Hooks;

use MediaWiki\HookContainer\HookContainer;

/**
 * @internal
 */
class HookRunner implements VectorSearchResourceLoaderConfigHook {
	public function __construct( private readonly HookContainer $hookContainer ) {
	}

	/**
	 * @inheritDoc
	 */
	public function onVectorSearchResourceLoaderConfig( array &$vectorSearchConfig ): void {
		$this->hookContainer->run(
			'UTVectorSearchResourceLoaderConfig',
			[ &$vectorSearchConfig ]
		);
	}

	public function onTalkPageLinkResolve( array &$linkAttributes ): void {
		$this->hookContainer->run(
			'UTVectorTalkPageLinkResolve',
			args: [ &$linkAttributes ]
		);
	}
}
