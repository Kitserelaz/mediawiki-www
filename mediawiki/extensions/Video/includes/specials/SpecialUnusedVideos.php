<?php

use MediaWiki\Title\Title;

/**
 * Special:UnusedVideos - a special page for unused videos
 * Reuses various bits and pieces from SpecialUnusedimages.php and ImageQueryPage.php
 *
 * @file
 * @ingroup Extensions
 */
class SpecialUnusedVideos extends MediaWiki\SpecialPage\QueryPage {
	public function __construct() {
		parent::__construct( 'UnusedVideos' );
	}

	/**
	 * @inheritDoc
	 */
	protected function outputResults( $out, $skin, $dbr, $res, $num, $offset ) {
		if ( $num > 0 ) {
			$gallery = new VideoGallery();

			# $res might contain the whole 1,000 rows, so we read up to
			# $num [should update this to use a Pager]
			$i = 0;
			foreach ( $res as $row ) {
				$i++;
				$title = Title::makeTitle( NS_VIDEO, $row->title );
				$video = new Video( $title, $this->getContext() );

				$gallery->add( $video );
				if ( $i === $num ) {
					break;
				}
			}

			$out->addHTML( $gallery->toHTML() );
		}
	}

	/** @inheritDoc */
	public function getQueryInfo() {
		return [
			'tables' => [ 'video', 'linktarget', 'pagelinks' ],
			'fields' => [
				'namespace' => NS_VIDEO,
				'title' => 'video_name'
			],
			'conds' => [ 'pl_from' => null ],
			'join_conds' => [
				'linktarget' => [ 'LEFT JOIN', [ 'lt_namespace' => NS_VIDEO, 'lt_title = video_name' ] ],
				'pagelinks' => [ 'LEFT JOIN', 'pl_target_id = lt_id' ],
			],
		];
	}

	/**
	 * Gotta override this since it's abstract
	 *
	 * @param Skin $skin
	 * @param stdClass $result
	 * @return string
	 */
	public function formatResult( $skin, $result ) {
		return '';
	}

	/** @inheritDoc */
	public function isExpensive() {
		return true;
	}

	/** @inheritDoc */
	public function getOrderFields() {
		return [ 'title' ];
	}

	/** @inheritDoc */
	protected function getGroupName() {
		return 'maintenance';
	}
}
