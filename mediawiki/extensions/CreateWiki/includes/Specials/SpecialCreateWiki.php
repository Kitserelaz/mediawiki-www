<?php

namespace Miraheze\CreateWiki\Specials;

use MediaWiki\Extension\ConfirmEdit\CaptchaTriggers;
use MediaWiki\Extension\ConfirmEdit\Services\CaptchaFactory;
use MediaWiki\Extension\ConfirmEdit\SimpleCaptcha\SimpleCaptcha;
use MediaWiki\Exception\ErrorPageError;
use MediaWiki\Html\Html;
use MediaWiki\SpecialPage\FormSpecialPage;
use MediaWiki\Status\Status;
use Miraheze\CreateWiki\ConfigNames;
use WikiOasis\WikiOasisMagic\Helpers\WikiCategoryLabels;
use Miraheze\CreateWiki\Services\CreateWikiDatabaseUtils;
use Miraheze\CreateWiki\Services\CreateWikiValidator;
use Miraheze\CreateWiki\Services\WikiManagerFactory;

class SpecialCreateWiki extends FormSpecialPage {

	public function __construct(
		private readonly CreateWikiDatabaseUtils $databaseUtils,
		private readonly CreateWikiValidator $validator,
		private readonly CaptchaFactory $captchaFactory,
		private readonly WikiManagerFactory $wikiManagerFactory,
	) {
		parent::__construct( 'CreateWiki' );
	}

	/**
	 * @param ?string $par
	 * @throws ErrorPageError
	 */
	public function execute( $par ): void {
		if ( !$this->databaseUtils->isCurrentWikiCentral() ) {
			throw new ErrorPageError( 'errorpagetitle', 'createwiki-wikinotcentralwiki' );
		}

		parent::execute( $par );
	}

	/** @inheritDoc */
	protected function getFormFields(): array {
		$formDescriptor = [
			'dbname' => [
				'type' => 'text',
				'label-message' => 'createwiki-label-dbname',
				'required' => true,
				'validation-callback' => [ $this->validator, 'validateDatabaseEntry' ],
				// https://github.com/miraheze/CreateWiki/blob/20c2f47/sql/cw_wikis.sql#L2
				'maxlength' => 64,
			],
			'requester' => [
				'type' => 'user',
				'label-message' => 'createwiki-label-requester',
				'exists' => true,
				'excludetemp' => true,
				'required' => true,
			],
			'sitename' => [
				'type' => 'text',
				'label-message' => 'createwiki-label-sitename',
				'required' => true,
				// https://github.com/miraheze/CreateWiki/blob/20c2f47/sql/cw_wikis.sql#L3
				'maxlength' => 128,
			],
			'language' => [
				'type' => 'language',
				'label-message' => 'createwiki-label-language',
				'default' => 'en',
			],
		];

		if ( $this->getConfig()->get( ConfigNames::UsePrivateWikis ) ) {
			$formDescriptor['private'] = [
				'type' => 'check',
				'label-message' => 'createwiki-label-private',
			];
		}

		if ( $this->getConfig()->get( ConfigNames::Categories ) ) {
			$formDescriptor['category'] = [
				'type' => 'select',
				'label-message' => 'createwiki-label-category',
				'required' => true,
				'options' => WikiCategoryLabels::getOptions(
					$this->getContext(), $this->getConfig()->get( ConfigNames::Categories )
				),
			];
		}

		$formDescriptor['reason'] = [
			'type' => 'textarea',
			'rows' => 10,
			'label-message' => 'createwiki-label-reason',
			'required' => true,
			'useeditfont' => true,
		];

		$captcha = $this->getCaptcha();
		$formDescriptor['captcha'] = [
			'type' => 'info',
			'raw' => true,
			'label' => '',
			'default' => fn (): string => $this->renderCaptchaField( $captcha ),
		];

		return $formDescriptor;
	}

	/** @inheritDoc */
	public function onSubmit( array $formData ): bool|Status {
		$captcha = $this->getCaptcha();
		if ( !$captcha->passCaptchaLimitedFromRequest( $this->getRequest(), $this->getUser() ) ) {
			return Status::newFatal( 'createwiki-error-captcha' );
		}

		$wikiManager = $this->wikiManagerFactory->newInstance( $formData['dbname'] );
		$wikiManager->create(
			sitename: $formData['sitename'],
			language: $formData['language'],
			private: $formData['private'] ?? 0,
			category: $formData['category'] ?? '',
			requester: $formData['requester'],
			actor: $this->getContext()->getUser()->getName(),
			reason: $formData['reason'],
			extra: []
		);

		$this->getOutput()->addHTML(
			Html::successBox(
				$this->msg( 'createwiki-success' )->escaped()
			)
		);

		return true;
	}

	private function getCaptcha(): SimpleCaptcha {
		$captcha = $this->captchaFactory->getGlobalInstance( CaptchaTriggers::CREATE_ACCOUNT );
		$captcha->setAction( CaptchaTriggers::CREATE_ACCOUNT );
		return $captcha;
	}

	private function renderCaptchaField( SimpleCaptcha $captcha ): string {
		$out = $this->getOutput();
		$formInformation = $captcha->getFormInformation( 1, $out );
		$formMetainfo = $formInformation;
		unset( $formMetainfo['html'] );
		$captcha->addFormInformationToOutput( $out, $formMetainfo );

		return '<div class="captcha">' .
			$this->msg( 'createwiki-captcha-prompt' )->parseAsBlock() .
			$formInformation['html'] .
			"</div>\n";
	}

	/** @inheritDoc */
	protected function getDisplayFormat(): string {
		return 'ooui';
	}

	/** @inheritDoc */
	protected function getGroupName(): string {
		return 'wiki';
	}

	/** @inheritDoc */
	public function getRestriction(): string {
		return 'createwiki';
	}
}
