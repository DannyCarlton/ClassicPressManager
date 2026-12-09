<?php
/**
 * ClassicPress Guard Agent: command endpoint for ClassicPress Manager.
 *
 * Runs WITHOUT loading WordPress, so it keeps working while core files are
 * being replaced. Every request must carry an HMAC-SHA256 signature made with
 * this site's key, a timestamp within 5 minutes, and a nonce never used before.
 *
 * @package ClassicPressGuardAgent
 * @license GPL-2.0-or-later
 */

header( 'Content-Type: application/json; charset=utf-8' );
header( 'Cache-Control: no-store' );
header( 'X-Robots-Tag: noindex, nofollow' );

require __DIR__ . '/includes/class-cpga-core.php';

function cpga_reply( $code, array $payload, $core = null ) {
	$body = json_encode( $payload, JSON_UNESCAPED_SLASHES );
	if ( $core && ! empty( $payload['ok'] ) ) {
		header( 'X-CPGA-Signature: ' . $core->sign( $body ) );
	}
	http_response_code( $code );
	echo $body;
	exit;
}

$core = null;
try {
	if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) ) {
		cpga_reply( 405, array( 'ok' => false, 'error' => 'ClassicPress Guard Agent is installed. This address only accepts signed requests from ClassicPress Manager.' ) );
	}
	$core    = CPGA_Core::locate();
	$body    = (string) file_get_contents( 'php://input' );
	$sig     = isset( $_SERVER['HTTP_X_CPGA_SIGNATURE'] ) ? $_SERVER['HTTP_X_CPGA_SIGNATURE'] : '';
	$request = $core->verify_request( $body, $sig );

	@set_time_limit( 0 );
	ignore_user_abort( true );

	$result = $core->dispatch( (string) $request['action'], isset( $request['params'] ) && is_array( $request['params'] ) ? $request['params'] : array() );
	cpga_reply( 200, array( 'ok' => true, 'result' => $result, 'log' => $core->run_log ), $core );
} catch ( CPGA_Auth_Error $e ) {
	if ( $core ) {
		$core->guard_log( 'Rejected a manager request: ' . $e->getMessage() . ' | ip: ' . ( isset( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : '-' ) );
	}
	cpga_reply( 403, array( 'ok' => false, 'error' => $e->getMessage() ) );
} catch ( Throwable $e ) {
	cpga_reply( 500, array( 'ok' => false, 'error' => $e->getMessage(), 'log' => $core ? $core->run_log : array() ) );
}
