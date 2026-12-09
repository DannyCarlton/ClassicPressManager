# ClassicPress Manager

One page to watch and control every WordPress and ClassicPress site you run, built for one problem: **hosts and host-installed plugins "updating" ClassicPress sites back to WordPress.**

ClassicPress reports itself as an old WordPress version (ClassicPress 2.7.4 says it is WordPress 6.2.14). Auto-updaters such as Softaculous, Installatron, host security plugins and anything that calls WordPress's core updater see an outdated WordPress and replace it with the latest WordPress. ClassicPress Manager converts those sites back and locks them so core files change only when you say so.

It has two parts:

| Part | Runs on | Does |
|---|---|---|
| **ClassicPress Manager** (this folder) | Your own computer or any PHP web server you control | Shows every site, fetches the latest ClassicPress release, sends commands |
| **ClassicPress Guard Agent** (`agent/cp-guard-agent`) | Each WordPress / ClassicPress site, as a plugin | Converts, locks, unlocks, logs every core-update attempt |

The manager always starts the conversation, so it can sit on a home or office network that the sites can't reach.

## What a conversion does

1. The agent downloads the ClassicPress release straight from GitHub (it refuses any address that isn't a ClassicPress release).
2. It backs up the site's database tables and `wp-config.php` into `wp-content/cpga-data/backups/<date-time>/`.
3. It moves the old `wp-admin`, `wp-includes` and root core files into that backup and copies ClassicPress in. `wp-config.php`, `.htaccess` and `wp-content` are not touched. If any step fails, the old core is put back.
4. The manager loads the site's `wp-admin/upgrade.php` to bring the database to ClassicPress's version (it waits and retries once if the host's PHP cache still serves the old files), and checks the result.
5. The site is locked.

The agent keeps the 3 newest backups.

## What the lock does

* **wp-config.php**: a marked block sets `AUTOMATIC_UPDATER_DISABLED`, `WP_AUTO_UPDATE_CORE` false and `DISALLOW_FILE_MODS`. Hand-written copies of those settings are folded into the block.
* **Guard plugin** (`wp-content/mu-plugins/cp-guard-agent-guard.php`): turns off all background updates and refuses every core update package, however the update was started (dashboard, wp-cron, a plugin calling the core updater directly, WP-CLI). Each attempt is logged with the plugin or theme that made it, the request and the IP address.
* **Read-only core**: `wp-admin`, `wp-includes` and the root core files are set to read-only, so anything running as the site's own user can't overwrite them.

**Unlock** (1–72 hours) allows plugin and theme updates from the site's dashboard. Core stays blocked. The site re-locks itself when the time runs out, and the scheduled check re-locks it too.

**Limits.** The lock can't stop something running as root (a server-level tool run by the host), and file permissions can't stop a whole folder from being renamed. The scheduled check catches both: it alerts you, and one click converts the site back.

## Blocked plugins

Some hosts install their own WordPress plugin on every site (Imunify360's `imunify-security`, for example) and put it back when it's removed. Plugins on the **Protection settings** list (`imunify-security` by default):

* never load on any site with the agent, even if the host reinstalls and reactivates them;
* are moved into `wp-content/cpga-data/quarantine/` on the next page load after they reappear (the 3 newest copies are kept);
* raise an alert in the manager each time that happens.

Blocking the plugin doesn't switch off the host's server-side scanning.

## Auto-convert back

A tool running as root on the server can still replace core files; nothing inside the site can stop that. With **Auto-convert back** on (Protection settings), the scheduled check converts any locked site it finds turned into WordPress back to ClassicPress right away (backup first, at most one try per site per hour) and reports what it did. Without it, you get an alert and a **Convert** button.

## Requirements

* **Manager:** PHP 7.4+ with curl (and zip, to build the agent download). Storage is your choice at setup: plain files (nothing extra), SQLite (`pdo_sqlite`) or MariaDB/MySQL (`pdo_mysql`). Apache with `.htaccess` support is recommended.
* **Sites:** WordPress or ClassicPress, PHP 7.4+ with mysqli and zip, and curl or `allow_url_fopen`.

## Install the manager

1. Put this folder in a web folder on the machine that will run it, for example `git clone https://github.com/DannyCarlton/ClassicPressManager.git`.
2. Open the folder in a browser. The setup screen asks:
   * **Where to keep data:**
     * **Files**: no database; fine for a few dozen sites.
     * **SQLite**: one database file, nothing to set up.
     * **MariaDB or MySQL**: create an empty database and user first; the manager creates its three tables (`cpm_sites`, `cpm_values`, `cpm_log` by default).
   * **Data folder**: holds the agent download and, for Files or SQLite, the data. A folder outside the web root is safest.
   * **Manager password** and **time zone**.

   Setup tests the storage, then writes `config.php`. If the folder isn't writable it shows the text to paste into `config.php` yourself. If data files from an earlier setup are in the data folder, setup offers to copy them into SQLite or MariaDB/MySQL.
3. On Windows (XAMPP), PHP often can't check HTTPS certificates. Download `cacert.pem` from <https://curl.se/docs/caextract.html> and set `ca_bundle` in `config.php` to its full path.

To change the password or storage later, rename `config.php` and open the manager again. Stored data is kept, and setup can copy file data into a database.

## Add a site

1. In the manager, click **Download agent plugin**.
2. On the site: **Plugins > Add New > Upload Plugin**, upload `cp-guard-agent.zip`, activate.
3. On the site: **Tools > ClassicPress Guard**, click **Copy key**.
4. In the manager: **Add a site**, paste the key, **Add site**.

Install the agent while the site's dashboard can still install plugins. If `DISALLOW_FILE_MODS` is already set, upload the `cp-guard-agent` folder to `wp-content/plugins/` by FTP or the host's file manager instead.

## Scheduled check

`check.php` checks every site, re-locks any managed site whose lock is broken or whose unlock ran out, and prints alerts (nothing when all is well). With `alert_email` set it also emails them.

* **Windows Task Scheduler:** program `C:\xampp\php\php.exe`, argument `"<path to>\ClassicPressManager\check.php"`, every 15 minutes.
* **Linux cron:** `*/15 * * * * php /path/to/ClassicPressManager/check.php`

## Restoring from a backup by hand

Each backup folder holds `core/` (the core files that were replaced), `database.sql.gz` (every table with the site's prefix) and `wp-config.php`.

1. Unlock the site in the manager.
2. Move `wp-admin`, `wp-includes` and the root core files aside, and move the ones from `core/` into the site root.
3. Import `database.sql.gz` with phpMyAdmin or `mysql`.
4. Lock the site again.

## Security

* Every command is signed with HMAC-SHA256 using a 256-bit key made on the site, carries a timestamp (5-minute window) and a one-time nonce. The agent's replies are signed too.
* The agent only downloads ClassicPress releases, so even a signed request can't make it install WordPress or anything else.
* Keys are stored in `wp-content/cpga-data/key.php` on the site and in the manager's data folder. Both locations deny web access, and each file starts with an exit line. A new key can be made from **Tools > ClassicPress Guard** at any time.
* Rejected requests are written to the site's guard log and shown in the manager.

## Files the agent adds to a site

* `wp-content/plugins/cp-guard-agent/`: the plugin; `worker.php` is the signed command address.
* `wp-content/mu-plugins/cp-guard-agent-guard.php`: the guard.
* `wp-content/cpga-data/`: key, lock state, guard log, backups.
* The `BEGIN/END ClassicPress Guard` block in `wp-config.php`.

Deleting the plugin from the Plugins screen removes the guard, the wp-config.php block, the read-only setting and the key. Backups and the guard log stay.

## License

GPL-2.0-or-later, like WordPress and ClassicPress. See `LICENSE`.

By Danny Carlton / Carlton Web Development.
