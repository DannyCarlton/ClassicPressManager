<?php
/**
 * ClassicPress Manager: shared functions for index.php and check.php.
 *
 * @package ClassicPressManager
 * @author  Carlton Web Development
 * @license GPL-2.0-or-later
 * @link    https://github.com/DannyCarlton/ClassicPressManager
 */

define( 'CPM_VERSION', '1.1.0' );
define( 'CPM_ROOT', dirname( __DIR__ ) );

/** An error reported by a site's agent, with the agent's step log. */
class CPM_Agent_Error extends RuntimeException {
	public $agent_log = array();
}

require_once __DIR__ . '/store.php';

/* ----------------------------------------------------------------------
 * Configuration
 * -------------------------------------------------------------------- */

function cpm_config_defaults() {
	return array(
		'password_hash' => '',
		'storage'       => 'files',
		'data_dir'      => str_replace( '\\', '/', CPM_ROOT ) . '/data',
		'sqlite_file'   => '',
		'db'            => array( 'host' => 'localhost', 'port' => '', 'name' => '', 'user' => '', 'pass' => '', 'prefix' => 'cpm_' ),
		'timezone'      => 'America/Chicago',
		'unlock_hours'  => 4,
		'verify_ssl'    => true,
		'ca_bundle'     => '',
		'alert_email'   => '',
		'alert_from'    => '',
	);
}

function cpm_config( $key = null ) {
	static $cfg = null;
	if ( null === $cfg ) {
		$file = CPM_ROOT . '/config.php';
		$cfg  = is_file( $file ) ? array_merge( cpm_config_defaults(), (array) require $file ) : cpm_config_defaults();
		$cfg['configured'] = is_file( $file ) && '' !== $cfg['password_hash'];
		@date_default_timezone_set( $cfg['timezone'] );
	}
	return null === $key ? $cfg : ( isset( $cfg[ $key ] ) ? $cfg[ $key ] : null );
}

function cpm_data_dir() {
	$dir = rtrim( str_replace( '\\', '/', cpm_config( 'data_dir' ) ), '/' );
	cpm_protect_dir( $dir );
	return $dir;
}

/** @return CPM_Store */
function cpm_store() {
	static $store = null;
	if ( null === $store ) {
		$store = CPM_Store::make( cpm_config() );
	}
	return $store;
}

/* ----------------------------------------------------------------------
 * Sites and log (wrappers around the chosen storage)
 * -------------------------------------------------------------------- */

function cpm_sites() {
	return cpm_store()->sites();
}

function cpm_save_site( $id, array $site ) {
	cpm_store()->save_site( $id, $site );
}

function cpm_delete_site( $id ) {
	cpm_store()->delete_site( $id );
}

function cpm_log( $message ) {
	cpm_store()->log( $message );
}

function cpm_log_tail( $n = 40 ) {
	return cpm_store()->log_tail( $n );
}

/* ----------------------------------------------------------------------
 * Protection settings (kept in the chosen storage, edited on the page)
 * -------------------------------------------------------------------- */

function cpm_settings() {
	return array_merge(
		array(
			// Plugins that must never load on any site. imunify-security is the host plugin
			// that was installed around the time sites were turned back into WordPress.
			'blocked_plugins' => array( 'imunify-security' ),
			// Convert a managed site back to ClassicPress as soon as the scheduled check
			// finds it turned into WordPress (at most one try per site per hour).
			'auto_reconvert'  => false,
		),
		(array) cpm_store()->get( 'settings', array() )
	);
}

function cpm_save_settings( array $settings ) {
	cpm_store()->set( 'settings', $settings );
}

/** Turn text (one slug per line or comma-separated) into a clean list of plugin folder names. */
function cpm_clean_slugs( $text ) {
	$out = array();
	foreach ( preg_split( '/[\s,]+/', strtolower( (string) $text ) ) as $slug ) {
		if ( preg_match( '/^[a-z0-9][a-z0-9._-]*$/', $slug ) && 0 !== strpos( $slug, 'cp-guard-agent' ) ) {
			$out[] = $slug;
		}
	}
	return array_values( array_unique( $out ) );
}

/* ----------------------------------------------------------------------
 * HTTP
 * -------------------------------------------------------------------- */

function cpm_http( $url, array $opt = array() ) {
	if ( ! function_exists( 'curl_init' ) ) {
		throw new RuntimeException( 'PHP curl extension is missing on the manager.' );
	}
	$headers = array();
	$ch      = curl_init( $url );
	$set     = array(
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => true,
		CURLOPT_MAXREDIRS      => 5,
		CURLOPT_CONNECTTIMEOUT => 20,
		CURLOPT_TIMEOUT        => isset( $opt['timeout'] ) ? (int) $opt['timeout'] : 60,
		CURLOPT_USERAGENT      => 'ClassicPress-Manager/' . CPM_VERSION,
		CURLOPT_HTTPHEADER     => isset( $opt['headers'] ) ? $opt['headers'] : array(),
		CURLOPT_SSL_VERIFYPEER => (bool) cpm_config( 'verify_ssl' ),
		CURLOPT_SSL_VERIFYHOST => cpm_config( 'verify_ssl' ) ? 2 : 0,
		CURLOPT_HEADERFUNCTION => function ( $ch, $line ) use ( &$headers ) {
			$parts = explode( ':', $line, 2 );
			if ( 2 === count( $parts ) ) {
				$headers[ strtolower( trim( $parts[0] ) ) ] = trim( $parts[1] );
			}
			return strlen( $line );
		},
	);
	if ( cpm_config( 'ca_bundle' ) ) {
		$set[ CURLOPT_CAINFO ] = cpm_config( 'ca_bundle' );
	}
	if ( isset( $opt['body'] ) ) {
		$set[ CURLOPT_POST ]       = true;
		$set[ CURLOPT_POSTFIELDS ] = $opt['body'];
	}
	curl_setopt_array( $ch, $set );
	$body = curl_exec( $ch );
	$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
	$err  = curl_error( $ch );
	curl_close( $ch );
	if ( false === $body && $err && false !== stripos( $err, 'certificate' ) ) {
		$err .= ' (PHP on this computer cannot check HTTPS certificates. Set ca_bundle in config.php to a cacert.pem file; see README.)';
	}
	return array( 'code' => $code, 'body' => false === $body ? '' : $body, 'error' => false === $body ? $err : '', 'headers' => $headers );
}

/* ----------------------------------------------------------------------
 * Agents
 * -------------------------------------------------------------------- */

/** Decode the key shown under Tools > ClassicPress Guard on a site. */
function cpm_parse_connection( $text ) {
	$text = trim( preg_replace( '/\s+/', '', (string) $text ) );
	if ( 0 !== strpos( $text, 'cpga1.' ) ) {
		throw new RuntimeException( 'That is not a ClassicPress Guard connection key (it should start with cpga1.).' );
	}
	$json = base64_decode( strtr( substr( $text, 6 ), '-_', '+/' ) );
	$data = json_decode( (string) $json, true );
	if ( empty( $data['w'] ) || empty( $data['k'] ) || ! preg_match( '/^[0-9a-f]{64}$/', $data['k'] ) || ! preg_match( '~^https?://~', $data['w'] ) ) {
		throw new RuntimeException( 'The connection key is damaged. Copy it again from the site.' );
	}
	return array(
		'worker' => $data['w'],
		'key'    => $data['k'],
		'url'    => isset( $data['u'] ) ? $data['u'] : '',
		'name'   => isset( $data['n'] ) ? $data['n'] : '',
	);
}

/** Send a signed command to a site's agent. Returns array( result, log ). */
function cpm_call( array $site, $action, array $params = array(), $timeout = 60 ) {
	$body = json_encode( array(
		'action' => $action,
		'params' => $params,
		'ts'     => time(),
		'nonce'  => bin2hex( random_bytes( 16 ) ),
	), JSON_UNESCAPED_SLASHES );
	$r = cpm_http( $site['worker'], array(
		'body'    => $body,
		'timeout' => $timeout,
		'headers' => array( 'Content-Type: application/json', 'X-CPGA-Signature: ' . hash_hmac( 'sha256', $body, $site['key'] ) ),
	) );
	if ( $r['error'] ) {
		throw new RuntimeException( 'Could not reach the agent: ' . $r['error'] );
	}
	$j = json_decode( $r['body'], true );
	if ( ! is_array( $j ) ) {
		throw new RuntimeException( 'The agent answered HTTP ' . $r['code'] . ' with something that is not agent data: ' . substr( trim( strip_tags( $r['body'] ) ), 0, 200 ) );
	}
	if ( empty( $j['ok'] ) ) {
		$err = new CPM_Agent_Error( 'Agent: ' . ( isset( $j['error'] ) ? $j['error'] : 'unknown error' ) );
		$err->agent_log = isset( $j['log'] ) ? (array) $j['log'] : array();
		throw $err;
	}
	$sig = isset( $r['headers']['x-cpga-signature'] ) ? $r['headers']['x-cpga-signature'] : '';
	if ( ! hash_equals( hash_hmac( 'sha256', $r['body'], $site['key'] ), $sig ) ) {
		throw new RuntimeException( 'The reply did not carry this site\'s signature, so it was ignored.' );
	}
	return array( 'result' => $j['result'], 'log' => isset( $j['log'] ) ? (array) $j['log'] : array() );
}

/* ----------------------------------------------------------------------
 * ClassicPress releases
 * -------------------------------------------------------------------- */

/** Latest ClassicPress release from GitHub, cached for an hour. */
function cpm_release( $force = false ) {
	$cached = cpm_store()->get( 'release' );
	if ( ! $force && $cached && $cached['checked'] > time() - 3600 ) {
		return $cached;
	}
	$r = cpm_http( 'https://api.github.com/repos/ClassicPress/ClassicPress-release/releases/latest', array(
		'timeout' => 30,
		'headers' => array( 'Accept: application/vnd.github+json' ),
	) );
	$j = json_decode( $r['body'], true );
	if ( 200 !== $r['code'] || empty( $j['tag_name'] ) || empty( $j['zipball_url'] ) ) {
		if ( $cached ) {
			return $cached;
		}
		throw new RuntimeException( 'Could not get the latest ClassicPress release from GitHub: ' . ( $r['error'] ? $r['error'] : 'HTTP ' . $r['code'] ) );
	}
	$release = array(
		'version'   => ltrim( $j['tag_name'], 'vV' ),
		'package'   => $j['zipball_url'],
		'published' => isset( $j['published_at'] ) ? $j['published_at'] : '',
		'notes_url' => isset( $j['html_url'] ) ? $j['html_url'] : '',
		'checked'   => time(),
		'wp'        => $cached && isset( $cached['wp'], $cached['version'] ) && $cached['version'] === ltrim( $j['tag_name'], 'vV' ) ? $cached['wp'] : null,
		'db'        => $cached && isset( $cached['db'], $cached['version'] ) && $cached['version'] === ltrim( $j['tag_name'], 'vV' ) ? $cached['db'] : null,
	);
	// The WordPress version this ClassicPress reports and its database version, read from
	// version.php in the release, so plugin checks and the database check have something to compare to.
	if ( ! $release['wp'] ) {
		$v = cpm_http( 'https://raw.githubusercontent.com/ClassicPress/ClassicPress-release/' . rawurlencode( $j['tag_name'] ) . '/wp-includes/version.php', array( 'timeout' => 30 ) );
		if ( 200 === $v['code'] ) {
			$release['wp'] = preg_match( '/\$wp_version\s*=\s*[\'"]([^\'"]+)/', $v['body'], $m ) ? $m[1] : null;
			$release['db'] = preg_match( '/\$wp_db_version\s*=\s*(\d+)/', $v['body'], $m ) ? (int) $m[1] : null;
		}
	}
	cpm_store()->set( 'release', $release );
	return $release;
}

/* ----------------------------------------------------------------------
 * Status and alerts
 * -------------------------------------------------------------------- */

/** Ask a site for its status, store it, and return any new alerts. */
function cpm_refresh( $id ) {
	$sites = cpm_sites();
	if ( ! isset( $sites[ $id ] ) ) {
		throw new RuntimeException( 'Unknown site.' );
	}
	$site = $sites[ $id ];
	try {
		$rel = cpm_release();
	} catch ( Exception $e ) {
		$rel = null;
	}
	$out    = cpm_call( $site, 'status', array( 'target_wp' => $rel ? $rel['wp'] : null ) );
	$st     = $out['result'];
	$prev   = isset( $site['status'] ) ? $site['status'] : null;
	$alerts = array();

	// Keep the site's blocked-plugin list the same as the manager's (agents before 1.1 don't have one).
	$want = cpm_settings()['blocked_plugins'];
	if ( isset( $st['blocked'] ) ) {
		$have = $st['blocked']['list'];
		sort( $want );
		sort( $have );
		if ( $want !== $have || $st['blocked']['present'] ) {
			if ( $st['blocked']['present'] ) {
				$alerts[] = 'Blocked plugin(s) found in wp-content/plugins again: ' . implode( ', ', $st['blocked']['present'] ) . '. Moved them to quarantine.';
			}
			$st['blocked'] = cpm_call( $site, 'set_blocked', array( 'slugs' => $want ) )['result'];
		}
	}

	if ( $prev && 'ClassicPress' === $prev['software'] && 'WordPress' === $st['software'] ) {
		$alerts[] = 'Was ClassicPress ' . $prev['cp_version'] . ', is now WordPress ' . $st['wp_version'] . '. Something replaced the core files (version.php changed ' . date( 'M j g:i a', (int) $st['version_changed'] ) . ').';
	}
	if ( ! empty( $site['managed'] ) && in_array( $st['lock']['state'], array( 'partial', 'none' ), true ) ) {
		$alerts[] = 'Lock is broken (' . cpm_lock_detail( $st['lock'] ) . ').';
	}
	$seen = isset( $site['guard_seen'] ) ? (int) $site['guard_seen'] : 0;
	if ( $st['guard_log_count'] > $seen && $seen > 0 ) {
		$new = array_slice( $st['guard_log_tail'], - min( 50, $st['guard_log_count'] - $seen ) );
		foreach ( $new as $line ) {
			if ( false !== strpos( $line, 'BLOCKED' ) || false !== strpos( $line, 'despite the lock' ) || false !== strpos( $line, 'Rejected' ) || false !== strpos( $line, 'QUARANTINED' ) ) {
				$alerts[] = 'Guard log: ' . $line;
			}
		}
	}

	$site['status']     = $st;
	$site['checked']    = time();
	$site['error']      = null;
	$site['guard_seen'] = $st['guard_log_count'];
	if ( $st['name'] ) {
		$site['label'] = $st['name'];
	}
	if ( $st['home'] ) {
		$site['url'] = $st['home'];
	}
	foreach ( $alerts as $a ) {
		$site['alerts'][] = array( 'time' => time(), 'text' => $a );
		cpm_log( $site['label'] . ': ALERT ' . $a );
	}
	if ( ! empty( $site['alerts'] ) ) {
		$site['alerts'] = array_slice( $site['alerts'], -20 );
	}
	cpm_save_site( $id, $site );
	return $alerts;
}

function cpm_lock_detail( array $lock ) {
	$bits = array();
	$bits[] = 'wp-config.php settings: ' . ( $lock['guard'] ? $lock['guard'] : 'missing' );
	$bits[] = 'guard plugin: ' . ( $lock['mu'] ? 'ok' : 'missing or out of date' );
	$bits[] = 'core read-only: ' . ( $lock['core_readonly'] ? 'yes' : 'no' );
	return implode( ', ', $bits );
}

/**
 * Convert to (or update) ClassicPress, run the database upgrade, verify, lock.
 * Returns the step log.
 */
function cpm_install( $id ) {
	$sites = cpm_sites();
	$site  = $sites[ $id ];
	$rel   = cpm_release( true );
	$log   = array();

	$out = cpm_call( $site, 'install_core', array( 'package' => $rel['package'], 'expect_cp' => $rel['version'] ), 900 );
	$log = array_merge( $log, $out['log'] );

	// Database upgrade: the same screen you'd click through, loaded by the manager.
	// PHP's opcode cache on the host may serve the old core for a few seconds after
	// the swap, so wait first, and try once more if the version still doesn't match.
	$st  = cpm_call( $site, 'status' )['result'];
	$url = rtrim( $st['site_url'] ? $st['site_url'] : $site['url'], '/' );
	foreach ( array( 5, 30 ) as $attempt => $wait ) {
		sleep( $wait );
		$r     = cpm_http( $url . '/wp-admin/upgrade.php?step=1', array( 'timeout' => 300 ) );
		$log[] = 'Ran the database update (' . $url . '/wp-admin/upgrade.php, HTTP ' . $r['code'] . ( $r['error'] ? ', ' . $r['error'] : '' ) . ').';
		$st    = cpm_call( $site, 'status' )['result'];
		if ( (int) $st['db_option'] === (int) $st['db_files'] ) {
			break;
		}
		if ( 0 === $attempt ) {
			$log[] = 'Database version not updated yet; waiting 30 seconds for the server\'s PHP cache and trying again.';
		}
	}

	if ( $st['db_option'] && $st['db_files'] && (int) $st['db_option'] === (int) $st['db_files'] ) {
		$log[] = 'Database version is ' . $st['db_option'] . ', which matches ClassicPress ' . $st['cp_version'] . '.';
	} else {
		$log[] = 'WARNING: database version is ' . var_export( $st['db_option'], true ) . ' but ClassicPress expects ' . $st['db_files'] . '. Open ' . $url . '/wp-admin/upgrade.php in a browser and click the update button, then click Lock.';
	}

	$out = cpm_call( $site, 'lock' );
	$log = array_merge( $log, $out['log'] );

	$sites           = cpm_sites();
	$site            = $sites[ $id ];
	$site['managed'] = true;
	cpm_save_site( $id, $site );
	cpm_refresh( $id );
	foreach ( $log as $line ) {
		cpm_log( $site['label'] . ': ' . $line );
	}
	return $log;
}

/* ----------------------------------------------------------------------
 * Agent plugin download
 * -------------------------------------------------------------------- */

function cpm_build_agent_zip() {
	if ( ! class_exists( 'ZipArchive' ) ) {
		throw new RuntimeException( 'PHP zip extension is missing on this computer. Zip the agent/cp-guard-agent folder by hand instead.' );
	}
	$src = CPM_ROOT . '/agent/cp-guard-agent';
	$zip = cpm_data_dir() . '/cp-guard-agent.zip';
	@unlink( $zip );
	$z = new ZipArchive();
	if ( true !== $z->open( $zip, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
		throw new RuntimeException( 'Could not create ' . $zip );
	}
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $src, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $file ) {
		$rel = 'cp-guard-agent/' . str_replace( '\\', '/', substr( $file->getPathname(), strlen( $src ) + 1 ) );
		$z->addFile( $file->getPathname(), $rel );
	}
	$z->close();
	return $zip;
}

/* ----------------------------------------------------------------------
 * Alerts by email
 * -------------------------------------------------------------------- */

function cpm_send_alerts( array $lines ) {
	$to = cpm_config( 'alert_email' );
	if ( ! $to || ! $lines ) {
		return false;
	}
	$headers = cpm_config( 'alert_from' ) ? 'From: ' . cpm_config( 'alert_from' ) . "\r\n" : '';
	return @mail( $to, 'ClassicPress Manager: ' . count( $lines ) . ' alert(s)', implode( "\n\n", $lines ), $headers );
}
