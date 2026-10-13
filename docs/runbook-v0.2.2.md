# mist v0.2.2 — VM deploy and verification runbook

Upgrade only (not a fresh install) — glpi.example.org already runs 0.1.0/0.2.0/0.2.1. No schema
change in this release (0.2.1's two new columns on the device table are already in place).
Run each step on PROD-GLPI-VM and paste the output back to the mist session. A step that depends
on production data has a "case untested in production" option — use it instead of ticking a box
the data never exercised.

## 0. Before you start
- [x] Note the currently installed version: Setup > Plugins > Juniper Mist shows `0.2.1`.
- [x] Keep the current `mistv0.2.1.zip` (or the live `/data/www/glpi/plugins/mist` folder) around
      until this upgrade is confirmed good — don't delete anything yet.

## 1. Install
- [x] Copy `mistv0.2.2.zip` to the VM and extract it, replacing
      `/data/www/glpi/plugins/mist` (back up the old folder first, e.g. rename it
      `mist.bak-0.2.1`, don't just delete it).
- [x] `sudo -u nginx php /data/www/glpi/bin/console plugin:install mist --username=<admin> --force`
- [x] Setup > Plugins shows "Juniper Mist 0.2.2, Enabled" (screenshot).
- [x] `tail -20 /data/www/glpi/files/_log/mist.log` (or php-fpm error log) — no new errors right
      after the upgrade.

## 2. Selfcheck
- [x] `sudo -u nginx php /data/www/glpi/plugins/mist/tools/selfcheck.php` → paste the output.
      Every check must PASS, including `suite/lib-shas` (Menu `34F40CBB…CCF88`, ConfigTab
      `F94A80C1…80FA`, AssetTab `F8629CCA…2466` — AssetTab is now actually wired, not just
      shipped, so this is the first release where it matters that this hash matches).

## 3. New: Notes in Mist on the asset's own form
- [x] Open a GLPI asset (NetworkEquipment or Wireless) that is linked to a Mist device. Its form
      now shows a "Juniper Mist" tab under "ICT Tools" with "Notes in Mist" (read-only) and a
      link back to the device's own page in the plugin.
- [x] The tab does **not** appear on an asset that has no linked Mist device.
- [x] As a user who cannot read that device row (wrong entity, or no monitoring right), the tab
      does not appear even though the asset itself is visible to them — or "case untested in
      production" if no such user is available to test with.
- [x] Confirm nothing was written to the asset's own fields (e.g. its `comment` field is
      unchanged) — this feature is read-only display only.

## 4. New: Model picture carried over on "Move to a different asset type"
- [?] Find (or set up) a device whose current asset's Model has a picture attached (Setup >
      Dropdowns > `<itemtype>` Model > that model > Pictures), and whose target type's matching
      Model has no picture yet.
- [x] Devices page → that device → "Move to a different asset type" → pick the target type →
      Move (trash-old checkbox optional, test either way).
- [?] New asset's Model now shows the same picture. Old asset's Model still shows its own picture
      unchanged (open both Model dropdown rows, compare).
- [ ] If no such device/model exists in production data: "case untested in production" — note it
      and test on a throwaway device sometime after this release settles in.

## 5. Regression — existing features still work
- [x] Schedule sync now (or wait for the normal cron) — log shows a normal run, no new errors.
- [x] Pin / Unpin / Apply Mist values / Retry still work on an existing device (pick one of each
      if convenient, otherwise at least one action).
- [x] Devices page "GLPI asset type" column/filter (from 0.2.1) still shows correctly.
- [x] Setup → a connection's page → "Needs cleanup" list (from 0.2.1) still shows correctly if
      any device qualifies, or "case untested in production" if the list is currently empty.

## 6. Sign-off
- [x] No errors in the log after steps 1–5. Ready to remove the `mist.bak-0.2.1` backup folder
      whenever you're comfortable — no rush.
