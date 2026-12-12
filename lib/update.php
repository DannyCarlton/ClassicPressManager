<?php
/**
 * Classic Command: updating the manager itself from signed GitHub releases.
 *
 * A release is a GitHub Release (tag vX.Y.Z) with two files attached, made by
 * tools/release.php: classiccommand-X.Y.Z.zip and classiccommand-X.Y.Z.zip.sig. Releases
 * up to 1.3.4 were named classicpressmanager-X.Y.Z.zip (the project's first name), and
 * both names are accepted, so a manager can always read an older release.
 * The manager installs it only if the signature matches the public key in
 * lib/release-key.php of the version already installed, so a release can only come
 * from whoever holds the private key, even if the GitHub account were taken over.
 *
 * Never touched by an update: config.php, the data folder, and anything not in the
 * release. The agent folder is replaced as a whole, so every manager on a release
 * sends its sites exactly the same agent.
 *
 * cpm_update_apply() needs nothing else from the manager, so it can be tested alone.
 *
 * @package ClassicCommand
 * @license GPL-2.0-or-later
 */

/**
 * The GitHub repository managers look for releases in (config.php 'update_repo' for a fork).
 * The repository was renamed from ClassicPressManager to ClassicCommand; a config.php that
 * still names the old one is read as the new one, because GitHub's release files carry the
 * new name and the download check below compares them with this.
 */
function cpm_update_repo() {
	$r = function_exists( 'cpm_config' ) ? (string) cpm_config( 'update_repo' ) : '';
	if ( 0 === strcasecmp( $r, 'DannyCarlton/ClassicPressManager' ) ) {
		$r = 'DannyCarlton/ClassicCommand';
	}
	return preg_match( '~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~', $r ) ? $r : 'DannyCarlton/ClassicCommand';
}

/** A release package's file name: classiccommand-X.zip, or classicpressmanager-X.zip up to 1.3.4. Returns the version or ''. */
function cpm_update_package_version( $name, $sig = false ) {
	return preg_match( '/^(?:classiccommand|classicpressmanager)-([0-9.]+)\.zip' . ( $sig ? '\.sig' : '' ) . '$/i', basename( (string) $name ), $m ) ? rtrim( $m[1], '.' ) : '';
}

/** The folder inside an unpacked release that holds the manager: ClassicCommand/, ClassicPressManager/ (up to 1.3.4), or the top. */
function cpm_update_package_root( $dir ) {
	foreach ( array( 'ClassicCommand', 'ClassicPressManager' ) as $sub ) {
		if ( is_file( $dir . '/' . $sub . '/index.php' ) ) {
			return $dir . '/' . $sub;
		}
	}
	return $dir;
}

/**
 * A folder to take releases from instead of GitHub (config.php 'update_source'), or ''.
 * For testing updates on a test copy (tools/release.php test-install); the signature is
 * checked exactly as for GitHub.
 */
function cpm_update_folder() {
	$f = function_exists( 'cpm_config' ) ? trim( (string) cpm_config( 'update_source' ) ) : '';
	return '' === $f ? '' : rtrim( str_replace( '\\', '/', $f ), '/' );
}

/** Where releases come from, in words. */
function cpm_update_source_label() {
	return '' !== cpm_update_folder() ? 'the test folder ' . cpm_update_folder() : cpm_update_repo() . ' on GitHub';
}

/** The release signer's public key (raw 32 bytes), or '' when there isn't one. */
function cpm_release_public_key( $root = null ) {
	$file = ( $root ? $root : CPM_ROOT ) . '/lib/release-key.php';
	if ( ! is_file( $file ) ) {
		return '';
	}
	$raw = base64_decode( trim( (string) include $file ), true );
	return ( $raw && 32 === strlen( $raw ) ) ? $raw : '';
}

/** Why this installation can't update itself from here, or null. */
function cpm_self_update_blocker() {
	// Set by the Docker image. Files changed inside a container are lost when it's
	// recreated, so a container is updated by pulling the new image instead.
	if ( getenv( 'CPM_DOCKER' ) ) {
		return 'This manager runs in a Docker container, so update it by pulling the new image (docker compose pull, then docker compose up -d), not from here. Your settings and sites are kept in the data volume.';
	}
	if ( file_exists( CPM_ROOT . '/.git' ) ) {
		return 'This manager is a git checkout, so it updates with git pull, not from here.';
	}
	if ( ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
		return 'PHP\'s sodium extension is missing, so downloads can\'t be checked. Turn on extension=sodium in php.ini.';
	}
	if ( ! class_exists( 'ZipArchive' ) ) {
		return 'PHP\'s zip extension is missing, so a download can\'t be unpacked.';
	}
	if ( ! function_exists( 'token_get_all' ) ) {
		return 'PHP\'s tokenizer extension is off, so new files can\'t be checked for errors first.';
	}
	if ( '' === cpm_release_public_key() ) {
		return 'There is no release key in lib/release-key.php, so downloads can\'t be checked. Update by copying the files by hand this once.';
	}
	foreach ( array( CPM_ROOT, CPM_ROOT . '/lib', CPM_ROOT . '/index.php' ) as $p ) {
		if ( ! is_writable( $p ) ) {
			return 'PHP can\'t write to ' . $p . ', so the manager can\'t replace its own files. Update by copying the files by hand.';
		}
	}
	return null;
}

/**
 * The latest release on GitHub, cached for an hour (GitHub allows 60 unauthenticated
 * lookups an hour per address); Check for updates skips the cache. 'version' is null
 * when none is published.
 */
function cpm_manager_release( $force = false ) {
	$dir = cpm_update_folder();
	if ( '' !== $dir ) {
		if ( ! is_dir( $dir ) ) {
			throw new RuntimeException( 'update_source in config.php names a folder that doesn\'t exist: ' . $dir );
		}
		$best = null;
		foreach ( (array) glob( $dir . '/*.zip' ) as $z ) {
			$v = cpm_update_package_version( $z );
			if ( '' !== $v && is_file( $z . '.sig' ) && ( ! $best || version_compare( $v, $best[0], '>' ) ) ) {
				$best = array( $v, str_replace( '\\', '/', $z ) );
			}
		}
		return array(
			'version'   => $best ? $best[0] : null,
			'tag'       => '',
			'name'      => '',
			'notes'     => '',
			'url'       => '',
			'published' => '',
			'zip'       => $best ? $best[1] : '',
			'sig'       => $best ? $best[1] . '.sig' : '',
			'checked'   => time(),
			'repo'      => 'folder',
			'local'     => true,
		);
	}
	$cached = cpm_store()->get( 'manager_release' );
	if ( ! $force && $cached && $cached['checked'] > time() - 3600 && ( ! isset( $cached['repo'] ) || $cached['repo'] === cpm_update_repo() ) ) {
		return $cached;
	}
	$r = cpm_http( 'https://api.github.com/repos/' . cpm_update_repo() . '/releases/latest', array(
		'timeout' => 30,
		'headers' => array( 'Accept: application/vnd.github+json' ),
	) );
	if ( 404 === $r['code'] ) {
		$info = array( 'version' => null, 'checked' => time(), 'repo' => cpm_update_repo() );
		cpm_store()->set( 'manager_release', $info );
		return $info;
	}
	$j = json_decode( $r['body'], true );
	if ( 200 !== $r['code'] || empty( $j['tag_name'] ) ) {
		if ( $cached ) {
			return $cached;
		}
		throw new RuntimeException( 'Could not check GitHub for a newer manager: ' . ( $r['error'] ? $r['error'] : 'HTTP ' . $r['code'] ) );
	}
	// A zip and its .sig with the same name; classiccommand-X.zip wins over the old name
	// when a release has both.
	$urls = array();
	foreach ( isset( $j['assets'] ) ? (array) $j['assets'] : array() as $a ) {
		$n = isset( $a['name'] ) ? strtolower( (string) $a['name'] ) : '';
		if ( '' !== cpm_update_package_version( $n ) || '' !== cpm_update_package_version( $n, true ) ) {
			$urls[ $n ] = isset( $a['browser_download_url'] ) ? (string) $a['browser_download_url'] : '';
		}
	}
	$zip = '';
	$sig = '';
	foreach ( array( 'classiccommand-', 'classicpressmanager-' ) as $prefix ) {
		foreach ( $urls as $n => $u ) {
			if ( 0 === strpos( $n, $prefix ) && '.zip' === substr( $n, -4 ) && ! empty( $urls[ $n . '.sig' ] ) ) {
				$zip = $u;
				$sig = $urls[ $n . '.sig' ];
				break 2;
			}
		}
	}
	$info = array(
		'version'   => ltrim( (string) $j['tag_name'], 'vV' ),
		'tag'       => (string) $j['tag_name'],
		'name'      => isset( $j['name'] ) ? (string) $j['name'] : '',
		'notes'     => isset( $j['body'] ) ? substr( (string) $j['body'], 0, 4000 ) : '',
		'url'       => isset( $j['html_url'] ) ? (string) $j['html_url'] : '',
		'published' => isset( $j['published_at'] ) ? (string) $j['published_at'] : '',
		'zip'       => $zip,
		'sig'       => $sig,
		'checked'   => time(),
		'repo'      => cpm_update_repo(),
	);
	cpm_store()->set( 'manager_release', $info );
	return $info;
}

function cpm_manager_update_available( $rel ) {
	return is_array( $rel ) && ! empty( $rel['version'] ) && version_compare( $rel['version'], CPM_VERSION, '>' );
}

/**
 * Ask the freshly installed manager whether it loads, using a one-time token so the
 * check needs no login. Returns array( 'ok' => true|false|null, 'why' => text );
 * null means the manager couldn't reach itself, which says nothing about the code.
 */
function cpm_update_selfcheck( $expect ) {
	if ( empty( $_SERVER['HTTP_HOST'] ) ) {
		return array( 'ok' => null, 'why' => 'not running on a web server' );
	}
	$token = bin2hex( random_bytes( 16 ) );
	cpm_store()->set( 'selfcheck', array( 'token' => $token, 'expires' => time() + 300 ) );
	$https = ! empty( $_SERVER['HTTPS'] ) && 'off' !== $_SERVER['HTTPS'];
	$url   = ( $https ? 'https' : 'http' ) . '://' . $_SERVER['HTTP_HOST'] . rtrim( str_replace( '\\', '/', dirname( $_SERVER['SCRIPT_NAME'] ) ), '/' ) . '/index.php?selfcheck=' . $token;
	$why   = '';
	for ( $try = 0; $try < 4; $try++ ) {
		if ( $try ) {
			sleep( 3 ); // PHP's cache may serve the old files for a moment
		}
		$r = cpm_http( $url, array( 'timeout' => 30 ) );
		if ( $r['error'] ) {
			cpm_store()->set( 'selfcheck', null );
			return array( 'ok' => null, 'why' => 'the manager couldn\'t reach itself (' . $r['error'] . ')' );
		}
		$j = json_decode( $r['body'], true );
		if ( is_array( $j ) && ! empty( $j['ok'] ) && isset( $j['version'] ) && $j['version'] === $expect ) {
			cpm_store()->set( 'selfcheck', null );
			return array( 'ok' => true, 'why' => 'the new manager answered' );
		}
		$why = is_array( $j ) && isset( $j['version'] )
			? 'it still answers as version ' . $j['version']
			: 'it answered HTTP ' . $r['code'] . ( '' === trim( strip_tags( $r['body'] ) ) ? ' with an empty page' : ': ' . substr( trim( strip_tags( $r['body'] ) ), 0, 200 ) );
	}
	cpm_store()->set( 'selfcheck', null );
	return array( 'ok' => false, 'why' => $why );
}

/**
 * Download the latest release, check it, and install it over this manager, with the
 * steps going to the 'manager' job so the page can show them. Returns the step log.
 */
function cpm_manager_update() {
	$log = array();
	$say = function ( $text ) use ( &$log ) {
		$log[] = $text;
		cpm_job_note( 'manager', $text );
	};
	cpm_job_start( 'manager', 'manager' );
	$zipfile = '';
	try {
		$why = cpm_self_update_blocker();
		if ( $why ) {
			throw new RuntimeException( $why );
		}
		$say( 'Looking for the latest release in ' . cpm_update_source_label() . '.' );
		$rel = cpm_manager_release( true );
		if ( ! cpm_manager_update_available( $rel ) ) {
			throw new RuntimeException( 'There is no release newer than ' . CPM_VERSION . ' in ' . cpm_update_source_label() . '.' );
		}
		if ( '' === $rel['zip'] || '' === $rel['sig'] ) {
			throw new RuntimeException( 'Release ' . $rel['version'] . ' has no signed package attached (classiccommand-' . $rel['version'] . '.zip and .zip.sig), so it can\'t be installed from here.' );
		}
		if ( ! empty( $rel['local'] ) ) {
			$say( 'Reading test release ' . $rel['version'] . ' and its signature from ' . cpm_update_folder() . '.' );
			$zbody = (string) @file_get_contents( $rel['zip'] );
			$sbody = (string) @file_get_contents( $rel['sig'] );
			if ( '' === $zbody || '' === $sbody ) {
				throw new RuntimeException( 'Could not read ' . $rel['zip'] . ' and its .sig file.' );
			}
		} else {
			$prefix = 'https://github.com/' . cpm_update_repo() . '/releases/download/';
			if ( 0 !== strpos( $rel['zip'], $prefix ) || 0 !== strpos( $rel['sig'], $prefix ) ) {
				throw new RuntimeException( 'The release files aren\'t on ' . cpm_update_repo() . '\'s release page, so they were not downloaded.' );
			}
			$say( 'Downloading Classic Command ' . $rel['version'] . ' and its signature.' );
			$z = cpm_http( $rel['zip'], array( 'timeout' => 120 ) );
			$s = cpm_http( $rel['sig'], array( 'timeout' => 30 ) );
			if ( $z['error'] || 200 !== $z['code'] || $s['error'] || 200 !== $s['code'] ) {
				throw new RuntimeException( 'The download failed: ' . ( $z['error'] ? $z['error'] : ( $s['error'] ? $s['error'] : 'HTTP ' . $z['code'] . ' / ' . $s['code'] ) ) );
			}
			$zbody = $z['body'];
			$sbody = $s['body'];
		}
		if ( strlen( $zbody ) > 30 * 1048576 ) {
			throw new RuntimeException( 'The download is larger than a manager release should be.' );
		}
		$zipfile = cpm_data_dir() . '/update-' . gmdate( 'Ymd-His' ) . '.zip';
		if ( false === file_put_contents( $zipfile, $zbody ) ) {
			throw new RuntimeException( 'Could not save the download in ' . cpm_data_dir() );
		}

		$res = cpm_update_apply( CPM_ROOT, cpm_data_dir(), $zipfile, $sbody, cpm_release_public_key(), CPM_VERSION, $say, 'cpm_update_selfcheck' );
		@unlink( $zipfile );
		cpm_log( 'Manager updated from ' . $res['old'] . ' to ' . $res['new'] . ' (backup ' . $res['backup'] . ')' );
		cpm_job_finish( 'manager', true, 'Done: Classic Command ' . $res['new'] . ' is installed. Close this window to load it; sites then offer Update agent if the agent changed.', $log );
		return $log;
	} catch ( Exception $e ) {
		if ( $zipfile ) {
			@unlink( $zipfile );
		}
		cpm_log( 'Manager update stopped: ' . $e->getMessage() );
		cpm_job_finish( 'manager', false, 'Stopped: ' . $e->getMessage(), $log );
		throw $e;
	}
}

/* ----------------------------------------------------------------------
 * The installer. Self-contained: plain PHP, no other manager functions.
 * -------------------------------------------------------------------- */

/** Files under $dir, relative, with forward slashes. */
function cpm_update_tree( $dir ) {
	$out = array();
	if ( ! is_dir( $dir ) ) {
		return $out;
	}
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $f ) {
		if ( $f->isFile() ) {
			$out[] = str_replace( '\\', '/', substr( $f->getPathname(), strlen( rtrim( $dir, '/\\' ) ) + 1 ) );
		}
	}
	sort( $out, SORT_STRING );
	return $out;
}

/** Replace one file: write next to it, then rename over it (or write in place where Windows refuses). */
function cpm_update_put( $path, $data ) {
	if ( ! is_dir( dirname( $path ) ) && ! @mkdir( dirname( $path ), 0755, true ) ) {
		throw new RuntimeException( 'Could not create ' . dirname( $path ) );
	}
	$tmp = $path . '.cpm-new';
	if ( false === @file_put_contents( $tmp, $data ) ) {
		throw new RuntimeException( 'Could not write ' . $path );
	}
	@chmod( $tmp, 0644 );
	if ( ! @rename( $tmp, $path ) ) {
		$ok = false !== @file_put_contents( $path, $data );
		@unlink( $tmp );
		if ( ! $ok ) {
			throw new RuntimeException( 'Could not replace ' . $path );
		}
	}
	if ( function_exists( 'opcache_invalidate' ) ) {
		@opcache_invalidate( $path, true );
	}
}

function cpm_update_rmdir( $dir ) {
	if ( ! is_dir( $dir ) || is_link( $dir ) ) {
		return;
	}
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $it as $f ) {
		( $f->isDir() && ! $f->isLink() ) ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() );
	}
	@rmdir( $dir );
}

/**
 * Check a downloaded release and install it over the manager in $root.
 *
 * $work:      a writable folder for unpacking and backups (the data folder).
 * $sig_b64:   the .sig file's contents. $pubkey: raw public key.
 * $current:   the installed version; only newer releases are accepted.
 * $say:       callback for progress lines. $selfcheck: callback($new_version) returning
 *             array( 'ok' => true|false|null, 'why' => text ); false puts the backup back.
 * Returns array( 'old', 'new', 'backup' ). Throws on any problem, with nothing changed
 * (or everything put back).
 */
function cpm_update_apply( $root, $work, $zipfile, $sig_b64, $pubkey, $current, callable $say, $selfcheck = null ) {
	$root  = rtrim( str_replace( '\\', '/', $root ), '/' );
	$work  = rtrim( str_replace( '\\', '/', $work ), '/' );
	$stamp = gmdate( 'Ymd-His' );

	// 1. The signature, before the zip is even opened.
	$say( 'Checking the release signature.' );
	$sig  = base64_decode( trim( (string) $sig_b64 ), true );
	$data = (string) @file_get_contents( $zipfile );
	if ( ! $sig || 64 !== strlen( $sig ) || 32 !== strlen( (string) $pubkey ) || ! sodium_crypto_sign_verify_detached( $sig, $data, $pubkey ) ) {
		throw new RuntimeException( 'The download\'s signature doesn\'t match the release key this manager trusts, so it was not installed. It may have been changed after it was published.' );
	}
	unset( $data );

	// 2. Unpack and check what's inside.
	$tmp = $work . '/update-tmp-' . $stamp;
	try {
		$z = new ZipArchive();
		if ( true !== $z->open( $zipfile ) ) {
			throw new RuntimeException( 'Could not open the download.' );
		}
		for ( $i = 0; $i < $z->numFiles; $i++ ) {
			$n = (string) $z->getNameIndex( $i );
			if ( false !== strpos( $n, '..' ) || '/' === substr( $n, 0, 1 ) || false !== strpos( $n, '\\' ) || preg_match( '~^[A-Za-z]:~', $n ) ) {
				throw new RuntimeException( 'The download contains an unsafe file name: ' . $n );
			}
		}
		if ( ! $z->extractTo( $tmp ) ) {
			throw new RuntimeException( 'Could not unpack the download.' );
		}
		$z->close();
		$pkg = cpm_update_package_root( $tmp );
		if ( ! is_file( $pkg . '/index.php' ) || ! is_file( $pkg . '/lib/functions.php' ) ) {
			throw new RuntimeException( 'The download isn\'t a Classic Command release.' );
		}
		$new = preg_match( "/define\\(\\s*'CPM_VERSION',\\s*'([0-9.]+)'/", (string) file_get_contents( $pkg . '/lib/functions.php' ), $m ) ? $m[1] : '';
		if ( '' === $new || ! version_compare( $new, $current, '>' ) ) {
			throw new RuntimeException( 'The download is version ' . ( $new ? $new : 'unknown' ) . ', which isn\'t newer than ' . $current . '.' );
		}
		$say( 'The download is Classic Command ' . $new . ', signed with the trusted key.' );

		$files = cpm_update_tree( $pkg );
		foreach ( $files as $rel ) {
			if ( preg_match( '~^(config\.php|___config\.php|\.git/)~', $rel ) || ( 0 === strpos( $rel, 'data/' ) && ! in_array( $rel, array( 'data/.htaccess', 'data/index.php' ), true ) ) ) {
				throw new RuntimeException( 'The download contains ' . $rel . ', which an update must never replace.' );
			}
		}
		if ( ! function_exists( 'token_get_all' ) ) {
			throw new RuntimeException( 'PHP\'s tokenizer extension is off, so the new files can\'t be checked for errors.' );
		}
		$say( 'Checking ' . count( $files ) . ' files for PHP errors.' );
		foreach ( $files as $rel ) {
			if ( '.php' === substr( $rel, -4 ) ) {
				try {
					token_get_all( (string) file_get_contents( $pkg . '/' . $rel ), TOKEN_PARSE );
				} catch ( ParseError $e ) {
					throw new RuntimeException( $rel . ' has a PHP error on line ' . $e->getLine() . ': ' . $e->getMessage() );
				}
			}
		}
		if ( ! is_file( $pkg . '/lib/release-key.php' ) ) {
			throw new RuntimeException( 'The download has no lib/release-key.php, so this manager could never check its next update.' );
		}
	} catch ( Exception $e ) {
		cpm_update_rmdir( $tmp );
		throw $e;
	}

	// 3. Back up every file the update will replace or remove (the whole agent folder,
	//    which is replaced as a unit), and note the files it will add.
	$agent    = 'agent/cp-guard-agent/';
	$old_agent = array_map( function ( $r ) use ( $agent ) {
		return $agent . $r;
	}, cpm_update_tree( $root . '/' . $agent ) );
	$touch   = array_unique( array_merge( $files, $old_agent ) );
	$bdir    = $work . '/manager-backups/' . $current . '-' . $stamp;
	$created = array();
	$saved   = array();
	$say( 'Backing up the files it replaces to ' . basename( $work ) . '/manager-backups/' . basename( $bdir ) . '.' );
	try {
		foreach ( $touch as $rel ) {
			if ( is_file( $root . '/' . $rel ) ) {
				$dst = $bdir . '/files/' . $rel;
				if ( ! is_dir( dirname( $dst ) ) && ! @mkdir( dirname( $dst ), 0750, true ) ) {
					throw new RuntimeException( 'Could not create ' . dirname( $dst ) );
				}
				if ( ! @copy( $root . '/' . $rel, $dst ) ) {
					throw new RuntimeException( 'Could not back up ' . $rel );
				}
				$saved[] = $rel;
			} else {
				$created[] = $rel;
			}
		}
		file_put_contents( $bdir . '/manifest.json', json_encode( array( 'from' => $current, 'to' => $new, 'time' => time(), 'saved' => $saved, 'created' => $created ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	} catch ( Exception $e ) {
		cpm_update_rmdir( $tmp );
		cpm_update_rmdir( $bdir );
		throw $e;
	}

	// Put everything back as it was: saved files return, added files go.
	$restore = function () use ( $root, $bdir, $saved, $created ) {
		foreach ( $created as $rel ) {
			@unlink( $root . '/' . $rel );
		}
		foreach ( $saved as $rel ) {
			cpm_update_put( $root . '/' . $rel, (string) file_get_contents( $bdir . '/files/' . $rel ) );
		}
	};

	// 4. Install. Agent files the release no longer has are removed, so the agent
	//    folder matches the release exactly.
	$say( 'Installing the new files.' );
	try {
		foreach ( $files as $rel ) {
			cpm_update_put( $root . '/' . $rel, (string) file_get_contents( $pkg . '/' . $rel ) );
		}
		foreach ( $old_agent as $rel ) {
			if ( ! in_array( $rel, $files, true ) ) {
				@unlink( $root . '/' . $rel );
			}
		}
	} catch ( Exception $e ) {
		$say( 'Installing failed (' . $e->getMessage() . '). Putting the old files back.' );
		$restore();
		cpm_update_rmdir( $tmp );
		throw new RuntimeException( 'Installing failed, so the old version was put back: ' . $e->getMessage() );
	}
	cpm_update_rmdir( $tmp );

	// 5. Does the new version load? If not, the old one goes back.
	if ( $selfcheck ) {
		$say( 'Checking that the new version loads.' );
		$check = call_user_func( $selfcheck, $new );
		if ( false === $check['ok'] ) {
			$say( 'The new version doesn\'t load (' . $check['why'] . '). Putting ' . $current . ' back.' );
			$restore();
			throw new RuntimeException( 'Version ' . $new . ' didn\'t load (' . $check['why'] . '), so ' . $current . ' was put back.' );
		}
		$say( null === $check['ok'] ? 'Couldn\'t check the new version from here (' . $check['why'] . '); reload the page to see it.' : 'The new version loads.' );
	}

	// Keep the 3 newest backups.
	$all = glob( $work . '/manager-backups/*', GLOB_ONLYDIR );
	if ( $all && count( $all ) > 3 ) {
		usort( $all, function ( $a, $b ) {
			return filemtime( $a ) - filemtime( $b );
		} );
		foreach ( array_slice( $all, 0, count( $all ) - 3 ) as $old ) {
			cpm_update_rmdir( $old );
		}
	}
	return array( 'old' => $current, 'new' => $new, 'backup' => basename( $bdir ) );
}
