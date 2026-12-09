<?php
/**
 * Plugin Name: CPM test: breaks only after a core swap (TEST ONLY)
 * Description: Lets you check that ClassicPress Manager rolls back a conversion that breaks a working site. Never leave this on a real site.
 *
 * How it works: put an empty file named cpm-test-marker.txt in the site's wp-includes
 * folder and this file in wp-content/mu-plugins. While the marker is there, the site
 * works. A conversion (or ClassicPress update) from the manager moves the old
 * wp-includes, marker included, into its backup, so the new core has no marker and
 * this file then breaks every page the way the OG plugin did on jacklewis.net
 * (language_attributes hooked for two arguments; ClassicPress 2 passes one). A
 * rollback moves the old wp-includes back, marker and all, and the site works again.
 *
 * Test: add both files, click Check (site works), click Convert/Update (or post
 * action=install), expect "broke the site ... so it was put back". Then rename this
 * file to .off and convert again: it should finish normally.
 *
 * @package ClassicPressManager
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

if ( ! is_file( ABSPATH . WPINC . '/cpm-test-marker.txt' ) ) {
	function cpm_test_after_convert( $output, $doctype ) {
		return $output;
	}
	add_filter( 'language_attributes', 'cpm_test_after_convert', 10, 2 );
}
