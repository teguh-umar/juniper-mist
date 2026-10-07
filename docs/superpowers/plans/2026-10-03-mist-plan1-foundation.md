# mist Plan 1 — Foundation, Asset Import/Update, Devices Page — Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ship `mist` v0.1.0. It installs cleanly on GLPI 11.0.5 and pulls Juniper Mist sites,
inventory and device stats (GET only). It then creates and updates GLPI assets: Access Point →
custom asset Wireless, Switch → NetworkEquipment, Firewall/gateway → custom asset Security. It
follows per-field rules set in Setup, uses core field locks, sends ambiguous cases to review, and
never writes to unmapped sites. A Devices page lists every Mist device and lets an admin pin,
unpin, apply Mist values and retry.

**Architecture:** A PSR-4 GLPI plugin (`GlpiPlugin\Mist\` → `src/`), built the same way as the
`opmanager` plugin. Decisions live in pure classes that offline tests exercise: `Config`,
`RightSeeder`, `Mist\Parsers`, `Matching\Resolver`, `Assets\AssetPlanner`, `Assets\Capabilities`,
`Assets\ItemtypeMap`, and `Sync\DeviceSync` (with fakes). Thin adapters touch GLPI:
`Matching\DbAssetLookup`, `Assets\GlpiAssetGateway`, `Sync\DbDeviceStore`, `Sync\DbSiteStore`,
`Cron`, and the front controllers. The VM selfcheck (`tools/selfcheck.php`) covers the adapters.
The Setup UI is a section of the shared PGN Suite config tab (`lib/pgnsuite/ConfigTab.php` r3).
`lib/pgnsuite/AssetTab.php` r1 ships now for byte-identity, but no asset section is registered
until Plan 2.

**Tech Stack:** PHP 8.2+ (local CLI `C:/php/php.exe` 8.4: no mbstring, no php.ini, ext-curl
loadable from `C:/php/ext`), GLPI 11.0.5 core APIs, ext-curl (no Guzzle), Python 3 for the
release checker.

**Spec:** `docs/superpowers/specs/2026-10-01-mist-design.md` (approved by the user 2026-10-03).
This plan covers spec §1 (Plan 1 bullets), §2 D1–D20, §3, §4 (all except StatusSync and
AlarmClassifier), §5 (sites, devices, Plan 1 config keys), §6, §7, §8.1, §8.3, §9, §10, §11
(DeviceSync part) and §14. **Plan 2** (v0.2.0) covers §7b StatusSync, the alarms table,
AlarmClassifier and the Monitoring section (§8.2); it needs the spec §13 items 5 and 5b probes
first.

## Global Constraints

- Plugin key `mist`; tables `glpi_plugin_mist_*`; config context `plugin:mist`; PSR-4 `GlpiPlugin\Mist\` → `src/`; cron itemtype `GlpiPlugin\Mist\Cron`; menu sector `mist` with entry `device`.
- Rights: `plugin_mist_config` (READ|UPDATE), `plugin_mist_monitoring` (READ). Rights tab uses `\Profile::displayRightsChoiceMatrix()`. Seed **only** rights created this run; a profile with core `config` UPDATE gets the full mask on **every** run.
- Keys `INT UNSIGNED`; `id`/`*_id` names only for GLPI keys; Mist ids are `VARCHAR *_key`; dates `TIMESTAMP`, never `DATETIME`. Vendor dates outside 1970-01-02..2038-01-18 are stored as NULL.
- `lib/pgnsuite/ConfigTab.php` = canonical r3 SHA-256 `008C4C817DB2E42040915136108CD41917C34760A8F4CDDC60E46BDB208F39D0`; `lib/pgnsuite/AssetTab.php` = canonical r1 SHA-256 `C7F6C88B58BE9A7AAF172F3A2F2DBAAFBB07B0CE1898BA5A74A0EDB61EA143A9`. Copy them from `…/Documents/PGN GLPI Suite/shared/pgnsuite/` and never edit them. Both are `-text` in `.gitattributes`, and their SHAs are checked inside the zip.
- **The Mist client sends only GET** (D19). It has no `post/put/delete` method, and a test pins that.
- The Mist host is `api.<region>.mist.com`, default `api.ac2.mist.com`; header `Authorization: Token <token>`; the client honours GLPI core proxy settings (`$CFG_GLPI['proxy_name'|'proxy_port'|'proxy_user'|'proxy_passwd']`) (D18). It uses ext-curl and never Guzzle.
- Errors: non-2xx → failure; a body that is not JSON (e.g. Mist's HTML 404) → failure; a JSON body of the wrong shape → failure. Never read a failure as "0 devices".
- Item-type defaults (D7): Access Point → active custom asset definition whose `system_name` or `label` is `Wireless`; Switch → `NetworkEquipment`; Firewall/gateway → active definition named `Security`. If a definition is not found, that type is left empty and its devices go to `review/itemtype_unset`. **Never** filter itemtypes with `class_exists()` or `$CFG_GLPI['asset_types']` at `plugin_init`.
- Every asset write passes `is_dynamic = 1`; created assets also get `autoupdatesystems_id` = the "Juniper Mist" AutoUpdateSystem. Field locks are core `glpi_lockedfields` only — no plugin lock table.
- The plugin never writes `states_id`, `users_id*`, `groups_id*`, `contact*`, `otherserial`, `comment`, infocom or contracts, and never deletes, trashes or restores an asset.
- Entity: only from the site map; root entity (0) is never a mapping target; an unmapped site imports nothing (D9).
- Enums have one definition each: `State` (match states, review reasons, sources), `FieldCatalog::KEYS`, `ItemtypeMap::DEVICE_TYPES`. Dropdowns, controllers, resolver and tests read them.
- Never call `Session::checkCSRF()`; `$PLUGIN_HOOKS['csrf_compliant']['mist'] = true`. `echo Html::submit(...)` / `echo Html::hidden(...)`. Form actions use `Html::getPrefixedUrl()` / `getFormURL()`, never `PHP_SELF`. Setup POSTs from the tab carry `_from_pgnsuite`.
- Single-item pages: `<Itemtype>::displayFullPageForItem($id, ['central' => ['mist', 'device'], 'helpdesk' => []], [])`.
- No count badges. Row status badges set an explicit text colour.
- Entity restriction applies to display only; cron/sync never scopes by entity.
- Token secured via `$PLUGIN_HOOKS['secured_configs']['mist'] = ['api_token']`; decrypted with `(new \GLPIKey())->decrypt()`; never in HTML, logs or exception messages.
- Cron tasks are `CronTask::MODE_EXTERNAL`. DeviceSync frequency = `asset_sync_days` (default 14) days (D20). A full sync never runs from a browser request.
- Do not read `C:/Users/<user>/Downloads/glpi/config/` or `…/files/`.
- Tag every version locally; the repo has no remote. A GitHub Release happens only at `x.0.0` / first `x.10.0` (hub §0 rule 6), not in this plan.
- Local PHP has no mbstring: no `mb_*` in code the offline tests load. Offline tests never need GLPI.
- Commit messages end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`. In PowerShell, write the message to a file and use `git commit -F <file>`.

## Review Focus

1. **A Mist device whose serial matches one GLPI asset that another inventory source owns** (`is_dynamic = 1`, different `autoupdatesystems_id`, e.g. glpiinventory SNMP) must go to `review/other_source` and must never be written. Pinned in Task 7 (`other source never adopted`).
2. **An adopted manual asset whose name differs from Mist** must keep the human value at the next and every later sync, until "Use Mist values" is clicked. Pinned in Task 9 (`adoption locks differing fields`) and Task 10 (`second sync leaves adopted value`).
3. **The Mist cloud unreachable, or a page of the inventory failing mid-pull** must change nothing: no rows marked missing, no assets touched, `last_sync_at` not advanced. Pinned in Task 10 (`partial pull changes nothing`).
4. **A switch with no stats** (6 seen in production: no IP, no firmware, no uptime) must still import, with empty network/firmware, and must not blank an existing IP or firmware in GLPI. Pinned in Task 6 (`stats-less device`) and Task 9 (`empty mist value never overwrites`).
5. **A Mist error body that is HTML (404) or `{"detail": …}` (401)** must raise a clear message without the token. Pinned in Task 5 (`html 404 is failure`, `token never in message`).

---

## File map

| File | Responsibility |
|---|---|
| `setup.php` | Version, requirements, `plugin_init_mist()` wiring |
| `composer.json` | PSR-4 declaration |
| `install/install.php`, `install/uninstall.php` | Schema, AutoUpdateSystem row, config defaults, item-type defaults, rights seeding, cron registration |
| `lib/pgnsuite/ConfigTab.php`, `lib/pgnsuite/AssetTab.php` | Canonical shared suite classes (copied, never edited) |
| `src/State.php` | Match states, review reasons, match sources (single definition) |
| `src/Config.php` | Config keys, defaults, sanitize, helpers |
| `src/CustomAssets.php` | Active custom asset definitions from the DB |
| `src/RightDefinition.php`, `src/RightSeeder.php`, `src/Profile.php` | Rights, pure seeding plan, rights tab |
| `src/Mist/ClientException.php`, `src/Mist/MistSource.php`, `src/Mist/Client.php` | GET-only HTTP to Mist |
| `src/Mist/Parsers.php` | JSON rows → normalised arrays; merge inventory + stats |
| `src/Assets/FieldCatalog.php` | Field keys Mist may write, labels, defaults |
| `src/Assets/ItemtypeMap.php` | Device type → itemtype, defaults from definitions |
| `src/Assets/Capabilities.php` | Which catalog keys an itemtype supports |
| `src/Assets/AssetPlanner.php` | Pure: what to write / lock / signal |
| `src/Assets/AssetGateway.php`, `src/Assets/GlpiAssetGateway.php` | Interface + GLPI adapter that writes assets |
| `src/Matching/AssetLookup.php`, `src/Matching/Resolver.php`, `src/Matching/DbAssetLookup.php` | Lookup interface, pure resolver rules, DB lookups |
| `src/Sync/DeviceStore.php`, `src/Sync/SiteStore.php`, `src/Sync/DbDeviceStore.php`, `src/Sync/DbSiteStore.php`, `src/Sync/DbSyncLock.php` | Local tables |
| `src/Sync/DeviceSync.php` | Orchestration of one sync |
| `src/Cron.php` | Cron entry point, "schedule now" |
| `src/Device.php` | Itemtype for the devices table: search options, form, actions |
| `src/Menu.php` | Sidebar sector `mist` |
| `src/SuiteConfig.php` | Setup section (PGN Suite tab) and standalone form |
| `src/SelfCheck.php`, `tools/selfcheck.php` | Runtime checks on the VM |
| `front/device.php`, `front/device.form.php`, `front/config.php` | Controllers |
| `tools/build_zip.py`, `tools/release_check.py` | Zip build (forward slashes) and archive verification |
| `tests/*` | Offline tests (`C:/php/php.exe tests/run_all.php`) |
| `docs/runbook-v0.1.0.md` | VM deploy and verification runbook |

---

### Task 1: Repository skeleton, suite libraries, test harness

**Files:**
- Create: `setup.php`, `composer.json`, `install/install.php` (stub), `install/uninstall.php` (stub)
- Create: `lib/pgnsuite/ConfigTab.php`, `lib/pgnsuite/AssetTab.php` (copies)
- Create: `tests/bootstrap.php`, `tests/run_all.php`, `tests/lib_sha_test.php`, `tests/setup_test.php`
- Modify: `.gitattributes` (already has the `-text` lines and export-ignores; verify only)

**Interfaces:**
- Produces: constant `PLUGIN_MIST_VERSION` (`'0.0.0'` until Task 14), functions `plugin_version_mist()`, `plugin_mist_check_prerequisites()`, `plugin_mist_check_config()`, `plugin_init_mist()` (empty body until Task 14); test helpers `check(string $label, bool $ok, string $detail = '')`, `done()`, constant `MIST_ROOT`.

- [ ] **Step 1: Copy the canonical suite classes**

```powershell
$src = "<suite-root>\shared\pgnsuite"
New-Item -ItemType Directory -Force lib\pgnsuite | Out-Null
Copy-Item "$src\ConfigTab.php" lib\pgnsuite\ConfigTab.php
Copy-Item "$src\AssetTab.php"  lib\pgnsuite\AssetTab.php
Get-FileHash lib\pgnsuite\*.php -Algorithm SHA256 | Format-Table Hash, Path
```
Expected: ConfigTab `008C4C81…F39D0`, AssetTab `C7F6C88B…A143A9`.

- [ ] **Step 2: Write the test harness**

`tests/bootstrap.php`:
```php
<?php

// Offline test harness: no GLPI, no DB.
// Run one suite:  C:/php/php.exe tests/<name>_test.php
// Run all:        C:/php/php.exe tests/run_all.php
// Count results with an ANCHORED grep ('^PASS'), never a bare 'PASS' (hub §4).
error_reporting(E_ALL);
ini_set('display_errors', '1');
date_default_timezone_set('Asia/Jakarta');

define('MIST_ROOT', dirname(__DIR__));

// Real GLPI bit values (hub §7: invented values let a wrong mask pass).
foreach (['READ' => 1, 'UPDATE' => 2, 'CREATE' => 4, 'DELETE' => 8, 'PURGE' => 16] as $name => $value) {
    if (!defined($name)) {
        define($name, $value);
    }
}

$GLOBALS['__mist_pass'] = 0;
$GLOBALS['__mist_fail'] = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    if ($ok) {
        $GLOBALS['__mist_pass']++;
        echo "PASS {$label}\n";
        return;
    }
    $GLOBALS['__mist_fail']++;
    echo "FAIL {$label}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
}

function done(): void
{
    $pass = $GLOBALS['__mist_pass'];
    $fail = $GLOBALS['__mist_fail'];
    echo ($fail === 0 ? 'ALL PASS' : 'FAILED') . " ({$pass} passed, {$fail} failed)\n";
    exit($fail === 0 ? 0 : 1);
}

/** Load src files by path relative to src/, in order (no autoloader offline). */
function load_src(string ...$files): void
{
    foreach ($files as $f) {
        require_once MIST_ROOT . '/src/' . $f . '.php';
    }
}

if (!function_exists('__')) {
    function __($s, $d = null) { return $s; }
}
if (!function_exists('__s')) {
    function __s($s, $d = null) { return htmlspecialchars((string) $s, ENT_QUOTES); }
}
if (!function_exists('_n')) {
    function _n($s, $p, $n, $d = null) { return $n == 1 ? $s : $p; }
}
if (!function_exists('_sx')) {
    function _sx($ctx, $s, $d = null) { return htmlspecialchars((string) $s, ENT_QUOTES); }
}
if (!function_exists('htmlescape')) {
    function htmlescape($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
}
```

`tests/run_all.php`:
```php
<?php

// Runs every tests/*_test.php in its own PHP process (stubs differ per suite).
$failed = 0;
foreach (glob(__DIR__ . '/*_test.php') as $file) {
    echo '== ' . basename($file) . "\n";
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($file), $code);
    if ($code !== 0) {
        $failed++;
    }
}
echo $failed === 0 ? "SUITES OK\n" : "SUITES FAILED: {$failed}\n";
exit($failed === 0 ? 0 : 1);
```

- [ ] **Step 3: Write the failing tests**

`tests/lib_sha_test.php`:
```php
<?php

require __DIR__ . '/bootstrap.php';

// Byte-identical to the canonical copies in …/PGN GLPI Suite/shared/pgnsuite/ (hub §5).
// No line-ending normalisation on purpose: the file itself must be exact.
$expected = [
    'lib/pgnsuite/ConfigTab.php' => '008C4C817DB2E42040915136108CD41917C34760A8F4CDDC60E46BDB208F39D0',
    'lib/pgnsuite/AssetTab.php'  => 'C7F6C88B58BE9A7AAF172F3A2F2DBAAFBB07B0CE1898BA5A74A0EDB61EA143A9',
];
foreach ($expected as $rel => $sha) {
    $path   = MIST_ROOT . '/' . $rel;
    $actual = is_file($path) ? strtoupper(hash_file('sha256', $path)) : 'missing';
    check("{$rel} is canonical", $actual === $sha, "got {$actual}");
}
$attr = (string) @file_get_contents(MIST_ROOT . '/.gitattributes');
check('.gitattributes keeps ConfigTab byte-exact', str_contains($attr, 'lib/pgnsuite/ConfigTab.php -text'));
check('.gitattributes keeps AssetTab byte-exact', str_contains($attr, 'lib/pgnsuite/AssetTab.php -text'));

done();
```

`tests/setup_test.php`:
```php
<?php

require __DIR__ . '/bootstrap.php';
require MIST_ROOT . '/setup.php';

$v = plugin_version_mist();
check('plugin name', $v['name'] === 'Juniper Mist');
check('version constant used', $v['version'] === PLUGIN_MIST_VERSION);
check('GLPI 11 only', $v['requirements']['glpi']['min'] === '11.0.0' && $v['requirements']['glpi']['max'] === '11.99.99');
check('prerequisites ok', plugin_mist_check_prerequisites() === true);

$composer = json_decode((string) file_get_contents(MIST_ROOT . '/composer.json'), true);
check('composer.json is valid JSON', is_array($composer), json_last_error_msg());
check('PSR-4 maps GlpiPlugin\\Mist\\ to src/', ($composer['autoload']['psr-4']['GlpiPlugin\\Mist\\'] ?? null) === 'src/');

done();
```

- [ ] **Step 4: Run them to verify they fail**

Run: `C:/php/php.exe tests/lib_sha_test.php; C:/php/php.exe tests/setup_test.php`
Expected: lib_sha PASS (Step 1 done); setup_test fatal "Failed opening required …setup.php".

- [ ] **Step 5: Write the skeleton**

`setup.php`:
```php
<?php

/**
 * Mist - Juniper Mist cloud <-> GLPI 11 integration (PGN GLPI Suite plugin #8)
 *
 * @author  PGN ICT
 * @license GPL-3.0-or-later
 */

define('PLUGIN_MIST_VERSION', '0.0.0');
define('PLUGIN_MIST_MIN_GLPI', '11.0.0');
define('PLUGIN_MIST_MAX_GLPI', '11.99.99');

include_once(__DIR__ . '/install/install.php');
include_once(__DIR__ . '/install/uninstall.php');

function plugin_version_mist()
{
    return [
        'name'         => 'Juniper Mist',
        'version'      => PLUGIN_MIST_VERSION,
        'author'       => 'PGN ICT',
        'license'      => 'GPL-3.0-or-later',
        'homepage'     => '',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_MIST_MIN_GLPI,
                'max' => PLUGIN_MIST_MAX_GLPI,
            ],
        ],
    ];
}

function plugin_mist_check_prerequisites()
{
    return true;
}

function plugin_mist_check_config()
{
    return true;
}

function plugin_init_mist()
{
    // Wired in Task 14.
}
```

`composer.json` (note the doubled backslashes — opmanager's single backslash is invalid JSON):
```json
{
    "name": "pgn-ict/mist",
    "description": "Juniper Mist integration for GLPI 11 (PGN GLPI Suite)",
    "type": "glpi-plugin",
    "license": "GPL-3.0-or-later",
    "autoload": {
        "psr-4": {
            "GlpiPlugin\\Mist\\": "src/"
        }
    }
}
```

`install/install.php`:
```php
<?php

function plugin_mist_install()
{
    return true;
}
```

`install/uninstall.php`:
```php
<?php

function plugin_mist_uninstall()
{
    return true;
}
```

- [ ] **Step 6: Run tests to verify they pass**

Run: `C:/php/php.exe tests/run_all.php`
Expected: `SUITES OK`.

- [ ] **Step 7: Commit**

```powershell
git add setup.php composer.json install lib tests .gitattributes
git commit -F msg.txt   # "chore: plugin skeleton, canonical suite libs, offline test harness"
```

---

### Task 2: Rights — definition, seeding plan, Profiles tab

**Files:**
- Create: `src/RightDefinition.php`, `src/RightSeeder.php`, `src/Profile.php`
- Test: `tests/rightseeder_test.php`

**Interfaces:**
- Produces: `RightDefinition::CONFIG = 'plugin_mist_config'`, `RightDefinition::MONITORING = 'plugin_mist_monitoring'`, `RightDefinition::ALL` (name => mask), `RightDefinition::names(): list<string>`, `RightDefinition::rightsMatrix(string): array<int,string>`; `RightSeeder::plan(array $new_rights, array<int, array{interface:string, config:int, computer:int}> $profiles): array<int, array<string,int>>`; class `GlpiPlugin\Mist\Profile extends \Profile`.

- [ ] **Step 1: Write the failing test**

`tests/rightseeder_test.php`:
```php
<?php

require __DIR__ . '/bootstrap.php';
load_src('RightDefinition', 'RightSeeder');

use GlpiPlugin\Mist\RightDefinition as R;
use GlpiPlugin\Mist\RightSeeder;

check('right names', R::names() === ['plugin_mist_config', 'plugin_mist_monitoring']);
check('config mask is READ|UPDATE', R::ALL[R::CONFIG] === (READ | UPDATE));
check('monitoring mask is READ', R::ALL[R::MONITORING] === READ);

$profiles = [
    4 => ['interface' => 'central',  'config' => READ | UPDATE, 'computer' => 31], // super-admin
    6 => ['interface' => 'central',  'config' => READ,          'computer' => READ], // technician
    7 => ['interface' => 'central',  'config' => 0,             'computer' => 0],
    1 => ['interface' => 'helpdesk', 'config' => 0,             'computer' => 0],
];

$plan = RightSeeder::plan(R::names(), $profiles);
check('fresh: super-admin gets full mask', ($plan[4] ?? null) === R::ALL);
check('fresh: technician config mirrors core config', ($plan[6][R::CONFIG] ?? null) === READ);
check('fresh: technician monitoring from computer READ', ($plan[6][R::MONITORING] ?? null) === READ);
check('fresh: profile without core rights gets zeros', ($plan[7] ?? null) === [R::CONFIG => 0, R::MONITORING => 0]);
check('fresh: helpdesk untouched', !isset($plan[1]));

$plan = RightSeeder::plan([], $profiles);
check('upgrade: only super-admin written', array_keys($plan) === [4]);
check('upgrade: technician hand-tuned value survives', !isset($plan[6]));

$plan = RightSeeder::plan([R::MONITORING], $profiles);
check('partial: technician gets only the new right', ($plan[6] ?? null) === [R::MONITORING => READ]);

$plan = RightSeeder::plan([], [6 => $profiles[6]]);
check('no super-admin: nothing granted', $plan === []);

done();
```

- [ ] **Step 2: Run to verify it fails**

Run: `C:/php/php.exe tests/rightseeder_test.php`
Expected: fatal, `src/RightDefinition.php` not found.

- [ ] **Step 3: Implement**

`src/RightDefinition.php`:
```php
<?php

namespace GlpiPlugin\Mist;

/**
 * Single source of truth for the plugin's profile rights.
 *
 * | right                  | mask          | gates                                            |
 * |------------------------|---------------|--------------------------------------------------|
 * | plugin_mist_config     | READ | UPDATE | Setup section; Devices actions (pin, apply, retry) |
 * | plugin_mist_monitoring | READ          | Devices list/form (read-only), Monitoring (Plan 2) |
 */
final class RightDefinition
{
    public const CONFIG     = 'plugin_mist_config';
    public const MONITORING = 'plugin_mist_monitoring';

    /** right name => allowed mask */
    public const ALL = [
        self::CONFIG     => READ | UPDATE,
        self::MONITORING => READ,
    ];

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::ALL);
    }

    /** @return array<int, string> column labels for Profile::displayRightsChoiceMatrix */
    public static function rightsMatrix(string $name): array
    {
        return match ($name) {
            self::CONFIG     => [READ => __('Read'), UPDATE => __('Update')],
            self::MONITORING => [READ => __('Read')],
            default          => [],
        };
    }
}
```

`src/RightSeeder.php`:
```php
<?php

namespace GlpiPlugin\Mist;

/**
 * Pure plan for which profile rights to write on install/upgrade (hub §4):
 * - `plugin:install --force` re-runs install on every upgrade, so only rights
 *   created in THIS run are seeded; existing values are never re-derived.
 * - A profile holding core `config` UPDATE is the super-admin and gets the full
 *   mask on every run (user directive 2026-09-16). Identified by right, never by name.
 */
final class RightSeeder
{
    /**
     * @param string[]                                                          $new_rights
     * @param array<int, array{interface: string, config: int, computer: int}> $profiles
     * @return array<int, array<string, int>> profile id => rights to write
     */
    public static function plan(array $new_rights, array $profiles): array
    {
        $out = [];
        foreach ($profiles as $id => $profile) {
            if (($profile['config'] & UPDATE) === UPDATE) {
                $out[$id] = RightDefinition::ALL;
                continue;
            }
            if ($profile['interface'] !== 'central' || $new_rights === []) {
                continue;
            }
            $rights = [];
            foreach ($new_rights as $name) {
                $rights[$name] = match ($name) {
                    RightDefinition::CONFIG     => $profile['config'] & (READ | UPDATE),
                    RightDefinition::MONITORING => $profile['computer'] & READ,
                    default                     => 0,
                };
            }
            $out[$id] = $rights;
        }
        return $out;
    }
}
```

`src/Profile.php`:
```php
<?php

namespace GlpiPlugin\Mist;

use CommonGLPI;
use Html;

/**
 * "Juniper Mist" rights tab on Administration > Profiles. Posts to core
 * front/profile.form.php; \Profile::prepareInputForUpdate() already handles every
 * right in ProfileRight::getAllPossibleRights() - no controller of our own (hub §4).
 */
class Profile extends \Profile
{
    public static function getTypeName($nb = 0)
    {
        return 'Juniper Mist';
    }

    // Non-static: core \Profile::getTabNameForItem() is an instance method (hub §4).
    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($item instanceof \Profile && (int) $item->getID() > 0 && $withtemplate === 0) {
            return self::createTabEntry(self::getTypeName(), 0, $item::class, 'ti ti-wifi');
        }
        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof \Profile && (int) $item->getID() > 0) {
            (new self())->showRightsForm((int) $item->getID());
        }
        return true;
    }

    public function showRightsForm(int $profiles_id): void
    {
        $profile = new \Profile();
        if (!$profile->getFromDB($profiles_id)) {
            return;
        }
        $canedit = self::canUpdate();

        $rights = [];
        foreach (RightDefinition::names() as $name) {
            $rights[] = [
                'itemtype' => '',
                'rights'   => RightDefinition::rightsMatrix($name),
                'label'    => $name === RightDefinition::CONFIG ? __('Configuration') : __('Monitoring', 'mist'),
                'field'    => $name,
            ];
        }

        echo "<div class='spaced'>";
        if ($canedit) {
            echo "<form method='post' action='" . htmlescape(\Profile::getFormURL()) . "' data-track-changes='true'>";
        }
        $profile->displayRightsChoiceMatrix($rights, [
            'canedit'       => $canedit,
            'default_class' => 'tab_bg_2',
            'title'         => self::getTypeName(),
        ]);
        if ($canedit) {
            echo "<div class='center mt-2'>";
            echo Html::hidden('id', ['value' => $profiles_id]);
            echo Html::submit(_sx('button', 'Save'), ['name' => 'update', 'class' => 'btn btn-primary']);
            echo '</div>';
            Html::closeForm();
        }
        echo '</div>';
    }
}
```

- [ ] **Step 4: Run tests**

Run: `C:/php/php.exe tests/rightseeder_test.php; C:/php/php.exe -l src/Profile.php`
Expected: `ALL PASS (12 passed, 0 failed)`; `No syntax errors detected`.

- [ ] **Step 5: Commit** — `feat: rights definition, pure seeding plan, Profiles tab`

---

### Task 3: State enums, field catalog, item-type map, Config

**Files:**
- Create: `src/State.php`, `src/Assets/FieldCatalog.php`, `src/Assets/ItemtypeMap.php`, `src/Config.php`, `src/CustomAssets.php`
- Test: `tests/config_test.php`, `tests/itemtypemap_test.php`

**Interfaces:**
- Produces:
  - `State::LINKED|REVIEW|SITE_UNMAPPED|PENDING|TRASHED` (strings), `State::STATES` (list), `State::REASONS` (list: `serial_multi`, `mac_multi`, `other_source`, `name_ip_conflict`, `itemtype_unset`), `State::SOURCES` (list: `created`, `serial`, `mac`, `manual`), `State::stateLabels(): array<string,string>`, `State::reasonLabels(): array<string,string>`.
  - `FieldCatalog::KEYS = ['name','model','type','network','firmware','location']`, `FieldCatalog::DEFAULT_ENABLED = ['name','model','type','network','firmware']`, `FieldCatalog::labels(): array<string,string>`, `FieldCatalog::filter(array $keys): list<string>` (keeps known keys in catalog order).
  - `ItemtypeMap::DEVICE_TYPES = ['ap','switch','gateway']`, `ItemtypeMap::TYPE_NAMES = ['ap'=>'Access Point','switch'=>'Switch','gateway'=>'Gateway']`, `ItemtypeMap::DEFAULT_DEFINITION = ['ap'=>'Wireless','gateway'=>'Security']`, `ItemtypeMap::defaults(array<string,array{system_name:string,label:string}> $definitions): array<string,string>` (device type => itemtype or ''), `ItemtypeMap::configKey(string $type): string` (`itemtype_<type>`).
  - `Config::CONTEXT = 'plugin:mist'`, `Config::SECURED = ['api_token']`, `Config::HOSTS` (list), `Config::DEFAULTS`, `Config::get(string): string`, `Config::set(array): void`, `Config::token(): string`, `Config::setDefaults(): void`, `Config::enabledFields(): list<string>`, `Config::itemtypeFor(string $device_type): string`, `Config::sanitize(array $post, array $offered_itemtypes): array{values: array<string,string>, errors: list<string>}`, `Config::syncSeconds(): int`.
  - `CustomAssets::active(): array<string,string>` (class => label), `CustomAssets::definitions(): array<string, array{system_name:string,label:string}>` (class => row).

- [ ] **Step 1: Write the failing tests**

`tests/itemtypemap_test.php`:
```php
<?php

require __DIR__ . '/bootstrap.php';
load_src('Assets/ItemtypeMap');

use GlpiPlugin\Mist\Assets\ItemtypeMap;

$defs = [
    'Glpi\\CustomAsset\\WirelessAsset' => ['system_name' => 'Wireless', 'label' => 'Wireless'],
    'Glpi\\CustomAsset\\SecurityAsset' => ['system_name' => 'Security', 'label' => 'Security'],
    'Glpi\\CustomAsset\\StorageAsset'  => ['system_name' => 'Storage',  'label' => 'Storage'],
];
$d = ItemtypeMap::defaults($defs);
check('AP defaults to Wireless custom asset', $d['ap'] === 'Glpi\\CustomAsset\\WirelessAsset');
check('switch defaults to NetworkEquipment', $d['switch'] === 'NetworkEquipment');
check('gateway defaults to Security custom asset', $d['gateway'] === 'Glpi\\CustomAsset\\SecurityAsset');

$byLabel = ItemtypeMap::defaults(['Glpi\\CustomAsset\\WifiApAsset' => ['system_name' => 'WifiAp', 'label' => 'wireless']]);
check('definition found by label, case-insensitive', $byLabel['ap'] === 'Glpi\\CustomAsset\\WifiApAsset');

$none = ItemtypeMap::defaults([]);
check('missing Wireless definition leaves AP empty', $none['ap'] === '');
check('missing Security definition leaves gateway empty', $none['gateway'] === '');
check('switch never depends on definitions', $none['switch'] === 'NetworkEquipment');

check('device types are exactly ap/switch/gateway', ItemtypeMap::DEVICE_TYPES === ['ap', 'switch', 'gateway']);
check('every device type has a GLPI type name', array_keys(ItemtypeMap::TYPE_NAMES) === ItemtypeMap::DEVICE_TYPES);
check('config key', ItemtypeMap::configKey('ap') === 'itemtype_ap');

done();
```

`tests/config_test.php`:
```php
<?php

require __DIR__ . '/bootstrap.php';
load_src('State', 'Assets/FieldCatalog', 'Assets/ItemtypeMap', 'Config');

use GlpiPlugin\Mist\Assets\FieldCatalog;
use GlpiPlugin\Mist\Assets\ItemtypeMap;
use GlpiPlugin\Mist\Config;
use GlpiPlugin\Mist\State;

$offered = ['NetworkEquipment', 'Glpi\\CustomAsset\\WirelessAsset'];
$base = [
    'mist_host'       => 'api.ac2.mist.com',
    'itemtype_ap'     => 'Glpi\\CustomAsset\\WirelessAsset',
    'itemtype_switch' => 'NetworkEquipment',
    'itemtype_gateway'=> '',
    'update_fields'   => ['name', 'firmware'],
    'asset_sync_days' => '14',
];

$r = Config::sanitize($base, $offered);
check('valid post has no errors', $r['errors'] === [], implode('; ', $r['errors']));
check('host kept', $r['values']['mist_host'] === 'api.ac2.mist.com');
check('itemtypes kept', $r['values']['itemtype_ap'] === 'Glpi\\CustomAsset\\WirelessAsset' && $r['values']['itemtype_switch'] === 'NetworkEquipment');
check('empty itemtype allowed (type not imported)', $r['values']['itemtype_gateway'] === '');
check('update_fields stored as JSON in catalog order', $r['values']['update_fields'] === '["name","firmware"]');
check('blank token keeps stored token', !array_key_exists('api_token', $r['values']));

$r = Config::sanitize(['api_token' => '  abc123  '] + $base, $offered);
check('new token trimmed and stored', ($r['values']['api_token'] ?? null) === 'abc123');
$r = Config::sanitize(['api_token' => 'Token abc123'] + $base, $offered);
check('pasted "Token " prefix removed', ($r['values']['api_token'] ?? null) === 'abc123');
$r = Config::sanitize(['api_token_clear' => '1', 'api_token' => 'x'] + $base, $offered);
check('clear wins over a typed token', ($r['values']['api_token'] ?? null) === '');

$r = Config::sanitize(['mist_host' => 'evil.example.com'] + $base, $offered);
check('unknown host rejected', $r['errors'] !== [] && !isset($r['values']['mist_host']));
$r = Config::sanitize(['itemtype_ap' => 'Computer'] + $base, $offered);
check('itemtype not offered rejected', $r['errors'] !== [] && !isset($r['values']['itemtype_ap']));
$r = Config::sanitize(['update_fields' => ['name', 'states_id', 'location']] + $base, $offered);
check('unknown field keys dropped', $r['values']['update_fields'] === '["name","location"]');
$r = Config::sanitize(['update_fields' => null] + $base, $offered);
check('no field ticked = empty list, not default', $r['values']['update_fields'] === '[]');
foreach (['0', '366', 'x'] as $bad) {
    $r = Config::sanitize(['asset_sync_days' => $bad] + $base, $offered);
    check("sync days {$bad} rejected", $r['errors'] !== [] && !isset($r['values']['asset_sync_days']));
}

check('defaults: AP/switch/gateway keys exist', isset(Config::DEFAULTS['itemtype_ap'], Config::DEFAULTS['itemtype_switch'], Config::DEFAULTS['itemtype_gateway']));
check('defaults: field list is catalog default', json_decode(Config::DEFAULTS['update_fields'], true) === FieldCatalog::DEFAULT_ENABLED);
check('defaults: 14-day sync', Config::DEFAULTS['asset_sync_days'] === '14');
check('defaults: ac2 host', Config::DEFAULTS['mist_host'] === 'api.ac2.mist.com');
check('token is the only secured key', Config::SECURED === ['api_token']);
check('every device type has a config key', array_diff(array_map([ItemtypeMap::class, 'configKey'], ItemtypeMap::DEVICE_TYPES), array_keys(Config::DEFAULTS)) === []);

check('catalog keys', FieldCatalog::KEYS === ['name', 'model', 'type', 'network', 'firmware', 'location']);
check('catalog filter keeps order and drops unknown', FieldCatalog::filter(['firmware', 'bogus', 'name']) === ['name', 'firmware']);
check('every catalog key has a label', array_keys(FieldCatalog::labels()) === FieldCatalog::KEYS);
check('state labels cover every state', array_keys(State::stateLabels()) === State::STATES);
check('reason labels cover every reason', array_keys(State::reasonLabels()) === State::REASONS);

done();
```

- [ ] **Step 2: Run to verify they fail**

Run: `C:/php/php.exe tests/itemtypemap_test.php; C:/php/php.exe tests/config_test.php`
Expected: fatal, files not found.

- [ ] **Step 3: Implement**

`src/State.php`:
```php
<?php

namespace GlpiPlugin\Mist;

/**
 * The ONLY definitions of match states, review reasons and match sources (hub §4: one enum,
 * one definition). Resolver, Device search options, Setup counts and tests read these.
 */
final class State
{
    public const LINKED        = 'linked';
    public const REVIEW        = 'review';
    public const SITE_UNMAPPED = 'site_unmapped';
    public const PENDING       = 'pending';
    public const TRASHED       = 'trashed';

    public const STATES = [self::LINKED, self::REVIEW, self::SITE_UNMAPPED, self::PENDING, self::TRASHED];

    public const R_SERIAL_MULTI   = 'serial_multi';
    public const R_MAC_MULTI      = 'mac_multi';
    public const R_OTHER_SOURCE   = 'other_source';
    public const R_NAME_IP        = 'name_ip_conflict';
    public const R_ITEMTYPE_UNSET = 'itemtype_unset';

    public const REASONS = [self::R_SERIAL_MULTI, self::R_MAC_MULTI, self::R_OTHER_SOURCE, self::R_NAME_IP, self::R_ITEMTYPE_UNSET];

    public const S_CREATED = 'created';
    public const S_SERIAL  = 'serial';
    public const S_MAC     = 'mac';
    public const S_MANUAL  = 'manual';

    public const SOURCES = [self::S_CREATED, self::S_SERIAL, self::S_MAC, self::S_MANUAL];

    /** @return array<string, string> */
    public static function stateLabels(): array
    {
        return [
            self::LINKED        => __('Linked to a GLPI asset', 'mist'),
            self::REVIEW        => __('Needs review', 'mist'),
            self::SITE_UNMAPPED => __('Site not mapped', 'mist'),
            self::PENDING       => __('Pending (write failed)', 'mist'),
            self::TRASHED       => __('Asset in trash', 'mist'),
        ];
    }

    /** @return array<string, string> */
    public static function reasonLabels(): array
    {
        return [
            self::R_SERIAL_MULTI   => __('Serial matches several GLPI assets', 'mist'),
            self::R_MAC_MULTI      => __('MAC matches several GLPI assets', 'mist'),
            self::R_OTHER_SOURCE   => __('Asset is owned by another inventory source', 'mist'),
            self::R_NAME_IP        => __('A GLPI asset already has this name or IP', 'mist'),
            self::R_ITEMTYPE_UNSET => __('No GLPI asset type set for this device type', 'mist'),
        ];
    }
}
```

`src/Assets/FieldCatalog.php`:
```php
<?php

namespace GlpiPlugin\Mist\Assets;

/**
 * Fields Mist may write after creation, ticked in Setup (D5, spec §6.1). The ONLY list:
 * Setup checkboxes, Config::sanitize, AssetPlanner and tests read it.
 * Create-only fields (serial, manufacturer, entity, location, is_dynamic, autoupdatesystems_id)
 * are not here: they are always set on create and never updated.
 */
final class FieldCatalog
{
    public const KEYS = ['name', 'model', 'type', 'network', 'firmware', 'location'];

    /** `location` is set on create from the site map; updating it is opt-in. */
    public const DEFAULT_ENABLED = ['name', 'model', 'type', 'network', 'firmware'];

    /** @return array<string, string> */
    public static function labels(): array
    {
        return [
            'name'     => __('Name'),
            'model'    => __('Model'),
            'type'     => __('Type'),
            'network'  => __('MAC and IP address (network port "Mist management")', 'mist'),
            'firmware' => __('Firmware', 'mist'),
            'location' => __('Location (from the site map)', 'mist'),
        ];
    }

    /**
     * @param array<mixed> $keys
     * @return list<string> known keys, catalog order, no duplicates
     */
    public static function filter(array $keys): array
    {
        $keys = array_map('strval', array_filter($keys, 'is_scalar'));
        return array_values(array_filter(self::KEYS, static fn (string $k) => in_array($k, $keys, true)));
    }
}
```

`src/Assets/ItemtypeMap.php`:
```php
<?php

namespace GlpiPlugin\Mist\Assets;

/**
 * Mist device type -> GLPI asset itemtype (D7). Defaults follow the GLPI asset categories:
 * Access Point -> Wireless (custom asset), Switch -> Network Devices (NetworkEquipment),
 * Firewall/gateway -> Security (custom asset). Changeable in Setup.
 */
final class ItemtypeMap
{
    public const DEVICE_TYPES = ['ap', 'switch', 'gateway'];

    /** Name of the GLPI Type dropdown value written for each device type. */
    public const TYPE_NAMES = ['ap' => 'Access Point', 'switch' => 'Switch', 'gateway' => 'Gateway'];

    /** Custom asset definition (system_name or label) used as default. */
    public const DEFAULT_DEFINITION = ['ap' => 'Wireless', 'gateway' => 'Security'];

    public static function configKey(string $device_type): string
    {
        return 'itemtype_' . $device_type;
    }

    /**
     * Pure. Defaults from the active custom asset definitions.
     *
     * @param array<string, array{system_name: string, label: string}> $definitions class => row
     * @return array<string, string> device type => itemtype ('' = not found)
     */
    public static function defaults(array $definitions): array
    {
        $out = ['switch' => 'NetworkEquipment'];
        foreach (self::DEFAULT_DEFINITION as $type => $wanted) {
            $out[$type] = '';
            foreach ($definitions as $class => $row) {
                if (strcasecmp($row['system_name'], $wanted) === 0 || strcasecmp($row['label'], $wanted) === 0) {
                    $out[$type] = $class;
                    break;
                }
            }
        }
        $ordered = [];
        foreach (self::DEVICE_TYPES as $type) {
            $ordered[$type] = $out[$type];
        }
        return $ordered;
    }
}
```

`src/CustomAssets.php`:
```php
<?php

namespace GlpiPlugin\Mist;

use Glpi\Asset\AssetDefinition;

/**
 * Active GLPI 11 custom asset definitions, read straight from the table. plugin_init runs
 * before core boots custom objects (InitializePlugins 110 > CustomObjectsBoot 100), so the
 * classes are not loadable then (hub §5). Never class_exists() these names at init.
 */
final class CustomAssets
{
    /** @return array<string, array{system_name: string, label: string}> class => row */
    public static function definitions(): array
    {
        global $DB;

        $table = AssetDefinition::getTable();
        if (!$DB->tableExists($table)) {
            return [];
        }
        $out = [];
        foreach ($DB->request([
            'SELECT' => ['system_name', 'label'],
            'FROM'   => $table,
            'WHERE'  => ['is_active' => 1],
        ]) as $row) {
            $class = AssetDefinition::getCustomObjectNamespace() . '\\' . $row['system_name']
                . AssetDefinition::getCustomObjectClassSuffix();
            $out[$class] = ['system_name' => (string) $row['system_name'], 'label' => (string) ($row['label'] ?: $row['system_name'])];
        }
        return $out;
    }

    /** @return array<string, string> class => label */
    public static function active(): array
    {
        return array_map(static fn (array $row) => $row['label'], self::definitions());
    }
}
```

`src/Config.php`:
```php
<?php

namespace GlpiPlugin\Mist;

use GlpiPlugin\Mist\Assets\FieldCatalog;
use GlpiPlugin\Mist\Assets\ItemtypeMap;

final class Config
{
    public const CONTEXT = 'plugin:mist';

    /** Encrypted at rest by core via $PLUGIN_HOOKS['secured_configs'] (GLPIKey::getConfigs). */
    public const SECURED = ['api_token'];

    /** Mist cloud API hosts (one per region). PGN = ac2 (probe 2026-10-03). */
    public const HOSTS = [
        'api.mist.com', 'api.gc1.mist.com', 'api.ac2.mist.com', 'api.gc2.mist.com', 'api.gc4.mist.com',
        'api.eu.mist.com', 'api.gc3.mist.com', 'api.ac5.mist.com', 'api.ac6.mist.com',
    ];

    public const DEFAULTS = [
        'mist_host'            => 'api.ac2.mist.com',
        'api_token'            => '',
        'org_key'              => '',
        'org_name'             => '',
        'token_roles'          => '',
        'itemtype_ap'          => '',
        'itemtype_switch'      => 'NetworkEquipment',
        'itemtype_gateway'     => '',
        'update_fields'        => '["name","model","type","network","firmware"]',
        'asset_sync_days'      => '14',
        'asset_stale_days'     => '15',
        'autoupdatesystems_id' => '0',
        'last_sync_at'         => '',
        'last_sync_status'     => '',
        'last_sync_counts'     => '',
    ];

    public static function get(string $key): string
    {
        $values = \Config::getConfigurationValues(self::CONTEXT, [$key]);
        return (string) ($values[$key] ?? self::DEFAULTS[$key] ?? '');
    }

    /** @param array<string, string> $values */
    public static function set(array $values): void
    {
        \Config::setConfigurationValues(self::CONTEXT, $values);
    }

    /** Core encrypts secured values on write but never decrypts on read. */
    public static function token(): string
    {
        $raw = self::get('api_token');
        return $raw === '' ? '' : (string) ((new \GLPIKey())->decrypt($raw) ?? '');
    }

    public static function setDefaults(): void
    {
        $current = \Config::getConfigurationValues(self::CONTEXT);
        $missing = array_diff_key(self::DEFAULTS, $current);
        if ($missing !== []) {
            \Config::setConfigurationValues(self::CONTEXT, $missing);
        }
    }

    /** @return list<string> FieldCatalog keys Mist may update */
    public static function enabledFields(): array
    {
        $decoded = json_decode(self::get('update_fields'), true);
        return FieldCatalog::filter(is_array($decoded) ? $decoded : []);
    }

    public static function itemtypeFor(string $device_type): string
    {
        return in_array($device_type, ItemtypeMap::DEVICE_TYPES, true) ? self::get(ItemtypeMap::configKey($device_type)) : '';
    }

    public static function syncSeconds(): int
    {
        return max(1, (int) self::get('asset_sync_days')) * 86400;
    }

    /**
     * Validate a Setup POST. Pure. A key missing from `values` means "keep what is stored".
     *
     * @param array<string, mixed> $post
     * @param string[]             $offered itemtypes the form offered
     * @return array{values: array<string, string>, errors: list<string>}
     */
    public static function sanitize(array $post, array $offered): array
    {
        $values = [];
        $errors = [];

        $host = trim((string) ($post['mist_host'] ?? ''));
        if (in_array($host, self::HOSTS, true)) {
            $values['mist_host'] = $host;
        } else {
            $errors[] = __('Unknown Mist API host', 'mist');
        }

        // The stored token is never echoed back: blank = keep, tick = clear.
        if (!empty($post['api_token_clear'])) {
            $values['api_token'] = '';
        } else {
            $token = trim((string) ($post['api_token'] ?? ''));
            $token = trim((string) preg_replace('/^Token\s+/i', '', $token));
            if ($token !== '') {
                $values['api_token'] = $token;
            }
        }

        foreach (ItemtypeMap::DEVICE_TYPES as $type) {
            $key = ItemtypeMap::configKey($type);
            $v   = (string) ($post[$key] ?? '');
            if ($v === '' || in_array($v, $offered, true)) {
                $values[$key] = $v;
            } else {
                $errors[] = sprintf(__('Asset type for %s is not available', 'mist'), ItemtypeMap::TYPE_NAMES[$type]);
            }
        }

        $fields = $post['update_fields'] ?? [];
        $values['update_fields'] = (string) json_encode(FieldCatalog::filter(is_array($fields) ? $fields : []));

        $days = (string) ($post['asset_sync_days'] ?? '');
        if (ctype_digit($days) && (int) $days >= 1 && (int) $days <= 365) {
            $values['asset_sync_days'] = (string) (int) $days;
            $values['asset_stale_days'] = (string) ((int) $days + 1);
        } else {
            $errors[] = __('Asset sync interval must be 1 to 365 days', 'mist');
        }

        return ['values' => $values, 'errors' => $errors];
    }
}
```

- [ ] **Step 4: Run tests**

Run: `C:/php/php.exe tests/itemtypemap_test.php; C:/php/php.exe tests/config_test.php; C:/php/php.exe -l src/CustomAssets.php`
Expected: both `ALL PASS`; no syntax errors.

- [ ] **Step 5: Regression check — see it red**

Temporarily change `FieldCatalog::filter` to `return array_values($keys);`, run `tests/config_test.php`, confirm `unknown field keys dropped` and `catalog filter keeps order and drop unknown` FAIL, then restore and re-run to green.

- [ ] **Step 6: Commit** — `feat: state enums, field catalog, item-type map, config with sanitize`

---

### Task 4: Schema, install and uninstall

**Files:**
- Modify: `install/install.php`, `install/uninstall.php`
- Test: `tests/schema_test.php`

**Interfaces:**
- Consumes: `Config::setDefaults()`, `Config::set()`, `Config::get()`, `CustomAssets::definitions()`, `ItemtypeMap::defaults()`, `ItemtypeMap::configKey()`, `RightDefinition::names()`, `RightSeeder::plan()`.
- Produces: tables `glpi_plugin_mist_sites`, `glpi_plugin_mist_devices` (columns exactly as spec §5); config `autoupdatesystems_id` filled; item-type defaults written **only when the key is still empty** (never overwrite an admin choice); cron task `GlpiPlugin\Mist\Cron` / `DeviceSync` (frequency `Config::syncSeconds()`, `MODE_EXTERNAL`). Constant `MIST_AUTOUPDATE_NAME = 'Juniper Mist'` defined in `install/install.php`.

- [ ] **Step 1: Write the failing test**

`tests/schema_test.php`:
```php
<?php

require __DIR__ . '/bootstrap.php';

// Suite schema rules (hub §4 rules 1, 2c, 2d) checked against the literal DDL.
$src = (string) @file_get_contents(MIST_ROOT . '/install/install.php');
preg_match_all(
    '/\$table = \'(\w+)\';\s*if \(!\$DB->tableExists\(\$table\)\) \{\s*\$DB->doQuery\("CREATE TABLE `\$table` \((.*?)\) ENGINE/s',
    $src,
    $tables,
    PREG_SET_ORDER
);
$names = array_column($tables, 1);
check('install creates the sites table', in_array('glpi_plugin_mist_sites', $names, true));
check('install creates the devices table', in_array('glpi_plugin_mist_devices', $names, true));

$cols_of = [];
foreach ($tables as [, $table, $body]) {
    check("{$table}: no DATETIME column", stripos($body, 'DATETIME') === false);
    preg_match_all('/^\s*`(\w+)`\s+([^,\n]+)/m', $body, $cols, PREG_SET_ORDER);
    foreach ($cols as [, $col, $type]) {
        $cols_of[$table][$col] = trim($type);
        if ($col === 'id' || str_ends_with($col, '_id')) {
            check("{$table}.{$col} is INT UNSIGNED", (bool) preg_match('/^INT UNSIGNED\b/i', trim($type)), trim($type));
        }
        if (str_ends_with($col, '_key')) {
            check("{$table}.{$col} external id is VARCHAR", stripos($type, 'VARCHAR') === 0);
        }
    }
}
$devices = $cols_of['glpi_plugin_mist_devices'] ?? [];
foreach (['device_key', 'mac', 'serial', 'name', 'hostname', 'model', 'sku', 'device_type', 'site_key', 'ip_address', 'firmware', 'status', 'uptime_seconds', 'mist_last_seen', 'notes', 'status_synced_at', 'itemtype', 'items_id', 'match_state', 'match_source', 'review_reason', 'is_adopted', 'adoption_diff', 'signals', 'is_manual', 'is_missing', 'missing_since', 'last_error', 'last_sync', 'date_creation', 'date_mod'] as $c) {
    check("devices.{$c} exists", isset($devices[$c]));
}
$sites = $cols_of['glpi_plugin_mist_sites'] ?? [];
foreach (['site_key', 'name', 'address', 'timezone', 'entities_id', 'locations_id', 'is_missing', 'last_seen', 'date_creation', 'date_mod'] as $c) {
    check("sites.{$c} exists", isset($sites[$c]));
}
check('devices.device_key is UNIQUE', (bool) preg_match('/UNIQUE KEY `device_key` \(`device_key`\)/', $src));
check('sites.site_key is UNIQUE', (bool) preg_match('/UNIQUE KEY `site_key` \(`site_key`\)/', $src));
check('cron registered in CLI mode', str_contains($src, "CronTask::register(Cron::class, 'DeviceSync'") && str_contains($src, 'CronTask::MODE_EXTERNAL'));
check('cron frequency from config', str_contains($src, 'Config::syncSeconds()'));
check('AutoUpdateSystem "Juniper Mist" ensured', str_contains($src, "define('MIST_AUTOUPDATE_NAME', 'Juniper Mist')") && str_contains($src, 'AutoUpdateSystem'));
check('item-type defaults only fill empty keys', str_contains($src, "Config::get(\$key) === ''"));

$un = (string) @file_get_contents(MIST_ROOT . '/install/uninstall.php');
check('uninstall drops both tables', str_contains($un, 'glpi_plugin_mist_devices') && str_contains($un, 'glpi_plugin_mist_sites'));
check('uninstall keeps the AutoUpdateSystem row (assets still reference it)', !str_contains($un, 'AutoUpdateSystem'));

done();
```

- [ ] **Step 2: Run to verify it fails**

Run: `C:/php/php.exe tests/schema_test.php`
Expected: FAIL lines (`install creates the sites table` …).

- [ ] **Step 3: Implement**

`install/install.php`:
```php
<?php

use GlpiPlugin\Mist\Assets\ItemtypeMap;
use GlpiPlugin\Mist\Config;
use GlpiPlugin\Mist\Cron;
use GlpiPlugin\Mist\CustomAssets;
use GlpiPlugin\Mist\RightDefinition;
use GlpiPlugin\Mist\RightSeeder;

define('MIST_AUTOUPDATE_NAME', 'Juniper Mist');

function plugin_mist_install()
{
    global $DB;

    $charset   = DBConnection::getDefaultCharset();
    $collation = DBConnection::getDefaultCollation();

    // Suite schema rules (hub §4): keys INT UNSIGNED; Mist ids are VARCHAR *_key;
    // dates TIMESTAMP only.
    $table = 'glpi_plugin_mist_sites';
    if (!$DB->tableExists($table)) {
        $DB->doQuery("CREATE TABLE `$table` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `site_key` VARCHAR(64) NOT NULL DEFAULT '',
            `name` VARCHAR(255) NOT NULL DEFAULT '',
            `address` TEXT NULL,
            `timezone` VARCHAR(64) NOT NULL DEFAULT '',
            `entities_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `locations_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `is_missing` TINYINT NOT NULL DEFAULT 0,
            `last_seen` TIMESTAMP NULL DEFAULT NULL,
            `date_creation` TIMESTAMP NULL DEFAULT NULL,
            `date_mod` TIMESTAMP NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `site_key` (`site_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation");
    }

    $table = 'glpi_plugin_mist_devices';
    if (!$DB->tableExists($table)) {
        $DB->doQuery("CREATE TABLE `$table` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `device_key` VARCHAR(64) NOT NULL DEFAULT '',
            `mac` VARCHAR(17) NOT NULL DEFAULT '',
            `serial` VARCHAR(255) NOT NULL DEFAULT '',
            `name` VARCHAR(255) NOT NULL DEFAULT '',
            `hostname` VARCHAR(255) NOT NULL DEFAULT '',
            `model` VARCHAR(255) NOT NULL DEFAULT '',
            `sku` VARCHAR(255) NOT NULL DEFAULT '',
            `device_type` VARCHAR(16) NOT NULL DEFAULT '',
            `site_key` VARCHAR(64) NOT NULL DEFAULT '',
            `ip_address` VARCHAR(45) NOT NULL DEFAULT '',
            `firmware` VARCHAR(64) NOT NULL DEFAULT '',
            `status` VARCHAR(16) NOT NULL DEFAULT '',
            `uptime_seconds` INT UNSIGNED NULL DEFAULT NULL,
            `mist_last_seen` TIMESTAMP NULL DEFAULT NULL,
            `notes` TEXT NULL,
            `status_synced_at` TIMESTAMP NULL DEFAULT NULL,
            `itemtype` VARCHAR(255) NOT NULL DEFAULT '',
            `items_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `match_state` VARCHAR(16) NOT NULL DEFAULT 'pending',
            `match_source` VARCHAR(16) NOT NULL DEFAULT '',
            `review_reason` VARCHAR(32) NOT NULL DEFAULT '',
            `is_adopted` TINYINT NOT NULL DEFAULT 0,
            `adoption_diff` TEXT NULL,
            `signals` TEXT NULL,
            `is_manual` TINYINT NOT NULL DEFAULT 0,
            `is_missing` TINYINT NOT NULL DEFAULT 0,
            `missing_since` TIMESTAMP NULL DEFAULT NULL,
            `last_error` TEXT NULL,
            `last_sync` TIMESTAMP NULL DEFAULT NULL,
            `date_creation` TIMESTAMP NULL DEFAULT NULL,
            `date_mod` TIMESTAMP NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `device_key` (`device_key`),
            KEY `mac` (`mac`),
            KEY `serial` (`serial`),
            KEY `item` (`itemtype`, `items_id`),
            KEY `match_state` (`match_state`),
            KEY `site_key` (`site_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation");
    }

    Config::setDefaults();

    // "Juniper Mist" AutoUpdateSystem marks the assets this plugin owns (guardrail 1/2).
    $aus  = new AutoUpdateSystem();
    $rows = $aus->find(['name' => MIST_AUTOUPDATE_NAME], [], 1);
    $aus_id = $rows !== [] ? (int) array_key_first($rows) : (int) $aus->add(['name' => MIST_AUTOUPDATE_NAME, 'comment' => 'Assets created/updated by the mist plugin']);
    Config::set(['autoupdatesystems_id' => (string) $aus_id]);

    // D7 defaults, only for keys an admin has not set (setDefaults never touches stored values,
    // and an admin's explicit choice must survive every --force upgrade).
    foreach (ItemtypeMap::defaults(CustomAssets::definitions()) as $type => $itemtype) {
        $key = ItemtypeMap::configKey($type);
        if (Config::get($key) === '' && $itemtype !== '') {
            Config::set([$key => $itemtype]);
        }
    }

    $new_rights = array_values(array_diff(
        RightDefinition::names(),
        array_keys(ProfileRight::getAllPossibleRights())
    ));
    if ($new_rights !== []) {
        ProfileRight::addProfileRights($new_rights);
    }

    // All profiles from the DB - never $_SESSION (a CLI install has none).
    $profiles = [];
    foreach ($DB->request(['SELECT' => ['id', 'interface'], 'FROM' => 'glpi_profiles']) as $row) {
        $profiles[(int) $row['id']] = ['interface' => (string) $row['interface'], 'config' => 0, 'computer' => 0];
    }
    foreach ($DB->request([
        'SELECT' => ['profiles_id', 'name', 'rights'],
        'FROM'   => 'glpi_profilerights',
        'WHERE'  => ['name' => ['config', 'computer']],
    ]) as $row) {
        $pid = (int) $row['profiles_id'];
        if (isset($profiles[$pid])) {
            $profiles[$pid][$row['name']] = (int) $row['rights'];
        }
    }
    foreach (RightSeeder::plan($new_rights, $profiles) as $pid => $rights) {
        ProfileRight::updateProfileRights($pid, $rights);
    }

    // CLI mode on purpose (hub §4: run mode is per task). Frequency = asset_sync_days (D20).
    CronTask::register(Cron::class, 'DeviceSync', Config::syncSeconds(), [
        'mode'    => CronTask::MODE_EXTERNAL,
        'state'   => CronTask::STATE_WAITING,
        'comment' => 'Juniper Mist: import/update assets from Mist inventory',
    ]);

    return true;
}
```

`install/uninstall.php`:
```php
<?php

use GlpiPlugin\Mist\Config;
use GlpiPlugin\Mist\RightDefinition;

function plugin_mist_uninstall()
{
    global $DB;

    foreach (['glpi_plugin_mist_devices', 'glpi_plugin_mist_sites'] as $table) {
        if ($DB->tableExists($table)) {
            $DB->doQuery("DROP TABLE `$table`");
        }
    }

    ProfileRight::deleteProfileRights(RightDefinition::names());
    \Config::deleteConfigurationValues(Config::CONTEXT, array_keys(Config::DEFAULTS));
    CronTask::unregister('mist');

    // The "Juniper Mist" update-source row stays on purpose: assets keep referencing it.
    return true;
}
```

- [ ] **Step 4: Run tests**

Run: `C:/php/php.exe tests/schema_test.php; C:/php/php.exe -l install/install.php; C:/php/php.exe -l install/uninstall.php`
Expected: `ALL PASS`; no syntax errors. (`Cron` is created in Task 11; the `use` is resolved only at runtime.)

- [ ] **Step 5: Commit** — `feat: sites/devices schema, AutoUpdateSystem, item-type defaults, rights seeding, cron`

---

### Task 5: Mist client (GET only, ext-curl, GLPI proxy)

**Files:**
- Create: `src/Mist/ClientException.php`, `src/Mist/MistSource.php`, `src/Mist/Client.php`
- Create: `tests/fixtures/mist_stub.php`
- Test: `tests/client_test.php`

**Interfaces:**
- Consumes: nothing from earlier tasks.
- Produces:
  - `interface MistSource { public function sites(): array; public function inventory(): array; public function stats(): array; }` — each returns a **raw list** of decoded JSON objects (arrays) from all pages.
  - `final class Client implements MistSource` with `__construct(string $host, string $token, string $org_key, ?callable $transport = null, array $proxy = [], int $timeout = 30, int $page_limit = 1000)`, `self(): array` (decoded `/self`), `orgPrivileges(array $self): list<array{org_id:string,name:string,role:string,scope:string}>`, `static proxyFromGlpi(array $cfg): array{host?:string,port?:int,userpwd?:string}`.
  - Transport signature: `callable(string $url, array<string,string> $headers, array $proxy): array{status:int, body:string, headers: array<string,string>}`; **always GET**.
  - `ClientException` messages never contain the token.

- [ ] **Step 1: Write the stub server**

`tests/fixtures/mist_stub.php`:
```php
<?php

// Router for `php -S` in client_test.php: records the request, answers like Mist.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? (function_exists('getallheaders') ? (getallheaders()['Authorization'] ?? null) : null);
file_put_contents(getenv('MIST_STUB_LOG'), json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'path'   => $path,
    'query'  => $_GET,
    'auth'   => $auth,
]) . "\n", FILE_APPEND);

if ($auth !== 'Token GOODTOKEN') {
    http_response_code(401);
    header('Content-Type: application/json');
    echo '{"detail":"Invalid token."}';
    return true;
}
if ($path === '/api/v1/self') {
    header('Content-Type: application/json');
    echo '{"name":"t","privileges":[{"scope":"org","org_id":"o1","name":"ORG-A","role":"read"},{"scope":"orgsites","org_id":"o1","name":"ORG-A","role":"write"}]}';
    return true;
}
if ($path === '/api/v1/orgs/o1/inventory') {
    // Two pages of 2 + 1 rows with limit=2.
    $page = (int) ($_GET['page'] ?? 1);
    header('Content-Type: application/json');
    header('X-Page-Total: 3');
    echo $page === 1 ? '[{"id":"d1","mac":"aa"},{"id":"d2","mac":"bb"}]' : '[{"id":"d3","mac":"cc"}]';
    return true;
}
if ($path === '/api/v1/orgs/o1/sites') {
    header('Content-Type: application/json');
    echo '{"not":"a list"}';
    return true;
}
if ($path === '/api/v1/orgs/o1/stats/devices') {
    header('Content-Type: application/json');
    echo 'this is not json';
    return true;
}
http_response_code(404);
header('Content-Type: text/html');
echo "<!doctype html><html><body><h1>Not Found</h1></body></html>";
return true;
```

- [ ] **Step 2: Write the failing test**

`tests/client_test.php`:
```php
<?php

// Talks real HTTP (ext-curl) to a local stub. The offline PHP has curl unloaded, so this
// suite re-runs itself with it loaded.
if (!extension_loaded('curl')) {
    $ext = dirname(PHP_BINARY) . '/ext';
    passthru(escapeshellarg(PHP_BINARY) . ' -d extension_dir=' . escapeshellarg($ext) . ' -d extension=curl ' . escapeshellarg(__FILE__), $code);
    exit($code);
}

require __DIR__ . '/bootstrap.php';
load_src('Mist/ClientException', 'Mist/MistSource', 'Mist/Client');

use GlpiPlugin\Mist\Mist\Client;
use GlpiPlugin\Mist\Mist\ClientException;

$src = (string) file_get_contents(MIST_ROOT . '/src/Mist/Client.php');
check('client does not depend on Guzzle', !str_contains($src, 'GuzzleHttp'));
check('client never sets a non-GET method', !preg_match('/CURLOPT_(POST|PUT|CUSTOMREQUEST|UPLOAD)/', $src));
$methods = array_map(static fn ($m) => $m->getName(), (new ReflectionClass(Client::class))->getMethods(ReflectionMethod::IS_PUBLIC));
check('client has no write methods', array_filter($methods, static fn ($m) => preg_match('/^(post|put|patch|delete|ack|update|create)/i', $m)) === []);

// proxyFromGlpi is pure.
check('no proxy configured = []', Client::proxyFromGlpi(['proxy_name' => '']) === []);
check('proxy host/port', Client::proxyFromGlpi(['proxy_name' => 'px', 'proxy_port' => '3128', 'proxy_user' => '']) === ['host' => 'px', 'port' => 3128]);

$port = 18500 + random_int(0, 499);
$log  = tempnam(sys_get_temp_dir(), 'mist');
$env  = array_merge(getenv(), ['MIST_STUB_LOG' => $log]);
$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__ . '/fixtures/mist_stub.php'],
    [1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']],
    $pipes,
    null,
    $env
);
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
    usleep(100000);
}
$requests = static function () use ($log): array {
    return array_map(static fn ($l) => json_decode($l, true), array_filter(explode("\n", (string) file_get_contents($log))));
};

try {
    $base = "http://127.0.0.1:{$port}";
    $c = new Client($base, 'GOODTOKEN', 'o1', null, [], 10, 2);

    $self = $c->self();
    $privs = $c->orgPrivileges($self);
    check('self parsed', ($self['name'] ?? '') === 't');
    check('org privileges listed with roles', count($privs) === 2 && $privs[0]['role'] === 'read' && $privs[1]['role'] === 'write');

    file_put_contents($log, '');
    $rows = $c->inventory();
    $seen = $requests();
    check('inventory follows pages until a short page', count($rows) === 3 && $rows[2]['id'] === 'd3');
    check('pages requested with limit and page', ($seen[0]['query'] ?? []) === ['limit' => '2', 'page' => '1'] && ($seen[1]['query']['page'] ?? '') === '2');
    check('every request is GET', array_unique(array_column($seen, 'method')) === ['GET']);
    check('token sent as Authorization: Token', ($seen[0]['auth'] ?? '') === 'Token GOODTOKEN');

    try {
        $c->sites();
        check('JSON object where a list is expected is failure', false);
    } catch (ClientException $e) {
        check('JSON object where a list is expected is failure', str_contains($e->getMessage(), 'unexpected shape'));
    }
    try {
        $c->stats();
        check('non-JSON body is failure', false);
    } catch (ClientException $e) {
        check('non-JSON body is failure', str_contains($e->getMessage(), 'not JSON'));
    }
    try {
        (new Client($base, 'GOODTOKEN', 'nope', null, [], 10, 2))->inventory();
        check('html 404 is failure', false);
    } catch (ClientException $e) {
        check('html 404 is failure', str_contains($e->getMessage(), 'HTTP 404'));
    }
    try {
        (new Client($base, 'BADSECRET', 'o1', null, [], 10, 2))->self();
        check('401 is failure', false);
    } catch (ClientException $e) {
        check('401 is failure with Mist detail', str_contains($e->getMessage(), '401') && str_contains($e->getMessage(), 'Invalid token'));
        check('token never in message', !str_contains($e->getMessage(), 'BADSECRET'));
    }
} finally {
    proc_terminate($server);
    proc_close($server);
    @unlink($log);
}

try {
    (new Client("http://127.0.0.1:{$port}", 'GOODTOKEN', 'o1', null, [], 2, 2))->self();
    check('connection failure throws ClientException', false);
} catch (ClientException $e) {
    check('connection failure throws ClientException without token', !str_contains($e->getMessage(), 'GOODTOKEN'));
}

try {
    (new Client('', 'GOODTOKEN', 'o1'))->inventory();
    check('missing host is failure', false);
} catch (ClientException $e) {
    check('missing host is failure', str_contains($e->getMessage(), 'not configured'));
}
try {
    (new Client("http://127.0.0.1:{$port}", 'GOODTOKEN', ''))->inventory();
    check('missing org is failure', false);
} catch (ClientException $e) {
    check('missing org is failure', str_contains($e->getMessage(), 'organisation'));
}

done();
```

- [ ] **Step 3: Run to verify it fails**

Run: `C:/php/php.exe tests/client_test.php`
Expected: fatal, `src/Mist/ClientException.php` not found.

- [ ] **Step 4: Implement**

`src/Mist/ClientException.php`:
```php
<?php

namespace GlpiPlugin\Mist\Mist;

/** Any failure talking to Mist. Messages never contain the token. */
final class ClientException extends \RuntimeException
{
}
```

`src/Mist/MistSource.php`:
```php
<?php

namespace GlpiPlugin\Mist\Mist;

/** What DeviceSync reads from Mist. Each method returns every page, or throws. */
interface MistSource
{
    /** @return list<array<string, mixed>> */
    public function sites(): array;

    /** @return list<array<string, mixed>> */
    public function inventory(): array;

    /** @return list<array<string, mixed>> */
    public function stats(): array;
}
```

`src/Mist/Client.php`:
```php
<?php

namespace GlpiPlugin\Mist\Mist;

/**
 * The only place that talks HTTP to Mist. GET ONLY (spec D19): the current PGN token has
 * site-level write, and this plugin must never use it. ext-curl, not Guzzle (telegrambot's
 * bundled Guzzle 6 breaks GLPI's Guzzle 7, hub §7 2026-10-01). Proxy = GLPI core settings.
 */
final class Client implements MistSource
{
    /** @var callable(string, array<string, string>, array<string, mixed>): array{status: int, body: string, headers: array<string, string>} */
    private $transport;

    /**
     * @param string $host  "api.ac2.mist.com", or a full base URL (tests use http://127.0.0.1:port)
     * @param array{host?: string, port?: int, userpwd?: string} $proxy
     */
    public function __construct(
        private string $host,
        private string $token,
        private string $org_key,
        ?callable $transport = null,
        private array $proxy = [],
        private int $timeout = 30,
        private int $page_limit = 1000,
    ) {
        $this->transport = $transport ?? $this->curlTransport(...);
    }

    /** Pure. @param array<string, mixed> $cfg $CFG_GLPI */
    public static function proxyFromGlpi(array $cfg): array
    {
        $name = trim((string) ($cfg['proxy_name'] ?? ''));
        if ($name === '') {
            return [];
        }
        $out = ['host' => $name, 'port' => (int) ($cfg['proxy_port'] ?? 0)];
        $user = (string) ($cfg['proxy_user'] ?? '');
        if ($user !== '') {
            $pass = (string) ($cfg['proxy_passwd_clear'] ?? '');
            $out['userpwd'] = rawurlencode($user) . ':' . rawurlencode($pass);
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public function self(): array
    {
        $data = $this->getJson('/api/v1/self');
        if (array_is_list($data)) {
            throw new ClientException('Mist /self has an unexpected shape');
        }
        return $data;
    }

    /**
     * @param array<string, mixed> $self
     * @return list<array{org_id: string, name: string, role: string, scope: string}>
     */
    public function orgPrivileges(array $self): array
    {
        $out = [];
        foreach ((array) ($self['privileges'] ?? []) as $p) {
            if (is_array($p) && in_array($p['scope'] ?? '', ['org', 'orgsites'], true)) {
                $out[] = [
                    'org_id' => (string) ($p['org_id'] ?? ''),
                    'name'   => (string) ($p['name'] ?? ''),
                    'role'   => (string) ($p['role'] ?? ''),
                    'scope'  => (string) $p['scope'],
                ];
            }
        }
        return $out;
    }

    public function sites(): array
    {
        return $this->getAllPages('/api/v1/orgs/' . rawurlencode($this->org()) . '/sites', []);
    }

    public function inventory(): array
    {
        return $this->getAllPages('/api/v1/orgs/' . rawurlencode($this->org()) . '/inventory', []);
    }

    public function stats(): array
    {
        return $this->getAllPages('/api/v1/orgs/' . rawurlencode($this->org()) . '/stats/devices', ['type' => 'all']);
    }

    private function org(): string
    {
        if ($this->org_key === '') {
            throw new ClientException('Mist organisation is not set (Setup > Juniper Mist > Test connection)');
        }
        return $this->org_key;
    }

    /**
     * Follows `page` until a page shorter than the limit. A failure on ANY page throws:
     * a partial list must never reach DeviceSync (hub §4).
     *
     * @param array<string, string> $query
     * @return list<array<string, mixed>>
     */
    private function getAllPages(string $path, array $query): array
    {
        $all = [];
        for ($page = 1; $page <= 100; $page++) {
            $rows = $this->getJson($path, $query + ['limit' => (string) $this->page_limit, 'page' => (string) $page]);
            if (!array_is_list($rows)) {
                throw new ClientException("Mist {$path} has an unexpected shape (expected a list)");
            }
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    throw new ClientException("Mist {$path} has an unexpected shape (row is not an object)");
                }
                $all[] = $row;
            }
            if (count($rows) < $this->page_limit) {
                return $all;
            }
        }
        throw new ClientException("Mist {$path} returned more than 100 pages; refusing a partial list");
    }

    /**
     * @param array<string, string> $query
     * @return array<mixed>
     */
    private function getJson(string $path, array $query = []): array
    {
        if ($this->host === '' || $this->token === '') {
            throw new ClientException('Mist host or API token is not configured');
        }
        $base = str_contains($this->host, '://') ? rtrim($this->host, '/') : 'https://' . $this->host;
        $url  = $base . $path . ($query !== [] ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : '');
        try {
            $response = ($this->transport)($url, ['Authorization' => 'Token ' . $this->token, 'Accept' => 'application/json'], $this->proxy);
        } catch (ClientException $e) {
            throw new ClientException($this->redact($e->getMessage()));
        } catch (\Throwable $e) {
            throw new ClientException($this->redact(sprintf('Mist %s failed: %s', $path, $e->getMessage())));
        }
        $data = json_decode($response['body'], true);
        if ($response['status'] < 200 || $response['status'] >= 300) {
            $detail = is_array($data) && is_scalar($data['detail'] ?? null) ? ': ' . $data['detail'] : '';
            throw new ClientException($this->redact(sprintf('Mist %s answered HTTP %d%s', $path, $response['status'], $detail)));
        }
        if (!is_array($data)) {
            throw new ClientException("Mist {$path} response is not JSON");
        }
        return $data;
    }

    private function redact(string $text): string
    {
        return $this->token === '' ? $text : str_replace($this->token, '***', $text);
    }

    /**
     * @param array<string, string> $headers
     * @param array{host?: string, port?: int, userpwd?: string} $proxy
     * @return array{status: int, body: string, headers: array<string, string>}
     */
    private function curlTransport(string $url, array $headers, array $proxy): array
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $ch = curl_init($url);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPGET        => true,
            CURLOPT_HTTPHEADER     => $lines,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => min(10, $this->timeout),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
        ];
        if (($proxy['host'] ?? '') !== '') {
            $opts[CURLOPT_PROXY]     = $proxy['host'];
            $opts[CURLOPT_PROXYPORT] = (int) ($proxy['port'] ?? 0);
            if (($proxy['userpwd'] ?? '') !== '') {
                $opts[CURLOPT_PROXYUSERPWD] = $proxy['userpwd'];
            }
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        if ($body === false) {
            $error = curl_error($ch);
            curl_close($ch);
            throw new \RuntimeException($error);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $status, 'body' => (string) $body, 'headers' => []];
    }
}
```

Note for `proxyFromGlpi`: GLPI stores `proxy_passwd` encrypted. The caller (Task 11) passes `['proxy_passwd_clear' => (new \GLPIKey())->decrypt($CFG_GLPI['proxy_passwd'])] + $CFG_GLPI`, so the pure function never touches GLPIKey.

- [ ] **Step 5: Run tests**

Run: `C:/php/php.exe tests/client_test.php`
Expected: `ALL PASS`.

- [ ] **Step 6: Regression check — see it red**

Temporarily remove the `if (!is_array($data))` block in `getJson()`, run the test, and confirm `non-JSON body is failure` FAILs. Restore and re-run to green.

- [ ] **Step 7: Commit** — `feat: GET-only Mist client with paging, error shapes, GLPI proxy`

---

### Task 6: Parsers — sites, inventory + stats merge

**Files:**
- Create: `src/Mist/Parsers.php`
- Test: `tests/parsers_test.php`

**Interfaces:**
- Consumes: `ClientException` (Task 5).
- Produces (all pure, static on `GlpiPlugin\Mist\Mist\Parsers`):
  - `sites(list<array> $raw): list<array{site_key:string, name:string, address:string, timezone:string}>` — rows without `id` skipped.
  - `devices(list<array> $inventory, list<array> $stats): array{devices: list<Device>, skipped: int}` where `Device` = `array{device_key:string, mac:string, serial:string, name:string, hostname:string, model:string, sku:string, device_type:string, site_key:string, ip_address:string, firmware:string, status:string, uptime_seconds:?int, mist_last_seen:?string, notes:string}`. Stats are matched by `id`, falling back to `mac`. `device_type` is `ap`/`switch`/`gateway` or `''`. `name` = inventory `name` → stats `name` → `hostname` → MAC.
  - `normaliseMac(string $mac): string` → 12 lowercase hex or `''`; `glpiMac(string $mac12): string` → `aa:bb:cc:dd:ee:ff` or `''`.
  - `timestamp(mixed $epoch): ?string` → `'Y-m-d H:i:s'` for 1970-01-02 ≤ t < 2038-01-19, else `null` (hub §4 2e).
- Throws `ClientException` when the inventory is non-empty but **no** row has an `id` (a shape change must never read as "0 devices").

- [ ] **Step 1: Write the failing test**

`tests/parsers_test.php`:
```php
<?php

require __DIR__ . '/bootstrap.php';
load_src('Mist/ClientException', 'Mist/Parsers');

use GlpiPlugin\Mist\Mist\ClientException;
use GlpiPlugin\Mist\Mist\Parsers;

// Shapes copied from the 2026-10-03 production probe (values anonymised).
$inventory = [
    ['id' => '00000000-0000-0000-1000-aabbccddee01', 'mac' => 'aabbccddee01', 'serial' => 'A0001', 'model' => 'AP43', 'type' => 'ap', 'name' => 'AP27 - Gedung A', 'site_id' => 's1', 'connected' => true, 'version' => '0.12.27458', 'sku' => 'AP43-WW'],
    ['id' => '00000000-0000-0000-1000-aabbccddee02', 'mac' => 'AA:BB:CC:DD:EE:02', 'serial' => 'S0002', 'model' => 'EX4100-24P', 'type' => 'switch', 'hostname' => 'sw-bks2', 'site_id' => 's1', 'connected' => false],
    ['id' => '00000000-0000-0000-1000-aabbccddee03', 'mac' => 'aabbccddee03', 'serial' => 'G0003', 'model' => 'SRX300', 'type' => 'gateway', 'site_id' => 's2', 'connected' => true],
    ['mac' => 'aabbccddee04', 'serial' => 'X'], // no id: skipped
];
$stats = [
    ['id' => '00000000-0000-0000-1000-aabbccddee01', 'mac' => 'aabbccddee01', 'ip' => '10.1.2.3', 'version' => '0.12.27458', 'status' => 'connected', 'uptime' => 2295628, 'last_seen' => 1790985933, 'notes' => 'R. PANEL LT.1'],
    // the switch has no stats at all (6 such switches in production)
    ['id' => 'zzz', 'mac' => 'aabbccddee03', 'ip' => '10.9.9.9', 'status' => 'connected', 'uptime' => 10, 'last_seen' => 99999999999], // matched by MAC, bad epoch
];

$r = Parsers::devices($inventory, $stats);
$byKey = array_column($r['devices'], null, 'mac');
check('rows without id skipped and counted', count($r['devices']) === 3 && $r['skipped'] === 1);

$ap = $byKey['aabbccddee01'];
check('ap type', $ap['device_type'] === 'ap');
check('ap ip/firmware from stats', $ap['ip_address'] === '10.1.2.3' && $ap['firmware'] === '0.12.27458');
check('ap uptime seconds', $ap['uptime_seconds'] === 2295628);
check('ap last_seen converted', $ap['mist_last_seen'] === date('Y-m-d H:i:s', 1790985933));
check('ap notes kept', $ap['notes'] === 'R. PANEL LT.1');
check('ap name from inventory', $ap['name'] === 'AP27 - Gedung A');

$sw = $byKey['aabbccddee02'];
check('mac normalised from colon form', $sw['mac'] === 'aabbccddee02');
check('stats-less device: name falls back to hostname', $sw['name'] === 'sw-bks2');
check('stats-less device: empty ip/firmware, null uptime', $sw['ip_address'] === '' && $sw['firmware'] === '' && $sw['uptime_seconds'] === null);
check('stats-less device: status from inventory connected flag', $sw['status'] === 'disconnected');

$gw = $byKey['aabbccddee03'];
check('stats matched by MAC when id differs', $gw['ip_address'] === '10.9.9.9');
check('epoch beyond 2038 stored as null', $gw['mist_last_seen'] === null);
check('gateway type', $gw['device_type'] === 'gateway');

$weird = Parsers::devices([['id' => 'i', 'mac' => 'aabbccddee09', 'type' => 'router']], []);
check('unknown type becomes empty', $weird['devices'][0]['device_type'] === '');
check('name falls back to MAC', $weird['devices'][0]['name'] === 'aabbccddee09');

try {
    Parsers::devices([['foo' => 'bar'], ['baz' => 1]], []);
    check('inventory without any id is failure', false);
} catch (ClientException $e) {
    check('inventory without any id is failure', true);
}
check('empty inventory is valid (empty org)', Parsers::devices([], [])['devices'] === []);

check('normaliseMac rejects junk', Parsers::normaliseMac('zz:zz') === '' && Parsers::normaliseMac('AA-BB-CC-DD-EE-FF') === 'aabbccddeeff');
check('glpiMac', Parsers::glpiMac('aabbccddeeff') === 'aa:bb:cc:dd:ee:ff' && Parsers::glpiMac('') === '');
check('timestamp before 1970-01-02 is null', Parsers::timestamp(0) === null && Parsers::timestamp(-5) === null);
check('timestamp non-numeric is null', Parsers::timestamp('x') === null && Parsers::timestamp(null) === null);

$s = Parsers::sites([['id' => 's1', 'name' => 'HQ', 'address' => 'Jl. X', 'timezone' => 'Asia/Jakarta'], ['name' => 'no id']]);
check('sites parsed, rows without id skipped', count($s) === 1 && $s[0] === ['site_key' => 's1', 'name' => 'HQ', 'address' => 'Jl. X', 'timezone' => 'Asia/Jakarta']);

done();
```

- [ ] **Step 2: Run to verify it fails**

Run: `C:/php/php.exe tests/parsers_test.php`
Expected: fatal, `src/Mist/Parsers.php` not found.

- [ ] **Step 3: Implement**

`src/Mist/Parsers.php`:
```php
<?php

namespace GlpiPlugin\Mist\Mist;

/**
 * Mist JSON rows -> normalised arrays. Pure. Field names verified on production 2026-10-03:
 * inventory {id, mac, serial, model, type, name, hostname, site_id, connected, version, sku},
 * stats {id, mac, ip, version, status, uptime (s), last_seen (epoch s), notes}.
 */
final class Parsers
{
    public const DEVICE_TYPES = ['ap', 'switch', 'gateway'];

    /** @param list<array<string, mixed>> $raw */
    public static function sites(array $raw): array
    {
        $out = [];
        foreach ($raw as $row) {
            $id = self::str($row, 'id');
            if ($id === '') {
                continue;
            }
            $out[] = [
                'site_key' => $id,
                'name'     => self::str($row, 'name'),
                'address'  => self::str($row, 'address'),
                'timezone' => self::str($row, 'timezone'),
            ];
        }
        return $out;
    }

    /**
     * @param list<array<string, mixed>> $inventory
     * @param list<array<string, mixed>> $stats
     * @return array{devices: list<array<string, mixed>>, skipped: int}
     */
    public static function devices(array $inventory, array $stats): array
    {
        $by_id = $by_mac = [];
        foreach ($stats as $s) {
            $id = self::str($s, 'id');
            if ($id !== '') {
                $by_id[$id] = $s;
            }
            $mac = self::normaliseMac(self::str($s, 'mac'));
            if ($mac !== '') {
                $by_mac[$mac] = $s;
            }
        }

        $devices = [];
        $skipped = 0;
        foreach ($inventory as $row) {
            $id  = self::str($row, 'id');
            $mac = self::normaliseMac(self::str($row, 'mac'));
            if ($id === '' || $mac === '') {
                $skipped++;
                continue;
            }
            $st   = $by_id[$id] ?? $by_mac[$mac] ?? [];
            $type = strtolower(self::str($row, 'type'));
            $connected = $row['connected'] ?? null;
            $status = self::str($st, 'status');
            if ($status === '' && is_bool($connected)) {
                $status = $connected ? 'connected' : 'disconnected';
            }
            $uptime = $st['uptime'] ?? null;
            $devices[] = [
                'device_key'     => $id,
                'mac'            => $mac,
                'serial'         => self::str($row, 'serial'),
                'name'           => self::firstNonEmpty([self::str($row, 'name'), self::str($st, 'name'), self::str($row, 'hostname'), $mac]),
                'hostname'       => self::str($row, 'hostname'),
                'model'          => self::str($row, 'model'),
                'sku'            => self::str($row, 'sku'),
                'device_type'    => in_array($type, self::DEVICE_TYPES, true) ? $type : '',
                'site_key'       => self::str($row, 'site_id'),
                'ip_address'     => self::str($st, 'ip'),
                'firmware'       => self::firstNonEmpty([self::str($st, 'version'), self::str($row, 'version')]),
                'status'         => $status,
                'uptime_seconds' => is_int($uptime) && $uptime >= 0 ? $uptime : null,
                'mist_last_seen' => self::timestamp($st['last_seen'] ?? null),
                'notes'          => self::str($st, 'notes'),
            ];
        }
        if ($inventory !== [] && $devices === []) {
            throw new ClientException('Mist inventory has an unexpected shape (no row has an id and a MAC)');
        }
        return ['devices' => $devices, 'skipped' => $skipped];
    }

    public static function normaliseMac(string $mac): string
    {
        $hex = strtolower((string) preg_replace('/[^0-9a-fA-F]/', '', $mac));
        return strlen($hex) === 12 ? $hex : '';
    }

    public static function glpiMac(string $mac12): string
    {
        $mac12 = self::normaliseMac($mac12);
        return $mac12 === '' ? '' : implode(':', str_split($mac12, 2));
    }

    /** TIMESTAMP range only (hub §4 2e); anything else is NULL = unknown. */
    public static function timestamp(mixed $epoch): ?string
    {
        if (!is_int($epoch) && !(is_string($epoch) && ctype_digit($epoch)) && !is_float($epoch)) {
            return null;
        }
        $t = (int) $epoch;
        if ($t < 86400 || $t >= 2147397248) {
            return null;
        }
        return date('Y-m-d H:i:s', $t);
    }

    /** @param array<string, mixed> $row */
    private static function str(array $row, string $key): string
    {
        $v = $row[$key] ?? '';
        return is_scalar($v) && !is_bool($v) ? trim((string) $v) : '';
    }

    /** @param list<string> $values */
    private static function firstNonEmpty(array $values): string
    {
        foreach ($values as $v) {
            if ($v !== '') {
                return $v;
            }
        }
        return '';
    }
}
```

- [ ] **Step 4: Run tests**

Run: `C:/php/php.exe tests/parsers_test.php`
Expected: `ALL PASS`.

- [ ] **Step 5: Commit** — `feat: Mist parsers (sites, inventory+stats merge, MAC, timestamps)`

---

### Task 7: Resolver — the 8 rules (pure)

**Files:**
- Create: `src/Matching/AssetLookup.php`, `src/Matching/Resolver.php`
- Test: `tests/resolver_test.php`

**Interfaces:**
- Consumes: `State` (Task 3).
- Produces:
  - `interface AssetLookup` with:
    - `bySerial(string $serial): list<Owner>`
    - `byMac(string $mac12): list<Owner>`
    - `nameOrIpTaken(string $name, string $ip): bool`
    - `linkState(string $itemtype, int $items_id): string` — `'live'|'trashed'|'gone'`
    - `owner(string $itemtype, int $items_id): ?Owner`

    where `Owner = array{itemtype:string, items_id:int, is_dynamic:bool, autoupdatesystems_id:int}`.
  - `final class Resolver` with `__construct(AssetLookup $lookup, int $mist_aus_id)` and `decide(array $device, bool $site_mapped, string $target_itemtype): array` returning `Decision = array{action: 'none'|'create'|'update', state: string, reason: string, source: string, itemtype: string, items_id: int, adopt: bool, unpin: bool}`.
  - `$device` keys used: `serial`, `mac`, `name`, `ip_address`, `itemtype`, `items_id`, `is_manual`, `match_source`.

Rule table (spec §6.3), first match wins:

| # | Condition | Decision |
|---|---|---|
| 1 | `!$site_mapped` | none / `site_unmapped`; keeps the stored link |
| 2 | `$target_itemtype === ''` | none / `review` / `itemtype_unset`; keeps the stored link |
| 3 | `is_manual` and the pinned asset is live | link to the pin (source `manual`); a pin onto another source's asset → none / `linked` / `other_source` (linked, never written) |
| 3b | `is_manual` and the pinned asset is in the trash | none / `trashed` |
| 3c | `is_manual` and the pinned asset is purged | `unpin = true`, continue with rule 5 |
| 4 | linked (`items_id > 0`) and live | link (source kept) |
| 4b | linked and trashed | none / `trashed` |
| 4c | linked and purged | continue with rule 5 (link dropped) |
| 5 | serial hits = 1 | link (source `serial`) |
| 5b | serial hits ≥ 2 | none / `review` / `serial_multi` |
| 6 | MAC hits = 1 / ≥ 2 | link (source `mac`) / `review` / `mac_multi` |
| 7 | name or IP taken | none / `review` / `name_ip_conflict` |
| 8 | otherwise | create / `linked` / source `created` |

"Link to owner" (rules 4, 5, 6):
- owner `is_dynamic` with another `autoupdatesystems_id` → none / `review` / `other_source`;
- owner ours (`is_dynamic` and `autoupdatesystems_id` = Mist) → update, `adopt = false`;
- otherwise (manual asset) → update, `adopt = true`.

- [ ] **Step 1: Write the failing test**

`tests/resolver_test.php`:
```php
<?php

require __DIR__ . '/bootstrap.php';
load_src('State', 'Matching/AssetLookup', 'Matching/Resolver');

use GlpiPlugin\Mist\Matching\AssetLookup;
use GlpiPlugin\Mist\Matching\Resolver;
use GlpiPlugin\Mist\State;

const MIST = 7;

final class FakeLookup implements AssetLookup
{
    public array $serial = [];
    public array $mac = [];
    public bool $taken = false;
    public array $state = [];   // "Itemtype#id" => live|trashed|gone
    public array $owners = [];  // "Itemtype#id" => Owner

    public function bySerial(string $serial): array { return $this->serial[$serial] ?? []; }
    public function byMac(string $mac12): array { return $this->mac[$mac12] ?? []; }
    public function nameOrIpTaken(string $name, string $ip): bool { return $this->taken; }
    public function linkState(string $itemtype, int $items_id): string { return $this->state["{$itemtype}#{$items_id}"] ?? 'gone'; }
    public function owner(string $itemtype, int $items_id): ?array { return $this->owners["{$itemtype}#{$items_id}"] ?? null; }
}

function owner(string $t, int $id, bool $dyn, int $aus): array
{
    return ['itemtype' => $t, 'items_id' => $id, 'is_dynamic' => $dyn, 'autoupdatesystems_id' => $aus];
}

$dev = ['serial' => 'S1', 'mac' => 'aabbccddee01', 'name' => 'sw1', 'ip_address' => '10.0.0.1', 'itemtype' => '', 'items_id' => 0, 'is_manual' => 0, 'match_source' => ''];
$NE = 'NetworkEquipment';

$l = new FakeLookup();
$r = new Resolver($l, MIST);

$d = $r->decide($dev, false, $NE);
check('1: unmapped site writes nothing', $d['action'] === 'none' && $d['state'] === State::SITE_UNMAPPED);
$d = $r->decide(['itemtype' => $NE, 'items_id' => 5] + $dev, false, $NE);
check('1: unmapped site keeps the stored link', $d['itemtype'] === $NE && $d['items_id'] === 5);

$d = $r->decide($dev, true, '');
check('2: empty itemtype -> review/itemtype_unset', $d['action'] === 'none' && $d['state'] === State::REVIEW && $d['reason'] === State::R_ITEMTYPE_UNSET);

// 3: manual pin
$l->state["{$NE}#9"] = 'live';
$l->owners["{$NE}#9"] = owner($NE, 9, false, 0);
$pinned = ['itemtype' => $NE, 'items_id' => 9, 'is_manual' => 1, 'match_source' => State::S_MANUAL] + $dev;
$l->serial['S1'] = [owner($NE, 1, false, 0), owner($NE, 2, false, 0)]; // would be serial_multi without the pin
$d = $r->decide($pinned, true, $NE);
check('3: manual pin wins over serial ambiguity', $d['action'] === 'update' && $d['items_id'] === 9 && $d['source'] === State::S_MANUAL);
check('3: pin onto a manual asset adopts', $d['adopt'] === true);
$l->owners["{$NE}#9"] = owner($NE, 9, true, 3);
$d = $r->decide($pinned, true, $NE);
check('3: pin onto another source links but never writes', $d['action'] === 'none' && $d['state'] === State::LINKED && $d['reason'] === State::R_OTHER_SOURCE && $d['items_id'] === 9);
$l->state["{$NE}#9"] = 'trashed';
$d = $r->decide($pinned, true, $NE);
check('3b: pinned asset in trash -> trashed, untouched', $d['action'] === 'none' && $d['state'] === State::TRASHED);
$l->state["{$NE}#9"] = 'gone';
$l->serial['S1'] = [owner($NE, 4, true, MIST)];
$d = $r->decide($pinned, true, $NE);
check('3c: purged pin is dropped and resolution continues', $d['unpin'] === true && $d['items_id'] === 4 && $d['source'] === State::S_SERIAL);

// 4: already linked
$l = new FakeLookup();
$r = new Resolver($l, MIST);
$linked = ['itemtype' => $NE, 'items_id' => 4, 'match_source' => State::S_CREATED] + $dev;
$l->state["{$NE}#4"] = 'live';
$l->owners["{$NE}#4"] = owner($NE, 4, true, MIST);
$d = $r->decide($linked, true, $NE);
check('4: linked & ours -> update, source kept, no adoption', $d['action'] === 'update' && $d['items_id'] === 4 && $d['source'] === State::S_CREATED && $d['adopt'] === false);
$l->state["{$NE}#4"] = 'trashed';
$d = $r->decide($linked, true, $NE);
check('4b: linked asset in trash -> trashed, never restored', $d['action'] === 'none' && $d['state'] === State::TRASHED);
$l->state["{$NE}#4"] = 'gone';
$d = $r->decide($linked, true, $NE);
check('4c: purged link -> resolution continues (here: create)', $d['action'] === 'create');

// 5: serial
$l = new FakeLookup();
$r = new Resolver($l, MIST);
$l->serial['S1'] = [owner($NE, 11, false, 0)];
$d = $r->decide($dev, true, $NE);
check('5: one serial hit on a manual asset -> adopt', $d['action'] === 'update' && $d['items_id'] === 11 && $d['adopt'] === true && $d['source'] === State::S_SERIAL);
$l->serial['S1'] = [owner($NE, 11, true, 3)];
$d = $r->decide($dev, true, $NE);
check('other source never adopted', $d['action'] === 'none' && $d['state'] === State::REVIEW && $d['reason'] === State::R_OTHER_SOURCE);
$l->serial['S1'] = [owner($NE, 11, true, MIST)];
$d = $r->decide($dev, true, $NE);
check('5: serial hit on our own asset (reinstall) -> update without adoption', $d['action'] === 'update' && $d['adopt'] === false);
$l->serial['S1'] = [owner($NE, 11, false, 0), owner('Glpi\\CustomAsset\\WirelessAsset', 3, false, 0)];
$d = $r->decide($dev, true, $NE);
check('5b: serial on two assets -> review/serial_multi', $d['action'] === 'none' && $d['reason'] === State::R_SERIAL_MULTI);

// 6: MAC
$l = new FakeLookup();
$r = new Resolver($l, MIST);
$l->mac['aabbccddee01'] = [owner($NE, 12, false, 0)];
$d = $r->decide(['serial' => ''] + $dev, true, $NE);
check('6: empty serial -> MAC hit adopts', $d['action'] === 'update' && $d['items_id'] === 12 && $d['source'] === State::S_MAC);
$l->mac['aabbccddee01'] = [owner($NE, 12, false, 0), owner($NE, 13, false, 0)];
$d = $r->decide($dev, true, $NE);
check('6b: MAC on two assets -> review/mac_multi', $d['reason'] === State::R_MAC_MULTI);

// 7 and 8
$l = new FakeLookup();
$r = new Resolver($l, MIST);
$l->taken = true;
$d = $r->decide($dev, true, $NE);
check('7: name/IP taken blocks create', $d['action'] === 'none' && $d['reason'] === State::R_NAME_IP);
$l->taken = false;
$d = $r->decide($dev, true, $NE);
check('8: nothing found -> create', $d['action'] === 'create' && $d['state'] === State::LINKED && $d['source'] === State::S_CREATED && $d['itemtype'] === $NE);

done();
```

- [ ] **Step 2: Run to verify it fails**

Run: `C:/php/php.exe tests/resolver_test.php`
Expected: fatal, `src/Matching/AssetLookup.php` not found.

- [ ] **Step 3: Implement**

`src/Matching/AssetLookup.php`:
```php
<?php

namespace GlpiPlugin\Mist\Matching;

/**
 * Read-only questions the Resolver asks about GLPI assets.
 * Owner = array{itemtype: string, items_id: int, is_dynamic: bool, autoupdatesystems_id: int}
 */
interface AssetLookup
{
    /** @return list<array{itemtype: string, items_id: int, is_dynamic: bool, autoupdatesystems_id: int}> live assets with this serial */
    public function bySerial(string $serial): array;

    /** @return list<array{itemtype: string, items_id: int, is_dynamic: bool, autoupdatesystems_id: int}> live assets owning a port with this MAC */
    public function byMac(string $mac12): array;

    /** True when a live asset of a mapped type has this name, or any live asset owns this IP. */
    public function nameOrIpTaken(string $name, string $ip): bool;

    /** @return 'live'|'trashed'|'gone' */
    public function linkState(string $itemtype, int $items_id): string;

    /** @return array{itemtype: string, items_id: int, is_dynamic: bool, autoupdatesystems_id: int}|null */
    public function owner(string $itemtype, int $items_id): ?array;
}
```

`src/Matching/Resolver.php`:
```php
<?php

namespace GlpiPlugin\Mist\Matching;

use GlpiPlugin\Mist\State;

/** Spec §6.3 rules 1-8, first match wins. Pure apart from the injected lookup. */
final class Resolver
{
    public function __construct(private AssetLookup $lookup, private int $mist_aus_id)
    {
    }

    /**
     * @param array<string, mixed> $device
     * @return array{action: string, state: string, reason: string, source: string, itemtype: string, items_id: int, adopt: bool, unpin: bool}
     */
    public function decide(array $device, bool $site_mapped, string $target_itemtype): array
    {
        $itemtype = (string) ($device['itemtype'] ?? '');
        $items_id = (int) ($device['items_id'] ?? 0);
        $source   = (string) ($device['match_source'] ?? '');
        $unpin    = false;

        if (!$site_mapped) {
            return self::d('none', State::SITE_UNMAPPED, '', $source, $itemtype, $items_id);
        }
        if ($target_itemtype === '') {
            return self::d('none', State::REVIEW, State::R_ITEMTYPE_UNSET, $source, $itemtype, $items_id);
        }

        if (!empty($device['is_manual']) && $items_id > 0) {
            $state = $this->lookup->linkState($itemtype, $items_id);
            if ($state === 'live') {
                $owner = $this->lookup->owner($itemtype, $items_id);
                if ($owner !== null && $this->isOtherSource($owner)) {
                    // A human pinned it: keep the link, but never write over another source.
                    return self::d('none', State::LINKED, State::R_OTHER_SOURCE, State::S_MANUAL, $itemtype, $items_id);
                }
                return self::d('update', State::LINKED, '', State::S_MANUAL, $itemtype, $items_id, $owner === null || !$this->isOurs($owner));
            }
            if ($state === 'trashed') {
                return self::d('none', State::TRASHED, '', State::S_MANUAL, $itemtype, $items_id);
            }
            $unpin = true;
        } elseif ($items_id > 0) {
            $state = $this->lookup->linkState($itemtype, $items_id);
            if ($state === 'live') {
                $owner = $this->lookup->owner($itemtype, $items_id) ?? ['itemtype' => $itemtype, 'items_id' => $items_id, 'is_dynamic' => true, 'autoupdatesystems_id' => $this->mist_aus_id];
                return $this->linkTo($owner, $source !== '' ? $source : State::S_CREATED);
            }
            if ($state === 'trashed') {
                return self::d('none', State::TRASHED, '', $source, $itemtype, $items_id);
            }
        }

        $serial = trim((string) ($device['serial'] ?? ''));
        if ($serial !== '') {
            $hits = $this->lookup->bySerial($serial);
            if (count($hits) === 1) {
                return ['unpin' => $unpin] + $this->linkTo($hits[0], State::S_SERIAL);
            }
            if (count($hits) > 1) {
                return ['unpin' => $unpin] + self::d('none', State::REVIEW, State::R_SERIAL_MULTI, '', '', 0);
            }
        }

        $mac = (string) ($device['mac'] ?? '');
        if ($mac !== '') {
            $hits = $this->lookup->byMac($mac);
            if (count($hits) === 1) {
                return ['unpin' => $unpin] + $this->linkTo($hits[0], State::S_MAC);
            }
            if (count($hits) > 1) {
                return ['unpin' => $unpin] + self::d('none', State::REVIEW, State::R_MAC_MULTI, '', '', 0);
            }
        }

        if ($this->lookup->nameOrIpTaken((string) ($device['name'] ?? ''), (string) ($device['ip_address'] ?? ''))) {
            return ['unpin' => $unpin] + self::d('none', State::REVIEW, State::R_NAME_IP, '', '', 0);
        }

        return ['unpin' => $unpin] + self::d('create', State::LINKED, '', State::S_CREATED, $target_itemtype, 0);
    }

    /** @param array{itemtype: string, items_id: int, is_dynamic: bool, autoupdatesystems_id: int} $owner */
    private function linkTo(array $owner, string $source): array
    {
        if ($this->isOtherSource($owner)) {
            return self::d('none', State::REVIEW, State::R_OTHER_SOURCE, '', '', 0);
        }
        return self::d('update', State::LINKED, '', $source, $owner['itemtype'], $owner['items_id'], !$this->isOurs($owner));
    }

    private function isOurs(array $owner): bool
    {
        return $owner['is_dynamic'] && $owner['autoupdatesystems_id'] === $this->mist_aus_id;
    }

    private function isOtherSource(array $owner): bool
    {
        return $owner['is_dynamic'] && $owner['autoupdatesystems_id'] !== $this->mist_aus_id;
    }

    private static function d(string $action, string $state, string $reason, string $source, string $itemtype, int $items_id, bool $adopt = false): array
    {
        return ['action' => $action, 'state' => $state, 'reason' => $reason, 'source' => $source, 'itemtype' => $itemtype, 'items_id' => $items_id, 'adopt' => $adopt, 'unpin' => false];
    }
}
```

Note on "dynamic with `autoupdatesystems_id = 0`": a dynamic asset with no AutoUpdateSystem was written by the native agent, so it counts as another source. That is what `isOtherSource` returns (`0 !== $mist`).

- [ ] **Step 4: Run tests**

Run: `C:/php/php.exe tests/resolver_test.php`
Expected: `ALL PASS`.

- [ ] **Step 5: Regression check — see it red**

Temporarily replace the body of `isOtherSource()` with `return false;`, run the test, and confirm `other source never adopted` and `3: pin onto another source …` FAIL. Restore and re-run to green.

- [ ] **Step 6: Commit** — `feat: resolver rules 1-8 with adoption and other-source protection`

---

### Task 8: Capabilities and DB lookups

**Files:**
- Create: `src/Assets/Capabilities.php`, `src/Matching/DbAssetLookup.php`
- Test: `tests/capabilities_test.php`, `tests/dbassetlookup_test.php`

**Interfaces:**
- Consumes: `FieldCatalog::KEYS` (Task 3), `AssetLookup` (Task 7), `Parsers::glpiMac()` (Task 6).
- Produces:
  - `Capabilities::NETWORK_CAPACITY = 'Glpi\Asset\Capacity\HasNetworkPortCapacity'`, `Capabilities::DEVICES_CAPACITY = 'Glpi\Asset\Capacity\HasDevicesCapacity'`.
  - `Capabilities::supportedFor(string $itemtype, ?array $enabled_capacity_classes): list<string>` — pure. `NetworkEquipment` → all `FieldCatalog::KEYS`. A custom asset (non-null list) → all keys minus `network` without the network capacity, minus `firmware` without the devices capacity. `null` (class not loadable) → `[]`.
  - `Capabilities::forItemtype(string $itemtype): list<string>` (GLPI runtime).
  - `Capabilities::missingReasons(string $itemtype, ?array $enabled): array<string,string>` (catalog key => reason) for the Setup display.
  - `DbAssetLookup implements AssetLookup`, `__construct(list<string> $itemtypes)`, `static distinctOwners(list<Owner> $owners): list<Owner>` (pure), `missingItemtypes(): list<string>`.

- [ ] **Step 1: Write the failing tests**

`tests/capabilities_test.php`:
```php
<?php

require __DIR__ . '/bootstrap.php';
load_src('Assets/FieldCatalog', 'Assets/Capabilities');

use GlpiPlugin\Mist\Assets\Capabilities as C;
use GlpiPlugin\Mist\Assets\FieldCatalog;

check('NetworkEquipment supports every field', C::supportedFor('NetworkEquipment', []) === FieldCatalog::KEYS);
$w = 'Glpi\\CustomAsset\\WirelessAsset';
check('custom with ports + components supports every field', C::supportedFor($w, [C::NETWORK_CAPACITY, C::DEVICES_CAPACITY]) === FieldCatalog::KEYS);
check('custom without network ports loses network', !in_array('network', C::supportedFor($w, [C::DEVICES_CAPACITY]), true));
check('custom without components loses firmware', !in_array('firmware', C::supportedFor($w, [C::NETWORK_CAPACITY]), true));
check('custom without either keeps the main fields', C::supportedFor($w, []) === ['name', 'model', 'type', 'location']);
check('unloadable itemtype supports nothing', C::supportedFor($w, null) === []);
check('reasons explain a missing capacity', isset(C::missingReasons($w, [])['network'], C::missingReasons($w, [])['firmware']));
check('no reasons when fully capable', C::missingReasons('NetworkEquipment', []) === []);

done();
```

`tests/dbassetlookup_test.php`:
```php
<?php

require __DIR__ . '/bootstrap.php';
load_src('Matching/AssetLookup', 'Matching/DbAssetLookup');

use GlpiPlugin\Mist\Matching\DbAssetLookup;

$o = static fn ($t, $id) => ['itemtype' => $t, 'items_id' => $id, 'is_dynamic' => false, 'autoupdatesystems_id' => 0];
$d = DbAssetLookup::distinctOwners([$o('NetworkEquipment', 1), $o('NetworkEquipment', 1), $o('NetworkEquipment', 2)]);
check('owners deduplicated (two ports with the same MAC on one asset = one owner)', count($d) === 2);
check('owner order kept', $d[0]['items_id'] === 1 && $d[1]['items_id'] === 2);

$src = (string) file_get_contents(MIST_ROOT . '/src/Matching/DbAssetLookup.php');
check('custom asset queries add getSystemSQLCriteria', str_contains($src, 'getSystemSQLCriteria()'));
check('lookups are never entity-scoped (cron, hub §4)', !str_contains($src, 'getEntitiesRestrictCriteria'));

done();
```

- [ ] **Step 2: Run to verify they fail**

Run: `C:/php/php.exe tests/capabilities_test.php; C:/php/php.exe tests/dbassetlookup_test.php`
Expected: fatal, files not found.

- [ ] **Step 3: Implement**

`src/Assets/Capabilities.php`:
```php
<?php

namespace GlpiPlugin\Mist\Assets;

/**
 * Which FieldCatalog keys an itemtype can hold (spec §6.2). NetworkEquipment: all. A GLPI 11
 * custom asset: `network` needs the Network ports capacity, `firmware` needs Components.
 * The plugin never changes a definition; it only reads it.
 */
final class Capabilities
{
    public const NETWORK_CAPACITY = 'Glpi\\Asset\\Capacity\\HasNetworkPortCapacity';
    public const DEVICES_CAPACITY = 'Glpi\\Asset\\Capacity\\HasDevicesCapacity';

    /**
     * @param string[]|null $enabled enabled capacity classes; null = class not loadable here
     * @return list<string>
     */
    public static function supportedFor(string $itemtype, ?array $enabled): array
    {
        if ($enabled === null) {
            return [];
        }
        if ($itemtype === 'NetworkEquipment') {
            return FieldCatalog::KEYS;
        }
        $missing = array_keys(self::missingReasons($itemtype, $enabled));
        return array_values(array_diff(FieldCatalog::KEYS, $missing));
    }

    /**
     * @param string[]|null $enabled
     * @return array<string, string> catalog key => why it is not supported
     */
    public static function missingReasons(string $itemtype, ?array $enabled): array
    {
        if ($itemtype === 'NetworkEquipment') {
            return [];
        }
        if ($enabled === null) {
            return array_fill_keys(FieldCatalog::KEYS, __('Asset type not loadable', 'mist'));
        }
        $out = [];
        if (!in_array(self::NETWORK_CAPACITY, $enabled, true)) {
            $out['network'] = __('Enable the "Network ports" capacity in the asset definition', 'mist');
        }
        if (!in_array(self::DEVICES_CAPACITY, $enabled, true)) {
            $out['firmware'] = __('Enable the "Components" capacity in the asset definition', 'mist');
        }
        return $out;
    }

    /** GLPI runtime: enabled capacity classes of an itemtype, or null when not loadable. */
    public static function enabledCapacities(string $itemtype): ?array
    {
        if ($itemtype === 'NetworkEquipment') {
            return [];
        }
        if (!is_a($itemtype, \Glpi\Asset\Asset::class, true)) {
            return null;
        }
        return array_keys($itemtype::getDefinition()->getEnabledCapacities());
    }

    /** @return list<string> */
    public static function forItemtype(string $itemtype): array
    {
        return self::supportedFor($itemtype, self::enabledCapacities($itemtype));
    }
}
```

`src/Matching/DbAssetLookup.php`:
```php
<?php

namespace GlpiPlugin\Mist\Matching;

use GlpiPlugin\Mist\Mist\Parsers;

/**
 * AssetLookup against the GLPI database across every mapped itemtype. Deliberately NOT
 * entity-scoped: it runs from cron, where core would fall back to the root entity (hub §4).
 */
final class DbAssetLookup implements AssetLookup
{
    /** @var list<string> */
    private array $itemtypes = [];

    /** @var list<string> */
    private array $missing = [];

    /** @param string[] $itemtypes */
    public function __construct(array $itemtypes)
    {
        foreach (array_unique(array_filter($itemtypes)) as $itemtype) {
            if (getItemForItemtype($itemtype) instanceof \CommonDBTM) {
                $this->itemtypes[] = $itemtype;
            } else {
                $this->missing[] = $itemtype;
            }
        }
    }

    /** @return list<string> mapped itemtypes this process could not load */
    public function missingItemtypes(): array
    {
        return $this->missing;
    }

    public function bySerial(string $serial): array
    {
        global $DB;

        $hits = [];
        foreach ($this->itemtypes as $itemtype) {
            $item  = getItemForItemtype($itemtype);
            $table = $itemtype::getTable();
            $where = [$table . '.serial' => $serial] + self::liveCriteria($item, $table) + $itemtype::getSystemSQLCriteria();
            foreach ($DB->request(['SELECT' => [$table . '.id'], 'FROM' => $table, 'WHERE' => $where]) as $row) {
                $owner = $this->owner($itemtype, (int) $row['id']);
                if ($owner !== null) {
                    $hits[] = $owner;
                }
            }
        }
        return self::distinctOwners($hits);
    }

    public function byMac(string $mac12): array
    {
        global $DB;

        $mac = Parsers::glpiMac($mac12);
        if ($mac === '' || $this->itemtypes === []) {
            return [];
        }
        $hits = [];
        foreach ($DB->request([
            'SELECT' => ['itemtype', 'items_id'],
            'FROM'   => 'glpi_networkports',
            'WHERE'  => ['mac' => $mac, 'itemtype' => $this->itemtypes, 'is_deleted' => 0],
        ]) as $row) {
            if ($this->linkState((string) $row['itemtype'], (int) $row['items_id']) !== 'live') {
                continue;
            }
            $owner = $this->owner((string) $row['itemtype'], (int) $row['items_id']);
            if ($owner !== null) {
                $hits[] = $owner;
            }
        }
        return self::distinctOwners($hits);
    }

    public function nameOrIpTaken(string $name, string $ip): bool
    {
        global $DB;

        if ($name !== '') {
            foreach ($this->itemtypes as $itemtype) {
                $item  = getItemForItemtype($itemtype);
                $table = $itemtype::getTable();
                $where = [$table . '.name' => $name] + self::liveCriteria($item, $table) + $itemtype::getSystemSQLCriteria();
                if (count($DB->request(['SELECT' => [$table . '.id'], 'FROM' => $table, 'WHERE' => $where, 'LIMIT' => 1])) > 0) {
                    return true;
                }
            }
        }
        if ($ip !== '') {
            // Any live owner of the IP, whatever its type (opmanager lesson: ambiguity is judged
            // over every owner, not only mapped types).
            foreach ($DB->request([
                'SELECT' => ['mainitemtype', 'mainitems_id'],
                'FROM'   => 'glpi_ipaddresses',
                'WHERE'  => ['name' => $ip, 'is_deleted' => 0, 'mainitemtype' => ['<>', ''], 'mainitems_id' => ['>', 0]],
            ]) as $row) {
                $item = getItemForItemtype((string) $row['mainitemtype']);
                if (!$item instanceof \CommonDBTM) {
                    return true; // unknown liveness: assume taken rather than create a duplicate
                }
                if ($this->linkState((string) $row['mainitemtype'], (int) $row['mainitems_id']) === 'live') {
                    return true;
                }
            }
        }
        return false;
    }

    public function linkState(string $itemtype, int $items_id): string
    {
        $item = getItemForItemtype($itemtype);
        if (!$item instanceof \CommonDBTM || $items_id <= 0 || !$item->getFromDB($items_id)) {
            return 'gone';
        }
        if (!empty($item->fields['is_template'])) {
            return 'gone';
        }
        return !empty($item->fields['is_deleted']) ? 'trashed' : 'live';
    }

    public function owner(string $itemtype, int $items_id): ?array
    {
        $item = getItemForItemtype($itemtype);
        if (!$item instanceof \CommonDBTM || !$item->getFromDB($items_id)) {
            return null;
        }
        return [
            'itemtype'             => $itemtype,
            'items_id'             => $items_id,
            'is_dynamic'           => !empty($item->fields['is_dynamic']),
            'autoupdatesystems_id' => (int) ($item->fields['autoupdatesystems_id'] ?? 0),
        ];
    }

    /**
     * Pure. Same asset reached twice (e.g. two ports with one MAC) counts once.
     *
     * @param list<array{itemtype: string, items_id: int, is_dynamic: bool, autoupdatesystems_id: int}> $owners
     */
    public static function distinctOwners(array $owners): array
    {
        $out = [];
        foreach ($owners as $o) {
            $out[$o['itemtype'] . '#' . $o['items_id']] ??= $o;
        }
        return array_values($out);
    }

    /** @return array<string, int> */
    private static function liveCriteria(\CommonDBTM $item, string $table): array
    {
        $criteria = [];
        if ($item->maybeDeleted()) {
            $criteria[$table . '.is_deleted'] = 0;
        }
        if ($item->maybeTemplate()) {
            $criteria[$table . '.is_template'] = 0;
        }
        return $criteria;
    }
}
```

- [ ] **Step 4: Run tests**

Run: `C:/php/php.exe tests/capabilities_test.php; C:/php/php.exe tests/dbassetlookup_test.php`
Expected: both `ALL PASS`.

- [ ] **Step 5: Commit** — `feat: custom-asset capabilities and GLPI asset lookups (serial, MAC, name/IP, link state)`

---

### Task 9: AssetPlanner (pure) and the GLPI asset gateway

**Files:**
- Create: `src/Assets/AssetPlanner.php`, `src/Assets/AssetGateway.php`, `src/Assets/AssetWriteException.php`, `src/Assets/GlpiAssetGateway.php`
- Test: `tests/assetplanner_test.php`, `tests/gateway_static_test.php`

**Interfaces:**
- Consumes: `FieldCatalog` (Task 3), `ItemtypeMap::TYPE_NAMES` (Task 3), `Parsers::glpiMac()` (Task 6), `Capabilities::forItemtype()` (Task 8).
- Produces:
  - `AssetPlanner::LOCKABLE = ['name','model','type','location']`.
  - `AssetPlanner::desired(array $device, int $locations_id): array<string,string>`: catalog key => value. `network` = `"<mac12>|<ip>"`, `location` = `(string) $locations_id` (`''` when 0), `type` = `ItemtypeMap::TYPE_NAMES[device_type]`.
  - `AssetPlanner::plan(string $mode, array $desired, ?array $current, list<string> $enabled, list<string> $supported, array $adoption_diff, list<string> $locked): array{write: array<string,string>, lock: list<string>, adoption_diff: array<string, array{glpi:string, mist:string}>, signals: array<string, array{glpi:string, mist:string}>}`. `$mode` is `'create'|'adopt'|'update'`.
  - `interface AssetGateway`:
    - `current(string $itemtype, int $items_id): array{values: array<string,string>, locked: list<string>}`
    - `create(string $itemtype, array $base, array $write): int`, with `$base` = `array{entities_id:int, locations_id:int, serial:string, model:string}`
    - `update(string $itemtype, int $items_id, array $write, bool $take_ownership): void`
    - `lock(string $itemtype, int $items_id, list<string> $keys): void`
    - `unlock(string $itemtype, int $items_id, list<string> $keys): void`
  - `AssetWriteException extends \RuntimeException`.
  - `GlpiAssetGateway implements AssetGateway`, with `__construct(int $mist_aus_id)` and `PORT_NAME = 'Mist management'`.

`plan()` rules (spec §6.1, §6.4, §6.6, Review Focus 2/4). Only keys in `$supported` are considered. An **empty desired value is never written** (it never blanks GLPI).

| Mode | Key condition | Result |
|---|---|---|
| `create` | every supported key with a non-empty desired value | `write` (`location` included, enabled or not) |
| `adopt` | current empty | `write` |
| `adopt` | current differs | `adoption_diff` (+ `lock` when the key is in `LOCKABLE`) |
| `update` | already in `adoption_diff`, and (not lockable, or still locked) | stays in `adoption_diff` with the fresh Mist value; not written |
| `update` | already in `adoption_diff`, lockable, no longer locked (a technician unlocked it in GLPI) | removed from `adoption_diff`; continues to the next rows |
| `update` | locked | `signals` |
| `update` | in `enabled` | `write` |
| `update` | otherwise | `signals` |
| `update` | value equal to current | dropped from `adoption_diff` / `signals` |

- [ ] **Step 1: Write the failing tests**

`tests/assetplanner_test.php`:
```php
<?php

require __DIR__ . '/bootstrap.php';
load_src('Assets/FieldCatalog', 'Assets/ItemtypeMap', 'Mist/ClientException', 'Mist/Parsers', 'Assets/AssetPlanner');

use GlpiPlugin\Mist\Assets\AssetPlanner as P;
use GlpiPlugin\Mist\Assets\FieldCatalog;

$device = ['name' => 'sw-a', 'model' => 'EX4100-24P', 'device_type' => 'switch', 'mac' => 'aabbccddee02', 'ip_address' => '10.0.0.2', 'firmware' => '24.4R1'];
$want = P::desired($device, 5);
check('desired values', $want === ['name' => 'sw-a', 'model' => 'EX4100-24P', 'type' => 'Switch', 'network' => 'aabbccddee02|10.0.0.2', 'firmware' => '24.4R1', 'location' => '5']);
check('location 0 = empty', P::desired($device, 0)['location'] === '');
$all = FieldCatalog::KEYS;

// create
$p = P::plan('create', $want, null, ['name'], $all, [], []);
check('create writes every supported non-empty key, enabled or not', $p['write'] === $want);
$p = P::plan('create', $want, null, $all, ['name', 'model', 'type', 'location'], [], []);
check('create skips unsupported keys', !isset($p['write']['network']) && !isset($p['write']['firmware']));

// stats-less switch: empty ip/firmware never written
$bare = P::desired(['ip_address' => '', 'firmware' => ''] + $device, 5);
$p = P::plan('update', $bare, ['firmware' => '23.1', 'network' => 'aabbccddee02|10.0.0.9'] + $want, $all, $all, [], []);
check('empty mist value never overwrites', !isset($p['write']['firmware']));
check('network with empty ip keeps the GLPI ip', !isset($p['write']['network']));

// adopt
$cur = ['name' => 'SW-A Lobby', 'model' => '', 'type' => 'Switch', 'network' => '', 'firmware' => '', 'location' => '9'];
$p = P::plan('adopt', $want, $cur, $all, $all, [], []);
check('adoption fills only empty fields', $p['write'] === ['model' => 'EX4100-24P', 'network' => 'aabbccddee02|10.0.0.2', 'firmware' => '24.4R1']);
check('adoption locks differing fields', $p['lock'] === ['name', 'location']);
check('adoption records the differences', $p['adoption_diff'] === ['name' => ['glpi' => 'SW-A Lobby', 'mist' => 'sw-a'], 'location' => ['glpi' => '9', 'mist' => '5']]);

// next sync after adoption: core reports the locks
$after = ['model' => 'EX4100-24P', 'network' => 'aabbccddee02|10.0.0.2', 'firmware' => '24.4R1'] + $cur;
$p = P::plan('update', $want, $after, $all, $all, ['name' => ['glpi' => 'SW-A Lobby', 'mist' => 'sw-a'], 'location' => ['glpi' => '9', 'mist' => '5']], ['name', 'location']);
check('second sync leaves adopted value', $p['write'] === [] && isset($p['adoption_diff']['name']));
// technician unlocked "name" in GLPI's Locked fields tab
$p = P::plan('update', $want, $after, $all, $all, ['name' => ['glpi' => 'SW-A Lobby', 'mist' => 'sw-a']], []);
check('unlocked in GLPI -> Mist may write it again', ($p['write']['name'] ?? null) === 'sw-a' && !isset($p['adoption_diff']['name']));

// update: enabled vs not, locked
$cur2 = ['name' => 'old'] + $want;
$p = P::plan('update', $want, $cur2, ['name'], $all, [], []);
check('enabled differing key written', $p['write'] === ['name' => 'sw-a']);
$p = P::plan('update', $want, $cur2, [], $all, [], []);
check('not enabled -> signal, not written', $p['write'] === [] && $p['signals'] === ['name' => ['glpi' => 'old', 'mist' => 'sw-a']]);
$p = P::plan('update', $want, $cur2, ['name'], $all, [], ['name']);
check('locked by a human -> signal, not written', $p['write'] === [] && isset($p['signals']['name']));
$p = P::plan('update', $want, $want, $all, $all, ['firmware' => ['glpi' => 'x', 'mist' => 'y']], []);
check('equal value clears a stale adoption entry', $p['adoption_diff'] === [] && $p['write'] === []);

done();
```

`tests/gateway_static_test.php`:
```php
<?php

require __DIR__ . '/bootstrap.php';

// The gateway needs GLPI at runtime (selfcheck covers it). These checks pin the rules
// that the offline suite can see in the source.
$src = (string) file_get_contents(MIST_ROOT . '/src/Assets/GlpiAssetGateway.php');
check('every asset write passes is_dynamic', substr_count($src, "'is_dynamic' => 1") >= 2);
check('created assets get the Mist AutoUpdateSystem', str_contains($src, "'autoupdatesystems_id' => \$this->mist_aus_id"));
check('model/type fields come from core, not hard-coded', str_contains($src, 'getModelForeignKeyField()') && str_contains($src, 'getTypeForeignKeyField()'));
check('custom dropdown lookups add getSystemSQLCriteria', str_contains($src, 'getSystemSQLCriteria()'));
check('locks use core Lockedfield', str_contains($src, 'new \\Lockedfield()'));
check('never writes forbidden fields', !preg_match("/'(states_id|users_id|users_id_tech|groups_id|groups_id_tech|contact|contact_num|otherserial|comment)'\s*=>/", $src));
check('never deletes or restores assets (only lock rows are deleted)', substr_count($src, '->delete(') === substr_count($src, '$lock->delete(') && !str_contains($src, '->restore(') && !str_contains($src, '->purge('));
check('network port named Mist management', str_contains($src, "PORT_NAME = 'Mist management'"));

done();
```

- [ ] **Step 2: Run to verify they fail**

Run: `C:/php/php.exe tests/assetplanner_test.php; C:/php/php.exe tests/gateway_static_test.php`
Expected: fatal / FAIL (files missing).

- [ ] **Step 3: Implement the planner**

`src/Assets/AssetPlanner.php`:
```php
<?php

namespace GlpiPlugin\Mist\Assets;

/**
 * Decides, per catalog key, what Mist writes, locks, records as adoption difference or only
 * signals (spec §6.1, §6.4, §6.6). Pure. Values are compared as strings:
 * network = "<mac12>|<ip>", location = locations_id as string ('' = none).
 */
final class AssetPlanner
{
    /** Keys stored in the asset row itself, so core glpi_lockedfields can protect them. */
    public const LOCKABLE = ['name', 'model', 'type', 'location'];

    /** @param array<string, mixed> $device @return array<string, string> */
    public static function desired(array $device, int $locations_id): array
    {
        $mac = (string) ($device['mac'] ?? '');
        $ip  = (string) ($device['ip_address'] ?? '');
        return [
            'name'     => (string) ($device['name'] ?? ''),
            'model'    => (string) ($device['model'] ?? ''),
            'type'     => ItemtypeMap::TYPE_NAMES[(string) ($device['device_type'] ?? '')] ?? '',
            'network'  => ($mac === '' || $ip === '') ? '' : $mac . '|' . $ip,
            'firmware' => (string) ($device['firmware'] ?? ''),
            'location' => $locations_id > 0 ? (string) $locations_id : '',
        ];
    }

    /**
     * @param array<string, string>                              $desired
     * @param array<string, string>|null                         $current
     * @param list<string>                                       $enabled
     * @param list<string>                                       $supported
     * @param array<string, array{glpi: string, mist: string}>   $adoption_diff
     * @param list<string>                                       $locked
     * @return array{write: array<string, string>, lock: list<string>, adoption_diff: array<string, array{glpi: string, mist: string}>, signals: array<string, array{glpi: string, mist: string}>}
     */
    public static function plan(string $mode, array $desired, ?array $current, array $enabled, array $supported, array $adoption_diff, array $locked): array
    {
        $out = ['write' => [], 'lock' => [], 'adoption_diff' => [], 'signals' => []];

        foreach (FieldCatalog::KEYS as $key) {
            if (!in_array($key, $supported, true)) {
                continue;
            }
            $mist = $desired[$key] ?? '';
            if ($mist === '') {
                continue; // never blank a GLPI value (Review Focus 4)
            }
            if ($mode === 'create') {
                $out['write'][$key] = $mist;
                continue;
            }
            $glpi = (string) ($current[$key] ?? '');
            if ($glpi === $mist) {
                continue;
            }
            $diff = ['glpi' => $glpi, 'mist' => $mist];

            if ($mode === 'adopt') {
                if ($glpi === '') {
                    $out['write'][$key] = $mist;
                } else {
                    $out['adoption_diff'][$key] = $diff;
                    if (in_array($key, self::LOCKABLE, true)) {
                        $out['lock'][] = $key;
                    }
                }
                continue;
            }

            // update
            if (isset($adoption_diff[$key])) {
                $still_held = !in_array($key, self::LOCKABLE, true) || in_array($key, $locked, true);
                if ($still_held) {
                    $out['adoption_diff'][$key] = $diff;
                    continue;
                }
            }
            if (in_array($key, $locked, true) || !in_array($key, $enabled, true)) {
                $out['signals'][$key] = $diff;
                continue;
            }
            $out['write'][$key] = $mist;
        }
        return $out;
    }
}
```

- [ ] **Step 4: Implement the gateway**

`src/Assets/AssetWriteException.php`:
```php
<?php

namespace GlpiPlugin\Mist\Assets;

/** A GLPI add/update refused or failed; the device becomes `pending` with this message. */
final class AssetWriteException extends \RuntimeException
{
}
```

`src/Assets/AssetGateway.php`:
```php
<?php

namespace GlpiPlugin\Mist\Assets;

/** Writes Mist data into GLPI assets. Catalog keys in, GLPI fields out. */
interface AssetGateway
{
    /** @return array{values: array<string, string>, locked: list<string>} */
    public function current(string $itemtype, int $items_id): array;

    /**
     * @param array{entities_id: int, locations_id: int, serial: string, model: string} $base
     * @param array<string, string> $write catalog key => value
     */
    public function create(string $itemtype, array $base, array $write): int;

    /** @param array<string, string> $write */
    public function update(string $itemtype, int $items_id, array $write, bool $take_ownership): void;

    /** @param list<string> $keys catalog keys from AssetPlanner::LOCKABLE */
    public function lock(string $itemtype, int $items_id, array $keys): void;

    /** @param list<string> $keys */
    public function unlock(string $itemtype, int $items_id, array $keys): void;
}
```

`src/Assets/GlpiAssetGateway.php`:
```php
<?php

namespace GlpiPlugin\Mist\Assets;

use GlpiPlugin\Mist\Mist\Parsers;

/**
 * GLPI adapter. Every write passes is_dynamic=1, so core skips human-locked fields
 * (CommonDBTM.php:1843-1866) and locks what a human edits later (:1877-1892).
 * Never writes states/users/groups/contacts/otherserial/comment; never deletes assets.
 */
final class GlpiAssetGateway implements AssetGateway
{
    public const PORT_NAME    = 'Mist management';
    public const MANUFACTURER = 'Juniper Networks';

    /** @var array<string, int> "Class|name" => id */
    private array $dropdown_cache = [];

    public function __construct(private int $mist_aus_id)
    {
    }

    public function current(string $itemtype, int $items_id): array
    {
        $item = $this->load($itemtype, $items_id);
        $values = [
            'name'     => (string) ($item->fields['name'] ?? ''),
            'model'    => $this->dropdownName($item->getModelClass(), (int) ($item->fields[(string) $item->getModelForeignKeyField()] ?? 0)),
            'type'     => $this->dropdownName($item->getTypeClass(), (int) ($item->fields[(string) $item->getTypeForeignKeyField()] ?? 0)),
            'network'  => $this->currentNetwork($itemtype, $items_id),
            'firmware' => $this->currentFirmware($itemtype, $items_id),
            'location' => (int) ($item->fields['locations_id'] ?? 0) > 0 ? (string) $item->fields['locations_id'] : '',
        ];
        $locked = [];
        $names  = (new \Lockedfield())->getLockedNames($itemtype, $items_id);
        foreach ($this->fieldMap($item) as $key => $field) {
            if (in_array($field, $names, true)) {
                $locked[] = $key;
            }
        }
        return ['values' => $values, 'locked' => $locked];
    }

    public function create(string $itemtype, array $base, array $write): int
    {
        $item  = $this->blank($itemtype);
        $input = [
            'entities_id'          => $base['entities_id'],
            'locations_id'         => $base['locations_id'],
            'serial'               => $base['serial'],
            'manufacturers_id'     => $this->dropdownId(\Manufacturer::class, self::MANUFACTURER),
            'is_dynamic'           => 1,
            'autoupdatesystems_id' => $this->mist_aus_id,
        ] + $this->mainFields($item, $write);
        $id = (int) $item->add($input);
        if ($id <= 0) {
            throw new AssetWriteException("GLPI refused to create {$itemtype} for serial {$base['serial']}");
        }
        $this->writeRelations($itemtype, $id, (int) $base['entities_id'], $write, $base['model']);
        return $id;
    }

    public function update(string $itemtype, int $items_id, array $write, bool $take_ownership): void
    {
        $item  = $this->load($itemtype, $items_id);
        $input = ['id' => $items_id, 'is_dynamic' => 1] + $this->mainFields($item, $write);
        if ($take_ownership) {
            $input['autoupdatesystems_id'] = $this->mist_aus_id;
        }
        if (count($input) > 2 && !$item->update($input)) {
            throw new AssetWriteException("GLPI refused to update {$itemtype} #{$items_id}");
        }
        $this->writeRelations($itemtype, $items_id, (int) $item->fields['entities_id'], $write, $write['model'] ?? $this->current($itemtype, $items_id)['values']['model']);
    }

    public function lock(string $itemtype, int $items_id, array $keys): void
    {
        $item  = $this->load($itemtype, $items_id);
        $map   = $this->fieldMap($item);
        $lock  = new \Lockedfield();
        $have  = $lock->getLockedNames($itemtype, $items_id);
        foreach ($keys as $key) {
            $field = $map[$key] ?? null;
            if ($field !== null && !in_array($field, $have, true)) {
                $lock->add(['itemtype' => $itemtype, 'items_id' => $items_id, 'field' => $field, 'is_global' => 0]);
            }
        }
    }

    public function unlock(string $itemtype, int $items_id, array $keys): void
    {
        $item = $this->load($itemtype, $items_id);
        $map  = $this->fieldMap($item);
        $lock = new \Lockedfield();
        foreach ($keys as $key) {
            $field = $map[$key] ?? null;
            if ($field === null) {
                continue;
            }
            foreach ($lock->find(['itemtype' => $itemtype, 'items_id' => $items_id, 'field' => $field, 'is_global' => 0]) as $row) {
                $lock->delete(['id' => $row['id']], true);
            }
        }
    }

    /** @return array<string, string> catalog key => asset column, for LOCKABLE keys */
    private function fieldMap(\CommonDBTM $item): array
    {
        $map = ['name' => 'name', 'location' => 'locations_id'];
        if ($item->getModelForeignKeyField() !== null) {
            $map['model'] = (string) $item->getModelForeignKeyField();
        }
        if ($item->getTypeForeignKeyField() !== null) {
            $map['type'] = (string) $item->getTypeForeignKeyField();
        }
        return $map;
    }

    /** @param array<string, string> $write @return array<string, mixed> */
    private function mainFields(\CommonDBTM $item, array $write): array
    {
        $input = [];
        if (isset($write['name'])) {
            $input['name'] = $write['name'];
        }
        if (isset($write['model']) && $item->getModelClass() !== null) {
            $input[(string) $item->getModelForeignKeyField()] = $this->dropdownId($item->getModelClass(), $write['model']);
        }
        if (isset($write['type']) && $item->getTypeClass() !== null) {
            $input[(string) $item->getTypeForeignKeyField()] = $this->dropdownId($item->getTypeClass(), $write['type']);
        }
        if (isset($write['location'])) {
            $input['locations_id'] = (int) $write['location'];
        }
        return $input;
    }

    /** @param array<string, string> $write */
    private function writeRelations(string $itemtype, int $items_id, int $entities_id, array $write, string $model): void
    {
        if (isset($write['network'])) {
            [$mac12, $ip] = explode('|', $write['network'], 2) + [1 => ''];
            $this->writeNetwork($itemtype, $items_id, $entities_id, Parsers::glpiMac($mac12), $ip);
        }
        if (isset($write['firmware'])) {
            $this->writeFirmware($itemtype, $items_id, $entities_id, $model, $write['firmware']);
        }
    }

    private function writeNetwork(string $itemtype, int $items_id, int $entities_id, string $mac, string $ip): void
    {
        $port = new \NetworkPort();
        $rows = $port->find(['itemtype' => $itemtype, 'items_id' => $items_id, 'name' => self::PORT_NAME, 'is_deleted' => 0], [], 1);
        if ($rows === []) {
            $port_id = (int) $port->add([
                'itemtype'           => $itemtype,
                'items_id'           => $items_id,
                'entities_id'        => $entities_id,
                'name'               => self::PORT_NAME,
                'instantiation_type' => 'NetworkPortEthernet',
                'logical_number'     => 0,
                'mac'                => $mac,
                'is_dynamic'         => 1,
            ]);
            if ($port_id <= 0) {
                throw new AssetWriteException("GLPI refused the network port of {$itemtype} #{$items_id}");
            }
        } else {
            $port_id = (int) array_key_first($rows);
            if ((string) $rows[$port_id]['mac'] !== $mac) {
                $port->update(['id' => $port_id, 'mac' => $mac, 'is_dynamic' => 1]);
            }
        }

        $nn   = new \NetworkName();
        $name = $nn->find(['itemtype' => 'NetworkPort', 'items_id' => $port_id, 'is_deleted' => 0], [], 1);
        if ($name === []) {
            $nn->add(['itemtype' => 'NetworkPort', 'items_id' => $port_id, 'entities_id' => $entities_id, 'name' => '', 'is_dynamic' => 1, '_ipaddresses' => [-1 => $ip]]);
            return;
        }
        $nn_id = (int) array_key_first($name);
        $ips   = (new \IPAddress())->find(['itemtype' => 'NetworkName', 'items_id' => $nn_id, 'is_deleted' => 0], [], 1);
        $key   = $ips === [] ? -1 : (int) array_key_first($ips);
        $nn->update(['id' => $nn_id, 'is_dynamic' => 1, '_ipaddresses' => [$key => $ip]]);
    }

    private function writeFirmware(string $itemtype, int $items_id, int $entities_id, string $model, string $version): void
    {
        $designation = trim('Juniper ' . $model);
        $fw = new \DeviceFirmware();
        $found = $fw->find(['designation' => $designation, 'version' => $version], [], 1);
        $fw_id = $found !== [] ? (int) array_key_first($found) : (int) $fw->add([
            'designation'      => $designation,
            'version'          => $version,
            'manufacturers_id' => $this->dropdownId(\Manufacturer::class, self::MANUFACTURER),
        ]);
        if ($fw_id <= 0) {
            throw new AssetWriteException("GLPI refused firmware {$designation} {$version}");
        }

        // Replace only the Juniper firmware link; leave any other firmware rows a human added.
        $link = new \Item_DeviceFirmware();
        foreach ($link->find(['itemtype' => $itemtype, 'items_id' => $items_id, 'is_deleted' => 0]) as $row) {
            $other = new \DeviceFirmware();
            if ($other->getFromDB((int) $row['devicefirmwares_id']) && str_starts_with((string) $other->fields['designation'], 'Juniper ')) {
                if ((int) $row['devicefirmwares_id'] !== $fw_id) {
                    $link->update(['id' => $row['id'], 'devicefirmwares_id' => $fw_id, 'is_dynamic' => 1]);
                }
                return;
            }
        }
        $link->add(['itemtype' => $itemtype, 'items_id' => $items_id, 'devicefirmwares_id' => $fw_id, 'entities_id' => $entities_id, 'is_dynamic' => 1]);
    }

    private function currentNetwork(string $itemtype, int $items_id): string
    {
        $rows = (new \NetworkPort())->find(['itemtype' => $itemtype, 'items_id' => $items_id, 'name' => self::PORT_NAME, 'is_deleted' => 0], [], 1);
        if ($rows === []) {
            return '';
        }
        $port = reset($rows);
        $ip   = '';
        foreach ((new \NetworkName())->find(['itemtype' => 'NetworkPort', 'items_id' => $port['id'], 'is_deleted' => 0], [], 1) as $nn) {
            foreach ((new \IPAddress())->find(['itemtype' => 'NetworkName', 'items_id' => $nn['id'], 'is_deleted' => 0], [], 1) as $addr) {
                $ip = (string) $addr['name'];
            }
        }
        $mac = Parsers::normaliseMac((string) $port['mac']);
        return ($mac === '' || $ip === '') ? '' : $mac . '|' . $ip;
    }

    private function currentFirmware(string $itemtype, int $items_id): string
    {
        foreach ((new \Item_DeviceFirmware())->find(['itemtype' => $itemtype, 'items_id' => $items_id, 'is_deleted' => 0]) as $row) {
            $fw = new \DeviceFirmware();
            if ($fw->getFromDB((int) $row['devicefirmwares_id']) && str_starts_with((string) $fw->fields['designation'], 'Juniper ')) {
                return (string) $fw->fields['version'];
            }
        }
        return '';
    }

    /** Find a dropdown row by exact name (custom-asset scoped), or create it. */
    private function dropdownId(?string $class, string $name): int
    {
        global $DB;

        if ($class === null || $name === '') {
            return 0;
        }
        $key = $class . '|' . $name;
        if (isset($this->dropdown_cache[$key])) {
            return $this->dropdown_cache[$key];
        }
        $table = $class::getTable();
        $row = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => $table,
            'WHERE'  => [$table . '.name' => $name] + $class::getSystemSQLCriteria(),
            'LIMIT'  => 1,
        ])->current();
        $id = $row !== null ? (int) $row['id'] : (int) (new $class())->add(['name' => $name]);
        if ($id <= 0) {
            throw new AssetWriteException("GLPI refused to create {$class} '{$name}'");
        }
        return $this->dropdown_cache[$key] = $id;
    }

    private function dropdownName(?string $class, int $id): string
    {
        if ($class === null || $id <= 0) {
            return '';
        }
        $d = new $class();
        return $d->getFromDB($id) ? (string) $d->fields['name'] : '';
    }

    private function blank(string $itemtype): \CommonDBTM
    {
        $item = getItemForItemtype($itemtype);
        if (!$item instanceof \CommonDBTM) {
            throw new AssetWriteException("Asset type {$itemtype} is not loadable");
        }
        return $item;
    }

    private function load(string $itemtype, int $items_id): \CommonDBTM
    {
        $item = $this->blank($itemtype);
        if (!$item->getFromDB($items_id)) {
            throw new AssetWriteException("{$itemtype} #{$items_id} not found");
        }
        return $item;
    }
}
```

- [ ] **Step 5: Run tests and lint**

Run: `C:/php/php.exe tests/assetplanner_test.php; C:/php/php.exe tests/gateway_static_test.php; C:/php/php.exe -l src/Assets/GlpiAssetGateway.php`
Expected: both `ALL PASS`; no syntax errors.

- [ ] **Step 6: Regression check — see it red**

In `AssetPlanner::plan`, temporarily delete the `if ($mist === '') { continue; }` line. Run `tests/assetplanner_test.php` and confirm `empty mist value never overwrites` FAILs. Restore and re-run to green.

- [ ] **Step 7: Commit** — `feat: asset planner (create/adopt/update, locks, signals) and GLPI asset gateway`

---

### Task 10: DeviceSync orchestration (with fakes)

**Files:**
- Create: `src/Sync/SiteStore.php`, `src/Sync/DeviceStore.php`, `src/Sync/DeviceSync.php`
- Test: `tests/devicesync_test.php`

**Interfaces:**
- Consumes:
  - `MistSource` (Task 5)
  - `Parsers::sites/devices` (Task 6)
  - `Resolver::decide` (Task 7)
  - `AssetPlanner::desired/plan` (Task 9)
  - `AssetGateway`, `AssetWriteException` (Task 9)
  - `State` (Task 3)
- Produces:
  - `interface SiteStore`:
    - `upsert(list<array> $sites, string $now): void`
    - `markMissing(list<string> $seen, string $now): void`
    - `mapping(): array<string, array{entities_id:int, locations_id:int, is_missing:bool}>`
  - `interface DeviceStore`:
    - `all(): array<string, Row>`
    - `save(array $row): void` (upsert by `device_key`)
    - `markMissing(list<string> $seen, string $now): int`

    `Row` = the device array from `Parsers::devices` plus: `itemtype`, `items_id`, `match_state`, `match_source`, `review_reason`, `is_adopted`, `adoption_diff` (array), `signals` (array), `is_manual`, `is_missing`, `last_error`, `last_sync`, `status_synced_at`.
  - `final class DeviceSync`:
    - constructor:
      ```php
      __construct(
          MistSource $source,
          SiteStore $sites,
          DeviceStore $devices,
          Resolver $resolver,
          AssetGateway $gateway,
          callable $itemtype_for,   // fn(string $device_type): string
          callable $supported_for,  // fn(string $itemtype): list<string>
          list<string> $enabled
      )
      ```
    - `run(string $now): array<string,int>` returns counts with keys `sites`, `fetched`, `skipped`, `created`, `updated`, `adopted`, `unchanged`, `review`, `site_unmapped`, `trashed`, `pending`, `missing`.
    - **All three GETs complete before any write.** A `ClientException` propagates and nothing is written.

- [ ] **Step 1: Write the failing test**

`tests/devicesync_test.php`:
```php
<?php

require __DIR__ . '/bootstrap.php';
load_src(
    'State', 'Assets/FieldCatalog', 'Assets/ItemtypeMap',
    'Mist/ClientException', 'Mist/MistSource', 'Mist/Parsers',
    'Matching/AssetLookup', 'Matching/Resolver',
    'Assets/AssetPlanner', 'Assets/AssetGateway', 'Assets/AssetWriteException',
    'Sync/SiteStore', 'Sync/DeviceStore', 'Sync/DeviceSync'
);

use GlpiPlugin\Mist\Assets\AssetGateway;
use GlpiPlugin\Mist\Assets\AssetWriteException;
use GlpiPlugin\Mist\Assets\FieldCatalog;
use GlpiPlugin\Mist\Matching\AssetLookup;
use GlpiPlugin\Mist\Matching\Resolver;
use GlpiPlugin\Mist\Mist\ClientException;
use GlpiPlugin\Mist\Mist\MistSource;
use GlpiPlugin\Mist\State;
use GlpiPlugin\Mist\Sync\DeviceStore;
use GlpiPlugin\Mist\Sync\DeviceSync;
use GlpiPlugin\Mist\Sync\SiteStore;

const MIST = 7;
const NE = 'NetworkEquipment';
const W = 'Glpi\\CustomAsset\\WirelessAsset';

final class Src implements MistSource
{
    public bool $fail_inventory = false;
    public array $inv = [];
    public array $st = [];
    public array $si = [['id' => 's1', 'name' => 'HQ'], ['id' => 's2', 'name' => 'Branch']];
    public function sites(): array { return $this->si; }
    public function inventory(): array { if ($this->fail_inventory) { throw new ClientException('Mist page 2 failed'); } return $this->inv; }
    public function stats(): array { return $this->st; }
}
final class Sites implements SiteStore
{
    public array $map = ['s1' => ['entities_id' => 3, 'locations_id' => 8, 'is_missing' => false], 's2' => ['entities_id' => 0, 'locations_id' => 0, 'is_missing' => false]];
    public int $writes = 0;
    public function upsert(array $sites, string $now): void { $this->writes++; }
    public function markMissing(array $seen, string $now): void { $this->writes++; }
    public function mapping(): array { return $this->map; }
}
final class Devs implements DeviceStore
{
    public array $rows = [];
    public array $missingCalls = [];
    public function all(): array { return $this->rows; }
    public function save(array $row): void { $this->rows[$row['device_key']] = $row; }
    public function markMissing(array $seen, string $now): int { $this->missingCalls[] = $seen; return 0; }
}
final class Lk implements AssetLookup
{
    public array $serial = [];
    public array $live = [];
    public array $owners = [];
    public function bySerial(string $s): array { return $this->serial[$s] ?? []; }
    public function byMac(string $m): array { return []; }
    public function nameOrIpTaken(string $n, string $i): bool { return false; }
    public function linkState(string $t, int $id): string { return $this->live["{$t}#{$id}"] ?? 'gone'; }
    public function owner(string $t, int $id): ?array { return $this->owners["{$t}#{$id}"] ?? null; }
}
final class Gw implements AssetGateway
{
    public array $calls = [];
    public array $assets = [];   // "T#id" => ['values' => [...], 'locked' => [...]]
    public int $next = 100;
    public array $failCreate = [];
    public function current(string $t, int $id): array { return $this->assets["{$t}#{$id}"]; }
    public function create(string $t, array $base, array $write): int
    {
        if (in_array($base['serial'], $this->failCreate, true)) { throw new AssetWriteException('mandatory field missing'); }
        $id = $this->next++;
        $this->calls[] = ['create', $t, $base, $write];
        $this->assets["{$t}#{$id}"] = ['values' => $write, 'locked' => []];
        return $id;
    }
    public function update(string $t, int $id, array $write, bool $own): void
    {
        $this->calls[] = ['update', $t, $id, $write, $own];
        $this->assets["{$t}#{$id}"]['values'] = $write + $this->assets["{$t}#{$id}"]['values'];
    }
    public function lock(string $t, int $id, array $keys): void
    {
        $this->calls[] = ['lock', $t, $id, $keys];
        $this->assets["{$t}#{$id}"]['locked'] = array_values(array_unique(array_merge($this->assets["{$t}#{$id}"]['locked'], $keys)));
    }
    public function unlock(string $t, int $id, array $keys): void { $this->calls[] = ['unlock', $t, $id, $keys]; }
}

function inv(string $n, string $type, string $site, string $serial): array
{
    return ['id' => "id-{$n}", 'mac' => sprintf('aabbccddee%02d', (int) $n), 'serial' => $serial, 'model' => $type === 'ap' ? 'AP43' : 'EX4100-24P', 'type' => $type, 'name' => "dev{$n}", 'site_id' => $site, 'connected' => true];
}
function make(Src $s, Sites $si, Devs $d, Lk $l, Gw $g, array $enabled = FieldCatalog::DEFAULT_ENABLED): DeviceSync
{
    return new DeviceSync($s, $si, $d, new Resolver($l, MIST), $g,
        static fn (string $type) => ['ap' => W, 'switch' => NE, 'gateway' => ''][$type] ?? '',
        static fn (string $itemtype) => FieldCatalog::KEYS,
        $enabled);
}

// --- partial pull changes nothing (Review Focus 3)
$s = new Src(); $si = new Sites(); $d = new Devs(); $l = new Lk(); $g = new Gw();
$s->inv = [inv('1', 'switch', 's1', 'S1')];
$s->fail_inventory = true;
try {
    make($s, $si, $d, $l, $g)->run('2026-10-03 10:00:00');
    check('partial pull changes nothing', false);
} catch (ClientException $e) {
    check('partial pull changes nothing', $si->writes === 0 && $d->rows === [] && $g->calls === [] && $d->missingCalls === []);
}

// --- create, unmapped site, itemtype unset
$s = new Src(); $si = new Sites(); $d = new Devs(); $l = new Lk(); $g = new Gw();
$s->inv = [inv('1', 'switch', 's1', 'S1'), inv('2', 'ap', 's2', 'A2'), inv('3', 'gateway', 's1', 'G3')];
$s->st  = [['id' => 'id-1', 'ip' => '10.0.0.1', 'version' => '24.4R1', 'status' => 'connected']];
$c = make($s, $si, $d, $l, $g)->run('2026-10-03 10:00:00');
check('create on a mapped site', $g->calls[0][0] === 'create' && $g->calls[0][1] === NE);
check('create base uses the site map entity/location and serial', $g->calls[0][2] === ['entities_id' => 3, 'locations_id' => 8, 'serial' => 'S1', 'model' => 'EX4100-24P']);
check('create writes location from the site map', ($g->calls[0][3]['location'] ?? null) === '8');
check('created row linked', $d->rows['id-1']['match_state'] === State::LINKED && $d->rows['id-1']['items_id'] === 100 && $d->rows['id-1']['match_source'] === State::S_CREATED);
check('unmapped site writes nothing', $d->rows['id-2']['match_state'] === State::SITE_UNMAPPED && count(array_filter($g->calls, static fn ($x) => ($x[2]['serial'] ?? '') === 'A2')) === 0);
check('type without itemtype -> review/itemtype_unset', $d->rows['id-3']['match_state'] === State::REVIEW && $d->rows['id-3']['review_reason'] === State::R_ITEMTYPE_UNSET);
check('counts', $c['created'] === 1 && $c['site_unmapped'] === 1 && $c['review'] === 1 && $c['fetched'] === 3 && $c['sites'] === 2);
check('missing marked after a complete pull, with every seen key', $d->missingCalls === [['id-1', 'id-2', 'id-3']]);

// --- second run on the created asset: nothing changed -> no update call
$l->live[NE . '#100'] = 'live';
$l->owners[NE . '#100'] = ['itemtype' => NE, 'items_id' => 100, 'is_dynamic' => true, 'autoupdatesystems_id' => MIST];
$g->calls = [];
$c = make($s, $si, $d, $l, $g)->run('2026-10-03 12:00:00');
check('unchanged asset -> no write', array_filter($g->calls, static fn ($x) => $x[0] === 'update') === [] && $c['unchanged'] === 1);

// --- adoption of a manual switch, then the next sync keeps the human name
$s = new Src(); $si = new Sites(); $d = new Devs(); $l = new Lk(); $g = new Gw();
$s->inv = [inv('5', 'switch', 's1', 'S5')];
$l->serial['S5'] = [['itemtype' => NE, 'items_id' => 55, 'is_dynamic' => false, 'autoupdatesystems_id' => 0]];
$l->live[NE . '#55'] = 'live';
$l->owners[NE . '#55'] = ['itemtype' => NE, 'items_id' => 55, 'is_dynamic' => false, 'autoupdatesystems_id' => 0];
$g->assets[NE . '#55'] = ['values' => ['name' => 'SW Lobby', 'model' => '', 'type' => 'Switch', 'network' => '', 'firmware' => '', 'location' => ''], 'locked' => []];
$c = make($s, $si, $d, $l, $g)->run('2026-10-03 10:00:00');
$upd = array_values(array_filter($g->calls, static fn ($x) => $x[0] === 'update'));
check('adoption takes ownership and fills empty fields only', $upd[0][2] === 55 && $upd[0][4] === true && !isset($upd[0][3]['name']) && $upd[0][3]['model'] === 'EX4100-24P');
check('adoption locks the differing name', in_array(['lock', NE, 55, ['name']], $g->calls, true));
check('adoption diff stored', ($d->rows['id-5']['adoption_diff']['name']['glpi'] ?? '') === 'SW Lobby' && $d->rows['id-5']['is_adopted'] === 1);
check('adopted count', $c['adopted'] === 1);
// next run: asset now ours
$l->owners[NE . '#55'] = ['itemtype' => NE, 'items_id' => 55, 'is_dynamic' => true, 'autoupdatesystems_id' => MIST];
$g->calls = [];
make($s, $si, $d, $l, $g)->run('2026-10-03 11:00:00');
$upd = array_values(array_filter($g->calls, static fn ($x) => $x[0] === 'update'));
check('second sync leaves adopted value', $upd === [] || !isset($upd[0][3]['name']));

// --- write failure -> pending, others continue
$s = new Src(); $si = new Sites(); $d = new Devs(); $l = new Lk(); $g = new Gw();
$s->inv = [inv('7', 'switch', 's1', 'BAD'), inv('8', 'switch', 's1', 'S8')];
$g->failCreate = ['BAD'];
$c = make($s, $si, $d, $l, $g)->run('2026-10-03 10:00:00');
check('failed write -> pending with message', $d->rows['id-7']['match_state'] === State::PENDING && str_contains($d->rows['id-7']['last_error'], 'mandatory'));
check('other devices still processed', $d->rows['id-8']['match_state'] === State::LINKED && $c['pending'] === 1 && $c['created'] === 1);

// --- site moved in Mist -> signal, entity not changed
$s = new Src(); $si = new Sites(); $d = new Devs(); $l = new Lk(); $g = new Gw();
$si->map['s3'] = ['entities_id' => 4, 'locations_id' => 0, 'is_missing' => false];
$s->inv = [inv('9', 'switch', 's3', 'S9')];
$d->rows['id-9'] = ['device_key' => 'id-9', 'site_key' => 's1', 'itemtype' => NE, 'items_id' => 90, 'match_state' => State::LINKED, 'match_source' => State::S_CREATED, 'is_manual' => 0, 'is_adopted' => 0, 'adoption_diff' => [], 'signals' => [], 'review_reason' => '', 'last_error' => ''];
$l->live[NE . '#90'] = 'live';
$l->owners[NE . '#90'] = ['itemtype' => NE, 'items_id' => 90, 'is_dynamic' => true, 'autoupdatesystems_id' => MIST];
$g->assets[NE . '#90'] = ['values' => ['name' => 'dev9', 'model' => 'EX4100-24P', 'type' => 'Switch', 'network' => '', 'firmware' => '', 'location' => ''], 'locked' => []];
make($s, $si, $d, $l, $g)->run('2026-10-03 10:00:00');
check('site change becomes a signal', isset($d->rows['id-9']['signals']['site']));
check('site change never re-creates or moves the asset', array_filter($g->calls, static fn ($x) => $x[0] === 'create') === []);

done();
```

- [ ] **Step 2: Run to verify it fails**

Run: `C:/php/php.exe tests/devicesync_test.php`
Expected: fatal, `src/Sync/SiteStore.php` not found.

- [ ] **Step 3: Implement**

`src/Sync/SiteStore.php`:
```php
<?php

namespace GlpiPlugin\Mist\Sync;

interface SiteStore
{
    /** @param list<array{site_key: string, name: string, address: string, timezone: string}> $sites */
    public function upsert(array $sites, string $now): void;

    /** @param list<string> $seen */
    public function markMissing(array $seen, string $now): void;

    /** @return array<string, array{entities_id: int, locations_id: int, is_missing: bool}> */
    public function mapping(): array;
}
```

`src/Sync/DeviceStore.php`:
```php
<?php

namespace GlpiPlugin\Mist\Sync;

interface DeviceStore
{
    /** @return array<string, array<string, mixed>> device_key => row (adoption_diff/signals decoded) */
    public function all(): array;

    /** Upsert by device_key. @param array<string, mixed> $row */
    public function save(array $row): void;

    /** Mark every row NOT in $seen as missing. @param list<string> $seen @return int newly missing */
    public function markMissing(array $seen, string $now): int;
}
```

`src/Sync/DeviceSync.php`:
```php
<?php

namespace GlpiPlugin\Mist\Sync;

use GlpiPlugin\Mist\Assets\AssetGateway;
use GlpiPlugin\Mist\Assets\AssetPlanner;
use GlpiPlugin\Mist\Assets\AssetWriteException;
use GlpiPlugin\Mist\Matching\Resolver;
use GlpiPlugin\Mist\Mist\MistSource;
use GlpiPlugin\Mist\Mist\Parsers;
use GlpiPlugin\Mist\State;

/** One asset sync (spec §7). All GETs finish before the first write; a failure writes nothing. */
final class DeviceSync
{
    /** @var callable(string): string */
    private $itemtype_for;

    /** @var callable(string): list<string> */
    private $supported_for;

    /** @var list<string> */
    private array $errors = [];

    /** @param list<string> $enabled */
    public function __construct(
        private MistSource $source,
        private SiteStore $sites,
        private DeviceStore $devices,
        private Resolver $resolver,
        private AssetGateway $gateway,
        callable $itemtype_for,
        callable $supported_for,
        private array $enabled,
    ) {
        $this->itemtype_for  = $itemtype_for;
        $this->supported_for = $supported_for;
    }

    /** @return list<string> first write errors of the last run (for the log) */
    public function lastErrors(): array
    {
        return array_slice($this->errors, 0, 20);
    }

    /** @return array<string, int> */
    public function run(string $now): array
    {
        // 1. Read everything first (Review Focus 3).
        $sites  = Parsers::sites($this->source->sites());
        $parsed = Parsers::devices($this->source->inventory(), $this->source->stats());

        $c = array_fill_keys(['sites', 'fetched', 'skipped', 'created', 'updated', 'adopted', 'unchanged', 'review', 'site_unmapped', 'trashed', 'pending', 'missing'], 0);
        $c['sites']   = count($sites);
        $c['fetched'] = count($parsed['devices']);
        $c['skipped'] = $parsed['skipped'];

        // 2. Sites.
        $this->sites->upsert($sites, $now);
        $this->sites->markMissing(array_column($sites, 'site_key'), $now);
        $map      = $this->sites->mapping();
        $existing = $this->devices->all();

        // 3. Devices.
        foreach ($parsed['devices'] as $dev) {
            $row = $existing[$dev['device_key']] ?? [];
            $out = $this->one($dev, $row, $map, $now);
            $this->devices->save($out['row']);
            $c[$out['count']]++;
        }

        // 4. Missing - only reached after a complete pull.
        $c['missing'] = $this->devices->markMissing(array_column($parsed['devices'], 'device_key'), $now);
        return $c;
    }

    /**
     * @param array<string, mixed> $dev
     * @param array<string, mixed> $row
     * @param array<string, array{entities_id: int, locations_id: int, is_missing: bool}> $map
     * @return array{row: array<string, mixed>, count: string}
     */
    private function one(array $dev, array $row, array $map, string $now): array
    {
        $link = [
            'itemtype'      => (string) ($row['itemtype'] ?? ''),
            'items_id'      => (int) ($row['items_id'] ?? 0),
            'is_manual'     => (int) ($row['is_manual'] ?? 0),
            'match_source'  => (string) ($row['match_source'] ?? ''),
            'is_adopted'    => (int) ($row['is_adopted'] ?? 0),
            'adoption_diff' => (array) ($row['adoption_diff'] ?? []),
        ];
        $site       = $map[$dev['site_key']] ?? null;
        $mapped     = $site !== null && $site['entities_id'] > 0 && !$site['is_missing'];
        $locations  = $mapped ? (int) $site['locations_id'] : 0;
        $target     = ($this->itemtype_for)((string) $dev['device_type']);
        $decision   = $this->resolver->decide($dev + $link, $mapped, $target);

        $signals = [];
        if (($row['site_key'] ?? '') !== '' && $row['site_key'] !== $dev['site_key'] && $link['items_id'] > 0) {
            $signals['site'] = ['glpi' => (string) $row['site_key'], 'mist' => (string) $dev['site_key']];
        }

        $out = $dev + [
            'itemtype'         => $decision['itemtype'],
            'items_id'         => $decision['items_id'],
            'match_state'      => $decision['state'],
            'match_source'     => $decision['source'],
            'review_reason'    => $decision['reason'],
            'is_manual'        => $decision['unpin'] ? 0 : $link['is_manual'],
            'is_adopted'       => $link['is_adopted'],
            'adoption_diff'    => $link['adoption_diff'],
            'signals'          => $signals,
            'is_missing'       => 0,
            'missing_since'    => null,
            'last_error'       => '',
            'last_sync'        => $now,
            'status_synced_at' => $now,
        ];
        $count = match ($decision['state']) {
            State::SITE_UNMAPPED => 'site_unmapped',
            State::TRASHED       => 'trashed',
            State::REVIEW        => 'review',
            default              => 'unchanged',
        };

        try {
            $desired = AssetPlanner::desired($dev, $locations);
            if ($decision['action'] === 'create') {
                $supported = ($this->supported_for)($decision['itemtype']);
                $plan = AssetPlanner::plan('create', $desired, null, $this->enabled, $supported, [], []);
                $out['items_id'] = $this->gateway->create($decision['itemtype'], [
                    'entities_id'  => (int) $site['entities_id'],
                    'locations_id' => $locations,
                    'serial'       => (string) $dev['serial'],
                    'model'        => (string) $dev['model'],
                ], $plan['write']);
                $count = 'created';
            } elseif ($decision['action'] === 'update') {
                $supported = ($this->supported_for)($decision['itemtype']);
                $current   = $this->gateway->current($decision['itemtype'], $decision['items_id']);
                $mode      = $decision['adopt'] ? 'adopt' : 'update';
                $plan = AssetPlanner::plan($mode, $desired, $current['values'], $this->enabled, $supported, $mode === 'adopt' ? [] : $link['adoption_diff'], $current['locked']);
                if ($plan['write'] !== [] || $decision['adopt']) {
                    $this->gateway->update($decision['itemtype'], $decision['items_id'], $plan['write'], $decision['adopt']);
                }
                if ($plan['lock'] !== []) {
                    $this->gateway->lock($decision['itemtype'], $decision['items_id'], $plan['lock']);
                }
                $out['adoption_diff'] = $plan['adoption_diff'];
                $out['signals']       = $plan['signals'] + $signals;
                if ($decision['adopt']) {
                    $out['is_adopted'] = 1;
                    $count = 'adopted';
                } else {
                    $count = $plan['write'] !== [] ? 'updated' : 'unchanged';
                }
            }
        } catch (AssetWriteException $e) {
            $this->errors[] = $dev['device_key'] . ': ' . $e->getMessage();
            $out['match_state'] = State::PENDING;
            $out['last_error']  = $e->getMessage();
            $out['itemtype']    = $link['itemtype'];
            $out['items_id']    = $link['items_id'];
            $count = 'pending';
        }
        return ['row' => $out, 'count' => $count];
    }
}
```

- [ ] **Step 4: Run tests**

Run: `C:/php/php.exe tests/devicesync_test.php`
Expected: `ALL PASS`.

- [ ] **Step 5: Regression check — see it red**

Move the line `$this->sites->upsert($sites, $now);` above the `Parsers::devices(...)` call. Run the test and confirm `partial pull changes nothing` FAILs. Restore it and re-run to green.

- [ ] **Step 6: Commit** — `feat: DeviceSync orchestration (read-all-first, adopt, pending, missing, site signals)`

---

### Task 11: DB stores, sync lock, Cron (DeviceSync + schedule now)

**Files:**
- Create: `src/Sync/DbSiteStore.php`, `src/Sync/DbDeviceStore.php`, `src/Sync/DbSyncLock.php`, `src/Cron.php`
- Test: `tests/cron_static_test.php`

**Interfaces:**
- Consumes:
  - Tasks 3–10: `Config`, `Client::proxyFromGlpi`, `DbAssetLookup`, `Resolver`, `GlpiAssetGateway`, `Capabilities::forItemtype`, `DeviceSync`
  - `ItemtypeMap::DEVICE_TYPES`
- Produces:
  - `DbSiteStore implements SiteStore`, plus:
    - `rows(): list<array>` (for Setup)
    - `saveMapping(array<string, array{entities_id:int, locations_id:int}> $map): void`
  - `DbDeviceStore implements DeviceStore`, plus `countsByState(): array<string,int>`.
  - `DbSyncLock`:
    - `__construct(string $name = 'plugin_mist_sync')`
    - `acquire(int $timeout): bool`
    - `release(): void`
  - `Cron extends \CommonGLPI`:
    - `cronInfo($name)`
    - `cronDeviceSync(\CronTask $task): int`
    - `static buildClient(): Client`
    - `static scheduleNow(): void`
    - `static setFrequency(int $seconds): void`
    - `static summary(array<string,int> $c): string` (pure)
  - Config written on success: `last_sync_at`, `last_sync_status` (`ok` or problems), `last_sync_counts` (JSON). On failure: only `last_sync_status` = `error: <message>`.

- [ ] **Step 1: Write the failing test**

`tests/cron_static_test.php`:
```php
<?php

require __DIR__ . '/bootstrap.php';
if (!class_exists('CommonGLPI')) {
    eval('class CommonGLPI {}');
}
load_src('Cron');

use GlpiPlugin\Mist\Cron;

$c = ['sites' => 50, 'fetched' => 531, 'skipped' => 0, 'created' => 3, 'updated' => 2, 'adopted' => 1, 'unchanged' => 400, 'review' => 5, 'site_unmapped' => 120, 'trashed' => 0, 'pending' => 0, 'missing' => 0];
check('summary names every count', Cron::summary($c) === 'sites 50, fetched 531, skipped 0, created 3, updated 2, adopted 1, unchanged 400, review 5, site_unmapped 120, trashed 0, pending 0, missing 0');

$src = (string) file_get_contents(MIST_ROOT . '/src/Cron.php');
check('failure path never advances last_sync_at', (bool) preg_match('/catch \(ClientException \$e\) \{(?:(?!last_sync_at).)*?return 0;/s', $src));
check('token never logged (decrypted value not concatenated into logs)', !preg_match('/logInFile\([^;]*token/i', $src));
check('lock taken before the sync', strpos($src, '->acquire(') < strpos($src, '->run('));
check('schedule now only resets lastrun (never runs the sync in the request)', str_contains($src, "'lastrun' => null") && !preg_match('/function scheduleNow.*?->run\(/s', $src));
check('proxy from GLPI config', str_contains($src, 'Client::proxyFromGlpi('));

$dev = (string) file_get_contents(MIST_ROOT . '/src/Sync/DbDeviceStore.php');
check('device JSON columns encoded', str_contains($dev, "json_encode(\$row['adoption_diff']") && str_contains($dev, "json_encode(\$row['signals']"));
check('missing marks only rows not yet missing', str_contains($dev, "'is_missing' => 0"));

done();
```

- [ ] **Step 2: Run to verify it fails**

Run: `C:/php/php.exe tests/cron_static_test.php`
Expected: fatal, `src/Cron.php` not found.

- [ ] **Step 3: Implement**

`src/Sync/DbSyncLock.php`:
```php
<?php

namespace GlpiPlugin\Mist\Sync;

/** MySQL named lock, per connection. The name is a plugin constant, never user input. */
final class DbSyncLock
{
    public function __construct(private string $name = 'plugin_mist_sync')
    {
    }

    public function acquire(int $timeout_seconds): bool
    {
        global $DB;

        $result = $DB->doQuery(sprintf("SELECT GET_LOCK('%s', %d) AS l", $this->name, max(0, $timeout_seconds)));
        $row    = $result ? $result->fetch_assoc() : null;
        return (int) ($row['l'] ?? 0) === 1;
    }

    public function release(): void
    {
        global $DB;

        $DB->doQuery(sprintf("SELECT RELEASE_LOCK('%s')", $this->name));
    }
}
```

`src/Sync/DbSiteStore.php`:
```php
<?php

namespace GlpiPlugin\Mist\Sync;

final class DbSiteStore implements SiteStore
{
    public const TABLE = 'glpi_plugin_mist_sites';

    public function upsert(array $sites, string $now): void
    {
        global $DB;

        foreach ($sites as $s) {
            // Mapping columns are never touched here: they belong to Setup.
            $DB->updateOrInsert(self::TABLE, [
                'site_key'   => $s['site_key'],
                'name'       => $s['name'],
                'address'    => $s['address'],
                'timezone'   => $s['timezone'],
                'is_missing' => 0,
                'last_seen'  => $now,
                'date_mod'   => $now,
            ], ['site_key' => $s['site_key']]);
        }
    }

    public function markMissing(array $seen, string $now): void
    {
        global $DB;

        $where = ['is_missing' => 0];
        if ($seen !== []) {
            $where['NOT'] = ['site_key' => $seen];
        }
        $DB->update(self::TABLE, ['is_missing' => 1, 'date_mod' => $now], $where);
    }

    public function mapping(): array
    {
        global $DB;

        $out = [];
        foreach ($DB->request(['FROM' => self::TABLE]) as $row) {
            $out[(string) $row['site_key']] = [
                'entities_id'  => (int) $row['entities_id'],
                'locations_id' => (int) $row['locations_id'],
                'is_missing'   => (bool) $row['is_missing'],
            ];
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function rows(): array
    {
        global $DB;

        return iterator_to_array($DB->request(['FROM' => self::TABLE, 'ORDER' => 'name']), false);
    }

    /** @param array<string, array{entities_id: int, locations_id: int}> $map */
    public function saveMapping(array $map): void
    {
        global $DB;

        foreach ($map as $site_key => $m) {
            $DB->update(self::TABLE, ['entities_id' => $m['entities_id'], 'locations_id' => $m['locations_id']], ['site_key' => $site_key]);
        }
    }
}
```

`src/Sync/DbDeviceStore.php`:
```php
<?php

namespace GlpiPlugin\Mist\Sync;

final class DbDeviceStore implements DeviceStore
{
    public const TABLE = 'glpi_plugin_mist_devices';

    private const COLUMNS = [
        'device_key', 'mac', 'serial', 'name', 'hostname', 'model', 'sku', 'device_type', 'site_key',
        'ip_address', 'firmware', 'status', 'uptime_seconds', 'mist_last_seen', 'notes', 'status_synced_at',
        'itemtype', 'items_id', 'match_state', 'match_source', 'review_reason', 'is_adopted',
        'is_manual', 'is_missing', 'missing_since', 'last_error', 'last_sync',
    ];

    public function all(): array
    {
        global $DB;

        $out = [];
        foreach ($DB->request(['FROM' => self::TABLE]) as $row) {
            $row['adoption_diff'] = json_decode((string) $row['adoption_diff'], true) ?: [];
            $row['signals']       = json_decode((string) $row['signals'], true) ?: [];
            $out[(string) $row['device_key']] = $row;
        }
        return $out;
    }

    public function save(array $row): void
    {
        global $DB;

        $values = [];
        foreach (self::COLUMNS as $col) {
            if (array_key_exists($col, $row)) {
                $values[$col] = $row[$col];
            }
        }
        $values['adoption_diff'] = json_encode($row['adoption_diff'] ?? [], JSON_UNESCAPED_UNICODE);
        $values['signals']       = json_encode($row['signals'] ?? [], JSON_UNESCAPED_UNICODE);
        $values['date_mod']      = $row['last_sync'] ?? null;
        $DB->updateOrInsert(self::TABLE, $values, ['device_key' => $row['device_key']]);
    }

    public function markMissing(array $seen, string $now): int
    {
        global $DB;

        $where = ['is_missing' => 0];
        if ($seen !== []) {
            $where['NOT'] = ['device_key' => $seen];
        }
        $n = count($DB->request(['SELECT' => ['id'], 'FROM' => self::TABLE, 'WHERE' => $where]));
        $DB->update(self::TABLE, ['is_missing' => 1, 'missing_since' => $now], $where);
        return $n;
    }

    /** @return array<string, int> */
    public function countsByState(): array
    {
        global $DB;

        $out = [];
        foreach ($DB->request(['SELECT' => ['match_state', 'COUNT' => '* AS n'], 'FROM' => self::TABLE, 'GROUPBY' => 'match_state']) as $row) {
            $out[(string) $row['match_state']] = (int) $row['n'];
        }
        return $out;
    }
}
```

`src/Cron.php`:
```php
<?php

namespace GlpiPlugin\Mist;

use GlpiPlugin\Mist\Assets\Capabilities;
use GlpiPlugin\Mist\Assets\GlpiAssetGateway;
use GlpiPlugin\Mist\Assets\ItemtypeMap;
use GlpiPlugin\Mist\Matching\DbAssetLookup;
use GlpiPlugin\Mist\Matching\Resolver;
use GlpiPlugin\Mist\Mist\Client;
use GlpiPlugin\Mist\Mist\ClientException;
use GlpiPlugin\Mist\Sync\DbDeviceStore;
use GlpiPlugin\Mist\Sync\DbSiteStore;
use GlpiPlugin\Mist\Sync\DbSyncLock;
use GlpiPlugin\Mist\Sync\DeviceSync;

final class Cron extends \CommonGLPI
{
    public static function getTypeName($nb = 0)
    {
        return 'Juniper Mist';
    }

    public static function cronInfo($name)
    {
        return match ($name) {
            'DeviceSync' => ['description' => __('Import and update GLPI assets from the Juniper Mist inventory', 'mist')],
            default      => [],
        };
    }

    public static function buildClient(): Client
    {
        global $CFG_GLPI;

        $cfg = $CFG_GLPI;
        $cfg['proxy_passwd_clear'] = !empty($CFG_GLPI['proxy_passwd']) ? (string) ((new \GLPIKey())->decrypt($CFG_GLPI['proxy_passwd']) ?? '') : '';
        return new Client(Config::get('mist_host'), Config::token(), Config::get('org_key'), null, Client::proxyFromGlpi($cfg));
    }

    public static function cronDeviceSync(\CronTask $task): int
    {
        $now = (string) \Session::getCurrentTime();

        if (Config::get('api_token') === '' || Config::get('org_key') === '') {
            Config::set(['last_sync_status' => 'error: not configured (token / Test connection)']);
            $task->log('not configured: set the token and run Test connection in Setup');
            return 0;
        }

        $mapped = array_values(array_filter(array_map([Config::class, 'itemtypeFor'], ItemtypeMap::DEVICE_TYPES)));
        $lookup = new DbAssetLookup($mapped);
        $unloadable = $lookup->missingItemtypes();

        $sync = new DeviceSync(
            self::buildClient(),
            new DbSiteStore(),
            new DbDeviceStore(),
            new Resolver($lookup, (int) Config::get('autoupdatesystems_id')),
            new GlpiAssetGateway((int) Config::get('autoupdatesystems_id')),
            static function (string $type) use ($unloadable): string {
                $t = Config::itemtypeFor($type);
                return in_array($t, $unloadable, true) ? '' : $t;
            },
            [Capabilities::class, 'forItemtype'],
            Config::enabledFields()
        );

        $lock = new DbSyncLock();
        if (!$lock->acquire(0)) {
            $task->log('another Mist sync is running; skipped');
            return 0;
        }
        try {
            $counts = $sync->run($now);
        } catch (ClientException $e) {
            // Nothing was written (DeviceSync reads everything first). Keep last_sync_at as is,
            // so Setup and Monitoring show the data as stale (spec D16).
            Config::set(['last_sync_status' => 'error: ' . substr($e->getMessage(), 0, 900)]);
            \Toolbox::logInFile('mist', 'DeviceSync: ' . $e->getMessage() . "\n");
            $task->log($e->getMessage());
            return 0;
        } finally {
            $lock->release();
        }

        $problems = [];
        if ($unloadable !== []) {
            $problems[] = 'asset types not loadable here: ' . implode(', ', $unloadable);
        }
        if ($counts['pending'] > 0) {
            $problems[] = $counts['pending'] . ' device(s) could not be written; see files/_log/mist.log';
        }
        foreach ($sync->lastErrors() as $error) {
            \Toolbox::logInFile('mist', 'DeviceSync write: ' . $error . "\n");
        }
        Config::set([
            'last_sync_at'     => $now,
            'last_sync_status' => $problems === [] ? 'ok' : substr(implode(' | ', $problems), 0, 900),
            'last_sync_counts' => (string) json_encode($counts),
        ]);
        \Toolbox::logInFile('mist', 'DeviceSync: ' . self::summary($counts) . "\n");
        $task->addVolume($counts['fetched']);
        $task->log(self::summary($counts));
        return 1;
    }

    /** @param array<string, int> $c */
    public static function summary(array $c): string
    {
        return implode(', ', array_map(static fn ($k, $v) => "{$k} {$v}", array_keys($c), $c));
    }

    /** "Schedule sync now" (D20): the CLI cron runs it at its next tick. Never runs it here. */
    public static function scheduleNow(): void
    {
        global $DB;

        $DB->update('glpi_crontasks', ['lastrun' => null], ['itemtype' => self::class, 'name' => 'DeviceSync']);
    }

    public static function setFrequency(int $seconds): void
    {
        $task = new \CronTask();
        if ($task->getFromDBbyName(self::class, 'DeviceSync')) {
            $task->update(['id' => $task->getID(), 'frequency' => $seconds]);
        }
    }
}
```

- [ ] **Step 4: Run tests and lint**

Run: `C:/php/php.exe tests/cron_static_test.php; foreach ($f in 'src/Cron.php','src/Sync/DbSiteStore.php','src/Sync/DbDeviceStore.php','src/Sync/DbSyncLock.php') { C:/php/php.exe -l $f }`
Expected: `ALL PASS`; no syntax errors.

- [ ] **Step 5: Commit** — `feat: DB stores, sync lock, DeviceSync cron, schedule-now and frequency`

---

### Task 12: Devices page — itemtype, actions, menu

**Files:**
- Create: `src/Device.php`, `src/Menu.php`, `front/device.php`, `front/device.form.php`
- Test: `tests/device_test.php`

**Interfaces:**
- Consumes:
  - `State`, `RightDefinition`, `Config`
  - `ItemtypeMap`, `FieldCatalog`
  - `GlpiAssetGateway`, `AssetPlanner::LOCKABLE`
  - `DbAssetLookup::linkState`
  - `Cron::scheduleNow`
- Produces:
  - `Device extends CommonDBTM`: `$rightname = RightDefinition::MONITORING`, table `glpi_plugin_mist_devices`.
  - Static pure methods:
    - `validatePin(string $itemtype, int $items_id, array $allowed): ?string`
    - `mistValuesToWrite(array $adoption_diff): array<string,string>` (key => mist value)
    - `diffRows(array $diff): list<array{key:string,label:string,glpi:string,mist:string}>`
  - Instance methods:
    - `pin(int $id, string $itemtype, int $items_id): ?string`
    - `unpin(int $id): void`
    - `applyMistValues(int $id): ?string`
    - `retry(int $id): void`
  - `Menu` sector `mist`, entry `device`.

- [ ] **Step 1: Write the failing test**

`tests/device_test.php`:
```php
<?php

require __DIR__ . '/bootstrap.php';
if (!class_exists('CommonDBTM')) {
    eval('class CommonDBTM { public $fields = []; public static function getTable($c = null) { return "glpi_plugin_mist_devices"; } }');
}
load_src('State', 'RightDefinition', 'Assets/FieldCatalog', 'Assets/ItemtypeMap', 'Assets/AssetPlanner', 'Device');

use GlpiPlugin\Mist\Device;

$allowed = ['NetworkEquipment', 'Glpi\\CustomAsset\\WirelessAsset'];
check('pin to a mapped type ok', Device::validatePin('NetworkEquipment', 5, $allowed) === null);
check('pin to an unmapped type refused', Device::validatePin('Computer', 5, $allowed) !== null);
check('pin without asset refused', Device::validatePin('NetworkEquipment', 0, $allowed) !== null);

$diff = ['name' => ['glpi' => 'SW Lobby', 'mist' => 'sw-a'], 'location' => ['glpi' => '9', 'mist' => '5']];
check('apply Mist values writes the Mist side', Device::mistValuesToWrite($diff) === ['name' => 'sw-a', 'location' => '5']);
check('unknown keys ignored', Device::mistValuesToWrite(['states_id' => ['glpi' => '1', 'mist' => '2']]) === []);
$rows = Device::diffRows($diff);
check('diff rows labelled from the catalog', $rows[0]['key'] === 'name' && $rows[0]['label'] === 'Name' && $rows[0]['glpi'] === 'SW Lobby');

$src = (string) file_get_contents(MIST_ROOT . '/src/Device.php');
check('cannot create/delete/purge from the UI', str_contains($src, 'function canCreate(): bool') && str_contains($src, 'function canPurge(): bool'));
check('pin locks the row (human correction locks, hub §4)', str_contains($src, "'is_manual'    => 1"));
check('actions require config UPDATE', substr_count((string) file_get_contents(MIST_ROOT . '/front/device.form.php'), 'Session::checkRight(RightDefinition::CONFIG, UPDATE)') === 4);
check('form page uses displayFullPageForItem with the mist sector', str_contains((string) file_get_contents(MIST_ROOT . '/front/device.form.php'), "['central' => ['mist', 'device'], 'helpdesk' => []]"));
check('no count badge markup', !preg_match('/badge[^"]*"[^>]*>\s*\d/', $src));

done();
```

- [ ] **Step 2: Run to verify it fails**

Run: `C:/php/php.exe tests/device_test.php`
Expected: fatal, `src/Device.php` not found.

- [ ] **Step 3: Implement**

`src/Device.php`:
```php
<?php

namespace GlpiPlugin\Mist;

use CommonDBTM;
use Dropdown;
use GlpiPlugin\Mist\Assets\AssetPlanner;
use GlpiPlugin\Mist\Assets\FieldCatalog;
use GlpiPlugin\Mist\Assets\GlpiAssetGateway;
use GlpiPlugin\Mist\Assets\ItemtypeMap;
use GlpiPlugin\Mist\Matching\DbAssetLookup;
use Html;
use Session;

/**
 * One Juniper Mist device and its GLPI asset. Rows come from DeviceSync only; users may pin,
 * unpin, apply Mist values (adoption) or retry.
 */
class Device extends CommonDBTM
{
    public static $rightname = RightDefinition::MONITORING;

    public static function getTypeName($nb = 0)
    {
        return _n('Mist device', 'Mist devices', $nb, 'mist');
    }

    public static function getIcon()
    {
        return 'ti ti-wifi';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(): bool
    {
        return false;
    }

    public static function canPurge(): bool
    {
        return false;
    }

    /** @param string[] $allowed */
    public static function validatePin(string $itemtype, int $items_id, array $allowed): ?string
    {
        if (!in_array($itemtype, $allowed, true)) {
            return __('This asset type is not mapped in Juniper Mist setup', 'mist');
        }
        if ($items_id <= 0) {
            return __('Choose an asset', 'mist');
        }
        return null;
    }

    /** @param array<string, array{glpi: string, mist: string}> $diff @return array<string, string> */
    public static function mistValuesToWrite(array $diff): array
    {
        $out = [];
        foreach (FieldCatalog::KEYS as $key) {
            if (isset($diff[$key]['mist']) && $diff[$key]['mist'] !== '') {
                $out[$key] = (string) $diff[$key]['mist'];
            }
        }
        return $out;
    }

    /** @param array<string, array{glpi: string, mist: string}> $diff */
    public static function diffRows(array $diff): array
    {
        $labels = FieldCatalog::labels() + ['site' => __('Mist site', 'mist')];
        $rows = [];
        foreach ($diff as $key => $d) {
            $rows[] = ['key' => (string) $key, 'label' => $labels[$key] ?? (string) $key, 'glpi' => (string) ($d['glpi'] ?? ''), 'mist' => (string) ($d['mist'] ?? '')];
        }
        return $rows;
    }

    /** @return list<string> */
    public static function mappedItemtypes(): array
    {
        return array_values(array_unique(array_filter(array_map([Config::class, 'itemtypeFor'], ItemtypeMap::DEVICE_TYPES))));
    }

    public function pin(int $id, string $itemtype, int $items_id): ?string
    {
        $error = self::validatePin($itemtype, $items_id, self::mappedItemtypes());
        if ($error !== null) {
            return $error;
        }
        if ((new DbAssetLookup([$itemtype]))->linkState($itemtype, $items_id) !== 'live') {
            return __('That asset does not exist or is in the trash', 'mist');
        }
        // Changing the target locks the row itself (hub §4): no separate "manual" tick to forget.
        $this->update([
            'id'            => $id,
            'itemtype'      => $itemtype,
            'items_id'      => $items_id,
            'is_manual'    => 1,
            'match_source'  => State::S_MANUAL,
            'match_state'   => State::LINKED,
            'review_reason' => '',
            'is_adopted'    => 0,
            'adoption_diff' => '[]',
        ]);
        Cron::scheduleNow();
        return null;
    }

    public function unpin(int $id): void
    {
        $this->update([
            'id'           => $id,
            'itemtype'     => '',
            'items_id'     => 0,
            'is_manual'    => 0,
            'match_source' => '',
            'match_state'  => State::PENDING,
        ]);
        Cron::scheduleNow();
    }

    /** "Use Mist values": unlock the adopted fields, write Mist's values, clear the diff. */
    public function applyMistValues(int $id): ?string
    {
        if (!$this->getFromDB($id) || (int) $this->fields['items_id'] <= 0) {
            return __('This device is not linked to an asset', 'mist');
        }
        $diff  = json_decode((string) $this->fields['adoption_diff'], true) ?: [];
        $write = self::mistValuesToWrite($diff);
        if ($write === []) {
            return __('Nothing to apply', 'mist');
        }
        $gw = new GlpiAssetGateway((int) Config::get('autoupdatesystems_id'));
        try {
            $gw->unlock($this->fields['itemtype'], (int) $this->fields['items_id'], array_values(array_intersect(array_keys($write), AssetPlanner::LOCKABLE)));
            $gw->update($this->fields['itemtype'], (int) $this->fields['items_id'], $write, false);
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
        $this->update(['id' => $id, 'adoption_diff' => '[]']);
        return null;
    }

    public function retry(int $id): void
    {
        $this->update(['id' => $id, 'match_state' => State::PENDING, 'last_error' => '']);
        Cron::scheduleNow();
    }

    public function rawSearchOptions()
    {
        $t = self::getTable();
        $o = static fn (int $id, string $field, string $name, string $type, array $extra = []) => ['id' => $id, 'table' => $t, 'field' => $field, 'name' => $name, 'datatype' => $type, 'massiveaction' => false] + $extra;
        return [
            ['id' => 'common', 'name' => self::getTypeName(2)],
            $o(1, 'name', __('Name'), 'itemlink'),
            $o(2, 'id', __('ID'), 'number'),
            $o(3, 'device_type', __('Type'), 'specific', ['searchtype' => ['equals', 'notequals']]),
            $o(4, 'model', __('Model'), 'string'),
            $o(5, 'serial', __('Serial number'), 'string'),
            $o(6, 'mac', __('MAC'), 'string'),
            $o(7, 'site_key', __('Mist site', 'mist'), 'specific', ['nosearch' => true]),
            $o(8, 'status', __('Status'), 'string'),
            $o(9, 'firmware', __('Firmware', 'mist'), 'string'),
            $o(10, 'ip_address', __('IP address'), 'string'),
            $o(11, 'items_id', __('GLPI asset', 'mist'), 'specific', ['additionalfields' => ['itemtype'], 'nosearch' => true]),
            $o(12, 'match_state', __('State'), 'specific', ['searchtype' => ['equals', 'notequals']]),
            $o(13, 'review_reason', __('Review reason', 'mist'), 'specific', ['searchtype' => ['equals', 'notequals']]),
            $o(14, 'is_missing', __('Missing from Mist', 'mist'), 'bool'),
            $o(15, 'mist_last_seen', __('Last seen by Mist', 'mist'), 'datetime'),
            $o(16, 'last_sync', __('Last sync', 'mist'), 'datetime'),
            $o(17, 'signals', __('Differences with GLPI', 'mist'), 'specific', ['nosearch' => true]),
            $o(18, 'is_adopted', __('Adopted existing asset', 'mist'), 'bool'),
            $o(19, 'is_manual', __('Pinned manually', 'mist'), 'bool'),
            $o(20, 'last_error', __('Last error', 'mist'), 'text'),
        ];
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        $v = (string) ($values[$field] ?? '');
        return match ($field) {
            'device_type'   => htmlescape(ItemtypeMap::TYPE_NAMES[$v] ?? $v),
            'match_state'   => htmlescape(State::stateLabels()[$v] ?? $v),
            'review_reason' => htmlescape(State::reasonLabels()[$v] ?? $v),
            'items_id'      => self::assetLink((string) ($values['itemtype'] ?? ''), (int) $v),
            'site_key'      => htmlescape(self::siteName($v)),
            'signals'       => in_array($v, ['', '[]', '{}'], true) ? '' : __s('Yes'),
            default         => parent::getSpecificValueToDisplay($field, $values, $options),
        };
    }

    public static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        $choices = match ($field) {
            'match_state'   => State::stateLabels(),
            'review_reason' => State::reasonLabels(),
            'device_type'   => ItemtypeMap::TYPE_NAMES,
            default         => null,
        };
        if ($choices !== null) {
            $options['display'] = false;
            $options['value']   = $values[$field];
            return Dropdown::showFromArray($name, $choices, $options);
        }
        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }

    private static function siteName(string $site_key): string
    {
        global $DB;

        if ($site_key === '') {
            return '';
        }
        $row = $DB->request(['SELECT' => ['name'], 'FROM' => 'glpi_plugin_mist_sites', 'WHERE' => ['site_key' => $site_key], 'LIMIT' => 1])->current();
        return $row !== null ? (string) $row['name'] : $site_key;
    }

    private static function assetLink(string $itemtype, int $items_id): string
    {
        if ($itemtype === '' || $items_id <= 0) {
            return '-';
        }
        $asset = getItemForItemtype($itemtype);
        if (!$asset instanceof CommonDBTM || !$asset->getFromDB($items_id)) {
            return htmlescape($itemtype . ' #' . $items_id);
        }
        return $asset->getLink();
    }

    public function showForm($ID, array $options = [])
    {
        if (!$this->getFromDB((int) $ID)) {
            return false;
        }
        $f = $this->fields;
        $portal = 'https://' . str_replace('api.', 'manage.', Config::get('mist_host')) . '/admin/?org_id=' . rawurlencode(Config::get('org_key'));
        $rows = [
            __('Name')                         => htmlescape($f['name']),
            __('Type')                         => htmlescape(ItemtypeMap::TYPE_NAMES[$f['device_type']] ?? $f['device_type']),
            __('Model')                        => htmlescape($f['model']),
            __('Serial number')                => htmlescape($f['serial']),
            __('MAC')                          => htmlescape($f['mac']),
            __('Mist site', 'mist')            => htmlescape(self::siteName((string) $f['site_key'])),
            __('Status')                       => htmlescape($f['status']),
            __('IP address')                   => htmlescape($f['ip_address']),
            __('Firmware', 'mist')             => htmlescape($f['firmware']),
            __('Last seen by Mist', 'mist')    => htmlescape((string) $f['mist_last_seen']),
            __('Notes in Mist', 'mist')        => htmlescape((string) $f['notes']),
            __('State')                        => htmlescape(State::stateLabels()[$f['match_state']] ?? $f['match_state']),
            __('Review reason', 'mist')        => htmlescape(State::reasonLabels()[$f['review_reason']] ?? $f['review_reason']),
            __('GLPI asset', 'mist')           => self::assetLink((string) $f['itemtype'], (int) $f['items_id']),
            __('Pinned manually', 'mist')      => $f['is_manual'] ? __s('Yes') : __s('No'),
            __('Missing from Mist', 'mist')    => $f['is_missing'] ? htmlescape(sprintf(__('Yes, since %s', 'mist'), $f['missing_since'])) : __s('No'),
            __('Last sync', 'mist')            => htmlescape((string) $f['last_sync']),
            __('Last error', 'mist')           => htmlescape((string) $f['last_error']),
        ];
        echo "<div class='card'><div class='card-body'>";
        echo "<a class='btn btn-sm btn-outline-secondary mb-2' target='_blank' rel='noopener' href='" . htmlescape($portal) . "'><i class='ti ti-external-link me-1'></i>" . __s('Open the Mist portal', 'mist') . '</a>';
        echo "<table class='table table-sm'>";
        foreach ($rows as $label => $value) {
            echo '<tr><th class="w-25">' . htmlescape($label) . '</th><td>' . $value . '</td></tr>';
        }
        echo '</table>';

        foreach ([
            'adoption_diff' => __('Kept GLPI values (asset existed before Mist; fields locked)', 'mist'),
            'signals'       => __('Differences with GLPI (not written)', 'mist'),
        ] as $col => $title) {
            $diff = json_decode((string) $f[$col], true) ?: [];
            if ($diff === []) {
                continue;
            }
            echo '<h4 class="mt-3">' . htmlescape($title) . '</h4><table class="table table-sm"><tr><th>' . __s('Field') . '</th><th>GLPI</th><th>Mist</th></tr>';
            foreach (self::diffRows($diff) as $r) {
                echo '<tr><td>' . htmlescape($r['label']) . '</td><td>' . htmlescape($r['glpi']) . '</td><td>' . htmlescape($r['mist']) . '</td></tr>';
            }
            echo '</table>';
        }

        if (Session::haveRight(RightDefinition::CONFIG, UPDATE)) {
            echo "<form method='post' action='" . htmlescape(self::getFormURL()) . "' class='d-flex flex-wrap align-items-center gap-2 mt-3'>";
            echo Html::hidden('id', ['value' => (int) $ID]);
            Dropdown::showSelectItemFromItemtypes([
                'itemtypes'        => self::mappedItemtypes(),
                'itemtype_name'    => 'itemtype',
                'items_id_name'    => 'items_id',
                'entity_restrict'  => -1,
                'default_itemtype' => $f['itemtype'] !== '' ? $f['itemtype'] : 0,
            ]);
            echo Html::submit(__('Pin to this asset', 'mist'), ['name' => 'pin', 'class' => 'btn btn-primary']);
            if ($f['is_manual']) {
                echo Html::submit(__('Remove manual pin', 'mist'), ['name' => 'unpin', 'class' => 'btn btn-outline-secondary']);
            }
            if (!in_array((string) $f['adoption_diff'], ['', '[]'], true)) {
                echo Html::submit(__('Use Mist values', 'mist'), ['name' => 'apply_mist', 'class' => 'btn btn-outline-primary']);
            }
            echo Html::submit(__('Retry at next sync', 'mist'), ['name' => 'retry', 'class' => 'btn btn-outline-secondary']);
            Html::closeForm();
        }
        echo '</div></div>';
        return true;
    }
}
```

`src/Menu.php`:
```php
<?php

namespace GlpiPlugin\Mist;

use Session;

/**
 * Own top-level sidebar sector `mist` (hub §4). The sidebar renders only `content` entries
 * with a `page`; `title` is how a new sector gets its label. No Setup entry: settings live in
 * Setup > General > PGN Suite.
 */
class Menu extends \CommonGLPI
{
    public static function getTypeName($nb = 0)
    {
        return 'Juniper Mist';
    }

    public static function getMenuName()
    {
        return self::getTypeName();
    }

    public static function getIcon()
    {
        return 'ti ti-wifi';
    }

    public static function getMenuContent()
    {
        if (!Session::haveRight(RightDefinition::MONITORING, READ)) {
            return false;
        }
        return [
            'is_multi_entries' => true,
            'title'            => self::getTypeName(),
            'device'           => [
                'title' => Device::getTypeName(2),
                'page'  => Device::getSearchURL(false),
                'icon'  => Device::getIcon(),
                'links' => ['search' => Device::getSearchURL(false)],
            ],
        ];
    }
}
```

`front/device.php`:
```php
<?php

use GlpiPlugin\Mist\Device;
use GlpiPlugin\Mist\RightDefinition;

include('../../../inc/includes.php');

Session::checkRight(RightDefinition::MONITORING, READ);

Html::header(Device::getTypeName(2), '', 'mist', 'device');
Search::show(Device::class);
Html::footer();
```

`front/device.form.php`:
```php
<?php

use GlpiPlugin\Mist\Device;
use GlpiPlugin\Mist\RightDefinition;

include('../../../inc/includes.php');

$device = new Device();
$id     = (int) ($_POST['id'] ?? 0);

if (isset($_POST['pin'])) {
    Session::checkRight(RightDefinition::CONFIG, UPDATE);
    $error = $device->pin($id, (string) ($_POST['itemtype'] ?? ''), (int) ($_POST['items_id'] ?? 0));
    Session::addMessageAfterRedirect($error === null ? __s('Pinned. The asset is written at the next sync (scheduled now).', 'mist') : htmlescape($error), false, $error === null ? INFO : ERROR);
    Html::back();
}
if (isset($_POST['unpin'])) {
    Session::checkRight(RightDefinition::CONFIG, UPDATE);
    $device->unpin($id);
    Session::addMessageAfterRedirect(__s('Manual pin removed; the next sync resolves the device again.', 'mist'));
    Html::back();
}
if (isset($_POST['apply_mist'])) {
    Session::checkRight(RightDefinition::CONFIG, UPDATE);
    $error = $device->applyMistValues($id);
    Session::addMessageAfterRedirect($error === null ? __s('Mist values written to the asset.', 'mist') : htmlescape($error), false, $error === null ? INFO : ERROR);
    Html::back();
}
if (isset($_POST['retry'])) {
    Session::checkRight(RightDefinition::CONFIG, UPDATE);
    $device->retry($id);
    Session::addMessageAfterRedirect(__s('Sync scheduled; it runs within a minute.', 'mist'));
    Html::back();
}

Session::checkRight(RightDefinition::MONITORING, READ);

$get_id = (int) ($_GET['id'] ?? 0);
if ($get_id <= 0) {
    // Devices come from the sync only - there is no add form.
    Html::redirect(Device::getSearchURL());
}

$menus = ['central' => ['mist', 'device'], 'helpdesk' => []];
Device::displayFullPageForItem($get_id, $menus, []);
```

- [ ] **Step 4: Run tests and lint**

Run: `C:/php/php.exe tests/device_test.php; foreach ($f in 'src/Device.php','src/Menu.php','front/device.php','front/device.form.php') { C:/php/php.exe -l $f }`
Expected: `ALL PASS`; no syntax errors.

- [ ] **Step 5: Commit** — `feat: Devices page (search list, form, pin/unpin, use Mist values, retry) and menu sector`

---

### Task 13: Setup section (PGN Suite tab) and config controller

**Files:**
- Create: `src/SiteMap.php`, `src/SuiteConfig.php`, `front/config.php`
- Test: `tests/sitemap_test.php`, `tests/suiteconfig_static_test.php`

**Interfaces:**
- Consumes:
  - `Config` (sanitize, HOSTS, DEFAULTS), `CustomAssets::active`, `ItemtypeMap`, `FieldCatalog`
  - `Capabilities::missingReasons/enabledCapacities`
  - `DbSiteStore::rows/saveMapping`, `DbDeviceStore::countsByState`
  - `Cron::buildClient/scheduleNow/setFrequency`, `Client::self/orgPrivileges`
  - `State::stateLabels`, `RightDefinition`
- Produces:
  - `SiteMap::sanitize(array $post_map, list<string> $known_site_keys): array<string, array{entities_id:int, locations_id:int}>` — pure. Unknown keys dropped, negatives → 0, and `entities_id = 0` forces `locations_id = 0`.
  - `SuiteConfig::SECTION = 'mist'`, `SuiteConfig::FROM_SUITE_FIELD = '_from_pgnsuite'`, `section(): ?array`, `render(): void`, `showForm(bool $from_suite = false): void`.
  - `SuiteConfig::tokenWarning(list<array{role:string}> $privs): ?string` — pure; returns a warning when any role is not `read`.
  - `SuiteConfig::offeredItemtypes(): array<string,string>` (`NetworkEquipment` + active custom assets).
  - Controller actions: `update`, `test_connection`, `schedule_now`.

- [ ] **Step 1: Write the failing tests**

`tests/sitemap_test.php`:
```php
<?php

require __DIR__ . '/bootstrap.php';
load_src('SiteMap');

use GlpiPlugin\Mist\SiteMap;

$r = SiteMap::sanitize([
    's1'    => ['entities_id' => '3', 'locations_id' => '8'],
    's2'    => ['entities_id' => '0', 'locations_id' => '8'],
    's3'    => ['entities_id' => '-4', 'locations_id' => 'x'],
    'bogus' => ['entities_id' => '9', 'locations_id' => '1'],
], ['s1', 's2', 's3']);
check('mapped site kept', $r['s1'] === ['entities_id' => 3, 'locations_id' => 8]);
check('entity 0 = unmapped, location cleared', $r['s2'] === ['entities_id' => 0, 'locations_id' => 0]);
check('negatives and junk become 0', $r['s3'] === ['entities_id' => 0, 'locations_id' => 0]);
check('unknown site keys dropped', !isset($r['bogus']));

done();
```

`tests/suiteconfig_static_test.php`:
```php
<?php

require __DIR__ . '/bootstrap.php';
load_src('SuiteConfig');

use GlpiPlugin\Mist\SuiteConfig;

check('read-only token -> no warning', SuiteConfig::tokenWarning([['role' => 'read'], ['role' => 'read']]) === null);
check('write role -> warning', SuiteConfig::tokenWarning([['role' => 'read'], ['role' => 'write']]) !== null);
check('admin role -> warning', SuiteConfig::tokenWarning([['role' => 'admin']]) !== null);

$src = (string) file_get_contents(MIST_ROOT . '/src/SuiteConfig.php');
check('token input never carries the stored value', (bool) preg_match('/name="api_token" value=""/', $src));
check('Save button echoed', str_contains($src, 'echo \\Html::submit(') || str_contains($src, "echo '<div class=\"mt-2\">' . \\Html::submit("));
check('tab POST carries _from_pgnsuite', str_contains($src, 'self::FROM_SUITE_FIELD'));
check('form posts to the plugin controller', str_contains($src, "getPrefixedUrl('/plugins/mist/front/config.php')"));
check('root entity cannot be a mapping target', str_contains($src, "'condition'") && str_contains($src, "['>', 0]"));
check('no count badges in headings', !preg_match('/<h\d[^>]*>[^<]*<span class="badge/', $src));

$ctl = (string) file_get_contents(MIST_ROOT . '/front/config.php');
check('controller checks plugin config right', str_contains($ctl, 'Session::checkRight(RightDefinition::CONFIG, UPDATE)'));
check('controller never calls checkCSRF', !str_contains($ctl, 'checkCSRF'));
check('redirect to the tab only when posted from it', str_contains($ctl, 'SuiteConfig::FROM_SUITE_FIELD'));
check('changing the interval updates the cron frequency', str_contains($ctl, 'Cron::setFrequency('));
check('schedule now never runs the sync inline', str_contains($ctl, 'Cron::scheduleNow()') && !str_contains($ctl, 'cronDeviceSync('));

done();
```

- [ ] **Step 2: Run to verify they fail**

Run: `C:/php/php.exe tests/sitemap_test.php; C:/php/php.exe tests/suiteconfig_static_test.php`
Expected: fatal, files not found.

- [ ] **Step 3: Implement**

`src/SiteMap.php`:
```php
<?php

namespace GlpiPlugin\Mist;

/** Pure validation of the Setup site-map table (D8, D9). entities_id 0 = not mapped. */
final class SiteMap
{
    /**
     * @param array<mixed>  $post_map site_key => {entities_id, locations_id}
     * @param list<string>  $known
     * @return array<string, array{entities_id: int, locations_id: int}>
     */
    public static function sanitize(array $post_map, array $known): array
    {
        $out = [];
        foreach ($post_map as $key => $m) {
            if (!is_string($key) || !in_array($key, $known, true) || !is_array($m)) {
                continue;
            }
            $e = max(0, (int) ($m['entities_id'] ?? 0));
            $l = $e > 0 ? max(0, (int) ($m['locations_id'] ?? 0)) : 0;
            $out[$key] = ['entities_id' => $e, 'locations_id' => $l];
        }
        return $out;
    }
}
```

`src/SuiteConfig.php`:
```php
<?php

namespace GlpiPlugin\Mist;

use GlpiPlugin\Mist\Assets\Capabilities;
use GlpiPlugin\Mist\Assets\FieldCatalog;
use GlpiPlugin\Mist\Assets\ItemtypeMap;
use GlpiPlugin\Mist\Sync\DbDeviceStore;
use GlpiPlugin\Mist\Sync\DbSiteStore;

/**
 * Juniper Mist section in the shared "PGN Suite" tab on Setup > General (hub §5). The same form
 * renders on front/config.php for admins without core `config` READ.
 */
final class SuiteConfig
{
    public const SECTION = 'mist';

    public const FROM_SUITE_FIELD = '_from_pgnsuite';

    public static function section(): ?array
    {
        if (!\Session::haveRight(RightDefinition::CONFIG, READ)) {
            return null;
        }
        return ['title' => 'Juniper Mist', 'icon' => 'ti ti-wifi', 'order' => 80, 'render' => self::class . '::render'];
    }

    public static function render(): void
    {
        self::showForm(true);
    }

    /** Pure. @param list<array{role: string}> $privs */
    public static function tokenWarning(array $privs): ?string
    {
        foreach ($privs as $p) {
            if (($p['role'] ?? '') !== 'read') {
                return __('This token can change the Mist configuration. The plugin only reads, but a read-only token is recommended for production.', 'mist');
            }
        }
        return null;
    }

    /** @return array<string, string> itemtype => label */
    public static function offeredItemtypes(): array
    {
        return ['NetworkEquipment' => \NetworkEquipment::getTypeName(2)] + CustomAssets::active();
    }

    public static function showForm(bool $from_suite = false): void
    {
        $canedit  = \Session::haveRight(RightDefinition::CONFIG, UPDATE);
        $disabled = $canedit ? '' : ' disabled';
        $sfx      = $from_suite ? '-suite' : '';

        echo '<form method="post" action="' . htmlescape(\Html::getPrefixedUrl('/plugins/mist/front/config.php')) . '">';
        if ($from_suite) {
            echo \Html::hidden(self::FROM_SUITE_FIELD, ['value' => 1]);
        }

        // Status
        $counts = (new DbDeviceStore())->countsByState();
        $status = Config::get('last_sync_status');
        $last   = Config::get('last_sync_at');
        $stale  = $last !== '' && strtotime($last) < time() - 86400 * max(1, (int) Config::get('asset_stale_days'));
        echo '<div class="mb-3">';
        echo '<div>' . __s('Last successful asset sync', 'mist') . ': ' . htmlescape($last !== '' ? $last : __('never', 'mist')) . '</div>';
        if ($stale) {
            echo '<div class="alert alert-warning">' . __s('Asset data is older than the sync interval. Mist may be unreachable from this server; GLPI keeps showing the last known data.', 'mist') . '</div>';
        }
        if ($status !== '' && $status !== 'ok') {
            echo '<div class="alert alert-warning">' . __s('Last sync result', 'mist') . ': ' . htmlescape($status) . '</div>';
        }
        $labels = State::stateLabels();
        $parts = [];
        foreach (State::STATES as $s) {
            $parts[] = htmlescape($labels[$s]) . ' (' . (int) ($counts[$s] ?? 0) . ')';
        }
        echo '<div class="text-muted">' . implode(' · ', $parts) . '</div></div>';

        // Connection
        echo '<h3>' . __s('Connection', 'mist') . '</h3>';
        echo '<div class="mb-2"><label class="form-label" for="mist_host' . $sfx . '">' . __s('Mist API host (region)', 'mist') . '</label>';
        echo '<select class="form-select" id="mist_host' . $sfx . '" name="mist_host"' . $disabled . '>';
        foreach (Config::HOSTS as $h) {
            echo '<option value="' . htmlescape($h) . '"' . (Config::get('mist_host') === $h ? ' selected' : '') . '>' . htmlescape($h) . '</option>';
        }
        echo '</select></div>';
        $has = Config::get('api_token') !== '';
        echo '<div class="mb-2"><label class="form-label" for="api_token' . $sfx . '">' . __s('API token', 'mist') . '</label>';
        echo '<input type="password" autocomplete="new-password" class="form-control" id="api_token' . $sfx . '" name="api_token" value="" placeholder="' . htmlescape($has ? __('Stored - leave blank to keep', 'mist') : __('Not set', 'mist')) . '"' . $disabled . '>';
        if ($has) {
            echo '<div class="form-check mt-1"><input class="form-check-input" type="checkbox" name="api_token_clear" value="1" id="api_token_clear' . $sfx . '"' . $disabled . '><label class="form-check-label" for="api_token_clear' . $sfx . '">' . __s('Remove the stored token', 'mist') . '</label></div>';
        }
        echo '</div>';
        echo '<div class="mb-2">' . __s('Organisation', 'mist') . ': ' . htmlescape(Config::get('org_name') !== '' ? Config::get('org_name') : __('not tested yet', 'mist'))
            . ' · ' . __s('Token roles', 'mist') . ': ' . htmlescape(Config::get('token_roles')) . '</div>';
        // token_roles is stored as "org:read, orgsites:write" by Test connection.
        $privs = [];
        foreach (array_filter(array_map('trim', explode(',', Config::get('token_roles')))) as $pair) {
            $privs[] = ['role' => trim(explode(':', $pair, 2)[1] ?? '')];
        }
        $warn = self::tokenWarning($privs);
        if ($warn !== null) {
            echo '<div class="alert alert-warning">' . htmlescape($warn) . '</div>';
        }
        echo '<div class="form-hint mb-3">' . __s('An HTTP proxy, if needed, is set in Setup > General > System (GLPI proxy); this plugin uses it.', 'mist') . '</div>';
        if ($canedit) {
            echo \Html::submit(__('Test connection', 'mist'), ['name' => 'test_connection', 'class' => 'btn btn-outline-secondary mb-3']);
        }

        // Item types
        echo '<h3>' . __s('GLPI asset category per Mist device type', 'mist') . '</h3>';
        $offered = self::offeredItemtypes();
        foreach (ItemtypeMap::DEVICE_TYPES as $type) {
            $key = ItemtypeMap::configKey($type);
            echo '<div class="mb-2"><label class="form-label" for="' . $key . $sfx . '">' . htmlescape(ItemtypeMap::TYPE_NAMES[$type]) . '</label>';
            echo '<select class="form-select" id="' . $key . $sfx . '" name="' . $key . '"' . $disabled . '><option value="">' . __s('(do not import)', 'mist') . '</option>';
            foreach ($offered as $itemtype => $label) {
                echo '<option value="' . htmlescape($itemtype) . '"' . (Config::get($key) === $itemtype ? ' selected' : '') . '>' . htmlescape($label) . '</option>';
            }
            echo '</select>';
            $reasons = Config::get($key) !== '' ? Capabilities::missingReasons(Config::get($key), Capabilities::enabledCapacities(Config::get($key))) : [];
            foreach ($reasons as $field => $why) {
                echo '<div class="form-hint text-warning">' . htmlescape(FieldCatalog::labels()[$field] . ': ' . $why) . '</div>';
            }
            echo '</div>';
        }

        // Fields
        echo '<h3 class="mt-3">' . __s('Fields Mist may update on every sync', 'mist') . '</h3>';
        echo '<div class="form-hint">' . __s('New assets always get every field. A field a technician edits in GLPI is locked by GLPI and never overwritten.', 'mist') . '</div>';
        $enabled = Config::enabledFields();
        foreach (FieldCatalog::labels() as $field => $label) {
            $id = 'mist-field-' . $field . $sfx;
            echo '<div class="form-check"><input class="form-check-input" type="checkbox" name="update_fields[]" value="' . htmlescape($field) . '" id="' . $id . '"'
                . (in_array($field, $enabled, true) ? ' checked' : '') . $disabled . '><label class="form-check-label" for="' . $id . '">' . htmlescape($label) . '</label></div>';
        }

        // Schedule
        echo '<h3 class="mt-3">' . __s('Schedule', 'mist') . '</h3>';
        echo '<div class="mb-2"><label class="form-label" for="asset_sync_days' . $sfx . '">' . __s('Asset sync every (days)', 'mist') . '</label>';
        echo '<input type="number" min="1" max="365" class="form-control" id="asset_sync_days' . $sfx . '" name="asset_sync_days" value="' . htmlescape(Config::get('asset_sync_days')) . '"' . $disabled . '></div>';
        if ($canedit) {
            echo \Html::submit(__('Schedule sync now', 'mist'), ['name' => 'schedule_now', 'class' => 'btn btn-outline-secondary mb-3']);
        }

        // Site map
        echo '<h3 class="mt-3">' . __s('Mist site → GLPI entity and location', 'mist') . '</h3>';
        echo '<div class="form-hint">' . __s('A site without an entity is not imported. The site list fills after the first sync.', 'mist') . '</div>';
        $rows = (new DbSiteStore())->rows();
        if ($rows === []) {
            echo '<div class="text-muted">' . __s('No sites yet - save the token, Test connection, then Schedule sync now.', 'mist') . '</div>';
        } else {
            echo '<table class="table table-sm"><tr><th>' . __s('Mist site', 'mist') . '</th><th>' . __s('Entity') . '</th><th>' . __s('Location') . '</th></tr>';
            foreach ($rows as $row) {
                $k = (string) $row['site_key'];
                echo '<tr><td>' . htmlescape($row['name']) . ($row['is_missing'] ? ' <span class="text-warning">(' . __s('no longer in Mist', 'mist') . ')</span>' : '') . '</td><td>';
                \Entity::dropdown([
                    'name'                => 'sitemap[' . $k . '][entities_id]',
                    'value'               => (int) $row['entities_id'],
                    'display_emptychoice' => true,
                    'emptylabel'          => __('(not mapped)', 'mist'),
                    'condition'           => ['glpi_entities.id' => ['>', 0]],
                    'entity'              => -1,
                    'readonly'            => !$canedit,
                    'rand'                => 'e' . md5($k . $sfx),
                ]);
                echo '</td><td>';
                \Location::dropdown([
                    'name'     => 'sitemap[' . $k . '][locations_id]',
                    'value'    => (int) $row['locations_id'],
                    'entity'   => -1,
                    'readonly' => !$canedit,
                    'rand'     => 'l' . md5($k . $sfx),
                ]);
                echo '</td></tr>';
            }
            echo '</table>';
        }

        if ($canedit) {
            echo '<div class="mt-2">' . \Html::submit(_sx('button', 'Save'), ['name' => 'update']) . '</div>';
        }
        \Html::closeForm();
    }
}
```

`front/config.php`:
```php
<?php

use GlpiPlugin\Mist\Config;
use GlpiPlugin\Mist\Cron;
use GlpiPlugin\Mist\Mist\ClientException;
use GlpiPlugin\Mist\RightDefinition;
use GlpiPlugin\Mist\SiteMap;
use GlpiPlugin\Mist\SuiteConfig;
use GlpiPlugin\Mist\Sync\DbSiteStore;
use GlpiPlugin\Pgnsuite\ConfigTab;

include('../../../inc/includes.php');

Session::checkRight(RightDefinition::CONFIG, READ);

$back = static function (): void {
    if (!empty($_POST[SuiteConfig::FROM_SUITE_FIELD])) {
        Html::redirect(ConfigTab::getReturnUrl(SuiteConfig::SECTION));
    }
    Html::back();
};

if (isset($_POST['update'])) {
    Session::checkRight(RightDefinition::CONFIG, UPDATE);
    $before = Config::get('asset_sync_days');
    $result = Config::sanitize($_POST, array_keys(SuiteConfig::offeredItemtypes()));
    Config::set($result['values']);
    $store = new DbSiteStore();
    $store->saveMapping(SiteMap::sanitize((array) ($_POST['sitemap'] ?? []), array_column($store->rows(), 'site_key')));
    if (($result['values']['asset_sync_days'] ?? $before) !== $before) {
        Cron::setFrequency(Config::syncSeconds());
    }
    foreach ($result['errors'] as $error) {
        Session::addMessageAfterRedirect(htmlescape($error), false, ERROR);
    }
    if ($result['errors'] === []) {
        Session::addMessageAfterRedirect(__s('Settings saved', 'mist'));
    }
    $back();
}

if (isset($_POST['test_connection'])) {
    Session::checkRight(RightDefinition::CONFIG, UPDATE);
    try {
        $client = Cron::buildClient();
        $privs  = $client->orgPrivileges($client->self());
        $org    = array_values(array_filter($privs, static fn ($p) => $p['scope'] === 'org'))[0] ?? $privs[0] ?? null;
        if ($org === null) {
            throw new ClientException('this token has no organisation privilege');
        }
        Config::set([
            'org_key'     => $org['org_id'],
            'org_name'    => $org['name'],
            'token_roles' => implode(', ', array_map(static fn ($p) => $p['scope'] . ':' . $p['role'], $privs)),
        ]);
        Session::addMessageAfterRedirect(htmlescape(sprintf(__('Connected to Mist organisation %s', 'mist'), $org['name'])));
    } catch (ClientException $e) {
        Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
    }
    $back();
}

if (isset($_POST['schedule_now'])) {
    Session::checkRight(RightDefinition::CONFIG, UPDATE);
    Cron::scheduleNow();
    Session::addMessageAfterRedirect(__s('Asset sync scheduled; the CLI cron runs it within a minute.', 'mist'));
    $back();
}

// Users who can open Setup > General get the PGN Suite tab instead (hub §5).
if (Session::haveRight('config', READ)) {
    Html::redirect(ConfigTab::getReturnUrl(SuiteConfig::SECTION));
}

// Standalone page for Mist admins without core `config` READ. No menu entry.
Html::header('Juniper Mist', '', 'mist', 'device');
SuiteConfig::showForm();
Html::footer();
```

Note: the Test connection call needs `org_key` only after it succeeds. Before that, `Client::self()` does not need an org (it calls `/self`), so `buildClient()` with an empty `org_key` is fine here.

- [ ] **Step 4: Run tests and lint**

Run: `C:/php/php.exe tests/sitemap_test.php; C:/php/php.exe tests/suiteconfig_static_test.php; C:/php/php.exe -l src/SuiteConfig.php; C:/php/php.exe -l front/config.php`
Expected: both `ALL PASS`; no syntax errors.

- [ ] **Step 5: Ask the orchestrator for the config-tab order**

The PGN Suite **config** tab orders are not allocated in the hub (only AssetTab orders are). `80` is used above. Send one line to the live `pgn-glpi-suite-*` session (find it with `ListAgents`): "mist SuiteConfig section order 80 in the PGN Suite config tab: OK or change?" Apply its answer before Task 15.

- [ ] **Step 6: Commit** — `feat: Setup section (connection test, category map, fields, schedule, site map)`

---

### Task 14: Plugin wiring, selfcheck

**Files:**
- Modify: `setup.php` (`plugin_init_mist`)
- Create: `src/SelfCheck.php`, `tools/selfcheck.php`
- Test: `tests/wiring_test.php`

**Interfaces:**
- Consumes: everything above.
- Produces: `SelfCheck::checks(): array<string, callable(): void>` (runs on the VM through `tools/selfcheck.php [filter]`).

- [ ] **Step 1: Write the failing test**

`tests/wiring_test.php`:
```php
<?php

require __DIR__ . '/bootstrap.php';

$src = (string) file_get_contents(MIST_ROOT . '/setup.php');
check('csrf compliant', str_contains($src, "\$PLUGIN_HOOKS['csrf_compliant']['mist'] = true"));
check('token secured via core', str_contains($src, "\$PLUGIN_HOOKS['secured_configs']['mist'] = \\GlpiPlugin\\Mist\\Config::SECURED"));
check('rights tab on Profile', str_contains($src, "registerClass(\\GlpiPlugin\\Mist\\Profile::class, ['addtabon' => ['Profile']])"));
check('own sector (array-of-classes form)', str_contains($src, "\$PLUGIN_HOOKS['menu_toadd']['mist'] = ['mist' => [\\GlpiPlugin\\Mist\\Menu::class]]"));
check('ConfigTab loaded without autoloader', str_contains($src, "class_exists(\\GlpiPlugin\\Pgnsuite\\ConfigTab::class, false)"));
check('ConfigTab hook to SuiteConfig::section', str_contains($src, "\\GlpiPlugin\\Mist\\SuiteConfig::class . '::section'"));
check('no AssetTab registration before Plan 2', !str_contains($src, 'AssetTab::register('));
check('no class_exists filtering of asset types at init', !preg_match('/class_exists\(\$/', $src));

$sc = (string) file_get_contents(MIST_ROOT . '/tools/selfcheck.php');
check('selfcheck boots the Kernel (not inc/includes.php)', str_contains($sc, '(new \\Glpi\\Kernel\\Kernel())->boot()') && !str_contains($sc, 'inc/includes.php'));

$checks = (string) file_get_contents(MIST_ROOT . '/src/SelfCheck.php');
foreach (['schema/tables', 'rights/registered', 'rights/super-admin-full', 'cron/device-sync', 'autoupdate/row', 'config/token-secured', 'suite/lib-shas', 'itemtypes/loadable', 'itemtypes/capabilities', 'lookup/smoke', 'mist/connection'] as $name) {
    check("selfcheck has {$name}", str_contains($checks, "'{$name}'"));
}

done();
```

- [ ] **Step 2: Run to verify it fails**

Run: `C:/php/php.exe tests/wiring_test.php`
Expected: FAIL lines.

- [ ] **Step 3: Implement**

`setup.php` — replace `plugin_init_mist()`:
```php
function plugin_init_mist()
{
    global $PLUGIN_HOOKS;

    // GLPI 11's CheckCsrfListener validates + consumes CSRF tokens - never checkCSRF() ourselves.
    $PLUGIN_HOOKS['csrf_compliant']['mist'] = true;

    // Core encrypts these on write (GLPIKey::getConfigs maps them to plugin:mist).
    $PLUGIN_HOOKS['secured_configs']['mist'] = \GlpiPlugin\Mist\Config::SECURED;

    \Plugin::registerClass(\GlpiPlugin\Mist\Profile::class, ['addtabon' => ['Profile']]);

    // Array-of-classes value is mandatory for a NEW sector (hub §4).
    $PLUGIN_HOOKS['menu_toadd']['mist'] = ['mist' => [\GlpiPlugin\Mist\Menu::class]];

    // Shared "PGN Suite" tab on Setup > General (hub §5). class_exists(..., false) skips the
    // autoloader, which would look for a nonexistent plugins/pgnsuite/.
    if (!class_exists(\GlpiPlugin\Pgnsuite\ConfigTab::class, false)) {
        require_once __DIR__ . '/lib/pgnsuite/ConfigTab.php';
    }
    \GlpiPlugin\Pgnsuite\ConfigTab::register();
    $PLUGIN_HOOKS[\GlpiPlugin\Pgnsuite\ConfigTab::HOOK]['mist'] =
        \GlpiPlugin\Mist\SuiteConfig::class . '::section';

    // lib/pgnsuite/AssetTab.php ships byte-identical, but the Monitoring section is Plan 2.
}
```

`src/SelfCheck.php`:
```php
<?php

namespace GlpiPlugin\Mist;

use GlpiPlugin\Mist\Assets\Capabilities;
use GlpiPlugin\Mist\Assets\ItemtypeMap;
use GlpiPlugin\Mist\Matching\DbAssetLookup;

/** Runtime checks against the real GLPI + DB. Run on the VM via tools/selfcheck.php. */
final class SelfCheck
{
    /** @return array<string, callable(): void> */
    public static function checks(): array
    {
        return [
            'schema/tables' => static function (): void {
                global $DB;
                self::assert($DB->tableExists('glpi_plugin_mist_devices') && $DB->tableExists('glpi_plugin_mist_sites'), 'mist tables missing - re-run plugin:install');
            },
            'rights/registered' => static function (): void {
                $all = array_keys(\ProfileRight::getAllPossibleRights());
                self::assert(array_diff(RightDefinition::names(), $all) === [], 'plugin rights not registered');
            },
            'rights/super-admin-full' => static function (): void {
                global $DB;
                foreach ($DB->request(['FROM' => 'glpi_profilerights', 'WHERE' => ['name' => 'config']]) as $row) {
                    if (((int) $row['rights'] & UPDATE) !== UPDATE) {
                        continue;
                    }
                    $mine = \ProfileRight::getProfileRights((int) $row['profiles_id'], RightDefinition::names());
                    foreach (RightDefinition::ALL as $name => $mask) {
                        self::assert((int) ($mine[$name] ?? 0) === $mask, "profile {$row['profiles_id']} lacks full {$name}");
                    }
                }
            },
            'cron/device-sync' => static function (): void {
                $task = new \CronTask();
                self::assert($task->getFromDBbyName(Cron::class, 'DeviceSync'), 'DeviceSync cron not registered');
                self::assert((int) $task->fields['mode'] === \CronTask::MODE_EXTERNAL, 'DeviceSync is not in CLI mode');
                self::assert((int) $task->fields['frequency'] === Config::syncSeconds(), 'DeviceSync frequency differs from Setup (' . $task->fields['frequency'] . 's)');
            },
            'autoupdate/row' => static function (): void {
                $aus = new \AutoUpdateSystem();
                self::assert($aus->getFromDB((int) Config::get('autoupdatesystems_id')) && $aus->fields['name'] === 'Juniper Mist', 'AutoUpdateSystem "Juniper Mist" missing - re-run plugin:install');
            },
            'config/token-secured' => static function (): void {
                self::assert((new \GLPIKey())->isConfigSecured(Config::CONTEXT, 'api_token'), 'api_token is not a secured config');
                $raw = Config::get('api_token');
                self::assert($raw !== '', 'Setup > Juniper Mist: no API token stored');
                self::assert($raw !== Config::token(), 'api_token is stored in clear text');
            },
            'suite/lib-shas' => static function (): void {
                $expected = [
                    'ConfigTab.php' => '008C4C817DB2E42040915136108CD41917C34760A8F4CDDC60E46BDB208F39D0',
                    'AssetTab.php'  => 'C7F6C88B58BE9A7AAF172F3A2F2DBAAFBB07B0CE1898BA5A74A0EDB61EA143A9',
                ];
                foreach ($expected as $file => $sha) {
                    $actual = strtoupper((string) hash_file('sha256', dirname(__DIR__) . '/lib/pgnsuite/' . $file));
                    self::assert($actual === $sha, "lib/pgnsuite/{$file} is not canonical ({$actual})");
                }
            },
            'itemtypes/loadable' => static function (): void {
                $mapped = array_values(array_filter(array_map([Config::class, 'itemtypeFor'], ItemtypeMap::DEVICE_TYPES)));
                $missing = (new DbAssetLookup($mapped))->missingItemtypes();
                self::assert($missing === [], 'mapped asset types not loadable here: ' . implode(', ', $missing));
                foreach (['ap', 'switch'] as $type) {
                    self::assert(Config::itemtypeFor($type) !== '', "no GLPI asset type mapped for {$type} (Setup > Juniper Mist)");
                }
            },
            'itemtypes/capabilities' => static function (): void {
                $problems = [];
                foreach (ItemtypeMap::DEVICE_TYPES as $type) {
                    $it = Config::itemtypeFor($type);
                    if ($it === '') {
                        continue;
                    }
                    foreach (Capabilities::missingReasons($it, Capabilities::enabledCapacities($it)) as $field => $why) {
                        $problems[] = "{$type} -> {$it}: {$field}: {$why}";
                    }
                }
                self::assert($problems === [], implode('; ', $problems));
            },
            'lookup/smoke' => static function (): void {
                $mapped = array_values(array_filter(array_map([Config::class, 'itemtypeFor'], ItemtypeMap::DEVICE_TYPES)));
                $lookup = new DbAssetLookup($mapped);
                self::assert($lookup->bySerial('__mist_selfcheck_no_such_serial__') === [], 'serial lookup returned rows for a nonsense serial');
                self::assert($lookup->byMac('000000000000') === [], 'MAC lookup returned rows for 00:00:00:00:00:00');
                self::assert($lookup->nameOrIpTaken('__mist_selfcheck__', '192.0.2.254') === false, 'name/IP lookup returned true for nonsense');
            },
            'mist/connection' => static function (): void {
                // Expected to FAIL until VM egress to the Mist host is open (spec §13 item 1).
                $client = Cron::buildClient();
                $privs  = $client->orgPrivileges($client->self());
                self::assert($privs !== [], 'connected, but the token has no organisation privilege');
            },
        ];
    }

    private static function assert(bool $cond, string $msg): void
    {
        if (!$cond) {
            throw new \RuntimeException($msg);
        }
    }
}
```

`tools/selfcheck.php`:
```php
<?php

/**
 * mist runtime self-check. On the VM:
 *   sudo -u nginx php /data/www/glpi/plugins/mist/tools/selfcheck.php [filter]
 * Prints PASS/FAIL per check; exit 1 on any failure.
 */

global $DB, $CFG_GLPI;

$glpiRoot = null;
foreach ([dirname(__DIR__, 3), dirname(__DIR__, 4), dirname(__DIR__, 2)] as $candidate) {
    if (is_file($candidate . '/vendor/autoload.php') && is_file($candidate . '/src/Glpi/Kernel/Kernel.php')) {
        $glpiRoot = $candidate;
        break;
    }
}
if ($glpiRoot === null) {
    fwrite(STDERR, "selfcheck: cannot locate GLPI root from " . __DIR__ . "\n");
    exit(2);
}

// Same bootstrap as core front/cron.php (11.0.5): inc/includes.php boots nothing in GLPI 11.
require_once $glpiRoot . '/vendor/autoload.php';
(new \Glpi\Kernel\Kernel())->boot();

$filter = $argv[1] ?? '';
$fail   = 0;
$pass   = 0;
foreach (\GlpiPlugin\Mist\SelfCheck::checks() as $name => $check) {
    if ($filter !== '' && !str_contains($name, $filter)) {
        continue;
    }
    try {
        $check();
        $pass++;
        echo "PASS {$name}\n";
    } catch (\Throwable $e) {
        $fail++;
        echo "FAIL {$name} -- " . $e->getMessage() . "\n";
    }
}
echo ($fail === 0 ? 'ALL PASS' : 'FAILED') . " ({$pass} passed, {$fail} failed)\n";
exit($fail === 0 ? 0 : 1);
```

- [ ] **Step 4: Run all tests and lint every PHP file**

Run:
```powershell
C:/php/php.exe tests/run_all.php
Get-ChildItem -Recurse -Include *.php -Path setup.php,install,src,front,tools,lib | ForEach-Object { C:/php/php.exe -l $_.FullName } | Select-String -NotMatch 'No syntax errors'
```
Expected: `SUITES OK`; the second command prints nothing.

- [ ] **Step 5: Commit** — `feat: plugin wiring and VM selfcheck`

---

### Task 15: Version bump, runbook, release v0.1.0 (local)

**Files:**
- Modify: `setup.php` (`PLUGIN_MIST_VERSION` → `0.1.0`)
- Create: `CHANGELOG.md`, `docs/runbook-v0.1.0.md`, `tools/release_check.py`
- Test: `tests/setup_test.php` (add version assertion)

**Interfaces:**
- Consumes: the whole plugin.
- Produces: tag `0.1.0` (local), `mistv0.1.0.zip` (repo root, gitignored), local GLPI copy at `C:/Users/<user>/Downloads/glpi/plugins/mist/`, hub §2 row 8 + §7 entry.

- [ ] **Step 1: Add the version assertion, see it fail, bump**

In `tests/setup_test.php`, before `done();`:
```php
check('release version is 0.1.0', PLUGIN_MIST_VERSION === '0.1.0');
```
Run `C:/php/php.exe tests/setup_test.php` and expect FAIL. Then set `define('PLUGIN_MIST_VERSION', '0.1.0');` in `setup.php` and re-run: PASS.

- [ ] **Step 2: Write `CHANGELOG.md`**

```markdown
# Changelog

## 0.1.0

- First release: Juniper Mist (cloud, api.ac2.mist.com) -> GLPI 11 asset import.
- CLI cron `DeviceSync` (every 14 days, adjustable; "Schedule sync now" in Setup) reads Mist
  sites, inventory and device stats (GET only) and creates/updates GLPI assets:
  Access Point -> Wireless, Switch -> Network Devices, Firewall/gateway -> Security.
- Existing assets are recognised by serial, then MAC; ambiguous matches, assets owned by another
  inventory source, and name/IP collisions go to "Needs review" and are never written.
- An existing manual asset is adopted: Mist fills only empty fields, differing fields are locked
  and shown; "Use Mist values" applies them.
- Per-field update choice in Setup; human edits are protected by GLPI's own locked fields.
- Sites must be mapped to an entity (and optionally a location) before their devices import.
- Devices page (menu Juniper Mist) with pin/unpin, Use Mist values, Retry; CSV export via GLPI search.
- Mist unreachable: nothing changes; Setup shows the last successful sync and a stale warning.
- Not in this release: Monitoring section, alarms (Plan 2), tickets (later spec).
```

- [ ] **Step 3: Write `tools/release_check.py`**

```python
"""Verify a mist release zip and optionally install it into the local GLPI copy.

Usage:
  python tools/release_check.py mistv0.1.0.zip
  python tools/release_check.py mistv0.1.0.zip --install C:/Users/<user>/Downloads/glpi/plugins

Reads bytes straight from the archive (never from an extraction, hub §5) and never uses a
fallback that could print a passing value when a step cannot run.
"""
import hashlib
import re
import shutil
import sys
import zipfile
from pathlib import Path

CANON = {
    "mist/lib/pgnsuite/ConfigTab.php": "008C4C817DB2E42040915136108CD41917C34760A8F4CDDC60E46BDB208F39D0",
    "mist/lib/pgnsuite/AssetTab.php": "C7F6C88B58BE9A7AAF172F3A2F2DBAAFBB07B0CE1898BA5A74A0EDB61EA143A9",
}


def sha(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest().upper()


def main() -> int:
    if len(sys.argv) < 2:
        print(__doc__)
        return 2
    zpath = Path(sys.argv[1])
    install_dir = Path(sys.argv[sys.argv.index("--install") + 1]) if "--install" in sys.argv else None
    ok = True

    with zipfile.ZipFile(zpath) as z:
        files = [n for n in z.namelist() if not n.endswith("/")]
        print(f"entries: {len(files)}")
        bad_root = [n for n in files if not n.startswith("mist/")]
        if bad_root:
            print(f"FAIL entries outside mist/: {bad_root[:5]}")
            ok = False
        if any("\\" in n for n in files):
            print("FAIL backslash in entry names (Compress-Archive?)")
            ok = False
        for name, want in CANON.items():
            got = sha(z.read(name)) if name in files else "missing"
            print(("PASS " if got == want else "FAIL ") + f"{name} {got}")
            ok &= got == want
        leaked = [n for n in files if n.startswith(("mist/tests/", "mist/docs/")) or n.endswith((".zip", ".mist-token"))]
        if leaked:
            print(f"FAIL dev files in zip: {leaked[:5]}")
            ok = False
        m = re.search(rb"PLUGIN_MIST_VERSION',\s*'([^']+)'", z.read("mist/setup.php"))
        version = m.group(1).decode() if m else "missing"
        print(f"setup.php version: {version}")
        if f"v{version}.zip" not in zpath.name:
            print(f"FAIL zip name {zpath.name} does not carry version {version}")
            ok = False

        if install_dir is not None and ok:
            target = install_dir / "mist"
            if target.exists():
                print(f"FAIL {target} exists: move it OUTSIDE plugins/ first (hub §3), then re-run")
                return 1
            z.extractall(install_dir)
            on_disk = [p for p in target.rglob("*") if p.is_file()]
            print(f"installed: {len(on_disk)} files into {target}")
            if len(on_disk) != len(files):
                print("FAIL installed file count differs from zip")
                ok = False
            for name, want in CANON.items():
                got = sha((install_dir / name).read_bytes())
                print(("PASS " if got == want else "FAIL ") + f"installed {name}")
                ok &= got == want
            m2 = re.search(r"PLUGIN_MIST_VERSION',\s*'([^']+)'", (target / "setup.php").read_text(encoding="utf-8"))
            print(("PASS " if m2 and m2.group(1) == version else "FAIL ") + "installed setup.php version")
            ok &= bool(m2 and m2.group(1) == version)

    print("RELEASE OK" if ok else "RELEASE FAILED")
    return 0 if ok else 1


if __name__ == "__main__":
    sys.exit(main())
```

Note: unlike opmanager's checker, this one refuses to `rmtree` an existing folder. The hub §3 rule is to move the old folder **outside** `plugins/` by hand, and never leave a sibling copy inside it.

- [ ] **Step 4: Write `docs/runbook-v0.1.0.md`**

```markdown
# mist v0.1.0 — VM deploy and verification runbook

Run each step on PROD-GLPI-VM and paste the output back to the mist session. A step that depends
on production data has a "case untested in production" option. Use it instead of ticking a box
the data never exercised (hub §4).

## 0. Prerequisites
- [ ] Network team opened PROD-GLPI-VM -> api.ac2.mist.com:443 (direct or via proxy).
      Check: `curl -s -o /dev/null -w '%{http_code}\n' https://api.ac2.mist.com/api/v1/self` -> `401`.
      If a proxy is required, set it in GLPI Setup > General > System (proxy) before step 3.
- [ ] A Mist org API token is available (read-only recommended; the current token has
      site-level write, and the plugin never uses it).
- [ ] Wireless definition (and Security, if gateways exist) has the Network ports and Components capacities.

## 1. Install
- [ ] Copy `mistv0.1.0.zip` to the VM and extract it to `/data/www/glpi/plugins/mist`.
- [ ] `sudo -u nginx php /data/www/glpi/bin/console plugin:install mist --username=<admin>`
- [ ] `sudo -u nginx php /data/www/glpi/bin/console plugin:activate mist`
- [ ] Setup > Plugins shows "Juniper Mist 0.1.0, Enabled" (screenshot).

## 2. Setup
- [ ] Setup > General > PGN Suite > Juniper Mist: host `api.ac2.mist.com`, paste the token, Save.
- [ ] Click **Test connection**: the message names the organisation ORG-A, and token roles are shown.
- [ ] Category map: Access Point = Wireless, Switch = Network Devices, Firewall = Security.
- [ ] No warning under the categories about missing capacities (or note which one).

## 3. Selfcheck
- [ ] `sudo -u nginx php /data/www/glpi/plugins/mist/tools/selfcheck.php` -> paste the output.
      Every check must PASS. `mist/connection` FAILs only if step 0 is not done.

## 4. First sync = dry run (no site mapped)
- [ ] Setup: **Schedule sync now**, wait 1-2 minutes (or run
      `sudo -u nginx php /data/www/glpi/front/cron.php DeviceSync`).
- [ ] `tail -5 /data/www/glpi/files/_log/mist.log` -> expect `fetched ~531 … created 0 … site_unmapped ~531`.
- [ ] Devices page: every device "Site not mapped". **No GLPI asset was created** (check
      Assets > Wireless and Network Devices counts before/after).

## 5. Ownership check (guardrail 2)
- [ ] Paste the output of:
      `SELECT autoupdatesystems_id, is_dynamic, COUNT(*) FROM glpi_networkequipments WHERE is_deleted=0 GROUP BY 1,2;`
      `SELECT autoupdatesystems_id, is_dynamic, COUNT(*) FROM glpi_assets_assets WHERE assets_assetdefinitions_id=5 AND is_deleted=0 GROUP BY 1,2;`
      Anything other than `0/0` (manual) is another source: those assets go to review, not adoption.

## 6. Map ONE small site
- [ ] Setup > site map: one small site -> its entity (+ location), Save, Schedule sync now.
- [ ] Log: `created N` for that site only; other devices still `site_unmapped`.
- [ ] Open one created AP **on screen**: category Wireless, name, model, serial, manufacturer
      Juniper Networks, location, port "Mist management" with MAC + IP, firmware. SQL alone does not count (hub §4).

## 7. Lock test (guardrail 1)
- [ ] Edit the name of one created asset in GLPI and save. Schedule sync now.
- [ ] On screen, the edited name stayed. The device page shows it under "Differences with GLPI".

## 8. Adoption (if an existing manual switch is in the mapped site)
- [ ] Device page shows "Adopted existing asset: Yes" and "Kept GLPI values". The asset's "Locked fields" tab lists them.
- [ ] Click **Use Mist values** -> the asset shows Mist's values.
- [ ] or: "case untested in production" (no manual asset in the mapped site).

## 9. Mist unreachable (DR-SOV-01)
- [ ] Temporarily set the token to a wrong value (or block egress), Schedule sync now.
- [ ] Log shows the error. Assets and the Devices page are unchanged. Setup shows "Last sync result: error …"
      and "Last successful asset sync" keeps its time. Restore the token.

## 10. Remaining cases
- [ ] Device missing from Mist -> "Missing from Mist: Yes", asset untouched — or "case untested in production".
- [ ] Serial on two GLPI assets -> review — or "case untested in production".
```

> **Note (2026-10-07, Plan 1b R7 — per-entity rework).** The runbook text above predates the
> per-connection model (`docs/superpowers/plans/2026-10-07-mist-plan1b-entity-rework.md`). When
> writing `docs/runbook-v0.1.0.md`, the runbook must:
> - (a) start with **"create the first connection (owner entity = the entity chosen in spec §13
>   item 8) and run Test connection"** in Setup > Juniper Mist (connection list → the
>   connection's own page, `front/connection.form.php`), before the selfcheck-driven dry run;
>   "token", "site map" and "Last sync result" steps above then refer to that connection's page;
> - (b) include spec §14 runbook step 8, the **two-entity check, on screen**: log in as a user of
>   subsidiary A (not Super-Admin, no access to B); the Devices list shows only A's devices;
>   opening B's device form URL is refused; an action posted with a B device id is refused;
>   export contains only A; devices of unmapped sites are not visible (unless A owns the
>   connection);
> - (c) record that selfcheck `mist/connection` stays **expected-fail until VM egress to the Mist
>   host is open** (spec §13 item 1); the other checks (including `connections/secured`,
>   `connections/orphans`, `connections/scope`, and `suite/lib-shas` with Menu r2
>   `34F40CBB…CCF88`) must pass.

- [ ] **Step 5: Run everything, commit, tag**

```powershell
C:/php/php.exe tests/run_all.php
git add -A
git commit -F msg.txt   # "release: mist 0.1.0"
git tag 0.1.0
git archive --format=zip --prefix=mist/ -o mistv0.1.0.zip 0.1.0
python tools/release_check.py mistv0.1.0.zip
```
Expected: `SUITES OK`; `RELEASE OK` (entries listed, both SHAs PASS, version 0.1.0, no tests/docs).

- [ ] **Step 6: Install into the local GLPI copy (hub §3)**

If `C:/Users/<user>/Downloads/glpi/plugins/mist` exists, move it to this session's scratchpad first. Then run:
```powershell
python tools/release_check.py mistv0.1.0.zip --install C:/Users/<user>/Downloads/glpi/plugins
```
Expected: `installed: N files`, both installed SHAs PASS, installed version PASS, `RELEASE OK`.

- [ ] **Step 7: Record in the hub**

Re-read the hub's header, §2 row 8 and the top of §7 first; another session may have edited them. Then:
- §2 row 8 status: "v0.1.0 built, tag `0.1.0` local, `mistv0.1.0.zip` SHA-256 `<sha>`, not deployed; waits on VM egress to api.ac2.mist.com".
- §7 entry: the release, test count (anchored `^PASS` count from `run_all`), the local GLPI copy sync, and any orchestrator answer from Task 13 Step 5.
- Bump "Last updated".
- No push and no GitHub Release: 0.1.0 is neither `x.0.0` nor `x.10.0`.

