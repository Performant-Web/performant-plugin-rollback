# Rolling back Performant Plugin Rollback

This page is for site owners and developers who need to take this plugin off a site, or go back to an earlier version of it. Each statement is checked against `uninstall.php`, `src/Lifecycle.php`, `src/CopyStore.php`, `src/UpdateLog.php`, `src/UpdateWatcher.php` and `src/Restorer.php`.

## Going back to a previous version of the plugin

Version 0.1.0 is the first release, so there is no earlier zip yet. The steps for a later release are:

1. **Deactivate** the plugin (Plugins screen). This keeps the copies and the update log.
2. Download the previous version's zip from the release page.
3. Upload it over the current plugin (Plugins → Add New → Upload Plugin → replace the current one), then **activate** it.

**Do not delete the plugin first.** Deleting it runs uninstall, which removes every copy and the update log (see below). The plugin never copies itself when it updates, so updating or replacing it does not add a copy of its own files.

## What the plugin stores in the database

| Name | Kind | Holds | Removed on uninstall |
| --- | --- | --- | --- |
| `perfrollback_log` | option, not autoloaded | the newest 200 log rows | yes |
| `perfrollback_pending` | option, not autoloaded | copy records waiting for an update to finish | yes |
| `perfrollback_store_key` | option, not autoloaded | the random key in the copy folder's name | yes |

It creates no tables, no user or post meta, no transients and no scheduled (cron) events. It stores no user names, emails or other personal data: log rows record the item, the versions, the time and whether the update was automatic or manual.

## What the plugin stores on disk

- **The copy folder:** `wp-content/perfrollback-copies-<random key>/`, with `plugins/` and `themes/` inside it, one subfolder per copied plugin or theme, and guard files (`index.php`, `.htaccess`) that stop direct web access. It is created when the plugin is activated.
- **Work folders during a restore:** `.perfrollback-new-*` and `.perfrollback-old-*` beside the plugins and themes folders. A restore removes them when it finishes. One is left only if the restore stopped partway, and uninstall removes it.
- Nothing else is written to disk, and the plugin never changes a plugin or theme folder except during a restore you confirmed.

## What deactivating does

- Stops new copies and new log rows.
- Makes the restore buttons, the WP-CLI restore command and the restore REST route unavailable, because the plugin does not load while inactive.
- Keeps the copy folder, the update log and every option above. Restores are available again when you reactivate.
- Has nothing to unschedule: the plugin has no cron events.

## What uninstalling does

Uninstall (deleting the plugin) removes:

1. The files, when WordPress can write them directly (the usual setup): the copy folder, with every copy in it, and any `.perfrollback-new-*` or `.perfrollback-old-*` work folders in the plugins and themes folders.
2. The three options: `perfrollback_log`, `perfrollback_pending` and `perfrollback_store_key`.

There is no option to keep the data, and the Tools → Plugin Rollback screen says so before you delete.

**Known gap:** on a server where WordPress needs FTP or SSH details to write files, uninstall still removes the three options but does not delete the copy folder. The folder then stays on disk without its name key, so the plugin cannot find it. Delete `wp-content/perfrollback-copies-*` by hand on such a server. On those servers the plugin does not make new copies anyway (the screen says so).

## Before a restore

A restore puts back the files of the older version only. It does not undo database changes that the newer version made. Take a database backup first if you are not sure the older version will work with the current data.
