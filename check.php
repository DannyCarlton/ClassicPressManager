<?php
/**
 * ClassicPress Manager: scheduled check. Run from the command line, e.g.
 *
 *   Windows Task Scheduler:  C:\xampp\php\php.exe L:\path\to\ClassicPressManager\check.php
 *   Linux cron:              php /path/to/ClassicPressManager/check.php
 *
 * Checks every site, re-locks any managed site whose lock is broken or whose
 * unlock period has ended, prints alerts, and emails them if alert_email is set.
 * Prints nothing when all is well, except in the Docker image (CPM_DOCKER set), where it
 * prints one line per run so docker compose logs shows the check is still running.
 *
 * @package ClassicPressManager
 * @license GPL-2.0-or-later
 */

if ( 'cli' !== PHP_SAPI ) {
	http_response_code( 403 );
	exit( 'Run this from the command line.' );
}

require __DIR__ . '/lib/functions.php';

if ( ! cpm_config( 'configured' ) ) {
	fwrite( STDERR, "ClassicPress Manager isn't set up yet. Open it in a browser first.\n" );
	exit( 1 );
}

$lines = array();
foreach ( cpm_sites() as $id => $site ) {
	try {
		foreach ( cpm_refresh( $id ) as $alert ) {
			$lines[] = $site['label'] . ': ' . $alert;
		}
		$site = cpm_sites()[ $id ];

		// Optional: turn a managed site that became WordPress back into ClassicPress right away.
		if ( ! empty( $site['managed'] ) && 'WordPress' === $site['status']['software'] && cpm_settings()['auto_reconvert'] ) {
			// A conversion that broke the site was rolled back; trying again on a schedule would
			// just break it again every hour. Wait for a Convert click (after the fix).
			if ( ! empty( $site['convert_blocked'] ) ) {
				$lines[] = $site['label'] . ': still WordPress; not converting automatically, because the last conversion broke the site and was rolled back. Reason: ' . $site['convert_blocked']['problem'] . '.';
				continue;
			}
			$last = isset( $site['auto_convert_at'] ) ? (int) $site['auto_convert_at'] : 0;
			if ( time() - $last < 3600 ) {
				$lines[] = $site['label'] . ': still WordPress; an automatic conversion was already tried in the last hour, so waiting.';
				continue;
			}
			$site['auto_convert_at'] = time();
			cpm_save_site( $id, $site );
			cpm_log( $site['label'] . ': turned into WordPress; converting back automatically' );
			try {
				cpm_install( $id );
				$lines[] = $site['label'] . ': had turned into WordPress; converted back to ClassicPress and locked.';
			} catch ( Exception $e ) {
				$lines[] = $site['label'] . ': had turned into WordPress; automatic conversion FAILED: ' . $e->getMessage();
				cpm_log( $site['label'] . ': automatic conversion failed: ' . $e->getMessage() );
			}
			continue;
		}

		$lock = $site['status']['lock'];
		$expired_unlock = 'unlocked' !== $lock['state'] && 'unlocked' === $lock['guard'];
		if ( ! empty( $site['managed'] ) && ( in_array( $lock['state'], array( 'partial', 'none' ), true ) || $expired_unlock ) ) {
			cpm_call( $site, 'lock' );
			cpm_refresh( $id );
			$msg     = $expired_unlock ? 'unlock period ended; locked again.' : 'lock was broken; locked again.';
			$lines[] = $site['label'] . ': ' . $msg;
			cpm_log( $site['label'] . ': ' . $msg . ' (scheduled check)' );
		}
	} catch ( Exception $e ) {
		$s          = cpm_sites()[ $id ];
		$s['error'] = $e->getMessage();
		cpm_save_site( $id, $s );
		$lines[] = $site['label'] . ': could not check: ' . $e->getMessage();
		cpm_log( $site['label'] . ': scheduled check failed: ' . $e->getMessage() );
	}
}

// Tell the owner once about each new release of the manager itself.
try {
	$mrel = cpm_manager_release();
	if ( cpm_manager_update_available( $mrel ) && cpm_store()->get( 'manager_notified' ) !== $mrel['version'] ) {
		$lines[] = 'ClassicPress Manager ' . $mrel['version'] . ' is available (this one is ' . CPM_VERSION . '). Open the manager and click Update manager.';
		cpm_store()->set( 'manager_notified', $mrel['version'] );
	}
} catch ( Exception $e ) {
	// GitHub didn't answer; the next check tries again.
}

cpm_store()->set( 'last_check', array( 'time' => time(), 'sites' => count( cpm_sites() ), 'alerts' => count( $lines ) ) );

if ( $lines ) {
	echo implode( PHP_EOL, $lines ), PHP_EOL;
	cpm_send_alerts( $lines );
} elseif ( getenv( 'CPM_DOCKER' ) ) {
	$count = count( cpm_sites() );
	echo $count, 1 === $count ? ' site' : ' sites', ' checked, no alerts.', PHP_EOL;
} 
