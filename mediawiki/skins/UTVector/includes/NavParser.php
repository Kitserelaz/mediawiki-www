<?php

namespace MediaWiki\Skins\UTVector;

use MediaWiki\Skin\Skin;

/** Build the desktop and mobile menus from Wiki-navigation or the wiki's normal sidebar. */
final class NavParser {
	public function __construct( private readonly Skin $skin ) {
	}

	public function parseNavbar(): array {
		$message = $this->skin->msg( 'wiki-navigation' )->inContentLanguage();
		if ( !$message->isDisabled() ) {
			$items = $this->parseMenu( $message->plain() );
			if ( $items ) {
				return $items;
			}
		}

		$menu = [];
		foreach ( $this->skin->buildSidebar() as $key => $links ) {
			if ( !$links || !is_array( $links ) || in_array( $key, [ 'TOOLBOX', 'LANGUAGES', 'SEARCH' ], true ) ) {
				continue;
			}
			$items = [];
			foreach ( $links as $link ) {
				if ( isset( $link['text'], $link['href'] ) && $link['href'] !== '' ) {
					$items[] = $this->item( $link );
				}
			}
			if ( $items ) {
				$menu[] = $this->heading( (string)$key, $items );
			}
		}
		return $menu;
	}

	private function heading( string $label, array $items = [] ): array {
		$msg = $this->skin->msg( $label );
		return [
			'text' => $msg->exists() ? $msg->text() : $label,
			'hasLink' => false, 'href' => '', 'target' => false, 'rel' => false,
			'items' => $items, 'hasItems' => (bool)$items,
		];
	}

	/** Supply missing fields explicitly so Mustache can't inherit a parent link. */
	private function item( array $link ): array {
		return [
			'text' => $link['text'], 'hasLink' => true, 'href' => $link['href'],
			'target' => $link['target'] ?? false, 'rel' => $link['rel'] ?? false,
			'items' => [], 'hasItems' => false,
		];
	}

	/** One star per level. Use "-|Label" for a heading without a link. */
	private function parseMenu( string $text ): array {
		$root = [ 'items' => [] ];
		$parents = [ &$root ];
		foreach ( explode( "\n", $text ) as $line ) {
			$depth = strspn( $line, '*' );
			if ( $depth < 1 || $depth > 6 || !isset( $parents[$depth - 1] ) ) {
				continue;
			}
			$parents = array_slice( $parents, 0, $depth );
			$parts = array_map( 'trim', explode( '|', substr( $line, $depth ), 2 ) );
			$target = $parts[0];
			$label = $parts[1] ?? $target;
			if ( $target === '' || $label === '' ) {
				continue;
			}
			if ( $target === '-' ) {
				$item = $this->heading( $label );
			} else {
				// Let core resolve message keys, page titles, allowed protocols and external link attributes.
				$bar = [];
				$this->skin->addToSidebarPlain( $bar, "* menu\n** $target|$label" );
				if ( empty( $bar['menu'][0]['href'] ) ) {
					continue;
				}
				$item = $this->item( $bar['menu'][0] );
			}
			$parent = &$parents[$depth - 1];
			$parent['hasItems'] = true;
			$parent['items'][] = $item;
			$parents[$depth] = &$parent['items'][array_key_last( $parent['items'] )];
		}
		return $root['items'];
	}
}
