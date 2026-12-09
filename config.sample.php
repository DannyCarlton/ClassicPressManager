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

	// HTTPS checking for calls to your sites and GitHub. Windows PHP (XAMPP) often ships
	// without a certificate list; download cacert.pem from https://curl.se/docs/caextract.html
	// and put its full path here instead of turning verify_ssl off.
	'verify_ssl'    => true,
	'ca_bundle'     => '',

	// Optional: check.php emails alerts here using PHP mail().
	'alert_email'   => '',
	'alert_from'    => '',
);
