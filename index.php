<?php
/**
 * ClassicPress Manager: one page for every WordPress / ClassicPress site
 * running the ClassicPress Guard Agent.
 *
 * @package ClassicPressManager
 * @author  Carlton Web Development
 * @license GPL-2.0-or-later
 * @link    https://github.com/DannyCarlton/ClassicPressManager
 */

require __DIR__ . '/lib/functions.php';

header( 'X-Frame-Options: DENY' );
header( 'X-Content-Type-Options: nosniff' );
header( 'Referrer-Policy: no-referrer' );
header( 'Cache-Control: no-store' );

session_name( 'cpmanager' );
session_set_cookie_params( array(
	'lifetime' => 0,
	'path'     => rtrim( str_replace( '\\', '/', dirname( $_SERVER['SCRIPT_NAME'] ) ), '/' ) . '/',
	'secure'   => ! empty( $_SERVER['HTTPS'] ) && 'off' !== $_SERVER['HTTPS'],
	'httponly' => true,
	'samesite' => 'Strict',
) );
session_start();

function h( $s ) {
	return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' );
}

function cpm_flash( $type, $text, array $log = array() ) {
	$_SESSION['flash'][] = array( 'type' => $type, 'text' => $text, 'log' => $log );
}

function cpm_redirect() {
	header( 'Location: ' . strtok( $_SERVER['REQUEST_URI'], '?' ) );
	exit;
}

function cpm_csrf() {
	if ( empty( $_SESSION['csrf'] ) ) {
		$_SESSION['csrf'] = bin2hex( random_bytes( 16 ) );
	}
	return $_SESSION['csrf'];
}

function cpm_when( $ts ) {
	return $ts ? date( 'M j, g:i a', (int) $ts ) : '';
}

/* ----------------------------------------------------------------------
 * First-run setup: storage, password, time zone. Writes config.php.
 * Shown only while there is no config.php with a password in it.
 * To run it again later, rename config.php; stored data is kept.
 * -------------------------------------------------------------------- */

if ( ! cpm_config( 'configured' ) ) {
	$avail    = CPM_Store::available();
	$defaults = cpm_config_defaults();
	$f        = array(
		'storage'  => $avail['sqlite'] ? 'sqlite' : 'files',
		'data_dir' => $defaults['data_dir'],
		'timezone' => $defaults['timezone'],
		'db'       => $defaults['db'],
		'import'   => true,
	);
	$err    = null;
	$manual = null;

	if ( 'POST' === $_SERVER['REQUEST_METHOD'] && isset( $_POST['setup'] ) ) {
		$f['storage']  = isset( $_POST['storage'] ) ? (string) $_POST['storage'] : 'files';
		$f['data_dir'] = trim( isset( $_POST['data_dir'] ) ? (string) $_POST['data_dir'] : '' );
		$f['timezone'] = isset( $_POST['timezone'] ) ? (string) $_POST['timezone'] : 'UTC';
		$f['import']   = ! empty( $_POST['import'] );
		foreach ( array( 'host', 'port', 'name', 'user', 'pass', 'prefix' ) as $k ) {
			$f['db'][ $k ] = trim( isset( $_POST[ 'db_' . $k ] ) ? (string) $_POST[ 'db_' . $k ] : '' );
		}
		$pw  = isset( $_POST['pw'] ) ? (string) $_POST['pw'] : '';
		$pw2 = isset( $_POST['pw2'] ) ? (string) $_POST['pw2'] : '';

		try {
			if ( ! isset( $_POST['csrf'] ) || ! hash_equals( cpm_csrf(), (string) $_POST['csrf'] ) ) {
				throw new RuntimeException( 'The form expired. Please try again.' );
			}
			if ( empty( $avail[ $f['storage'] ] ) ) {
				throw new RuntimeException( 'That storage type is not available in this PHP.' );
			}
			if ( strlen( $pw ) < 10 ) {
				throw new RuntimeException( 'The password needs at least 10 characters.' );
			}
			if ( $pw !== $pw2 ) {
				throw new RuntimeException( 'The two passwords don\'t match.' );
			}
			if ( '' === $f['data_dir'] ) {
				throw new RuntimeException( 'Enter a data folder.' );
			}
			if ( ! in_array( $f['timezone'], timezone_identifiers_list(), true ) ) {
				throw new RuntimeException( 'Pick a time zone from the list.' );
			}
			if ( 'mysql' === $f['storage'] && ( '' === $f['db']['name'] || '' === $f['db']['user'] ) ) {
				throw new RuntimeException( 'Enter the database name and user.' );
			}
			if ( ! preg_match( '/^[A-Za-z0-9_]*$/', $f['db']['prefix'] ) ) {
				throw new RuntimeException( 'The table prefix may only use letters, numbers and underscores.' );
			}

			$cfg                  = $defaults;
			$cfg['password_hash'] = password_hash( $pw, PASSWORD_DEFAULT );
			$cfg['storage']       = $f['storage'];
			$cfg['data_dir']      = rtrim( str_replace( '\\', '/', $f['data_dir'] ), '/' );
			$cfg['timezone']      = $f['timezone'];
			if ( 'mysql' === $f['storage'] ) {
				$cfg['db'] = $f['db'];
			}
			if ( 'sqlite' === $f['storage'] ) {
				$existing = glob( $cfg['data_dir'] . '/cpm-*.sqlite' );
				// A random name, so the file can't be guessed on a server that ignores .htaccess.
				$cfg['sqlite_file'] = $existing ? str_replace( '\\', '/', $existing[0] ) : $cfg['data_dir'] . '/cpm-' . bin2hex( random_bytes( 8 ) ) . '.sqlite';
			}

			// Connects (and creates the tables) or throws with the reason.
			$store = CPM_Store::make( $cfg );

			$copied = 0;
			if ( $f['import'] && 'files' !== $cfg['storage'] && is_file( $cfg['data_dir'] . '/sites.php' ) ) {
				$copied = $store->import_from( new CPM_Store_Files( $cfg['data_dir'] ) );
			}
			$store->log( 'Setup finished: storage ' . $cfg['storage'] . ( $copied ? ", copied $copied site(s) from the data files" : '' ) );

			$php = "<?php\n// ClassicPress Manager settings, written by the setup screen on " . date( 'Y-m-d H:i' ) . ".\n"
				. "// See config.sample.php for what each setting does. Rename this file to run setup again.\n"
				. 'return ' . var_export( $cfg, true ) . ";\n";
			if ( false === @file_put_contents( CPM_ROOT . '/config.php', $php ) ) {
				$manual = $php;
			} else {
				header( 'Location: ' . strtok( $_SERVER['REQUEST_URI'], '?' ) );
				exit;
			}
		} catch ( Exception $e ) {
			$err = $e->getMessage();
		}
	}

	$has_files = is_file( rtrim( str_replace( '\\', '/', $f['data_dir'] ), '/' ) . '/sites.php' );
	cpm_page_start( 'Set up' );
	?>
	<form method="post" class="card setup" autocomplete="off">
		<h2>Set up ClassicPress Manager</h2>
		<?php if ( $err ) : ?><p class="flash bad"><?php echo h( $err ); ?></p><?php endif; ?>
		<?php if ( $manual ) : ?>
			<div class="flash bad">
				<p>Setup worked, but this folder isn't writable, so config.php couldn't be saved. Create a file named config.php in <?php echo h( CPM_ROOT ); ?> with exactly this text, then reload the page:</p>
				<textarea readonly rows="14" class="mono" onclick="this.select()"><?php echo h( $manual ); ?></textarea>
			</div>
		<?php endif; ?>

		<fieldset>
			<legend>Where should the manager keep its data?</legend>
			<label class="choice"><input type="radio" name="storage" value="files" <?php echo 'files' === $f['storage'] ? 'checked' : ''; ?>>
				<b>Files</b>: no database. Fine for a few dozen sites.</label>
			<label class="choice <?php echo $avail['sqlite'] ? '' : 'muted'; ?>"><input type="radio" name="storage" value="sqlite" <?php echo 'sqlite' === $f['storage'] ? 'checked' : ''; ?> <?php echo $avail['sqlite'] ? '' : 'disabled'; ?>>
				<b>SQLite</b>: a single database file in the data folder, nothing to set up.<?php echo $avail['sqlite'] ? '' : ' (This PHP has no pdo_sqlite.)'; ?></label>
			<label class="choice <?php echo $avail['mysql'] ? '' : 'muted'; ?>"><input type="radio" name="storage" value="mysql" <?php echo 'mysql' === $f['storage'] ? 'checked' : ''; ?> <?php echo $avail['mysql'] ? '' : 'disabled'; ?>>
				<b>MariaDB or MySQL</b>: uses a database you create first.<?php echo $avail['mysql'] ? '' : ' (This PHP has no pdo_mysql.)'; ?></label>
		</fieldset>

		<fieldset id="dbfields">
			<legend>MariaDB / MySQL connection</legend>
			<div class="grid">
				<label>Host <input name="db_host" value="<?php echo h( $f['db']['host'] ); ?>"></label>
				<label>Port <input name="db_port" value="<?php echo h( $f['db']['port'] ); ?>" placeholder="3306"></label>
				<label>Database name <input name="db_name" value="<?php echo h( $f['db']['name'] ); ?>"></label>
				<label>Table prefix <input name="db_prefix" value="<?php echo h( $f['db']['prefix'] ); ?>"></label>
				<label>User <input name="db_user" value="<?php echo h( $f['db']['user'] ); ?>" autocomplete="off"></label>
				<label>Password <input type="password" name="db_pass" value="<?php echo h( $f['db']['pass'] ); ?>" autocomplete="new-password"></label>
			</div>
			<p class="small muted">The manager creates its three tables (<?php echo h( $f['db']['prefix'] ? $f['db']['prefix'] : 'cpm_' ); ?>sites, values, log) if they aren't there yet.</p>
		</fieldset>

		<fieldset>
			<legend>Data folder</legend>
			<label><input name="data_dir" value="<?php echo h( $f['data_dir'] ); ?>" class="mono"></label>
			<p class="small muted">Holds the agent download and, for Files or SQLite, the stored data. A folder outside the web root is safest; this one blocks web access with .htaccess.</p>
			<?php if ( $has_files ) : ?>
				<label class="choice"><input type="checkbox" name="import" value="1" <?php echo $f['import'] ? 'checked' : ''; ?>>
					Copy the sites already stored in this folder's data files into SQLite or MariaDB/MySQL.</label>
			<?php endif; ?>
		</fieldset>

		<fieldset>
			<legend>Manager password and time zone</legend>
			<div class="grid">
				<label>Password (10+ characters) <input type="password" name="pw" minlength="10" required autocomplete="new-password"></label>
				<label>Password again <input type="password" name="pw2" minlength="10" required autocomplete="new-password"></label>
			</div>
			<label>Time zone
				<select name="timezone">
					<?php foreach ( timezone_identifiers_list() as $tz ) : ?>
						<option <?php echo $tz === $f['timezone'] ? 'selected' : ''; ?>><?php echo h( $tz ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
		</fieldset>

		<input type="hidden" name="csrf" value="<?php echo h( cpm_csrf() ); ?>">
		<button class="btn primary" name="setup" value="1">Save and continue</button>
	</form>
	<script>
	(function () {
		var box = document.getElementById('dbfields');
		function show() {
			var c = document.querySelector('input[name=storage]:checked');
			box.style.display = c && c.value === 'mysql' ? '' : 'none';
		}
		document.querySelectorAll('input[name=storage]').forEach(function (r) { r.addEventListener('change', show); });
		show();
	})();
	</script>
	<?php
	cpm_page_end();
	exit;
}

/* ----------------------------------------------------------------------
 * Log in / out
 * -------------------------------------------------------------------- */

if ( isset( $_GET['logout'] ) ) {
	$_SESSION = array();
	session_destroy();
	header( 'Location: ' . strtok( $_SERVER['REQUEST_URI'], '?' ) );
	exit;
}

if ( empty( $_SESSION['auth'] ) ) {
	$bad = false;
	if ( 'POST' === $_SERVER['REQUEST_METHOD'] && isset( $_POST['password'] ) ) {
		if ( password_verify( $_POST['password'], cpm_config( 'password_hash' ) ) ) {
			session_regenerate_id( true );
			$_SESSION['auth'] = true;
			cpm_redirect();
		}
		sleep( 2 );
		$bad = true;
	}
	cpm_page_start( 'Log in' );
	?>
	<form method="post" class="card narrow">
		<h2>ClassicPress Manager</h2>
		<?php if ( $bad ) : ?><p class="bad">Wrong password.</p><?php endif; ?>
		<label>Password <input type="password" name="password" autofocus required autocomplete="current-password"></label>
		<button class="btn primary">Log in</button>
	</form>
	<?php
	cpm_page_end();
	exit;
}

/* ----------------------------------------------------------------------
 * Agent plugin download
 * -------------------------------------------------------------------- */

if ( isset( $_GET['download'] ) && 'agent' === $_GET['download'] ) {
	try {
		$zip = cpm_build_agent_zip();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="cp-guard-agent.zip"' );
		header( 'Content-Length: ' . filesize( $zip ) );
		readfile( $zip );
		exit;
	} catch ( Exception $e ) {
		cpm_flash( 'bad', $e->getMessage() );
		cpm_redirect();
	}
}

/* ----------------------------------------------------------------------
 * Actions
 * -------------------------------------------------------------------- */

if ( 'POST' === $_SERVER['REQUEST_METHOD'] ) {
	if ( ! isset( $_POST['csrf'] ) || ! hash_equals( cpm_csrf(), (string) $_POST['csrf'] ) ) {
		cpm_flash( 'bad', 'The form expired. Please try again.' );
		cpm_redirect();
	}
	@set_time_limit( 0 );
	ignore_user_abort( true );

	$action = isset( $_POST['action'] ) ? $_POST['action'] : '';
	$id     = isset( $_POST['site'] ) ? (string) $_POST['site'] : '';
	$sites  = cpm_sites();
	$site   = isset( $sites[ $id ] ) ? $sites[ $id ] : null;
	$label  = $site ? $site['label'] : '';

	try {
		switch ( $action ) {
			case 'add':
				$c  = cpm_parse_connection( isset( $_POST['connection'] ) ? $_POST['connection'] : '' );
				$id = substr( hash( 'sha256', $c['worker'] ), 0, 12 );
				cpm_save_site( $id, array(
					'label'   => $c['name'] ? $c['name'] : $c['url'],
					'url'     => $c['url'],
					'worker'  => $c['worker'],
					'key'     => $c['key'],
					'added'   => time(),
					'managed' => isset( $sites[ $id ]['managed'] ) ? $sites[ $id ]['managed'] : false,
					'alerts'  => array(),
				) );
				try {
					cpm_refresh( $id );
					$st = cpm_sites()[ $id ]['status'];
					cpm_flash( 'good', 'Added ' . cpm_sites()[ $id ]['label'] . ': ' . $st['software'] . ' ' . ( $st['cp_version'] ? $st['cp_version'] : $st['wp_version'] ) . '.' );
					cpm_log( cpm_sites()[ $id ]['label'] . ': added' );
				} catch ( Exception $e ) {
					cpm_flash( 'bad', 'Saved the site, but the first check failed: ' . $e->getMessage() );
				}
				break;

			case 'remove':
				cpm_delete_site( $id );
				cpm_log( $label . ': removed from the manager (the agent and lock stay on the site)' );
				cpm_flash( 'good', 'Removed ' . $label . ' from the manager. The agent and its lock are still on the site.' );
				break;

			case 'refresh':
				$alerts = cpm_refresh( $id );
				cpm_flash( $alerts ? 'bad' : 'good', $label . ': checked.' . ( $alerts ? ' New alerts below.' : '' ), $alerts );
				break;

			case 'refresh_all':
				$lines = array();
				foreach ( array_keys( $sites ) as $sid ) {
					try {
						foreach ( cpm_refresh( $sid ) as $a ) {
							$lines[] = $sites[ $sid ]['label'] . ': ' . $a;
						}
					} catch ( Exception $e ) {
						$s          = cpm_sites()[ $sid ];
						$s['error'] = $e->getMessage();
						cpm_save_site( $sid, $s );
						$lines[] = $sites[ $sid ]['label'] . ': ' . $e->getMessage();
					}
				}
				cpm_flash( $lines ? 'bad' : 'good', 'Checked ' . count( $sites ) . ' site(s).', $lines );
				break;

			case 'install':
				cpm_log( $label . ': install ClassicPress started' );
				$log = cpm_install( $id );
				cpm_flash( 'good', $label . ': ClassicPress installed and locked.', $log );
				break;

			case 'lock':
				$out = cpm_call( $site, 'lock' );
				$s   = cpm_sites()[ $id ];
				$s['managed'] = true;
				cpm_save_site( $id, $s );
				cpm_refresh( $id );
				cpm_log( $label . ': locked' );
				cpm_flash( 'good', $label . ': locked.', $out['log'] );
				break;

			case 'unlock':
				$hours = max( 0.25, min( 72, (float) ( isset( $_POST['hours'] ) ? $_POST['hours'] : cpm_config( 'unlock_hours' ) ) ) );
				$out   = cpm_call( $site, 'unlock', array( 'hours' => $hours ) );
				cpm_refresh( $id );
				cpm_log( $label . ': unlocked for ' . $hours . ' hour(s)' );
				cpm_flash( 'good', $label . ': unlocked for ' . $hours . ' hour(s).', $out['log'] );
				break;

			case 'clear_alerts':
				$s           = cpm_sites()[ $id ];
				$s['alerts'] = array();
				cpm_save_site( $id, $s );
				break;

			case 'settings':
				$settings = array(
					'blocked_plugins' => cpm_clean_slugs( isset( $_POST['blocked_plugins'] ) ? $_POST['blocked_plugins'] : '' ),
					'auto_reconvert'  => ! empty( $_POST['auto_reconvert'] ),
				);
				cpm_save_settings( $settings );
				cpm_log( 'Settings saved: blocked plugins ' . ( $settings['blocked_plugins'] ? implode( ', ', $settings['blocked_plugins'] ) : 'none' ) . '; auto-convert back ' . ( $settings['auto_reconvert'] ? 'on' : 'off' ) );
				$lines = array();
				foreach ( array_keys( $sites ) as $sid ) {
					try {
						foreach ( cpm_refresh( $sid ) as $a ) {
							$lines[] = $sites[ $sid ]['label'] . ': ' . $a;
						}
					} catch ( Exception $e ) {
						$lines[] = $sites[ $sid ]['label'] . ': ' . $e->getMessage();
					}
				}
				cpm_flash( 'good', 'Settings saved and sent to ' . count( $sites ) . ' site(s).', $lines );
				break;

			case 'release':
				$rel = cpm_release( true );
				cpm_flash( 'good', 'Latest ClassicPress release: ' . $rel['version'] . '.' );
				break;
		}
	} catch ( Exception $e ) {
		$log = $e instanceof CPM_Agent_Error ? $e->agent_log : array();
		cpm_log( ( $label ? $label . ': ' : '' ) . 'ERROR ' . $e->getMessage() );
		cpm_flash( 'bad', ( $label ? $label . ': ' : '' ) . $e->getMessage(), $log );
	}
	cpm_redirect();
}

/* ----------------------------------------------------------------------
 * Page
 * -------------------------------------------------------------------- */

$sites   = cpm_sites();
$release = null;
$rel_err = null;
try {
	$release = cpm_release();
} catch ( Exception $e ) {
	$rel_err = $e->getMessage();
}
$flash = isset( $_SESSION['flash'] ) ? $_SESSION['flash'] : array();
unset( $_SESSION['flash'] );
$csrf = cpm_csrf();

$count = array( 'ClassicPress' => 0, 'WordPress' => 0, 'locked' => 0, 'alerts' => 0 );
foreach ( $sites as $s ) {
	if ( isset( $s['status']['software'] ) ) {
		$count[ $s['status']['software'] ]++;
		if ( 'locked' === $s['status']['lock']['state'] ) {
			$count['locked']++;
		}
	}
	$count['alerts'] += empty( $s['alerts'] ) ? 0 : count( $s['alerts'] );
}

cpm_page_start( 'Sites' );
?>
<header class="top">
	<h1>ClassicPress Manager</h1>
	<div class="summary">
		<?php echo count( $sites ); ?> sites ·
		<span class="good"><?php echo $count['ClassicPress']; ?> ClassicPress</span> ·
		<span class="<?php echo $count['WordPress'] ? 'bad' : ''; ?>"><?php echo $count['WordPress']; ?> WordPress</span> ·
		<?php echo $count['locked']; ?> locked
		<?php if ( $count['alerts'] ) : ?> · <span class="bad"><?php echo $count['alerts']; ?> alerts</span><?php endif; ?>
	</div>
	<nav>
		<form method="post"><input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>"><button class="btn" name="action" value="refresh_all">Check all sites</button></form>
		<a class="btn" href="?download=agent">Download agent plugin</a>
		<a class="btn ghost" href="?logout=1">Log out</a>
	</nav>
</header>

<?php foreach ( $flash as $f ) : ?>
	<div class="flash <?php echo h( $f['type'] ); ?>">
		<p><?php echo h( $f['text'] ); ?></p>
		<?php if ( $f['log'] ) : ?><ul><?php foreach ( $f['log'] as $line ) : ?><li><?php echo h( $line ); ?></li><?php endforeach; ?></ul><?php endif; ?>
	</div>
<?php endforeach; ?>

<section class="card release">
	<?php if ( $release ) : ?>
		<b>ClassicPress <?php echo h( $release['version'] ); ?></b> is the latest release<?php echo $release['wp'] ? ' (reports WordPress ' . h( $release['wp'] ) . ')' : ''; ?>.
		<span class="muted">Checked <?php echo h( cpm_when( $release['checked'] ) ); ?>.</span>
		<?php if ( $release['notes_url'] ) : ?><a href="<?php echo h( $release['notes_url'] ); ?>" target="_blank" rel="noopener">Release notes</a><?php endif; ?>
	<?php else : ?>
		<span class="bad"><?php echo h( $rel_err ); ?></span>
	<?php endif; ?>
	<form method="post" class="inline"><input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>"><button class="btn small" name="action" value="release">Check GitHub now</button></form>
</section>

<details class="card" <?php echo $sites ? '' : 'open'; ?>>
	<summary><b>Add a site</b></summary>
	<ol>
		<li><a href="?download=agent">Download the agent plugin</a> and install it on the site (Plugins &gt; Add New &gt; Upload Plugin), then activate it.</li>
		<li>On the site, open <b>Tools &gt; ClassicPress Guard</b> and copy the connection key.</li>
		<li>Paste it here.</li>
	</ol>
	<form method="post">
		<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
		<textarea name="connection" rows="3" class="mono" placeholder="cpga1...." required></textarea>
		<button class="btn primary" name="action" value="add">Add site</button>
	</form>
</details>

<?php $settings = cpm_settings(); ?>
<details class="card">
	<summary><b>Protection settings</b> <span class="muted small">· blocked plugins: <?php echo h( $settings['blocked_plugins'] ? implode( ', ', $settings['blocked_plugins'] ) : 'none' ); ?> · auto-convert back: <?php echo $settings['auto_reconvert'] ? 'on' : 'off'; ?></span></summary>
	<form method="post">
		<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
		<label>Blocked plugins (folder names in wp-content/plugins, one per line)
			<textarea name="blocked_plugins" rows="3" class="mono"><?php echo h( implode( "\n", $settings['blocked_plugins'] ) ); ?></textarea>
		</label>
		<p class="small muted">On every site with the agent, these plugins never load, even if the host reinstalls and reactivates them. Their folders are moved to wp-content/cpga-data/quarantine, and you get an alert whenever one comes back.</p>
		<label class="choice"><input type="checkbox" name="auto_reconvert" value="1" <?php echo $settings['auto_reconvert'] ? 'checked' : ''; ?>>
			<b>Auto-convert back</b>: when the scheduled check finds a locked site turned into WordPress, convert it back to ClassicPress right away (backup first; at most one try per site per hour).</label>
		<button class="btn primary" name="action" value="settings">Save and send to all sites</button>
	</form>
</details>

<?php if ( $sites ) : ?>
<table class="sites">
	<thead><tr><th>Site</th><th>Software</th><th>Database</th><th>Lock</th><th>Actions</th></tr></thead>
	<tbody>
	<?php foreach ( $sites as $id => $s ) :
		$st   = isset( $s['status'] ) ? $s['status'] : null;
		$lock = $st ? $st['lock'] : null;
		$is_wp = $st && 'WordPress' === $st['software'];
		$older = $st && ! $is_wp && $release && version_compare( (string) $st['cp_version'], $release['version'], '<' );
		?>
		<tr class="<?php echo $is_wp ? 'row-wp' : ''; ?>">
			<td>
				<b><?php echo h( $s['label'] ); ?></b><br>
				<a href="<?php echo h( $s['url'] ); ?>" target="_blank" rel="noopener" class="muted"><?php echo h( preg_replace( '~^https?://~', '', $s['url'] ) ); ?></a>
				<div class="muted small">Checked <?php echo h( cpm_when( isset( $s['checked'] ) ? $s['checked'] : 0 ) ); ?><?php echo $st ? ' · agent ' . h( $st['agent'] ) . ' · PHP ' . h( $st['php'] ) : ''; ?></div>
				<?php if ( ! empty( $s['error'] ) ) : ?><div class="bad small"><?php echo h( $s['error'] ); ?></div><?php endif; ?>
			</td>
			<td>
				<?php if ( $st ) : ?>
					<span class="badge <?php echo $is_wp ? 'wp' : 'cp'; ?>"><?php echo h( $st['software'] . ' ' . ( $is_wp ? $st['wp_version'] : $st['cp_version'] ) ); ?></span>
					<?php if ( $older ) : ?><div class="small">Update available: <?php echo h( $release['version'] ); ?></div><?php endif; ?>
				<?php else : ?>?<?php endif; ?>
			</td>
			<td class="small">
				<?php if ( $st ) :
					if ( $st['db_error'] ) {
						echo '<span class="bad">' . h( $st['db_error'] ) . '</span>';
					} elseif ( (int) $st['db_option'] === (int) $st['db_files'] ) {
						echo 'OK (' . h( $st['db_option'] ) . ')';
					} else {
						echo '<span class="bad">Needs update: ' . h( $st['db_option'] ) . ' vs ' . h( $st['db_files'] ) . '</span>';
					}
				endif; ?>
			</td>
			<td>
				<?php if ( $lock ) :
					$labels = array( 'locked' => 'Locked', 'unlocked' => 'Unlocked until ' . cpm_when( $lock['unlocked_until'] ), 'partial' => 'Partly locked', 'none' => 'Not locked' );
					?>
					<span class="badge lock-<?php echo h( $lock['state'] ); ?>"><?php echo h( $labels[ $lock['state'] ] ); ?></span>
					<?php if ( 'partial' === $lock['state'] ) : ?><div class="small muted"><?php echo h( cpm_lock_detail( $lock ) ); ?></div><?php endif; ?>
				<?php endif; ?>
			</td>
			<td class="actions">
				<form method="post">
					<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
					<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
					<button class="btn small" name="action" value="refresh">Check</button>
					<?php if ( $lock && 'locked' !== $lock['state'] ) : ?>
						<button class="btn small primary" name="action" value="lock">Lock</button>
					<?php endif; ?>
				</form>
				<?php if ( $lock && 'locked' === $lock['state'] ) : ?>
					<form method="post">
						<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
						<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
						<select name="hours" aria-label="Unlock for how long">
							<?php foreach ( array( 1, 4, 12, 24 ) as $hrs ) : ?>
								<option value="<?php echo $hrs; ?>" <?php echo (int) cpm_config( 'unlock_hours' ) === $hrs ? 'selected' : ''; ?>><?php echo $hrs; ?> h</option>
							<?php endforeach; ?>
						</select>
						<button class="btn small" name="action" value="unlock" title="Allow plugin and theme updates from the site's dashboard. Core stays blocked.">Unlock</button>
					</form>
				<?php endif; ?>
				<?php if ( $st && ( $is_wp || $older ) && $release ) : ?>
					<form method="post" onsubmit="return confirm(<?php echo h( json_encode( ( $is_wp ? 'Convert ' : 'Update ' ) . $s['label'] . ' to ClassicPress ' . $release['version'] . "?\n\nThe agent backs up the database and the current core first, swaps in ClassicPress, runs the database update and locks the site. Takes about a minute." ) ); ?>);">
						<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
						<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
						<button class="btn small danger" name="action" value="install"><?php echo $is_wp ? 'Convert to ClassicPress ' : 'Update to '; ?><?php echo h( $release['version'] ); ?></button>
					</form>
				<?php endif; ?>
			</td>
		</tr>
		<?php
		$notes = array();
		if ( ! empty( $s['alerts'] ) ) {
			$notes['Alerts'] = array_map( function ( $a ) {
				return cpm_when( $a['time'] ) . ': ' . $a['text'];
			}, array_reverse( $s['alerts'] ) );
		}
		if ( $st && ! empty( $st['theme']['block'] ) ) {
			$notes['Theme'] = array( 'The active theme (' . $st['theme']['name'] . ') is a block theme. ClassicPress cannot display block themes, so the front end will be blank after converting. Switch to a classic theme first.' );
		} elseif ( $st && ! empty( $st['theme']['missing'] ) ) {
			$notes['Theme'] = array( 'The active theme (' . $st['theme']['name'] . ') is missing from wp-content/themes.' );
		}
		if ( $st && $st['plugin_warnings'] ) {
			$notes['Plugins that ask for a newer WordPress than ClassicPress reports'] = $st['plugin_warnings'];
		}
		if ( $st && ! empty( $st['blocked']['quarantined'] ) ) {
			$notes['In quarantine (wp-content/cpga-data/quarantine)'] = $st['blocked']['quarantined'];
		}
		if ( $st && $st['suspects'] ) {
			$notes['Plugins known to replace core, and other must-use plugins'] = $st['suspects'];
		}
		?>
		<tr class="details-row">
			<td colspan="5">
				<?php if ( ! empty( $notes['Alerts'] ) ) : ?>
					<div class="alerts">
						<?php foreach ( $notes['Alerts'] as $a ) : ?><div><?php echo h( $a ); ?></div><?php endforeach; ?>
						<form method="post" class="inline"><input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>"><input type="hidden" name="site" value="<?php echo h( $id ); ?>"><button class="btn small ghost" name="action" value="clear_alerts">Clear alerts</button></form>
					</div>
				<?php endif; ?>
				<?php if ( ! empty( $notes['Theme'] ) ) : ?>
					<div class="alerts"><?php echo h( $notes['Theme'][0] ); ?></div>
				<?php endif; ?>
				<details>
					<summary class="small">Details</summary>
					<?php unset( $notes['Alerts'], $notes['Theme'] ); foreach ( $notes as $title => $items ) : ?>
						<h4><?php echo h( $title ); ?></h4>
						<ul class="small"><?php foreach ( $items as $i ) : ?><li><?php echo h( $i ); ?></li><?php endforeach; ?></ul>
					<?php endforeach; ?>
					<?php if ( $st ) : ?>
						<h4>Backups on the site (wp-content/cpga-data/backups)</h4>
						<p class="small"><?php echo $st['backups'] ? h( implode( ', ', $st['backups'] ) ) : 'None yet.'; ?></p>
						<h4>Guard log (newest last)</h4>
						<pre class="log"><?php echo $st['guard_log_tail'] ? h( implode( "\n", $st['guard_log_tail'] ) ) : 'Empty.'; ?></pre>
					<?php endif; ?>
					<form method="post" onsubmit="return confirm(<?php echo h( json_encode( 'Remove ' . $s['label'] . ' from the manager? The agent and its lock stay on the site.' ) ); ?>);">
						<input type="hidden" name="csrf" value="<?php echo h( $csrf ); ?>">
						<input type="hidden" name="site" value="<?php echo h( $id ); ?>">
						<button class="btn small ghost" name="action" value="remove">Remove from manager</button>
					</form>
				</details>
			</td>
		</tr>
	<?php endforeach; ?>
	</tbody>
</table>
<?php endif; ?>

<details class="card">
	<summary><b>Manager log</b></summary>
	<pre class="log"><?php echo h( implode( "\n", cpm_log_tail( 60 ) ) ); ?></pre>
</details>

<p class="muted small foot">ClassicPress Manager <?php echo h( CPM_VERSION ); ?> · <a href="https://github.com/DannyCarlton/ClassicPressManager" target="_blank" rel="noopener">GitHub</a> · GPL-2.0-or-later</p>
<?php
cpm_page_end();

/* ----------------------------------------------------------------------
 * Layout
 * -------------------------------------------------------------------- */

function cpm_page_start( $title ) {
	?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo h( $title ); ?> · ClassicPress Manager</title>
<style>
:root{--bg:#f4f5f7;--card:#fff;--ink:#1d2327;--muted:#646970;--line:#dcdcde;--cp:#057f99;--good:#00733a;--bad:#b32d2e;--warn:#9a6700;--btn:#f6f7f7}
@media (prefers-color-scheme:dark){:root{--bg:#16181b;--card:#1f2227;--ink:#e6e6e6;--muted:#a0a5aa;--line:#33373d;--cp:#3fb5cf;--good:#4cc38a;--bad:#ff6b6b;--warn:#e3b341;--btn:#2a2e34}}
*{box-sizing:border-box}
body{margin:0;padding:20px;font:15px/1.45 -apple-system,"Segoe UI",Roboto,Arial,sans-serif;background:var(--bg);color:var(--ink)}
a{color:var(--cp)}
h1{font-size:22px;margin:0}
h2{font-size:18px;margin-top:0}
h4{margin:12px 0 4px;font-size:14px}
.top{display:flex;flex-wrap:wrap;gap:12px 24px;align-items:center;margin-bottom:16px}
.top nav{display:flex;gap:8px;margin-left:auto}
.card{background:var(--card);border:1px solid var(--line);border-radius:8px;padding:14px 16px;margin-bottom:14px}
.card.narrow{max-width:460px;margin:60px auto}
.card summary{cursor:pointer}
label{display:block;margin:10px 0}
input,select,textarea{font:inherit;color:inherit;background:var(--bg);border:1px solid var(--line);border-radius:6px;padding:7px 9px}
label input{display:block;width:100%;margin-top:4px}
textarea{width:100%}
.mono{font-family:Consolas,Menlo,monospace;font-size:13px}
.btn{display:inline-block;font:inherit;font-size:14px;padding:7px 12px;border-radius:6px;border:1px solid var(--line);background:var(--btn);color:var(--ink);cursor:pointer;text-decoration:none;white-space:nowrap}
.btn:hover{border-color:var(--cp)}
.btn.primary{background:var(--cp);border-color:var(--cp);color:#fff}
.btn.danger{background:var(--bad);border-color:var(--bad);color:#fff}
.btn.ghost{background:transparent}
.btn.small{font-size:13px;padding:4px 9px}
form.inline{display:inline}
.muted{color:var(--muted)}
.small{font-size:13px}
.good{color:var(--good)}
.bad{color:var(--bad)}
.flash{border-radius:8px;padding:10px 14px;margin-bottom:12px;border:1px solid var(--line);background:var(--card)}
.flash.good{border-left:4px solid var(--good)}
.flash.bad{border-left:4px solid var(--bad)}
.flash p{margin:0}
.flash ul{margin:6px 0 0;padding-left:20px;font-size:13px}
table.sites{width:100%;border-collapse:collapse;background:var(--card);border:1px solid var(--line);border-radius:8px;overflow:hidden}
.sites th{text-align:left;font-size:13px;color:var(--muted);font-weight:600;padding:8px 10px;border-bottom:1px solid var(--line)}
.sites td{padding:10px;vertical-align:top}
.sites tr.details-row td{padding-top:0;border-bottom:1px solid var(--line)}
.sites tr.row-wp td:first-child{box-shadow:inset 4px 0 0 var(--bad)}
.badge{display:inline-block;padding:2px 8px;border-radius:99px;font-size:13px;font-weight:600;border:1px solid currentColor}
.badge.cp,.badge.lock-locked{color:var(--good)}
.badge.wp,.badge.lock-none{color:var(--bad)}
.badge.lock-partial,.badge.lock-unlocked{color:var(--warn)}
.actions form{display:flex;flex-wrap:wrap;gap:6px;margin-bottom:6px}
.alerts{border-left:4px solid var(--bad);padding:4px 10px;margin-bottom:6px;font-size:13px}
pre.log{max-height:300px;overflow:auto;background:var(--bg);border:1px solid var(--line);border-radius:6px;padding:8px;font-size:12px;white-space:pre-wrap}
.release{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
.foot{text-align:center;margin-top:20px}
.card.setup{max-width:640px;margin:30px auto}
fieldset{border:1px solid var(--line);border-radius:8px;padding:10px 14px;margin:0 0 14px}
legend{font-weight:600;padding:0 6px}
label.choice{display:block;margin:8px 0}
label.choice input{display:inline;width:auto;margin:0 8px 0 0;vertical-align:-2px}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:0 14px}
.grid label input,fieldset label > input.mono,fieldset select{display:block;width:100%;margin-top:4px}
p.flash{margin:0 0 12px}
</style>
</head>
<body>
<?php
}

function cpm_page_end() {
	echo "\n</body>\n</html>\n";
}
