<?php

namespace MWStake\MediaWiki\Component\CommonUserInterface\Component;

use MWStake\MediaWiki\Component\CommonUserInterface\ISeparator;

class SimpleSeparator extends ComponentBase implements ISeparator {

	/**
	 * @var array
	 */
	private $classes = [];

	/**
	 * @param string $class
	 */
	public function __construct( $class ) {
		$this->classes = [ $class ];
	}

	/**
	 * @inheritDoc
	 */
	public function getId(): string {
		return 'separator';
	}

	/**
	 * A separator has no content of its own. Its markup comes from the
	 * `Separator` renderer.
	 *
	 * @return string
	 */
	public function getHtml(): string {
		return '';
	}

	/**
	 * @return string[]
	 */
	public function getClasses(): array {
		return $this->classes;
	}
}
