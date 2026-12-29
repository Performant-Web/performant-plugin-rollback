# SPEC: Performant Plugin Rollback

<!-- This file moves to a public repo. Facts about other plugins only: nothing about the companies behind them, and nothing about our plans. -->

| Field | Value |
| --- | --- |
| Slug | `performant-plugin-rollback` (free on WordPress.org: not confirmed, the plugin URL answered with a redirect to search when checked 2026-12-25; recheck before submission) |
| Status | approved 2026-12-25 |
| Category | site-health-performance |
| Last updated | 2026-12-28 (v0.2 added; readme and docs checked against the code) |
| Minimum versions | WordPress 6.8, PHP 8.0 (factory `research/PRODUCTION_PROFILE.md`) |
| Research | factory `research/performant-update-log.md` (figures of 2026-12-25) |
| Prefix | `perfrollback_` (options, hooks); namespace `Performant\PluginRollback`; REST `performant-plugin-rollback/v1`; CLI `wp performant-rollback` |

## 1. One-liner
Keeps a copy of each plugin and theme just before it updates, logs every update, and puts the old copy back in one click.

## 2. The problem and who has it
A plugin or theme update breaks the site, often during an automatic update at night with nobody watching. The owner needs the old version back in minutes and a record of what changed and when.

| User | Job they hire it for | How they'll judge it |
| --- | --- | --- |
| Site owner | Undo the update that broke the site | One click; the site works; nothing half-restored |
| Agency or freelancer | See what auto-updates changed on a client site overnight | A list: what, when, from which version to which |
| Developer | Restore from a script after a bad deploy | WP-CLI with exit codes |

## 3. Evidence: the pains we fix

Figures and reviews read 2026-12-25 (research). Only the leader's one-star reviews were read (4 in total).

| # | Pain (their words) | Source links | Our answer |
| --- | --- | --- | --- |
| P1 | "Rollback failed, site crashed" | [reviews](https://wordpress.org/support/plugin/wp-rollback/reviews/?filter=1) | Write to a temp folder, then swap; put the old folder back if anything fails (F4, §6.3) |
| P2 | "apparently not working for themes rollback on multisites" | [reviews](https://wordpress.org/support/plugin/wp-rollback/reviews/?filter=1) | Multisite is not supported in v0.1, and the plugin says so instead of failing (§11) |
| P3 | Rollback of premium plugins and themes is in the leader's paid tier (its own description, not a complaint) | [description](https://wordpress.org/plugins/wp-rollback/) | The copy is local, so any plugin or theme on the site can be restored (F1) |
| P4 | Activity logging is in the leader's paid tier (its own description, not a complaint) | [description](https://wordpress.org/plugins/wp-rollback/) | An update log, free (F3) |

Forum threads about "an update broke my site" were not counted (§15.1).

## 4. Competitors and our angle

Figures from the WordPress.org API, 2026-12-25.

| Plugin | Active installs | Last updated | Rating | Does well | Falls short |
| --- | --- | --- | --- | --- | --- |
| [WP Rollback](https://wordpress.org/plugins/wp-rollback/) | 200,000+ | 2026-12-15 | 4.9 (215) | Rolls back plugins and themes | Per its description, premium rollback and activity logging are in its Pro version |
| [WP Downgrade](https://wordpress.org/plugins/wp-downgrade/) | 100,000+ | 2026-10-07 | 4.8 (169) | Not read in detail | Not read in detail |
| [Core Rollback](https://wordpress.org/plugins/core-rollback/) | 20,000+ | 2026-07-30 | 4.7 (16) | Rolls back WordPress itself | Not for plugins or themes |
| [Easy Updates Manager](https://wordpress.org/plugins/stops-core-theme-and-plugin-updates/) | 300,000+ | 2026-12-07 | 4.8 (727) | Controls which updates run | Not read in detail |
| [Simple History](https://wordpress.org/plugins/simple-history/) | 300,000+ | 2026-12-24 | 4.9 (498) | Logs site events | A log only, no restore |

**Our angle in one sentence:** the copy is made on your own server just before the update, so it works for premium and custom plugins too, with no download and no outside request.

**Parity with the closest competitor's free version** (WP Rollback, its WordPress.org page as read in the research of 2026-12-25; not installed):

| Their free version | Ours (v0.1 / later / not doing) | Where |
| --- | --- | --- |
| Roll back a plugin | v0.1, to the version just before the last update | F1, F4 |
| Roll back a theme | v0.1 | F1, F4 |
| Choose any older version from the WordPress.org directory | **v0.3** (F10): a download the owner asks for, from `downloads.wordpress.org` only | §6.1 |
| Roll back premium plugins and themes (their Pro) | v0.1, free | F1 |
| Activity logging (their Pro) | v0.1, free: what, when, from, to | F3 |
| Roll back WordPress core | not doing | §7 |

## 5. Search keywords

| Field | Value |
| --- | --- |
| Head keyword phrase (in the name) | plugin rollback |
| Tags (up to 5) | rollback, plugin update, update log, restore plugin, downgrade |
| Other phrases for the readme | undo plugin update, update history, revert plugin, plugin broke my site |

Chosen from what people type and what the leaders are called (research searches: "plugin rollback", "update history", "downgrade plugin"); search volumes were not measured.

## 6. Must never
1. **Send anything off the site.** The plugin sends no data and makes no telemetry request. The only outside request is a download the owner asked for (F10, **v0.3**), from `downloads.wordpress.org`, of a version the WordPress.org directory lists. Copy, restore, the screen and WP-CLI otherwise make no outside request. (DECISIONS row 136: plugin quality above all else; notifications and external requests are secondary.)
2. **Restore without the warning.** Every restore says first that database changes made by the newer version are not undone, and needs a confirm click.
3. **Leave half a plugin.** A restore writes to a temporary folder, then swaps; if any step fails the current folder is put back untouched and the screen says what failed.
4. **Block or fail an update because of us.** If a copy can't be made (no space, read-only, error), the update goes ahead and the log says "no copy kept" with the reason.
5. **Keep more than one copy per item,** or grow without limit: the log is capped (§9) and copies are removed when their plugin or theme is deleted.
6. **Keep copies where a visitor can read them.** The copy folder refuses direct web access and is never listed by a front-end URL.
7. **Copy or restore itself while it is updating.** Our own folder is never snapshotted or restored.
8. **Fail silently on a filesystem we can't write.** On a read-only or FTP-only filesystem the screen says copies are not being kept and why.
9. **Do anything on a front-end page load** (no query, no file read).

## 7. Scope

All free, no Pro code in v0.1.

| Capability | In v0.1 |
| --- | --- |
| F1 Copy of each plugin and theme folder just before an update (manual, bulk or automatic), any plugin or theme on the site | yes |
| F2 One copy per item; the older copy is removed when a new one is made | yes |
| F3 Update log: item, type, from version, to version, time, automatic or manual, copy kept or not (and why not) | yes |
| F4 Restore in one click, with the database warning, via temp folder and swap | yes |
| F5 Filesystem and space check, shown on the screen | yes |
| F6 WP-CLI: `list`, `restore <slug>` | yes |
| F7 Copy diagnostics (CORE C8) | yes |

**Not doing in v0.1, and why:** more than one copy per item (disk use); WordPress core and translation updates (not plugin or theme files); picking an older version from the directory (a download; planned for v0.3, F10); database rollback (not possible safely); multisite; updates made by hand over FTP or file manager (our hooks never see them); email alerts; restore of several items at once.

### v0.2

Taken from the "Not doing in v0.1" list above: only what fits §6 Must never and needs no outside connection, no new dependency and no new personal data. All free. Nothing in v0.1 above changes.

| Capability | In v0.2 |
| --- | --- |
| F8 **v0.2** Restore several items at once: pick items in the log, one database warning and one Confirm for all, each item restored on its own (§6.3 per item); also `restore a b --yes` in WP-CLI | yes |
| F9 **v0.2** Changes made outside an update (FTP, file manager, a deploy): when our screen or `list` is opened, an item whose installed version differs from its newest log row's "to" version gets a log row marked "changed outside an update" (no copy, since none could be made) | yes |

F8 and F9 ship in the first release, 0.1.0. The Stable tag, header Version and `PERFROLLBACK_VERSION` stay 0.1.0 (`ReadmeTest` checks they agree).

Still not doing after v0.2: the rest of the "Not doing in v0.1" list, except F10 below.

### v0.3

Row 136 (Mike, 2026-12-28): quality above all else, so the one outside request below is allowed. v0.3 does not hold up the first release (0.1.0); nothing in v0.1 or v0.2 changes. Free.

| Capability | In v0.3 |
| --- | --- |
| F10 **v0.3** Roll back to any earlier version the WordPress.org directory lists, for a free plugin from the directory (including one installed or updated before ours). The version list comes from the plugins API (`plugins_api( 'plugin_information' )`, which core already calls), shown only on our screen when the owner opens the picker. After the database warning and Confirm (§6.2), the zip is downloaded from `downloads.wordpress.org` only and checked and unpacked like a core update (core's `Plugin_Upgrader`); the same temporary-folder swap and put-back on failure applies (F4, §6.3), and the "no copy" and read-only rules (§6.4, §6.8) hold. Nothing is requested until the owner clicks. Premium plugins, themes and other sources keep using the local copy only. | yes |

F10 adds no new option and no stored personal data; the request carries what core's own plugin updates carry, nothing of ours. Build issues are filed by the planner once this section merges.

## 8. User flows and acceptance criteria

1. **An update runs** (F1, F2, F3)
   - [ ] Given plugin A at 1.0 is active, when it is updated to 1.1 from the Plugins screen, then a copy of the 1.0 folder exists and the log has one row: A, plugin, 1.0 → 1.1, the time, manual, copy kept.
   - [ ] Given a copy of A at 1.0 exists, when A updates to 1.2, then the copy is now 1.1 and there is no 1.0 copy.
   - [ ] Given a theme, an automatic (cron) update and a bulk update of three plugins, then each gets one copy and one log row, automatic ones marked automatic.
   - [ ] Given a plugin installed for the first time, then no copy is made and nothing is logged.
2. **When a copy can't be made** (F5, §6.4, §6.8)
   - [ ] Given less free disk space than the folder needs (simulated), when the plugin updates, then the update completes, the log row says "no copy kept: not enough disk space", and any older copy of that item is left alone.
   - [ ] Given a filesystem method other than direct (simulated), then no copies are made, updates complete, and the screen's top line says copies are not being kept and why.
   - [ ] Given `DISALLOW_FILE_MODS` is true, then the screen says restores are off, and a restore request is refused.
3. **Restore** (F4)
   - [ ] Given a copy of A at 1.0 and A now at 1.1, when an administrator clicks Restore, then a page shows the database warning and a Confirm button; nothing changes until Confirm.
   - [ ] When Confirm is clicked, then A's folder holds 1.0, its active state is unchanged, the copy is removed, and the log has a restore row (A, 1.1 → 1.0, time).
   - [ ] Given a failure during the swap (simulated: the rename fails), then the 1.1 folder is intact, no temporary folder is left, and the screen says the restore did not happen and why.
   - [ ] Given the copy's version differs from the log (altered or incomplete: main file missing or unreadable), then Restore is refused and says why.
   - [ ] Given the installed version already equals the copy's version (the update failed), then the row shows "nothing to restore" and no button.
4. **Read the log** (F3)
   - [ ] Given 250 updates, then the screen lists the newest 200 and no more are stored.
   - [ ] Given no updates yet, then the empty state says what the plugin will do on the next update.
5. **From a script** (F6)
   - [ ] `wp performant-rollback list` prints each item with a copy; `restore a --yes` restores and exits 0; without `--yes` it prints the database warning and exits 1; a refusal exits 1 with the reason.
6. **Delete and uninstall**
   - [ ] When plugin A is deleted, then its copy is removed; its log rows stay.
   - [ ] On uninstall the copy folder and the log are removed, and the screen says so before then.
7. **Not allowed**
   - [ ] Without `update_plugins` (for a plugin) or `update_themes` (for a theme) there is no restore button and REST answers 403.
8. **Restore several items at once** (F8, **v0.2**)
   - [ ] Given copies of A (plugin, 1.0, now 1.1), B (plugin, 2.0, now 2.1) and T (theme, 3.0, now 3.1), when an administrator ticks the three rows and clicks Restore selected, then one page lists the three items with the database warning once and a Confirm button; nothing changes until Confirm.
   - [ ] When Confirm is clicked, then each folder holds its older version, each active state is unchanged, each copy is removed, and the log has one restore row per item.
   - [ ] Given the swap fails for B (simulated), then A and T are still restored, B's 2.1 folder is intact with no temporary folder, and the result lists A and T as restored and B as failed with the step and reason.
   - [ ] Given one ticked item has a refused copy (§8.3 rules: mismatch, missing main file, same version), then that item is refused with its reason and the others go ahead.
   - [ ] Given the user lacks `update_themes` and ticks a theme, then nothing is restored and REST answers 403; a row without a copy or without the capability has no tick box.
   - [ ] Given more than 20 items, or the same item twice, then the request is refused before anything changes.
   - [ ] Given nothing ticked, then the Restore selected button is disabled.
   - [ ] `wp performant-rollback restore a b --yes` restores both and exits 0; if any item is refused or fails it still tries the rest, prints each result and exits 1; without `--yes` it prints the warning once and exits 1.
9. **Changes made outside an update** (F9, **v0.2**)
   - [ ] Given A's newest log row says "to 1.1" and A's folder is replaced by hand with 1.3, when an administrator opens the screen, then a log row is added: A, plugin, 1.1 → 1.3, the time noticed, "changed outside an update", "no copy kept: change made outside an update", and it has no Restore button.
   - [ ] Given the same screen is opened again, then no second row is added.
   - [ ] Given an item with no log row at all, then nothing is added (there is no earlier version to compare; §15.2).
   - [ ] Given an item that was deleted, then nothing is added and its earlier rows stay.
   - [ ] Given a change that adds 250 rows in total, then the log still holds the newest 200 (§8.4).
   - [ ] Given a user without `edit_others_posts`, then the screen is not available and nothing is written.

## 9. Design
- **Components** (CORE C5, C7, C8 and `Lifecycle` excluded): `UpdateWatcher` (the two upgrader hooks; ignores our own folder), `Copier` (copies a folder through `WP_Filesystem`), `CopyStore` (where copies live, the access guard, one per item), `FilesystemCheck` (method, free space, `DISALLOW_FILE_MODS`), `CopyVerifier` (version and main file match the log), `Restorer` (temp folder, swap, put back on failure), `UpdateLog` (the capped list), `Pruner` (removes an older copy, and copies of deleted items), `Versions` (reads an item's version from its header), `Rest`, `Cli`, `Admin\RollbackScreen`, `Admin\ConfirmRestore`, `Diagnostics` (CORE C8, here until the shared core is extracted).
- **v0.2 components** (added to the list above): `CliBulk` (**v0.2**; the multi-name `restore` command: resolve, check, warn, restore, one line per item), `BulkRestorer` (**v0.2**; runs `CopyVerifier` and `Restorer` for each ticked item in turn, never stops at a failure, returns one result per item), `Admin\ConfirmBulkRestore` (**v0.2**; the one warning page listing the items), `ChangeDetector` (**v0.2**; compares each installed item's version, read by `Versions`, with its newest log row's "to" and asks `UpdateLog` for a row when they differ).
- **v0.3 components** (**v0.3**): `DirectoryVersions` (**v0.3**; whether a plugin is from the WordPress.org directory, and the earlier versions `plugins_api` lists for it), `DirectoryRollback` (**v0.3**; download, check and swap in a version `DirectoryVersions` lists), `Admin\DirectoryPicker` (**v0.3**; the section on the screen and the version-list page), `Admin\ConfirmDirectoryRollback` (**v0.3**; the warning page, the POST and the result notice)
- **v0.3 admin UI** (**v0.3**): below the log and above the uninstall line, a section "Roll back to an earlier WordPress.org version" with a `<select>` of eligible plugins by name (no outside request) and "Show earlier versions"; it shows the filesystem reason when restores are off, or a line saying no plugin is eligible. The version-list page (`action=versions`) is the owner's click and makes the `plugins_api` request: earlier versions newest first, Continue and Cancel, or the reason and a link back. The confirm page (`action=confirm-version`) makes no request, shows the §6.2 warning and "The chosen version is downloaded from WordPress.org when you click Confirm."; Confirm POSTs (nonce `perfrollback_directory_<basename>_<version>`; capability, then nonce, then `DirectoryRollback`) and shows the result notice above the log (as ConfirmRestore does); the log row's How column says "Restored from WordPress.org".
- `GET /log` rows may carry source `directory`.
- **When it runs:** `pre_auto_update` (notes that the update is automatic), `upgrader_pre_install` (filter, returns its input unchanged, makes the copy), `upgrader_process_complete` (records the "to" version and finishes the log row), `deleted_plugin` and `deleted_theme` (prune). Nothing else runs outside our screen, REST and CLI.
- **Copies** live in one folder under `wp-content` outside `plugins`, `themes` and `uploads`, each item in its own subfolder, named `perfrollback-copies-<16 random letters and digits>` (the key is option `perfrollback_store_key`, not autoloaded, made on first use and kept, removed on uninstall), with an `index.php` and a deny rule for web servers that read `.htaccess`. On nginx the readme and the screen give the rule `location ~ /wp-content/perfrollback-copies- { deny all; }` for the owner to add (§15.1). A pending copy is recorded at `upgrader_pre_install`; if the update fails and `upgrader_process_complete` never fires, the copy is discarded the next time its version equals the installed one.

| Setting / stored data | Where stored | Default | Removed on uninstall? |
| --- | --- | --- | --- |
| The copies | the folder above, one per item | none | yes, always (no keep-data option; the screen says so) |
| Update log (newest 200 rows) | option `perfrollback_log`, not autoloaded | empty | yes |
| Pending copy records | option `perfrollback_pending`, not autoloaded | empty | yes |

- **Hooks and REST:** `POST /restore` (`type`, `slug`, `confirm`: true required) and `GET /log`; `update_plugins` or `update_themes` by type, REST nonce. `GET /log` needs `edit_others_posts` and answers `{ status, rows }`, the newest 200 rows by id, each item's newest update row with `restore` (`{ code, reason }`, or `null` without the type's capability). `POST /restore` answers 400 `perfrollback_confirm_required` without the confirm, 404 `perfrollback_not_installed` for a slug that is not installed, 409 `perfrollback_<code>` for a refusal, 500 `perfrollback_restore_failed` (with the `step`) for a failed step, and 200 `{ restored, type, slug, from, to }`. With `DISALLOW_FILE_MODS` core gives the update capabilities to nobody; a user whose role holds them gets the 409 that says why, not a 403. Action `perfrollback_restored( $type, $slug, $from, $to )`; filter `perfrollback_skip_item( $skip, $type, $slug )` to leave an item out of copying.
- **v0.2 REST** (**v0.2**): `POST /restore-many` (`items`: a list of `{ type, slug }`, 1 to 20, no repeats; `confirm`: true required). It answers 400 `perfrollback_confirm_required` without the confirm, 400 `perfrollback_bad_items` for an empty, repeated or longer than 20 list, 403 if the user lacks the capability for any item's type, 404 `perfrollback_not_installed` if any slug is not installed (in all three cases nothing is changed), and otherwise 200 `{ results }` with, per item in the order sent, `{ type, slug, restored: true, from, to }` or `{ type, slug, restored: false, code, step?, reason }`. Each item is restored on its own: a refusal or failure of one does not undo or stop the others. The action `perfrollback_restored` fires once per restored item. `GET /log` rows may carry source `outside`; their `restore` is `null`.
- **v0.2 admin UI** (**v0.2**): a tick box on each row that has a copy and that the user may restore, and a Restore selected button below the table (disabled with nothing ticked). The confirm page (`Admin\ConfirmBulkRestore`) lists each item with its from and to versions, shows the database warning once and has Confirm and Cancel. States added: nothing selected, confirm several, restoring several (progress by item), done with partial result (each item restored, refused or failed with its reason), and, for F9, a row marked "changed outside an update" with an explanation in its row. Opening the screen or `wp performant-rollback list` is the only time F9 writes, and only when a difference is found.
- **Admin UI:** Tools → Plugin Rollback (one submenu). Top line: whether copies are being kept (or why not). Table of the log with a Restore button on rows that have a copy. States: empty, loading, restore confirm, restoring, restored, failed (with the reason), read-only.

| Component (path) | Flows (§8) | Roles |
| --- | --- | --- |
| `UpdateWatcher`, `Copier`, `Versions` | 1, 2 | administrator, cron |
| `CopyStore`, `Pruner` | 1, 6 | administrator, cron |
| `FilesystemCheck` | 2, 3 | administrator |
| `CopyVerifier`, `Restorer`, `Admin\ConfirmRestore` | 3 | administrator |
| `UpdateLog`, `Admin\RollbackScreen` | 1, 4, 7 | administrator, editor |
| `Rest` | 3, 4, 7 | administrator, editor |
| `Cli`, `CliBulk` (**v0.2**) | 5, 8 | shell |
| `Diagnostics` | F7 | administrator |
| `BulkRestorer`, `Admin\ConfirmBulkRestore` (**v0.2**) | 8 | administrator |
| `ChangeDetector` (**v0.2**) | 9 | administrator, editor (reading the screen) |
| `DirectoryVersions` (**v0.3**) | 10 | administrator |
| `DirectoryRollback` (**v0.3**) | 10 | administrator (`update_plugins`) |

## 10. Performance budget

| Context | Budget | How measured |
| --- | --- | --- |
| Front-end page (active vs inactive) | +0 queries, 0 bytes of our code | PR gate (QUALITY.md §5) |
| An update (the request that makes a copy) | at most 2 queries of our own and no outside request; copy time grows with folder size: recorded for a 50 MB fixture, not gated | PHPUnit; nightly measurement |
| Our admin screen | at most 5 queries of our own | PHPUnit |
| Background work | none | — |
| Restore several items (**v0.2**) | at most 2 queries of our own per item restored, and no outside request | PHPUnit |
| Our admin screen with a change found (**v0.2**) | still at most 5 queries of our own: the log is read once and written once for all changes found | PHPUnit |
| Front-end page (**v0.2**) | unchanged: `BulkRestorer` and `ChangeDetector` are never loaded outside our screen, REST and CLI | PR gate (QUALITY.md §5) |

## 11. Compatibility
- WordPress oldest-supported, most common and newest; PHP 8.0 and newest.
- **Multisite: not supported in v0.1.** On a network the plugin refuses network activation with a plain message, because plugin and theme files are shared by every site and one site's restore would change all.
- Runs alongside: update managers (Easy Updates Manager), plugins with their own updater (§15.2), caching and security plugins that lock files.
- Block and classic editors, WooCommerce: not touched.

## 12. Tests that prove it

| Pain # / flow # | Test (type, file) | Passes when |
| --- | --- | --- |
| Flow 1, P3 | `tests/phpunit/CopyOnUpdateTest.php` | Copy and log row exist for plugin, theme, bulk and cron updates; none for a first install; the older copy is replaced |
| Flow 2, §6.4, §6.8 | `tests/phpunit/CopyFailureTest.php` | Update completes with each simulated failure; log reason; screen line |
| Flow 3, P1, §6.2, §6.3 | `tests/phpunit/RestorerTest.php` | Swap works; every simulated failing step leaves the current folder and no temp folder |
| Flow 3 | `tests/e2e/restore.spec.ts` | The warning and Confirm show first; after Confirm the old version runs |
| Flow 3 | `tests/phpunit/CopyVerifierTest.php` | Mismatch, missing main file and same-version copies are refused |
| §6.1 | `tests/phpunit/NoOutsideRequestTest.php` | `pre_http_request` is never reached during copy, restore, screen or CLI |
| §6.5, flow 4, 6 | `tests/phpunit/RetentionTest.php` | One copy per item; 200-row log cap; copy removed on delete |
| §6.6 | `tests/phpunit/CopyStoreTest.php` | The folder holds the guard files and nothing is outside it |
| §6.7 | `tests/phpunit/SelfGuardTest.php` | Our own update makes no copy and cannot be restored |
| §6.9 | the front-end query budget in `bin/check` | +0 |
| Flow 5 | `tests/phpunit/CliTest.php` | Output and exit codes as in §8 |
| Flow 7, P2 | `tests/phpunit/PermissionsTest.php` | 403 without the capability; multisite activation refused |
| Flow 8 (**v0.2**), §6.2, §6.3 | `tests/phpunit/BulkRestorerTest.php` | Each ticked item restored on its own; one simulated failing step or refusal leaves that item's folder and no temporary folder and does not stop the others; over 20 or repeated items refused before any change; one result per item in order |
| Flow 8 (**v0.2**) | `tests/e2e/restore-several.spec.ts` | The warning shows once for the selection; after Confirm every ticked item shows its older version; a failed item is named |
| Flow 8 (**v0.2**), flow 5 | `tests/phpunit/CliBulkTest.php` | `restore a b --yes` exits 0; one refusal exits 1 after trying the rest; no `--yes` prints the warning once and exits 1 |
| Flow 8 (**v0.2**), flow 7 | `tests/phpunit/PermissionsBulkTest.php` | 403 and no change if any item lacks its capability; 400 without confirm; 404 for an unknown slug with nothing changed |
| Flow 9 (**v0.2**) | `tests/phpunit/ChangeDetectorTest.php` | A hand-changed version adds one row once; no row for an item without log rows, a deleted item or an unchanged item; the 200-row cap holds; the row has no restore; nothing runs without `edit_others_posts` |
| Flow 10 (**v0.3**), §6.1 | `tests/phpunit/NoOutsideRequestTest.php` (extended) | Copy, restore, screen, CLI and the log make no outside request; the only request is the owner's F10 click, to `downloads.wordpress.org`, for a version `plugins_api` lists; any other host or version is refused |
| Flow 10 (**v0.3**), §6.2, §6.3, §6.4 | `tests/phpunit/DirectoryRollbackTest.php` | Warning and Confirm required first; a bad or failed download or a failed zip check leaves the current folder and no temporary folder; premium, theme and non-directory items are refused; no request without the click |
| Flow 10 (**v0.3**) | `tests/e2e/older-version.spec.ts` | The picker lists versions; after the warning and Confirm the chosen older version runs |
| Flow 9 (**v0.2**), §6.1, §6.9 | `tests/phpunit/NoOutsideRequestTest.php` (extended) and the front-end query budget in `bin/check` | No outside request during bulk restore or detection; +0 on the front end |

Edge cases to test: a very large theme; a plugin that is a single file (no folder); a theme that is the active parent of a child theme; a plugin with an uppercase or unusual folder name; two updates of the same item in one request; low free disk space; a restore while the site is serving requests; `DISALLOW_FILE_MODS`.

Edge cases to test, **v0.2**: ticking a theme and its child theme together; ticking the same item in two browser tabs; an item deleted between the confirm page and Confirm; a version changed by hand to an older one; a plugin whose header cannot be read after a hand change.

## 13. Privacy, security and outside connections
- **Outside connections: none, except F10 (v0.3):** one download the owner asks for, from `downloads.wordpress.org`, plus the `plugins_api` version lookup core already makes. Never telemetry.
- Personal data: none stored. The log records no user, only automatic or manual.
- **v0.2:** nothing new is stored: F8 and F9 add log rows only (source `outside` for F9), still with no user, and no new option. F9 reads only the version headers of installed items, and only on our screen and in `list`.
- Restore needs the capability for the type and the REST nonce, plus the explicit confirm (§6.2). Item slugs are validated against installed plugins and themes before any path is built, and every path is checked to stay inside the plugins, themes or copy folder (no `..`). Output is escaped.

## 14. Install, upgrade, deactivate, uninstall
Activation creates the copy folder with its guard files, and the key option `perfrollback_store_key` (it refuses on multisite). No tables, cron events or transients are made. Deactivation stops copying and logging; copies and the log stay, restore is available only while active. Uninstall removes the copy folder (its files only when WordPress can write files directly; otherwise the folder is left on disk), the log, the pending copy records, `perfrollback_store_key` and any leftover work folders (`.perfrollback-new-*`, `.perfrollback-old-*`) from a restore that stopped partway. Upgrade path: none yet (first release).

## 15. Open questions
1. Answered by Mike (issue #9): the copy folder is `wp-content/perfrollback-copies-<random key>`, with the key in `perfrollback_store_key`; on nginx the owner adds the deny rule from the readme (copies are still kept). Options not taken: zip archives, or no copies on nginx.
2. Premium updaters, answered by the lab (`tests/phpunit/PremiumUpdaterTest.php`, with the two patterns simulated in `tests/phpunit/Lab/PremiumUpdaters.php`; no premium code is downloaded). An updater that adds its package to the `update_plugins` transient (EDD Software Licensing style) is installed by core's `Plugin_Upgrader`, so it passes through `upgrader_pre_install`: covered, with a copy and a log row. An updater that unzips over the plugin's folder with `unzip_file()` / `copy_dir()` does not: no copy, no row. Such items appear as rows marked "changed outside an update" (F9) when the installed version differs from the `to` of the item's newest log row (items never logged can't be detected).
3. How many "update broke my site" threads exist in the forums: not counted. The lead.
4. **v0.2, answered:** the time on an F9 row is when the change was noticed, not when it was made. The row says so: "The time is when Plugin Rollback noticed the change."; the When column keeps the v0.1 date format.
5. **v0.2:** in F8, should the confirm page offer a "restore all that have a copy" shortcut? Left out of v0.2 to keep one deliberate tick per item; ask the first users.

## 16. Sources
- Installs, ratings, dates: https://api.wordpress.org/plugins/info/1.2/ (`query_plugins`, searches "plugin rollback", "update history", "downgrade plugin"), 2026-12-25.
- Reviews: https://wordpress.org/support/plugin/wp-rollback/reviews/?filter=1, 2026-12-25.
- WP Rollback description: https://wordpress.org/plugins/wp-rollback/, 2026-12-25.
- Hook reference: https://developer.wordpress.org/reference/hooks/upgrader_pre_install/, 2026-12-25.
