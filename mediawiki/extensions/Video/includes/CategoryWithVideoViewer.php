<?php

use MediaWiki\Category\CategoryViewer;
use MediaWiki\Page\PageReference;
use MediaWiki\Title\Title;

/** Keep core's category query, sorting and pagination, rendering videos in a separate gallery. */
class CategoryWithVideoViewer extends CategoryViewer {
	private VideoGallery $videogallery;

	protected function clearCategoryState() {
		parent::clearCategoryState();
		$this->videogallery = new VideoGallery();
	}

	public function addPage(
		PageReference $page, string $sortkey, int $pageLength, bool $isRedirect = false
	): void {
		if ( $page->getNamespace() !== NS_VIDEO ) {
			parent::addPage( $page, $sortkey, $pageLength, $isRedirect );
			return;
		}

		$video = new Video( Title::newFromPageReference( $page ), $this->getContext() );
		if ( $this->flip['page'] ) {
			$this->videogallery->insert( $video );
		} else {
			$this->videogallery->add( $video );
		}
	}

	protected function getImageSection() {
		$html = parent::getImageSection();
		if ( $this->videogallery->isEmpty() ) {
			return $html;
		}

		return $html . "<div id=\"mw-category-videos\">\n" . '<h2>' .
			$this->msg( 'category-video-header', Title::newFromPageIdentity( $this->page )->getText() )
				->escaped() . "</h2>\n" .
			$this->msg( 'category-video-count', $this->videogallery->count() )->parse() .
			$this->videogallery->toHTML() . "\n</div>";
	}
}
