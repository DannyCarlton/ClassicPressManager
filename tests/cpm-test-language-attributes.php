<?php
/**
 * Plugin Name: CPM test: language_attributes crash (TEST ONLY)
 * Description: Breaks a ClassicPress site on purpose, the same way the OG plugin by iWorks broke jacklewis.net on 2026-12-09, so you can check that ClassicPress Manager notices. Never leave this on a real site.
 *
 * How it breaks: WordPress calls the language_attributes filter with two values
 * ($output, $doctype). ClassicPress 2 calls it with one. A callback registered for
 * two arguments, whose second argument has no default, then stops PHP with
 * "ArgumentCountError: Too few arguments". Nearly every theme calls
 * language_attributes() in its <html> tag, and so does wp-login.php, so the home
 * page and the login page both fail. On WordPress this file does nothing visible.
 *
 * To use: copy into a test site's wp-content/mu-plugins, click Check in the manager,
 * then rename it to .off (mu-plugins only loads .php files) and click Check again.
 *
 * @package ClassicPressManager
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

function cpm_test_language_attributes( $output, $doctype ) {
	return $output;
}
add_filter( 'language_attributes', 'cpm_test_language_attributes', 10, 2 );
