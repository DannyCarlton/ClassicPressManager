<p align="center"><img src="logo.svg" alt="ClassicPress Manager logo: a hand holding a quill" width="120"></p>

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

While it runs, a window on the manager page shows each step as it happens: the manager's own steps, and (with agent 1.2.0 or later) the site's steps inside them, such as megabytes downloaded and which database table is being backed up. Older agents send their steps when they finish.

## What the lock does

* **wp-config.php**: a marked block sets `AUTOMATIC_UPDATER_DISABLED`, `WP_AUTO_UPDATE_CORE` false and `DISALLOW_FILE_MODS`. Hand-written copies of those settings are folded into the block.
* **Guard plugin** (`wp-content/mu-plugins/cp-guard-agent-guard.php`): turns off all background updates and refuses every core update package, however the update was started (dashboard, wp-cron, a plugin calling the core updater directly, WP-CLI). Each attempt is logged with the plugin or theme that made it, the request and the IP address.
* **Read-only core**: `wp-admin`, `wp-includes` and the root core files are set to read-only, so anything running as the site's own user can't overwrite them.

Point at a site's **Locked** badge to see each layer and whether it's in place.

**Unlock** (1–72 hours) allows plugin and theme updates from the site's dashboard. Core stays blocked. The site re-locks itself when the time runs out, and the scheduled check re-locks it too.

**Limits.** The lock can't stop something running as root (a server-level tool run by the host), and file permissions can't stop a whole folder from being renamed. The scheduled check catches both: it alerts you, and one click converts the site back.

## Plugin and theme updates

While a site is locked, WordPress hides every plugin and theme update. Each site's row in the manager has a **Plugins** box and a **Themes** box instead:

* **Check plugin updates** / **Check theme updates** asks the site's WordPress for available updates. An update that needs a newer WordPress than ClassicPress reports (or a newer PHP than the server has) is held back and says why.
* **Update** (one item) or **Update all** (one at a time) backs the plugin or theme up into `wp-content/cpga-data/plugin-backups` or `theme-backups` (3 kept per item), runs WordPress's own updater while the site stays locked, then loads the home page. If the update fails, the page shows an error, comes back blank, or the site stops answering, the old version goes back. **Update all** stops at the first update that breaks the site.
* The Themes box lists every installed theme and labels the **Active** theme, the **Parent of the active theme**, **Child of …** themes, and **Block themes**. ClassicPress can't display block themes, so a theme update that would turn the theme in use into one is reversed. Parent themes are updated before child themes. Themes WordPress calls broken (often a block-theme parent of the active child theme) are listed too; WordPress doesn't check those for updates.
* On the site's own Plugins and Themes screens, a notice explains why updates are hidden and lists the ones available.

Theme updates need the current agent; the Themes box says so until **Update agent** has been clicked for that site.

## Blocked plugins

Some hosts install their own WordPress plugin on every site (Imunify360's `imunify-security`, for example) and put it back when it's removed. Plugins on the **Protection settings** list (`imunify-security` by default):

* never load on any site with the agent, even if the host reinstalls and reactivates them;
* are moved into `wp-content/cpga-data/quarantine/` on the next page load after they reappear (the 3 newest copies are kept);
* raise an alert in the manager each time that happens.

Blocking the plugin doesn't switch off the host's server-side scanning.

## Auto-convert back

A tool running as root on the server can still replace core files; nothing inside the site can stop that. With **Auto-convert back** on (Protection settings), the scheduled check converts any locked site it finds turned into WordPress back to ClassicPress right away (backup first, at most one try per site per hour) and reports what it did. Without it, you get an alert and a **Convert** button.

## Where to run the manager

The manager only ever starts connections to your sites, so it can run on a computer at home or in an office, or on a public web server. The page's **Where this manager runs** panel works out which one it's on (override with `'network'` in `config.php`) and lists what that means.

| | Private network (home/office computer) | Public server |
|---|---|---|
| Managing live sites | Yes: commands go out from here | Yes |
| Exposure | No login page on the internet | The login page guards keys to every site: needs HTTPS, a long password, ideally a second lock (`.htpasswd` or an IP limit) |
| Checks and Auto-convert back | Only while the computer is on and the scheduled check runs | Around the clock |
| How fast problems are found | At the next scheduled check (up to 15 minutes) | Same today; instant agent reports would become possible (not built yet) |
| Access away from home | Needs a VPN or remote desktop | From anywhere |
| Host firewalls | Every command comes from your home address; a host may need to allow it | Commands come from the server's address |
| If the computer fails | Sites stay locked; you re-add each site with a new key unless the data folder or database was backed up | Same, for the server |

Whichever you choose, the lock on each site keeps working when the manager is unreachable. Don't run a public manager on the same hosting account as the sites it manages: anything that reaches that account, including the host's own tools, would reach the manager's keys too.

Possible additions, not built yet: phone push or SMTP email alerts (work from either), self-repair in the agent so a site converts itself back without the manager, instant agent reports and two-factor login (public servers).

## Requirements

* **Manager:** PHP 7.4+ with curl, zip (to build the agent download) and openssl (to read a site's certificate for the **Trust** button). Storage is your choice at setup: plain files (nothing extra), SQLite (`pdo_sqlite`) or MariaDB/MySQL (`pdo_mysql`). Apache with `.htaccess` support is recommended.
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
3. HTTPS certificates need no setup. If PHP can't check certificates by itself (common on Windows with XAMPP), the manager uses the certificate list that comes with it. Local test sites with mkcert or self-signed certificates are trusted with one click: see [HTTPS certificates](#https-certificates).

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

## HTTPS certificates

The manager checks the HTTPS certificate on every call to GitHub and to your sites.

* **Certificates from a public authority** (normal hosting, Let's Encrypt, AutoSSL): nothing to do. The manager tries PHP's own certificate list first, then `lib/cacert.pem` (Mozilla's list, from <https://curl.se/docs/caextract.html>), and remembers which one works. A newer `lib/cacert.pem` comes with each manager release; to refresh it sooner, download <https://curl.se/ca/cacert.pem> over it.
* **Local or self-signed certificates** (mkcert, a home-made certificate authority, a test server): the site's row shows the certificate it presented (who it's issued to and by, the names it covers, its dates and SHA-256 fingerprint) with a **Trust this certificate** button. Compare the fingerprint with the one your browser shows for the site first. Trusting stores that certificate's public key for that site's address only (key pinning); it's listed under the row's **Details**, with **Stop trusting this certificate**.
* **If a trusted certificate's key changes**, the site gets an alert and commands to it stop until you review the new certificate and trust it. Renewing an mkcert certificate usually makes a new key, so expect this after a renewal. If the site has switched to a certificate from a public authority instead, the manager drops the trusted key by itself and carries on.

`ca_bundle` in `config.php` replaces all of this with one certificate list of your choice (for example one that includes your company's own authority). Don't set `verify_ssl` to false: besides your sites, it also turns off the check on the GitHub release lookup, which decides which release the agents install.

## Restoring from a backup by hand

Each backup folder holds `core/` (the core files that were replaced), `database.sql.gz` (every table with the site's prefix) and `wp-config.php`.

1. Unlock the site in the manager.
2. Move `wp-admin`, `wp-includes` and the root core files aside, and move the ones from `core/` into the site root.
3. Import `database.sql.gz` with phpMyAdmin or `mysql`.
4. Lock the site again.

## Security

* Every command is signed with HMAC-SHA256 using a 256-bit key made on the site, carries a timestamp (5-minute window) and a one-time nonce. The agent's replies are signed too.
* The agent only downloads ClassicPress releases, so even a signed request can't make it install WordPress or anything else.
* The signatures are what stop forged or replayed commands, with or without HTTPS. HTTPS keeps each site's status and guard log private and protects the manager's GitHub release lookup.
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

The logo (`logo.svg`, a hand holding a quill) and the page design are original work under the same license. ClassicPress Manager is an independent project, not made by the ClassicPress team; it uses ClassicPress's brand colors but not the ClassicPress feather or logo, which ClassicPress doesn't allow third parties to use.

By Danny Carlton / Carlton Web Development.
