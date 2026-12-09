<?php
/**
 * ClassicPress Manager: storage. Three interchangeable back ends:
 *
 *   files  - JSON in .php files in the data folder (no database needed)
 *   sqlite - one SQLite file in the data folder (needs PHP's pdo_sqlite)
 *   mysql  - MariaDB or MySQL (needs PHP's pdo_mysql)
 *
 * Every back end stores the same three things: sites (one record per site),
 * named values (the cached release), and the manager log.
 *
 * @package ClassicPressManager
 * @license GPL-2.0-or-later
 */

abstract class CPM_Store {

	/** @return array id => site */
	abstract public function sites();

	abstract public function save_site( $id, array $site );

	abstract public function delete_site( $id );

	abstract public function get( $name, $default = null );

	abstract public function set( $name, $value );

	abstract public function log( $message );

	/** @return string[] newest last */
	abstract public function log_tail( $n );

	/** Build the store described by the configuration. */
	public static function make( array $cfg ) {
		switch ( isset( $cfg['storage'] ) ? $cfg['storage'] : 'files' ) {
			case 'sqlite':
				return new CPM_Store_PDO( 'sqlite', $cfg );
			case 'mysql':
				return new CPM_Store_PDO( 'mysql', $cfg );
			default:
				return new CPM_Store_Files( $cfg['data_dir'] );
		}
	}

	/** Which back ends this PHP can run. */
	public static function available() {
		$drivers = class_exists( 'PDO' ) ? PDO::getAvailableDrivers() : array();
		return array(
			'files'  => true,
			'sqlite' => in_array( 'sqlite', $drivers, true ),
			'mysql'  => in_array( 'mysql', $drivers, true ),
		);
	}

	/** Copy everything from another store into this one. Returns the number of sites copied. */
	public function import_from( CPM_Store $from ) {
		$n = 0;
		foreach ( $from->sites() as $id => $site ) {
			$this->save_site( $id, $site );
			$n++;
		}
		foreach ( array( 'release', 'settings', 'site_order' ) as $name ) {
			$value = $from->get( $name );
			if ( null !== $value ) {
				$this->set( $name, $value );
			}
		}
		foreach ( $from->log_tail( 5000 ) as $line ) {
			$this->log( $line );
		}
		return $n;
	}

	protected static function sort_sites( array $sites ) {
		uasort( $sites, function ( $a, $b ) {
			return strcasecmp( isset( $a['label'] ) ? $a['label'] : '', isset( $b['label'] ) ? $b['label'] : '' );
		} );
		return $sites;
	}
}

/* ----------------------------------------------------------------------
 * Files: .php files whose first line is exit, so they never leak.
 * -------------------------------------------------------------------- */

class CPM_Store_Files extends CPM_Store {

	private $dir;

	public function __construct( $dir ) {
		$this->dir = rtrim( str_replace( '\\', '/', $dir ), '/' );
		cpm_protect_dir( $this->dir );
	}

	private function read( $name, $default ) {
		$file = $this->dir . '/' . $name . '.php';
		if ( ! is_file( $file ) ) {
			return $default;
		}
		$raw   = (string) file_get_contents( $file );
		$value = json_decode( substr( $raw, (int) strpos( $raw, "\n" ) + 1 ), true );
		return null === $value ? $default : $value;
	}

	private function write( $name, $value ) {
		$file = $this->dir . '/' . $name . '.php';
		if ( false === file_put_contents( $file, "<?php exit; ?>\n" . json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ), LOCK_EX ) ) {
			throw new RuntimeException( 'Could not write ' . $file . '. Is the data folder writable?' );
		}
	}

	/** Run a read-change-write of sites.php while holding a lock, so two saves can't overwrite each other. */
	private function with_sites( callable $change ) {
		$lock = fopen( $this->dir . '/sites.lock', 'c' );
		if ( ! $lock || ! flock( $lock, LOCK_EX ) ) {
			throw new RuntimeException( 'Could not lock the site list.' );
		}
		try {
			$sites = (array) $this->read( 'sites', array() );
			$this->write( 'sites', self::sort_sites( $change( $sites ) ) );
		} finally {
			flock( $lock, LOCK_UN );
			fclose( $lock );
		}
	}

	public function sites() {
		return (array) $this->read( 'sites', array() );
	}

	public function save_site( $id, array $site ) {
		$this->with_sites( function ( $sites ) use ( $id, $site ) {
			$sites[ $id ] = $site;
			return $sites;
		} );
	}

	public function delete_site( $id ) {
		$this->with_sites( function ( $sites ) use ( $id ) {
			unset( $sites[ $id ] );
			return $sites;
		} );
	}

	public function get( $name, $default = null ) {
		return $this->read( 'value-' . $name, $default );
	}

	public function set( $name, $value ) {
		$this->write( 'value-' . $name, $value );
	}

	public function log( $message ) {
		$file = $this->dir . '/manager-log.php';
		$head = is_file( $file ) ? '' : "<?php exit; ?>\n";
		@file_put_contents( $file, $head . self::stamp( $message ) . "\n", FILE_APPEND | LOCK_EX );
	}

	public function log_tail( $n ) {
		$file = $this->dir . '/manager-log.php';
		if ( ! is_file( $file ) ) {
			return array();
		}
		$lines = file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
		array_shift( $lines );
		return array_slice( $lines, -$n );
	}

	/** Lines already carrying a date (copied from another store) keep it. */
	public static function stamp( $message ) {
		return preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d  /', $message ) ? $message : date( 'Y-m-d H:i:s' ) . '  ' . $message;
	}
}

/* ----------------------------------------------------------------------
 * SQLite and MariaDB/MySQL through PDO.
 * -------------------------------------------------------------------- */

class CPM_Store_PDO extends CPM_Store {

	/** @var PDO */
	private $pdo;
	private $kind;
	private $t;

	public function __construct( $kind, array $cfg ) {
		$this->kind = $kind;
		$db         = isset( $cfg['db'] ) ? $cfg['db'] : array();
		$prefix     = isset( $db['prefix'] ) && preg_match( '/^[A-Za-z0-9_]*$/', $db['prefix'] ) ? $db['prefix'] : 'cpm_';
		$this->t    = array( 'sites' => $prefix . 'sites', 'kv' => $prefix . 'values', 'log' => $prefix . 'log' );
		$opts       = array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC );

		try {
			if ( 'sqlite' === $kind ) {
				$file = isset( $cfg['sqlite_file'] ) && $cfg['sqlite_file'] ? $cfg['sqlite_file'] : rtrim( $cfg['data_dir'], '/\\' ) . '/cpmanager.sqlite';
				cpm_protect_dir( dirname( $file ) );
				$this->pdo = new PDO( 'sqlite:' . $file, null, null, $opts );
				$this->pdo->exec( 'PRAGMA busy_timeout = 10000' );
				$this->pdo->exec( 'PRAGMA journal_mode = WAL' );
			} else {
				$dsn = 'mysql:host=' . ( isset( $db['host'] ) && $db['host'] ? $db['host'] : 'localhost' )
					. ( ! empty( $db['port'] ) ? ';port=' . (int) $db['port'] : '' )
					. ';dbname=' . ( isset( $db['name'] ) ? $db['name'] : '' )
					. ';charset=utf8mb4';
				$this->pdo = new PDO( $dsn, isset( $db['user'] ) ? $db['user'] : '', isset( $db['pass'] ) ? $db['pass'] : '', $opts );
			}
		} catch ( PDOException $e ) {
			throw new RuntimeException( ( 'sqlite' === $kind ? 'SQLite' : 'Database' ) . ' connection failed: ' . $e->getMessage() );
		}
		$this->create_tables();
	}

	private function create_tables() {
		$text = 'sqlite' === $this->kind ? 'TEXT' : 'LONGTEXT';
		$auto = 'sqlite' === $this->kind ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
		$tail = 'sqlite' === $this->kind ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
		$this->pdo->exec( "CREATE TABLE IF NOT EXISTS {$this->t['sites']} (id VARCHAR(32) NOT NULL PRIMARY KEY, label VARCHAR(255) NOT NULL, data $text NOT NULL, updated INT NOT NULL)$tail" );
		$this->pdo->exec( "CREATE TABLE IF NOT EXISTS {$this->t['kv']} (name VARCHAR(64) NOT NULL PRIMARY KEY, value $text NOT NULL)$tail" );
		$this->pdo->exec( "CREATE TABLE IF NOT EXISTS {$this->t['log']} (id $auto, logged INT NOT NULL, message $text NOT NULL)$tail" );
	}

	public function sites() {
		$out = array();
		foreach ( $this->pdo->query( "SELECT id, data FROM {$this->t['sites']}" ) as $row ) {
			$out[ $row['id'] ] = json_decode( $row['data'], true );
		}
		return self::sort_sites( $out );
	}

	public function save_site( $id, array $site ) {
		$q = $this->pdo->prepare( "REPLACE INTO {$this->t['sites']} (id, label, data, updated) VALUES (?, ?, ?, ?)" );
		$q->execute( array( $id, isset( $site['label'] ) ? (string) $site['label'] : '', json_encode( $site, JSON_UNESCAPED_SLASHES ), time() ) );
	}

	public function delete_site( $id ) {
		$this->pdo->prepare( "DELETE FROM {$this->t['sites']} WHERE id = ?" )->execute( array( $id ) );
	}

	public function get( $name, $default = null ) {
		$q = $this->pdo->prepare( "SELECT value FROM {$this->t['kv']} WHERE name = ?" );
		$q->execute( array( $name ) );
		$v = $q->fetchColumn();
		return false === $v ? $default : json_decode( $v, true );
	}

	public function set( $name, $value ) {
		$this->pdo->prepare( "REPLACE INTO {$this->t['kv']} (name, value) VALUES (?, ?)" )->execute( array( $name, json_encode( $value, JSON_UNESCAPED_SLASHES ) ) );
	}

	public function log( $message ) {
		$time = time();
		if ( preg_match( '/^(\d{4}-\d\d-\d\d \d\d:\d\d:\d\d)  (.*)$/s', $message, $m ) ) {
			$time    = strtotime( $m[1] );
			$message = $m[2];
		}
		$this->pdo->prepare( "INSERT INTO {$this->t['log']} (logged, message) VALUES (?, ?)" )->execute( array( $time, $message ) );
		if ( 0 === mt_rand( 0, 99 ) ) {
			// Keep the newest 10,000 lines.
			$max = (int) $this->pdo->query( "SELECT MAX(id) FROM {$this->t['log']}" )->fetchColumn();
			$this->pdo->prepare( "DELETE FROM {$this->t['log']} WHERE id <= ?" )->execute( array( $max - 10000 ) );
		}
	}

	public function log_tail( $n ) {
		$q = $this->pdo->prepare( "SELECT logged, message FROM {$this->t['log']} ORDER BY id DESC LIMIT " . (int) $n );
		$q->execute();
		$out = array();
		foreach ( $q as $row ) {
			$out[] = date( 'Y-m-d H:i:s', (int) $row['logged'] ) . '  ' . $row['message'];
		}
		return array_reverse( $out );
	}
}

/** Make a folder (if needed) and block web access to it. */
function cpm_protect_dir( $dir ) {
	if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0750, true ) ) {
		throw new RuntimeException( 'Could not create the folder ' . $dir . '.' );
	}
	if ( ! is_file( $dir . '/.htaccess' ) ) {
		@file_put_contents( $dir . '/.htaccess', "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
	}
	if ( ! is_file( $dir . '/index.php' ) ) {
		@file_put_contents( $dir . '/index.php', "<?php // Silence is golden.\n" );
	}
}
