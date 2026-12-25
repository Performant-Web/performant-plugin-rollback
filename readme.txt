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

== Changelog ==

= 0.1.0 =
* Copies are kept before updates, every update is logged, and Tools → Plugin Rollback shows the log.
* Restore a plugin or theme from its copy, after a confirm page that warns that database changes are not undone.
