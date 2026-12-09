<?php
/**
 * ClassicPress Manager settings.
 *
 * You normally don't need this file: the setup screen (shown the first time you
 * open the manager) asks for these settings and writes config.php for you.
 * This file documents what each setting does. config.php is never committed.
 */
return array(

	// Set by the setup screen. To change the password, rename config.php and run setup again.
	'password_hash' => '',

	// Where sites, keys and the log are kept: 'files', 'sqlite' or 'mysql' (MariaDB or MySQL).
	'storage'       => 'files',

	// Folder for the agent download and, with 'files' or 'sqlite', the stored data.
	// Keys can rewrite your sites, so a folder outside the web root is best. This folder
	// blocks web access with .htaccess, and every 'files' file starts with an exit line.
	'data_dir'      => __DIR__ . '/data',

	// With 'sqlite': the database file. Setup gives it a random name so it can't be guessed.
	'sqlite_file'   => '',

	// With 'mysql': the connection. The manager creates <prefix>sites, <prefix>values and <prefix>log.
	'db'            => array(
		'host'   => 'localhost',
		'port'   => '',
		'name'   => '',
		'user'   => '',
		'pass'   => '',
		'prefix' => 'cpm_',
	),

	'timezone'      => 'America/Chicago',

	// Default length of an unlock, in hours.
	'unlock_hours'  => 4,

	// HTTPS checking for calls to your sites and GitHub. Leave these alone normally: the
	// manager uses PHP's own certificate list, falls back to lib/cacert.pem, and local or
	// self-signed site certificates are trusted from the site's row (see README).
	// ca_bundle: full path of one certificate list to use instead of all of that.
	// verify_ssl false turns checking off everywhere, including the GitHub release lookup.
	'verify_ssl'    => true,
	'ca_bundle'     => '',

	// Optional: check.php emails alerts here using PHP mail().
	'alert_email'   => '',
	'alert_from'    => '',

	// 'auto' works out whether the manager is on a private network (home/office) or a
	// public server, and shows what that means on the page. 'local' or 'public' overrides it.
	'network'       => 'auto',

	// Where the manager looks for newer releases of itself (GitHub "owner/repository").
	// Only change this for a fork that publishes its own signed releases; its
	// lib/release-key.php must then hold that fork's public key.
	'update_repo'   => 'DannyCarlton/ClassicPressManager',

	// Testing only: a folder to take releases from instead of GitHub. tools/release.php
	// test-install sets this on the test copy it makes; builds made with build --as land
	// there. Signatures are checked exactly as for GitHub. Leave empty on a real manager.
	'update_source' => '',
); 
