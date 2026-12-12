=== Classic Command Agent ===
Contributors: dannycarlton
Tags: classicpress, security, updates, multisite management
Requires PHP: 7.4
Stable tag: 1.3.1
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connects a WordPress or ClassicPress site to Classic Command so the manager can convert it to ClassicPress and lock its core files.

== Description ==

Some hosts (and some host-installed plugins) see ClassicPress as an old copy of WordPress and "update" it back to WordPress. This agent stops that.

Once the site is added to Classic Command, the manager can:

* convert the site from WordPress to ClassicPress, with a database and core backup first;
* lock the site: background updates off, dashboard file changes off, core files read-only, and a must-use plugin that refuses any core update package;
* update plugins one at a time while the site stays locked, with a backup first and updates that need a newer WordPress held back;
* update themes the same way, showing which theme is active, which is its parent and which are child themes, and putting the old version back if an update would turn the theme in use into a block theme (ClassicPress can't display those);
* unlock it for a few hours so you can update plugins and themes, after which it locks itself again;
* update this agent itself, checking the new files first and putting the old agent back if the new one doesn't answer;
* show a log of every blocked core-update attempt, including which plugin or theme made it;
* block plugins the host keeps installing (such as imunify-security): they never load, and are moved into quarantine whenever they reappear.

Core updates only ever happen from Classic Command.

Classic Command (formerly ClassicPress Manager) is an independent project. It is not made, endorsed or supported by ClassicPress or the ClassicPress team.

== Installation ==

1. Upload the plugin and activate it (before the site is locked, while the dashboard can still install plugins).
2. Go to Tools > Classic Command and copy the connection key.
3. In Classic Command, click Add site and paste the key.

== Files it creates ==

* wp-content/mu-plugins/cp-guard-agent-guard.php: the guard.
* wp-content/cpga-data/: the key, lock state, guard log and the last 3 backups. Every file in it starts with an exit line and the folder carries a deny-all .htaccess.
* A small block in wp-config.php between "BEGIN ClassicPress Guard" and "END ClassicPress Guard".

== Changelog ==

= 1.3.1 =
* Renamed from ClassicPress Guard Agent to Classic Command Agent, to match the manager's new name. Only names shown on screen changed: the plugin folder, its files, its settings and the wp-config.php block markers stay the same, so updating keeps the site connected and locked.
* The dashboard menu entry is now Tools > Classic Command (was Tools > ClassicPress Guard).

= 1.3.0 =
* Theme updates from ClassicPress Manager: lists installed themes (including ones WordPress calls broken, such as a block-theme parent of the active child theme) with any update and whether it fits the site, backs the theme up to wp-content/cpga-data/theme-backups (3 per theme), updates it with WordPress's own updater while the site stays locked, and puts the backup back if the update fails or turns the theme in use into a block theme.
* The Themes screen explains why theme updates and the Add New Theme button are hidden while the site is locked.
* Removes themes the site doesn't use, from ClassicPress Manager: one at a time or all unused at once. Never the active theme, its parent, or a parent whose child theme stays; each removed theme is moved to wp-content/cpga-data/theme-backups (3 per theme), not deleted. Refused on multisite networks.
* Reports what it can do (features) in its status, so ClassicPress Manager can tell which agents handle themes and rollback.
* Rolls back a conversion or ClassicPress update: restore_core puts the old core files from the install's backup back into the site (undoing every move if any fails), sets the database version back, and makes core read-only again if it was. ClassicPress Manager uses it when a conversion leaves a working site unable to load. Each install's backup now has an info.json with what the rollback needs.
* Self-update leaves unchanged files alone and, where Windows won't rename over an open file, writes the file in place, so updating the agent no longer fails on worker.php on Windows servers.

= 1.2.0 =
* Updates itself from ClassicPress Manager: the new files are checked for PHP errors before anything changes, the current agent is backed up to wp-content/cpga-data/agent-backups (last 3 kept), and the new agent must answer a signed status request before the update counts; otherwise the old agent goes back at once. Agents before this version must be updated by hand once.
* The Plugins screen explains why updates and the Add New Plugin button are hidden while the site is locked, and how to add a plugin anyway.
* Plugin updates from ClassicPress Manager: lists available updates (holding back any that need a newer WordPress or PHP than the site has), backs up the plugin, updates it with WordPress's own updater while the site stays locked, and can put the backup back. Backups go in wp-content/cpga-data/plugin-backups (3 per plugin).
* Reports each step of a ClassicPress install while it runs (download size, table-by-table backup, core swap), so ClassicPress Manager can show it live. Stored in wp-content/cpga-data/progress.php.

= 1.1.0 =
* Blocked plugins: never loaded, quarantined when they reappear.

= 1.0.0 =
* First release.
