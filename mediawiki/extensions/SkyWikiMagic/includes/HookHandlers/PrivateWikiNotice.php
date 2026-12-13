<?php

namespace WikiOasis\WikiOasisMagic\HookHandlers;

use MediaWiki\Html\Html;
use MediaWiki\Output\Hook\BeforePageDisplayHook;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;

final class PrivateWikiNotice implements BeforePageDisplayHook {
	public function onBeforePageDisplay( $out, $skin ): void {
		// Core replaces the target with Special:Badtitle on a read denial.
		// Keep that protection and leave unrelated errors and auth flows alone.
		if ( empty( $GLOBALS['cwPrivate'] ) || !$out->getTitle()?->isSpecial( 'Badtitle' )
			|| !in_array( $out->getPageTitle(), [
				$out->msg( 'permissionserrors' )->escaped(),
				$out->msg( 'loginreqtitle' )->escaped(),
			], true )
		) {
			return;
		}

		$login = !$out->getUser()->isNamed();
		$out->prepareErrorPage();
		$out->getRequest()->response()->statusHeader( 403 );
		$out->setPageTitleMsg( $out->msg( 'skywiki-private-title' ) );
		$out->addModuleStyles( 'ext.skywiki.privateWiki.styles' );

		$body = Html::element( 'span', [ 'class' => 'skywiki-private-lock', 'aria-hidden' => 'true' ] );
		$body .= Html::element( 'strong', [], $out->getConfig()->get( 'Sitename' ) );
		$body .= Html::element( 'p', [], $out->msg(
			$login ? 'skywiki-private-login' : 'skywiki-private-denied'
		)->text() );
		if ( $login ) {
			// Only return to a title supplied by the visitor. Never disclose
			// a title inferred from a page ID, revision or the configured home.
			$target = Title::newFromText( $out->getRequest()->getText( 'title' ) );
			$params = $target && !$target->isExternal() && !$target->isSpecialPage()
				? [ 'returnto' => $target->getPrefixedText() ] : [];
			$body .= Html::element( 'a', [
				'class' => 'skywiki-private-login',
				'href' => SpecialPage::getTitleFor( 'Userlogin' )->getLocalURL( $params ),
			], $out->msg( 'login' )->text() );
		}
		$out->addHTML( Html::rawElement( 'div', [ 'class' => 'skywiki-private' ], $body ) );
	}
}
