<?php
/**
 * Classic Command: used only while building the Docker image (see Dockerfile).
 *
 *   php docker/fetch-release.php <build folder> <output folder> [version] [owner/repo]
 *
 * Puts the manager's files in the output folder:
 *   version empty   the signed release matching CPM_VERSION in the build folder's lib/functions.php
 *   version X.Y.Z   the signed release X.Y.Z
 *   version local   the build folder's own files, as they are (for testing unreleased code)
 *
 * A release is downloaded from the repository's GitHub release page and used only if its
 * signature matches lib/release-key.php in the build folder, the same check the manager
 * makes before updating itself. Any problem stops the build.
 *
 * @package ClassicCommand
 * @license GPL-2.0-or-later
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

function cpmd_fail( $message ) {
	fwrite( STDERR, 'Classic Command image: ' . $message . "\n" );
	exit( 1 );
}

function cpmd_say( $message ) {
	echo 'Classic Command image: ', $message, "\n";
}

function cpmd_version_of( $root ) {
	$php = (string) @file_get_contents( $root . '/lib/functions.php' );
	return preg_match( "/define\\(\\s*'CPM_VERSION',\\s*'([0-9.]+)'/", $php, $m ) ? $m[1] : '';
}

/** Download a URL (following GitHub's redirect to its file storage), or stop the build. */
function cpmd_fetch( $url ) {
	$ch = curl_init( $url );
	curl_setopt_array( $ch, array(
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => true,
		CURLOPT_MAXREDIRS      => 5,
		CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
		CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
		CURLOPT_CONNECTTIMEOUT => 20,
		CURLOPT_TIMEOUT        => 180,
		CURLOPT_USERAGENT      => 'ClassicCommand-docker-build',
	) );
	$body = curl_exec( $ch );
	$code = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
	$err  = curl_error( $ch );
	curl_close( $ch );
	if ( false === $body || 200 !== $code ) {
		return array( null, $err ? $err : 'HTTP ' . $code );
	}
	return array( $body, '' );
}

/** Files that never belong in the image: settings, stored data, keys, build leftovers. */
function cpmd_skip( $rel ) {
	if ( preg_match( '~^(\.git(/|$)|\.github/|config\.php$|___config\.php$|dist/)~', $rel ) ) {
		return true;
	}
	if ( preg_match( '~\.(key|sqlite|sqlite-wal|sqlite-shm)$~', $rel ) ) {
		return true;
	}
	return 0 === strpos( $rel, 'data/' ) && ! in_array( $rel, array( 'data/.htaccess', 'data/index.php' ), true );
}

function cpmd_copy_tree( $from, $to ) {
	$from = rtrim( $from, '/' );
	$n    = 0;
	$it   = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $from, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $f ) {
		if ( ! $f->isFile() || $f->isLink() ) {
			continue;
		}
		$rel = substr( $f->getPathname(), strlen( $from ) + 1 );
		if ( cpmd_skip( $rel ) ) {
			continue;
		}
		$dest = $to . '/' . $rel;
		if ( ! is_dir( dirname( $dest ) ) ) {
			mkdir( dirname( $dest ), 0755, true );
		}
		if ( ! copy( $f->getPathname(), $dest ) ) {
			cpmd_fail( 'Could not copy ' . $rel );
		}
		$n++;
	}
	return $n;
}

$ctx     = rtrim( isset( $argv[1] ) ? $argv[1] : '', '/' );
$out     = rtrim( isset( $argv[2] ) ? $argv[2] : '', '/' );
$version = trim( isset( $argv[3] ) ? $argv[3] : '' );
$repo    = trim( isset( $argv[4] ) && '' !== trim( $argv[4] ) ? $argv[4] : 'DannyCarlton/ClassicCommand' );

if ( '' === $ctx || '' === $out ) {
	cpmd_fail( 'usage: php fetch-release.php <build folder> <output folder> [version|local] [owner/repo]' );
}
if ( ! is_file( $ctx . '/index.php' ) || ! is_file( $ctx . '/lib/functions.php' ) ) {
	cpmd_fail( 'Build from the Classic Command folder (the one with index.php and the Dockerfile in it).' );
}
if ( is_dir( $out ) && count( (array) scandir( $out ) ) > 2 ) {
	cpmd_fail( $out . ' is not empty.' );
}
@mkdir( $out, 0755, true );

if ( '' === $version ) {
	$version = cpmd_version_of( $ctx );
	if ( '' === $version ) {
		cpmd_fail( 'Could not read CPM_VERSION from lib/functions.php.' );
	}
}

if ( 'local' === $version ) {
	cpmd_say( 'Using the files in the build folder as they are (CPM_VERSION=local). For testing only: these files are not checked against a signed release.' );
	cpmd_copy_tree( $ctx, $out );
	$version = cpmd_version_of( $out );
} else {
	if ( ! preg_match( '/^[0-9]+(\.[0-9]+)*$/', $version ) ) {
		cpmd_fail( 'Not a version number: ' . $version );
	}
	if ( ! preg_match( '~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~', $repo ) ) {
		cpmd_fail( 'Not a GitHub owner/repository: ' . $repo );
	}
	if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) || ! class_exists( 'ZipArchive' ) ) {
		cpmd_fail( 'This PHP lacks sodium or zip.' );
	}
	$key = is_file( $ctx . '/lib/release-key.php' ) ? base64_decode( trim( (string) include $ctx . '/lib/release-key.php' ), true ) : false;
	if ( ! $key || 32 !== strlen( $key ) ) {
		cpmd_fail( 'lib/release-key.php in the build folder holds no valid release key.' );
	}

	$zip  = null;
	$sig  = null;
	$tried = array();
	// classiccommand-X.zip from 1.3.5 on; classicpressmanager-X.zip (the first name) up to 1.3.4.
	foreach ( array( 'v' . $version, $version ) as $tag ) {
		foreach ( array( 'classiccommand', 'classicpressmanager' ) as $name ) {
			$base = 'https://github.com/' . $repo . '/releases/download/' . $tag . '/' . $name . '-' . $version . '.zip';
			list( $zip, $why ) = cpmd_fetch( $base );
			if ( null !== $zip ) {
				cpmd_say( 'Downloaded ' . $base );
				list( $sig, $why ) = cpmd_fetch( $base . '.sig' );
				if ( null === $sig ) {
					cpmd_fail( 'Release ' . $version . ' has a zip but its .sig could not be downloaded (' . $why . ').' );
				}
				break 2;
			}
			$tried[] = $tag . '/' . $name . ' (' . $why . ')';
		}
	}
	if ( null === $zip ) {
		cpmd_fail( 'Could not download release ' . $version . ' from ' . $repo . ': tried ' . implode( ', ', $tried ) . '. Is it published, with classiccommand-' . $version . '.zip (or classicpressmanager-' . $version . '.zip) attached?' );
	}

	$raw = base64_decode( trim( $sig ), true );
	if ( ! $raw || 64 !== strlen( $raw ) || ! sodium_crypto_sign_verify_detached( $raw, $zip, $key ) ) {
		cpmd_fail( 'The signature of release ' . $version . ' does not match lib/release-key.php. Not building.' );
	}
	cpmd_say( 'Signature checked: release ' . $version . ' was signed with the key in lib/release-key.php.' );

	$tmpzip = sys_get_temp_dir() . '/cpm-release-' . getmypid() . '.zip';
	$unpack = sys_get_temp_dir() . '/cpm-release-' . getmypid();
	file_put_contents( $tmpzip, $zip );
	$z = new ZipArchive();
	if ( true !== $z->open( $tmpzip ) ) {
		cpmd_fail( 'Could not open the release zip.' );
	}
	for ( $i = 0; $i < $z->numFiles; $i++ ) {
		$name = (string) $z->getNameIndex( $i );
		if ( false !== strpos( $name, '..' ) || '/' === substr( $name, 0, 1 ) || false !== strpos( $name, '\\' ) ) {
			cpmd_fail( 'The release zip contains an unsafe file name: ' . $name );
		}
	}
	if ( ! $z->extractTo( $unpack ) ) {
		cpmd_fail( 'Could not unpack the release zip.' );
	}
	$z->close();
	unlink( $tmpzip );
	$pkg = $unpack;
	foreach ( array( 'ClassicCommand', 'ClassicPressManager' ) as $sub ) {
		if ( is_file( $unpack . '/' . $sub . '/index.php' ) ) {
			$pkg = $unpack . '/' . $sub;
			break;
		}
	}
	if ( cpmd_version_of( $pkg ) !== $version ) {
		cpmd_fail( 'The release zip holds version ' . ( cpmd_version_of( $pkg ) ? cpmd_version_of( $pkg ) : 'unknown' ) . ', not ' . $version . '.' );
	}
	cpmd_copy_tree( $pkg, $out );
}

// A container replaces its files by pulling a new image, so the manager must know it's
// in one and not offer its own updater. Releases before that can't be used.
if ( false === strpos( (string) @file_get_contents( $out . '/lib/update.php' ), 'CPM_DOCKER' ) ) {
	cpmd_fail( 'Version ' . $version . ' was made before Docker support (1.3.2). Build 1.3.2 or later.' );
}
@mkdir( $out . '/data', 0755, true );
cpmd_say( 'Ready: Classic Command ' . $version . '.' );
