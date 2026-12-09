=== ClassicPress Guard Agent ===
Contributors: dannycarlton
Tags: classicpress, security, updates, multisite management
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connects a WordPress or ClassicPress site to ClassicPress Manager so the manager can convert it to ClassicPress and lock its core files.

== Description ==

Some hosts (and some host-installed plugins) see ClassicPress as an old copy of WordPress and "update" it back to WordPress. This agent stops that.

Once the site is added to ClassicPress Manager, the manager can:

* convert the site from WordPress to ClassicPress, with a database and core backup first;
* lock the site: background updates off, dashboard file changes off, core files read-only, and a must-use plugin that refuses any core update package;
* unlock it for a few hours so you can update plugins and themes, after which it locks itself again;
* show a log of every blocked core-update attempt, including which plugin or theme made it;
* block plugins the host keeps installing (such as imunify-security): they never load, and are moved into quarantine whenever they reappear.

Core updates only ever happen from ClassicPress Manager.

== Installation ==

1. Upload the plugin and activate it (before the site is locked, while the dashboard can still install plugins).
2. Go to Tools > ClassicPress Guard and copy the connection key.
3. In ClassicPress Manager, click Add site and paste the key.

== Files it creates ==

* wp-content/mu-plugins/cp-guard-agent-guard.php: the guard.
* wp-content/cpga-data/: the key, lock state, guard log and the last 3 backups. Every file in it starts with an exit line and the folder carries a deny-all .htaccess.
* A small block in wp-config.php between "BEGIN ClassicPress Guard" and "END ClassicPress Guard".

== Changelog ==

= 1.1.0 =
* Blocked plugins: never loaded, quarantined when they reappear.

= 1.0.0 =
* First release.
