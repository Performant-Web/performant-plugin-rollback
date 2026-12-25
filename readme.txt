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
* Copy diagnostics: a plain-text block on the screen and in Site Health → Info, to paste when asking for help.
