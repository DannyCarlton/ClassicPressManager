<?php
/**
 * Plugin Name: ClassicPress Guard Agent
 * Plugin URI:  https://github.com/DannyCarlton/ClassicPressManager
 * Description: Connects this site to ClassicPress Manager, which can convert it to ClassicPress, lock its core files, and show any attempt to replace them.
 * Version:     1.1.0
 * Author:      Carlton Web Development
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Requires PHP: 7.4
 * Text Domain: cp-guard-agent
 *
 * @package ClassicPressGuardAgent
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/includes/class-cpga-core.php';

/** @return CPGA_Core */
function cpga_core() {
	static $core = null;
	if ( null === $core ) {
		$core = new CPGA_Core( ABSPATH, WP_CONTENT_DIR );
	}
	return $core;
}

register_activation_hook( __FILE__, function () {
	$core = cpga_core();
	$core->ensure_data_dir();
	$core->get_key();
	$core->install_mu();
	$core->guard_log( 'Agent activated' );
} );

// Put the guard plugin back if something removed it.
add_action( 'admin_init', function () {
	$core = cpga_core();
	if ( ! $core->mu_ok() ) {
		try {
			$core->install_mu();
			$core->guard_log( 'Guard plugin was missing or changed; restored it' );
		} catch ( Exception $e ) {
			// The status page shows the problem.
		}
	}
} );

add_action( 'admin_menu', function () {
	add_management_page( 'ClassicPress Guard Agent', 'ClassicPress Guard', 'manage_options', 'cp-guard-agent', 'cpga_admin_page' );
} );

add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( $links ) {
	array_unshift( $links, '<a href="' . esc_url( admin_url( 'tools.php?page=cp-guard-agent' ) ) . '">Connection key</a>' );
	return $links;
} );

function cpga_admin_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$core = cpga_core();

	if ( isset( $_POST['cpga_regenerate'] ) ) {
		check_admin_referer( 'cpga_regenerate' );
		$core->regenerate_key();
		echo '<div class="notice notice-warning"><p>New key created. Paste the new connection key into ClassicPress Manager; the old one no longer works.</p></div>';
	}

	$conn   = $core->connection_string( plugins_url( 'worker.php', __FILE__ ), home_url(), get_bloginfo( 'name' ) );
	$v      = $core->read_version();
	$lock   = $core->lock_report();
	$labels = array(
		'locked'   => 'Locked',
		'unlocked' => 'Unlocked until ' . ( $lock['unlocked_until'] ? get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $lock['unlocked_until'] ), 'M j, g:i a' ) : '?' ),
		'partial'  => 'Partly locked',
		'none'     => 'Not locked',
	);
	?>
	<div class="wrap">
		<h1>ClassicPress Guard Agent</h1>

		<h2>Connection key</h2>
		<p>In ClassicPress Manager, click <strong>Add site</strong> and paste this key. Treat it like a password: anyone holding it can replace this site's core files.</p>
		<textarea id="cpga-key" readonly rows="4" style="width:100%;max-width:56em;font-family:monospace"><?php echo esc_textarea( $conn ); ?></textarea>
		<p><button type="button" class="button button-primary" onclick="var t=document.getElementById('cpga-key');t.select();if(navigator.clipboard){navigator.clipboard.writeText(t.value);}this.textContent='Copied';">Copy key</button></p>

		<h2>This site</h2>
		<table class="widefat striped" style="max-width:56em">
			<tr><th style="width:14em">Software</th><td><?php echo esc_html( $v['cp'] ? 'ClassicPress ' . $v['cp'] : 'WordPress ' . $v['wp'] ); ?></td></tr>
			<tr><th>Lock</th><td><?php echo esc_html( $labels[ $lock['state'] ] ); ?></td></tr>
			<tr><th>Update settings in wp-config.php</th><td><?php echo esc_html( $lock['guard'] ? $lock['guard'] : 'not present' ); ?></td></tr>
			<tr><th>Guard plugin (mu-plugins)</th><td><?php echo $lock['mu'] ? 'in place' : 'missing'; ?></td></tr>
			<tr><th>Core files read-only</th><td><?php echo $lock['core_readonly'] ? 'yes' : 'no'; ?></td></tr>
			<tr><th>Agent version</th><td><?php echo esc_html( CPGA_Core::VERSION ); ?></td></tr>
		</table>

		<h2>New key</h2>
		<form method="post" onsubmit="return confirm('Create a new key? ClassicPress Manager will lose access until you paste the new key into it.');">
			<?php wp_nonce_field( 'cpga_regenerate' ); ?>
			<p>Use this if the key may have leaked.</p>
			<p><button class="button" name="cpga_regenerate" value="1">Create a new key</button></p>
		</form>
	</div>
	<?php
}
