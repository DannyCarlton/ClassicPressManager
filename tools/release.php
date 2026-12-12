<?php
/**
 * Classic Command: make a signed release. Run from the command line on the
 * computer that holds your release key; never upload this key anywhere.
 *
 *   php tools/release.php keygen     Once: make a signing key. The private key goes in
 *                                    your user folder (.cpm-release.key); the public key
 *                                    is written to lib/release-key.php. Commit that file.
 *   php tools/release.php build      Zip the manager and sign the zip. Writes
 *                                    dist/classiccommand-<version>.zip and .zip.sig
 *                                    (classicpressmanager-<version>.zip up to 1.3.4)
 *   php tools/release.php verify F   Check a zip against lib/release-key.php.
 *
 * Testing an update without publishing anything:
 *   php tools/release.php test-install         Copy the manager (without git) to a folder
 *                                              next to it, <this folder's name>-test, that
 *                                              uses your password, an empty data folder of
 *                                              its own, and takes releases from dist/.
 *   php tools/release.php build --as=1.3.0.1   A signed test release numbered 1.3.0.1;
 *                                              the repo isn't changed. Open the test copy
 *                                              and click Update manager.
 *   ... build --as=1.3.0.2 --broken            Same, but the new version fails its
 *                                              self-check, so the update must roll back.
 *   Don't publish --as or --broken builds on GitHub.
 *
 * Options: --key=PATH (private key file; default: .cpm-release.key in your user folder),
 *          --out=DIR (default: dist), --dir=PATH (test-install folder),
 *          --force (keygen: replace an existing key; test-install: replace the copy's files).
 *
 * Then on GitHub: create a release tagged v<version> and attach both files. Managers
 * offer it to their owners, check the signature with the public key they already
 * have, and install it only if it matches.
 *
 * @package ClassicCommand
 * @license GPL-2.0-or-later
 */

if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 403 );
	exit( 'Run this from the command line.' );
}

$root = str_replace( '\\', '/', dirname( __DIR__ ) );
$args = array_slice( $argv, 1 );
$cmd  = '';
$opt  = array( 'key' => '', 'out' => $root . '/dist', 'dir' => '', 'as' => '', 'force' => false, 'broken' => false );
$rest = array();
foreach ( $args as $a ) {
	if ( preg_match( '/^--(key|out|dir|as)=(.+)$/', $a, $m ) ) {
		$opt[ $m[1] ] = $m[2];
	} elseif ( '--force' === $a ) {
		$opt['force'] = true;
	} elseif ( '--broken' === $a ) {
		$opt['broken'] = true;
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

/**
 * The files that make up a release, relative to $root: what git tracks plus new files git
 * doesn't ignore (or every file when there's no git), minus config, data, dist and keys.
 */
function rel_files( $root ) {
	$files = array();
	$git   = is_dir( $root . '/.git' ) ? shell_exec( 'git -C ' . escapeshellarg( $root ) . ' ls-files -z --cached --others --exclude-standard' ) : null;
	if ( is_string( $git ) && '' !== $git ) {
		$files = array_filter( explode( "\0", $git ) );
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
			|| preg_match( '/(\.sqlite(-wal|-shm)?|\.key)$/', $rel )
			|| ! is_file( $root . '/' . $rel ) ) {
			continue;
		}
		$keep[] = $rel;
	}
	sort( $keep );
	return $keep;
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
			. "// Public key of the Classic Command release signer. The manager installs an\n"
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

		if ( is_dir( $root . '/.git' ) ) {
			$dirty = trim( (string) shell_exec( 'git -C ' . escapeshellarg( $root ) . ' status --porcelain' ) );
			if ( '' !== $dirty && '' === $opt['as'] ) {
				echo "Note: there are uncommitted changes. The release contains the files as they are on disk now:\n" . $dirty . "\n";
			}
		}
		$keep = rel_files( $root );

		// A test build: a higher number (and optionally a self-check that fails), repo untouched.
		$patched = null;
		if ( '' !== $opt['as'] ) {
			if ( ! preg_match( '/^\d+(\.\d+){1,3}$/', $opt['as'] ) || ! version_compare( $opt['as'], $ver, '>' ) ) {
				rel_fail( '--as needs a version number higher than ' . $ver . ', such as ' . $ver . '.1' );
			}
			$patched = str_replace( "'CPM_VERSION', '" . $ver . "'", "'CPM_VERSION', '" . $opt['as'] . "'", $fsrc );
			if ( $patched === $fsrc ) {
				rel_fail( 'Could not set the test version in lib/functions.php.' );
			}
			if ( $opt['broken'] ) {
				$patched = preg_replace( "/(define\\(\\s*'CPM_VERSION'[^;]*;)/", "$1\n// TEST BUILD (--broken): fails the update self-check, so the update must roll back.\nif ( isset( \$_GET['selfcheck'] ) ) {\n\thttp_response_code( 500 );\n\texit( 'Broken test build' );\n}\n", $patched, 1 );
			}
			echo 'TEST BUILD ' . $opt['as'] . ( $opt['broken'] ? ' (broken on purpose)' : '' ) . " for a test install. Don't publish it on GitHub.\n";
			$ver = $opt['as'];
		} elseif ( $opt['broken'] ) {
			rel_fail( '--broken only goes with --as (a test build).' );
		}
		foreach ( array( 'index.php', 'lib/functions.php', 'lib/update.php', 'lib/release-key.php', 'agent/cp-guard-agent/includes/class-cpga-core.php' ) as $must ) {
			if ( ! in_array( $must, $keep, true ) ) {
				rel_fail( 'The release would have no ' . $must . '.' );
			}
		}

		if ( ! is_dir( $opt['out'] ) && ! mkdir( $opt['out'], 0755, true ) ) {
			rel_fail( 'Could not create ' . $opt['out'] );
		}
		// The project was renamed from ClassicPress Manager. Managers up to 1.3.3 only install
		// classicpressmanager-X.zip with a ClassicPressManager/ folder inside, so 1.3.4 (the
		// release that teaches managers the new names) keeps the old ones; later releases use
		// classiccommand-X.zip and ClassicCommand/. Both are accepted from 1.3.4 on.
		$old_names = version_compare( $ver, '1.3.5', '<' );
		$zipbase   = $old_names ? 'classicpressmanager' : 'classiccommand';
		$zipfolder = $old_names ? 'ClassicPressManager/' : 'ClassicCommand/';
		$zipfile   = rtrim( $opt['out'], '/\\' ) . '/' . $zipbase . '-' . $ver . '.zip';
		@unlink( $zipfile );
		$z = new ZipArchive();
		if ( true !== $z->open( $zipfile, ZipArchive::CREATE ) ) {
			rel_fail( 'Could not create ' . $zipfile );
		}
		foreach ( $keep as $rel ) {
			if ( null !== $patched && 'lib/functions.php' === $rel ) {
				$z->addFromString( $zipfolder . $rel, $patched );
			} else {
				$z->addFile( $root . '/' . $rel, $zipfolder . $rel );
			}
		}
		$z->close();
		$sig = base64_encode( sodium_crypto_sign_detached( (string) file_get_contents( $zipfile ), $secret ) );
		file_put_contents( $zipfile . '.sig', $sig . "\n" );
		echo 'Built ' . $zipfile . ' (' . count( $keep ) . ' files, ' . number_format( filesize( $zipfile ) / 1024 ) . " KB)\n";
		echo 'Signed ' . $zipfile . ".sig\n\n";
		if ( null !== $patched ) {
			echo "Next: open the test copy (see test-install) and click Update manager in the sidebar.\n";
		} else {
			echo "Next: on GitHub, create a release tagged v$ver and attach both files. With the GitHub CLI:\n";
			echo "  gh release create v$ver \"$zipfile\" \"$zipfile.sig\" --title \"Classic Command $ver\" --notes \"...\"\n";
		}
		exit( 0 );

	case 'test-install':
		$dest = '' !== $opt['dir'] ? rtrim( str_replace( '\\', '/', $opt['dir'] ), '/' ) : dirname( $root ) . '/' . basename( $root ) . '-test';
		if ( file_exists( $dest . '/.git' ) ) {
			rel_fail( $dest . ' is a git checkout; pick another folder with --dir.' );
		}
		if ( is_dir( $dest ) && ! $opt['force'] ) {
			rel_fail( $dest . ' already exists. Add --force to replace its files with the current ones (its data folder and settings are kept).' );
		}
		if ( ! is_file( $root . '/config.php' ) ) {
			rel_fail( 'Set up this manager first (open it in a browser): the test copy takes its password and time zone from config.php.' );
		}
		$keep = rel_files( $root );
		foreach ( $keep as $rel ) {
			$to = $dest . '/' . $rel;
			if ( ! is_dir( dirname( $to ) ) && ! mkdir( dirname( $to ), 0755, true ) ) {
				rel_fail( 'Could not create ' . dirname( $to ) );
			}
			if ( ! copy( $root . '/' . $rel, $to ) ) {
				rel_fail( 'Could not copy ' . $rel );
			}
		}
		if ( ! is_file( $dest . '/config.php' ) ) {
			$cfg                  = (array) include $root . '/config.php';
			$cfg['storage']       = 'files';
			$cfg['data_dir']      = $dest . '/data';
			$cfg['sqlite_file']   = '';
			$cfg['db']            = array( 'host' => 'localhost', 'port' => '', 'name' => '', 'user' => '', 'pass' => '', 'prefix' => 'cpm_' );
			$cfg['update_source'] = $root . '/dist';
			file_put_contents( $dest . '/config.php', "<?php\n// TEST COPY of Classic Command, made by tools/release.php test-install on " . date( 'Y-m-d H:i' ) . ".\n"
				. "// Same password as the real manager; its own empty data folder; takes releases from\n// " . $root . "/dist instead of GitHub (update_source).\n"
				. 'return ' . var_export( $cfg, true ) . ";\n" );
		}
		echo 'Test copy: ' . $dest . ' (' . count( $keep ) . " files)\n";
		echo "  Open it in a browser at the address that matches this folder (next to the real manager's address,\n";
		echo '  ending in /' . basename( $dest ) . "/) and log in with your usual manager password. It has no sites.\n";
		echo '  It takes updates from ' . $root . "/dist. Make one with: php tools/release.php build --as=<higher version>\n";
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
		echo "Usage: php tools/release.php keygen | build [--as=X [--broken]] | verify <zip> | test-install   (see the top of this file)\n";
		exit( 1 );
}
