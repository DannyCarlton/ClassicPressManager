<?php
/**
 * ClassicPress Manager: make a signed release. Run from the command line on the
 * computer that holds your release key; never upload this key anywhere.
 *
 *   php tools/release.php keygen     Once: make a signing key. The private key goes in
 *                                    your user folder (.cpm-release.key); the public key
 *                                    is written to lib/release-key.php. Commit that file.
 *   php tools/release.php build      Zip the manager and sign the zip. Writes
 *                                    dist/classicpressmanager-<version>.zip and .zip.sig
 *   php tools/release.php verify F   Check a zip against lib/release-key.php.
 *
 * Options: --key=PATH (private key file; default: .cpm-release.key in your user folder),
 *          --out=DIR (default: dist), --force (keygen: replace an existing key).
 *
 * Then on GitHub: create a release tagged v<version> and attach both files. Managers
 * offer it to their owners, check the signature with the public key they already
 * have, and install it only if it matches.
 *
 * @package ClassicPressManager
 * @license GPL-2.0-or-later
 */

if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 403 );
	exit( 'Run this from the command line.' );
}

$root = str_replace( '\\', '/', dirname( __DIR__ ) );
$args = array_slice( $argv, 1 );
$cmd  = '';
$opt  = array( 'key' => '', 'out' => $root . '/dist', 'force' => false );
$rest = array();
foreach ( $args as $a ) {
	if ( preg_match( '/^--(key|out)=(.+)$/', $a, $m ) ) {
		$opt[ $m[1] ] = $m[2];
	} elseif ( '--force' === $a ) {
		$opt['force'] = true;
	} elseif ( '' === $cmd ) {
		$cmd = $a;
	} else {
		$rest[] = $a;
	}
}
if ( '' === $opt['key'] ) {
	$home       = getenv( 'USERPROFILE' ) ? getenv( 'USERPROFILE' ) : getenv( 'HOME' );
	$opt['key'] = rtrim( str_replace( '\\', '/', (string) $home ), '/' ) . '/.cpm-release.key';
}

function rel_fail( $msg ) {
	fwrite( STDERR, 'Error: ' . $msg . "\n" );
	exit( 1 );
}

if ( ! function_exists( 'sodium_crypto_sign_detached' ) ) {
	rel_fail( 'This PHP has no sodium extension (needed for signing). Enable extension=sodium in php.ini.' );
}

$pub_file = $root . '/lib/release-key.php';

switch ( $cmd ) {

	case 'keygen':
		if ( is_file( $opt['key'] ) && ! $opt['force'] ) {
			rel_fail( $opt['key'] . ' already exists. Managers in use trust its public key; replacing it means they can no longer check your releases until they get a release signed with the old key that carries the new public key. Use --force only if you mean that.' );
		}
		$pair   = sodium_crypto_sign_keypair();
		$secret = sodium_crypto_sign_secretkey( $pair );
		$public = sodium_crypto_sign_publickey( $pair );
		if ( false === file_put_contents( $opt['key'], base64_encode( $secret ) . "\n" ) ) {
			rel_fail( 'Could not write ' . $opt['key'] );
		}
		@chmod( $opt['key'], 0600 );
		file_put_contents( $pub_file, "<?php\n"
			. "// Public key of the ClassicPress Manager release signer. The manager installs an\n"
			. "// update from GitHub only if its signature matches this key. Made by\n"
			. "// tools/release.php keygen on " . gmdate( 'Y-m-d' ) . ". Not a secret.\n"
			. "return '" . base64_encode( $public ) . "';\n" );
		echo "Private key: {$opt['key']}\n  Keep it on this computer and in your own backups. Never commit or upload it.\n";
		echo "Public key:  lib/release-key.php\n  Commit this file. Every manager release must contain it.\n";
		exit( 0 );

	case 'build':
		if ( ! is_file( $opt['key'] ) ) {
			rel_fail( 'No private key at ' . $opt['key'] . '. Run: php tools/release.php keygen' );
		}
		$secret = base64_decode( trim( (string) file_get_contents( $opt['key'] ) ), true );
		if ( ! $secret || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret ) ) {
			rel_fail( $opt['key'] . ' is not a release key.' );
		}
		$shipped = is_file( $pub_file ) ? base64_decode( trim( (string) include $pub_file ), true ) : '';
		if ( ! hash_equals( (string) $shipped, sodium_crypto_sign_publickey_from_secretkey( $secret ) ) ) {
			rel_fail( 'lib/release-key.php does not hold the public key of ' . $opt['key'] . '. Managers would reject this release.' );
		}

		$fsrc = (string) file_get_contents( $root . '/lib/functions.php' );
		$asrc = (string) @file_get_contents( $root . '/agent/cp-guard-agent/includes/class-cpga-core.php' );
		$ver  = preg_match( "/define\\(\\s*'CPM_VERSION',\\s*'([0-9.]+)'/", $fsrc, $m ) ? $m[1] : '';
		$aver = preg_match( "/const\\s+VERSION\\s*=\\s*'([0-9.]+)'/", $asrc, $m ) ? $m[1] : '';
		if ( '' === $ver ) {
			rel_fail( 'Could not read CPM_VERSION from lib/functions.php.' );
		}
		if ( $aver !== $ver ) {
			echo "Note: the manager is $ver and the agent is $aver. That's allowed, but they usually match.\n";
		}

		// Which files: what git tracks (so stray local files stay out), or every file.
		$files = array();
		$git   = is_dir( $root . '/.git' ) ? shell_exec( 'git -C ' . escapeshellarg( $root ) . ' ls-files -z' ) : null;
		if ( is_string( $git ) && '' !== $git ) {
			$files = array_filter( explode( "\0", $git ) );
			$dirty = trim( (string) shell_exec( 'git -C ' . escapeshellarg( $root ) . ' status --porcelain' ) );
			if ( '' !== $dirty ) {
				echo "Note: there are uncommitted changes. The release contains the files as they are on disk now:\n" . $dirty . "\n";
			}
		} else {
			$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $f ) {
				if ( $f->isFile() ) {
					$files[] = str_replace( '\\', '/', substr( $f->getPathname(), strlen( $root ) + 1 ) );
				}
			}
		}
		$files[] = 'lib/release-key.php'; // always, even before it's committed
		$keep    = array();
		foreach ( array_unique( $files ) as $rel ) {
			$rel = str_replace( '\\', '/', $rel );
			if ( preg_match( '~^(\.git/|dist/|config\.php$|___config\.php$)~', $rel )
				|| ( 0 === strpos( $rel, 'data/' ) && ! in_array( $rel, array( 'data/.htaccess', 'data/index.php' ), true ) )
				|| preg_match( '/\.sqlite(-wal|-shm)?$/', $rel )
				|| ! is_file( $root . '/' . $rel ) ) {
				continue;
			}
			$keep[] = $rel;
		}
		sort( $keep );
		foreach ( array( 'index.php', 'lib/functions.php', 'lib/update.php', 'lib/release-key.php', 'agent/cp-guard-agent/includes/class-cpga-core.php' ) as $must ) {
			if ( ! in_array( $must, $keep, true ) ) {
				rel_fail( 'The release would have no ' . $must . '.' );
			}
		}

		if ( ! is_dir( $opt['out'] ) && ! mkdir( $opt['out'], 0755, true ) ) {
			rel_fail( 'Could not create ' . $opt['out'] );
		}
		$zipfile = rtrim( $opt['out'], '/\\' ) . '/classicpressmanager-' . $ver . '.zip';
		@unlink( $zipfile );
		$z = new ZipArchive();
		if ( true !== $z->open( $zipfile, ZipArchive::CREATE ) ) {
			rel_fail( 'Could not create ' . $zipfile );
		}
		foreach ( $keep as $rel ) {
			$z->addFile( $root . '/' . $rel, 'ClassicPressManager/' . $rel );
		}
		$z->close();
		$sig = base64_encode( sodium_crypto_sign_detached( (string) file_get_contents( $zipfile ), $secret ) );
		file_put_contents( $zipfile . '.sig', $sig . "\n" );
		echo 'Built ' . $zipfile . ' (' . count( $keep ) . ' files, ' . number_format( filesize( $zipfile ) / 1024 ) . " KB)\n";
		echo 'Signed ' . $zipfile . ".sig\n\n";
		echo "Next: on GitHub, create a release tagged v$ver and attach both files. With the GitHub CLI:\n";
		echo "  gh release create v$ver \"$zipfile\" \"$zipfile.sig\" --title \"ClassicPress Manager $ver\" --notes \"...\"\n";
		exit( 0 );

	case 'verify':
		$zipfile = isset( $rest[0] ) ? $rest[0] : '';
		if ( ! is_file( $zipfile ) || ! is_file( $zipfile . '.sig' ) ) {
			rel_fail( 'Give the path of a zip that has a .sig file next to it.' );
		}
		$public = is_file( $pub_file ) ? base64_decode( trim( (string) include $pub_file ), true ) : '';
		$sig    = base64_decode( trim( (string) file_get_contents( $zipfile . '.sig' ) ), true );
		$ok     = $public && $sig && sodium_crypto_sign_verify_detached( $sig, (string) file_get_contents( $zipfile ), $public );
		echo $ok ? "Signature OK.\n" : "Signature does NOT match lib/release-key.php.\n";
		exit( $ok ? 0 : 1 );

	default:
		echo "Usage: php tools/release.php keygen | build | verify <zip>   (see the top of this file)\n";
		exit( 1 );
}
