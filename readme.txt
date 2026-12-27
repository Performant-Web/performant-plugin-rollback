=== Performant Plugin Rollback ===
Tags: rollback, plugin update, update log, restore plugin, downgrade
Requires at least: 6.8
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Keeps a copy of each plugin and theme just before it updates, logs every update, and puts the old copy back in one click.

== Description ==

Performant Plugin Rollback keeps a copy of each plugin and theme just before it updates and logs every update. Tools → Plugin Rollback shows whether copies are being kept (and why not, if they are not) and the newest 200 updates, with a Restore link on the latest update of each item.

== Frequently Asked Questions ==

= Can I use WP-CLI? =

Yes. `wp performant-rollback list [--format=<table|csv|json>]` prints each item that has a copy, and exits 0 (also when there are none). `wp performant-rollback restore <slug> [--type=<plugin|theme>] --yes` restores an item and exits 0. Without `--yes` it prints the warning that database changes are not undone and exits 1, changing nothing. A refusal, an unknown name, or a name shared by a plugin and a theme (add `--type`) exits 1 with the reason.

= Does it work with premium plugins? =

It depends on how their updater installs the update. Updaters that hand the new version to WordPress's own updater (the usual licence-server pattern) are covered: a copy is kept before each update. Updaters that unzip files over the plugin themselves, and updates made by hand over FTP, are not seen by WordPress, so no copy is kept. Tools → Plugin Rollback lists an item as "not covered" when its version changed that way after an update we logged.

= Are the copies private on nginx? =

Copies are kept in a folder named `perfrollback-copies-` followed by a random key that is made once per site, so a visitor cannot guess the path. The folder's `.htaccess` only works on Apache, and its `index.php` only stops directory listings. On nginx, add this rule to the server block and reload nginx:

`location ~ /wp-content/perfrollback-copies- { deny all; }`

Tools → Plugin Rollback shows the same rule at the top.

= How do I get help? =

Open Tools → Plugin Rollback, press Copy diagnostics at the bottom, and paste the text into your support request. It holds versions, the filesystem status and the newest log rows, and no passwords, user names, emails or file paths. The same section is in Tools → Site Health → Info. Nothing is sent anywhere.

= What happens when I deactivate or uninstall it? =

Deactivating stops new copies and log rows, and keeps the copies and the log; restores are available again once you reactivate. Uninstalling (deleting the plugin) removes all copies, the update log and the list of pending copies. There is no option to keep them, and the Tools → Plugin Rollback screen says so.

== Changelog ==

= 0.1.0 =
* Copies are kept before updates, every update is logged, and Tools → Plugin Rollback shows the log.
* WP-CLI: `wp performant-rollback list` and `restore`, with exit codes.
* Restore a plugin or theme from its copy, after a confirm page that warns that database changes are not undone.
* Uninstall removes the copies and the log; the screen says so beforehand.
* REST: `GET /log` and `POST /restore` under `performant-plugin-rollback/v1`, with the capability for the type, the REST nonce and an explicit confirm.
* Copy diagnostics: a plain-text block on the screen and in Site Health → Info, to paste when asking for help.
* Copy folder name carries a random key kept per site; on nginx, add the deny rule from the FAQ.
