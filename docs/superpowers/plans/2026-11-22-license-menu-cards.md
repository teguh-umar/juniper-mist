# Licences menu page and dashboard cards (mist 0.3.0-rc2) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add a "Licences" page to the mist sidebar menu and two dashboard cards (licence types with a problem, days to next expiry), all fed by the licence data already stored.

**Architecture:** The Licences tab body moves into one shared renderer (`LicensePanel`) used by the Connection tab and the new page. A pure `LicenseReport::summarize` folds the reports of all readable connections into two numbers; `LicenseCards` turns them into `bigNumber` card data and is registered through the `dashboard_cards` plugin hook. No new table, column, right, cron or Mist call.

**Tech Stack:** PHP 8.x, GLPI 11 plugin (`GlpiPlugin\Mist`), offline test harness `tests/bootstrap.php` (`check()`, `done()`, `load_src()`); run one suite with `php tests/<name>_test.php`, all with `php tests/run_all.php` (count with anchored `^PASS`).

**Spec:** `docs/superpowers/specs/2026-11-22-license-menu-cards-design.md` (builds on `2026-11-22-license-visibility-design.md`)

## Global Constraints

- Right: `plugin_mist_monitoring` READ (`RightDefinition::MONITORING`) for the page and the cards; no new right; GET-only page, no POST, no new CSRF surface.
- Scope: connections come from `DbConnectionStore::visible()` (entity-restricted by the session). **Decision (mine, differs from the spec's "can() per row"):** `Connection::$rightname` is `plugin_mist_config`, so `can($id, READ)` would hide licences from the monitoring-only users the menu entry is for. The page and cards therefore use `visible()` + MONITORING READ; the only connection field they show is its name (never host, org, token).
- Card hook: `$PLUGIN_HOOKS['dashboard_cards']['mist'] = 'plugin_mist_dashboardCards'`; each card `['widgettype' => ['bigNumber'], 'group' => 'Juniper Mist', 'label' => ..., 'provider' => 'GlpiPlugin\Mist\LicenseCards::<method>']`. The provider MUST be a `'Class::method'` string (a Closure renders "Error rendering card!"); it receives one array and returns `['number', 'url', 'label', 'icon', 'color', 'alt']`.
- Card labels (English, through `__('...', 'mist')`): "Licence types with a problem", "Days to next licence expiry". Icons `ti ti-license`, `ti ti-calendar-time`. Colours: green `#2fb344`, yellow `#f59f00`, red `#d63939`, grey `#CCCCCC`.
- Card rules: problem card green at 0, red at 1 or more; expiry card green above 90 days, yellow 31-90, red 30 or less (0 days is red). Grey (number 0) with tooltip "No licence data yet" or "No subscription with an end date" when there is nothing to judge, never green. No right: number 0, grey, url `''`, tooltip "No access". A provider failure: number 0, grey, never an exception. Tooltip (`alt`) of a real card: "Licence data of <oldest license_synced_at>".
- `lib/pgnsuite/*` untouched (CANON hashes in `tools/release_check.py`); the menu entry key is `license` (unique in the suite sector).
- Version `0.3.0-rc2`; `PLUGIN_MIST_VERSION`, `tests/setup_test.php` and the single CHANGELOG section (retitled `## 0.3.0-rc2`) move together.
- Commits are local only; never push without the user's order. Never `git add -u` or touch `docs/runbook-v0.2.2.md`. End commit messages with `Co-Authored-By: Claude Sonnet 5.5 <noreply@anthropic.com>`. After code changes run `graphify update .` (AST only).
- The sidebar is cached in the session: after installing, log out and in once to see the new entry (note in the CHANGELOG).

## Review Focus

- A MONITORING-only user with zero visible connections: page says "No Mist connection to show.", cards grey "No licence data yet", no fatal.
- A user without MONITORING: cards number 0, grey, url `''`; page refused by `checkRight`.
- Two connections with data of different age: problem count sums both, tooltip date is the OLDEST `license_synced_at`.
- A connection never synced (no licence rows) next to one with data: ignored, neither "no data" nor a green zero.
- A provider failure (store throws): grey 0 card, no exception.
- Every subscription expired or owned 0 (no end date to count): expiry card grey "No subscription with an end date"; exactly 0 days left is red 0.

---

### Task 1: Extract LicensePanel (no behaviour change)

**Files:**
- Create: `src/LicensePanel.php`
- Modify: `src/Connection.php` (`showTabs` calls the new class; `showLicenses` removed)
- Test: `tests/connection_form_static_test.php`

**Interfaces:**
- Produces: `LicensePanel::render(int $id, array $f): void` (public static; `$f` is the connection row; echoes exactly what `Connection::showLicenses` echoed). Parameter and local variable names stay `$id` and `$f` so the existing static assertions keep matching.
- Produces: `Menu::LICENSE_PAGE` is NOT part of this task.

- [ ] **Step 1: Retarget the tests (RED).** In `connection_form_static_test.php`, read `$panel = file_get_contents(MIST_ROOT . '/src/LicensePanel.php')` and extract `$lic` with `/public static function render\(.*?\n    \}\n/s` from `$panel` instead of `showLicenses` from `$form`; change the "called only from showTabs" check to: `showTabs` contains `LicensePanel::render(` once after `showSiteMap(`, and `Connection.php` no longer contains `function showLicenses`. Keep every other `$lic` assertion unchanged.
- [ ] **Step 2: Run** `php tests/connection_form_static_test.php` — Expected: FAIL (file/method missing).
- [ ] **Step 3: Implement** `LicensePanel` (final class, namespace `GlpiPlugin\Mist`) by moving the body of `Connection::showLicenses` verbatim; add the `use` lines it needs (`Html`, `DbLicenseStore`, `DbDeviceStore`); in `Connection::showTabs` call `LicensePanel::render($id, $f)`; delete `showLicenses` and any `use` that became unused.
- [ ] **Step 4: Run** `php tests/connection_form_static_test.php; php -l src/LicensePanel.php; php -l src/Connection.php` — Expected: `ALL PASS`, no syntax errors.
- [ ] **Step 5: Commit** `refactor: Licences panel body moves to LicensePanel`.

### Task 2: LicenseReport::summarize (pure)

**Files:**
- Modify: `src/LicenseReport.php`
- Test: `tests/licensereport_test.php`

**Interfaces:**
- Consumes: `LicenseReport::build()` result shape `['rows' => list<row>, 'expired' => list]` (row keys `level`, `owned`, `days_left`).
- Produces: `LicenseReport::summarize(array $reports): array{problem_types: int, next_days: ?int, has_data: bool}` where `$reports` is a list of `build()` results (one per connection). `problem_types` = number of rows with `level === 'danger'` over all reports; `next_days` = smallest non-null `days_left` among rows with `owned > 0`, else `null`; `has_data` = any report has a row or an expired entry. (The spec's `$now` parameter is dropped: `days_left` is already computed by `build`.)

- [ ] **Step 1: Write failing tests** with `build()` results made from the existing helpers: `[]` ⇒ `['problem_types' => 0, 'next_days' => null, 'has_data' => false]`; PGN data (MAN short 71/expiring in 87 days, VNA expired, EX24 ok in 776 days) ⇒ `problem_types 2`, `next_days 87`, `has_data true`; two reports (one with a danger row, one with two) ⇒ `problem_types 3`; two reports whose smallest days_left are 87 and 40 ⇒ `next_days 40`; a report with only expired subscriptions ⇒ `has_data true`, `next_days null`, `problem_types` counting the expired type; rows with `end_time null` only ⇒ `next_days null`; a report with `days_left` 0 ⇒ `next_days 0` (not null); a report with no rows and no expired next to one with data ⇒ same result as the one with data alone.
- [ ] **Step 2: Run** `php tests/licensereport_test.php` — Expected: FAIL (`summarize` undefined).
- [ ] **Step 3: Implement** `LicenseReport::summarize` as specified (static, no globals).
- [ ] **Step 4: Run** `php tests/licensereport_test.php` — Expected: `ALL PASS`.
- [ ] **Step 5: Commit** `feat: LicenseReport::summarize for the dashboard cards`.

### Task 3: LicenseCards and the dashboard hook

**Files:**
- Create: `src/LicenseCards.php`, `tests/licensecards_test.php`
- Modify: `setup.php` (hook + `plugin_mist_dashboardCards()`), `src/Menu.php` (only the new const `LICENSE_PAGE`), `tests/wiring_test.php`, `tests/menu_wiring_test.php` (const check)

**Interfaces:**
- Consumes: `LicenseReport::build`, `LicenseReport::summarize` (Task 2), `DbConnectionStore::visible()`, `DbLicenseStore::{subscriptions,orgUsed}`, `RightDefinition::MONITORING`, and `Menu::LICENSE_PAGE`, which this task adds as `public const LICENSE_PAGE = '/plugins/mist/front/license.php';` on `GlpiPlugin\Mist\Menu` (read only inside the provider bodies, never in the pure builders; the page itself comes in Task 4).
- Produces (pure, public static, return the `bigNumber` array): `LicenseCards::problemCard(array $summary, string $url, ?string $data_date): array`, `LicenseCards::expiryCard(array $summary, string $url, ?string $data_date): array`, `LicenseCards::greyCard(string $label, string $icon, string $reason, string $url = ''): array`. `$summary` is the `summarize()` result.
- Produces (GLPI-bound): `LicenseCards::cards(): array`, `LicenseCards::problemTypes(array $params = []): array`, `LicenseCards::nextExpiry(array $params = []): array`, and a thin `function plugin_mist_dashboardCards(): array` in `setup.php` returning `LicenseCards::cards()`.

- [ ] **Step 1: Write failing tests** (`licensecards_test.php`, pure builders, using `$summary` arrays): no data ⇒ grey `#CCCCCC`, number 0, `alt` "No licence data yet"; `problem_types 0` with data ⇒ green, 0; `problem_types 2` ⇒ red, 2; the `alt` of a real card is "Licence data of 2026-11-22 08:33:42" for that date; expiry card: 120 days ⇒ green, 91 ⇒ green, 90 ⇒ yellow, 31 ⇒ yellow, 30 ⇒ red, 0 ⇒ red with number 0; `next_days null` with `has_data true` ⇒ grey, `alt` "No subscription with an end date"; `greyCard(..., 'No access')` has `url === ''`; every card array has the keys `number, url, label, icon, color, alt`. In `menu_wiring_test.php`: `Menu.php` contains `const LICENSE_PAGE = '/plugins/mist/front/license.php'`. In `wiring_test.php`: `setup.php` registers `$PLUGIN_HOOKS['dashboard_cards']['mist'] = 'plugin_mist_dashboardCards'` and defines that function. Static checks on `LicenseCards.php`: every `'provider'` value is a string of the form `GlpiPlugin\Mist\LicenseCards::problemTypes` / `::nextExpiry` and those static methods exist; both providers call `Session::haveRight(RightDefinition::MONITORING, READ)` before any query, wrap the work in `catch (\Throwable` and return a grey card there; the file contains no `function (` closure used as a provider and no token/org key access.
- [ ] **Step 2: Run** `php tests/licensecards_test.php; php tests/wiring_test.php` — Expected: FAIL.
- [ ] **Step 3: Implement** the three pure builders exactly as the Global Constraints rule; implement `cards()` (two entries with ids `mist_license_problems` and `mist_license_next_expiry`, group "Juniper Mist"); implement a private `gather(): array{summary: array, date: ?string}` that walks `DbConnectionStore::visible()`, builds a `LicenseReport::build(subscriptions, orgUsed, time())` per connection that has licence rows (skip connections with none), returns `summarize()` plus the oldest `license_synced_at` of the connections counted; implement the two providers (right check, `gather`, builder, `Html::getPrefixedUrl(Menu::LICENSE_PAGE)`; no right ⇒ `greyCard(..., 'No access')`; throwable ⇒ `greyCard(..., 'No licence data yet')`); add the hook line and function to `setup.php`, and the `LICENSE_PAGE` const to `Menu.php`.
- [ ] **Step 4: Run** `php tests/licensecards_test.php; php tests/wiring_test.php; php -l src/LicenseCards.php; php -l setup.php` — Expected: `ALL PASS`.
- [ ] **Step 5: Commit** `feat: dashboard cards for licence problems and next expiry`.

### Task 4: Menu entry and front/license.php

**Files:**
- Create: `front/license.php`
- Modify: `src/Menu.php` (const + option), `tests/menu_wiring_test.php`
- Test: `tests/menu_wiring_test.php`, `tests/license_page_static_test.php` (create)

**Interfaces:**
- Consumes: `LicensePanel::render` (Task 1), `DbConnectionStore::visible()`.
- Consumes: `Menu::LICENSE_PAGE` (Task 3).
- Produces: a third entry `'license'` in `entry()['options']` after `connection` with `title => __('Licences', 'mist')`, `page => self::LICENSE_PAGE`, `icon => 'ti ti-license'`, `links => []`.

- [ ] **Step 1: Write failing tests.** `menu_wiring_test.php`: `Menu.php` has the option key `'license'` exists, the existing "hidden without the monitoring right" check still passes, `front/license.php` uses `\GlpiPlugin\Pgnsuite\Menu::SECTOR, 'mist', 'license'` and `renderSubNav('mist', 'license')`. `license_page_static_test.php`: the page checks `Session::checkRight(RightDefinition::MONITORING, READ)` before any output; contains no `<form`, no `Html::submit`, no `$_POST`; loops `(new DbConnectionStore())->visible()` and calls `LicensePanel::render(`; escapes the connection name with `htmlescape(`; has the empty state string "No Mist connection to show."; never reads `api_token`, `org_key` or `mist_host`.
- [ ] **Step 2: Run** `php tests/menu_wiring_test.php; php tests/license_page_static_test.php` — Expected: FAIL.
- [ ] **Step 3: Implement** the `license` option in `Menu.php`, and `front/license.php` modelled on `front/device.php` (`include('../../../inc/includes.php')`, right check, `Html::header(__('Licences', 'mist'), '', SECTOR, 'mist', 'license')`, sub-nav, one `<h3>` with the connection name plus `LicensePanel::render((int) $row['id'], $row)` per visible connection, the empty-state line when none, `Html::footer()`).
- [ ] **Step 4: Run** `php tests/menu_wiring_test.php; php tests/license_page_static_test.php; php tests/run_all.php` — Expected: `ALL PASS`, `SUITES OK` (the sub-nav now has 3 tabs; no other suite may fail).
- [ ] **Step 5: Commit** `feat: Licences page in the mist menu`.

### Task 5: Release candidate 0.3.0-rc2

**Files:**
- Modify: `setup.php` (`PLUGIN_MIST_VERSION` = `'0.3.0-rc2'`), `tests/setup_test.php` (version check), `CHANGELOG.md`

- [ ] **Step 1: RED then GREEN.** Change the version expectation in `tests/setup_test.php` to `0.3.0-rc2`, run `php tests/setup_test.php` — Expected: FAIL; change `setup.php`, run again — Expected: `ALL PASS`.
- [ ] **Step 2: CHANGELOG.** Retitle `## 0.3.0-rc1` to `## 0.3.0-rc2` and add two bullets: the "Licences" sidebar entry/page (one section per connection you can see, same tables as the Connection tab), and the two dashboard cards (what each shows, colours, grey when no data, tooltip = data date, data refreshes with the device sync so "in use" can be up to a sync interval old); and one line: log out and in once to see the menu entry.
- [ ] **Step 3: Run** `php tests/run_all.php` — Expected: `SUITES OK`; then commit `release: mist 0.3.0-rc2 (Licences page and dashboard cards)`.
- [ ] **Step 4:** Build `mistv0.3.0-rc2.zip` with `git -c core.autocrlf=false archive --format=zip --prefix=mist/ -o mistv0.3.0-rc2.zip HEAD`; run `python tools/release_check.py mistv0.3.0-rc2.zip` — Expected: `RELEASE OK`; sweep the extracted zip for company name, domain, hostname, OneDrive path, `eyJ` tokens (only the author name "Teguh DHAMAR" may appear); run `graphify update .`.
- [ ] **Step 5: STOP and ask the user** before touching staging 2. With approval: back up the staging DB and the plugin folder first; copy the changed files (no schema change, no `plugin:install`); in a kernel-boot script as the super-admin render `front/license.php`'s body, call both providers, and call them again as a profile without the monitoring right; compare numbers with the Connection tab (2 problem types, next expiry 86 days at 2026-11-22; tooltip date = the connection's `license_synced_at`); ask the user to log out and in and look at the sidebar entry and add both cards to a dashboard; report, and record the state in memory.
