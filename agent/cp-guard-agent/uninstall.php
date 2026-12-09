<?php
/**
 * Runs when the agent is deleted from the Plugins screen.
 * Removes the lock (guard plugin, wp-config.php settings, read-only core) and the key.
 * Backups and the guard log in wp-content/cpga-data are kept.
 *
 * @package ClassicPressGuardAgent
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/includes/class-cpga-core.php';

$cpga = new CPGA_Core( ABSPATH, WP_CONTENT_DIR );
$cpga->set_core_perms( false );

$cpga_config = $cpga->config_file();
$cpga_src    = (string) file_get_contents( $cpga_config );
$cpga_clean  = preg_replace( '/^[ \t]*' . preg_quote( CPGA_Core::GUARD_BEGIN, '/' ) . '.*?' . preg_quote( CPGA_Core::GUARD_END, '/' ) . '[^\n]*\n?/ms', '', $cpga_src );
if ( $cpga_clean !== $cpga_src ) {
	file_put_contents( $cpga_config, $cpga_clean );
}

@unlink( $cpga->mu_path() );
foreach ( array( 'key', 'nonces', 'state' ) as $cpga_file ) {
	@unlink( $cpga->data . '/' . $cpga_file . '.php' );
}
$cpga->guard_log( 'Agent deleted; lock removed' );
