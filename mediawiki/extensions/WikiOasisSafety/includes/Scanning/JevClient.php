<?php
declare( strict_types=1 );

namespace MediaWiki\Extension\WikiOasisSafety\Scanning;

use MediaWiki\Config\Config;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use StatusValue;

class JevClient {

	private string $url;
	private string $apiKey;
	private string $model;
	private int $timeout;

	public function __construct( ?Config $config = null ) {
		$config ??= MediaWikiServices::getInstance()->getMainConfig();

		$this->url = (string)$config->get( 'WikiOasisSafetyJevUrl' );
		$this->apiKey = (string)$config->get( 'WikiOasisSafetyOpenRouterApiKey' );
		$this->model = (string)$config->get( 'WikiOasisSafetyJevModel' );
		$this->timeout = (int)$config->get( 'WikiOasisSafetyJevTimeout' );
	}

	public function isConfigured(): bool {
		return $this->url !== '' && $this->apiKey !== '';
	}

	/**
	 * @param array<string, mixed> $state
	 * @param array<string, array<string, mixed>> $questions
	 * @return StatusValue Good with the decoded answers, keyed by question.
	 */
	public function ask( array $state, array $questions ): StatusValue {
		if ( !$this->isConfigured() ) {
			return StatusValue::newFatal( 'wikioasissafety-jev-unconfigured' );
		}

		$body = json_encode( [
			'model' => $this->model,
			'state' => $state,
			'questions' => $questions,
		], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );

		if ( $body === false ) {
			return StatusValue::newFatal( 'wikioasissafety-jev-badpayload' );
		}

		$request = MediaWikiServices::getInstance()->getHttpRequestFactory()->create(
			$this->url,
			[
				'method' => 'POST',
				'timeout' => $this->timeout,
				'postData' => $body,
			],
			__METHOD__
		);

		$request->setHeader( 'Authorization', 'Bearer ' . $this->apiKey );
		$request->setHeader( 'Content-Type', 'application/json' );
		$request->setHeader( 'Accept', 'application/json' );
		$request->setHeader( 'X-Title', 'WikiOasisSafety' );

		$started = microtime( true );
		$reached = $request->execute()->isOK();
		$code = $request->getStatus();
		$decoded = $reached ? json_decode( $request->getContent(), true ) : null;
		$answered = $reached && $code < 400 && is_array( $decoded ) && is_array( $decoded['answers'] ?? null );

		Metrics::request( microtime( true ) - $started, $answered ? 'ok' : ( $reached ? 'error' : 'unreachable' ) );

		if ( !$answered ) {
			LoggerFactory::getInstance( 'WikiOasisSafety' )->warning(
				'Jev did not answer a scan: HTTP {code}',
				[ 'code' => $code, 'reached' => $reached, 'model' => $this->model ]
			);

			return StatusValue::newFatal( 'wikioasissafety-jev-unreachable' );
		}

		if ( is_numeric( $decoded['usage']['cost'] ?? null ) ) {
			Metrics::cost( (float)$decoded['usage']['cost'] );
		}

		return StatusValue::newGood( $decoded['answers'] );
	}
}
