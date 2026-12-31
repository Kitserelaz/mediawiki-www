<?php
declare( strict_types=1 );

namespace MediaWiki\Extension\WikiOasisSafety\Scanning;

use MediaWiki\Config\Config;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;

class Alerts {

	private Config $config;

	public function __construct( ?Config $config = null ) {
		$this->config = $config ?? MediaWikiServices::getInstance()->getMainConfig();
	}

	/**
	 * @param array<string, mixed> $context
	 */
	public function vandalism( array $context, Verdict $verdict ): void {
		$slack = (string)$this->config->get( 'WikiOasisSafetySlackWebhook' );
		$discord = (string)$this->config->get( 'WikiOasisSafetyDiscordWebhook' );

		if ( $slack !== '' ) {
			$this->post( 'slack', $slack, [ 'text' => $this->slackText( $context, $verdict ) ] );
		}

		if ( $discord !== '' && !WikiPrivacy::isPrivate() ) {
			$this->post( 'discord', $discord, [
				'content' => $this->discordText( $context, $verdict ),
				'allowed_mentions' => [ 'parse' => [] ],
			] );
		}
	}

	/**
	 * @param array<string, mixed> $context
	 */
	private function headline( array $context ): string {
		return $context['mode'] === Scanner::MODE_PAGE
			? sprintf( 'Page may contain vandalism on %s', $context['wiki'] )
			: sprintf( 'Possible vandalism on %s', $context['wiki'] );
	}

	/**
	 * @param array<string, mixed> $context
	 */
	private function slackText( array $context, Verdict $verdict ): string {
		$escape = static fn ( ?string $text ): string => htmlspecialchars( (string)$text, ENT_NOQUOTES );
		$link = static fn ( string $url, string $label ): string => '<' . $url . '|' . $escape( $label ) . '>';

		$lines = [
			'*' . $escape( $this->headline( $context ) ) . '*',
			'Page: ' . $link( (string)$context['page_url'], (string)$context['title'] ),
			'Author: ' . $escape( $context['author'] ?? 'unknown' ),
			'Vandalism likelihood: ' . $this->percent( $verdict->vandalism ),
		];

		if ( $context['summary'] !== '' ) {
			$lines[] = 'Summary: ' . $escape( $this->shorten( (string)$context['summary'] ) );
		}

		$lines[] = $link(
			(string)$context['diff_url'],
			$context['mode'] === Scanner::MODE_PAGE ? 'View revision' : 'View diff'
		);

		return implode( "\n", $lines );
	}

	/**
	 * @param array<string, mixed> $context
	 */
	private function discordText( array $context, Verdict $verdict ): string {
		$escape = static fn ( ?string $text ): string => (string)preg_replace(
			'/([\\\\`*_~|>\[\]()#<@-])/',
			'\\\\$1',
			(string)$text
		);
		$link = static fn ( string $url, string $label ): string => '[' . $escape( $label ) . '](<' . $url . '>)';

		$lines = [
			'**' . $escape( $this->headline( $context ) ) . '**',
			'Page: ' . $link( (string)$context['page_url'], (string)$context['title'] ),
			'Author: ' . $escape( $context['author'] ?? 'unknown' ),
			'Vandalism likelihood: ' . $this->percent( $verdict->vandalism ),
		];

		if ( $context['summary'] !== '' ) {
			$lines[] = 'Summary: ' . $escape( $this->shorten( (string)$context['summary'] ) );
		}

		$lines[] = $link(
			(string)$context['diff_url'],
			$context['mode'] === Scanner::MODE_PAGE ? 'View revision' : 'View diff'
		);

		return mb_substr( implode( "\n", $lines ), 0, 2000 );
	}

	private function percent( float $probability ): string {
		return sprintf( '%d%%', (int)round( $probability * 100 ) );
	}

	private function shorten( string $text ): string {
		return mb_strlen( $text ) > 300 ? mb_substr( $text, 0, 299 ) . '…' : $text;
	}

	/**
	 * @param string $platform
	 * @param string $url
	 * @param array<string, mixed> $payload
	 */
	private function post( string $platform, string $url, array $payload ): void {
		$request = MediaWikiServices::getInstance()->getHttpRequestFactory()->create(
			$url,
			[
				'method' => 'POST',
				'timeout' => 10,
				'postData' => (string)json_encode( $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
			],
			__METHOD__
		);
		$request->setHeader( 'Content-Type', 'application/json' );

		$delivered = $request->execute()->isOK();

		Metrics::alert( $platform, $delivered );

		if ( !$delivered ) {
			LoggerFactory::getInstance( 'WikiOasisSafety' )->error(
				'A vandalism alert could not be delivered to {platform}: HTTP {code}',
				[ 'platform' => $platform, 'code' => $request->getStatus() ]
			);
		}
	}
}
