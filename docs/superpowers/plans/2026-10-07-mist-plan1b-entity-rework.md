# Mist Plan 1b — Per-Entity Rework Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Rework the unreleased Plan 1 code (branch `feat/plan1-foundation`, tasks 1–14) so the plugin follows spec revision D23–D29: Mist connections are records owned by an entity, every device row is stamped with an entity at sync, Devices actions check the row and the target asset, and the plugin uses the shared ICT Tools menu.

**Architecture:** Additive first, then switch over. R1 closes the access hole (row + asset checks, `entities_id` on devices). R2 adds the connection table and class. R3 adds the pure entity rules (stamp, scope, `other_entity`). R4 makes the stores, `DeviceSync` and `Cron` work per connection. R5 moves Setup to a connection list + per-connection form and removes the old single-connection config keys. R6 swaps in the shared Menu/ConfigTab/AssetTab files. R7 updates selfcheck, spec, hub.

**Tech Stack:** PHP 8.4 offline test harness (`C:/php/php.exe tests/run_all.php`, no GLPI), GLPI 11.0.5 plugin (CommonDBTM, Session, GLPIKey), MySQL via `$DB`.

**Spec:** `docs/superpowers/specs/2026-10-01-mist-design.md` (revision 2026-10-06, commit 80260b8; decisions D23–D29, §5, §6.3, §7, §8, §9.1, §13 items 8–10, §14).

## Global Constraints

- Offline tests: run one suite with `C:/php/php.exe tests/<name>_test.php`, all with `C:/php/php.exe tests/run_all.php`. Count results with an anchored grep (`^PASS`), never bare `PASS`. Baseline before this plan: `SUITES OK`.
- A new test must be seen **red** before the code that fixes it (Step 2 of every task).
- Tests that grep source (`str_contains`) are accepted for GLPI-bound code (no GLPI offline); runtime behaviour is proven by `tools/selfcheck.php` and the two-entity runbook on the VM.
- Commit recipe (every commit step; the message file lives OUTSIDE the repo, never commit it):
  ```powershell
  $m = Join-Path $env:TEMP 'mist_msg.txt'
  Set-Content -Path $m -Encoding utf8 -Value @'
  <subject>

  <body line(s)>

  <the attribution line the session was given, after a blank line>
  '@
  git add <files listed in the step>
  git commit -F $m
  ```
- Never push, never tag, never create a remote. Do not read `…/Downloads/glpi/config/` or `…/glpi/files/`.
- Schema rules (hub §4): keys `INT UNSIGNED`; external ids `VARCHAR *_key`; dates `TIMESTAMP` only; no `DATETIME`.
- No `is_recursive` column on any mist table (suite rule 13: nothing shares downward automatically).
- Cron/CLI code never calls `getEntitiesRestrictCriteria` and sets the entity explicitly on every write (suite rule 10). Session-driven reads always restrict (rule 5).
- The Mist client stays GET-only and ext-curl. The token is never logged and never rendered into HTML.
- No count badges next to headings (hub §4). Any DOM id this plan adds starts with `mist-`.
- Interim state: between R4 and R5 `SuiteConfig`, `front/config.php` and `SelfCheck` still call the old single-connection API and are broken at runtime. Reviewers must not flag that; do not deploy between R4 and R5. The tests stay green because they read source text.

## Review Focus

1. **A user in entity A opens or posts an action for a device of entity B** (guessed id): the form refuses, every action returns an error instead of "success" (R1 static tests; VM runbook step 8).
2. **Pin to an asset the device row cannot see** (asset in a sibling entity, or non-recursive in an ancestor): refused (R1 `assetLinkable` tests).
3. **A site mapped, or posted, to an entity outside the connection's scope** — including a stored mapping that drifts out of scope after the owner entity changes: never saved from Setup (R5 `SiteMap` tests), and treated as unmapped with no asset write at sync (R4 `DeviceSync` test).
4. **A serial/MAC hit, or a stored link, on an asset outside the connection's scope**: `review/other_entity`, nothing written, stored link kept (R3 `Resolver` tests).
5. **One connection fails while another succeeds; two untested connections coexist**: the failing connection's rows and status are untouched by the others, `org_key` is NULL until tested so two untested connections do not collide on the unique key (R4 cron test, R2 schema test).

---

### Task R1: Row and asset checks on Device actions (D28)

**Files:**
- Create: `src/EntityScope.php`, `tests/entityscope_test.php`
- Modify: `install/install.php`, `src/Device.php`, `front/device.form.php`, `tests/device_test.php`, `tests/schema_test.php`

**Interfaces:**
- Produces: `EntityScope::assetLinkable(int $row_entity, int $asset_entity, bool $asset_recursive, array $row_ancestors): bool`; `Device::unpin(int $id): ?string`; `Device::retry(int $id): ?string` (now return an error string or null, like `pin`/`applyMistValues`); `Device::canUpdate(): bool`; column `glpi_plugin_mist_devices.entities_id`; function `plugin_mist_upgrade_schema(): void` (idempotent, extended in R2).

- [ ] **Step 1: Write the failing tests**

Create `tests/entityscope_test.php`:

```php
<?php

require __DIR__ . '/bootstrap.php';
load_src('EntityScope');

use GlpiPlugin\Mist\EntityScope;

// Suite rule 9: linkable = in the row's entity, or in an ancestor entity AND recursive.
check('asset in the same entity is linkable', EntityScope::assetLinkable(5, 5, false, [1, 2]));
check('recursive asset in an ancestor is linkable', EntityScope::assetLinkable(5, 2, true, [1, 2]));
check('non-recursive asset in an ancestor is NOT linkable', !EntityScope::assetLinkable(5, 2, false, [1, 2]));
check('asset in an unrelated entity is NOT linkable, recursive or not', !EntityScope::assetLinkable(5, 9, true, [1, 2]));
check('recursive asset in a descendant is NOT linkable (visibility flows down only)', !EntityScope::assetLinkable(2, 5, true, [1]));

done();
```

In `tests/device_test.php` change the `load_src` line to include `EntityScope` before `Device`:

```php
load_src('State', 'RightDefinition', 'Assets/FieldCatalog', 'Assets/ItemtypeMap', 'Assets/AssetPlanner', 'EntityScope', 'Device');
```

and insert before the final `done();`:

```php
$form = (string) file_get_contents(MIST_ROOT . '/front/device.form.php');
check('every action reports the method result (no assumed success)', substr_count($form, '$error = $device->') === 4);
check('Device::canUpdate follows plugin_mist_config, not the read-only monitoring right', (bool) preg_match('/function canUpdate\(\): bool\s*\{[^}]*Session::haveRight\(RightDefinition::CONFIG, UPDATE\)/s', $src));
check('all four actions check the ROW first (suite rule 17)', substr_count($src, '$this->can($id, UPDATE)') === 4);
check('pin checks the target asset right', str_contains($src, '$asset->can($items_id, UPDATE)'));
check('pin applies the suite link-visibility rule (rule 9)', str_contains($src, 'EntityScope::assetLinkable('));
check('apply Mist values checks the asset without the link rule', str_contains($src, '$this->assetGuard((string) $this->fields[\'itemtype\'], (int) $this->fields[\'items_id\'], false)'));
check('form refuses a row the user cannot read', str_contains($src, 'if (!$this->can((int) $ID, READ))'));
check('action buttons only when the user may update this row', str_contains($src, 'if ($this->can((int) $ID, UPDATE))'));
check('asset link only for a user who can open the asset (rule 15)', str_contains($src, '$asset->can($items_id, READ)'));
check('pin picker limited to the row entity (rule 9)', str_contains($src, "'entity_restrict'  => (int) \$f['entities_id']"));
check('entity search option present (core restricts the list, rule 16)', str_contains($src, "'table' => 'glpi_entities'"));
```

In `tests/schema_test.php` add `'entities_id'` to the devices column list (the long `foreach ([...'device_key'...` array) and, before `done();`:

```php
check('devices.entities_id is indexed', str_contains($src, 'KEY `entities_id` (`entities_id`)'));
check('upgrade adds entities_id to an existing devices table', str_contains($src, 'ALTER TABLE') && str_contains($src, 'function plugin_mist_upgrade_schema'));
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `C:/php/php.exe tests/entityscope_test.php; C:/php/php.exe tests/device_test.php; C:/php/php.exe tests/schema_test.php`
Expected: entityscope fatal (`src/EntityScope.php` missing); device_test and schema_test print `FAIL` lines for the new checks.

- [ ] **Step 3: Implement**

Create `src/EntityScope.php`:

```php
<?php

namespace GlpiPlugin\Mist;

/** Pure entity rules (spec §9.1). No GLPI calls: callers pass the entity facts in. */
final class EntityScope
{
    /**
     * Suite rule 9: an asset is linkable from a row when it is in the row's entity, or in an
     * ancestor entity and recursive.
     *
     * @param list<int> $row_ancestors
     */
    public static function assetLinkable(int $row_entity, int $asset_entity, bool $asset_recursive, array $row_ancestors): bool
    {
        return $asset_entity === $row_entity || ($asset_recursive && in_array($asset_entity, $row_ancestors, true));
    }
}
```

In `install/install.php`: in the devices `CREATE TABLE`, add `` `entities_id` INT UNSIGNED NOT NULL DEFAULT 0, `` right after the `id` line and `` KEY `entities_id` (`entities_id`), `` before `` KEY `site_key` (`site_key`) `` (keep the last key without a trailing comma). Add the call `plugin_mist_upgrade_schema();` just before `Config::setDefaults();`. Append at the end of the file:

```php
/**
 * Adds columns introduced after a table was first created. Idempotent. Only a development
 * instance can have the older shape: 0.1.0 was never released.
 */
function plugin_mist_upgrade_schema(): void
{
    global $DB;

    $devices = 'glpi_plugin_mist_devices';
    if ($DB->tableExists($devices) && !$DB->fieldExists($devices, 'entities_id')) {
        $DB->doQuery("ALTER TABLE `$devices` ADD `entities_id` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `id`, ADD KEY `entities_id` (`entities_id`)");
    }
}
```

In `src/Device.php`:

1. Add `use Entity;` to the imports (after `use Dropdown;`).
2. Add after `canPurge()`:

```php
    /** Actions on a device are Setup-level (spec §9): plugin_mist_config UPDATE, not the READ-only monitoring right. */
    public static function canUpdate(): bool
    {
        return Session::haveRight(RightDefinition::CONFIG, UPDATE);
    }
```

3. Replace the whole bodies of `pin`, `unpin`, `applyMistValues` and `retry` with:

```php
    public function pin(int $id, string $itemtype, int $items_id): ?string
    {
        if (!$this->can($id, UPDATE)) {
            return __('You cannot change this device', 'mist');
        }
        $error = self::validatePin($itemtype, $items_id, self::mappedItemtypes());
        if ($error !== null) {
            return $error;
        }
        if ((new DbAssetLookup([$itemtype]))->linkState($itemtype, $items_id) !== 'live') {
            return __('That asset does not exist or is in the trash', 'mist');
        }
        $error = $this->assetGuard($itemtype, $items_id, true);
        if ($error !== null) {
            return $error;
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

    public function unpin(int $id): ?string
    {
        if (!$this->can($id, UPDATE)) {
            return __('You cannot change this device', 'mist');
        }
        $this->update([
            'id'           => $id,
            'itemtype'     => '',
            'items_id'     => 0,
            'is_manual'    => 0,
            'match_source' => '',
            'match_state'  => State::PENDING,
        ]);
        Cron::scheduleNow();
        return null;
    }

    /** "Use Mist values": unlock the adopted fields, write Mist's values, clear the diff. */
    public function applyMistValues(int $id): ?string
    {
        if (!$this->can($id, UPDATE)) {
            return __('You cannot change this device', 'mist');
        }
        if ((int) $this->fields['items_id'] <= 0) {
            return __('This device is not linked to an asset', 'mist');
        }
        $error = $this->assetGuard((string) $this->fields['itemtype'], (int) $this->fields['items_id'], false);
        if ($error !== null) {
            return $error;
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
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
        $this->update(['id' => $id, 'adoption_diff' => '[]']);
        return null;
    }

    public function retry(int $id): ?string
    {
        if (!$this->can($id, UPDATE)) {
            return __('You cannot change this device', 'mist');
        }
        $this->update(['id' => $id, 'match_state' => State::PENDING, 'last_error' => '']);
        Cron::scheduleNow();
        return null;
    }

    /**
     * The user must be allowed to change the asset (core checks its entity). Pinning also needs
     * the asset to be visible from this row's entity (suite rule 9); an already-linked asset
     * (apply Mist values) was matched by the sync and is only rights-checked.
     */
    private function assetGuard(string $itemtype, int $items_id, bool $require_linkable): ?string
    {
        $asset = getItemForItemtype($itemtype);
        if (!$asset instanceof CommonDBTM || !$asset->can($items_id, UPDATE)) {
            return __('You cannot change that asset', 'mist');
        }
        if ($require_linkable) {
            $row_entity = (int) $this->fields['entities_id'];
            if (!EntityScope::assetLinkable($row_entity, (int) $asset->fields['entities_id'], !empty($asset->fields['is_recursive']), array_values(array_map('intval', getAncestorsOf('glpi_entities', $row_entity))))) {
                return __('That asset is not visible from the entity of this device', 'mist');
            }
        }
        return null;
    }
```

   Before replacing, open the current `unpin` body and keep its exact `update([...])` array if it differs from the one above (the lines 114–125 of the current file are authoritative; only the signature, the `can()` guard and `return null` are new).

4. In `rawSearchOptions()` add as the last element of the returned array (after option 20):

```php
            ['id' => 80, 'table' => 'glpi_entities', 'field' => 'completename', 'name' => Entity::getTypeName(1), 'datatype' => 'dropdown', 'massiveaction' => false],
```

5. Replace `assetLink()`:

```php
    private static function assetLink(string $itemtype, int $items_id): string
    {
        if ($itemtype === '' || $items_id <= 0) {
            return '-';
        }
        $asset = getItemForItemtype($itemtype);
        if (!$asset instanceof CommonDBTM) {
            return htmlescape($itemtype . ' #' . $items_id);
        }
        // Rule 15: no live asset data and no link for a user who cannot open the asset.
        if (!$asset->can($items_id, READ)) {
            return htmlescape($asset::getTypeName(1) . ' #' . $items_id);
        }
        return $asset->getLink();
    }
```

6. In `showForm()` replace the first lines (`if (!$this->getFromDB((int) $ID)) { return false; }`) with:

```php
        if (!$this->can((int) $ID, READ)) {
            return false;
        }
```

   Replace `if (Session::haveRight(RightDefinition::CONFIG, UPDATE)) {` (the action form) with `if ($this->can((int) $ID, UPDATE)) {`, and in the `Dropdown::showSelectItemFromItemtypes([...])` call replace `'entity_restrict'  => -1,` with `'entity_restrict'  => (int) $f['entities_id'],`.

In `front/device.form.php` replace the four action blocks with:

```php
if (isset($_POST['pin'])) {
    Session::checkRight(RightDefinition::CONFIG, UPDATE);
    $error = $device->pin($id, (string) ($_POST['itemtype'] ?? ''), (int) ($_POST['items_id'] ?? 0));
    Session::addMessageAfterRedirect($error === null ? __s('Pinned. The asset is written at the next sync (scheduled now).', 'mist') : htmlescape($error), false, $error === null ? INFO : ERROR);
    Html::back();
}
if (isset($_POST['unpin'])) {
    Session::checkRight(RightDefinition::CONFIG, UPDATE);
    $error = $device->unpin($id);
    Session::addMessageAfterRedirect($error === null ? __s('Manual pin removed; the next sync resolves the device again.', 'mist') : htmlescape($error), false, $error === null ? INFO : ERROR);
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
    $error = $device->retry($id);
    Session::addMessageAfterRedirect($error === null ? __s('Sync scheduled; it runs within a minute.', 'mist') : htmlescape($error), false, $error === null ? INFO : ERROR);
    Html::back();
}
```

- [ ] **Step 4: Run all tests to verify they pass**

Run: `C:/php/php.exe tests/run_all.php`
Expected: `SUITES OK`, and `entityscope_test` shows 5 PASS.

- [ ] **Step 5: Commit**

Subject `fix: Devices actions check the row and the target asset (D28)`; files `src/EntityScope.php tests/entityscope_test.php install/install.php src/Device.php front/device.form.php tests/device_test.php tests/schema_test.php`.

---

### Task R2: Connection storage (D24, D25)

**Files:**
- Create: `src/ConnectionInput.php`, `src/Connection.php`, `src/Sync/DbConnectionStore.php`, `tests/connection_test.php`
- Modify: `install/install.php`, `install/uninstall.php`, `setup.php`, `tests/schema_test.php`, `tests/wiring_test.php`

**Interfaces:**
- Consumes: `Config::HOSTS` (existing), `RightDefinition::CONFIG`.
- Produces: table `glpi_plugin_mist_connections`; columns `plugin_mist_connections_id` on sites and devices; `ConnectionInput::sanitize(array $post, ?array $stored, callable $entity_ok, callable $encrypt, array $hosts): array{values: array<string,mixed>, errors: list<string>}`; `Connection::token(array $row): string`; `Connection::scope(int $entity): list<int>`; `Connection::allowedTargets(int $entity): list<int>`; `DbConnectionStore::active(): list<array>`, `::visible(): list<array>`, `::find(int $id): ?array`, `::orgTakenElsewhere(string $host, string $org_key, int $except_id): bool`, `::saveStatus(int $id, array $values): void`.

- [ ] **Step 1: Claim the namespace in the hub (suite protocol §0 rule 2)**

Read §2 of `…/Documents/PGN GLPI Suite/_pgn-glpi-suite.md` and confirm no plugin owns the table `glpi_plugin_mist_connections`. Append one dated entry at the top of §7 (newest first) from `juniper-mist-*`: spec revision 2026-10-06 approved by the user, claims table `glpi_plugin_mist_connections`, `$PLUGIN_HOOKS['secured_fields']['mist']`, review reason `other_entity`, shared Menu entry `mist` order 70, and the rework order R1–R7 of this plan. Bump the header "Last updated" line. (Content only; no code.)

- [ ] **Step 2: Write the failing tests**

Create `tests/connection_test.php`:

```php
<?php

require __DIR__ . '/bootstrap.php';
load_src('ConnectionInput');

use GlpiPlugin\Mist\ConnectionInput;

$hosts  = ['api.mist.com', 'api.ac2.mist.com'];
$ok     = static fn (int $e): bool => in_array($e, [0, 1, 3], true);
$enc    = static fn (string $t): string => 'enc:' . $t;
$base   = ['name' => 'ORG-A', 'entities_id' => '1', 'mist_host' => 'api.ac2.mist.com', 'is_active' => '1'];

$r = ConnectionInput::sanitize($base, null, $ok, $enc, $hosts);
check('valid add has no errors', $r['errors'] === [], implode('; ', $r['errors']));
check('values carry name, entity, host, active', $r['values'] === ['name' => 'ORG-A', 'entities_id' => 1, 'mist_host' => 'api.ac2.mist.com', 'is_active' => 1]);
check('blank token keeps the stored one (key absent)', !array_key_exists('api_token', $r['values']));

$r = ConnectionInput::sanitize(['api_token' => '  abc123  '] + $base, null, $ok, $enc, $hosts);
check('new token trimmed and encrypted by the callback', ($r['values']['api_token'] ?? null) === 'enc:abc123');
$r = ConnectionInput::sanitize(['api_token' => 'Token abc123'] + $base, null, $ok, $enc, $hosts);
check('pasted "Token " prefix removed before encrypting', ($r['values']['api_token'] ?? null) === 'enc:abc123');
$r = ConnectionInput::sanitize(['api_token_clear' => '1', 'api_token' => 'x'] + $base, null, $ok, $enc, $hosts);
check('clear wins over a typed token', ($r['values']['api_token'] ?? null) === '');

$r = ConnectionInput::sanitize(['name' => '  '] + $base, null, $ok, $enc, $hosts);
check('empty name rejected', $r['errors'] !== [] && !isset($r['values']['name']));
$r = ConnectionInput::sanitize(['entities_id' => '7'] + $base, null, $ok, $enc, $hosts);
check('entity the user cannot access rejected (rule 6: never trust a posted entity)', $r['errors'] !== [] && !isset($r['values']['entities_id']));
$r = ConnectionInput::sanitize(['entities_id' => '0'] + $base, null, $ok, $enc, $hosts);
check('root may own a connection when the user can access it', $r['errors'] === [] && $r['values']['entities_id'] === 0);
$r = ConnectionInput::sanitize(['entities_id' => '-1'] + $base, null, $ok, $enc, $hosts);
check('negative entity rejected', $r['errors'] !== []);
$r = ConnectionInput::sanitize(['mist_host' => 'evil.example.com'] + $base, null, $ok, $enc, $hosts);
check('unknown host rejected', $r['errors'] !== [] && !isset($r['values']['mist_host']));
$r = ConnectionInput::sanitize(['is_active' => '0'] + $base, null, $ok, $enc, $hosts);
check('inactive stored as 0', $r['values']['is_active'] === 0);

$r = ConnectionInput::sanitize(['name' => 'Renamed'], ['name' => 'ORG-A', 'entities_id' => 3, 'mist_host' => 'api.mist.com'], $ok, $enc, $hosts);
check('update falls back to the stored entity and host', $r['errors'] === [] && $r['values']['entities_id'] === 3 && $r['values']['mist_host'] === 'api.mist.com');

$src = (string) file_get_contents(MIST_ROOT . '/src/Connection.php');
check('token encrypted with GLPIKey before it is stored', str_contains($src, '(new GLPIKey())->encrypt('));
check('token decrypted only by Connection::token()', substr_count($src, '->decrypt(') === 1);
check('entity of a posted connection is access-checked', str_contains($src, 'Session::haveAccessToEntity('));
check('create/update/purge follow plugin_mist_config UPDATE', substr_count($src, 'Session::haveRight(RightDefinition::CONFIG, UPDATE)') >= 3);
check('purge removes the cached sites and devices of this connection only', str_contains($src, 'function cleanDBonPurge') && str_contains($src, "'plugin_mist_connections_id' => \$this->getID()"));

$store = (string) file_get_contents(MIST_ROOT . '/src/Sync/DbConnectionStore.php');
check('cron list is not entity-restricted', (bool) preg_match('/function active\(\).*?\}/s', $store, $m) && !str_contains($m[0], 'getEntitiesRestrictCriteria'));
check('session list is entity-restricted (rule 5)', (bool) preg_match('/function visible\(\).*?\}/s', $store, $m) && str_contains($m[0], 'getEntitiesRestrictCriteria('));
check('status writes are whitelisted (never the token or entity)', str_contains($store, 'STATUS_COLUMNS') && !str_contains($store, "'api_token'") );

done();
```

In `tests/schema_test.php`: add to the table-name checks

```php
check('install creates the connections table', in_array('glpi_plugin_mist_connections', $names, true));
```

add after the `$sites` column check:

```php
$conns = $cols_of['glpi_plugin_mist_connections'] ?? [];
foreach (['name', 'entities_id', 'mist_host', 'api_token', 'org_key', 'org_name', 'token_roles', 'is_active', 'last_sync_at', 'last_sync_status', 'last_sync_counts', 'date_creation', 'date_mod'] as $c) {
    check("connections.{$c} exists", isset($conns[$c]));
}
foreach (['glpi_plugin_mist_sites', 'glpi_plugin_mist_devices'] as $t) {
    check("{$t}.plugin_mist_connections_id exists", isset($cols_of[$t]['plugin_mist_connections_id']));
}
```

and replace the two UNIQUE checks (`devices.device_key is UNIQUE`, `sites.site_key is UNIQUE`) with:

```php
check('devices.device_key is UNIQUE per connection', (bool) preg_match('/UNIQUE KEY `device_key` \(`plugin_mist_connections_id`, `device_key`\)/', $src));
check('sites.site_key is UNIQUE per connection', (bool) preg_match('/UNIQUE KEY `site_key` \(`plugin_mist_connections_id`, `site_key`\)/', $src));
check('connections org_key is NULL until tested (two untested connections must not collide)', (bool) preg_match('/`org_key` VARCHAR\(64\) NULL DEFAULT NULL/', $src));
check('one connection per Mist organisation', str_contains($src, 'UNIQUE KEY `org` (`mist_host`, `org_key`)'));
check('upgrade adds the connection column and swaps the unique keys', str_contains($src, 'ADD `plugin_mist_connections_id`') && str_contains($src, 'DROP INDEX'));
```

Replace the uninstall check with:

```php
check('uninstall drops all three tables', str_contains($un, 'glpi_plugin_mist_devices') && str_contains($un, 'glpi_plugin_mist_sites') && str_contains($un, 'glpi_plugin_mist_connections'));
```

In `tests/wiring_test.php` add (keep the existing `secured_configs` check until R5):

```php
check('connection token registered as a secured field', str_contains($src, "\$PLUGIN_HOOKS['secured_fields']['mist'] = ['glpi_plugin_mist_connections.api_token']"));
```

- [ ] **Step 3: Run the tests to verify they fail**

Run: `C:/php/php.exe tests/connection_test.php; C:/php/php.exe tests/schema_test.php; C:/php/php.exe tests/wiring_test.php`
Expected: connection_test fatal (class missing); schema_test and wiring_test show `FAIL` for the new checks.

- [ ] **Step 4: Implement**

Create `src/ConnectionInput.php`:

```php
<?php

namespace GlpiPlugin\Mist;

/** Pure validation of a connection form (spec §5, §9.1). Callers inject the session and crypto. */
final class ConnectionInput
{
    /**
     * @param array<string, mixed>      $post
     * @param array<string, mixed>|null $stored      the existing row, or null when adding
     * @param callable(int): bool       $entity_ok   Session::haveAccessToEntity()
     * @param callable(string): string  $encrypt     GLPIKey::encrypt()
     * @param list<string>              $hosts
     * @return array{values: array<string, mixed>, errors: list<string>}
     */
    public static function sanitize(array $post, ?array $stored, callable $entity_ok, callable $encrypt, array $hosts): array
    {
        $values = [];
        $errors = [];

        $name = trim((string) ($post['name'] ?? ($stored['name'] ?? '')));
        if ($name === '') {
            $errors[] = __('A connection needs a name', 'mist');
        } else {
            $values['name'] = mb_substr($name, 0, 255);
        }

        // Root (0) may own a connection: the holding can run the shared organisation. A posted
        // entity is never trusted (suite rule 6).
        $entity = (int) ($post['entities_id'] ?? ($stored['entities_id'] ?? -1));
        if ($entity < 0 || !$entity_ok($entity)) {
            $errors[] = __('You cannot own a connection in that entity', 'mist');
        } else {
            $values['entities_id'] = $entity;
        }

        $host = trim((string) ($post['mist_host'] ?? ($stored['mist_host'] ?? '')));
        if (!in_array($host, $hosts, true)) {
            $errors[] = __('Unknown Mist API host', 'mist');
        } else {
            $values['mist_host'] = $host;
        }

        // The stored token is never echoed back: blank = keep, tick = clear.
        if (!empty($post['api_token_clear'])) {
            $values['api_token'] = '';
        } else {
            $token = trim((string) preg_replace('/^Token\s+/i', '', trim((string) ($post['api_token'] ?? ''))));
            if ($token !== '') {
                $values['api_token'] = $encrypt($token);
            }
        }

        $values['is_active'] = !empty($post['is_active']) ? 1 : 0;

        return ['values' => $values, 'errors' => $errors];
    }
}
```

Create `src/Connection.php`:

```php
<?php

namespace GlpiPlugin\Mist;

use CommonDBTM;
use GLPIKey;
use Session;

/**
 * One Mist organisation connection, owned by one entity (spec D24). Rows are written by Setup
 * only; DeviceSync reads them. The form (showForm) is added in Task R5.
 */
class Connection extends CommonDBTM
{
    public static $rightname = RightDefinition::CONFIG;

    public static function getTypeName($nb = 0)
    {
        return _n('Mist connection', 'Mist connections', $nb, 'mist');
    }

    public static function getIcon()
    {
        return 'ti ti-plug-connected';
    }

    public static function canView(): bool
    {
        return Session::haveRight(RightDefinition::CONFIG, READ);
    }

    public static function canCreate(): bool
    {
        return Session::haveRight(RightDefinition::CONFIG, UPDATE);
    }

    public static function canUpdate(): bool
    {
        return Session::haveRight(RightDefinition::CONFIG, UPDATE);
    }

    public static function canPurge(): bool
    {
        return Session::haveRight(RightDefinition::CONFIG, UPDATE);
    }

    public function prepareInputForAdd($input)
    {
        return $this->prepare($input, null);
    }

    public function prepareInputForUpdate($input)
    {
        return $this->prepare($input, $this->fields);
    }

    /** @param array<string, mixed>|null $stored */
    private function prepare(array $input, ?array $stored)
    {
        $r = ConnectionInput::sanitize(
            $input,
            $stored,
            static fn (int $entity): bool => Session::haveAccessToEntity($entity),
            static fn (string $token): string => (new GLPIKey())->encrypt($token),
            Config::HOSTS
        );
        if ($r['errors'] !== []) {
            foreach ($r['errors'] as $error) {
                Session::addMessageAfterRedirect(htmlescape($error), false, ERROR);
            }
            return false;
        }
        $managed = ['name', 'entities_id', 'mist_host', 'api_token', 'api_token_clear', 'is_active'];
        return $r['values'] + array_diff_key($input, array_flip($managed));
    }

    /** Purging a connection drops its cached sites and devices; GLPI assets are never touched. */
    public function cleanDBonPurge()
    {
        global $DB;

        foreach (['glpi_plugin_mist_devices', 'glpi_plugin_mist_sites'] as $table) {
            $DB->delete($table, ['plugin_mist_connections_id' => $this->getID()]);
        }
    }

    /** The only place a stored token is decrypted. */
    public static function token(array $row): string
    {
        $raw = (string) ($row['api_token'] ?? '');
        return $raw === '' ? '' : (string) ((new GLPIKey())->decrypt($raw) ?? '');
    }

    /** @return list<int> the connection's entity and everything below it */
    public static function scope(int $entity): array
    {
        return array_values(array_map('intval', getSonsOf('glpi_entities', $entity)));
    }

    /** @return list<int> entities a site may be mapped to by this user: in scope, not root, accessible */
    public static function allowedTargets(int $entity): array
    {
        return array_values(array_filter(self::scope($entity), static fn (int $id): bool => $id > 0 && Session::haveAccessToEntity($id)));
    }
}
```

Create `src/Sync/DbConnectionStore.php`:

```php
<?php

namespace GlpiPlugin\Mist\Sync;

final class DbConnectionStore
{
    public const TABLE = 'glpi_plugin_mist_connections';

    /** Columns DeviceSync and Test connection may write; never the token, entity or host. */
    private const STATUS_COLUMNS = ['org_key', 'org_name', 'token_roles', 'last_sync_at', 'last_sync_status', 'last_sync_counts'];

    /** Cron: every active connection, whatever its entity (hub §4: cron is never entity-restricted). @return list<array<string, mixed>> */
    public function active(): array
    {
        global $DB;

        return iterator_to_array($DB->request(['FROM' => self::TABLE, 'WHERE' => ['is_active' => 1], 'ORDER' => 'id']), false);
    }

    /** Session-driven reads (Setup): only the entities the user can see (suite rule 5). @return list<array<string, mixed>> */
    public function visible(): array
    {
        global $DB;

        return iterator_to_array($DB->request(['FROM' => self::TABLE, 'WHERE' => getEntitiesRestrictCriteria(self::TABLE, 'entities_id', '', false), 'ORDER' => 'name']), false);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        global $DB;

        $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $id], 'LIMIT' => 1])->current();
        return $row === null ? null : (array) $row;
    }

    public function orgTakenElsewhere(string $host, string $org_key, int $except_id): bool
    {
        global $DB;

        return count($DB->request(['SELECT' => ['id'], 'FROM' => self::TABLE, 'WHERE' => ['mist_host' => $host, 'org_key' => $org_key, 'id' => ['<>', $except_id]], 'LIMIT' => 1])) > 0;
    }

    /** @param array<string, mixed> $values */
    public function saveStatus(int $id, array $values): void
    {
        global $DB;

        $set = array_intersect_key($values, array_flip(self::STATUS_COLUMNS));
        if ($set !== []) {
            $DB->update(self::TABLE, $set + ['date_mod' => date('Y-m-d H:i:s')], ['id' => $id]);
        }
    }
}
```

In `install/install.php`:

- Add the connections table creation, in the same `$table = '…'; if (!$DB->tableExists($table)) { $DB->doQuery("CREATE TABLE …") }` shape as the others, before the sites table:

```php
    $table = 'glpi_plugin_mist_connections';
    if (!$DB->tableExists($table)) {
        $DB->doQuery("CREATE TABLE `$table` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(255) NOT NULL DEFAULT '',
            `entities_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `mist_host` VARCHAR(64) NOT NULL DEFAULT 'api.ac2.mist.com',
            `api_token` TEXT NULL,
            `org_key` VARCHAR(64) NULL DEFAULT NULL,
            `org_name` VARCHAR(255) NOT NULL DEFAULT '',
            `token_roles` VARCHAR(255) NOT NULL DEFAULT '',
            `is_active` TINYINT NOT NULL DEFAULT 1,
            `last_sync_at` TIMESTAMP NULL DEFAULT NULL,
            `last_sync_status` VARCHAR(1000) NOT NULL DEFAULT '',
            `last_sync_counts` TEXT NULL,
            `date_creation` TIMESTAMP NULL DEFAULT NULL,
            `date_mod` TIMESTAMP NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `entities_id` (`entities_id`),
            UNIQUE KEY `org` (`mist_host`, `org_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation");
    }
```

- In the sites table: add `` `plugin_mist_connections_id` INT UNSIGNED NOT NULL DEFAULT 0, `` after `id`, and change `` UNIQUE KEY `site_key` (`site_key`) `` to `` UNIQUE KEY `site_key` (`plugin_mist_connections_id`, `site_key`) ``.
- In the devices table: add the same column after `id` (before `entities_id`), and change `` UNIQUE KEY `device_key` (`device_key`) `` to `` UNIQUE KEY `device_key` (`plugin_mist_connections_id`, `device_key`) ``.
- Extend `plugin_mist_upgrade_schema()` with:

```php
    // A development instance created before connections existed. Its rows keep connection 0
    // and are flagged by selfcheck (connections/orphans); they are never deleted here.
    foreach (['glpi_plugin_mist_sites' => 'site_key', 'glpi_plugin_mist_devices' => 'device_key'] as $t => $key) {
        if ($DB->tableExists($t) && !$DB->fieldExists($t, 'plugin_mist_connections_id')) {
            $DB->doQuery("ALTER TABLE `$t` ADD `plugin_mist_connections_id` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `id`, DROP INDEX `$key`, ADD UNIQUE KEY `$key` (`plugin_mist_connections_id`, `$key`)");
        }
    }
```

In `install/uninstall.php` change the table list to `['glpi_plugin_mist_devices', 'glpi_plugin_mist_sites', 'glpi_plugin_mist_connections']`.

In `setup.php`, after the `secured_configs` line add:

```php
    // The connection token lives in a table column; core's changekey command re-encrypts it.
    $PLUGIN_HOOKS['secured_fields']['mist'] = ['glpi_plugin_mist_connections.api_token'];
```

- [ ] **Step 5: Run all tests to verify they pass**

Run: `C:/php/php.exe tests/run_all.php`
Expected: `SUITES OK`.

- [ ] **Step 6: Commit**

Subject `feat: Mist connection record owned by an entity (D24)`; files `src/ConnectionInput.php src/Connection.php src/Sync/DbConnectionStore.php tests/connection_test.php install/install.php install/uninstall.php setup.php tests/schema_test.php tests/wiring_test.php`.

---

### Task R3: Pure entity rules in matching (D26, D27)

**Files:**
- Modify: `src/EntityScope.php`, `src/State.php`, `src/Matching/AssetLookup.php`, `src/Matching/DbAssetLookup.php`, `src/Matching/Resolver.php`, `tests/entityscope_test.php`, `tests/dbassetlookup_test.php`
- Create: `tests/resolver_entity_test.php`

**Interfaces:**
- Consumes: `EntityScope::assetLinkable` (R1).
- Produces: `EntityScope::stamp(int $site_entity, bool $site_usable, int $connection_entity): int`; `EntityScope::inScope(int $entity, array $scope): bool`; `State::R_OTHER_ENTITY = 'other_entity'`; owner arrays gain `entities_id` (int); `Resolver::decide(array $device, bool $site_mapped, string $target_itemtype, ?array $scope = null): array` (null scope = no scope check, so existing callers and tests keep working).

- [ ] **Step 1: Write the failing tests**

Append to `tests/entityscope_test.php` before `done();`:

```php
check('mapped usable site gives the site entity', EntityScope::stamp(4, true, 1) === 4);
check('unmapped site gives the connection entity, never root', EntityScope::stamp(0, false, 1) === 1);
check('site with entity but not usable (missing/out of scope) gives the connection entity', EntityScope::stamp(4, false, 1) === 1);
check('connection owned by root stamps root', EntityScope::stamp(0, false, 0) === 0);
check('in scope', EntityScope::inScope(3, [1, 2, 3]));
check('not in scope', !EntityScope::inScope(9, [1, 2, 3]));
check('empty scope contains nothing', !EntityScope::inScope(1, []));
```

Create `tests/resolver_entity_test.php`:

```php
<?php

require __DIR__ . '/bootstrap.php';
load_src('State', 'EntityScope', 'Matching/AssetLookup', 'Matching/Resolver');

use GlpiPlugin\Mist\Matching\AssetLookup;
use GlpiPlugin\Mist\Matching\Resolver;
use GlpiPlugin\Mist\State;

const MIST = 7;
const NE = 'NetworkEquipment';

final class Lk implements AssetLookup
{
    public array $serial = [];
    public array $mac = [];
    public array $live = [];
    public array $owners = [];
    public function bySerial(string $s): array { return $this->serial[$s] ?? []; }
    public function byMac(string $m): array { return $this->mac[$m] ?? []; }
    public function nameOrIpTaken(string $n, string $i): bool { return false; }
    public function linkState(string $t, int $id): string { return $this->live["{$t}#{$id}"] ?? 'gone'; }
    public function owner(string $t, int $id): ?array { return $this->owners["{$t}#{$id}"] ?? null; }
}

function owner(int $id, int $entity, bool $dyn = false, int $aus = 0): array
{
    return ['itemtype' => NE, 'items_id' => $id, 'is_dynamic' => $dyn, 'autoupdatesystems_id' => $aus, 'entities_id' => $entity];
}

$scope = [1, 2, 3];
$dev   = ['serial' => 'S1', 'mac' => 'aabbccddee01', 'name' => 'd1', 'ip_address' => ''];

// serial hit
$l = new Lk(); $l->serial['S1'] = [owner(10, 2)];
$d = (new Resolver($l, MIST))->decide($dev, true, NE, $scope);
check('serial hit inside the scope links', $d['action'] === 'update' && $d['items_id'] === 10 && $d['state'] === State::LINKED);

$l = new Lk(); $l->serial['S1'] = [owner(10, 9)];
$d = (new Resolver($l, MIST))->decide($dev, true, NE, $scope);
check('serial hit OUTSIDE the scope -> review/other_entity, nothing written', $d['action'] === 'none' && $d['state'] === State::REVIEW && $d['reason'] === State::R_OTHER_ENTITY && $d['items_id'] === 0);

// mac hit
$l = new Lk(); $l->mac['aabbccddee01'] = [owner(11, 9)];
$d = (new Resolver($l, MIST))->decide($dev, true, NE, $scope);
check('MAC hit outside the scope -> review/other_entity', $d['state'] === State::REVIEW && $d['reason'] === State::R_OTHER_ENTITY && $d['action'] === 'none');

// stored link left the scope: keep the link
$l = new Lk(); $l->live[NE . '#12'] = 'live'; $l->owners[NE . '#12'] = owner(12, 9, true, MIST);
$d = (new Resolver($l, MIST))->decide($dev + ['itemtype' => NE, 'items_id' => 12, 'match_source' => State::S_CREATED], true, NE, $scope);
check('stored link whose asset left the scope -> review/other_entity, link kept, no write', $d['action'] === 'none' && $d['reason'] === State::R_OTHER_ENTITY && $d['itemtype'] === NE && $d['items_id'] === 12);

// manual pin is a human decision (rights were checked when pinning)
$l = new Lk(); $l->live[NE . '#13'] = 'live'; $l->owners[NE . '#13'] = owner(13, 9, true, MIST);
$d = (new Resolver($l, MIST))->decide($dev + ['itemtype' => NE, 'items_id' => 13, 'is_manual' => 1, 'match_source' => State::S_MANUAL], true, NE, $scope);
check('manual pin is not blocked by the scope rule', $d['action'] === 'update' && $d['items_id'] === 13);

// no scope = old behaviour
$l = new Lk(); $l->serial['S1'] = [owner(10, 99)];
$d = (new Resolver($l, MIST))->decide($dev, true, NE);
check('null scope keeps the previous behaviour', $d['action'] === 'update' && $d['items_id'] === 10);

// owner without an entity (older fakes / owner() null fallback) is not flagged
$l = new Lk(); $l->serial['S1'] = [['itemtype' => NE, 'items_id' => 10, 'is_dynamic' => false, 'autoupdatesystems_id' => 0]];
$d = (new Resolver($l, MIST))->decide($dev, true, NE, $scope);
check('owner without entities_id is treated as in scope', $d['action'] === 'update');

// unmapped site still wins
$l = new Lk(); $l->serial['S1'] = [owner(10, 9)];
$d = (new Resolver($l, MIST))->decide($dev, false, NE, $scope);
check('unmapped site is decided before any asset is looked at', $d['state'] === State::SITE_UNMAPPED);

check('reason label exists for other_entity', isset(State::reasonLabels()[State::R_OTHER_ENTITY]) && in_array(State::R_OTHER_ENTITY, State::REASONS, true));

done();
```

Add to `tests/dbassetlookup_test.php` before `done();`:

```php
check('owner() reports the asset entity', str_contains($src, "'entities_id'          => (int) (\$item->fields['entities_id'] ?? 0)"));
```

(`$src` is the variable the file already uses for `DbAssetLookup.php`; if the file names it differently, use that name.)

- [ ] **Step 2: Run the tests to verify they fail**

Run: `C:/php/php.exe tests/entityscope_test.php; C:/php/php.exe tests/resolver_entity_test.php; C:/php/php.exe tests/dbassetlookup_test.php`
Expected: `FAIL` / fatal for `stamp`, `inScope`, `R_OTHER_ENTITY`, scope parameter.

- [ ] **Step 3: Implement**

Add to `src/EntityScope.php`:

```php
    /** D27: the entity a device row gets — the mapped site's entity, else the connection's own (never root by default). */
    public static function stamp(int $site_entity, bool $site_usable, int $connection_entity): int
    {
        return $site_usable && $site_entity > 0 ? $site_entity : $connection_entity;
    }

    /** @param list<int> $scope the connection's entity and everything below it */
    public static function inScope(int $entity, array $scope): bool
    {
        return in_array($entity, $scope, true);
    }
```

In `src/State.php` add `public const R_OTHER_ENTITY   = 'other_entity';` after `R_ITEMTYPE_UNSET`, append `self::R_OTHER_ENTITY` to `REASONS`, and add to `reasonLabels()`:

```php
            self::R_OTHER_ENTITY   => __('Asset is outside the entities of this connection', 'mist'),
```

In `src/Matching/AssetLookup.php` change the owner shape in the docblock and the two `@return` lines to `array{itemtype: string, items_id: int, is_dynamic: bool, autoupdatesystems_id: int, entities_id: int}`.

In `src/Matching/DbAssetLookup.php` `owner()` add to the returned array, after `autoupdatesystems_id`:

```php
            'entities_id'          => (int) ($item->fields['entities_id'] ?? 0),
```

and update the `distinctOwners` docblock shape the same way.

In `src/Matching/Resolver.php`:

1. Signature and doc: `public function decide(array $device, bool $site_mapped, string $target_itemtype, ?array $scope = null): array` with `@param list<int>|null $scope connection entity + descendants; null = no scope check`.
2. In the stored-link branch, right after the `$owner = $this->lookup->owner(...) ?? [...];` line and before `if ($this->isOtherSource($owner))`, add:

```php
                if (self::outOfScope($owner, $scope)) {
                    // The asset left the connection's entities: keep the link, write nothing (spec §6.3).
                    return self::d('none', State::REVIEW, State::R_OTHER_ENTITY, $source, $itemtype, $items_id);
                }
```

3. Change the stored-branch call to `return $this->linkTo($owner, $source !== '' ? $source : State::S_CREATED, null);` and the two hit calls to `$this->linkTo($hits[0], State::S_SERIAL, $scope)` / `$this->linkTo($hits[0], State::S_MAC, $scope)`.
4. Replace `linkTo`:

```php
    /** @param array{itemtype: string, items_id: int, is_dynamic: bool, autoupdatesystems_id: int, entities_id?: int} $owner @param list<int>|null $scope */
    private function linkTo(array $owner, string $source, ?array $scope): array
    {
        if (self::outOfScope($owner, $scope)) {
            return self::d('none', State::REVIEW, State::R_OTHER_ENTITY, '', '', 0);
        }
        if ($this->isOtherSource($owner)) {
            return self::d('none', State::REVIEW, State::R_OTHER_SOURCE, '', '', 0);
        }
        return self::d('update', State::LINKED, '', $source, $owner['itemtype'], $owner['items_id'], !$this->isOurs($owner));
    }

    /** An owner without an entity (legacy fallback) is never flagged. @param list<int>|null $scope */
    private static function outOfScope(array $owner, ?array $scope): bool
    {
        return $scope !== null && isset($owner['entities_id']) && !EntityScope::inScope((int) $owner['entities_id'], $scope);
    }
```

5. Add `use GlpiPlugin\Mist\EntityScope;` next to `use GlpiPlugin\Mist\State;`.

- [ ] **Step 4: Run all tests to verify they pass**

Run: `C:/php/php.exe tests/run_all.php`
Expected: `SUITES OK` (config_test's `reason labels cover every reason` still passes because `REASONS` and `reasonLabels()` were extended together).

- [ ] **Step 5: Commit**

Subject `feat: entity scope in the Resolver, other_entity review reason (D26, D27)`; files `src/EntityScope.php src/State.php src/Matching/AssetLookup.php src/Matching/DbAssetLookup.php src/Matching/Resolver.php tests/entityscope_test.php tests/resolver_entity_test.php tests/dbassetlookup_test.php`.

---

### Task R4: Sync per connection (D24, D27)

**Files:**
- Modify: `src/Sync/DbSiteStore.php`, `src/Sync/DbDeviceStore.php`, `src/Sync/DeviceSync.php`, `src/Cron.php`, `src/Device.php`, `tests/devicesync_test.php`, `tests/cron_static_test.php`
- Create: `tests/store_scope_test.php`

**Interfaces:**
- Consumes: `EntityScope::stamp/inScope` (R3), `Connection::token/scope` and `DbConnectionStore` (R2), `Resolver::decide(..., $scope)` (R3).
- Produces: `new DbSiteStore(int $connection_id)`, `new DbDeviceStore(int $connection_id)` (every query scoped to the connection; `DbDeviceStore::save` stamps `plugin_mist_connections_id` and writes `entities_id`); `new DeviceSync(..., array $enabled, int $connection_entity, array $scope)`; `Cron::buildClient(array $connection): Client`; `Cron::syncOne(\CronTask $task, array $conn, string $now): bool` (private).

- [ ] **Step 1: Write the failing tests**

In `tests/devicesync_test.php` replace the `make()` function with:

```php
function make(Src $s, Sites $si, Devs $d, Lk $l, Gw $g, array $enabled = FieldCatalog::DEFAULT_ENABLED): DeviceSync
{
    return new DeviceSync($s, $si, $d, new Resolver($l, MIST), $g,
        static fn (string $type) => ['ap' => W, 'switch' => NE, 'gateway' => ''][$type] ?? '',
        static fn (string $itemtype) => FieldCatalog::KEYS,
        $enabled,
        1,                 // connection entity
        [1, 2, 3, 4, 5]);  // connection scope
}
```

Replace the final `done();` of that file with:

```php
// --- entity stamping (D27) and scope (D26)
$s = new Src(); $si = new Sites(); $d = new Devs(); $l = new Lk(); $g = new Gw();
$s->inv = [inv('1', 'switch', 's1', 'S1'), inv('2', 'ap', 's2', 'A2')];
make($s, $si, $d, $l, $g)->run('2026-10-07 10:00:00');
check('row on a mapped site takes the site entity', $d->rows['id-1']['entities_id'] === 3);
check('row on an unmapped site takes the connection entity, not root', $d->rows['id-2']['entities_id'] === 1);

$s = new Src(); $si = new Sites(); $d = new Devs(); $l = new Lk(); $g = new Gw();
$si->map['s1'] = ['entities_id' => 9, 'locations_id' => 8, 'is_missing' => false];   // drifted outside the scope
$s->inv = [inv('1', 'switch', 's1', 'S1')];
$c = make($s, $si, $d, $l, $g)->run('2026-10-07 10:00:00');
check('a site mapped outside the connection scope is treated as unmapped: nothing written', $g->calls === [] && $d->rows['id-1']['match_state'] === State::SITE_UNMAPPED && $c['site_unmapped'] === 1);
check('and the row falls back to the connection entity', $d->rows['id-1']['entities_id'] === 1);

$s = new Src(); $si = new Sites(); $d = new Devs(); $l = new Lk(); $g = new Gw();
$s->inv = [inv('1', 'switch', 's1', 'S1')];
$l->serial['S1'] = [['itemtype' => NE, 'items_id' => 55, 'is_dynamic' => false, 'autoupdatesystems_id' => 0, 'entities_id' => 9]];
$c = make($s, $si, $d, $l, $g)->run('2026-10-07 10:00:00');
check('serial hit on an asset of another company -> review/other_entity, no create, no update', $d->rows['id-1']['review_reason'] === State::R_OTHER_ENTITY && $g->calls === [] && $c['review'] === 1);

done();
```

Create `tests/store_scope_test.php`:

```php
<?php

require __DIR__ . '/bootstrap.php';

$sites = (string) file_get_contents(MIST_ROOT . '/src/Sync/DbSiteStore.php');
$devs  = (string) file_get_contents(MIST_ROOT . '/src/Sync/DbDeviceStore.php');

foreach (['sites' => $sites, 'devices' => $devs] as $name => $src) {
    check("{$name} store takes the connection id", str_contains($src, 'public function __construct(private int $connection_id)'));
    check("{$name} store never queries the table unscoped", !preg_match('/\$DB->request\(\[\'FROM\' => self::TABLE\]\)/', $src) && !preg_match('/\$DB->request\(\[\'FROM\' => self::TABLE, \'ORDER\' => \'name\'\]\)/', $src));
}
check('site upsert is keyed by connection + site', str_contains($sites, "['plugin_mist_connections_id' => \$this->connection_id, 'site_key' => \$s['site_key']]"));
check('site markMissing is scoped to the connection', str_contains($sites, "\$where = ['plugin_mist_connections_id' => \$this->connection_id, 'is_missing' => 0]"));
check('site mapping save is scoped to the connection', str_contains($sites, "['plugin_mist_connections_id' => \$this->connection_id, 'site_key' => \$site_key]"));
check('device save is keyed by connection + device', str_contains($devs, "['plugin_mist_connections_id' => \$this->connection_id, 'device_key' => \$row['device_key']]"));
check('device row stamps its connection and entity', str_contains($devs, "\$values['plugin_mist_connections_id'] = \$this->connection_id") && str_contains($devs, "'entities_id'"));
check('device markMissing is scoped to the connection', str_contains($devs, "\$where = ['plugin_mist_connections_id' => \$this->connection_id, 'is_missing' => 0]"));
check('counts are scoped to the connection', str_contains($devs, "'WHERE' => ['plugin_mist_connections_id' => \$this->connection_id]"));

done();
```

Replace `tests/cron_static_test.php` with:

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
check('one connection failing never stops the others', (bool) preg_match('/foreach \(\$connections as \$conn\) \{\s*if \(self::syncOne\(\$task, \$conn, \$now\)\) \{\s*\$done\+\+;\s*\}\s*\}/', $src));
check('no active connection is a log line, not an error', str_contains($src, 'no active Mist connection'));
check('failure path never advances last_sync_at', (bool) preg_match('/catch \(ClientException \$e\) \{(?:(?!last_sync_at).)*?return false;/s', $src));
check('token never logged', !preg_match('/logInFile\([^;]*token/i', $src));
check('lock taken before the sync', strpos($src, '->acquire(') < strpos($src, '->run('));
check('lock released after the loop', str_contains($src, '$lock->release()') && str_contains($src, 'if (!$lock->acquire(0))'));
check('schedule now only resets lastrun (never runs the sync in the request)', str_contains($src, "'lastrun' => null") && !preg_match('/function scheduleNow.*?->run\(/s', $src));
check('any other Throwable also records an error status without touching last_sync_at', (bool) preg_match('/catch \(\\\\Throwable \$e\) \{(?:(?!last_sync_at).)*?saveStatus\(\$id, \[\'last_sync_status\' => \'error: \'(?:(?!last_sync_at).)*?return false;/s', $src));
check('every logInFile(mist) call forces the write', preg_match_all("/logInFile\('mist'/", $src) >= 1 && preg_match_all("/logInFile\('mist',[^;]*, true\);/", $src) === preg_match_all("/logInFile\('mist'/", $src));
check('client and DeviceSync are built inside the try', strpos($src, 'try {', strpos($src, 'function syncOne')) < strpos($src, 'self::buildClient('));
check('proxy from GLPI config', str_contains($src, 'Client::proxyFromGlpi('));
check('cron reads every active connection without an entity restriction', str_contains($src, '(new DbConnectionStore())->active()') && !str_contains($src, 'getEntitiesRestrictCriteria'));
check('stores and sync are scoped to the connection', str_contains($src, 'new DbSiteStore($id)') && str_contains($src, 'new DbDeviceStore($id)') && str_contains($src, "(int) \$conn['entities_id']"));
check('status is saved on the connection row, not in instance config', !str_contains($src, "Config::set(['last_sync") && str_contains($src, "'last_sync_at' => \$now"));

$dev = (string) file_get_contents(MIST_ROOT . '/src/Sync/DbDeviceStore.php');
check('device JSON columns encoded', str_contains($dev, "json_encode(\$row['adoption_diff']") && str_contains($dev, "json_encode(\$row['signals']"));
check('missing marks only rows not yet missing', str_contains($dev, "'is_missing' => 0"));
check('markMissing stamps date_mod', str_contains($dev, '[\'is_missing\' => 1, \'missing_since\' => $now, \'date_mod\' => $now]'));

done();
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `C:/php/php.exe tests/devicesync_test.php; C:/php/php.exe tests/store_scope_test.php; C:/php/php.exe tests/cron_static_test.php`
Expected: devicesync fatal (too many ctor args are tolerated by PHP, but `entities_id` is missing in rows → `FAIL`); store_scope and cron_static show `FAIL`.

- [ ] **Step 3: Implement the stores**

Replace `src/Sync/DbSiteStore.php` with:

```php
<?php

namespace GlpiPlugin\Mist\Sync;

/** Sites of ONE connection. Every query carries the connection id (D24). */
final class DbSiteStore implements SiteStore
{
    public const TABLE = 'glpi_plugin_mist_sites';

    public function __construct(private int $connection_id)
    {
    }

    public function upsert(array $sites, string $now): void
    {
        global $DB;

        foreach ($sites as $s) {
            // Mapping columns are never touched here: they belong to Setup.
            $DB->updateOrInsert(self::TABLE, [
                'plugin_mist_connections_id' => $this->connection_id,
                'site_key'                   => $s['site_key'],
                'name'                       => $s['name'],
                'address'                    => $s['address'],
                'timezone'                   => $s['timezone'],
                'is_missing'                 => 0,
                'last_seen'                  => $now,
                'date_mod'                   => $now,
            ], ['plugin_mist_connections_id' => $this->connection_id, 'site_key' => $s['site_key']]);
        }
    }

    public function markMissing(array $seen, string $now): void
    {
        global $DB;

        $where = ['plugin_mist_connections_id' => $this->connection_id, 'is_missing' => 0];
        if ($seen !== []) {
            $where['NOT'] = ['site_key' => $seen];
        }
        $DB->update(self::TABLE, ['is_missing' => 1, 'date_mod' => $now], $where);
    }

    public function mapping(): array
    {
        global $DB;

        $out = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['plugin_mist_connections_id' => $this->connection_id]]) as $row) {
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

        return iterator_to_array($DB->request(['FROM' => self::TABLE, 'WHERE' => ['plugin_mist_connections_id' => $this->connection_id], 'ORDER' => 'name']), false);
    }

    /** @param array<string, array{entities_id: int, locations_id: int}> $map */
    public function saveMapping(array $map): void
    {
        global $DB;

        foreach ($map as $site_key => $m) {
            $DB->update(self::TABLE, ['entities_id' => $m['entities_id'], 'locations_id' => $m['locations_id']], ['plugin_mist_connections_id' => $this->connection_id, 'site_key' => $site_key]);
        }
    }
}
```

Edit `src/Sync/DbDeviceStore.php`:

- add `'entities_id',` to the front of `COLUMNS`;
- add a constructor after the `COLUMNS` constant: `public function __construct(private int $connection_id) { }` (multi-line, matching the file's brace style);
- `all()`: `foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['plugin_mist_connections_id' => $this->connection_id]]) as $row)`;
- `save()`: after the `foreach (self::COLUMNS ...)` loop add `$values['plugin_mist_connections_id'] = $this->connection_id;` and change the last line to `$DB->updateOrInsert(self::TABLE, $values, ['plugin_mist_connections_id' => $this->connection_id, 'device_key' => $row['device_key']]);`;
- `markMissing()`: `$where = ['plugin_mist_connections_id' => $this->connection_id, 'is_missing' => 0];`;
- `countsByState()`: add `'WHERE' => ['plugin_mist_connections_id' => $this->connection_id],` to the request array.

- [ ] **Step 4: Implement DeviceSync**

In `src/Sync/DeviceSync.php`: add `use GlpiPlugin\Mist\EntityScope;`; extend the constructor with two parameters after `private array $enabled,`:

```php
        private int $connection_entity,
        /** @var list<int> connection entity + descendants */
        private array $scope,
```

and update the docblock above it (`@param list<string> $enabled`, `@param list<int> $scope`). In `one()` replace the three lines computing `$site`, `$mapped`, `$locations`, `$target`, `$decision` with:

```php
        $site       = $map[$dev['site_key']] ?? null;
        // A mapping that drifted outside the connection's entities (owner entity changed) counts as unmapped.
        $mapped     = $site !== null && $site['entities_id'] > 0 && !$site['is_missing'] && EntityScope::inScope((int) $site['entities_id'], $this->scope);
        $locations  = $mapped ? (int) $site['locations_id'] : 0;
        $row_entity = EntityScope::stamp((int) ($site['entities_id'] ?? 0), $mapped, $this->connection_entity);
        $target     = ($this->itemtype_for)((string) $dev['device_type']);
        $decision   = $this->resolver->decide($dev + $link, $mapped, $target, $this->scope);
```

and add `'entities_id'      => $row_entity,` as the first entry of the `$out = $dev + [` array.

- [ ] **Step 5: Implement Cron**

Replace `src/Cron.php` from `use GlpiPlugin\Mist\Sync\DbDeviceStore;` down to the end of `cronDeviceSync` with the following (keep `summary`, `scheduleNow`, `setFrequency`, `getTypeName`, `cronInfo` as they are). Imports to add: `GlpiPlugin\Mist\Sync\DbConnectionStore`.

```php
    /** @param array<string, mixed> $connection a glpi_plugin_mist_connections row */
    public static function buildClient(array $connection): Client
    {
        global $CFG_GLPI;

        $cfg = $CFG_GLPI;
        $cfg['proxy_passwd_clear'] = !empty($CFG_GLPI['proxy_passwd']) ? (string) ((new \GLPIKey())->decrypt($CFG_GLPI['proxy_passwd']) ?? '') : '';
        return new Client((string) $connection['mist_host'], Connection::token($connection), (string) ($connection['org_key'] ?? ''), null, Client::proxyFromGlpi($cfg));
    }

    public static function cronDeviceSync(\CronTask $task): int
    {
        $now         = (string) \Session::getCurrentTime();
        $connections = (new DbConnectionStore())->active();
        if ($connections === []) {
            $task->log('no active Mist connection: add one in Setup');
            return 0;
        }

        $lock = new DbSyncLock();
        if (!$lock->acquire(0)) {
            $task->log('another Mist sync is running; skipped');
            return 0;
        }
        $done = 0;
        try {
            foreach ($connections as $conn) {
                if (self::syncOne($task, $conn, $now)) {
                    $done++;
                }
            }
        } finally {
            $lock->release();
        }
        return $done;
    }

    /**
     * One connection. A failure is recorded on that connection's row and never reaches the
     * others; nothing was written because DeviceSync reads everything first (spec D16).
     *
     * @param array<string, mixed> $conn
     */
    private static function syncOne(\CronTask $task, array $conn, string $now): bool
    {
        $store = new DbConnectionStore();
        $id    = (int) $conn['id'];
        $label = '#' . $id . ' ' . $conn['name'];

        if (Connection::token($conn) === '' || (string) ($conn['org_key'] ?? '') === '') {
            $store->saveStatus($id, ['last_sync_status' => 'error: not configured (token / Test connection)']);
            $task->log($label . ': not configured: set the token and run Test connection in Setup');
            return false;
        }

        $unloadable = [];
        try {
            $mapped     = array_values(array_filter(array_map([Config::class, 'itemtypeFor'], ItemtypeMap::DEVICE_TYPES)));
            $lookup     = new DbAssetLookup($mapped);
            $unloadable = $lookup->missingItemtypes();

            $sync = new DeviceSync(
                self::buildClient($conn),
                new DbSiteStore($id),
                new DbDeviceStore($id),
                new Resolver($lookup, (int) Config::get('autoupdatesystems_id')),
                new GlpiAssetGateway((int) Config::get('autoupdatesystems_id')),
                static function (string $type) use ($unloadable): string {
                    $t = Config::itemtypeFor($type);
                    return in_array($t, $unloadable, true) ? '' : $t;
                },
                [Capabilities::class, 'forItemtype'],
                Config::enabledFields(),
                (int) $conn['entities_id'],
                Connection::scope((int) $conn['entities_id'])
            );
            $counts = $sync->run($now);
        } catch (ClientException $e) {
            $store->saveStatus($id, ['last_sync_status' => 'error: ' . substr($e->getMessage(), 0, 900)]);
            \Toolbox::logInFile('mist', 'DeviceSync ' . $label . ': ' . $e->getMessage() . "\n", true);
            $task->log($label . ': ' . $e->getMessage());
            return false;
        } catch (\Throwable $e) {
            // Store, lookup or setup failure: record it the same way, never as a success.
            $message = get_class($e) . ': ' . $e->getMessage();
            $store->saveStatus($id, ['last_sync_status' => 'error: ' . substr($message, 0, 900)]);
            \Toolbox::logInFile('mist', 'DeviceSync ' . $label . ': ' . $message . "\n", true);
            $task->log($label . ': ' . $message);
            return false;
        }

        $problems = [];
        if ($unloadable !== []) {
            $problems[] = 'asset types not loadable here: ' . implode(', ', $unloadable);
        }
        if ($counts['pending'] > 0) {
            $problems[] = $counts['pending'] . ' device(s) could not be written; see files/_log/mist.log';
        }
        foreach ($sync->lastErrors() as $error) {
            \Toolbox::logInFile('mist', 'DeviceSync write ' . $label . ': ' . $error . "\n", true);
        }
        $store->saveStatus($id, [
            'last_sync_at'     => $now,
            'last_sync_status' => $problems === [] ? 'ok' : substr(implode(' | ', $problems), 0, 900),
            'last_sync_counts' => (string) json_encode($counts),
        ]);
        \Toolbox::logInFile('mist', 'DeviceSync ' . $label . ': ' . self::summary($counts) . "\n", true);
        $task->addVolume($counts['fetched']);
        $task->log($label . ': ' . self::summary($counts));
        return true;
    }
```

- [ ] **Step 6: Device page uses the row's connection**

In `src/Device.php`:

- option 7 becomes `$o(7, 'site_key', __('Mist site', 'mist'), 'specific', ['additionalfields' => ['plugin_mist_connections_id'], 'nosearch' => true]),`;
- in `getSpecificValueToDisplay` the `site_key` arm becomes `'site_key'      => htmlescape(self::siteName($v, (int) ($values['plugin_mist_connections_id'] ?? 0))),`;
- `siteName` becomes:

```php
    private static function siteName(string $site_key, int $connection_id): string
    {
        global $DB;

        if ($site_key === '') {
            return '';
        }
        $row = $DB->request(['SELECT' => ['name'], 'FROM' => 'glpi_plugin_mist_sites', 'WHERE' => ['plugin_mist_connections_id' => $connection_id, 'site_key' => $site_key], 'LIMIT' => 1])->current();
        return $row !== null ? (string) $row['name'] : $site_key;
    }
```

- in `showForm` replace the `$portal = ...` line with:

```php
        $conn   = (new DbConnectionStore())->find((int) $f['plugin_mist_connections_id']);
        $portal = $conn === null ? '' : 'https://' . str_replace('api.', 'manage.', (string) $conn['mist_host']) . '/admin/?org_id=' . rawurlencode((string) ($conn['org_key'] ?? ''));
```

  change the `self::siteName((string) $f['site_key'])` call to `self::siteName((string) $f['site_key'], (int) $f['plugin_mist_connections_id'])`, add two rows after `__('Name')`: `__('Connection', 'mist') => htmlescape((string) ($conn['name'] ?? '')),` and `__('Entity') => htmlescape(Dropdown::getDropdownName('glpi_entities', (int) $f['entities_id'])),`, and render the portal button only `if ($portal !== '')`. Add `use GlpiPlugin\Mist\Sync\DbConnectionStore;` to the imports.

- [ ] **Step 7: Run all tests to verify they pass**

Run: `C:/php/php.exe tests/run_all.php`
Expected: `SUITES OK`.

- [ ] **Step 8: Commit**

Subject `feat: DeviceSync and Cron run per connection and stamp the entity (D24, D27)`; files `src/Sync/DbSiteStore.php src/Sync/DbDeviceStore.php src/Sync/DeviceSync.php src/Cron.php src/Device.php tests/devicesync_test.php tests/cron_static_test.php tests/store_scope_test.php`.

---

### Task R5: Setup — connection list, per-connection form, site map in scope (D25, D26)

**Files:**
- Modify: `src/SiteMap.php`, `src/Config.php`, `src/SuiteConfig.php`, `src/Connection.php`, `front/config.php`, `setup.php`, `install/uninstall.php`, `tests/sitemap_test.php`, `tests/config_test.php`, `tests/suiteconfig_static_test.php`, `tests/wiring_test.php`
- Create: `front/connection.form.php`, `tests/connection_form_static_test.php`

**Interfaces:**
- Consumes: `Connection::allowedTargets/scope/token`, `DbConnectionStore`, `DbSiteStore($id)`, `DbDeviceStore($id)`, `Cron::buildClient(array)` (R2/R4).
- Produces: `SiteMap::sanitize(array $post_map, array $known, array $allowed): array{map: array<string, array{entities_id: int, locations_id: int}>, rejected: list<string>}`; `Connection::showForm($ID, array $options = [])`; controller `front/connection.form.php` (actions `add`, `update`, `purge`, `test_connection`, `save_sitemap`, `schedule_now`); `Config::LEGACY_KEYS`.

- [ ] **Step 1: Write the failing tests**

Replace `tests/sitemap_test.php` with:

```php
<?php

require __DIR__ . '/bootstrap.php';
load_src('SiteMap');

use GlpiPlugin\Mist\SiteMap;

$allowed = [3, 4];
$r = SiteMap::sanitize([
    's1'    => ['entities_id' => '3', 'locations_id' => '8'],
    's2'    => ['entities_id' => '0', 'locations_id' => '8'],
    's3'    => ['entities_id' => '-4', 'locations_id' => 'x'],
    's4'    => ['entities_id' => '9', 'locations_id' => '1'],
    'bogus' => ['entities_id' => '3', 'locations_id' => '1'],
], ['s1', 's2', 's3', 's4'], $allowed);
check('mapped site kept', $r['map']['s1'] === ['entities_id' => 3, 'locations_id' => 8]);
check('entity 0 = unmapped, location cleared', $r['map']['s2'] === ['entities_id' => 0, 'locations_id' => 0]);
check('negatives and junk become 0', $r['map']['s3'] === ['entities_id' => 0, 'locations_id' => 0]);
check('entity outside the allowed targets is rejected and NOT saved', !isset($r['map']['s4']) && $r['rejected'] === ['s4']);
check('unknown site keys dropped', !isset($r['map']['bogus']) && !in_array('bogus', $r['rejected'], true));
$r = SiteMap::sanitize(['s1' => ['entities_id' => '3', 'locations_id' => '1']], ['s1'], []);
check('empty allowed list rejects every mapping', $r['map'] === [] && $r['rejected'] === ['s1']);

done();
```

Replace `tests/config_test.php` with:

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
    'itemtype_ap'     => 'Glpi\\CustomAsset\\WirelessAsset',
    'itemtype_switch' => 'NetworkEquipment',
    'itemtype_gateway'=> '',
    'update_fields'   => ['name', 'firmware'],
    'asset_sync_days' => '14',
];

$r = Config::sanitize($base, $offered);
check('valid post has no errors', $r['errors'] === [], implode('; ', $r['errors']));
check('itemtypes kept', $r['values']['itemtype_ap'] === 'Glpi\\CustomAsset\\WirelessAsset' && $r['values']['itemtype_switch'] === 'NetworkEquipment');
check('empty itemtype allowed (type not imported)', $r['values']['itemtype_gateway'] === '');
check('update_fields stored as JSON in catalog order', $r['values']['update_fields'] === '["name","firmware"]');
check('connection settings are no longer instance config', !array_key_exists('mist_host', $r['values']) && !array_key_exists('api_token', $r['values']));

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
foreach (['mist_host', 'api_token', 'org_key', 'org_name', 'token_roles', 'last_sync_at', 'last_sync_status', 'last_sync_counts'] as $moved) {
    check("{$moved} moved to the connection record", !array_key_exists($moved, Config::DEFAULTS) && in_array($moved, Config::LEGACY_KEYS, true));
}
check('Config has no secured keys any more', !defined(Config::class . '::SECURED'));
check('hosts list stays for the connection form', in_array('api.ac2.mist.com', Config::HOSTS, true));
check('every device type has a config key', array_diff(array_map([ItemtypeMap::class, 'configKey'], ItemtypeMap::DEVICE_TYPES), array_keys(Config::DEFAULTS)) === []);

check('catalog keys', FieldCatalog::KEYS === ['name', 'model', 'type', 'network', 'firmware', 'location']);
check('catalog filter keeps order and drops unknown', FieldCatalog::filter(['firmware', 'bogus', 'name']) === ['name', 'firmware']);
check('every catalog key has a label', array_keys(FieldCatalog::labels()) === FieldCatalog::KEYS);
check('state labels cover every state', array_keys(State::stateLabels()) === State::STATES);
check('reason labels cover every reason', array_keys(State::reasonLabels()) === State::REASONS);

done();
```

Replace `tests/suiteconfig_static_test.php` with:

```php
<?php

require __DIR__ . '/bootstrap.php';
load_src('SuiteConfig');

use GlpiPlugin\Mist\SuiteConfig;

check('read-only token -> no warning', SuiteConfig::tokenWarning([['role' => 'read'], ['role' => 'read']]) === null);
check('write role -> warning', SuiteConfig::tokenWarning([['role' => 'read'], ['role' => 'write']]) !== null);
check('admin role -> warning', SuiteConfig::tokenWarning([['role' => 'admin']]) !== null);

$src = (string) file_get_contents(MIST_ROOT . '/src/SuiteConfig.php');
check('Save button echoed', str_contains($src, "echo '<div class=\"mt-2\">' . \\Html::submit("));
check('tab POST carries _from_pgnsuite', str_contains($src, 'self::FROM_SUITE_FIELD'));
check('form posts to the plugin controller', str_contains($src, "getPrefixedUrl('/plugins/mist/front/config.php')"));
check('no token input on the instance page (it lives on the connection form)', !str_contains($src, 'api_token'));
check('connection list is entity-restricted (rule 5)', str_contains($src, '(new DbConnectionStore())->visible()') && !str_contains($src, '->active()'));
check('instance settings are editable only with core config UPDATE', str_contains($src, "Session::haveRight('config', UPDATE)"));
check('no count badges in headings', !preg_match('/<h\d[^>]*>[^<]*<span class="badge/', $src));

$ctl = (string) file_get_contents(MIST_ROOT . '/front/config.php');
check('instance update needs core config UPDATE', str_contains($ctl, "Session::checkRight('config', UPDATE)"));
check('schedule now needs plugin config UPDATE', str_contains($ctl, 'Session::checkRight(RightDefinition::CONFIG, UPDATE)'));
check('controller never calls checkCSRF', !str_contains($ctl, 'checkCSRF'));
check('redirect to the tab only when posted from it', str_contains($ctl, 'SuiteConfig::FROM_SUITE_FIELD'));
check('changing the interval updates the cron frequency', str_contains($ctl, 'Cron::setFrequency('));
check('schedule now never runs the sync inline', str_contains($ctl, 'Cron::scheduleNow()') && !str_contains($ctl, 'cronDeviceSync('));
check('instance controller no longer saves connections or site maps', !str_contains($ctl, 'saveMapping') && !str_contains($ctl, 'test_connection'));

done();
```

Create `tests/connection_form_static_test.php`:

```php
<?php

require __DIR__ . '/bootstrap.php';

$ctl  = (string) file_get_contents(MIST_ROOT . '/front/connection.form.php');
$form = (string) file_get_contents(MIST_ROOT . '/src/Connection.php');

check('every action checks the ROW with check() (suite rule 17)', substr_count($ctl, '$conn->check(') === 6);
check('add checks CREATE with the posted input', str_contains($ctl, '$conn->check(-1, CREATE, $_POST)'));
check('purge checks PURGE', str_contains($ctl, '$conn->check($id, PURGE)'));
check('controller never calls checkCSRF', !str_contains($ctl, 'checkCSRF'));
check('site map saved only through SiteMap::sanitize with the allowed targets', str_contains($ctl, 'SiteMap::sanitize(') && str_contains($ctl, 'Connection::allowedTargets('));
check('rejected site targets are reported, not silently dropped', str_contains($ctl, "\$r['rejected']"));
check('test connection refuses an organisation another connection already uses', str_contains($ctl, 'orgTakenElsewhere('));
check('test connection saves through the whitelisted status writer', str_contains($ctl, '->saveStatus($id, ['));
check('test connection uses the STORED token (never unsaved edits)', str_contains($ctl, 'Cron::buildClient($row)'));
check('schedule now never runs the sync inline', str_contains($ctl, 'Cron::scheduleNow()') && !str_contains($ctl, 'cronDeviceSync('));

check('token input never carries the stored value', (bool) preg_match('/name="api_token" value=""/', $form));
check('stored token is only mentioned as a placeholder / clear tick', !str_contains($form, "htmlescape(\$f['api_token'])"));
check('owner entity uses the standard Entity dropdown', str_contains($form, '\\Entity::dropdown(') && str_contains($form, "'name'   => 'entities_id'"));
check('site map targets limited to the allowed list', str_contains($form, "'condition' => ['glpi_entities.id' =>"));
check('an inaccessible mapped entity is kept via a hidden input, not silently unmapped', str_contains($form, "Html::hidden('sitemap["));
check('showForm refuses a row the user cannot read', str_contains($form, 'if (!$this->can($ID, READ))'));
check('owner change warning shown', str_contains($form, 'stamped again at the next sync'));
check('DOM ids are prefixed mist-', !preg_match('/\bid="(?!mist-)[a-z_]+"/', $form));
check('no count badges', !preg_match('/badge[^"]*"[^>]*>\s*\d/', $form));

done();
```

In `tests/wiring_test.php` replace the `token secured via core` check with:

```php
check('instance config no longer registers a secured token', !str_contains($src, "secured_configs"));
```

- [ ] **Step 2: Run the tests to verify they fail**

Run: `C:/php/php.exe tests/sitemap_test.php; C:/php/php.exe tests/config_test.php; C:/php/php.exe tests/suiteconfig_static_test.php; C:/php/php.exe tests/connection_form_static_test.php; C:/php/php.exe tests/wiring_test.php`
Expected: all five show `FAIL` or fatal.

- [ ] **Step 3: SiteMap and Config**

Replace `src/SiteMap.php` with:

```php
<?php

namespace GlpiPlugin\Mist;

/** Pure validation of the Setup site-map table (D8, D9, D26). entities_id 0 = not mapped. */
final class SiteMap
{
    /**
     * @param array<mixed>  $post_map site_key => {entities_id, locations_id}
     * @param list<string>  $known
     * @param list<int>     $allowed  entities this user may map to: in the connection's scope, not root, accessible
     * @return array{map: array<string, array{entities_id: int, locations_id: int}>, rejected: list<string>}
     */
    public static function sanitize(array $post_map, array $known, array $allowed): array
    {
        $map      = [];
        $rejected = [];
        foreach ($post_map as $key => $m) {
            if (!is_string($key) || !in_array($key, $known, true) || !is_array($m)) {
                continue;
            }
            $e = max(0, (int) ($m['entities_id'] ?? 0));
            if ($e > 0 && !in_array($e, $allowed, true)) {
                $rejected[] = $key; // not saved: the stored mapping stays as it was
                continue;
            }
            $l = $e > 0 ? max(0, (int) ($m['locations_id'] ?? 0)) : 0;
            $map[$key] = ['entities_id' => $e, 'locations_id' => $l];
        }
        return ['map' => $map, 'rejected' => $rejected];
    }
}
```

In `src/Config.php`:

- delete the `SECURED` constant and its docblock, and the `token()` method;
- in `DEFAULTS` delete the keys `mist_host`, `api_token`, `org_key`, `org_name`, `token_roles`, `last_sync_at`, `last_sync_status`, `last_sync_counts`;
- add after `HOSTS`:

```php
    /** Keys that lived in plugin:mist before connections became records; removed on uninstall. */
    public const LEGACY_KEYS = ['mist_host', 'api_token', 'org_key', 'org_name', 'token_roles', 'last_sync_at', 'last_sync_status', 'last_sync_counts'];
```

- in `sanitize()` delete the `$host` block and the token block (from `$host = trim(...)` through the end of the `if (!empty($post['api_token_clear'])) {...} else {...}` block). Keep itemtypes, `update_fields` and `asset_sync_days`.

In `install/uninstall.php` change the config cleanup line to `\Config::deleteConfigurationValues(Config::CONTEXT, array_merge(array_keys(Config::DEFAULTS), Config::LEGACY_KEYS));`.

In `setup.php` delete the two lines `// Core encrypts these on write ...` and `$PLUGIN_HOOKS['secured_configs']['mist'] = \GlpiPlugin\Mist\Config::SECURED;`.

- [ ] **Step 4: Connection form**

Add to `src/Connection.php` (imports: `use GlpiPlugin\Mist\Sync\DbSiteStore;`, `use GlpiPlugin\Mist\Sync\DbDeviceStore;`, `use GlpiPlugin\Mist\Sync\DbConnectionStore;`, `use Html;`):

```php
    public function showForm($ID, array $options = [])
    {
        $ID = (int) $ID;
        if ($ID > 0) {
            if (!$this->can($ID, READ)) {
                return false;
            }
            $f = $this->fields;
        } else {
            if (!static::canCreate()) {
                return false;
            }
            $f = ['id' => 0, 'name' => '', 'entities_id' => (int) Session::getActiveEntity(), 'mist_host' => 'api.ac2.mist.com', 'api_token' => '', 'org_key' => '', 'org_name' => '', 'token_roles' => '', 'is_active' => 1, 'last_sync_at' => null, 'last_sync_status' => '', 'last_sync_counts' => ''];
        }
        $canedit = $ID > 0 ? $this->can($ID, UPDATE) : true;
        $dis     = $canedit ? '' : ' disabled';
        $has     = (string) $f['api_token'] !== '';

        echo "<div class='card'><div class='card-body'>";
        echo '<form method="post" action="' . htmlescape(Html::getPrefixedUrl('/plugins/mist/front/connection.form.php')) . '">';
        echo Html::hidden('id', ['value' => $ID]);

        echo '<div class="mb-2"><label class="form-label" for="mist-conn-name">' . __s('Name') . '</label>';
        echo '<input type="text" class="form-control" id="mist-conn-name" name="name" value="' . htmlescape((string) $f['name']) . '"' . $dis . '></div>';

        echo '<div class="mb-2"><label class="form-label">' . __s('Owner entity', 'mist') . '</label>';
        \Entity::dropdown([
            'name'   => 'entities_id',
            'value'  => (int) $f['entities_id'],
            'entity' => -1,
            'rand'   => 'mistconn',
        ]);
        echo '<div class="form-hint">' . __s('Devices of sites that are not mapped belong to this entity, and sites can only be mapped to it or the entities below it. When you change it, the device rows of this connection are stamped again at the next sync; GLPI assets stay where they are.', 'mist') . '</div></div>';

        echo '<div class="mb-2"><label class="form-label" for="mist-conn-host">' . __s('Mist API host (region)', 'mist') . '</label>';
        echo '<select class="form-select" id="mist-conn-host" name="mist_host"' . $dis . '>';
        foreach (Config::HOSTS as $h) {
            echo '<option value="' . htmlescape($h) . '"' . ((string) $f['mist_host'] === $h ? ' selected' : '') . '>' . htmlescape($h) . '</option>';
        }
        echo '</select></div>';

        echo '<div class="mb-2"><label class="form-label" for="mist-conn-token">' . __s('API token', 'mist') . '</label>';
        echo '<input type="password" autocomplete="new-password" class="form-control" id="mist-conn-token" name="api_token" value="" placeholder="' . htmlescape($has ? __('Stored - leave blank to keep', 'mist') : __('Not set', 'mist')) . '"' . $dis . '>';
        if ($has) {
            echo '<div class="form-check mt-1"><input class="form-check-input" type="checkbox" name="api_token_clear" value="1" id="mist-conn-token-clear"' . $dis . '><label class="form-check-label" for="mist-conn-token-clear">' . __s('Remove the stored token', 'mist') . '</label></div>';
        }
        echo '</div>';

        echo '<div class="form-check mb-2"><input type="hidden" name="is_active" value="0"><input class="form-check-input" type="checkbox" name="is_active" value="1" id="mist-conn-active"' . ((int) $f['is_active'] === 1 ? ' checked' : '') . $dis . '><label class="form-check-label" for="mist-conn-active">' . __s('Active (included in the sync)', 'mist') . '</label></div>';

        if ($ID > 0) {
            echo '<div class="mb-2">' . __s('Organisation', 'mist') . ': ' . htmlescape((string) $f['org_name'] !== '' ? (string) $f['org_name'] : __('not tested yet', 'mist'))
                . ' · ' . __s('Token roles', 'mist') . ': ' . htmlescape((string) $f['token_roles']) . '</div>';
            $privs = [];
            foreach (array_filter(array_map('trim', explode(',', (string) $f['token_roles']))) as $pair) {
                $privs[] = ['role' => trim(explode(':', $pair, 2)[1] ?? '')];
            }
            $warn = SuiteConfig::tokenWarning($privs);
            if ($warn !== null) {
                echo '<div class="alert alert-warning">' . htmlescape($warn) . '</div>';
            }
            $last = (string) ($f['last_sync_at'] ?? '');
            echo '<div class="mb-2">' . __s('Last successful asset sync', 'mist') . ': ' . htmlescape($last !== '' ? $last : __('never', 'mist')) . '</div>';
            if ((string) $f['last_sync_status'] !== '' && (string) $f['last_sync_status'] !== 'ok') {
                echo '<div class="alert alert-warning">' . __s('Last sync result', 'mist') . ': ' . htmlescape((string) $f['last_sync_status']) . '</div>';
            }
            $labels = State::stateLabels();
            $parts  = [];
            foreach ((new DbDeviceStore($ID))->countsByState() + array_fill_keys(State::STATES, 0) as $state => $n) {
                if (isset($labels[$state])) {
                    $parts[] = htmlescape($labels[$state]) . ' (' . (int) $n . ')';
                }
            }
            echo '<div class="text-muted mb-2">' . implode(' · ', $parts) . '</div>';
        }
        echo '<div class="form-hint mb-3">' . __s('An HTTP proxy, if needed, is set in Setup > General > System (GLPI proxy); this plugin uses it.', 'mist') . '</div>';

        if ($canedit) {
            if ($ID > 0) {
                echo Html::submit(_sx('button', 'Save'), ['name' => 'update', 'class' => 'btn btn-primary me-2']);
                echo Html::submit(__('Test connection', 'mist'), ['name' => 'test_connection', 'class' => 'btn btn-outline-secondary me-2']);
                echo Html::submit(__('Schedule sync now', 'mist'), ['name' => 'schedule_now', 'class' => 'btn btn-outline-secondary me-2']);
                if (static::canPurge()) {
                    echo Html::submit(_sx('button', 'Delete permanently'), ['name' => 'purge', 'class' => 'btn btn-outline-danger', 'confirm' => __('Delete this connection and its cached sites and devices? GLPI assets are not touched.', 'mist')]);
                }
            } else {
                echo Html::submit(_sx('button', 'Add'), ['name' => 'add', 'class' => 'btn btn-primary']);
            }
        }
        Html::closeForm();

        if ($ID > 0) {
            $this->showSiteMap($ID, (int) $f['entities_id'], $canedit);
        }
        echo '</div></div>';
        return true;
    }

    private function showSiteMap(int $id, int $owner_entity, bool $canedit): void
    {
        $allowed = self::allowedTargets($owner_entity);
        echo '<h3 class="mt-4">' . __s('Mist site → GLPI entity and location', 'mist') . '</h3>';
        echo '<div class="form-hint">' . __s('A site without an entity is not imported. The site list fills after the first sync.', 'mist') . '</div>';
        $rows = (new DbSiteStore($id))->rows();
        if ($rows === []) {
            echo '<div class="text-muted">' . __s('No sites yet - save the token, Test connection, then Schedule sync now.', 'mist') . '</div>';
            return;
        }
        echo '<form method="post" action="' . htmlescape(Html::getPrefixedUrl('/plugins/mist/front/connection.form.php')) . '">';
        echo Html::hidden('id', ['value' => $id]);
        echo '<table class="table table-sm"><tr><th>' . __s('Mist site', 'mist') . '</th><th>' . __s('Entity') . '</th><th>' . __s('Location') . '</th></tr>';
        foreach ($rows as $row) {
            $k      = (string) $row['site_key'];
            $stored = (int) $row['entities_id'];
            echo '<tr><td>' . htmlescape($row['name']) . ($row['is_missing'] ? ' <span class="text-warning">(' . __s('no longer in Mist', 'mist') . ')</span>' : '') . '</td><td>';
            if ($stored > 0 && !in_array($stored, $allowed, true)) {
                // Mapped by someone with wider access: show it, keep it, never unmap it by accident.
                echo htmlescape(\Dropdown::getDropdownName('glpi_entities', $stored)) . ' <span class="text-muted">(' . __s('not editable by you', 'mist') . ')</span>';
                echo Html::hidden('sitemap[' . $k . '][entities_id]', ['value' => $stored]);
                echo Html::hidden('sitemap[' . $k . '][locations_id]', ['value' => (int) $row['locations_id']]);
                echo '</td><td>' . htmlescape((string) \Dropdown::getDropdownName('glpi_locations', (int) $row['locations_id'])) . '</td></tr>';
                continue;
            }
            \Entity::dropdown([
                'name'                => 'sitemap[' . $k . '][entities_id]',
                'value'               => $stored,
                'display_emptychoice' => true,
                'emptylabel'          => __('(not mapped)', 'mist'),
                'condition'           => ['glpi_entities.id' => $allowed !== [] ? $allowed : [-1]],
                'entity'              => -1,
                'readonly'            => !$canedit,
                'rand'                => 'e' . md5($k),
            ]);
            echo '</td><td>';
            \Location::dropdown([
                'name'     => 'sitemap[' . $k . '][locations_id]',
                'value'    => (int) $row['locations_id'],
                'entity'   => -1,
                'readonly' => !$canedit,
                'rand'     => 'l' . md5($k),
            ]);
            echo '</td></tr>';
        }
        echo '</table>';
        if ($canedit) {
            echo Html::submit(__('Save site map', 'mist'), ['name' => 'save_sitemap', 'class' => 'btn btn-primary']);
        }
        Html::closeForm();
    }
```

Note on `Html::hidden('sitemap[...]', ...)`: the check in the test looks for the literal `Html::hidden('sitemap[`, which the code above contains.

- [ ] **Step 5: Controllers**

Create `front/connection.form.php`:

```php
<?php

use GlpiPlugin\Mist\Config;
use GlpiPlugin\Mist\Connection;
use GlpiPlugin\Mist\Cron;
use GlpiPlugin\Mist\Mist\ClientException;
use GlpiPlugin\Mist\RightDefinition;
use GlpiPlugin\Mist\SiteMap;
use GlpiPlugin\Mist\SuiteConfig;
use GlpiPlugin\Mist\Sync\DbConnectionStore;
use GlpiPlugin\Mist\Sync\DbSiteStore;
use GlpiPlugin\Pgnsuite\ConfigTab;

include('../../../inc/includes.php');

Session::checkRight(RightDefinition::CONFIG, READ);

$conn = new Connection();
$id   = (int) ($_POST['id'] ?? $_GET['id'] ?? 0);

if (isset($_POST['add'])) {
    $conn->check(-1, CREATE, $_POST);
    $new = $conn->add($_POST);
    Html::redirect($new ? Connection::getFormURLWithID($new) : Connection::getFormURL());
}

if (isset($_POST['update'])) {
    $conn->check($id, UPDATE);
    $conn->update($_POST);
    Html::back();
}

if (isset($_POST['purge'])) {
    $conn->check($id, PURGE);
    $conn->delete(['id' => $id], true);
    Html::redirect(ConfigTab::getReturnUrl(SuiteConfig::SECTION));
}

if (isset($_POST['test_connection'])) {
    $conn->check($id, UPDATE);
    $row = (new DbConnectionStore())->find($id);
    try {
        $client = Cron::buildClient($row);
        $privs  = $client->orgPrivileges($client->self());
        $org    = array_values(array_filter($privs, static fn ($p) => $p['scope'] === 'org'))[0] ?? $privs[0] ?? null;
        if ($org === null) {
            throw new ClientException('this token has no organisation privilege');
        }
        $store = new DbConnectionStore();
        if ($store->orgTakenElsewhere((string) $row['mist_host'], (string) $org['org_id'], $id)) {
            Session::addMessageAfterRedirect(htmlescape(__('Another connection already uses this Mist organisation', 'mist')), false, ERROR);
        } else {
            $store->saveStatus($id, [
                'org_key'     => $org['org_id'],
                'org_name'    => $org['name'],
                'token_roles' => implode(', ', array_map(static fn ($p) => $p['scope'] . ':' . $p['role'], $privs)),
            ]);
            Session::addMessageAfterRedirect(htmlescape(sprintf(__('Connected to Mist organisation %s', 'mist'), $org['name'])));
        }
    } catch (ClientException $e) {
        Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
    }
    Html::back();
}

if (isset($_POST['save_sitemap'])) {
    $conn->check($id, UPDATE);
    $store = new DbSiteStore($id);
    $r     = SiteMap::sanitize((array) ($_POST['sitemap'] ?? []), array_column($store->rows(), 'site_key'), Connection::allowedTargets((int) $conn->fields['entities_id']));
    $store->saveMapping($r['map']);
    if ($r['rejected'] !== []) {
        Session::addMessageAfterRedirect(htmlescape(sprintf(__('%d site(s) were not saved: the entity is outside this connection or not accessible to you', 'mist'), count($r['rejected']))), false, ERROR);
    } else {
        Session::addMessageAfterRedirect(__s('Site map saved', 'mist'));
    }
    Html::back();
}

if (isset($_POST['schedule_now'])) {
    $conn->check($id, UPDATE);
    Cron::scheduleNow();
    Session::addMessageAfterRedirect(__s('Asset sync scheduled; the CLI cron runs it within a minute.', 'mist'));
    Html::back();
}

$menus = ['central' => ['mist', 'device'], 'helpdesk' => []];
Connection::displayFullPageForItem($id, $menus, []);
```

Replace `front/config.php` with:

```php
<?php

use GlpiPlugin\Mist\Config;
use GlpiPlugin\Mist\Cron;
use GlpiPlugin\Mist\RightDefinition;
use GlpiPlugin\Mist\SuiteConfig;
use GlpiPlugin\Pgnsuite\ConfigTab;

include('../../../inc/includes.php');

Session::checkRight(RightDefinition::CONFIG, READ);

$back = static function (): void {
    if (!empty($_POST[SuiteConfig::FROM_SUITE_FIELD])) {
        Html::redirect(ConfigTab::getReturnUrl(SuiteConfig::SECTION));
    }
    Html::back();
};

// Instance-wide settings (asset types, fields, schedule): Super-Admin only. Connections and
// site maps are per entity and live on front/connection.form.php.
if (isset($_POST['update'])) {
    Session::checkRight('config', UPDATE);
    $before = Config::get('asset_sync_days');
    $result = Config::sanitize($_POST, array_keys(SuiteConfig::offeredItemtypes()));
    Config::set($result['values']);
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

- [ ] **Step 6: SuiteConfig**

Replace the body of `showForm()` in `src/SuiteConfig.php` (keep the class constants, `section()`, `render()`, `tokenWarning()`, `offeredItemtypes()`; change imports: remove `DbDeviceStore`/`DbSiteStore`, add `use GlpiPlugin\Mist\Sync\DbConnectionStore;`). New `showForm`:

```php
    public static function showForm(bool $from_suite = false): void
    {
        $canedit  = \Session::haveRight('config', UPDATE);   // instance-wide settings: Super-Admin only
        $disabled = $canedit ? '' : ' disabled';
        $sfx      = $from_suite ? '-suite' : '';

        // Connections: only the entities this user can see (suite rule 5).
        echo '<h3>' . __s('Mist connections', 'mist') . '</h3>';
        $rows = (new DbConnectionStore())->visible();
        if ($rows === []) {
            echo '<div class="text-muted mb-2">' . __s('No connection yet.', 'mist') . '</div>';
        } else {
            $stale_days = max(1, (int) Config::get('asset_stale_days'));
            echo '<table class="table table-sm"><tr><th>' . __s('Name') . '</th><th>' . __s('Entity') . '</th><th>' . __s('Organisation', 'mist') . '</th><th>' . __s('Active', 'mist') . '</th><th>' . __s('Last successful asset sync', 'mist') . '</th><th>' . __s('Last sync result', 'mist') . '</th></tr>';
            foreach ($rows as $row) {
                $last  = (string) ($row['last_sync_at'] ?? '');
                $stale = $last !== '' && strtotime($last) < time() - 86400 * $stale_days;
                $res   = (string) $row['last_sync_status'];
                echo '<tr><td><a href="' . htmlescape(Connection::getFormURLWithID((int) $row['id'])) . '">' . htmlescape((string) $row['name']) . '</a></td>';
                echo '<td>' . htmlescape(\Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id'])) . '</td>';
                echo '<td>' . htmlescape((string) $row['org_name'] !== '' ? (string) $row['org_name'] : __('not tested yet', 'mist')) . '</td>';
                echo '<td>' . ((int) $row['is_active'] === 1 ? __s('Yes') : __s('No')) . '</td>';
                echo '<td>' . htmlescape($last !== '' ? $last : __('never', 'mist')) . ($stale ? ' <span class="text-warning">' . __s('older than the sync interval; Mist may be unreachable, GLPI keeps the last known data', 'mist') . '</span>' : '') . '</td>';
                echo '<td>' . ($res !== '' && $res !== 'ok' ? '<span class="text-warning">' . htmlescape($res) . '</span>' : htmlescape($res)) . '</td></tr>';
            }
            echo '</table>';
        }
        if (Connection::canCreate()) {
            echo '<a class="btn btn-outline-primary mb-3" href="' . htmlescape(Connection::getFormURL()) . '"><i class="ti ti-plus me-1"></i>' . __s('Add connection', 'mist') . '</a>';
        }

        // Instance-wide settings.
        echo '<form method="post" action="' . htmlescape(\Html::getPrefixedUrl('/plugins/mist/front/config.php')) . '">';
        if ($from_suite) {
            echo \Html::hidden(self::FROM_SUITE_FIELD, ['value' => 1]);
        }

        echo '<h3>' . __s('GLPI asset category per Mist device type', 'mist') . '</h3>';
        echo '<div class="form-hint">' . __s('These settings apply to every connection and can be changed by a Super-Admin only.', 'mist') . '</div>';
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

        echo '<h3 class="mt-3">' . __s('Fields Mist may update on every sync', 'mist') . '</h3>';
        echo '<div class="form-hint">' . __s('New assets always get every field. A field a technician edits in GLPI is locked by GLPI and never overwritten.', 'mist') . '</div>';
        $enabled = Config::enabledFields();
        foreach (FieldCatalog::labels() as $field => $label) {
            $id = 'mist-field-' . $field . $sfx;
            echo '<div class="form-check"><input class="form-check-input" type="checkbox" name="update_fields[]" value="' . htmlescape($field) . '" id="' . $id . '"'
                . (in_array($field, $enabled, true) ? ' checked' : '') . $disabled . '><label class="form-check-label" for="' . $id . '">' . htmlescape($label) . '</label></div>';
        }

        echo '<h3 class="mt-3">' . __s('Schedule', 'mist') . '</h3>';
        echo '<div class="mb-2"><label class="form-label" for="asset_sync_days' . $sfx . '">' . __s('Asset sync every (days)', 'mist') . '</label>';
        echo '<input type="number" min="1" max="365" class="form-control" id="asset_sync_days' . $sfx . '" name="asset_sync_days" value="' . htmlescape(Config::get('asset_sync_days')) . '"' . $disabled . '></div>';
        if (\Session::haveRight(RightDefinition::CONFIG, UPDATE)) {
            echo \Html::submit(__('Schedule sync now', 'mist'), ['name' => 'schedule_now', 'class' => 'btn btn-outline-secondary mb-3']);
        }

        if ($canedit) {
            echo '<div class="mt-2">' . \Html::submit(_sx('button', 'Save'), ['name' => 'update']) . '</div>';
        }
        \Html::closeForm();
    }
```

(`Connection` resolves to `GlpiPlugin\Mist\Connection` because `SuiteConfig` is in the same namespace; `Config` likewise.)

- [ ] **Step 7: Run all tests to verify they pass**

Run: `C:/php/php.exe tests/run_all.php`
Expected: `SUITES OK`. If `wiring_test` still lists `config/token-secured` among the selfcheck names it keeps passing until R7 renames them.

- [ ] **Step 8: Commit**

Subject `feat: Setup per connection - list, form, site map in scope (D25, D26)`; files `src/SiteMap.php src/Config.php src/SuiteConfig.php src/Connection.php front/config.php front/connection.form.php setup.php install/uninstall.php tests/sitemap_test.php tests/config_test.php tests/suiteconfig_static_test.php tests/connection_form_static_test.php tests/wiring_test.php`.

---

### Task R6: Shared ICT Tools menu, shared files, author (D29)

**Files:**
- Create: `lib/pgnsuite/Menu.php` (copy), `tests/menu_wiring_test.php`
- Replace byte-for-byte: `lib/pgnsuite/ConfigTab.php`, `lib/pgnsuite/AssetTab.php`
- Modify: `src/Menu.php`, `setup.php`, `.gitattributes`, `front/device.php`, `front/device.form.php`, `front/config.php`, `front/connection.form.php`, `tests/lib_sha_test.php`, `tests/wiring_test.php`, `tests/device_test.php`, `src/SelfCheck.php` (SHA map only)

> **Correction (2026-10-07, controller ruling):** the canonical Menu moved to **r2**, SHA-256
> `34F40CBBFE14842972BB8806F6F0E9C8810D914FD57D2D1DD286033255CCCF88`, before R6 ran. R6 shipped
> Menu r2 (commit 9ad2ae1). Read every "Menu r1 / `FC0B9621…CBFE`" below as Menu r2 / `34F40CBB…CCF88`.

**Interfaces:**
- Consumes: canonical copies in `…/Documents/PGN GLPI Suite/shared/pgnsuite/` (Menu r1 `FC0B9621…CBFE`, ConfigTab r4 `F94A80C1…80FA`, AssetTab r2 `F8629CCA…2466`).
- Produces: `GlpiPlugin\Mist\Menu::entry(): ?array` (provider for `Pgnsuite\Menu::HOOK`).

- [ ] **Step 1: Write the failing tests**

In `tests/lib_sha_test.php` replace the `$expected` map and `.gitattributes` checks:

```php
$expected = [
    'lib/pgnsuite/Menu.php'      => 'FC0B96219DD489639DEECD720197BA6B9810F6303A28CE7DB891139E7913CBFE',
    'lib/pgnsuite/ConfigTab.php' => 'F94A80C1C813A951919A20D2521DE35B431F9C836BBCCE89BAC70E544D0B80FA',
    'lib/pgnsuite/AssetTab.php'  => 'F8629CCA6D141B1E9271686C8D7F9D65E4FC84E39CF07E85B10FBC849A0B2466',
];
```

and add `check('.gitattributes keeps Menu byte-exact', str_contains($attr, 'lib/pgnsuite/Menu.php -text'));`.

Create `tests/menu_wiring_test.php`:

```php
<?php

require __DIR__ . '/bootstrap.php';

$setup = (string) file_get_contents(MIST_ROOT . '/setup.php');
check('shared Menu loaded only when no other plugin did', (bool) preg_match("/if \\(!class_exists\\(\\\\GlpiPlugin\\\\Pgnsuite\\\\Menu::class, false\\)\\) \\{\\s*require_once __DIR__ \\. '\\/lib\\/pgnsuite\\/Menu\\.php';/", $setup));
check('shared Menu registered for mist', str_contains($setup, "\\GlpiPlugin\\Pgnsuite\\Menu::register('mist');"));
check('mist entry provider hooked', str_contains($setup, "\$PLUGIN_HOOKS[\\GlpiPlugin\\Pgnsuite\\Menu::HOOK]['mist'] = \\GlpiPlugin\\Mist\\Menu::class . '::entry';"));
check('old own sector removed', !str_contains($setup, "['menu_toadd']['mist'] = ['mist'"));
check('author is ICT', (bool) preg_match("/'author'\\s*=> 'ICT',/", $setup) && !str_contains($setup, 'PGN ICT'));
check('AssetTab still not registered before Plan 2', !str_contains($setup, 'AssetTab::register('));

$menu = (string) file_get_contents(MIST_ROOT . '/src/Menu.php');
check('Menu provides entry()', str_contains($menu, 'public static function entry(): ?array'));
check('entry hidden without the monitoring right', (bool) preg_match('/function entry\(\): \?array\s*\{\s*if \(!Session::haveRight\(RightDefinition::MONITORING, READ\)\) \{\s*return null;/', $menu));
check('entry order 70 (suite order)', str_contains($menu, "'order'   => 70"));
check('entry keeps the option key device', str_contains($menu, "'device'"));
check('old sector getMenuContent removed', !str_contains($menu, 'function getMenuContent'));

foreach (['front/device.php' => "'mist', 'device'", 'front/device.form.php' => "\\GlpiPlugin\\Pgnsuite\\Menu::SECTOR, 'mist', 'device'", 'front/config.php' => "'mist', 'device'", 'front/connection.form.php' => "\\GlpiPlugin\\Pgnsuite\\Menu::SECTOR, 'mist', 'device'"] as $file => $needle) {
    $src = (string) file_get_contents(MIST_ROOT . '/' . $file);
    check("{$file} uses the shared sector", str_contains($src, '\\GlpiPlugin\\Pgnsuite\\Menu::SECTOR') && str_contains($src, $needle));
}
check('Devices page shows the sub-nav', str_contains((string) file_get_contents(MIST_ROOT . '/front/device.php'), "Menu::renderSubNav('mist', 'device')"));

done();
```

In `tests/wiring_test.php` replace the `own sector (array-of-classes form)` check with `check('shared sidebar menu used (see menu_wiring_test)', !str_contains($src, "menu_toadd']['mist'] = ['mist'"));`. In `tests/device_test.php` replace the form-page check with `check('form page uses displayFullPageForItem with the shared sector', str_contains((string) file_get_contents(MIST_ROOT . '/front/device.form.php'), "[\\GlpiPlugin\\Pgnsuite\\Menu::SECTOR, 'mist', 'device']"));`.

- [ ] **Step 2: Run the tests to verify they fail**

Run: `C:/php/php.exe tests/lib_sha_test.php; C:/php/php.exe tests/menu_wiring_test.php`
Expected: `FAIL` (old SHAs, missing Menu).

- [ ] **Step 3: Take the canonical files**

```powershell
$s = '<suite-root>\shared\pgnsuite'
Copy-Item "$s\Menu.php","$s\ConfigTab.php","$s\AssetTab.php" -Destination lib\pgnsuite -Force
Get-ChildItem lib\pgnsuite | ForEach-Object { '{0}  {1}' -f (Get-FileHash $_.FullName -Algorithm SHA256).Hash, $_.Name }
```

Expected hashes: Menu `FC0B9621…CBFE`, ConfigTab `F94A80C1…80FA`, AssetTab `F8629CCA…2466` (full values are in `tests/lib_sha_test.php`). If any differs, stop and report: the canonical copy moved. Add `lib/pgnsuite/Menu.php -text` to `.gitattributes` next to the other two lines. In `src/SelfCheck.php` replace the `$expected` map in `suite/lib-shas` with the same three-file map as the test (Menu.php, ConfigTab.php, AssetTab.php).

- [ ] **Step 4: Implement**

Replace `src/Menu.php` with:

```php
<?php

namespace GlpiPlugin\Mist;

use Session;

/**
 * Mist's entry in the shared suite sidebar menu (hub §5, lib/pgnsuite/Menu.php, ICT Tools, order 70).
 * No Setup entry: settings live in Setup > General > (suite tab).
 */
class Menu
{
    /** Provider for \GlpiPlugin\Pgnsuite\Menu::HOOK; null hides the entry. */
    public static function entry(): ?array
    {
        if (!Session::haveRight(RightDefinition::MONITORING, READ)) {
            return null;
        }
        return [
            'title'   => 'Juniper Mist',
            'icon'    => 'ti ti-wifi',
            'page'    => Device::getSearchURL(false),
            'order'   => 70,
            'options' => [
                'device' => [
                    'title'          => Device::getTypeName(2),
                    'page'           => Device::getSearchURL(false),
                    'icon'           => Device::getIcon(),
                    'links'          => ['search' => Device::getSearchURL(false)],
                    'lists_itemtype' => Device::class,
                ],
            ],
        ];
    }
}
```

In `setup.php`: change `'author'       => 'PGN ICT',` to `'author'       => 'ICT',`; replace the `// Array-of-classes value ...` comment and the `menu_toadd` line with:

```php
    // Shared suite sidebar menu, one entry per plugin (hub §5). The first plugin that loads
    // supplies the class.
    if (!class_exists(\GlpiPlugin\Pgnsuite\Menu::class, false)) {
        require_once __DIR__ . '/lib/pgnsuite/Menu.php';
    }
    \GlpiPlugin\Pgnsuite\Menu::register('mist');
    $PLUGIN_HOOKS[\GlpiPlugin\Pgnsuite\Menu::HOOK]['mist'] = \GlpiPlugin\Mist\Menu::class . '::entry';
```

Front pages:

- `front/device.php`: `Html::header(Device::getTypeName(2), '', \GlpiPlugin\Pgnsuite\Menu::SECTOR, 'mist', 'device');` followed by `\GlpiPlugin\Pgnsuite\Menu::renderSubNav('mist', 'device');`, then `Search::show(...)` as before.
- `front/device.form.php`: `$menus = ['central' => [\GlpiPlugin\Pgnsuite\Menu::SECTOR, 'mist', 'device'], 'helpdesk' => []];`
- `front/connection.form.php`: the same `$menus` line.
- `front/config.php` (standalone page): `Html::header('Juniper Mist', '', \GlpiPlugin\Pgnsuite\Menu::SECTOR, 'mist', 'device'); \GlpiPlugin\Pgnsuite\Menu::renderSubNav('mist', 'device');`.

- [ ] **Step 5: Run all tests to verify they pass**

Run: `C:/php/php.exe tests/run_all.php`
Expected: `SUITES OK`.

- [ ] **Step 6: Commit**

Subject `feat: shared ICT Tools menu, Menu r1 / ConfigTab r4 / AssetTab r2, author ICT (D29)`; files `lib/pgnsuite src/Menu.php setup.php .gitattributes front/device.php front/device.form.php front/config.php front/connection.form.php src/SelfCheck.php tests/lib_sha_test.php tests/menu_wiring_test.php tests/wiring_test.php tests/device_test.php`.

---

### Task R7: Selfcheck, spec corrections, runbook inputs, hub entry

**Files:**
- Modify: `src/SelfCheck.php`, `tests/wiring_test.php`, `docs/superpowers/specs/2026-10-01-mist-design.md`, `docs/superpowers/plans/2026-10-03-mist-plan1-foundation.md` (Task 15 section)

**Interfaces:**
- Consumes: everything above.

- [ ] **Step 1: Write the failing test**

In `tests/wiring_test.php` replace the `foreach (['schema/tables', …] as $name)` list with:

```php
foreach (['schema/tables', 'rights/registered', 'rights/super-admin-full', 'cron/device-sync', 'autoupdate/row', 'connections/secured', 'connections/orphans', 'connections/scope', 'suite/lib-shas', 'itemtypes/loadable', 'itemtypes/capabilities', 'lookup/smoke', 'mist/connection'] as $name) {
    check("selfcheck has {$name}", str_contains($checks, "'{$name}'"));
}
```

and replace `check('selfcheck asserts token decryptable', …)` with:

```php
check('selfcheck asserts every active token decrypts', str_contains($checks, 'Connection::token($row) !== \'\''));
check('selfcheck asserts the token column is a registered secured field', str_contains($checks, "'glpi_plugin_mist_connections.api_token'") && str_contains($checks, '->getFields()'));
```

- [ ] **Step 2: Run to verify it fails**

Run: `C:/php/php.exe tests/wiring_test.php`
Expected: `FAIL` for the renamed checks.

- [ ] **Step 3: Implement the selfcheck changes**

In `src/SelfCheck.php`:

- `schema/tables`: also assert `$DB->tableExists('glpi_plugin_mist_connections')` and `$DB->fieldExists('glpi_plugin_mist_devices', 'entities_id')`.
- Delete the `config/token-secured` entry and add (imports: `use GlpiPlugin\Mist\Sync\DbConnectionStore;`):

```php
            'connections/secured' => static function (): void {
                self::assert(in_array('glpi_plugin_mist_connections.api_token', (new \GLPIKey())->getFields(), true), 'api_token column is not a registered secured field');
                $rows = (new DbConnectionStore())->active();
                self::assert($rows !== [], 'Setup > Juniper Mist: no active connection');
                foreach ($rows as $row) {
                    self::assert((string) $row['api_token'] !== '', "connection #{$row['id']}: no API token stored");
                    self::assert(Connection::token($row) !== '', "connection #{$row['id']}: token cannot be decrypted with this instance key (stored in clear text or with another key) - re-enter it");
                    self::assert((string) $row['api_token'] !== Connection::token($row), "connection #{$row['id']}: token is stored in clear text");
                }
            },
            'connections/orphans' => static function (): void {
                global $DB;
                foreach (['glpi_plugin_mist_sites', 'glpi_plugin_mist_devices'] as $table) {
                    $n = count($DB->request(['SELECT' => ['id'], 'FROM' => $table, 'WHERE' => ['NOT' => ['plugin_mist_connections_id' => array_column(iterator_to_array($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_plugin_mist_connections']), false), 'id') ?: [-1]]]]));
                    self::assert($n === 0, "{$n} row(s) in {$table} belong to no connection (development leftovers: DELETE FROM {$table} WHERE plugin_mist_connections_id NOT IN (SELECT id FROM glpi_plugin_mist_connections))");
                }
            },
            'connections/scope' => static function (): void {
                global $DB;
                foreach ((new DbConnectionStore())->active() as $row) {
                    $scope = Connection::scope((int) $row['entities_id']);
                    foreach ($DB->request(['SELECT' => ['device_key', 'entities_id'], 'FROM' => 'glpi_plugin_mist_devices', 'WHERE' => ['plugin_mist_connections_id' => (int) $row['id']]]) as $dev) {
                        self::assert(\GlpiPlugin\Mist\EntityScope::inScope((int) $dev['entities_id'], $scope), "device {$dev['device_key']} has entity {$dev['entities_id']} outside the scope of connection #{$row['id']} (run a sync to re-stamp it)");
                    }
                    foreach ($DB->request(['SELECT' => ['site_key', 'entities_id'], 'FROM' => 'glpi_plugin_mist_sites', 'WHERE' => ['plugin_mist_connections_id' => (int) $row['id'], 'entities_id' => ['>', 0]]]) as $site) {
                        self::assert(\GlpiPlugin\Mist\EntityScope::inScope((int) $site['entities_id'], $scope), "site {$site['site_key']} is mapped outside the scope of connection #{$row['id']}");
                    }
                }
            },
```

- `mist/connection`:

```php
            'mist/connection' => static function (): void {
                // Expected to FAIL until VM egress to the Mist host is open (spec §13 item 1).
                foreach ((new DbConnectionStore())->active() as $row) {
                    $client = Cron::buildClient($row);
                    $privs  = $client->orgPrivileges($client->self());
                    self::assert($privs !== [], "connection #{$row['id']}: connected, but the token has no organisation privilege");
                }
            },
```

- [ ] **Step 4: Spec corrections**

In `docs/superpowers/specs/2026-10-01-mist-design.md` (Indonesian, keep the style):

1. §5 connections table: change the `org_key` row to `VARCHAR(64) NULL | NULL sampai "Tes koneksi" berhasil (dua koneksi yang belum diuji tidak bentrok di UNIQUE)`.
2. §8.3 Setup table: change the "Pemetaan site (rev.)" and "Status (rev.)" rows to say they live on the connection's own page (`front/connection.form.php`), the "Koneksi" row to say the Setup tab shows the list and a link, and add that **Itemtype, Field, and Jadwal are saved by Super-Admin only** (core `config` UPDATE) while "Jadwalkan sinkron sekarang" is available to `plugin_mist_config` UPDATE.
3. §9.1: add a line that purging a connection removes its cached sites and devices, never GLPI assets.
4. §14 "Pengerjaan ulang" bullet: replace "Ini menjadi plan tersendiri" with a link to `docs/superpowers/plans/2026-10-07-mist-plan1b-entity-rework.md`.
5. Front matter: set `status: approved` and `date: 2026-10-07`.

- [ ] **Step 5: Hand the runbook additions to Plan 1 Task 15**

Open `docs/superpowers/plans/2026-10-03-mist-plan1-foundation.md`, find the Task 15 section that writes `docs/runbook.md`, and append to it a note that the runbook must (a) start with "create the first connection (owner entity = the entity chosen in spec §13 item 8) and run Test connection" before the selfcheck-driven dry run, (b) include spec §14 runbook step 8 (two-entity check, on screen), and (c) record that `mist/connection` stays expected-fail until VM egress is open.

- [ ] **Step 6: Final verification**

Run: `C:/php/php.exe tests/run_all.php`
Expected: `SUITES OK`. Then run `C:/php/php.exe -l` over every changed PHP file (`Get-ChildItem -Recurse -Filter *.php src,front,install,lib,tools,setup.php | ForEach-Object { C:/php/php.exe -l $_.FullName }`); expected every line `No syntax errors detected`.

- [ ] **Step 7: Hub entry and commit**

Append a second dated entry at the top of §7 of the hub: "mist: per-entity rework BUILT (Plan 1b R1–R7), not deployed". Say what shipped (connections table with `secured_fields`, entity stamped on devices, row/asset checks, scope rule `other_entity`, shared Menu r1 / ConfigTab r4 / AssetTab r2 with SHAs checked, author ICT), what is NOT verified (nothing run on a live GLPI; the two-entity runbook step 8 and the `Search::show` restriction are VM checks), and that 0.1.0 is still untagged with Plan 1 Task 15 remaining. Bump the hub header "Last updated" line. Commit with subject `docs: selfcheck per connection; spec corrections after the entity rework`; files `src/SelfCheck.php tests/wiring_test.php docs/superpowers/specs/2026-10-01-mist-design.md docs/superpowers/plans/2026-10-03-mist-plan1-foundation.md docs/superpowers/plans/2026-10-07-mist-plan1b-entity-rework.md`.

---

## Self-review (done while writing)

- **Spec coverage:** D23 → R1–R5 (rules per task); D24 → R2, R4; D25 → R5 (list + add connection, shared one first); D26 → R3 `inScope`, R4 drift test, R5 `SiteMap`; D27 → R3 `stamp`, R4 stamping; D28 → R1; D29 → R6. §5 tables → R1/R2; §6.3 `other_entity` → R3; §7 per-connection loop → R4; §8.1 Devices entity column/restriction → R1; §8.3 → R5; §9.1 → R1/R5; §13 items 8–10 → R7 runbook hand-off; §14 selfcheck → R7. Not built, by decision: transfer (rules 14–15), alarms (Plan 2).
- **Placeholder scan:** no TBD/TODO; each code step shows the code. Two steps point at "the current file is authoritative" (R1 `unpin` array, R3 `$src` variable name) because I did not read those exact lines; both say what to check.
- **Type consistency:** `DeviceSync` ctor `(…, array $enabled, int $connection_entity, array $scope)` used identically in R4 tests and `Cron::syncOne`; `SiteMap::sanitize` returns `{map, rejected}` in R5 test, controller and docblock; `Resolver::decide(..., ?array $scope)` same in R3 and R4; `Connection::token(array $row)` used in R4 Cron and R7 selfcheck; `DbSiteStore/DbDeviceStore(int $connection_id)` used in R4, R5 and R5 form.
- **Review Focus:** 1 → R1 static tests + R7 runbook; 2 → R1 `assetLinkable`; 3 → R4 drift test + R5 `SiteMap` tests; 4 → R3 + R4 other_entity tests; 5 → R4 cron regex + R2 schema `org_key` NULL test.
