<p align="center"><img src="logo.svg" alt="Classic Command logo: a hand holding a quill" width="120"></p>

# Classic Command

One page to watch and control every WordPress and ClassicPress site you run, built for one problem: **hosts and host-installed plugins "updating" ClassicPress sites back to WordPress.**

ClassicPress reports itself as an old WordPress version (ClassicPress 2.7.4 says it is WordPress 6.2.14). Auto-updaters such as Softaculous, Installatron, host security plugins and anything that calls WordPress's core updater see an outdated WordPress and replace it with the latest WordPress. Classic Command converts those sites back and locks them so core files change only when you say so.

It has two parts:

| Part | Runs on | Does |
|---|---|---|
| **Classic Command** (this folder) | Your own computer or any PHP web server you control | Shows every site, fetches the latest ClassicPress release, sends commands |
| **Classic Command Agent** (`agent/cp-guard-agent`) | Each WordPress / ClassicPress site, as a plugin | Converts, locks, unlocks, logs every core-update attempt |

The manager always starts the conversation, so it can sit on a home or office network that the sites can't reach.

> **Independent project.** Classic Command is not made, endorsed or supported by ClassicPress or the ClassicPress team. Questions and bug reports go to this repository's Issues, not to ClassicPress.

**Formerly ClassicPress Manager.** The project was renamed in December 2026 (version 1.3.4). Internal names keep the original one, so nothing on your sites or in your data changes: the `cpm_` code prefixes, database tables and settings, the agent's `cp-guard-agent` folder and `cpga_` prefixes, the `BEGIN/END ClassicPress Guard` block in `wp-config.php`, and the Docker image `ghcr.io/dannycarlton/classicpressmanager`. A manager on 1.3.3 needs one line added to its `config.php` before it can update; see [Updating from ClassicPress Manager 1.3.3](#updating-from-classicpress-manager-133).

![The manager's Sites page: each site with its ClassicPress version, database state, lock, and plugin and theme updates, and the Versions block in the menu](docs/screenshot.png)

## Arranging the site list

The menu's **Sites** section lists **All sites** (with the total number of alerts) and then each site, with its favicon and a colored dot: red when it's broken or unreachable, amber when it needs attention, aqua when updates are waiting, green when all is well. Click a site in the menu, or its name in the list, to see only that site with all its details; **All sites** goes back to the compact list. The view is part of the page address (`?site=…`), so it can be bookmarked, and the browser's Back button works.

Sites appear in the order you set. Drag a site by the grip (the dots left of its name), or click the small arrows above and below the grip, or focus the grip and use the up and down arrow keys. The order is saved in the manager's storage, so it's the same in every browser and for the scheduled check. Until you move a site, the list is by name; after that, new sites go to the bottom.

**Show** at the top of the list changes only what you see, not the saved order: in your order, by name, or needs attention first (sites that are broken or unreachable, then unprotected sites or sites with alerts, then sites with updates waiting, each group in your order). Each browser remembers its choice.

## What a conversion does

1. The manager loads the site's home page and login page to see whether the site works before anything changes.
2. The agent downloads the ClassicPress release straight from GitHub (it refuses any address that isn't a ClassicPress release).
3. It backs up the site's database tables and `wp-config.php` into `wp-content/cpga-data/backups/<date-time>/`.
4. It moves the old `wp-admin`, `wp-includes` and root core files into that backup and copies ClassicPress in. `wp-config.php`, `.htaccess` and `wp-content` are not touched. If any step fails, the old core is put back.
5. The manager loads the site's `wp-admin/upgrade.php` to bring the database to ClassicPress's version (it waits and retries once if the host's PHP cache still serves the old files), and checks the result.
6. The manager loads the home page and login page again. **If they worked before and don't now** (typically a plugin or theme that only works on WordPress), the agent moves the old core files back and sets the database version back, so the site works again within a minute; the manager names the plugin or theme from the error message and leaves the site as it was. Auto-convert back then leaves that site alone until you click Convert again. If the site already had a problem before, the conversion is kept, since it didn't cause it.
7. Otherwise the site is locked.

The rollback puts back core files only. The database isn't re-imported, because a conversion only changes the database version (or adds to the schema, which older code ignores) and anything written to the site in the meantime would be lost; the full dump stays in the backup. Converting needs an agent that can roll back: on a site with an older agent, click **Update agent** first.

To see the rollback work on a test site, put an empty `cpm-test-marker.txt` in its `wp-includes` folder and `tests/cpm-test-breaks-after-convert.php` in `wp-content/mu-plugins`, then convert (or update ClassicPress). The test plugin breaks the site only once the old `wp-includes` has been swapped out, so the conversion is rolled back. Rename the test plugin to `.off` and convert again: it goes through.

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

**Removing themes.** WordPress only deletes themes one at a time, from each theme's details screen, and not at all while the site is locked. The Themes box has **Remove** on every theme the site doesn't use, and **Remove unused** for all of them at once. The active theme, its parent, and a parent whose child theme stays are never removed; Remove unused also keeps WordPress's default theme (tagged **Fallback**), which WordPress switches to if the active theme ever goes missing. A removed theme is moved into `wp-content/cpga-data/theme-backups` (3 kept per theme), not deleted, and if the site stops loading afterwards the themes go back at once. Multisite networks are left alone, since another site may use the theme.

Theme updates and removal need the current agent; the Themes box says so until **Update agent** has been clicked for that site.

## Site health

The agent answering doesn't mean the site works: the agent doesn't load WordPress, so a plugin or theme can stop every page with a PHP error while the site still looks fine to the manager. Every Check (and the scheduled check) therefore also loads the home page and the login page. A PHP error, a server error, or a blank home page marks the site **not working**, raises one alert (emailed by the scheduled check), and names the plugin or theme when the error message gives its path. Converting a site to ClassicPress ends with the same check, so a plugin that only works on WordPress shows up right away instead of after the next visitor complains.

To see it work, copy `tests/cpm-test-language-attributes.php` into a test site's `wp-content/mu-plugins` and click **Check**; rename it to `.off` and click **Check** again. It breaks a ClassicPress site the same way the OG plugin did: it hooks `language_attributes` for two arguments, and ClassicPress 2 passes one.

## Blocked plugins

Some hosts install their own WordPress plugin on every site (Imunify360's `imunify-security`, for example) and put it back when it's removed. Plugins on the **Protection settings** list (`imunify-security` by default):

* never load on any site with the agent, even if the host reinstalls and reactivates them;
* are moved into `wp-content/cpga-data/quarantine/` on the next page load after they reappear (the 3 newest copies are kept);
* raise an alert in the manager each time that happens.

Blocking the plugin doesn't switch off the host's server-side scanning.

## Auto-convert back

A tool running as root on the server can still replace core files; nothing inside the site can stop that. With **Auto-convert back** on (Protection settings), the scheduled check converts any locked site it finds turned into WordPress back to ClassicPress right away (backup first, at most one try per site per hour) and reports what it did. Without it, you get an alert and a **Convert** button.

## Where to run the manager

The manager only ever starts connections to your sites, so it can run on a computer at home or in an office, or on a public web server. The manager's **Where this manager runs** page works out which one it's on (override with `'network'` in `config.php`, or `CPM_NETWORK` in Docker) and lists what that means.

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

1. Put this folder in a web folder on the machine that will run it, for example `git clone https://github.com/DannyCarlton/ClassicCommand.git`.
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

## Running in Docker

> **Tested on Intel/AMD (amd64) Linux.** The image has been run end to end there (setup, adding and updating sites, the lock, the scheduled check, data kept across restarts, and building from source). The ARM image hasn't been run yet, nor MariaDB/MySQL or Files storage inside the container. Report problems on GitHub Issues.

The manager also comes as a Docker image: PHP 8.3 with Apache and every extension it needs, the scheduled check built in, and settings kept in a volume.

```
docker compose up -d
```

with the `docker-compose.yml` from this repository (it's short; copy it anywhere). Then open http://localhost:8080/ and run setup. Setup's **Data folder** is fixed to `/var/www/html/data`: that's the volume, and setup's `config.php` goes into it too. SQLite or Files storage needs nothing else; for MariaDB/MySQL, point setup at your database server.

Set `CPM_NETWORK` in the compose file to `"local"` (a computer at home or in an office) or `"public"` (a server on the internet). Inside a container the manager can't see where the computer running Docker is, so the **Where this manager runs** page asks until this is set.

* **Updating:** `docker compose pull`, then `docker compose up -d`. The menu still says when a new release is out, but the **Update** button is replaced by a note, since files changed inside a container are lost when it's recreated. Your settings and sites stay in the volume.
* **Scheduled check:** runs every 15 minutes inside the container (`CPM_CHECK_MINUTES` in the compose file; `0` turns it off). Its alerts show on the page and in `docker compose logs`, which also gets one line per run when there are none (for example `3 sites checked, no alerts.`), so you can see the check is alive. The container's own health check is left out of the access log. Email alerts (`alert_email`) don't work in the container yet: PHP's mail() has no mail program to hand messages to there.
* **Who can reach it:** the compose file publishes port 8080 to this computer only. To use it from other computers on your network, change `"127.0.0.1:8080:80"` to `"8080:80"`. On a public server, put an HTTPS reverse proxy (Caddy, Traefik, nginx) in front, set `CPM_BEHIND_PROXY` to `"1"`, and don't publish the port to the internet: this page holds the keys to every site.
* **Editing `config.php`:** it's in the volume. Copy it out with `docker compose cp manager:/var/www/html/data/config.php .`, edit it, and copy it back with `docker compose cp config.php manager:/var/www/html/data/config.php`.
* **Inside the image:** the manager's files belong to root and only the data folder is writable by the web server. `apache2` serves it as `www-data`.

**What's in the image.** Each image is built from a signed release: the build downloads `classiccommand-X.zip` (`classicpressmanager-X.zip` up to 1.3.4) and its `.sig` from this repository's release page and stops unless the signature matches `lib/release-key.php`, the same check the manager makes before updating itself. Images are published to `ghcr.io/dannycarlton/classicpressmanager` (the project's first name, kept so existing setups keep updating) for each release (tags `X.Y.Z` and `latest`), for Intel/AMD and ARM (Raspberry Pi 4/5, Apple silicon) computers.

To build it yourself instead: `docker build -t classiccommand .` (the release matching `CPM_VERSION`), `--build-arg CPM_VERSION=1.3.2` for another release, or `--build-arg CPM_VERSION=local` to use this folder's files as they are (unsigned; for testing). Releases before 1.3.2 can't be built into an image.

## Add a site

1. In the manager, click **Download agent plugin**.
2. On the site: **Plugins > Add New > Upload Plugin**, upload `cp-guard-agent.zip`, activate.
3. On the site: **Tools > Classic Command**, click **Copy key**.
4. In the manager: **Add a site**, paste the key, **Add site**.

Install the agent while the site's dashboard can still install plugins. If `DISALLOW_FILE_MODS` is already set, upload the `cp-guard-agent` folder to `wp-content/plugins/` by FTP or the host's file manager instead.

### One manager per site

Connect each site to one manager only. Nothing stops you pasting the same key into a second manager, and it will connect, but the two managers then work against each other:

* **Blocked plugins flip back and forth.** At every check, each manager sets the site's blocked-plugin list to its own **Protection settings**. If the two lists differ, the site's list changes at every check.
* **Agent updates follow the newest manager.** Once one manager installs a newer agent, the older manager stops offering agent updates for that site until it's updated too (it won't put an older agent back). Managers before 1.3.3 don't have this check and will offer the downgrade.
* **Both act on their own.** Each manager re-locks, converts back and updates on its own schedule, and each has its own log, so neither shows everything that happened to the site.
* **Revoking one means revoking all.** A site has one key. Taking it away from one manager (**Create a new key** on the site) cuts off every manager, and the others need the new key pasted in again.

To move a site to another manager, add it to the new one, then click **Remove from manager** for it in the old one.

## Updating the manager

Every manager checks this repository's GitHub Releases (at most once an hour as pages load, and right away whenever you click **Check for updates** in the menu). The menu's **Versions** block shows the latest ClassicPress release and this manager's version; when a newer manager release is out it shows **Update to X** (and a dot on the icon when the menu is collapsed), and the scheduled check emails you once about it. Nothing installs by itself.

Clicking it:

1. Downloads the release's `classiccommand-X.zip` and `.zip.sig` (`classicpressmanager-X.zip` up to 1.3.4), only from this repository's release page.
2. Checks the signature against the release key in `lib/release-key.php` of the version you have. A release can only come from whoever holds the matching private key, so even someone who took over the GitHub account couldn't push code to your manager, or through it to your sites.
3. Refuses anything that isn't newer, contains `config.php` or data files, or has a PHP syntax error.
4. Backs up every file it replaces to `<data folder>/manager-backups/` (3 kept), installs, then loads the new version. If it doesn't load, the old files go back at once.
5. Never touches `config.php` or the data folder. The agent folder is replaced as a whole, so afterwards each site's row offers **Update agent** if the agent changed.

A manager that's a git checkout updates with `git pull` instead, and says so. Self-update also needs PHP's sodium, zip and tokenizer extensions, and a manager folder PHP can write to; the page says which is missing.

### Updating from ClassicPress Manager 1.3.3

A 1.3.3 manager only downloads release files from the old repository address, `DannyCarlton/ClassicPressManager`. GitHub now gives the files the new address, so 1.3.3 refuses them ("The release files aren't on DannyCarlton/ClassicPressManager's release page"). Add this line to its `config.php`, inside the `array(`, next to the other settings:

```
'update_repo' => 'DannyCarlton/ClassicCommand',
```

Then click **Check for updates** and **Update to 1.3.4** as usual. From 1.3.4 on the manager uses the new address by itself, and the line can stay or go. A git checkout needs nothing: GitHub forwards `git pull` from the old address (`git remote set-url origin https://github.com/DannyCarlton/ClassicCommand.git` makes it direct). Docker setups need nothing either: the image name didn't change.

The folder the manager sits in can keep its old name. To rename it (for example to `ClassicCommand`), move the folder, change the path in your scheduled check, and if `config.php` lists a `data_dir` or `sqlite_file` inside the old folder, change those paths too.

### Publishing a release (maintainer)

Once, on the computer you release from:

```
php tools/release.php keygen
```

This writes the private key to `.cpm-release.key` in your user folder, and the public key to `lib/release-key.php`. Commit `lib/release-key.php`. Keep the private key off GitHub and out of any shared or synced folder, and keep a private backup: without it you can't sign releases, and managers would have to be updated by hand once with a new key.

For each release:

1. Set the version in `lib/functions.php` (`CPM_VERSION`), and if the agent changed, in the agent (`CPGA_Core::VERSION`, the plugin header, `readme.txt`). Commit.
2. `php tools/release.php build` writes `dist/classiccommand-X.zip` and `.zip.sig`. (Version 1.3.4 is built as `classicpressmanager-1.3.4.zip` with a `ClassicPressManager` folder inside, the only names a 1.3.3 manager installs; every later version uses the new names, and managers from 1.3.4 on accept both.)
3. On GitHub, create a release tagged `vX` and attach both files (the build prints the `gh release create` command).
4. Publishing the release starts the **Docker image** workflow (`.github/workflows/docker.yml`), which builds the image from the signed zip and pushes it to `ghcr.io`. The first time, make the package public: on GitHub, **Your profile > Packages > classicpressmanager > Package settings > Change visibility > Public**. To rebuild an image: **Actions > Docker image > Run workflow**.

`php tools/release.php verify dist/classiccommand-X.zip` checks a zip against the committed public key.

A fork that publishes its own releases sets `'update_repo'` in `config.php` and ships its own `lib/release-key.php`.

### Testing an update before publishing

A manager that's a git checkout won't update itself, so test on a disposable copy:

```
php tools/release.php test-install
php tools/release.php build --as=1.3.0.1
```

`test-install` copies the manager (no git, no `config.php`, no data) to a folder next to it named after this one plus `-test` (for example `ClassicCommand-test`), with a `config.php` that uses your password, Files storage in its own empty data folder, and `'update_source'` set to this repository's `dist` folder instead of GitHub. Open it at the matching address (for example `…/ClassicCommand-test/`) and log in. `build --as=1.3.0.1` makes a signed test release numbered 1.3.0.1 without changing the repository; the test copy offers **Update to 1.3.0.1**. To test the rollback, `build --as=1.3.0.2 --broken` makes a release whose self-check fails, so the update must put the old version back. `test-install --force` refreshes the copy's files from the repository (its settings and data stay). Don't publish `--as` or `--broken` builds.

## Scheduled check

`check.php` checks every site, re-locks any managed site whose lock is broken or whose unlock ran out, and prints alerts (nothing when all is well, except in Docker, where it prints one line per run). With `alert_email` set it also emails them.

* **Windows Task Scheduler:** program `C:\xampp\php\php.exe`, argument `"<path to>\ClassicCommand\check.php"`, every 15 minutes.
* **Linux cron:** `*/15 * * * * php /path/to/ClassicCommand/check.php`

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
* Keys are stored in `wp-content/cpga-data/key.php` on the site and in the manager's data folder. Both locations deny web access, and each file starts with an exit line. A new key can be made from **Tools > Classic Command** at any time.
* Rejected requests are written to the site's guard log and shown in the manager.

## Files the agent adds to a site

* `wp-content/plugins/cp-guard-agent/`: the plugin; `worker.php` is the signed command address.
* `wp-content/mu-plugins/cp-guard-agent-guard.php`: the guard.
* `wp-content/cpga-data/`: key, lock state, guard log, backups.
* The `BEGIN/END ClassicPress Guard` block in `wp-config.php`.

Deleting the plugin from the Plugins screen removes the guard, the wp-config.php block, the read-only setting and the key. Backups and the guard log stay.

## License

GPL-2.0-or-later, like WordPress and ClassicPress. See `LICENSE`.

The page design is original work under the same license. The logo (`logo.svg`, a hand holding a quill) began as an image made with Google Gemini and was traced to vector for this project. Classic Command is an independent project, not made, endorsed or supported by the ClassicPress team; it uses ClassicPress's brand colors but not the ClassicPress feather or logo, which ClassicPress doesn't allow third parties to use.

By [Danny Carlton](https://dannycarlton.com).

## How it was made

Classic Command was vibe coded: Danny Carlton described what it should do, tested each version on his own sites and decided what went in, and Claude, Anthropic's AI model, wrote the code and documentation through conversation. Every release was run against real ClassicPress and WordPress sites before it was published.
