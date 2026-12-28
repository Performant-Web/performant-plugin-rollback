# Roadmap

**Now: v0.1** (the free scope in SPEC §7, and every **v0.1** row of the parity table in SPEC §4). The planner fills this repo's queue with `ready` issues from SPEC.md; the developer takes the highest-priority, then oldest, pickable one (factory DECISIONS rows 90, 94 and 108).

**Build order:** Milestone 1: `Lifecycle` and the lab (§12). Then the components of §9 in their listed order, each with the tests for the features it serves (§8): the logic before the screen that shows it. The admin screen, REST and WP-CLI follow the components they call. Copy diagnostics, the privacy tools, uninstall and the multisite suite come last. Anything in §6 Must never is tested in the same PR as the component it constrains.

**Then: v0.2** (SPEC §7, "v0.2": F8 restore several items at once, F9 changes made outside an update). v0.2 issues do not wait for a v0.1 release (Mike, 2026-12-25); they wait only for the v0.1 components they build on.

**v0.2 build order:** after the v0.1 milestones, because both use `Restorer`, `CopyVerifier`, `UpdateLog` and `Versions`:
1. `ChangeDetector` and its tests (flow 9, `ChangeDetectorTest.php`): logic first, then the marked row on the screen.
2. `BulkRestorer` and its tests (flow 8, `BulkRestorerTest.php`, `PermissionsBulkTest.php`), then `POST /restore-many`.
3. `Admin\ConfirmBulkRestore`, the tick boxes and Restore selected, then `tests/e2e/restore-several.spec.ts`.
4. WP-CLI `restore a b --yes` (`CliBulkTest.php`), then the readme and SPEC updates in the PR that changes behaviour.

**Then: v0.3** (SPEC §7, "v0.3": F10 roll back to any earlier WordPress.org version, DECISIONS row 136). It does not hold up the first release; the planner files its build issues once the SPEC row merges.

**Next:** feedback from the first users, then the Pro candidates in SPEC §7 (in the Pro repo, once v0.1 ships). Items the lead has put to Mike (see the v0.2 PR) wait for his answer.
