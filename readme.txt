=== Performant Plugin Rollback ===
Contributors: performantweb
Tags: rollback, plugin update, update log, restore plugin, downgrade
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Keeps a copy of each plugin and theme just before it updates, logs every update, and puts the old copy back in one click.

== Description ==

Performant Plugin Rollback keeps a copy of each plugin and theme just before it updates and logs every update. Tools → Plugin Rollback shows whether copies are being kept (and why not, if they are not) and the newest 200 log entries (updates, restores and changes made outside an update), with a Restore link on the latest update of each item.

The copy is made on your server, so premium and custom plugins work too, with no download. For a free plugin from WordPress.org you can also choose any earlier version the directory lists; it is downloaded from WordPress.org only when you click Confirm. The update log is free.

Use it to undo plugin update mistakes, to see the update history of a site, to revert plugin or theme changes, or when a plugin broke my site.

What it does not do:

* It keeps one copy per item, not a history of copies.
* It does not update WordPress core or translation files.
* It installs an older version from the plugin directory only for a free plugin, and only when you confirm it (see External services).
* It does not do a database rollback.
* It does not work on multisite.
* It keeps no copy of updates made over FTP, a file manager or a deploy (they are logged when you open the screen).
* It does not send email alerts.

== Frequently Asked Questions ==

= Can I use WP-CLI? =

Yes. `wp performant-rollback list [--format=<table|csv|json>]` prints each item that has a copy, and exits 0 (also when there are none). `wp performant-rollback restore <slug> [--type=<plugin|theme>] --yes` restores an item and exits 0; `restore <slug> <slug>... --yes` restores up to 20 items, prints one line each, and exits 0 only if all were restored (otherwise 1, after trying the rest). Without `--yes` it prints the warning, once, that database changes are not undone and exits 1, changing nothing. A refusal, an unknown name, or a name shared by a plugin and a theme (add `--type`) exits 1 with the reason.

= Can I restore several plugins at once? =

Yes. On Tools → Plugin Rollback tick the rows you want and press Restore selected. One page lists the items and shows the warning that database changes are not undone once; Confirm restores each item on its own, so one that cannot be restored is named with its reason and the others still go ahead. Up to 20 items at a time.

= Does it work with premium plugins? =

It depends on how their updater installs the update. Updaters that hand the new version to WordPress's own updater (the usual licence-server pattern) are covered: a copy is kept before each update. Updaters that unzip files over the plugin themselves, and updates made by hand over FTP, are not seen by WordPress, so no copy is kept. When you open Tools → Plugin Rollback, an item whose version changed that way after an update we logged gets a row marked "Changed outside an update".

= What does "Changed outside an update" mean? =

Changed without WordPress's updater (FTP, a file manager, a deploy or the item's own updater), so no copy could be kept. The time is when Plugin Rollback noticed the change.

= Are the copies private on nginx? =

Copies are kept in a folder named `perfrollback-copies-` followed by a random key that is made once per site, so a visitor cannot guess the path. The folder's `.htaccess` only works on Apache, and its `index.php` only stops directory listings. On nginx, add this rule to the server block and reload nginx:

`location ~ /wp-content/perfrollback-copies- { deny all; }`

Tools → Plugin Rollback shows the same rule at the top.

= How do I get help? =

Open Tools → Plugin Rollback, press Copy diagnostics at the bottom, and paste the text into your support request. It holds the WordPress, PHP, database and web server versions, the site's web address (scheme and host only), the filesystem status, the active plugins and theme with their versions, and the newest log rows. It holds no passwords, user names, emails or file paths. The same section is in Tools → Site Health → Info. Nothing is sent anywhere.

= What happens when I deactivate or uninstall it? =

Deactivating stops new copies and log rows, and keeps the copies and the log; restores are available again once you reactivate. Uninstalling (deleting the plugin) removes the update log, the list of pending copies, the key that names the copy folder and the copies. There is no option to keep them, and the Tools → Plugin Rollback screen says so. The copies are deleted when WordPress can write files directly, which is the usual setup. Where it cannot, the log and the key are still removed but the copy folder stays on disk: delete the `wp-content/perfrollback-copies-…` folder by hand.

= Does a restore undo database changes? =

No. A restore puts back the files of the older version only. The confirm page says: `Database changes made by the newer version are not undone.` If the newer version changed its data when it updated, the older version may not work with that data. Make a database backup before you restore if you are not sure.

= Why does it say copies are not being kept? =

Tools → Plugin Rollback gives the reason, with its fix. The messages are shown as the screen prints them. The method in the first is whatever WordPress uses (ftpext in the example). In the second, `<name>` is the copy folder's name: `perfrollback-copies-` followed by a random key.

* `WordPress can't write files directly on this server (it uses ftpext), so copies are not being kept.` Fix: ask your host to let WordPress write files directly, so it does not ask for FTP details.
* `The copy folder <name> can't be written, so copies are not being kept.` Fix: make the wp-content folder writable by the web server, or ask your host.
* `File changes are turned off on this site (DISALLOW_FILE_MODS in wp-config.php), so restores are off.` Fix: remove the DISALLOW_FILE_MODS line from wp-config.php. It also stops updates from the Dashboard, so only remove it if that is what you want.
* `No copy kept: not enough disk space` Fix: free space on the disk that holds wp-content.

= Why did a restore not happen? =

The screen, the REST API and WP-CLI print the reason. A refusal, checked before anything changes, is one sentence, for example `The copy is incomplete: its main file is missing.` or `There is no copy of this item to restore.` If a restore starts and a step fails, the reason starts `The restore did not happen:` and ends `Your current version is unchanged.` In both cases nothing was changed, so you can fix the reason and try again.

= Why does a row say Nothing to restore? =

The row shows `Nothing to restore` and no Restore button when the installed version is already the same as the copy's version. The update failed, so there is no older version to put back. The confirm page and WP-CLI say it in words: `Nothing to restore: this version is already installed.`

= Does it work on multisite? =

No. The plugin says: `Performant Plugin Rollback does not support multisite yet.` Plugin and theme files are shared by every site in a network, so a restore on one site would change them all. On a network, the plugin stops and says so instead of failing.

= Does it contact any other site? =

No. It sends no data and has no telemetry, opt-in or not. The only outside requests are the ones you start when you roll a WordPress.org plugin back to an earlier version: WordPress asks WordPress.org for the plugin's version list, then downloads the version you confirm from downloads.wordpress.org. The Copy diagnostics block is only copied by you, when you paste it into a support request.

== External services ==

Rolling a plugin back to an earlier WordPress.org version (Tools → Plugin Rollback, "Roll back to an earlier WordPress.org version") contacts WordPress.org, and only when you ask. "Show earlier versions" asks api.wordpress.org for the plugin's version list through WordPress's own plugins API, sending the plugin's slug. Confirm downloads that version's zip from downloads.wordpress.org. Nothing else is sent and nothing is requested at any other time. WordPress.org terms: https://wordpress.org/about/privacy/

== Changelog ==

= 0.1.0 =
* Copies are kept before updates, every update is logged, and Tools → Plugin Rollback shows the log.
* Roll a WordPress.org plugin back to any earlier version it lists (downloaded only when you confirm).
* WP-CLI: `wp performant-rollback list` and `restore`, with exit codes.
* Restore a plugin or theme from its copy, after a confirm page that warns that database changes are not undone.
* Uninstall removes the copies and the log; the screen says so beforehand.
* REST: `GET /log` and `POST /restore` under `performant-plugin-rollback/v1`, with the capability for the type, the REST nonce and an explicit confirm.
* Copy diagnostics: a plain-text block on the screen and in Site Health → Info, to paste when asking for help.
* Copy folder name carries a random key kept per site; on nginx, add the deny rule from the FAQ.
* Readme: what it does not do, and the exact messages explained.
* Tick several rows and press Restore selected to restore them with one warning and one Confirm; each item gets its own result.
* Changes made outside an update (FTP, a deploy) are logged when you open the screen or run `wp performant-rollback list`.
* WP-CLI: `wp performant-rollback restore a b --yes` restores several items, with one line each and exit codes.
* REST: `POST /restore-many` restores 1 to 20 items with one confirm and a result per item, under `performant-plugin-rollback/v1`.
* Release build: SECURITY.md is no longer in the plugin zip.
