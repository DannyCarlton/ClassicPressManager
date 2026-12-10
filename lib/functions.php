<?php
/**
 * ClassicPress Manager: shared functions for index.php and check.php.
 *
 * @package ClassicPressManager
 * @author  Danny Carlton <https://dannycarlton.com>
 * @license GPL-2.0-or-later
 * @link    https://github.com/DannyCarlton/ClassicPressManager
 */

define( 'CPM_VERSION', '1.3.3' );
define( 'CPM_ROOT', dirname( __DIR__ ) );
define( 'DAY_SECONDS_CPM', 86400 );

/** An error reported by a site's agent, with the agent's step log. */
class CPM_Agent_Error extends RuntimeException {
	public $agent_log = array();
}

/** A plugin update broke the site or cut it off (the old version was put back, or that was tried). */
class CPM_Site_Broken extends RuntimeException {}

require_once __DIR__ . '/store.php';
require_once __DIR__ . '/update.php';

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
		'network'       => 'auto',
		'update_repo'   => 'DannyCarlton/ClassicPressManager',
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

/** Every site, in the order set on the page (sites not placed yet follow, by name). */
function cpm_sites() {
	return cpm_order_sites( cpm_store()->sites() );
}

/** Put sites (id => site, by name) in the saved order. */
function cpm_order_sites( array $sites ) {
	$order = cpm_store()->get( 'site_order', array() );
	if ( ! is_array( $order ) || ! $order ) {
		return $sites;
	}
	$out = array();
	foreach ( $order as $sid ) {
		if ( is_string( $sid ) && isset( $sites[ $sid ] ) ) {
			$out[ $sid ] = $sites[ $sid ];
			unset( $sites[ $sid ] );
		}
	}
	return $out + $sites;
}

/**
 * Save the order of the sites. Unknown ids are dropped; sites the list leaves out keep
 * their places after the ones it names. Returns the saved order.
 */
function cpm_save_site_order( array $ids ) {
	$sites = cpm_store()->sites();
	$order = array();
	foreach ( $ids as $sid ) {
		$sid = (string) $sid;
		if ( isset( $sites[ $sid ] ) && ! in_array( $sid, $order, true ) ) {
			$order[] = $sid;
		}
	}
	foreach ( array_keys( cpm_order_sites( $sites ) ) as $sid ) {
		if ( ! in_array( (string) $sid, $order, true ) ) {
			$order[] = (string) $sid;
		}
	}
	cpm_store()->set( 'site_order', $order );
	return $order;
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
 * Where the manager runs: private network (home/office) or public server
 * -------------------------------------------------------------------- */

function cpm_is_private_ip( $ip ) {
	if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
		return false;
	}
	// Private (10/8, 172.16/12, 192.168/16, fc00::/7) or reserved (127/8, ::1, 169.254/16 ...).
	return false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
}

/** True inside the Docker image, which sets CPM_DOCKER. */
function cpm_in_docker() {
	return (bool) getenv( 'CPM_DOCKER' );
}

/**
 * In Docker: minutes between the container's scheduled checks (CPM_CHECK_MINUTES; 0 = off),
 * read the same way docker/entrypoint.sh reads it (anything but a whole number means 15).
 */
function cpm_docker_check_minutes() {
	$m = (string) getenv( 'CPM_CHECK_MINUTES' );
	return ctype_digit( $m ) ? (int) $m : 15;
}

/**
 * 'local' when both this server's address and the address its name resolves to are private,
 * otherwise 'public'. config.php 'network' => 'local' or 'public' overrides the guess, and
 * so does the CPM_NETWORK environment variable (set in docker-compose.yml).
 *
 * In Docker the addresses are the container's own and say nothing about where the host is,
 * so without config.php or CPM_NETWORK the answer is 'unset' and the page asks for it.
 */
function cpm_network() {
	$forced = cpm_config( 'network' );
	if ( in_array( $forced, array( 'local', 'public' ), true ) ) {
		return array( 'type' => $forced, 'why' => 'set in config.php' );
	}
	$env = strtolower( trim( (string) getenv( 'CPM_NETWORK' ) ) );
	if ( in_array( $env, array( 'local', 'public' ), true ) ) {
		return array( 'type' => $env, 'why' => 'set by CPM_NETWORK in docker-compose.yml' );
	}
	if ( cpm_in_docker() ) {
		return array( 'type' => 'unset', 'why' => 'CPM_NETWORK isn\'t set in docker-compose.yml' );
	}
	$addr = isset( $_SERVER['SERVER_ADDR'] ) ? (string) $_SERVER['SERVER_ADDR'] : '';
	$host = isset( $_SERVER['HTTP_HOST'] ) ? trim( preg_replace( '/:\d+$/', '', (string) $_SERVER['HTTP_HOST'] ), '[]' ) : '';
	$ip   = filter_var( $host, FILTER_VALIDATE_IP ) ? $host : ( '' !== $host ? gethostbyname( $host ) : '' );
	if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
		$ip = ''; // name didn't resolve
	}
	$where = 'this server is ' . ( $addr ? $addr : 'unknown' ) . ( $host ? ', and ' . $host . ' points to ' . ( $ip ? $ip : 'nothing this server can look up' ) : '' );
	// Local when whatever we can see is private: some servers don't report their own address,
	// and some names can't be looked up from the server itself.
	$addr_ok = '' === $addr || cpm_is_private_ip( $addr );
	$ip_ok   = '' === $ip || cpm_is_private_ip( $ip );
	if ( ( '' !== $addr || '' !== $ip ) && $addr_ok && $ip_ok ) {
		return array( 'type' => 'local', 'why' => $where );
	}
	return array( 'type' => 'public', 'why' => $where );
}

/* ----------------------------------------------------------------------
 * HTTP and HTTPS certificates
 *
 * Certificates are checked against ca_bundle from config.php when it is set.
 * Otherwise the manager tries PHP's own list (curl.cainfo in php.ini, or the
 * system's), then the list shipped in lib/cacert.pem, and remembers which one works.
 *
 * A site whose certificate wasn't issued by a public authority (a local test site,
 * mkcert, a self-signed certificate) can be trusted from its row on the page. The
 * manager then accepts that certificate's public key for that site and nothing else
 * (key pinning), and reports it if the key ever changes.
 * -------------------------------------------------------------------- */

/** An HTTPS certificate the manager won't accept. $kind is 'untrusted' or 'changed'. */
class CPM_Cert_Error extends RuntimeException {
	public $kind = 'untrusted';
}

/** The certificate list shipped with the manager, or '' when it's missing. */
function cpm_bundled_ca() {
	$file = CPM_ROOT . '/lib/cacert.pem';
	return is_file( $file ) ? $file : '';
}

/** Certificate lists to try, in order. null means PHP's own setting. */
function cpm_ca_choices() {
	if ( cpm_config( 'ca_bundle' ) ) {
		return array( (string) cpm_config( 'ca_bundle' ) );
	}
	if ( ! cpm_bundled_ca() ) {
		return array( null );
	}
	return 'bundled' === cpm_store()->get( 'ca_source' ) ? array( cpm_bundled_ca(), null ) : array( null, cpm_bundled_ca() );
}

/** "host:port" of a URL, for matching a trusted certificate to the address it belongs to. */
function cpm_host_port( $url ) {
	$p = parse_url( (string) $url );
	if ( empty( $p['host'] ) ) {
		return '';
	}
	$port = isset( $p['port'] ) ? (int) $p['port'] : ( isset( $p['scheme'] ) && 'http' === strtolower( $p['scheme'] ) ? 80 : 443 );
	return strtolower( trim( $p['host'], '[]' ) ) . ':' . $port;
}

/** Options that make cpm_http() accept a site's trusted certificate, for URLs on that site's address. */
function cpm_site_tls( array $site, $url ) {
	if ( ! empty( $site['pin'] ) && ! empty( $site['pin_host'] ) && cpm_host_port( $url ) === $site['pin_host'] ) {
		return array( 'pin' => $site['pin'] );
	}
	return array();
}

/**
 * One request. Returns code, body, error, errno, headers, and 'cert' when the
 * request failed over the certificate: 'untrusted', 'changed' (a trusted key no
 * longer matches) or 'list' (the certificate list file can't be read).
 *
 * $opt: timeout, headers, body, pin ('sha256//...': accept only this public key),
 * site (true for calls to a managed site, which changes the wording of certificate errors).
 */
function cpm_http( $url, array $opt = array() ) {
	if ( ! function_exists( 'curl_init' ) ) {
		throw new RuntimeException( 'PHP curl extension is missing on the manager.' );
	}
	$verify = (bool) cpm_config( 'verify_ssl' );
	$pin    = isset( $opt['pin'] ) ? (string) $opt['pin'] : '';
	if ( $pin || ! $verify || 0 !== stripos( $url, 'https://' ) ) {
		$r = cpm_http_once( $url, $opt, array( 'verify' => $verify, 'pin' => $pin, 'ca' => cpm_config( 'ca_bundle' ) ) );
	} else {
		$choices = cpm_ca_choices();
		$failed  = false;
		foreach ( $choices as $ca ) {
			$r = cpm_http_once( $url, $opt, array( 'verify' => true, 'pin' => '', 'ca' => $ca ) );
			if ( ! in_array( $r['errno'], array( 51, 60, 77 ), true ) ) {
				// After a certificate failure, remember which list worked so later calls start with it.
				if ( $failed && count( $choices ) > 1 && '' === $r['error'] ) {
					cpm_store()->set( 'ca_source', null === $ca ? 'php' : 'bundled' );
				}
				break;
			}
			$failed = true;
		}
	}

	$host = parse_url( $url, PHP_URL_HOST );
	if ( 90 === $r['errno'] ) {
		$r['cert']  = 'changed';
		$r['error'] = 'The HTTPS certificate for ' . $host . ' has changed since you trusted it (' . $r['error'] . ').';
	} elseif ( 77 === $r['errno'] ) {
		$r['cert']  = 'list';
		$r['error'] .= ' (The certificate list file can\'t be read. Check ca_bundle in config.php.)';
	} elseif ( in_array( $r['errno'], array( 51, 60 ), true ) ) {
		$r['cert'] = 'untrusted';
		if ( ! empty( $opt['site'] ) ) {
			$r['error'] = 'The HTTPS certificate for ' . $host . ' can\'t be verified by this computer. That\'s normal for local test sites and self-signed or mkcert certificates: review it on the site\'s row and click Trust if it\'s yours. (' . $r['error'] . ')';
		} elseif ( ! cpm_bundled_ca() && ! cpm_config( 'ca_bundle' ) ) {
			$r['error'] .= ' (PHP on this computer has no usable certificate list, and the one that comes with the manager, lib/cacert.pem, is missing. Download https://curl.se/ca/cacert.pem into the manager\'s lib folder.)';
		} else {
			$r['error'] .= ' (The certificate for ' . $host . ' failed every certificate list the manager has.)';
		}
	}
	return $r;
}

/** A single curl request with the given certificate settings. */
function cpm_http_once( $url, array $opt, array $tls ) {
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
		CURLOPT_HEADERFUNCTION => function ( $ch, $line ) use ( &$headers ) {
			$parts = explode( ':', $line, 2 );
			if ( 2 === count( $parts ) ) {
				$headers[ strtolower( trim( $parts[0] ) ) ] = trim( $parts[1] );
			}
			return strlen( $line );
		},
	);
	if ( $tls['pin'] ) {
		// The trusted key is the check: the certificate needn't come from an authority or name the host.
		$set[ CURLOPT_SSL_VERIFYPEER ]  = false;
		$set[ CURLOPT_SSL_VERIFYHOST ]  = 0;
		$set[ CURLOPT_PINNEDPUBLICKEY ] = $tls['pin'];
	} else {
		$set[ CURLOPT_SSL_VERIFYPEER ] = (bool) $tls['verify'];
		$set[ CURLOPT_SSL_VERIFYHOST ] = $tls['verify'] ? 2 : 0;
		if ( $tls['ca'] ) {
			$set[ CURLOPT_CAINFO ] = $tls['ca'];
		}
	}
	if ( isset( $opt['body'] ) ) {
		$set[ CURLOPT_POST ]       = true;
		$set[ CURLOPT_POSTFIELDS ] = $opt['body'];
	}
	curl_setopt_array( $ch, $set );
	$body  = curl_exec( $ch );
	$code  = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
	$errno = curl_errno( $ch );
	$err   = curl_error( $ch );
	curl_close( $ch );
	return array(
		'code'    => $code,
		'body'    => false === $body ? '' : $body,
		'error'   => false === $body ? ( $err ? $err : 'curl error ' . $errno ) : '',
		'errno'   => false === $body ? $errno : 0,
		'headers' => $headers,
	);
}

/** Readable name from an openssl_x509_parse() subject or issuer. */
function cpm_cert_name( array $dn ) {
	$parts = array();
	foreach ( array( 'CN', 'O', 'OU' ) as $k ) {
		if ( isset( $dn[ $k ] ) ) {
			foreach ( (array) $dn[ $k ] as $v ) {
				// Skip a part already spelled out in an earlier one (mkcert repeats its OU inside the CN).
				foreach ( $parts as $p ) {
					if ( false !== strpos( $p, $v ) ) {
						continue 2;
					}
				}
				$parts[] = $v;
			}
		}
	}
	return implode( ', ', array_unique( $parts ) );
}

/**
 * Connect to a URL's address without checking its certificate, and describe the
 * certificate it presents, including the pin that trusting it would store.
 */
function cpm_fetch_cert( $url ) {
	if ( ! function_exists( 'openssl_x509_parse' ) ) {
		throw new RuntimeException( 'PHP openssl extension is missing, so the manager can\'t read the certificate.' );
	}
	$hp = cpm_host_port( $url );
	if ( '' === $hp ) {
		throw new RuntimeException( 'Not a web address: ' . $url );
	}
	$host = substr( $hp, 0, strrpos( $hp, ':' ) );
	$port = (int) substr( $hp, strrpos( $hp, ':' ) + 1 );
	$ctx  = stream_context_create( array( 'ssl' => array(
		'verify_peer'             => false,
		'verify_peer_name'        => false,
		'allow_self_signed'       => true,
		'capture_peer_cert_chain' => true,
		'SNI_enabled'             => true,
		'peer_name'               => $host,
	) ) );
	$target = 'ssl://' . ( false !== strpos( $host, ':' ) ? '[' . $host . ']' : $host ) . ':' . $port;
	$fp     = @stream_socket_client( $target, $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $ctx );
	if ( ! $fp ) {
		throw new RuntimeException( 'Could not connect to ' . $hp . ' to read its certificate: ' . ( $errstr ? $errstr : 'error ' . $errno ) );
	}
	$params = stream_context_get_params( $fp );
	fclose( $fp );
	$chain = isset( $params['options']['ssl']['peer_certificate_chain'] ) ? $params['options']['ssl']['peer_certificate_chain'] : array();
	if ( ! $chain ) {
		throw new RuntimeException( $hp . ' did not present a certificate.' );
	}
	$leaf = $chain[0];
	$info = openssl_x509_parse( $leaf );
	$key  = openssl_pkey_get_details( openssl_pkey_get_public( $leaf ) );
	if ( ! $info || empty( $key['key'] ) ) {
		throw new RuntimeException( 'Could not read the certificate from ' . $hp . '.' );
	}
	// The pin is the SHA-256 of the public key (SubjectPublicKeyInfo), the form curl checks.
	$der   = base64_decode( preg_replace( '/-----[^-]+-----|\s+/', '', $key['key'] ) );
	$names = array();
	if ( ! empty( $info['extensions']['subjectAltName'] ) ) {
		foreach ( explode( ',', $info['extensions']['subjectAltName'] ) as $n ) {
			$names[] = trim( preg_replace( '/^\s*(DNS|IP Address):/', '', $n ) );
		}
	}
	return array(
		'host'        => $hp,
		'pin'         => 'sha256//' . base64_encode( hash( 'sha256', $der, true ) ),
		'fingerprint' => strtoupper( implode( ':', str_split( openssl_x509_fingerprint( $leaf, 'sha256' ), 2 ) ) ),
		'subject'     => cpm_cert_name( $info['subject'] ),
		'issuer'      => cpm_cert_name( $info['issuer'] ),
		'self_signed' => $info['subject'] == $info['issuer'],
		'names'       => $names,
		'valid_from'  => (int) $info['validFrom_time_t'],
		'valid_to'    => (int) $info['validTo_time_t'],
		'error'       => null,
	);
}

/** Whether a certificate name ("example.org", "*.example.org", an IP) covers a host name. */
function cpm_cert_matches( $name, $host ) {
	$name = strtolower( $name );
	$host = strtolower( $host );
	if ( 0 === strpos( $name, '*.' ) ) {
		$dot = strpos( $host, '.' );
		return false !== $dot && substr( $host, $dot ) === substr( $name, 1 );
	}
	return $name === $host;
}

/** Certificate names with the ones covering $host first, and whether any of them does. */
function cpm_cert_names_for( array $names, $host ) {
	$hit  = array();
	$rest = array();
	foreach ( $names as $n ) {
		if ( cpm_cert_matches( $n, $host ) ) {
			$hit[] = $n;
		} else {
			$rest[] = $n;
		}
	}
	return array( 'match' => $hit, 'other' => $rest );
}

/** The ID a site is stored under (made from its agent address when it was added). */
function cpm_site_id( array $site ) {
	return substr( hash( 'sha256', $site['worker'] ), 0, 12 );
}

/** Store the certificate a site presented after a certificate failure, for review on the page. */
function cpm_note_cert_problem( array $site, $kind ) {
	$id    = cpm_site_id( $site );
	$sites = cpm_sites();
	if ( ! isset( $sites[ $id ] ) ) {
		return;
	}
	try {
		$cert = cpm_fetch_cert( $site['worker'] );
	} catch ( Exception $e ) {
		$cert = array( 'error' => $e->getMessage() );
	}
	$s    = $sites[ $id ];
	$seen = ! empty( $s['cert_problem']['pin'] ) && isset( $cert['pin'] ) && $s['cert_problem']['pin'] === $cert['pin'];
	$cert['kind'] = $kind;
	$cert['time'] = time();
	$s['cert_problem'] = $cert;
	if ( 'changed' === $kind && ! $seen ) {
		$s['alerts'][] = array( 'time' => time(), 'text' => 'The site\'s HTTPS certificate changed since you trusted it. Commands to the site stop until you review the new certificate on this row.' );
		cpm_log( $s['label'] . ': ALERT HTTPS certificate changed since it was trusted' );
	}
	cpm_save_site( $id, $s );
}

/** Trust the certificate shown on a site's row (the one stored when the check failed). */
function cpm_trust_cert( $id ) {
	$sites = cpm_sites();
	$cp    = isset( $sites[ $id ]['cert_problem'] ) ? $sites[ $id ]['cert_problem'] : null;
	if ( ! $cp || empty( $cp['pin'] ) ) {
		throw new RuntimeException( 'There is no certificate to trust. Click Check to read it again.' );
	}
	$s             = $sites[ $id ];
	$s['pin']      = $cp['pin'];
	$s['pin_host'] = $cp['host'];
	$s['pin_info'] = array(
		'fingerprint' => $cp['fingerprint'],
		'subject'     => $cp['subject'],
		'issuer'      => $cp['issuer'],
		'valid_to'    => $cp['valid_to'],
		'trusted'     => time(),
	);
	unset( $s['cert_problem'] );
	cpm_save_site( $id, $s );
	cpm_log( $s['label'] . ': trusted the HTTPS certificate for ' . $cp['host'] . ' (SHA-256 ' . $cp['fingerprint'] . ')' );
}

/** Stop accepting a site's trusted certificate; it must then pass the normal check. */
function cpm_untrust_cert( $id, $why = 'stopped trusting its HTTPS certificate' ) {
	$sites = cpm_sites();
	if ( ! isset( $sites[ $id ] ) ) {
		return;
	}
	$s = $sites[ $id ];
	unset( $s['pin'], $s['pin_host'], $s['pin_info'] );
	cpm_save_site( $id, $s );
	cpm_log( $s['label'] . ': ' . $why );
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
	$send = function ( array $tls ) use ( $site, $action, $params, $timeout ) {
		$body = json_encode( array(
			'action' => $action,
			'params' => $params,
			'ts'     => time(),
			'nonce'  => bin2hex( random_bytes( 16 ) ),
		), JSON_UNESCAPED_SLASHES );
		return cpm_http( $site['worker'], array(
			'body'    => $body,
			'timeout' => $timeout,
			'site'    => true,
			'headers' => array( 'Content-Type: application/json', 'X-CPGA-Signature: ' . hash_hmac( 'sha256', $body, $site['key'] ) ),
		) + $tls );
	};
	$r = $send( cpm_site_tls( $site, $site['worker'] ) );
	if ( isset( $r['cert'] ) && 'changed' === $r['cert'] ) {
		// A site that moved to a certificate from a public authority doesn't need its trusted key any more.
		$plain = $send( array() );
		if ( '' === $plain['error'] ) {
			cpm_untrust_cert( cpm_site_id( $site ), 'now has an HTTPS certificate from a public authority, so its trusted certificate was dropped' );
			$r = $plain;
		}
	}
	if ( isset( $r['cert'] ) && in_array( $r['cert'], array( 'untrusted', 'changed' ), true ) ) {
		cpm_note_cert_problem( $site, $r['cert'] );
		$e       = new CPM_Cert_Error( $r['error'] );
		$e->kind = $r['cert'];
		throw $e;
	}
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
 * Jobs: the steps of a long action (an install), saved as they happen so
 * the page can show them while the action runs.
 * -------------------------------------------------------------------- */

function cpm_job( $id ) {
	return cpm_store()->get( 'job_' . $id );
}

/** Start a job for a site. Returns its token, which the agent stores with its own progress. */
function cpm_job_start( $id, $kind ) {
	$token = bin2hex( random_bytes( 8 ) );
	cpm_store()->set( 'job_' . $id, array( 'kind' => $kind, 'token' => $token, 'started' => time(), 'lines' => array(), 'done' => false, 'ok' => null, 'log' => array() ) );
	return $token;
}

/** Add a step. $site_steps marks the step during which the site reports its own steps. */
function cpm_job_note( $id, $text, $site_steps = false ) {
	$job = cpm_job( $id );
	if ( ! $job || ! empty( $job['done'] ) ) {
		return;
	}
	$job['lines'][] = array( 't' => time(), 'text' => $text, 'site' => (bool) $site_steps );
	cpm_store()->set( 'job_' . $id, $job );
}

function cpm_job_finish( $id, $ok, $text, array $log = array() ) {
	$job = cpm_job( $id );
	if ( ! $job ) {
		return;
	}
	$job['lines'][] = array( 't' => time(), 'text' => $text, 'site' => false );
	$job['done']     = true;
	$job['ok']       = (bool) $ok;
	$job['finished'] = time();
	$job['log']      = $log;
	cpm_store()->set( 'job_' . $id, $job );
}

/**
 * A site's current (or last) job, with the site's own steps when its agent can
 * report them (agent 1.2.0 and later). Used by the page while an install runs.
 */
function cpm_job_report( $id ) {
	if ( 'manager' === $id ) {
		// The manager updating itself: no site to ask for its own steps.
		$job = cpm_job( 'manager' );
		if ( ! $job ) {
			return null;
		}
		unset( $job['token'] );
		$job['site_progress'] = null;
		$job['site_note']     = null;
		$job['now']           = time();
		return $job;
	}
	$sites = cpm_sites();
	$job   = cpm_job( $id );
	if ( ! isset( $sites[ $id ] ) || ! $job ) {
		return null;
	}
	$site                 = $sites[ $id ];
	$job['site_progress'] = null;
	$job['site_note']     = null;
	$asked                = false;
	foreach ( $job['lines'] as $line ) {
		$asked = $asked || ! empty( $line['site'] );
	}
	if ( $asked ) {
		$agent = isset( $site['status']['agent'] ) ? $site['status']['agent'] : '';
		if ( $agent && version_compare( $agent, '1.2.0', '<' ) ) {
			$job['site_note'] = 'This site\'s agent (' . $agent . ') can\'t report its steps while it works; they appear in the log when it finishes. Agent 1.2.0 or later shows them live.';
		} else {
			try {
				$p = cpm_call( $site, 'progress', array(), 15 )['result'];
				if ( is_array( $p ) && isset( $p['job'] ) && $p['job'] === $job['token'] ) {
					$job['site_progress'] = $p;
				}
			} catch ( CPM_Agent_Error $e ) {
				$job['site_note'] = false !== strpos( $e->getMessage(), 'Unknown action' )
					? 'This site\'s agent can\'t report its steps while it works; they appear in the log when it finishes. Agent 1.2.0 or later shows them live.'
					: 'Couldn\'t read the site\'s progress: ' . $e->getMessage();
			} catch ( Exception $e ) {
				$job['site_note'] = 'Couldn\'t read the site\'s progress: ' . $e->getMessage();
			}
		}
	}
	unset( $job['token'] );
	$job['now'] = time();
	return $job;
}

/* ----------------------------------------------------------------------
 * Plugins and themes: list available updates and update one at a time.
 * Both go through the same code; cpm_ext_types() holds what differs.
 * Plugins need agent 1.2.0 or later; themes need an agent that lists
 * 'themes' among its features.
 * -------------------------------------------------------------------- */

/** What differs between updating plugins and updating themes. */
function cpm_ext_types() {
	return array(
		'plugin' => array(
			'list'    => 'plugins',        // agent action for the list, key of the list in its report, key on the site record
			'key'     => 'file',           // what names one item in the list (plugin-folder/plugin-file.php)
			'param'   => 'plugin',         // the agent's parameter for that name
			'update'  => 'plugin_update',
			'restore' => 'plugin_restore',
			'one'     => 'plugin',
			'many'    => 'plugins',
			'backups' => 'wp-content/cpga-data/plugin-backups',
		),
		'theme'  => array(
			'list'    => 'themes',
			'key'     => 'stylesheet',     // the theme's folder name
			'param'   => 'theme',
			'update'  => 'theme_update',
			'restore' => 'theme_restore',
			'one'     => 'theme',
			'many'    => 'themes',
			'backups' => 'wp-content/cpga-data/theme-backups',
		),
	);
}

function cpm_ext_type( $type ) {
	$all = cpm_ext_types();
	if ( ! isset( $all[ $type ] ) ) {
		throw new RuntimeException( 'Unknown kind of update: ' . $type );
	}
	return $all[ $type ];
}

function cpm_agent_has_plugins( array $site ) {
	return isset( $site['status']['agent'] ) && version_compare( (string) $site['status']['agent'], '1.2.0', '>=' );
}

/** Whether a site's agent says it can do something (newer agents list their features in their status). */
function cpm_agent_feature( array $site, $feature ) {
	return ! empty( $site['status']['features'] ) && in_array( $feature, (array) $site['status']['features'], true );
}

/** Theme updates came after agent 1.2.0 was numbered, so the agent says it can do them. */
function cpm_agent_has_themes( array $site ) {
	return cpm_agent_feature( $site, 'themes' );
}

function cpm_agent_can( array $site, $type ) {
	return 'theme' === $type ? cpm_agent_has_themes( $site ) : cpm_agent_has_plugins( $site );
}

/** Why a site's agent can't do this kind of update. */
function cpm_agent_needs( $type ) {
	return 'theme' === $type
		? 'Updating themes from here needs the current agent on the site. Update the agent first (button under the site\'s name).'
		: 'Updating plugins from here needs agent 1.2.0 or later on the site.';
}

/** Ask the site for its plugins or themes and available updates, and keep the answer on the site record. */
function cpm_ext_refresh( $id, $type ) {
	$t              = cpm_ext_type( $type );
	$sites          = cpm_sites();
	$report         = cpm_call( $sites[ $id ], $t['list'], array( 'refresh' => true ), 180 )['result'];
	$s              = cpm_sites()[ $id ];
	$s[ $t['list'] ] = $report;
	cpm_save_site( $id, $s );
	return $report;
}

function cpm_plugins_refresh( $id ) {
	return cpm_ext_refresh( $id, 'plugin' );
}

function cpm_themes_refresh( $id ) {
	return cpm_ext_refresh( $id, 'theme' );
}

/** How many updates in a plugin or theme report are ready, and how many are held back. */
function cpm_ext_counts( array $report, $type = 'plugin' ) {
	$t = cpm_ext_type( $type );
	$c = array( 'ready' => 0, 'held' => 0 );
	foreach ( (array) $report[ $t['list'] ] as $p ) {
		if ( ! empty( $p['update'] ) ) {
			$c[ $p['update']['ok'] ? 'ready' : 'held' ]++;
		}
	}
	return $c;
}

function cpm_plugin_counts( array $report ) {
	return cpm_ext_counts( $report, 'plugin' );
}

/**
 * What's wrong with one page of a site, or null when it loads. Returns the end of a
 * sentence ("shows a PHP error (from plugins/og)") for the caller to put a subject on.
 * $blank: whether an empty page counts as a problem.
 */
function cpm_page_problem( array $site, $url, $blank = true ) {
	$url .= ( false === strpos( $url, '?' ) ? '?' : '&' ) . 'cpm-check=' . time(); // skips page caches
	$r    = cpm_http( $url, array( 'timeout' => 60, 'site' => true ) + cpm_site_tls( $site, $url ) );
	if ( $r['error'] ) {
		return 'didn\'t load (' . $r['error'] . ')';
	}
	$php = preg_match( '~There has been a critical error|<b>(Fatal|Parse) error</b>|PHP Fatal error|Fatal error: Uncaught~i', $r['body'] );
	if ( $r['code'] >= 500 || $php ) {
		return ( $php ? 'shows a PHP error' : 'answered HTTP ' . $r['code'] ) . cpm_error_culprit( $r['body'] );
	}
	if ( $blank ) {
		// A block theme on ClassicPress (or a theme that dies quietly) gives an empty page.
		$text = preg_replace( '~<(script|style)\b.*?</\1>~is', '', $r['body'] );
		if ( '' === trim( strip_tags( null === $text ? $r['body'] : $text ) ) ) {
			return 'came back blank';
		}
	}
	return null;
}

/** " (from plugins/og)" when a PHP error message names a file in a plugin or theme, else ''. */
function cpm_error_culprit( $body ) {
	if ( preg_match( '~wp-content[/\\\\](plugins|mu-plugins|themes)[/\\\\]([A-Za-z0-9._-]+)~', (string) $body, $m ) ) {
		return ' (from ' . $m[1] . '/' . $m[2] . ')';
	}
	return '';
}

/** What's wrong with a site's home page (server error, PHP error, blank page), or null when it loads. */
function cpm_site_problem( array $site ) {
	$p = cpm_page_problem( $site, rtrim( $site['url'], '/' ) . '/' );
	return $p ? 'the home page ' . $p : null;
}

/**
 * Does the site actually work for visitors and for you? Loads the home page, then the
 * login page (a plugin can break one and not the other). Only server and PHP errors
 * count on the login page: some security plugins hide it, which isn't a fault.
 * Returns a description of the first problem, or null.
 */
function cpm_site_health( array $site ) {
	$home = cpm_site_problem( $site );
	if ( $home ) {
		return $home;
	}
	$base  = ! empty( $site['status']['site_url'] ) ? $site['status']['site_url'] : $site['url'];
	$login = cpm_page_problem( $site, rtrim( $base, '/' ) . '/wp-login.php', false );
	return $login ? 'the login page ' . $login : null;
}

/**
 * Update one plugin or theme on a site. The agent backs it up and runs WordPress's
 * own updater; then the manager loads the home page and puts the old version back
 * if the site broke or stopped answering. Each step goes to the job record, so the
 * page shows it live. Returns the step log.
 *
 * $type is 'plugin' or 'theme'; $key is the plugin's file or the theme's folder name.
 * As part of "Update all" ($batch_token set), the update joins that job: no job of its
 * own, no list refresh, and its steps go to $batch_log.
 */
function cpm_ext_update( $id, $type, $key, $batch_token = null, &$batch_log = null ) {
	$t     = cpm_ext_type( $type );
	$sites = cpm_sites();
	$site  = $sites[ $id ];
	$log   = array();
	$name  = $key;
	$from  = '';
	if ( ! empty( $site[ $t['list'] ][ $t['list'] ] ) ) {
		foreach ( $site[ $t['list'] ][ $t['list'] ] as $p ) {
			if ( $p[ $t['key'] ] === $key ) {
				$name = $p['name'];
				$from = empty( $p['update'] ) ? '' : ' from ' . $p['version'] . ' to ' . $p['update']['version'];
			}
		}
	}
	$token   = $batch_token ? $batch_token : cpm_job_start( $id, $type );
	$say     = function ( $text ) use ( $id, &$log ) {
		$log[] = $text;
		cpm_job_note( $id, $text );
	};
	$restore = function () use ( $site, $key, $t, $say ) {
		try {
			$res = cpm_call( $site, $t['restore'], array( $t['param'] => $key ), 300 )['result'];
			$say( 'Put ' . $res['name'] . ' ' . $res['version'] . ' back from the backup' . ( $res['reactivated'] ? ' and turned it back on' : '' ) . '.' );
			$bad = cpm_site_problem( $site );
			$say( $bad ? 'The site still has a problem: ' . $bad . '.' : 'The site loads normally again.' );
		} catch ( Exception $e ) {
			$say( 'Could not put the old version back (' . $e->getMessage() . '). It is in ' . $t['backups'] . ' on the site.' );
		}
	};

	try {
		if ( ! cpm_agent_can( $site, $type ) ) {
			throw new RuntimeException( cpm_agent_needs( $type ) );
		}
		cpm_job_note( $id, 'Asking the site to update ' . $name . $from . '.', true );
		try {
			$out = cpm_call( $site, $t['update'], array( $t['param'] => $key, 'job' => $token ), 600 );
		} catch ( CPM_Agent_Error $e ) {
			throw $e; // the agent stopped cleanly and said why (it puts the old version back itself)
		} catch ( CPM_Cert_Error $e ) {
			throw $e;
		} catch ( RuntimeException $e ) {
			// No clean answer: PHP on the site probably stopped part-way through.
			$say( 'The site stopped answering during the update (' . $e->getMessage() . '). Putting the old version back.' );
			$restore();
			throw new CPM_Site_Broken( $name . ' didn\'t finish updating, so the old version was put back.' );
		}
		$log = array_merge( $log, $out['log'] );
		$r   = $out['result'];
		cpm_job_note( $id, 'The site updated ' . $r['name'] . ' from ' . $r['old'] . ' to ' . $r['new'] . '.' );
		cpm_job_note( $id, 'Checking that the site still loads.' );
		$bad = cpm_site_problem( $site );
		if ( $bad ) {
			$say( 'After the update, ' . $bad . '. Putting ' . $r['name'] . ' ' . $r['old'] . ' back.' );
			$restore();
			throw new CPM_Site_Broken( $r['name'] . ' ' . $r['new'] . ' broke the site, so ' . $r['old'] . ' was put back.' );
		}
		$say( 'The site loads normally.' );
		if ( $batch_token ) {
			foreach ( $log as $line ) {
				cpm_log( $site['label'] . ': ' . $line );
			}
			$batch_log = $log;
			return $log;
		}
		cpm_job_note( $id, 'Refreshing the ' . $t['one'] . ' list.' );
		try {
			cpm_ext_refresh( $id, $type );
		} catch ( Exception $e ) {
			$say( 'Could not refresh the ' . $t['one'] . ' list: ' . $e->getMessage() );
		}
		foreach ( $log as $line ) {
			cpm_log( $site['label'] . ': ' . $line );
		}
		cpm_job_finish( $id, true, 'Done: ' . $r['name'] . ' ' . $r['new'] . ' is installed.', $log );
		return $log;
	} catch ( Exception $e ) {
		$log = array_merge( $log, $e instanceof CPM_Agent_Error ? $e->agent_log : array() );
		cpm_log( $site['label'] . ': update of ' . $name . ' stopped: ' . $e->getMessage() );
		if ( $batch_token ) {
			$batch_log = $log;
		} else {
			cpm_job_finish( $id, false, 'Stopped: ' . $e->getMessage(), $log );
		}
		throw $e;
	}
}

function cpm_plugin_update( $id, $file, $batch_token = null, &$batch_log = null ) {
	return cpm_ext_update( $id, 'plugin', $file, $batch_token, $batch_log );
}

function cpm_theme_update( $id, $stylesheet, $batch_token = null, &$batch_log = null ) {
	return cpm_ext_update( $id, 'theme', $stylesheet, $batch_token, $batch_log );
}

/**
 * Update every plugin (or theme) whose update fits the site, one at a time, with the
 * same backup and home-page check as a single update. One whose update fails cleanly
 * (the agent put the old version back) is skipped and the rest go on; if an update
 * breaks the site or cuts it off, the old version goes back and nothing more is updated.
 * Parent themes go before child themes. Returns the step log; throws when the run had
 * to stop or any update failed.
 */
function cpm_ext_update_all( $id, $type ) {
	$t     = cpm_ext_type( $type );
	$sites = cpm_sites();
	$site  = $sites[ $id ];
	$token = cpm_job_start( $id, $type );
	$log   = array();
	$done  = array();
	$fail  = array();
	try {
		if ( ! cpm_agent_can( $site, $type ) ) {
			throw new RuntimeException( cpm_agent_needs( $type ) );
		}
		cpm_job_note( $id, 'Asking the site which ' . $t['one'] . ' updates are available.' );
		$report = cpm_ext_refresh( $id, $type );
		$todo   = array();
		foreach ( $report[ $t['list'] ] as $p ) {
			if ( ! empty( $p['update']['ok'] ) ) {
				$todo[] = $p;
			}
		}
		if ( 'theme' === $type ) {
			// Stable sort: themes without a parent first, otherwise the order WordPress listed them.
			$order = array_flip( array_keys( $todo ) );
			uksort( $todo, function ( $a, $b ) use ( $todo, $order ) {
				$pa = empty( $todo[ $a ]['parent'] ) ? 0 : 1;
				$pb = empty( $todo[ $b ]['parent'] ) ? 0 : 1;
				return $pa !== $pb ? $pa - $pb : $order[ $a ] - $order[ $b ];
			} );
			$todo = array_values( $todo );
		}
		$held = cpm_ext_counts( $report, $type )['held'];
		if ( ! $todo ) {
			cpm_job_finish( $id, true, 'Nothing to update' . ( $held ? ' (' . $held . ' held back because they don\'t fit this site)' : '' ) . '.', $log );
			return $log;
		}
		$n = count( $todo );
		cpm_job_note( $id, $n . ' update' . ( 1 === $n ? '' : 's' ) . ' to install, one at a time' . ( $held ? '; ' . $held . ' held back because they don\'t fit this site' : '' ) . '.' );
		foreach ( $todo as $i => $p ) {
			cpm_job_note( $id, ucfirst( $t['one'] ) . ' ' . ( $i + 1 ) . ' of ' . $n . ': ' . $p['name'] . ' ' . $p['version'] . ' → ' . $p['update']['version'] . '.' );
			$one = array();
			try {
				cpm_ext_update( $id, $type, $p[ $t['key'] ], $token, $one );
				$done[] = $p['name'] . ' ' . $p['update']['version'];
			} catch ( CPM_Agent_Error $e ) {
				// The agent stopped cleanly and put the old version back itself; go on with the rest.
				$fail[] = $p['name'] . ': ' . preg_replace( '/^Agent: /', '', $e->getMessage() );
				cpm_job_note( $id, 'Skipped ' . $p['name'] . ': ' . preg_replace( '/^Agent: /', '', $e->getMessage() ) );
			}
			$log = array_merge( $log, array( '-- ' . $p['name'] . ' --' ), $one );
		}
		cpm_job_note( $id, 'Refreshing the ' . $t['one'] . ' list.' );
		try {
			cpm_ext_refresh( $id, $type );
		} catch ( Exception $e ) {
			cpm_job_note( $id, 'Could not refresh the ' . $t['one'] . ' list: ' . $e->getMessage() );
		}
		if ( $fail ) {
			throw new RuntimeException( 'Updated ' . count( $done ) . ' of ' . $n . ' ' . $t['many'] . '. Not updated (old version kept): ' . implode( '; ', $fail ) );
		}
		cpm_job_finish( $id, true, 'Done: updated ' . $n . ' ' . ( 1 === $n ? $t['one'] : $t['many'] ) . ', and the site loads normally.', $log );
		return $log;
	} catch ( Exception $e ) {
		if ( $e instanceof CPM_Site_Broken || $e instanceof CPM_Cert_Error ) {
			$msg = 'Stopped after ' . count( $done ) . ' update' . ( 1 === count( $done ) ? '' : 's' ) . ': ' . $e->getMessage() . ' The remaining ' . $t['many'] . ' were not touched.';
			try {
				cpm_ext_refresh( $id, $type );
			} catch ( Exception $ignore ) {
				// The list refreshes at the next check.
			}
		} else {
			$msg = ( $fail ? '' : 'Stopped: ' ) . $e->getMessage();
		}
		cpm_log( $site['label'] . ': update all ' . $t['many'] . ': ' . $msg );
		cpm_job_finish( $id, false, $msg, $log );
		throw new RuntimeException( $msg );
	}
}

function cpm_plugin_update_all( $id ) {
	return cpm_ext_update_all( $id, 'plugin' );
}

function cpm_theme_update_all( $id ) {
	return cpm_ext_update_all( $id, 'theme' );
}

/**
 * Themes a site could do without: not active, not the active theme's parent, and not
 * WordPress's default theme (the fallback if the active theme ever goes missing).
 * Returns stylesheet => name from the stored theme list.
 */
function cpm_unused_themes( array $site ) {
	$out = array();
	if ( empty( $site['themes']['themes'] ) ) {
		return $out;
	}
	foreach ( $site['themes']['themes'] as $t ) {
		if ( empty( $t['active'] ) && empty( $t['parent_of_active'] ) && empty( $t['is_default'] ) ) {
			$out[ $t['stylesheet'] ] = $t['name'];
		}
	}
	return $out;
}

/**
 * Remove themes from a site. The agent moves each folder into wp-content/cpga-data/
 * theme-backups (not deleted) and refuses anything the site uses. If the site stops
 * loading anyway, the themes go back. Returns array( 'removed' => names, 'log' => lines ).
 */
function cpm_theme_remove( $id, array $slugs ) {
	$sites = cpm_sites();
	$site  = $sites[ $id ];
	if ( ! cpm_agent_feature( $site, 'theme_remove' ) ) {
		throw new RuntimeException( 'Removing themes from here needs the current agent on the site. Update the agent first (button under the site\'s name).' );
	}
	$slugs  = array_values( array_unique( array_map( 'strval', $slugs ) ) );
	$before = cpm_site_health( $site );
	$out    = cpm_call( $site, 'theme_delete', array( 'themes' => $slugs ), 120 );
	$log    = $out['log'];
	if ( ! $before ) {
		$after = cpm_site_health( $site );
		if ( $after ) {
			foreach ( $slugs as $s ) {
				try {
					$log = array_merge( $log, cpm_call( $site, 'theme_restore', array( 'theme' => $s ), 120 )['log'] );
				} catch ( Exception $e ) {
					$log[] = 'Could not put ' . $s . ' back: ' . $e->getMessage();
				}
			}
			foreach ( $log as $line ) {
				cpm_log( $site['label'] . ': ' . $line );
			}
			$e = new CPM_Site_Broken( 'After removing ' . implode( ', ', $out['result']['removed'] ) . ', ' . $after . ', so the themes were put back.' );
			throw $e;
		}
	}
	// Drop the removed themes from the stored list (no need to ask WordPress.org again).
	$s = cpm_sites()[ $id ];
	if ( ! empty( $s['themes']['themes'] ) ) {
		$s['themes']['themes'] = array_values( array_filter( $s['themes']['themes'], function ( $t ) use ( $slugs ) {
			return ! in_array( $t['stylesheet'], $slugs, true );
		} ) );
		cpm_save_site( $id, $s );
	}
	foreach ( $log as $line ) {
		cpm_log( $site['label'] . ': ' . $line );
	}
	return array( 'removed' => $out['result']['removed'], 'log' => $log );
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

	// A call above may have changed the stored trusted certificate; keep what's stored.
	$fresh = cpm_sites()[ $id ];
	foreach ( array( 'pin', 'pin_host', 'pin_info' ) as $k ) {
		if ( isset( $fresh[ $k ] ) ) {
			$site[ $k ] = $fresh[ $k ];
		} else {
			unset( $site[ $k ] );
		}
	}
	unset( $site['cert_problem'] );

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
	if ( cpm_site_icon_due( $site ) ) {
		try {
			$site['icon'] = array( 'data' => cpm_site_icon( $site ), 'checked' => time() );
		} catch ( Exception $e ) {
			$site['icon'] = array( 'data' => '', 'checked' => time() );
		}
	}

	// The agent answering says nothing about the site itself: a plugin can stop every
	// page with a PHP error while the agent (which doesn't load WordPress) works fine.
	$was = isset( $site['health']['problem'] ) ? $site['health']['problem'] : null;
	try {
		$problem = cpm_site_health( $site );
	} catch ( Exception $e ) {
		$problem = null; // the manager itself can't make requests; that's reported elsewhere
	}
	// Alert once when it breaks (the row shows the current problem until it's fixed),
	// not at every check: timeouts and the like word themselves differently each time.
	if ( $problem && ! $was ) {
		$alerts[] = 'The site doesn\'t work: ' . $problem . '.';
	} elseif ( ! $problem && $was ) {
		cpm_log( $site['label'] . ': the site loads normally again' );
	}
	$site['health'] = array( 'problem' => $problem, 'checked' => time(), 'since' => $problem ? ( $was ? ( isset( $site['health']['since'] ) ? $site['health']['since'] : time() ) : time() ) : null );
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

/* ----------------------------------------------------------------------
 * Site icons (favicons), shown next to each site's name
 * -------------------------------------------------------------------- */

/** A link from a page, made absolute. Only http and https addresses are returned. */
function cpm_abs_url( $href, $base ) {
	$href = trim( html_entity_decode( (string) $href, ENT_QUOTES, 'UTF-8' ) );
	if ( '' === $href || 0 === stripos( $href, 'data:' ) ) {
		return '';
	}
	$b = parse_url( $base );
	if ( empty( $b['host'] ) ) {
		return '';
	}
	$origin = ( isset( $b['scheme'] ) ? $b['scheme'] : 'https' ) . '://' . $b['host'] . ( isset( $b['port'] ) ? ':' . $b['port'] : '' );
	if ( 0 === strpos( $href, '//' ) ) {
		$url = ( isset( $b['scheme'] ) ? $b['scheme'] : 'https' ) . ':' . $href;
	} elseif ( preg_match( '~^[a-z][a-z0-9+.-]*:~i', $href ) ) {
		$url = $href;
	} elseif ( 0 === strpos( $href, '/' ) ) {
		$url = $origin . $href;
	} else {
		$path = isset( $b['path'] ) ? preg_replace( '~/[^/]*$~', '/', $b['path'] ) : '/';
		$url  = $origin . ( '' === $path ? '/' : $path ) . $href;
	}
	return preg_match( '~^https?://~i', $url ) ? $url : '';
}

/** One icon file as a data: address, or '' when it isn't a small image. */
function cpm_icon_data( array $site, $url ) {
	$r = cpm_http( $url, array( 'timeout' => 20, 'site' => true ) + cpm_site_tls( $site, $url ) );
	if ( $r['error'] || 200 !== $r['code'] || '' === $r['body'] || strlen( $r['body'] ) > 150000 ) {
		return '';
	}
	$body = $r['body'];
	if ( preg_match( '~^\s*(<\?xml[^>]*>\s*)?(<!--.*?-->\s*)*(<!DOCTYPE[^>]*>\s*)?<svg[\s>]~is', $body ) ) {
		$type = 'image/svg+xml'; // shown with <img>, where scripts in an SVG never run
	} else {
		$info = @getimagesizefromstring( $body );
		if ( ! $info || empty( $info['mime'] ) || 0 !== strpos( $info['mime'], 'image/' ) ) {
			return '';
		}
		$type = 'image/vnd.microsoft.icon' === $info['mime'] ? 'image/x-icon' : $info['mime'];
	}
	return 'data:' . $type . ';base64,' . base64_encode( $body );
}

/**
 * Find a site's icon: the icon its home page links to (the one closest to 32 pixels,
 * or an SVG), then /favicon.ico. Returns a data: address, or '' when there is none.
 */
function cpm_site_icon( array $site ) {
	$home = rtrim( $site['url'], '/' ) . '/';
	$r    = cpm_http( $home, array( 'timeout' => 30, 'site' => true ) + cpm_site_tls( $site, $home ) );
	$cand = array();
	if ( ! $r['error'] && $r['code'] < 400 && preg_match_all( '~<link\b[^>]*>~i', $r['body'], $tags ) ) {
		foreach ( $tags[0] as $tag ) {
			if ( ! preg_match( '~\brel\s*=\s*(["\'])(.*?)\1~i', $tag, $rel ) || ! preg_match( '~(^|\s)(shortcut\s+)?icon(\s|$)|apple-touch-icon~i', $rel[2] ) ) {
				continue;
			}
			if ( ! preg_match( '~\bhref\s*=\s*(["\'])(.*?)\1~i', $tag, $href ) ) {
				continue;
			}
			$url = cpm_abs_url( $href[2], $home );
			if ( '' === $url ) {
				continue;
			}
			// Lower score = better: SVG, then the size nearest 32 px; Apple touch icons last.
			$size  = preg_match( '~\bsizes\s*=\s*["\']?(\d+)x\d+~i', $tag, $sz ) ? (int) $sz[1] : 0;
			$score = preg_match( '~\.svg(\?|$)|image/svg~i', $tag ) ? 0 : ( $size ? abs( $size - 32 ) + 1 : 40 );
			if ( false !== stripos( $rel[2], 'apple-touch-icon' ) ) {
				$score += 500;
			}
			$cand[ $url ] = isset( $cand[ $url ] ) ? min( $cand[ $url ], $score ) : $score;
		}
	}
	asort( $cand );
	$urls   = array_slice( array_keys( $cand ), 0, 3 );
	$urls[] = cpm_abs_url( '/favicon.ico', $home );
	foreach ( array_unique( $urls ) as $url ) {
		$data = cpm_icon_data( $site, $url );
		if ( '' !== $data ) {
			return $data;
		}
	}
	return '';
}

/** Look the icon up again when it's missing (daily) or older than a week. Never stops a check. */
function cpm_site_icon_due( array $site ) {
	if ( empty( $site['icon']['checked'] ) ) {
		return true;
	}
	$age = time() - (int) $site['icon']['checked'];
	return '' === (string) $site['icon']['data'] ? $age > DAY_SECONDS_CPM : $age > 7 * DAY_SECONDS_CPM;
}

/** The lock's layers, each with whether it's in place, for the Lock badge's tooltip. */
function cpm_lock_parts( array $lock ) {
	$parts = array();
	if ( 'locked' === $lock['guard'] ) {
		$parts[] = array( true, 'wp-config.php: automatic updates off, and nothing can be installed or updated from the dashboard (DISALLOW_FILE_MODS).' );
	} elseif ( 'unlocked' === $lock['guard'] ) {
		$parts[] = array( false, 'wp-config.php: automatic updates off, but plugins and themes can be installed and updated from the dashboard until the unlock ends.' );
	} else {
		$parts[] = array( false, 'wp-config.php: the guard settings are missing.' );
	}
	$parts[] = $lock['mu']
		? array( true, 'Guard plugin (wp-content/mu-plugins): refuses every core update, however it\'s started, and logs who tried.' )
		: array( false, 'Guard plugin (wp-content/mu-plugins): missing or changed.' );
	$parts[] = $lock['core_readonly']
		? array( true, 'Core files (wp-admin, wp-includes and the root files) are read-only.' )
		: array( false, 'Core files are writable.' );
	return $parts;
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
 * Returns the step log. Each step is also saved to the site's job record as it
 * happens (cpm_job_report()), so the page can show it live.
 */
function cpm_install( $id ) {
	$sites = cpm_sites();
	$site  = $sites[ $id ];
	$log   = array();
	$token = cpm_job_start( $id, 'install' );
	$say   = function ( $text ) use ( $id, &$log ) {
		$log[] = $text;
		cpm_job_note( $id, $text );
	};

	try {
		if ( ! cpm_agent_feature( $site, 'core_rollback' ) ) {
			throw new RuntimeException( 'Update the agent on this site first (button under the site\'s name). The current agent can undo a conversion that breaks the site; this one can\'t, so the manager won\'t convert with it.' );
		}
		// A clicked Convert means you've dealt with whatever stopped the last one.
		if ( ! empty( $site['convert_blocked'] ) ) {
			unset( $site['convert_blocked'] );
			cpm_save_site( $id, $site );
		}

		// Whether the site works now decides what happens if it doesn't work afterwards:
		// a conversion that breaks a working site is undone; one that leaves an already
		// broken site broken is kept, since it isn't the cause.
		cpm_job_note( $id, 'Checking that the site works before changing anything.' );
		$before = cpm_site_health( $site );
		$say( $before
			? 'The site already has a problem: ' . $before . '. If it still has one after converting, the conversion is kept, since it didn\'t cause it.'
			: 'The home page and login page load normally.' );

		cpm_job_note( $id, 'Checking GitHub for the latest ClassicPress release.' );
		$rel = cpm_release( true );
		cpm_job_note( $id, 'Asking the site to download ClassicPress ' . $rel['version'] . ', back up its database and core files, and swap in the new core.', true );

		$out    = cpm_call( $site, 'install_core', array( 'package' => $rel['package'], 'expect_cp' => $rel['version'], 'job' => $token ), 900 );
		$log    = array_merge( $log, $out['log'] );
		$backup = $out['result']['backup'];
		cpm_job_note( $id, 'The site installed ClassicPress ' . $out['result']['installed'] . ' (backup ' . $backup . ').' );

		// Database upgrade: the same screen you'd click through, loaded by the manager.
		// PHP's opcode cache on the host may serve the old core for a few seconds after
		// the swap, so wait first, and try once more if the version still doesn't match.
		$st  = cpm_call( $site, 'status' )['result'];
		$url = rtrim( $st['site_url'] ? $st['site_url'] : $site['url'], '/' );
		foreach ( array( 5, 30 ) as $attempt => $wait ) {
			cpm_job_note( $id, 'Waiting ' . $wait . ' seconds for the server\'s PHP cache to pick up the new files.' );
			sleep( $wait );
			cpm_job_note( $id, 'Running the database update (' . $url . '/wp-admin/upgrade.php).' );
			$r = cpm_http( $url . '/wp-admin/upgrade.php?step=1', array( 'timeout' => 300, 'site' => true ) + cpm_site_tls( $site, $url ) );
			$say( 'Ran the database update (HTTP ' . $r['code'] . ( $r['error'] ? ', ' . $r['error'] : '' ) . ').' );
			$st = cpm_call( $site, 'status' )['result'];
			if ( (int) $st['db_option'] === (int) $st['db_files'] ) {
				break;
			}
			if ( 0 === $attempt ) {
				$say( 'Database version not updated yet; trying again.' );
			}
		}

		if ( $st['db_option'] && $st['db_files'] && (int) $st['db_option'] === (int) $st['db_files'] ) {
			$say( 'Database version is ' . $st['db_option'] . ', which matches ClassicPress ' . $st['cp_version'] . '.' );
		} else {
			$say( 'WARNING: database version is ' . var_export( $st['db_option'], true ) . ' but ClassicPress expects ' . $st['db_files'] . '. Open ' . $url . '/wp-admin/upgrade.php in a browser and click the update button, then click Lock.' );
		}

		// Does the site still work? If converting broke it, put the old core back now,
		// before locking, so visitors see a working site again within a minute.
		cpm_job_note( $id, 'Checking that the site works on ClassicPress.' );
		$probe           = $site;
		$probe['status'] = $st;
		$after           = cpm_site_health( $probe );
		if ( $after && ! $before ) {
			$say( 'After converting, ' . $after . '. Putting the old core back.' );
			cpm_job_note( $id, 'Asking the site to roll back to backup ' . $backup . '.', true );
			try {
				$rb  = cpm_call( $site, 'restore_core', array( 'backup' => $backup, 'job' => $token ), 600 );
				$log = array_merge( $log, $rb['log'] );
			} catch ( Exception $e ) {
				$log = array_merge( $log, $e instanceof CPM_Agent_Error ? $e->agent_log : array() );
				throw new CPM_Site_Broken( 'Converting broke the site: ' . $after . '. The automatic rollback failed: ' . preg_replace( '/^Agent: /', '', $e->getMessage() ) . ' The old core is in wp-content/cpga-data/backups/' . $backup . '/core on the site; see "Restoring from a backup by hand" in the README.' );
			}
			cpm_job_note( $id, 'Checking the site again.' );
			sleep( 3 ); // let PHP's cache on the host notice the old files
			$again = cpm_site_health( $probe );
			$s     = cpm_sites()[ $id ];
			$s['convert_blocked'] = array( 'time' => time(), 'problem' => $after, 'version' => $rel['version'] );
			cpm_save_site( $id, $s );
			try {
				cpm_refresh( $id );
			} catch ( Exception $e ) {
				$say( 'Could not check the site afterwards: ' . $e->getMessage() );
			}
			foreach ( $log as $line ) {
				cpm_log( $site['label'] . ': ' . $line );
			}
			throw new CPM_Site_Broken( 'Converting to ClassicPress ' . $rel['version'] . ' broke the site: ' . $after . '. The site was put back to ' . $rb['result']['restored']
				. ( $again ? ', but it still has a problem: ' . $again . '.' : ' and works again.' )
				. ' Fix or remove the plugin or theme the error names, then click Convert again.' );
		}
		if ( ! $after ) {
			$say( 'The home page and login page load normally on ClassicPress.' );
		}

		cpm_job_note( $id, 'Locking the site.' );
		$out = cpm_call( $site, 'lock' );
		$log = array_merge( $log, $out['log'] );

		$sites           = cpm_sites();
		$site            = $sites[ $id ];
		$site['managed'] = true;
		cpm_save_site( $id, $site );
		cpm_job_note( $id, 'Checking the site, including its home page and login page.' );
		cpm_refresh( $id );
		foreach ( $log as $line ) {
			cpm_log( $site['label'] . ': ' . $line );
		}
		// Broken before and still broken: the conversion is kept (it isn't the cause), but
		// it isn't reported as a success either.
		$done = cpm_sites()[ $id ];
		if ( ! empty( $done['health']['problem'] ) ) {
			throw new CPM_Site_Broken( 'ClassicPress ' . $rel['version'] . ' is installed and the site is locked, but ' . $done['health']['problem'] . '. '
				. ( $before ? 'It had a problem before converting too (' . $before . '), so the conversion was kept. ' : 'It loaded right after converting, so the conversion was kept; click Check to see whether the problem lasts. ' )
				. 'Fix the plugin or theme the error names, then click Check.' );
		}
		cpm_job_finish( $id, true, 'Done: ClassicPress ' . $rel['version'] . ' is installed, the site is locked, and its pages load.', $log );
		return $log;
	} catch ( Exception $e ) {
		$log = array_merge( $log, $e instanceof CPM_Agent_Error ? $e->agent_log : array() );
		cpm_job_finish( $id, false, ( $e instanceof CPM_Site_Broken ? '' : 'Stopped: ' ) . $e->getMessage(), $log );
		throw $e;
	}
}

/* ----------------------------------------------------------------------
 * Updating a site's agent from the manager's copy (agent/cp-guard-agent)
 * -------------------------------------------------------------------- */

/** The manager's copy of the agent: relative path => contents, sorted; hidden files skipped. */
function cpm_agent_files() {
	static $files = null;
	if ( null === $files ) {
		$dir   = str_replace( '\\', '/', CPM_ROOT . '/agent/cp-guard-agent' );
		$files = array();
		$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			$rel = str_replace( '\\', '/', substr( $f->getPathname(), strlen( $dir ) + 1 ) );
			if ( $f->isFile() && ! preg_match( '~(^|/)\.~', $rel ) ) {
				$files[ $rel ] = (string) file_get_contents( $f->getPathname() );
			}
		}
		ksort( $files, SORT_STRING );
	}
	return $files;
}

/** Fingerprint of the manager's copy, made the same way the agent makes its own (agent_fingerprint()). */
function cpm_agent_fingerprint() {
	$all = '';
	foreach ( cpm_agent_files() as $rel => $data ) {
		$all .= $rel . "\n" . hash( 'sha256', $data ) . "\n";
	}
	return hash( 'sha256', $all );
}

/** The version in the manager's copy of the agent. */
function cpm_agent_version() {
	$files = cpm_agent_files();
	$core  = isset( $files['includes/class-cpga-core.php'] ) ? $files['includes/class-cpga-core.php'] : '';
	return preg_match( "/const\s+VERSION\s*=\s*'([^']+)'/", $core, $m ) ? $m[1] : '?';
}

/**
 * 'current' (same files as the manager's copy), 'outdated' (can be updated from here),
 * 'newer' (a later version than the manager's copy: sending ours would downgrade it),
 * 'manual' (an agent too old to update itself), or null (not checked yet).
 */
function cpm_agent_state( array $site ) {
	if ( empty( $site['status']['agent'] ) ) {
		return null;
	}
	// The site may have a later agent from another manager, or from before this manager was
	// rolled back. Same version with different files still counts as outdated.
	$mine = cpm_agent_version();
	if ( '?' !== $mine && version_compare( (string) $site['status']['agent'], $mine, '>' ) ) {
		return 'newer';
	}
	if ( empty( $site['status']['agent_files'] ) ) {
		return 'manual';
	}
	return hash_equals( cpm_agent_fingerprint(), (string) $site['status']['agent_files'] ) ? 'current' : 'outdated';
}

/**
 * Send the manager's copy of the agent to a site. The agent checks the files, backs
 * itself up, swaps them in and asks the new code for its status, putting itself back
 * if the new code fails. The manager then checks the site as usual. Returns the step log.
 */
function cpm_agent_update( $id ) {
	$sites = cpm_sites();
	$site  = $sites[ $id ];
	$log   = array();
	$token = cpm_job_start( $id, 'agent' );
	$v     = cpm_agent_version();
	try {
		if ( 'manual' === cpm_agent_state( $site ) ) {
			throw new RuntimeException( 'This site\'s agent (' . $site['status']['agent'] . ') can\'t update itself. Install agent ' . $v . ' by hand once (Agent plugin in the menu); after that it updates from here.' );
		}
		if ( 'newer' === cpm_agent_state( $site ) ) {
			throw new RuntimeException( 'This site\'s agent (' . $site['status']['agent'] . ') is newer than this manager\'s copy (' . $v . '), so updating would put an older agent back. Update this manager instead.' );
		}
		$files = array_map( 'base64_encode', cpm_agent_files() );
		cpm_job_note( $id, 'Sending agent ' . $v . ' (' . count( $files ) . ' files) to the site.', true );
		$out = cpm_call( $site, 'agent_update', array(
			'files'    => $files,
			'version'  => $v,
			'self_url' => $site['worker'],
			'job'      => $token,
		), 300 );
		$log = $out['log'];
		$r   = $out['result'];
		cpm_job_note( $id, ( $r['old'] === $r['new'] ? 'The site replaced its agent ' . $r['old'] . ' files with the newer ' . $r['new'] . ' files' : 'The site replaced agent ' . $r['old'] . ' with ' . $r['new'] ) . ' (backup: wp-content/cpga-data/agent-backups/' . $r['backup'] . ').' );
		$undo = ' To go back, copy wp-content/cpga-data/agent-backups/' . $r['backup'] . ' into wp-content/plugins/cp-guard-agent on the site.';
		if ( empty( $r['checked'] ) ) {
			// The site couldn't reach itself, so the new code hasn't run yet: run its first step from here.
			cpm_job_note( $id, 'Asking the new agent to refresh the guard plugin.' );
			try {
				cpm_call( $site, 'after_update', array(), 60 );
			} catch ( Exception $e ) {
				throw new RuntimeException( 'The new agent doesn\'t answer: ' . $e->getMessage() . $undo );
			}
		}
		cpm_job_note( $id, 'Checking the site.' );
		try {
			cpm_refresh( $id );
		} catch ( Exception $e ) {
			throw new RuntimeException( 'The new agent doesn\'t answer the status check: ' . $e->getMessage() . $undo );
		}
		if ( 'current' !== cpm_agent_state( cpm_sites()[ $id ] ) ) {
			cpm_job_note( $id, 'Note: the site\'s agent files still differ from the manager\'s copy. Click Check, and if it persists, update again.' );
		}
		foreach ( $log as $line ) {
			cpm_log( $site['label'] . ': ' . $line );
		}
		cpm_job_finish( $id, true, 'Done: agent ' . $v . ' is installed and answering.', $log );
		return $log;
	} catch ( Exception $e ) {
		$log = array_merge( $log, $e instanceof CPM_Agent_Error ? $e->agent_log : array() );
		cpm_log( $site['label'] . ': agent update stopped: ' . $e->getMessage() );
		cpm_job_finish( $id, false, 'Stopped: ' . preg_replace( '/^Agent: /', '', $e->getMessage() ), $log );
		throw $e;
	}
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
