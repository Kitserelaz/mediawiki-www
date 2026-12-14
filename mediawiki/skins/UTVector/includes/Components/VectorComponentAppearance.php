<?php
namespace MediaWiki\Skins\UTVector\Components;

use MediaWiki\Skins\UTVector\Constants;
use MediaWiki\Skins\UTVector\FeatureManagement\FeatureManager;
use MediaWiki\Language\MessageLocalizer;

/**
 * VectorComponentAppearance component
 */
class VectorComponentAppearance implements VectorComponent {

	/** @var MessageLocalizer */
	private $localizer;

	/** @var bool */
	private $isPinned;

	/** @var string */
	public const ID = 'vector-appearance';
	public $id;

	public function __construct(
		MessageLocalizer $localizer,
		FeatureManager $featureManager,
		string $id = self::ID,
	) {
		$this->localizer = $localizer;
		// FIXME: isPinned is no longer accurate because the appearance menu uses client preferences
		$this->isPinned = $featureManager->isFeatureEnabled( Constants::FEATURE_APPEARANCE_PINNED );
		$this->id = $id;
	}

	/**
	 * @inheritDoc
	 */
	public function getTemplateData(): array {
		$pinnedContainer = new VectorComponentPinnableContainer( $this->id, $this->isPinned );
		$pinnableElement = new VectorComponentPinnableElement( $this->id );

		$data = $pinnableElement->getTemplateData() +
			$pinnedContainer->getTemplateData();

		return $data;
	}
}
