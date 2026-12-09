<?php
/**
 * ClassicPress Guard Agent: core logic.
 *
 * Used both by the plugin (inside WordPress/ClassicPress) and by worker.php
 * (which runs WITHOUT loading WordPress, so it still works while core files
 * are being swapped). Nothing in this file may call a WordPress function,
 * except plugins_report() and plugin_update(), which worker.php runs only after
 * loading WordPress.
 *
 * @package   ClassicPressGuardAgent
 * @author    Carlton Web Development
 * @license   GPL-2.0-or-later
 * @link      https://github.com/DannyCarlton/ClassicPressManager
 */

if ( ! class_exists( 'CPGA_Core' ) ) :

class CPGA_Auth_Error extends RuntimeException {}

class CPGA_Core {

	const VERSION      = '1.2.0';
	const GUARD_BEGIN  = '// BEGIN ClassicPress Guard';
	const GUARD_END    = '// END ClassicPress Guard';
	const MU_FILE      = 'cp-guard-agent-guard.php';
	const KEEP_BACKUPS = 3;

	/** Core files that live in the site root (WordPress and ClassicPress use the same names). */
	const ROOT_CORE_FILES = array(
		'index.php', 'license.txt', 'readme.html', 'wp-activate.php', 'wp-blog-header.php',
		'wp-comments-post.php', 'wp-config-sample.php', 'wp-cron.php', 'wp-links-opml.php',
		'wp-load.php', 'wp-login.php', 'wp-mail.php', 'wp-settings.php', 'wp-signup.php',
		'wp-trackback.php', 'xmlrpc.php', 'composer.json',
	);

	/** The only places a core package may be downloaded from. */
	const ALLOWED_PACKAGE = '~^https://(api\.github\.com/repos/ClassicPress/|github\.com/ClassicPress/|codeload\.github\.com/ClassicPress/|(www\.)?classicpress\.net/)~i';

	/** @var string Site root (folder holding wp-settings.php), no trailing slash. */
	public $root;
	/** @var string wp-content folder. */
	public $content;
	/** @var string Agent data folder (key, state, guard log, backups). */
	public $data;
	/** @var string[] Human-readable notes for the current request, returned to the manager. */
	public $run_log = array();
	/** @var array|null Progress of a long job (install), written to cpga-data/progress.php as it goes. */
	private $progress = null;
	private $progress_saved = 0;

	public function __construct( $root, $content = null ) {
		$this->root    = rtrim( str_replace( '\\', '/', $root ), '/' );
		$this->content = $content ? rtrim( str_replace( '\\', '/', $content ), '/' ) : $this->root . '/wp-content';
		$this->data    = $this->content . '/cpga-data';
	}

	/** Find the site from this file's location: includes → plugin → plugins → wp-content → root. */
	public static function locate() {
		$content = dirname( __DIR__, 3 );
		$root    = dirname( $content );
		// wp-config.php counts too: while an install swaps the core files, wp-settings.php is
		// missing for a minute or so, and the manager still needs to read the progress.
		if ( ! is_file( $root . '/wp-settings.php' ) && ! is_file( $root . '/wp-config.php' ) && ! is_file( dirname( $root ) . '/wp-config.php' ) ) {
			throw new RuntimeException( 'Could not find the site root (no wp-settings.php or wp-config.php in ' . $root . ').' );
		}
		return new self( $root, $content );
	}

	public function note( $message ) {
		$this->run_log[] = $message;
		if ( $this->progress ) {
			$this->progress['lines'][] = array( 't' => microtime( true ), 'text' => $message );
			$this->progress['detail']  = '';
			$this->progress_save();
		}
	}

	/* ------------------------------------------------------------------
	 * Progress of a long job, so the manager can show each step while it runs.
	 * ---------------------------------------------------------------- */

	public function progress_start( $job ) {
		$this->progress = array( 'job' => (string) $job, 'started' => time(), 'lines' => array(), 'detail' => '', 'done' => false, 'ok' => null );
		$this->progress_save();
	}

	/** Detail for the current step (megabytes downloaded, table being backed up); saved at most twice a second. */
	public function progress_detail( $text ) {
		if ( ! $this->progress ) {
			return;
		}
		$this->progress['detail'] = (string) $text;
		if ( microtime( true ) - $this->progress_saved > 0.5 ) {
			$this->progress_save();
		}
	}

	public function progress_finish( $ok, $message ) {
		if ( ! $this->progress ) {
			return;
		}
		$this->progress['lines'][] = array( 't' => microtime( true ), 'text' => $message );
		$this->progress['detail']  = '';
		$this->progress['done']    = true;
		$this->progress['ok']      = (bool) $ok;
		$this->progress_save();
		$this->progress = null;
	}

	private function progress_save() {
		$this->progress['updated'] = time();
		try {
			$this->store_write( 'progress', $this->progress );
		} catch ( Exception $e ) {
			// Progress is a convenience; the job carries on without it.
		}
		$this->progress_saved = microtime( true );
	}

	/** The last job's progress, for the manager. */
	public function progress_report() {
		return $this->store_read( 'progress', null );
	}

	/* ------------------------------------------------------------------
	 * Small storage helpers. Files are .php with an exit line first, so
	 * nothing leaks even on servers that ignore .htaccess.
	 * ---------------------------------------------------------------- */

	public function ensure_data_dir() {
		if ( ! is_dir( $this->data ) && ! @mkdir( $this->data, 0750, true ) ) {
			throw new RuntimeException( 'Could not create ' . $this->data );
		}
		if ( ! is_file( $this->data . '/.htaccess' ) ) {
			@file_put_contents( $this->data . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
		}
		if ( ! is_file( $this->data . '/index.php' ) ) {
			@file_put_contents( $this->data . '/index.php', "<?php // Silence is golden.\n" );
		}
	}

	private function store_read( $name, $default ) {
		$file = $this->data . '/' . $name . '.php';
		if ( ! is_file( $file ) ) {
			return $default;
		}
		$raw   = (string) file_get_contents( $file );
		$value = json_decode( substr( $raw, (int) strpos( $raw, "\n" ) + 1 ), true );
		return null === $value ? $default : $value;
	}

	private function store_write( $name, $value ) {
		$this->ensure_data_dir();
		$file = $this->data . '/' . $name . '.php';
		$tmp  = $file . '.' . getmypid() . '.tmp';
		if ( false === file_put_contents( $tmp, "<?php exit; ?>\n" . json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ) ) {
			throw new RuntimeException( 'Could not write ' . $file );
		}
		@chmod( $tmp, 0640 );
		rename( $tmp, $file );
	}

	public function state() {
		return $this->store_read( 'state', array( 'locked' => false, 'unlocked_until' => null ) );
	}

	private function save_state( array $changes ) {
		$this->store_write( 'state', array_merge( $this->state(), $changes ) );
	}

	/* ------------------------------------------------------------------
	 * Key, connection string, request signing.
	 * ---------------------------------------------------------------- */

	public function get_key( $create = true ) {
		$stored = $this->store_read( 'key', null );
		if ( ! empty( $stored['key'] ) ) {
			return $stored['key'];
		}
		return $create ? $this->regenerate_key() : null;
	}

	public function regenerate_key() {
		$key = bin2hex( random_bytes( 32 ) );
		$this->store_write( 'key', array( 'key' => $key, 'created' => time() ) );
		$this->store_write( 'nonces', array() );
		$this->guard_log( 'New connection key created (the old key no longer works)' );
		return $key;
	}

	/** One string to paste into the manager: worker URL + key + site details. */
	public function connection_string( $worker_url, $home_url, $name ) {
		$payload = json_encode( array(
			'w' => $worker_url,
			'k' => $this->get_key(),
			'u' => $home_url,
			'n' => $name,
		), JSON_UNESCAPED_SLASHES );
		return 'cpga1.' . rtrim( strtr( base64_encode( $payload ), '+/', '-_' ), '=' );
	}

	/** Check signature, age and nonce. Returns the decoded request. */
	public function verify_request( $body, $signature ) {
		$key = $this->get_key( false );
		if ( ! $key ) {
			throw new CPGA_Auth_Error( 'This agent has no key yet. Open Tools > ClassicPress Guard in the site dashboard.' );
		}
		if ( ! is_string( $signature ) || '' === $signature || ! hash_equals( hash_hmac( 'sha256', $body, $key ), strtolower( $signature ) ) ) {
			throw new CPGA_Auth_Error( 'Signature does not match. The key in the manager is not this site\'s current key.' );
		}
		$request = json_decode( $body, true );
		if ( ! is_array( $request ) || empty( $request['action'] ) || empty( $request['nonce'] ) || empty( $request['ts'] ) ) {
			throw new CPGA_Auth_Error( 'Malformed request.' );
		}
		if ( abs( time() - (int) $request['ts'] ) > 300 ) {
			throw new CPGA_Auth_Error( 'Request is more than 5 minutes old or from the future. Check the clocks on the manager and the server.' );
		}
		$now    = time();
		$nonces = array_filter( (array) $this->store_read( 'nonces', array() ), function ( $t ) use ( $now ) {
			return $t > $now - 900;
		} );
		if ( isset( $nonces[ $request['nonce'] ] ) ) {
			throw new CPGA_Auth_Error( 'This request was already used once.' );
		}
		$nonces[ (string) $request['nonce'] ] = $now;
		$this->store_write( 'nonces', $nonces );
		return $request;
	}

	public function sign( $body ) {
		return hash_hmac( 'sha256', $body, (string) $this->get_key( false ) );
	}

	public function dispatch( $action, array $params ) {
		switch ( $action ) {
			case 'status':
				return $this->status( isset( $params['target_wp'] ) ? (string) $params['target_wp'] : null );
			case 'install_core':
				return $this->install_core(
					isset( $params['package'] ) ? (string) $params['package'] : '',
					isset( $params['expect_cp'] ) ? (string) $params['expect_cp'] : '',
					isset( $params['job'] ) ? (string) $params['job'] : ''
				);
			case 'progress':
				return $this->progress_report();
			case 'plugins':
				return $this->plugins_report( ! empty( $params['refresh'] ) );
			case 'plugin_update':
				return $this->plugin_update( isset( $params['plugin'] ) ? (string) $params['plugin'] : '', isset( $params['job'] ) ? (string) $params['job'] : '' );
			case 'plugin_restore':
				return $this->plugin_restore( isset( $params['plugin'] ) ? (string) $params['plugin'] : '' );
			case 'lock':
				return $this->lock();
			case 'unlock':
				return $this->unlock( isset( $params['hours'] ) ? (float) $params['hours'] : 4 );
			case 'set_blocked':
				return $this->set_blocked( isset( $params['slugs'] ) ? (array) $params['slugs'] : array() );
			default:
				throw new RuntimeException( 'Unknown action: ' . $action );
		}
	}

	/* ------------------------------------------------------------------
	 * Reading the site.
	 * ---------------------------------------------------------------- */

	public function read_version() {
		$src = (string) @file_get_contents( $this->root . '/wp-includes/version.php' );
		$get = function ( $var ) use ( $src ) {
			return preg_match( '/\$' . $var . '\s*=\s*[\'"]([^\'"]+)[\'"]\s*;/', $src, $m ) ? $m[1] : null;
		};
		return array(
			'cp' => $get( 'cp_version' ),
			'wp' => $get( 'wp_version' ),
			'db' => preg_match( '/\$wp_db_version\s*=\s*(\d+)\s*;/', $src, $m ) ? (int) $m[1] : null,
		);
	}

	public function config_file() {
		if ( is_file( $this->root . '/wp-config.php' ) ) {
			return $this->root . '/wp-config.php';
		}
		$parent = dirname( $this->root );
		if ( is_file( $parent . '/wp-config.php' ) && ! is_file( $parent . '/wp-settings.php' ) ) {
			return $parent . '/wp-config.php';
		}
		throw new RuntimeException( 'wp-config.php not found.' );
	}

	/** Pull database settings out of wp-config.php without running it. */
	public function read_config() {
		$src = (string) file_get_contents( $this->config_file() );
		$cfg = array();
		foreach ( array( 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST', 'DB_CHARSET' ) as $const ) {
			$re = '/define\s*\(\s*[\'"]' . $const . '[\'"]\s*,\s*(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)")\s*\)/';
			if ( preg_match( $re, $src, $m ) ) {
				$cfg[ $const ] = ( isset( $m[2] ) && '' !== $m[2] ) ? stripcslashes( $m[2] ) : str_replace( array( "\\'", '\\\\' ), array( "'", '\\' ), $m[1] );
			}
		}
		$cfg['prefix'] = preg_match( '/\$table_prefix\s*=\s*[\'"]([A-Za-z0-9_]+)[\'"]/', $src, $m ) ? $m[1] : 'wp_';
		return $cfg;
	}

	public function db() {
		if ( ! class_exists( 'mysqli' ) ) {
			throw new RuntimeException( 'PHP mysqli extension is missing.' );
		}
		$cfg  = $this->read_config();
		$host = isset( $cfg['DB_HOST'] ) ? $cfg['DB_HOST'] : 'localhost';
		$port = 3306;
		$sock = null;
		if ( false !== strpos( $host, ':' ) ) {
			list( $h, $extra ) = explode( ':', $host, 2 );
			$host = $h;
			if ( ctype_digit( $extra ) ) {
				$port = (int) $extra;
			} else {
				$sock = $extra;
			}
		}
		mysqli_report( MYSQLI_REPORT_OFF );
		$db = @new mysqli( $host, isset( $cfg['DB_USER'] ) ? $cfg['DB_USER'] : '', isset( $cfg['DB_PASSWORD'] ) ? $cfg['DB_PASSWORD'] : '', isset( $cfg['DB_NAME'] ) ? $cfg['DB_NAME'] : '', $port, $sock );
		if ( $db->connect_errno ) {
			throw new RuntimeException( 'Database connection failed: ' . $db->connect_error );
		}
		$db->set_charset( 'utf8mb4' );
		return $db;
	}

	private function options( mysqli $db, array $names ) {
		$prefix = $this->read_config()['prefix'];
		$in     = implode( ',', array_map( function ( $n ) use ( $db ) {
			return "'" . $db->real_escape_string( $n ) . "'";
		}, $names ) );
		$out = array();
		$res = $db->query( "SELECT option_name, option_value FROM `{$prefix}options` WHERE option_name IN ($in)" );
		if ( $res ) {
			while ( $row = $res->fetch_row() ) {
				$out[ $row[0] ] = $row[1];
			}
		}
		return $out;
	}

	public function guard_log_lines() {
		$file = $this->data . '/guard-log.php';
		if ( ! is_file( $file ) ) {
			return array();
		}
		$lines = file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		array_shift( $lines ); // the exit line
		return $lines;
	}

	public function guard_log( $message ) {
		try {
			$this->ensure_data_dir();
		} catch ( Exception $e ) {
			return;
		}
		$file = $this->data . '/guard-log.php';
		if ( ! is_file( $file ) ) {
			@file_put_contents( $file, "<?php exit; ?>\n" );
		}
		@file_put_contents( $file, gmdate( 'Y-m-d H:i:s' ) . ' UTC | ' . str_replace( array( "\r", "\n" ), ' ', $message ) . "\n", FILE_APPEND | LOCK_EX );
	}

	/** Plugins whose "Requires at least" is newer than the WordPress version ClassicPress reports. */
	public function plugin_warnings( $target_wp ) {
		$out = array();
		foreach ( (array) glob( $this->content . '/plugins/*', GLOB_ONLYDIR ) as $dir ) {
			foreach ( (array) glob( $dir . '/*.php' ) as $php ) {
				$head = (string) @file_get_contents( $php, false, null, 0, 8192 );
				if ( ! preg_match( '/^[ \t\/*#@]*Plugin Name:\s*(.+)$/mi', $head, $name ) ) {
					continue;
				}
				$req = preg_match( '/^[ \t\/*#@]*Requires at least:\s*([0-9.]+)/mi', $head, $m ) ? $m[1] : null;
				if ( ! $req && is_file( $dir . '/readme.txt' ) ) {
					$readme = (string) @file_get_contents( $dir . '/readme.txt', false, null, 0, 4096 );
					$req    = preg_match( '/Requires at least:\s*([0-9.]+)/i', $readme, $m ) ? $m[1] : null;
				}
				if ( $req && version_compare( $req, $target_wp, '>' ) ) {
					$out[] = trim( $name[1] ) . ' (needs WordPress ' . $req . ')';
				}
				break;
			}
		}
		return $out;
	}

	/**
	 * Active theme, and whether it is a block theme (templates/*.html, no index.php).
	 * ClassicPress can't display block themes: the front end comes out blank.
	 */
	public function theme_report( $stylesheet, $template ) {
		$out = array( 'name' => $stylesheet, 'parent' => $template !== $stylesheet ? $template : null, 'block' => false, 'missing' => false );
		if ( '' === $stylesheet ) {
			return $out;
		}
		$dirs = array_unique( array_filter( array( $stylesheet, $template ) ) );
		$has_php = false;
		$has_html = false;
		foreach ( $dirs as $d ) {
			$path = $this->content . '/themes/' . basename( $d );
			if ( ! is_dir( $path ) ) {
				$out['missing'] = true;
				continue;
			}
			$has_php  = $has_php || is_file( $path . '/index.php' );
			$has_html = $has_html || is_file( $path . '/templates/index.html' ) || is_file( $path . '/block-templates/index.html' );
		}
		$out['block'] = $has_html && ! $has_php;
		return $out;
	}

	/** Things on the site that are known to replace core files, plus any other must-use plugins. */
	public function suspects() {
		$out = array();
		foreach ( array( 'imunify-security', 'wp-toolkit', 'sg-security', 'jetpack' ) as $slug ) {
			if ( is_dir( $this->content . '/plugins/' . $slug ) ) {
				$out[] = 'plugins/' . $slug;
			}
		}
		foreach ( (array) glob( $this->content . '/mu-plugins/*.php' ) as $mu ) {
			if ( self::MU_FILE !== basename( $mu ) ) {
				$out[] = 'mu-plugins/' . basename( $mu );
			}
		}
		return $out;
	}

	public function list_backups() {
		$dirs = glob( $this->data . '/backups/*', GLOB_ONLYDIR );
		$dirs = $dirs ? array_map( 'basename', $dirs ) : array();
		rsort( $dirs );
		return $dirs;
	}

	public function status( $target_wp = null ) {
		$v       = $this->read_version();
		$opt     = array();
		$db_err  = null;
		try {
			$db  = $this->db();
			$opt = $this->options( $db, array( 'siteurl', 'home', 'db_version', 'blogname', 'template', 'stylesheet' ) );
			$db->close();
		} catch ( Exception $e ) {
			$db_err = $e->getMessage();
		}
		$log = $this->guard_log_lines();
		return array(
			'agent'           => self::VERSION,
			'php'             => PHP_VERSION,
			'time'            => time(),
			'software'        => $v['cp'] ? 'ClassicPress' : 'WordPress',
			'cp_version'      => $v['cp'],
			'wp_version'      => $v['wp'],
			'db_files'        => $v['db'],
			'db_option'       => isset( $opt['db_version'] ) ? (int) $opt['db_version'] : null,
			'db_error'        => $db_err,
			'site_url'        => isset( $opt['siteurl'] ) ? $opt['siteurl'] : null,
			'home'            => isset( $opt['home'] ) ? $opt['home'] : null,
			'name'            => isset( $opt['blogname'] ) ? $opt['blogname'] : null,
			'version_changed' => @filemtime( $this->root . '/wp-includes/version.php' ),
			'lock'            => $this->lock_report(),
			'plugin_warnings' => $target_wp ? $this->plugin_warnings( $target_wp ) : array(),
			'theme'           => $this->theme_report( isset( $opt['stylesheet'] ) ? $opt['stylesheet'] : '', isset( $opt['template'] ) ? $opt['template'] : '' ),
			'suspects'        => $this->suspects(),
			'blocked'         => $this->blocked_report(),
			'guard_log_count' => count( $log ),
			'guard_log_tail'  => array_slice( $log, -50 ),
			'backups'         => $this->list_backups(),
		);
	}

	/* ------------------------------------------------------------------
	 * The lock: wp-config.php settings, must-use guard plugin, read-only core.
	 * ---------------------------------------------------------------- */

	public function guard_block( $locked ) {
		return self::GUARD_BEGIN . " (written by ClassicPress Guard Agent; change it from ClassicPress Manager)\n"
			. "if ( ! defined( 'AUTOMATIC_UPDATER_DISABLED' ) ) { define( 'AUTOMATIC_UPDATER_DISABLED', true ); }\n"
			. "if ( ! defined( 'WP_AUTO_UPDATE_CORE' ) ) { define( 'WP_AUTO_UPDATE_CORE', false ); }\n"
			. "if ( ! defined( 'DISALLOW_FILE_MODS' ) ) { define( 'DISALLOW_FILE_MODS', " . ( $locked ? 'true' : 'false' ) . " ); }\n"
			. self::GUARD_END . "\n";
	}

	/** 'locked', 'unlocked' or null when the block is missing. */
	public function guard_mode() {
		$src = (string) @file_get_contents( $this->config_file() );
		$b   = strpos( $src, self::GUARD_BEGIN );
		$e   = strpos( $src, self::GUARD_END );
		if ( false === $b || false === $e || $e < $b ) {
			return null;
		}
		$block = substr( $src, $b, $e - $b );
		return preg_match( "/'DISALLOW_FILE_MODS',\s*true/", $block ) ? 'locked' : 'unlocked';
	}

	public function write_guard( $locked ) {
		$file = $this->config_file();
		$src  = (string) file_get_contents( $file );
		$orig = $src;

		// Remove an earlier block of ours.
		$src = preg_replace( '/^[ \t]*' . preg_quote( self::GUARD_BEGIN, '/' ) . '.*?' . preg_quote( self::GUARD_END, '/' ) . '[^\n]*\n?/ms', '', $src );

		// Remove hand-written copies of the same settings; they would override the block.
		$src = preg_replace( '/^[ \t]*define\s*\(\s*[\'"](AUTOMATIC_UPDATER_DISABLED|WP_AUTO_UPDATE_CORE|DISALLOW_FILE_MODS)[\'"][^;]*;[^\n]*\n/mi', '', $src, -1, $removed );
		if ( $removed ) {
			$this->note( "Moved $removed hand-written update setting(s) in wp-config.php into the guard block." );
		}

		if ( preg_match( "/^.*That's all, stop editing.*$/mi", $src, $m, PREG_OFFSET_CAPTURE )
			|| preg_match( '/^.*require_once\s*\(?\s*ABSPATH\s*\.\s*[\'"]wp-settings\.php.*$/mi', $src, $m, PREG_OFFSET_CAPTURE ) ) {
			$pos = $m[0][1];
		} else {
			throw new RuntimeException( 'Could not find where to put the guard settings in wp-config.php.' );
		}
		$src = substr( $src, 0, $pos ) . $this->guard_block( $locked ) . "\n" . substr( $src, $pos );

		if ( $src === $orig ) {
			return;
		}
		$perms = fileperms( $file ) & 0777;
		$tmp   = $file . '.cpga-' . getmypid();
		if ( false === file_put_contents( $tmp, $src ) ) {
			throw new RuntimeException( 'Could not write a temporary copy of wp-config.php (is the folder writable?).' );
		}
		@chmod( $tmp, $perms );
		if ( ! rename( $tmp, $file ) ) {
			@unlink( $tmp );
			throw new RuntimeException( 'Could not replace wp-config.php.' );
		}
	}

	public function mu_path() {
		return $this->content . '/mu-plugins/' . self::MU_FILE;
	}

	public function mu_ok() {
		return is_file( $this->mu_path() ) && file_get_contents( $this->mu_path() ) === $this->mu_source();
	}

	public function install_mu() {
		$dir = dirname( $this->mu_path() );
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0755, true ) ) {
			throw new RuntimeException( 'Could not create ' . $dir );
		}
		if ( $this->mu_ok() ) {
			return;
		}
		if ( is_file( $this->mu_path() ) ) {
			@chmod( $this->mu_path(), 0644 );
		}
		if ( false === file_put_contents( $this->mu_path(), $this->mu_source() ) ) {
			throw new RuntimeException( 'Could not write ' . $this->mu_path() );
		}
		$state = $this->state();
		@chmod( $this->mu_path(), ! empty( $state['locked'] ) ? 0444 : 0644 );
	}

	/** Paths covered by the read-only lock. */
	private function locked_paths() {
		$paths = array();
		foreach ( self::ROOT_CORE_FILES as $f ) {
			if ( is_file( $this->root . '/' . $f ) ) {
				$paths[] = $this->root . '/' . $f;
			}
		}
		if ( is_file( $this->mu_path() ) ) {
			$paths[] = $this->mu_path();
		}
		return $paths;
	}

	/** Make core read-only (true) or writable again (false). Returns how many items failed. */
	public function set_core_perms( $read_only ) {
		$fail = 0;
		$dmod = $read_only ? 0555 : 0755;
		$fmod = $read_only ? 0444 : 0644;
		foreach ( array( 'wp-admin', 'wp-includes' ) as $d ) {
			$base = $this->root . '/' . $d;
			if ( ! is_dir( $base ) ) {
				continue;
			}
			if ( ! $read_only && ! @chmod( $base, $dmod ) ) {
				$fail++;
			}
			$it = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::SELF_FIRST
			);
			foreach ( $it as $item ) {
				if ( $item->isLink() ) {
					continue;
				}
				if ( ! @chmod( $item->getPathname(), $item->isDir() ? $dmod : $fmod ) ) {
					$fail++;
				}
			}
			if ( $read_only && ! @chmod( $base, $dmod ) ) {
				$fail++;
			}
		}
		foreach ( $this->locked_paths() as $p ) {
			if ( ! @chmod( $p, $fmod ) ) {
				$fail++;
			}
		}
		clearstatcache();
		return $fail;
	}

	public function core_is_readonly() {
		clearstatcache();
		foreach ( array( '/wp-includes/version.php', '/wp-includes', '/wp-admin', '/wp-settings.php' ) as $p ) {
			if ( file_exists( $this->root . $p ) && is_writable( $this->root . $p ) ) {
				return false;
			}
		}
		return true;
	}

	public function lock_report() {
		$state = $this->state();
		$until = isset( $state['unlocked_until'] ) ? $state['unlocked_until'] : null;
		try {
			$mode = $this->guard_mode();
		} catch ( Exception $e ) {
			$mode = null;
		}
		$mu = $this->mu_ok();
		$ro = $this->core_is_readonly();
		if ( 'locked' === $mode && $mu && $ro ) {
			$s = 'locked';
		} elseif ( 'unlocked' === $mode && $until && $until > time() ) {
			$s = 'unlocked';
		} elseif ( $mode || $mu || $ro ) {
			$s = 'partial';
		} else {
			$s = 'none';
		}
		return array(
			'state'          => $s,
			'guard'          => $mode,
			'mu'             => $mu,
			'core_readonly'  => $ro,
			'unlocked_until' => $until,
		);
	}

	public function lock() {
		$this->write_guard( true );
		$this->install_mu();
		$fail = $this->set_core_perms( true );
		$this->save_state( array( 'locked' => true, 'unlocked_until' => null ) );
		$this->guard_log( 'LOCKED' );
		$this->note( 'Locked: update settings in wp-config.php, guard plugin in mu-plugins, core files read-only' . ( $fail ? " ($fail items could not be changed)" : '' ) . '.' );
		return $this->lock_report();
	}

	public function unlock( $hours ) {
		$hours = max( 0.25, min( 72, (float) $hours ) );
		$this->write_guard( false );
		$this->install_mu();
		$fail  = $this->set_core_perms( false );
		$until = time() + (int) round( $hours * 3600 );
		$this->save_state( array( 'locked' => false, 'unlocked_until' => $until ) );
		$this->guard_log( 'UNLOCKED until ' . gmdate( 'Y-m-d H:i', $until ) . ' UTC' );
		$this->note( 'Unlocked for ' . $hours . ' hour(s): plugin and theme updates work from the dashboard. Core updates stay blocked. Re-locks itself at ' . gmdate( 'Y-m-d H:i', $until ) . ' UTC' . ( $fail ? " ($fail items could not be changed)" : '' ) . '.' );
		return $this->lock_report();
	}

	/** Called on every page load by the guard plugin; re-locks once an unlock period ends. */
	public function maybe_relock() {
		$state = $this->state();
		if ( empty( $state['unlocked_until'] ) || $state['unlocked_until'] > time() ) {
			return false;
		}
		$fh = @fopen( $this->data . '/relock.lock', 'c' );
		if ( $fh && ! flock( $fh, LOCK_EX | LOCK_NB ) ) {
			return false; // another request is already doing it
		}
		$this->lock();
		$this->guard_log( 'RE-LOCKED automatically: the unlock period ended' );
		if ( $fh ) {
			flock( $fh, LOCK_UN );
			fclose( $fh );
		}
		return true;
	}

	/* ------------------------------------------------------------------
	 * Blocked plugins: never loaded, and moved aside whenever they appear.
	 * ---------------------------------------------------------------- */

	public function blocked_list() {
		return array_values( array_filter( (array) $this->store_read( 'blocked', array() ), 'is_string' ) );
	}

	public function set_blocked( array $slugs ) {
		$clean = array();
		foreach ( $slugs as $slug ) {
			$slug = strtolower( trim( (string) $slug ) );
			if ( preg_match( '/^[a-z0-9][a-z0-9._-]*$/', $slug ) && 0 !== strpos( $slug, 'cp-guard-agent' ) ) {
				$clean[] = $slug;
			}
		}
		$clean = array_values( array_unique( $clean ) );
		$this->store_write( 'blocked', $clean );
		$this->install_mu();
		$moved = $this->quarantine_blocked();
		$this->note( 'Blocked plugins: ' . ( $clean ? implode( ', ', $clean ) : 'none' ) . '.' . ( $moved ? ' Moved to quarantine: ' . implode( ', ', $moved ) . '.' : '' ) );
		return $this->blocked_report();
	}

	/** Move any blocked plugin folder out of wp-content/plugins. Returns the slugs moved. */
	public function quarantine_blocked() {
		$moved = array();
		foreach ( $this->blocked_list() as $slug ) {
			$path = $this->content . '/plugins/' . $slug;
			if ( ! file_exists( $path ) ) {
				continue;
			}
			$dir = $this->data . '/quarantine';
			if ( ! is_dir( $dir ) ) {
				@mkdir( $dir, 0750, true );
			}
			if ( @rename( $path, $dir . '/' . $slug . '-' . gmdate( 'Ymd-His' ) ) ) {
				$moved[] = $slug;
				$this->guard_log( 'QUARANTINED blocked plugin ' . $slug . ' (moved to cpga-data/quarantine)' );
			} else {
				$this->guard_log( 'Could not quarantine blocked plugin ' . $slug );
			}
		}
		$this->prune_quarantine();
		return $moved;
	}

	/** Keep the 3 newest quarantined copies of each plugin. */
	private function prune_quarantine() {
		$by_slug = array();
		foreach ( (array) glob( $this->data . '/quarantine/*' ) as $item ) {
			if ( preg_match( '/^(.+)-\d{8}-\d{6}$/', basename( $item ), $m ) ) {
				$by_slug[ $m[1] ][] = $item;
			}
		}
		foreach ( $by_slug as $items ) {
			rsort( $items );
			foreach ( array_slice( $items, 3 ) as $old ) {
				is_dir( $old ) ? self::rrmdir( $old ) : @unlink( $old );
			}
		}
	}

	public function blocked_report() {
		$present = array();
		foreach ( $this->blocked_list() as $slug ) {
			if ( file_exists( $this->content . '/plugins/' . $slug ) ) {
				$present[] = $slug;
			}
		}
		$this->prune_quarantine();
		$q = glob( $this->data . '/quarantine/*' );
		return array(
			'list'        => $this->blocked_list(),
			'present'     => $present,
			'quarantined' => $q ? array_map( 'basename', $q ) : array(),
		);
	}

	/* ------------------------------------------------------------------
	 * Installing ClassicPress core.
	 * ---------------------------------------------------------------- */

	private function download( $url, $to ) {
		if ( ! preg_match( self::ALLOWED_PACKAGE, $url ) ) {
			throw new RuntimeException( 'Refusing to download from ' . $url . ' (only ClassicPress release addresses are allowed).' );
		}
		if ( function_exists( 'curl_init' ) ) {
			$fh = fopen( $to, 'wb' );
			$ch = curl_init( $url );
			curl_setopt_array( $ch, array(
				CURLOPT_FILE           => $fh,
				CURLOPT_FOLLOWLOCATION => true,
				CURLOPT_MAXREDIRS      => 5,
				CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
				CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
				CURLOPT_CONNECTTIMEOUT => 20,
				CURLOPT_TIMEOUT        => 300,
				CURLOPT_FAILONERROR    => true,
				CURLOPT_USERAGENT      => 'ClassicPress-Guard-Agent/' . self::VERSION,
				CURLOPT_NOPROGRESS     => false,
				CURLOPT_PROGRESSFUNCTION => function ( $ch, $total, $now ) {
					if ( $now > 0 ) {
						$this->progress_detail( 'Downloaded ' . number_format( $now / 1048576, 1 ) . ( $total > 0 ? ' of ' . number_format( $total / 1048576, 1 ) : '' ) . ' MB' );
					}
					return 0;
				},
			) );
			$ok  = curl_exec( $ch );
			$err = curl_error( $ch );
			curl_close( $ch );
			fclose( $fh );
			if ( ! $ok ) {
				@unlink( $to );
				throw new RuntimeException( 'Download failed: ' . $err );
			}
		} else {
			$ctx = stream_context_create( array( 'http' => array( 'user_agent' => 'ClassicPress-Guard-Agent/' . self::VERSION, 'timeout' => 300 ) ) );
			if ( ! @copy( $url, $to, $ctx ) ) {
				throw new RuntimeException( 'Download failed (no curl, and PHP could not open the address).' );
			}
		}
		if ( filesize( $to ) < 1000000 ) {
			@unlink( $to );
			throw new RuntimeException( 'Downloaded file is too small to be a ClassicPress release.' );
		}
	}

	private static function rrmdir( $dir ) {
		if ( ! is_dir( $dir ) || is_link( $dir ) ) {
			return;
		}
		@chmod( $dir, 0755 );
		$all = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
		foreach ( $all as $item ) {
			if ( $item->isDir() && ! $item->isLink() ) {
				@chmod( $item->getPathname(), 0755 );
			}
		}
		$all = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $all as $item ) {
			( $item->isDir() && ! $item->isLink() ) ? @rmdir( $item->getPathname() ) : @unlink( $item->getPathname() );
		}
		@rmdir( $dir );
	}

	private static function copy_tree( $src, $dst ) {
		if ( ! is_dir( $dst ) && ! @mkdir( $dst, 0755, true ) ) {
			throw new RuntimeException( 'Could not create ' . $dst );
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $src, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
		foreach ( $it as $item ) {
			$target = $dst . '/' . $it->getSubPathName();
			if ( $item->isDir() ) {
				if ( ! is_dir( $target ) && ! @mkdir( $target, 0755 ) ) {
					throw new RuntimeException( 'Could not create ' . $target );
				}
			} elseif ( ! @copy( $item->getPathname(), $target ) ) {
				throw new RuntimeException( 'Could not copy ' . $it->getSubPathName() );
			} else {
				@chmod( $target, 0644 );
			}
		}
	}

	/** Write every table with this site's prefix to a gzipped SQL file. Returns the table count. */
	private function dump_database( $file ) {
		$db     = $this->db();
		$prefix = $this->read_config()['prefix'];
		$gz     = gzopen( $file, 'wb6' );
		if ( ! $gz ) {
			throw new RuntimeException( 'Could not write ' . $file );
		}
		gzwrite( $gz, '-- ClassicPress Guard Agent backup, ' . gmdate( 'c' ) . "\nSET NAMES utf8mb4;\nSET foreign_key_checks=0;\n\n" );
		$like   = $db->real_escape_string( str_replace( array( '\\', '_', '%' ), array( '\\\\', '\\_', '\\%' ), $prefix ) ) . '%';
		$tables = array();
		$res    = $db->query( "SHOW TABLES LIKE '$like'" );
		while ( $res && ( $row = $res->fetch_row() ) ) {
			$tables[] = $row[0];
		}
		foreach ( $tables as $i => $t ) {
			$this->progress_detail( 'Table ' . ( $i + 1 ) . ' of ' . count( $tables ) . ': ' . $t );
			$create = $db->query( "SHOW CREATE TABLE `$t`" )->fetch_row();
			gzwrite( $gz, "DROP TABLE IF EXISTS `$t`;\n" . $create[1] . ";\n\n" );
			$rows  = $db->query( "SELECT * FROM `$t`", MYSQLI_USE_RESULT );
			$batch = array();
			$size  = 0;
			while ( $rows && ( $row = $rows->fetch_row() ) ) {
				$vals = array();
				foreach ( $row as $v ) {
					$vals[] = null === $v ? 'NULL' : "'" . $db->real_escape_string( $v ) . "'";
				}
				$line    = '(' . implode( ',', $vals ) . ')';
				$batch[] = $line;
				$size   += strlen( $line );
				if ( $size > 500000 ) {
					gzwrite( $gz, "INSERT INTO `$t` VALUES\n" . implode( ",\n", $batch ) . ";\n" );
					$batch = array();
					$size  = 0;
				}
			}
			if ( $batch ) {
				gzwrite( $gz, "INSERT INTO `$t` VALUES\n" . implode( ",\n", $batch ) . ";\n" );
			}
			if ( $rows ) {
				$rows->free();
			}
			gzwrite( $gz, "\n" );
		}
		gzclose( $gz );
		$db->close();
		return count( $tables );
	}

	/**
	 * Replace WordPress or ClassicPress core with a ClassicPress release.
	 * Leaves wp-config.php, .htaccess and wp-content alone. The database upgrade
	 * is run afterwards by the manager (it loads wp-admin/upgrade.php).
	 */
	public function install_core( $package, $expect_cp, $job = '' ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			throw new RuntimeException( 'PHP zip extension is missing on this server.' );
		}
		@set_time_limit( 0 );
		@ini_set( 'memory_limit', '256M' );
		$this->ensure_data_dir();
		$this->progress_start( $job );
		$stamp = gmdate( 'Ymd-His' );
		$tmp   = $this->data . '/tmp-' . $stamp;
		if ( ! @mkdir( $tmp, 0750, true ) ) {
			throw new RuntimeException( 'Could not create ' . $tmp );
		}

		try {
			// 1. Get and check the release.
			$this->note( 'Downloading the release from GitHub.' );
			$this->download( $package, $tmp . '/release.zip' );
			$this->note( 'Unpacking it (' . number_format( filesize( $tmp . '/release.zip' ) / 1048576, 1 ) . ' MB).' );
			$zip = new ZipArchive();
			if ( true !== $zip->open( $tmp . '/release.zip' ) || ! $zip->extractTo( $tmp . '/x' ) ) {
				throw new RuntimeException( 'Could not unpack the release.' );
			}
			$zip->close();
			$rel = null;
			foreach ( array_merge( array( $tmp . '/x' ), (array) glob( $tmp . '/x/*', GLOB_ONLYDIR ) ) as $cand ) {
				if ( is_file( $cand . '/wp-settings.php' ) && is_file( $cand . '/wp-includes/version.php' ) ) {
					$rel = $cand;
					break;
				}
			}
			if ( ! $rel ) {
				throw new RuntimeException( 'The download does not contain a ClassicPress core.' );
			}
			$new = ( new self( $rel ) )->read_version();
			if ( ! $new['cp'] ) {
				throw new RuntimeException( 'The download is not ClassicPress (no $cp_version in version.php).' );
			}
			if ( '' !== $expect_cp && 0 !== strpos( $new['cp'], ltrim( $expect_cp, 'vV' ) ) ) {
				throw new RuntimeException( 'Expected ClassicPress ' . $expect_cp . ' but the download is ' . $new['cp'] . '.' );
			}
			$this->note( 'The download is ClassicPress ' . $new['cp'] . '.' );

			// 2. Back up database and wp-config.php.
			$this->note( 'Backing up the database and wp-config.php.' );
			$bdir = $this->data . '/backups/' . $stamp;
			if ( ! @mkdir( $bdir . '/core', 0750, true ) ) {
				throw new RuntimeException( 'Could not create ' . $bdir );
			}
			$n = $this->dump_database( $bdir . '/database.sql.gz' );
			@copy( $this->config_file(), $bdir . '/wp-config.php' );
			$old = $this->read_version();
			file_put_contents( $bdir . '/README.txt', 'Backup made ' . gmdate( 'c' ) . ' before installing ClassicPress ' . $new['cp']
				. ' over ' . ( $old['cp'] ? 'ClassicPress ' . $old['cp'] : 'WordPress ' . $old['wp'] ) . ".\ncore/ holds the old core files; database.sql.gz holds $n tables.\n" );
			$this->note( "Backed up $n database tables and wp-config.php to wp-content/cpga-data/backups/$stamp." );
		} catch ( Exception $e ) {
			self::rrmdir( $tmp );
			$this->progress_finish( false, 'Stopped before changing anything: ' . $e->getMessage() );
			throw $e;
		}

		$this->note( 'Moving the old core files into the backup and copying ClassicPress in.' );

		// 3. Swap core. Anything that fails puts the old core back (and the lock, if there was one).
		$was_locked = 'locked' === $this->lock_report()['state'];
		$this->set_core_perms( false );
		$items = array_unique( array_merge( array( 'wp-admin', 'wp-includes' ), self::ROOT_CORE_FILES ) );
		$moved = array();
		try {
			foreach ( $items as $name ) {
				if ( ! file_exists( $this->root . '/' . $name ) ) {
					continue;
				}
				if ( ! @rename( $this->root . '/' . $name, $bdir . '/core/' . $name ) ) {
					throw new RuntimeException( 'Could not move ' . $name . ' out of the way.' );
				}
				$moved[] = $name;
			}
			self::copy_tree( $rel . '/wp-admin', $this->root . '/wp-admin' );
			self::copy_tree( $rel . '/wp-includes', $this->root . '/wp-includes' );
			foreach ( scandir( $rel ) as $f ) {
				if ( '.' === $f[0] || 'wp-config.php' === $f || ! is_file( $rel . '/' . $f ) ) {
					continue;
				}
				if ( ! @copy( $rel . '/' . $f, $this->root . '/' . $f ) ) {
					throw new RuntimeException( 'Could not copy ' . $f );
				}
				@chmod( $this->root . '/' . $f, 0644 );
			}
		} catch ( Exception $e ) {
			foreach ( $moved as $name ) {
				$p = $this->root . '/' . $name;
				is_dir( $p ) ? self::rrmdir( $p ) : @unlink( $p );
				@rename( $bdir . '/core/' . $name, $p );
			}
			self::rrmdir( $tmp );
			if ( $was_locked ) {
				$this->set_core_perms( true );
			}
			$this->guard_log( 'Core install FAILED and was rolled back: ' . $e->getMessage() );
			$this->progress_finish( false, 'Install failed, so the old core was put back: ' . $e->getMessage() );
			throw new RuntimeException( 'Install failed and the old core was put back: ' . $e->getMessage() );
		}

		self::rrmdir( $tmp );
		if ( function_exists( 'opcache_reset' ) ) {
			@opcache_reset();
		}
		$this->guard_log( 'Core replaced with ClassicPress ' . $new['cp'] . ' by ClassicPress Manager (backup ' . $stamp . ')' );
		$this->note( 'Installed ClassicPress ' . $new['cp'] . ' core files (old core moved into the backup).' );

		// 4. Keep only the newest backups.
		foreach ( array_slice( $this->list_backups(), self::KEEP_BACKUPS ) as $oldb ) {
			self::rrmdir( $this->data . '/backups/' . $oldb );
			$this->note( 'Deleted old backup ' . $oldb . '.' );
		}

		$this->progress_finish( true, 'Finished on the site.' );
		return array(
			'installed' => $new['cp'],
			'db_target' => $new['db'],
			'backup'    => $stamp,
		);
	}

	/* ------------------------------------------------------------------
	 * Plugins: list available updates and update one plugin.
	 *
	 * plugins_report() and plugin_update() call WordPress functions; worker.php
	 * loads WordPress (at the top level) before dispatching them, with file
	 * changes allowed for that one signed request. plugin_restore() doesn't load
	 * WordPress, so it still works when a broken plugin stops WordPress loading.
	 * ---------------------------------------------------------------- */

	/** Actions that need WordPress loaded first. */
	public static function needs_wordpress( $action ) {
		return in_array( $action, array( 'plugins', 'plugin_update' ), true );
	}

	private static function check_plugin_file( $file ) {
		if ( ! preg_match( '~^[A-Za-z0-9._\-]+(/[A-Za-z0-9._\-]+)?\.php$~', $file ) || false !== strpos( $file, '..' ) ) {
			throw new RuntimeException( 'Not a plugin file name: ' . $file );
		}
		if ( 0 === strpos( $file, 'cp-guard-agent/' ) ) {
			throw new RuntimeException( 'The agent can\'t update itself this way. Upload the new version by FTP or the host\'s file manager.' );
		}
	}

	private function wp_admin_includes() {
		if ( ! defined( 'ABSPATH' ) || ! function_exists( 'get_option' ) ) {
			throw new RuntimeException( 'WordPress isn\'t loaded.' );
		}
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/update.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once __DIR__ . '/class-cpga-upgrader-skin.php';
		if ( DISALLOW_FILE_MODS ) {
			throw new RuntimeException( 'DISALLOW_FILE_MODS is set to true somewhere other than the guard block in wp-config.php, so plugins can\'t be updated from here.' );
		}
		// Some paid plugins only offer updates to an administrator.
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
		if ( $admins ) {
			wp_set_current_user( (int) $admins[0] );
		}
	}

	/** Why an update can't go on this site (it needs a newer WordPress or PHP), or null. */
	private function update_blocker( array $u ) {
		global $wp_version;
		$wpv = preg_replace( '/[^0-9.].*$/', '', (string) $wp_version );
		$cp  = $this->read_version()['cp'];
		if ( ! empty( $u['requires'] ) && version_compare( (string) $u['requires'], $wpv, '>' ) ) {
			return 'Needs WordPress ' . $u['requires'] . ' or newer; ' . ( $cp ? 'ClassicPress ' . $cp . ' reports ' : 'this site is ' ) . $wpv . '.';
		}
		if ( ! empty( $u['requires_php'] ) && version_compare( (string) $u['requires_php'], PHP_VERSION, '>' ) ) {
			return 'Needs PHP ' . $u['requires_php'] . ' or newer; this server has ' . PHP_VERSION . '.';
		}
		return null;
	}

	/**
	 * Have WordPress ask WordPress.org (and plugins with their own updater) for updates.
	 * WordPress gives WordPress.org only 3 seconds outside of cron; allow 30. Returns
	 * WordPress.org's answer (or error), or null when WordPress didn't ask.
	 */
	private function check_plugin_updates() {
		$seen   = null;
		$debug  = function ( $response, $context, $class, $args, $url ) use ( &$seen ) {
			if ( false !== strpos( (string) $url, 'update-check' ) ) {
				$seen = $response;
			}
		};
		$longer = function ( $args, $url ) {
			if ( false !== strpos( (string) $url, 'update-check' ) ) {
				$args['timeout'] = max( 30, isset( $args['timeout'] ) ? (int) $args['timeout'] : 0 );
			}
			return $args;
		};
		$final  = null;
		$keep   = function ( $value ) use ( &$final ) {
			$final = $value;
			return $value;
		};
		add_action( 'http_api_debug', $debug, 10, 5 );
		add_filter( 'http_request_args', $longer, 10, 2 );
		add_filter( 'pre_set_site_transient_update_plugins', $keep, PHP_INT_MAX );
		wp_update_plugins();
		remove_action( 'http_api_debug', $debug, 10 );
		remove_filter( 'http_request_args', $longer, 10 );
		remove_filter( 'pre_set_site_transient_update_plugins', $keep, PHP_INT_MAX );

		// If WordPress built a fresh list but couldn't save it (the ClassicPress 2.x
		// transient bug described in plugins_report), save it directly.
		if ( is_object( $final ) && isset( $final->response ) ) {
			$now = get_site_transient( 'update_plugins' );
			if ( ! is_object( $now ) || ! isset( $now->last_checked, $final->last_checked ) || $now->last_checked !== $final->last_checked ) {
				if ( is_multisite() ) {
					set_site_transient( 'update_plugins', $final );
				} else {
					update_option( '_site_transient_update_plugins', $final, 'no' );
				}
			}
		}
		if ( is_wp_error( $seen ) ) {
			throw new RuntimeException( 'WordPress couldn\'t reach WordPress.org to check for plugin updates: ' . $seen->get_error_message() );
		}
		if ( is_array( $seen ) && 200 !== (int) wp_remote_retrieve_response_code( $seen ) ) {
			throw new RuntimeException( 'WordPress.org answered the plugin update check with HTTP ' . wp_remote_retrieve_response_code( $seen ) . '.' );
		}
		return $seen;
	}

	/** Installed plugins, each with any update WordPress knows about and whether it fits this site. */
	public function plugins_report( $refresh ) {
		global $wp_version;
		$this->wp_admin_includes();
		if ( $refresh ) {
			// Mark the saved list as stale rather than deleting it. In ClassicPress 2.x
			// (WordPress 6.2 code) deleting a site transient makes every later save of it
			// in the same request fail silently, so the fresh list would be lost.
			$t = get_site_transient( 'update_plugins' );
			if ( is_object( $t ) ) {
				$t->last_checked = 0;
				set_site_transient( 'update_plugins', $t );
			}
		}
		$asked = $this->check_plugin_updates();
		if ( $refresh && null === $asked ) {
			throw new RuntimeException( 'WordPress didn\'t ask WordPress.org for plugin updates. Outgoing requests may be turned off on this site (for example WP_HTTP_BLOCK_EXTERNAL in wp-config.php).' );
		}
		$t    = get_site_transient( 'update_plugins' );
		$resp = ( is_object( $t ) && isset( $t->response ) ) ? (array) $t->response : array();
		$out  = array();
		foreach ( get_plugins() as $file => $p ) {
			if ( 0 === strpos( $file, 'cp-guard-agent/' ) ) {
				continue;
			}
			$item = array(
				'file'    => $file,
				'name'    => $p['Name'],
				'version' => $p['Version'],
				'active'  => is_plugin_active( $file ),
				'update'  => null,
			);
			if ( isset( $resp[ $file ] ) ) {
				$u = (array) $resp[ $file ];
				if ( ! empty( $u['new_version'] ) ) {
					$why            = $this->update_blocker( $u );
					$item['update'] = array(
						'version'      => (string) $u['new_version'],
						'requires'     => isset( $u['requires'] ) ? (string) $u['requires'] : '',
						'requires_php' => isset( $u['requires_php'] ) ? (string) $u['requires_php'] : '',
						'tested'       => isset( $u['tested'] ) ? (string) $u['tested'] : '',
						'ok'           => null === $why && ! empty( $u['package'] ),
						'why'          => $why ? $why : ( empty( $u['package'] ) ? 'No download offered (a paid plugin may need its licence activated on the site).' : null ),
					);
				}
			}
			$out[] = $item;
		}
		return array(
			'wp_version' => preg_replace( '/[^0-9.].*$/', '', (string) $wp_version ),
			'checked'    => time(),
			'plugins'    => $out,
		);
	}

	/** Back up one plugin, update it with WordPress's own updater, and turn it back on if it was on. */
	public function plugin_update( $file, $job = '' ) {
		self::check_plugin_file( $file );
		$this->wp_admin_includes();
		$this->progress_start( $job );
		try {
			$all = get_plugins();
			if ( ! isset( $all[ $file ] ) ) {
				throw new RuntimeException( 'There is no plugin ' . $file . ' on this site.' );
			}
			$name = $all[ $file ]['Name'];
			$old  = $all[ $file ]['Version'];
			$this->note( 'Asking WordPress for the latest update information.' );
			$this->check_plugin_updates();
			$t = get_site_transient( 'update_plugins' );
			$u = ( is_object( $t ) && isset( $t->response[ $file ] ) ) ? (array) $t->response[ $file ] : null;
			if ( ! $u || empty( $u['package'] ) ) {
				throw new RuntimeException( 'WordPress has no update for ' . $name . ' right now.' );
			}
			$why = $this->update_blocker( $u );
			if ( $why ) {
				throw new RuntimeException( 'Held back: ' . $why );
			}
			if ( 'direct' !== get_filesystem_method( array(), WP_PLUGIN_DIR ) ) {
				throw new RuntimeException( 'WordPress can\'t write plugin files directly on this server (it would ask for FTP details), so plugins can\'t be updated from here.' );
			}
			$was_active = is_plugin_active( $file );
			$network    = is_multisite() && is_plugin_active_for_network( $file );

			// Back up the plugin's folder (or its single file).
			$slug  = dirname( $file );
			$src   = '.' === $slug ? WP_PLUGIN_DIR . '/' . $file : WP_PLUGIN_DIR . '/' . $slug;
			$key   = '.' === $slug ? basename( $file, '.php' ) : $slug;
			$bdir  = $this->data . '/plugin-backups/' . $key . '-' . gmdate( 'Ymd-His' );
			$this->note( 'Backing up ' . $name . ' ' . $old . ' to wp-content/cpga-data/plugin-backups/' . basename( $bdir ) . '.' );
			$this->ensure_data_dir();
			if ( ! @mkdir( $bdir, 0750, true ) ) {
				throw new RuntimeException( 'Could not create ' . $bdir );
			}
			if ( is_dir( $src ) ) {
				self::copy_tree( $src, $bdir . '/files' );
			} elseif ( ! @mkdir( $bdir . '/files', 0750 ) || ! @copy( $src, $bdir . '/files/' . basename( $src ) ) ) {
				throw new RuntimeException( 'Could not back up ' . $src );
			}
			file_put_contents( $bdir . '/info.json', json_encode( array(
				'file'    => $file,
				'name'    => $name,
				'version' => $old,
				'dest'    => $src,
				'active'  => $was_active,
				'network' => $network,
				'time'    => time(),
			), JSON_UNESCAPED_SLASHES ) );

			// Update. The skin passes WordPress's own messages to the progress window.
			$this->note( 'Updating ' . $name . ' from ' . $old . ' to ' . $u['new_version'] . ' with WordPress\'s updater.' );
			$skin     = new CPGA_Upgrader_Skin( $this );
			$upgrader = new Plugin_Upgrader( $skin );
			$result   = $upgrader->upgrade( $file, array( 'clear_update_cache' => true ) );
			if ( is_wp_error( $result ) || ! $result || $skin->errors ) {
				$msg = is_wp_error( $result ) ? $result->get_error_message() : ( $skin->errors ? implode( ' ', $skin->errors ) : 'the updater reported failure' );
				$this->note( 'The update failed (' . $msg . '). Putting ' . $old . ' back.' );
				$this->restore_plugin_backup( $bdir );
				throw new RuntimeException( 'The update failed (' . $msg . '), so ' . $name . ' ' . $old . ' was put back.' );
			}

			wp_clean_plugins_cache( false );
			$now = get_plugins();
			$new = isset( $now[ $file ] ) ? $now[ $file ]['Version'] : '?';
			if ( $was_active && ! is_plugin_active( $file ) ) {
				$this->note( 'Turning ' . $name . ' back on.' );
				$act = activate_plugin( $file, '', $network, true );
				if ( is_wp_error( $act ) ) {
					$this->note( 'Could not turn it back on: ' . $act->get_error_message() );
				}
			}
			@unlink( ABSPATH . '.maintenance' );
			$this->prune_plugin_backups( $key );
			$this->guard_log( 'Plugin ' . $name . ' updated from ' . $old . ' to ' . $new . ' by ClassicPress Manager (backup ' . basename( $bdir ) . ')' );
			$this->note( 'Updated ' . $name . ' from ' . $old . ' to ' . $new . '.' );
			$this->progress_finish( true, 'Finished on the site.' );
			return array(
				'file'   => $file,
				'name'   => $name,
				'old'    => $old,
				'new'    => $new,
				'backup' => basename( $bdir ),
			);
		} catch ( Exception $e ) {
			$this->progress_finish( false, 'Stopped: ' . $e->getMessage() );
			throw $e;
		}
	}

	/** Put back the newest backup of a plugin. Works without WordPress. */
	public function plugin_restore( $file ) {
		self::check_plugin_file( $file );
		$slug = dirname( $file );
		$key  = '.' === $slug ? basename( $file, '.php' ) : $slug;
		$dirs = glob( $this->data . '/plugin-backups/' . $key . '-*', GLOB_ONLYDIR );
		if ( ! $dirs ) {
			throw new RuntimeException( 'There is no backup of ' . $file . '.' );
		}
		rsort( $dirs );
		return $this->restore_plugin_backup( $dirs[0] );
	}

	private function restore_plugin_backup( $bdir ) {
		$info = json_decode( (string) @file_get_contents( $bdir . '/info.json' ), true );
		if ( ! is_array( $info ) || empty( $info['dest'] ) || empty( $info['file'] ) ) {
			throw new RuntimeException( 'The backup in ' . $bdir . ' is incomplete.' );
		}
		$dest = $info['dest'];
		if ( 0 !== strpos( str_replace( '\\', '/', $dest ), rtrim( str_replace( '\\', '/', $this->content ), '/' ) . '/plugins/' ) ) {
			throw new RuntimeException( 'The backup points outside wp-content/plugins.' );
		}
		if ( is_dir( $dest ) ) {
			self::rrmdir( $dest );
		} elseif ( is_file( $dest ) ) {
			@unlink( $dest );
		}
		if ( '.' === dirname( $info['file'] ) ) {
			if ( ! @copy( $bdir . '/files/' . basename( $dest ), $dest ) ) {
				throw new RuntimeException( 'Could not copy the backup back to ' . $dest );
			}
		} else {
			self::copy_tree( $bdir . '/files', $dest );
		}
		@unlink( $this->root . '/.maintenance' );
		$reactivated = ! empty( $info['active'] ) && empty( $info['network'] ) && $this->activate_in_db( $info['file'] );
		$this->guard_log( 'Plugin ' . $info['name'] . ' ' . $info['version'] . ' restored from backup ' . basename( $bdir ) );
		$this->note( 'Put ' . $info['name'] . ' ' . $info['version'] . ' back from the backup' . ( $reactivated ? ' and turned it back on' : '' ) . '.' );
		return array(
			'name'        => $info['name'],
			'version'     => $info['version'],
			'reactivated' => $reactivated,
		);
	}

	/** Add a plugin to active_plugins directly in the database (WordPress may be unable to load). */
	private function activate_in_db( $file ) {
		$db     = $this->db();
		$prefix = $this->read_config()['prefix'];
		$opt    = $this->options( $db, array( 'active_plugins' ) );
		$list   = isset( $opt['active_plugins'] ) ? @unserialize( $opt['active_plugins'], array( 'allowed_classes' => false ) ) : array();
		if ( ! is_array( $list ) ) {
			$list = array();
		}
		if ( in_array( $file, $list, true ) ) {
			$db->close();
			return false;
		}
		$list[] = $file;
		sort( $list );
		$value = serialize( array_values( $list ) );
		$stmt  = $db->prepare( "UPDATE `{$prefix}options` SET option_value = ? WHERE option_name = 'active_plugins'" );
		$stmt->bind_param( 's', $value );
		$ok = $stmt->execute();
		$db->close();
		return (bool) $ok;
	}

	/** Keep the 3 newest backups of each plugin. */
	private function prune_plugin_backups( $key ) {
		$dirs = glob( $this->data . '/plugin-backups/' . $key . '-*', GLOB_ONLYDIR );
		if ( ! $dirs ) {
			return;
		}
		rsort( $dirs );
		foreach ( array_slice( $dirs, 3 ) as $old ) {
			self::rrmdir( $old );
		}
	}

	/* ------------------------------------------------------------------
	 * The must-use guard plugin.
	 * ---------------------------------------------------------------- */

	public function mu_source() {
		return <<<'GUARD'
<?php
/**
 * Plugin Name: ClassicPress Guard (core lock)
 * Description: Blocks core updates that don't come through ClassicPress Manager and records who tried. Installed by ClassicPress Guard Agent; edits to this file are overwritten.
 * Author: Carlton Web Development
 * License: GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'cpga_guard_log' ) ) {
	/** Log a core-update attempt with the plugin or theme that made it. */
	function cpga_guard_log( $message ) {
		$who = array();
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			if ( empty( $frame['file'] ) ) {
				continue;
			}
			$file = str_replace( '\\', '/', $frame['file'] );
			if ( preg_match( '~/(plugins|mu-plugins|themes)/([^/]+)~', $file, $m ) && false === strpos( $m[2], 'cp-guard-agent' ) ) {
				$who[ $m[1] . '/' . $m[2] ] = true;
			}
		}
		if ( 'cli' === PHP_SAPI ) {
			$request = 'CLI ' . ( isset( $GLOBALS['argv'] ) ? implode( ' ', (array) $GLOBALS['argv'] ) : '' );
		} else {
			$request = ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' ) . ' ' . ( isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : '' );
		}
		$line = gmdate( 'Y-m-d H:i:s' ) . ' UTC | ' . $message
			. ' | caller: ' . ( $who ? implode( ', ', array_keys( $who ) ) : 'core or unknown' )
			. ' | request: ' . $request
			. ' | ip: ' . ( isset( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : '-' )
			. ' | agent: ' . substr( isset( $_SERVER['HTTP_USER_AGENT'] ) ? $_SERVER['HTTP_USER_AGENT'] : '-', 0, 120 )
			. ( ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) ? ' | via wp-cron' : '' );
		$dir = WP_CONTENT_DIR . '/cpga-data';
		if ( ! is_dir( $dir ) ) {
			@mkdir( $dir, 0750, true );
		}
		$log = $dir . '/guard-log.php';
		if ( ! is_file( $log ) ) {
			@file_put_contents( $log, "<?php exit; ?>\n" );
		}
		@file_put_contents( $log, str_replace( array( "\r", "\n" ), ' ', $line ) . "\n", FILE_APPEND | LOCK_EX );
	}
}

// No background updates of anything. ClassicPress Manager is the only way core changes.
add_filter( 'automatic_updater_disabled', '__return_true', PHP_INT_MAX );
add_filter( 'auto_update_core', '__return_false', PHP_INT_MAX );
add_filter( 'allow_dev_auto_core_updates', '__return_false', PHP_INT_MAX );
add_filter( 'allow_minor_auto_core_updates', '__return_false', PHP_INT_MAX );
add_filter( 'allow_major_auto_core_updates', '__return_false', PHP_INT_MAX );
add_filter( 'auto_update_plugin', '__return_false', PHP_INT_MAX );
add_filter( 'auto_update_theme', '__return_false', PHP_INT_MAX );
add_filter( 'auto_update_translation', '__return_false', PHP_INT_MAX );

// Any core update, whoever starts it (dashboard, plugin, wp-cron, WP-CLI), has to download
// a package first. Refuse it here and write down who asked.
add_filter( 'upgrader_pre_download', function ( $reply, $package, $upgrader = null ) {
	if ( is_object( $upgrader ) && is_a( $upgrader, 'Core_Upgrader' ) ) {
		cpga_guard_log( 'BLOCKED core update download: ' . ( is_string( $package ) ? $package : gettype( $package ) ) );
		return new WP_Error( 'cpga_core_locked', 'Core updates are locked on this site. Use ClassicPress Manager to change core files.' );
	}
	return $reply;
}, PHP_INT_MAX, 3 );

// Plugins blocked from ClassicPress Manager never load, and get moved aside if the host puts them back.
if ( ! function_exists( 'cpga_blocked_plugins' ) ) {
	function cpga_blocked_plugins() {
		static $list = null;
		if ( null === $list ) {
			$raw  = (string) @file_get_contents( WP_CONTENT_DIR . '/cpga-data/blocked.php' );
			$list = array_filter( (array) json_decode( substr( $raw, (int) strpos( $raw, "\n" ) + 1 ), true ), 'is_string' );
		}
		return $list;
	}
}
call_user_func( function () {
	$blocked = cpga_blocked_plugins();
	if ( ! $blocked ) {
		return;
	}
	$filter = function ( $plugins ) use ( $blocked ) {
		if ( ! is_array( $plugins ) ) {
			return $plugins;
		}
		foreach ( $plugins as $key => $value ) {
			$file = is_string( $value ) ? $value : (string) $key; // active_plugins lists files; sitewide keys them
			if ( in_array( strtok( $file, '/' ), $blocked, true ) ) {
				unset( $plugins[ $key ] );
			}
		}
		return $plugins;
	};
	add_filter( 'option_active_plugins', $filter, PHP_INT_MAX );
	add_filter( 'site_option_active_sitewide_plugins', $filter, PHP_INT_MAX );
	foreach ( $blocked as $slug ) {
		if ( '' === $slug || false !== strpos( $slug, '/' ) || ! file_exists( WP_PLUGIN_DIR . '/' . $slug ) ) {
			continue;
		}
		$dir = WP_CONTENT_DIR . '/cpga-data/quarantine';
		if ( ! is_dir( $dir ) ) {
			@mkdir( $dir, 0750, true );
		}
		if ( @rename( WP_PLUGIN_DIR . '/' . $slug, $dir . '/' . $slug . '-' . gmdate( 'Ymd-His' ) ) ) {
			cpga_guard_log( 'QUARANTINED blocked plugin ' . $slug . ': something had put it back' );
		}
	}
} );

// If something got past the lock anyway, at least record it.
add_action( '_core_updated_successfully', function ( $version ) {
	cpga_guard_log( 'CORE WAS UPDATED to ' . $version . ' despite the lock' );
} );

// Re-lock once an unlock period from ClassicPress Manager runs out.
add_action( 'init', function () {
	$state = WP_CONTENT_DIR . '/cpga-data/state.php';
	$agent = WP_CONTENT_DIR . '/plugins/cp-guard-agent/includes/class-cpga-core.php';
	if ( ! is_file( $state ) || ! is_file( $agent ) ) {
		return;
	}
	$raw  = (string) @file_get_contents( $state );
	$data = json_decode( substr( $raw, (int) strpos( $raw, "\n" ) + 1 ), true );
	if ( empty( $data['unlocked_until'] ) || $data['unlocked_until'] > time() ) {
		return;
	}
	require_once $agent;
	try {
		$core = new CPGA_Core( ABSPATH, WP_CONTENT_DIR );
		$core->maybe_relock();
	} catch ( Exception $e ) {
		cpga_guard_log( 'Automatic re-lock failed: ' . $e->getMessage() );
	}
}, 1 );

GUARD;
	}
}

endif;
