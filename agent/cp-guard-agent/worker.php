<?php
/**
 * ClassicPress Guard Agent: command endpoint for ClassicPress Manager.
 *
 * Runs WITHOUT loading WordPress, so it keeps working while core files are
 * being replaced. Every request must carry an HMAC-SHA256 signature made with
 * this site's key, a timestamp within 5 minutes, and a nonce never used before.
 *
 * Plugin actions are the exception: they use WordPress's own updater, so for
 * those (and only after the signature checks out) WordPress is loaded here.
 *
 * @package ClassicPressGuardAgent
 * @license GPL-2.0-or-later
 */

header( 'Content-Type: application/json; charset=utf-8' );
header( 'Cache-Control: no-store' );
header( 'X-Robots-Tag: noindex, nofollow' );

require __DIR__ . '/includes/class-cpga-core.php';

function cpga_reply( $code, array $payload, $core = null ) {
	// Drop anything WordPress or a plugin printed, so the reply stays clean JSON.
	while ( ob_get_level() > 0 ) {
		ob_end_clean();
	}
	$body = json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
	if ( ! headers_sent() ) {
		header( 'Content-Type: application/json; charset=utf-8' );
		if ( $core && ! empty( $payload['ok'] ) ) {
			header( 'X-CPGA-Signature: ' . $core->sign( $body ) );
		}
		http_response_code( $code );
	}
	echo $body;
	exit;
}

// Variables here are global once WordPress loads, so they carry a prefix.
$cpga_core = null;
try {
	if ( 'POST' !== ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) ) {
		cpga_reply( 405, array( 'ok' => false, 'error' => 'ClassicPress Guard Agent is installed. This address only accepts signed requests from ClassicPress Manager.' ) );
	}
	$cpga_core    = CPGA_Core::locate();
	$cpga_body    = (string) file_get_contents( 'php://input' );
	$cpga_sig     = isset( $_SERVER['HTTP_X_CPGA_SIGNATURE'] ) ? $_SERVER['HTTP_X_CPGA_SIGNATURE'] : '';
	$cpga_request = $cpga_core->verify_request( $cpga_body, $cpga_sig );
	$cpga_action  = (string) $cpga_request['action'];
	$cpga_params  = isset( $cpga_request['params'] ) && is_array( $cpga_request['params'] ) ? $cpga_request['params'] : array();

	@set_time_limit( 0 );
	ignore_user_abort( true );

	if ( CPGA_Core::needs_wordpress( $cpga_action ) ) {
		// Load WordPress here, at the top level: wp-config.php must run in global scope.
		// File changes are allowed for this one signed request only; the guard block in
		// wp-config.php defines DISALLOW_FILE_MODS only when it isn't defined yet, so the
		// lock itself stays as it is. WP_ADMIN lets plugins register their update checks.
		if ( ! defined( 'DISALLOW_FILE_MODS' ) ) {
			define( 'DISALLOW_FILE_MODS', false );
		}
		if ( ! defined( 'WP_ADMIN' ) ) {
			define( 'WP_ADMIN', true );
		}
		ob_start();
		require_once $cpga_core->root . '/wp-load.php';
	}

	$cpga_result = $cpga_core->dispatch( $cpga_action, $cpga_params );
	cpga_reply( 200, array( 'ok' => true, 'result' => $cpga_result, 'log' => $cpga_core->run_log ), $cpga_core );
} catch ( CPGA_Auth_Error $e ) {
	if ( $cpga_core ) {
		$cpga_core->guard_log( 'Rejected a manager request: ' . $e->getMessage() . ' | ip: ' . ( isset( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : '-' ) );
	}
	cpga_reply( 403, array( 'ok' => false, 'error' => $e->getMessage() ) );
} catch ( Throwable $e ) {
	cpga_reply( 500, array( 'ok' => false, 'error' => $e->getMessage(), 'log' => $cpga_core ? $cpga_core->run_log : array() ) );
}
