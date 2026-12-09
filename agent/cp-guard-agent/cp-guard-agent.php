<?php
/**
 * Plugin Name: ClassicPress Guard Agent
 * Plugin URI:  https://github.com/DannyCarlton/ClassicPressManager
 * Description: Connects this site to ClassicPress Manager, which can convert it to ClassicPress, lock its core files, and show any attempt to replace them.
 * Version:     1.2.0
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

/*
 * On the Plugins screen, say why no updates are shown. While DISALLOW_FILE_MODS is true
 * (the lock), WordPress hides every update notice, so the site looks up to date when it isn't.
 */
add_action( 'admin_notices', 'cpga_locked_updates_notice' );
add_action( 'network_admin_notices', 'cpga_locked_updates_notice' );

function cpga_locked_updates_notice() {
	if ( ! defined( 'DISALLOW_FILE_MODS' ) || ! DISALLOW_FILE_MODS || ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'plugins-network' ), true ) ) {
		return;
	}
	$locked  = 'locked' === cpga_core()->guard_mode();
	$all     = function_exists( 'get_plugins' ) ? get_plugins() : array();
	$t       = get_site_transient( 'update_plugins' );
	$updates = array();
	if ( is_object( $t ) && ! empty( $t->response ) ) {
		foreach ( (array) $t->response as $file => $u ) {
			$u = (array) $u;
			if ( isset( $all[ $file ] ) && ! empty( $u['new_version'] ) && 0 !== strpos( $file, 'cp-guard-agent/' ) ) {
				$updates[] = $all[ $file ]['Name'] . ' ' . $all[ $file ]['Version'] . ' → ' . $u['new_version'];
			}
		}
	}
	natcasesort( $updates );
	$n = count( $updates );
	?>
	<div class="notice notice-info">
		<p>
			<strong><?php echo $locked ? 'This site is locked by ClassicPress Guard, so WordPress hides plugin updates and the Add New Plugin button here.' : 'DISALLOW_FILE_MODS is set in wp-config.php, so WordPress hides plugin updates and the Add New Plugin button here.'; ?></strong>
			<?php
			if ( $n ) {
				echo esc_html( $n . ' plugin update' . ( 1 === $n ? ' is' : 's are' ) . ' available.' );
			} elseif ( is_object( $t ) && ! empty( $t->last_checked ) ) {
				echo esc_html( 'No plugin updates were found when WordPress last checked (' . human_time_diff( (int) $t->last_checked ) . ' ago).' );
			}
			?>
		</p>
		<?php if ( $n ) : ?>
			<details style="margin:0 0 8px">
				<summary style="cursor:pointer">Show the list</summary>
				<ul style="list-style:disc;margin:6px 0 0 20px">
					<?php foreach ( $updates as $line ) : ?>
						<li><?php echo esc_html( $line ); ?></li>
					<?php endforeach; ?>
				</ul>
			</details>
		<?php endif; ?>
		<?php if ( $locked ) : ?>
			<p>Update them from ClassicPress Manager, which checks that each update fits ClassicPress and backs the plugin up first. Or unlock the site there for a few hours to update from this screen.</p>
		<?php endif; ?>
		<?php if ( $locked ) : ?>
			<p>To add a plugin while the site is locked, unlock it from ClassicPress Manager for a few hours, or upload the plugin's folder to wp-content/plugins by FTP or the host's file manager and then activate it here.</p>
		<?php endif; ?>
	</div>
	<?php
}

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
