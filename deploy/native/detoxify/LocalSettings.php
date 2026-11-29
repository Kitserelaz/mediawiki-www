<?php

use MediaWiki\Extension\AbuseFilter\AbuseFilterServices;
use MediaWiki\Extension\AbuseFilter\Variables\VariableHolder;
use MediaWiki\RecentChanges\RecentChange;

require "$IP/LocalSettings.php";

$wgMessagesDirs['CloudWikiDetoxify'] = __DIR__ . '/i18n';
$wgHooks['AbuseFilter-builder'][] = static function ( array &$keywords ): void {
	$keywords['vars']['cloudwiki_detoxify_score'] = 'cloudwiki-detoxify-score';
};
$wgHooks['AbuseFilter-generateGenericVars'][] = static function (
	VariableHolder $variables, ?RecentChange $recentChange
) use ( $wgDBname ): void {
	if ( $recentChange === null && in_array( $wgDBname, [ 'metawiki', 'loginwiki', 'testwiki' ], true ) ) {
		$variables->setLazyLoadVar( 'cloudwiki_detoxify_score', 'cloudwiki-detoxify-score', [] );
	} else {
		$variables->setVar( 'cloudwiki_detoxify_score', null );
	}
};
$wgHooks['AbuseFilter-computeVariable'][] = static function (
	string $method, VariableHolder $variables, array $parameters, ?string &$result
): bool {
	if ( $method !== 'cloudwiki-detoxify-score' ) {
		return true;
	}
	$result = null;
	if ( !$variables->varIsSet( 'added_lines' ) ) {
		return false;
	}
	$text = AbuseFilterServices::getVariablesManager()->getVar( $variables, 'added_lines' )->toString();
	$text = trim( mb_strcut( $text, 0, 8192, 'UTF-8' ) );
	if ( $text === '' ) {
		return false;
	}

	// Score only on this host. A busy or unavailable service leaves the score unset.
	$socket = @stream_socket_client( 'unix:///run/cloudwiki-detoxify.sock', $error, $message, 0.03 );
	if ( $socket === false ) {
		return false;
	}
	try {
		$timeoutUs = 250000;
		stream_set_timeout( $socket, 0, $timeoutUs );
		$request = json_encode( [ 'text' => $text, 'deadline' => microtime( true ) + $timeoutUs / 1000000 ],
			JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE ) . "\n";
		if ( @fwrite( $socket, $request ) !== strlen( $request ) ) {
			return false;
		}
		$reply = @stream_get_line( $socket, 512, "\n" );
		if ( $reply !== false ) {
			$response = json_decode( $reply, true );
			$score = $response['score'] ?? null;
			if ( ( $response['model'] ?? null ) === 'detoxify-unbiased-small'
				&& is_int( $score ) && $score >= 0 && $score <= 1000
			) {
				$result = (string)$score;
			}
		}
	} finally {
		fclose( $socket );
	}
	return false;
};
