<?php
namespace MediaWiki\Skins\UTVector\Components;

/**
 * VectorComponentPinnableElement component
 */
class VectorComponentPinnableElement implements VectorComponent {
	/** @var string */
	private $id;

	public function __construct( string $id ) {
		$this->id = $id;
	}

	/**
	 * @inheritDoc
	 */
	public function getTemplateData(): array {
		return [
			'id' => $this->id,
		];
	}
}
