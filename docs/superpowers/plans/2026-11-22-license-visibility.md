# Licence visibility (mist 0.3.0-rc1) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Show Mist licences (used vs owned vs gap per type, subscriptions with days left, per-site usage, comparison with the devices the plugin stores) as a read-only panel on the Connection page.

**Architecture:** Two new GET calls on `Client` feed pure parsers; a pure `LicenseReport` turns stored rows into the panel's numbers and warning levels; `LicenseSync` reads both endpoints first and only then replaces two small per-connection tables in one transaction. It runs after `DeviceSync` inside its own try/catch in `Cron::syncOne`, so a licence failure never touches the device sync.

**Tech Stack:** PHP 8.x, GLPI 11 plugin (namespace `GlpiPlugin\Mist`), offline test harness `tests/bootstrap.php` (`check()`, `done()`, `load_src()`), run with `php tests/<name>_test.php` or `php tests/run_all.php` (count with anchored `^PASS`).

**Spec:** `docs/superpowers/specs/2026-11-22-license-visibility-design.md`

## Global Constraints

- GET only to Mist (spec D19); no new POST, no new right (panel uses the Connection READ right).
- Version `0.3.0-rc1` (every version starts as rc); `PLUGIN_MIST_VERSION` and `tests/setup_test.php` move together.
- Schema: no `DATETIME` (use `TIMESTAMP`), ids `INT UNSIGNED`, external ids `VARCHAR` and named `*_key`; DDL must match the regex in `tests/schema_test.php` (`$table = '...'; if (!$DB->tableExists($table)) { $DB->doQuery("CREATE TABLE `$table` (...) ENGINE`) and be repeated by guarded upgrades in `plugin_mist_upgrade_schema()`.
- Warning window: yellow when the next active expiry is within 90 days, red within 30 days or when used > owned or when nothing active is owned but usage exists.
- No token, org id or site id in logs, error text or test fixtures (fixtures use fake ids like `lic-1`, `site-1`).
- `lib/pgnsuite/*` untouched (CANON hashes in `tools/release_check.py`).
- Commits are local only; never push without the user's order. Never `git add -u` or touch `docs/runbook-v0.2.2.md`. End commit messages with `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>`.
- After code changes run `graphify update .` (AST only, never a semantic/`--backend` run).

## Review Focus

- Mist returns a licence type not in the label map: the panel shows the raw code, no notice/fatal.
- `/licenses` succeeds but `/licenses/usages` fails (or the reverse): neither table changes; error recorded; device sync result unchanged.
- Org with no subscriptions at all (`licenses: []`, empty `entitled`): panel says no active licence, no division or index error.
- A usage row whose `site_key` is not in the sites table: shown with the raw key marked unknown, no fatal.
- A subscription with `end_time` null/0/missing: treated as no expiry, never as expired and never as "0 days".
- A successful licence read after an earlier failure clears `license_error`.

---

### Task 1: Mist client calls and parsers

**Files:**
- Create: `src/Mist/LicenseSource.php`, `tests/fixtures/licenses.json`, `tests/fixtures/license_usages.json`
- Modify: `src/Mist/Client.php` (implement `LicenseSource`), `src/Mist/Parsers.php`
- Test: `tests/parsers_test.php`, `tests/client_test.php`

**Interfaces:**
- Produces: `interface LicenseSource { public function licenses(): array; public function licenseUsages(): array; }` (`licenses()` returns the decoded `/licenses` object; `licenseUsages()` returns every page of the list from `/licenses/usages`, via `getAllPages`).
- Produces: `Parsers::licenses(array $payload): array{subscriptions: list<array{license_key:string, subscription_id:string, type:string, quantity:int, remaining_quantity:int, start_time:?int, end_time:?int}>, summary: array<string,int>}` (`summary` = payload `summary`, ints only).
- Produces: `Parsers::licenseUsages(array $rows): list<array{site_key:string, num_devices:int, num_aps:int, num_switches:int, usages: array<string,int>}>`.

- [ ] **Step 1: Write fixtures** from the probe shape (fake ids): `licenses.json` with `summary` {SUB-MAN 395, SUB-VNA 121}, `entitled`, 3 `licenses` rows (one expired SUB-VNA, two active SUB-MAN with different `end_time`, one row with `end_time` null); `license_usages.json` with 2 site rows.
- [ ] **Step 2: Write failing tests** in `parsers_test.php`: subscriptions count 3 and `type`/`quantity` mapped; null `end_time` parses to `null`; `summary['SUB-MAN'] === 395`; missing `licenses` key returns `subscriptions === []` without error; usage row 1 gives `num_aps` 9, `usages['SUB-MAN'] === 9`; a row with no `site_id` is skipped. In `client_test.php` (use its transport-callable pattern): `licenses()` requests `/api/v1/orgs/ORG/licenses` with the Token header, `licenseUsages()` requests `/licenses/usages`, HTTP 403 throws `ClientException` whose message does not contain the token.
- [ ] **Step 3: Run** `php tests/parsers_test.php; php tests/client_test.php` — expect FAIL (methods undefined).
- [ ] **Step 4: Implement** `LicenseSource`, `Client::licenses()` (`getJson` on the org path + `/licenses`, reject a list-shaped body with `ClientException`), `Client::licenseUsages()` (`getAllPages`), and the two `Parsers` methods (use existing `str()`, `timestamp`-style int handling; `end_time` of 0/null/non-int → `null`).
- [ ] **Step 5: Run both tests** — expect `ALL PASS`.
- [ ] **Step 6: Commit** `feat: Mist licence endpoints and parsers`.

### Task 2: LicenseReport (pure)

**Files:**
- Create: `src/LicenseReport.php`
- Test: `tests/licensereport_test.php`

**Interfaces:**
- Consumes: Task 1 subscription rows and `summary` shapes (stored rows have the same keys; times as `?int` epoch).
- Produces: `LicenseReport::typeLabel(string $type): string` (SUB-MAN "Wi-Fi AP", SUB-VNA "Marvis AP", SUB-EX12 "Switch 12-port", SUB-EX24 "Switch 24-port", SUB-SVNA "Marvis switch"; unknown → the raw code).
- Produces: `LicenseReport::build(array $subscriptions, array $used, int $now): array{rows: list<array{type:string, label:string, used:int, owned:int, gap:int, level:string, reason:string, next_end:?int, next_end_qty:int, days_left:?int}>, expired: list<array<string,mixed>>}` where `$used` = org `summary` (type => int), `gap = owned - used`, `level` ∈ `ok|warn|danger`, `reason` ∈ `ok|short|expiring|expired`. Rows cover the union of types in `$used` and active subscriptions, ordered by type.
- Produces: `LicenseReport::deviceComparison(array $device_counts, array $used): list<array{label:string, devices:int, licensed:int, diff:int}>`; `$device_counts` = `['ap'=>n,'switch'=>n]`; AP row compares with SUB-MAN used, Switch row with SUB-EX12 + SUB-EX24 used; `diff = devices - licensed`. No gateway row (no gateway licence type observed).

- [ ] **Step 1: Write failing tests** with the PGN numbers: used MAN 395, active MAN owned 325 (two rows, earliest end 2027-02-17, `now` 2026-11-22) ⇒ `gap -70`, `level danger`, `reason short`, `days_left 87`, `next_end_qty` = quantity of the earliest-ending row. EX24 36/36 with end 2029 ⇒ `ok`. VNA used 121, only expired rows ⇒ `owned 0`, `danger`, `expired`, and the expired rows appear in `expired`, not in `rows` owned. A type with 325 owned/300 used expiring in 20 days ⇒ `danger` `expiring`; in 60 days ⇒ `warn`; in 120 days ⇒ `ok`. `end_time null` ⇒ never expiring/expired, `days_left null`. Unknown type `SUB-XYZ` ⇒ label `SUB-XYZ`. Empty subscriptions and empty used ⇒ `rows === []`. `deviceComparison(['ap'=>392,'switch'=>140], used)` ⇒ AP diff -3 against MAN 395, Switch diff +5 against 135.
- [ ] **Step 2: Run** `php tests/licensereport_test.php` — expect FAIL.
- [ ] **Step 3: Implement** `LicenseReport` (final class, static, thresholds as `public const WARN_DAYS = 90; DANGER_DAYS = 30`). A subscription is active when `end_time === null || end_time >= $now`. `level` is the worst of: gap<0 or (owned 0 and used>0) → danger; next expiry ≤ 30 days → danger, ≤ 90 → warn.
- [ ] **Step 4: Run test** — expect `ALL PASS`.
- [ ] **Step 5: Commit** `feat: LicenseReport (used vs owned, expiry warning)`.

### Task 3: Schema and store

**Files:**
- Create: `src/Sync/DbLicenseStore.php`
- Modify: `install/install.php` (two CREATE blocks, two connection columns + guarded upgrade), `install/uninstall.php`, `src/Connection.php` (`cleanDBonPurge` also deletes this connection's licence rows), `src/Sync/DbConnectionStore.php` (add `license_synced_at`, `license_error` to `STATUS_COLUMNS`), `src/Sync/DbDeviceStore.php` (`countsByType()`)
- Test: `tests/schema_test.php`, `tests/store_scope_test.php`

**Interfaces:**
- Consumes: Task 1 parser outputs.
- Produces: tables `glpi_plugin_mist_licenses` (`id`, `plugin_mist_connections_id`, `license_key` VARCHAR(64), `subscription_id` VARCHAR(64), `type` VARCHAR(32), `quantity`, `remaining_quantity` INT UNSIGNED, `start_time`, `end_time` TIMESTAMP NULL) and `glpi_plugin_mist_license_usage` (`id`, `plugin_mist_connections_id`, `scope` VARCHAR(8) `org|site`, `site_key` VARCHAR(64), `license_type` VARCHAR(32) with `''` meaning the site's device-count row, `used`, `num_devices`, `num_aps`, `num_switches` INT UNSIGNED); both with a key on `plugin_mist_connections_id`. Connections gain `license_synced_at` TIMESTAMP NULL and `license_error` TEXT NULL.
- Produces: `DbLicenseStore::__construct(int $connection_id)`, `replaceAll(array $subscriptions, array $summary, array $site_usages, string $now): void` (one DB transaction: delete this connection's rows, insert, `commit`; on exception `rollBack` and rethrow), `subscriptions(): list<array>`, `orgUsed(): array<string,int>`, `siteRows(): list<array{site_key:string, name:string, entities_id:?int, num_devices:int, num_aps:int, num_switches:int, usages:array<string,int>}>` (left join to `glpi_plugin_mist_sites` for `name`/`entities_id`; unknown site ⇒ `name === ''`, `entities_id === null`).
- Produces: `DbDeviceStore::countsByType(): array<string,int>` (device_type => count of rows with `is_missing = 0`).

- [ ] **Step 1: Write failing tests**: `schema_test.php` — both tables created by install, no DATETIME, `*_id` columns INT UNSIGNED, `license_key`/`site_key` VARCHAR, connections DDL has `license_synced_at` and `license_error`, upgrade function guards both new connection columns with `fieldExists`, uninstall drops both tables, `cleanDBonPurge` mentions the licence tables; `store_scope_test.php` — static checks that every `DbLicenseStore` query includes `plugin_mist_connections_id` and `replaceAll` uses a transaction with `rollBack`.
- [ ] **Step 2: Run** `php tests/schema_test.php; php tests/store_scope_test.php` — expect FAIL.
- [ ] **Step 3: Implement** the install/uninstall/upgrade/purge changes and `DbLicenseStore`, `countsByType`, `STATUS_COLUMNS`. Copy the table tail (engine/charset) from the sites table DDL.
- [ ] **Step 4: Run both tests** — expect `ALL PASS`.
- [ ] **Step 5: Commit** `feat: licence tables, store and upgrade guards`.

### Task 4: LicenseSync and cron wiring

**Files:**
- Create: `src/Sync/LicenseSync.php`
- Modify: `src/Cron.php` (`syncOne`)
- Test: `tests/licensesync_test.php`, `tests/cron_static_test.php`

**Interfaces:**
- Consumes: `LicenseSource` and Parsers (Task 1), `DbLicenseStore::replaceAll` (Task 3).
- Produces: `LicenseSync::__construct(LicenseSource $source, callable $save)` where `$save` has the signature of `DbLicenseStore::replaceAll` minus the store; `run(string $now): array{subscriptions:int, sites:int}`. It calls both `$source` methods and the parsers first, and calls `$save` only after both succeeded.
- Produces: in `Cron::syncOne`, after the device-sync result is saved, a separate `try { (new LicenseSync(...))->run($now); saveStatus license_synced_at=$now, license_error='' } catch (\Throwable $e) { saveStatus license_error=substr(msg,0,900); logInFile('mist', ..., true) }`; never changes the return value or `last_sync_status`.

- [ ] **Step 1: Write failing tests**: with a fake `LicenseSource` and a recording `$save`: success saves once with 3 subscriptions; `licenseUsages()` throwing ⇒ `$save` never called and the exception propagates; `licenses()` throwing ⇒ same; empty payloads save an empty set (clears the old data) without error. In `cron_static_test.php`: the licence call sits inside its own `try` after the `last_sync_status` save, uses `catch (\Throwable`, writes `license_error` on failure and clears it (`''`) on success, never returns false because of it, and no `logInFile` line contains `token`.
- [ ] **Step 2: Run** `php tests/licensesync_test.php; php tests/cron_static_test.php` — expect FAIL.
- [ ] **Step 3: Implement** `LicenseSync` and the `syncOne` block (reuse the already built `buildClient($conn)` result: build the client once and pass it to both syncs).
- [ ] **Step 4: Run both tests plus** `php tests/devicesync_test.php` — expect `ALL PASS` (the `MistSource` fake there must not need licence methods).
- [ ] **Step 5: Commit** `feat: licence sync after the device sync, failure isolated`.

### Task 5: Licences panel on the Connection page

**Files:**
- Modify: `src/Connection.php` (new private `showLicenses(int $id)`, called after `showSiteMap` in `showForm` for `$ID > 0`)
- Test: `tests/connection_form_static_test.php`

**Interfaces:**
- Consumes: `DbLicenseStore::{subscriptions,orgUsed,siteRows}`, `DbDeviceStore::countsByType`, `LicenseReport::{build,deviceComparison,typeLabel}`, connection fields `license_synced_at`, `license_error`.
- Produces: a read-only block (no form, no POST) with: heading "Licences"; when `license_error` is set, an alert "Licence data failed to load" plus the error text and the age of `license_synced_at`; table 1 type / used / owned / gap / next expiry (days) with `table-warning`/`table-danger` rows by `level` and a text reason (never colour only); table 2 device comparison; table 3 subscriptions (active, then an "Expired" sub-list); table 4 per-site usage (site name or the raw key + "(unknown site)", mapped entity name, APs, switches, devices, usage per type); a muted line "No licence data yet - run a sync" when nothing is stored. All output through `htmlescape()`; new strings through `__()`/`__s()` with domain `mist`.

- [ ] **Step 1: Write failing static tests**: `showLicenses` is called only inside the `$ID > 0` block; the method contains no `<form`, no `Html::submit`, no `hidden`; every dynamic value goes through `htmlescape`; it references `table-danger` and `table-warning`; it renders the failure alert from `license_error`; empty state string present; unknown-site fallback string present.
- [ ] **Step 2: Run** `php tests/connection_form_static_test.php` — expect FAIL.
- [ ] **Step 3: Implement** `showLicenses`; format dates with `Html::convDate`, days left as integer; reason texts: "Short by N", "Expires in N days", "All subscriptions expired".
- [ ] **Step 4: Run** `php tests/run_all.php` — expect `SUITES OK` and `grep -c '^FAIL'` is 0.
- [ ] **Step 5: Commit** `feat: Licences panel on the Connection page`.

### Task 6: Release candidate 0.3.0-rc1

**Files:**
- Modify: `setup.php` (`PLUGIN_MIST_VERSION` = `'0.3.0-rc1'`), `tests/setup_test.php` (line 16 expects the new version), `CHANGELOG.md` (new `## 0.3.0-rc1` section: panel, two GET calls, two tables and two columns added on upgrade, failure isolation)

- [ ] **Step 1:** Make the three edits; run `php tests/run_all.php` — expect `SUITES OK`.
- [ ] **Step 2:** Run `python tools/release_check.py` from the plugin repo (as the suite does) — expect no error; fix any table/lib hash complaint it names.
- [ ] **Step 3:** Run `graphify update .`; commit `release: mist 0.3.0-rc1`.
- [ ] **Step 4:** Build `mistv0.3.0-rc1.zip` with `git -c core.autocrlf=false archive --format=zip --prefix=mist/ HEAD`; record its SHA-256.
- [ ] **Step 5: STOP and ask the user** before installing on staging 2 (rule: staging writes only with the user's approval in the session). With approval: backup SQL first (as for rc3/rc4), install, run one sync with the scratchpad kernel-boot script, then compare the panel with the probe (MAN 395/325, VNA 121/0 expired, EX12 99/101, EX24 36/36, SVNA 130/137; MAN first expiry 2027-02-17, 87 days at 2026-11-22), verify a failing token leaves the device counts untouched, restore the snapshot, report.
