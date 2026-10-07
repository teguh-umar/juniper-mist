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
- [ ] **Decide which GLPI entity owns the shared connection** (spec §13 item 8): the entity that
      should see devices from a site that is not yet mapped, and whose descendants are the only
      valid targets for the site map. Ask the user before step 2 if this is not already decided.

## 1. Install
- [ ] Copy `mistv0.1.0.zip` to the VM and extract it to `/data/www/glpi/plugins/mist`.
- [ ] `sudo -u nginx php /data/www/glpi/bin/console plugin:install mist --username=<admin>`
- [ ] `sudo -u nginx php /data/www/glpi/bin/console plugin:activate mist`
- [ ] Setup > Plugins shows "Juniper Mist 0.1.0, Enabled" (screenshot).

## 2. Create the first connection
- [ ] Setup > General > (suite tab) > Juniper Mist: the "Mist connections" table is empty. Click
      **Add connection**.
- [ ] Fill in: Name (e.g. "ORG-A"), **Owner entity** (the entity decided in step 0), Mist API
      host `api.ac2.mist.com`, paste the token. Click **Add**.
- [ ] On the connection's own page, click **Test connection**: the message names the organisation
      ORG-A, and "Organisation" / "Token roles" are filled in. A warning appears if the token
      has `write` anywhere.

## 3. Selfcheck
- [ ] `sudo -u nginx php /data/www/glpi/plugins/mist/tools/selfcheck.php` -> paste the output.
      Every check must PASS **except** `mist/connection`, which fails only until step 0's network
      access is open. In particular `connections/secured`, `connections/orphans`,
      `connections/scope` and `suite/lib-shas` (Menu r2 `34F40CBB…CCF88`, ConfigTab r4
      `F94A80C1…80FA`, AssetTab r2 `F8629CCA…2466`) must all PASS.

## 4. Category map
- [ ] Setup > General > (suite tab) > Juniper Mist: Access Point = Wireless, Switch = Network
      Devices, Firewall = Security. These settings are instance-wide and need core `config`
      UPDATE (Super-Admin) to save; "Schedule sync now" on this page needs only
      `plugin_mist_config` UPDATE.
- [ ] No warning under the categories about missing capacities (or note which one).

## 5. First sync = dry run (no site mapped)
- [ ] On the connection's own page, click **Schedule sync now** (this resets the shared CLI
      cron's schedule; it then syncs **every** active connection, not only this one — with one
      connection today that is the same thing). Wait 1-2 minutes, or run
      `sudo -u nginx php /data/www/glpi/front/cron.php DeviceSync`.
- [ ] `tail -5 /data/www/glpi/files/_log/mist.log` -> expect a line for this connection:
      `fetched ~531 … created 0 … site_unmapped ~531`.
- [ ] Devices page (sidebar: ICT Tools > Juniper Mist): every device "Site not mapped". **No
      GLPI asset was created** (check Assets > Wireless and Network Devices counts before/after).

## 6. Ownership check (guardrail 2)
- [ ] Paste the output of:
      `SELECT autoupdatesystems_id, is_dynamic, COUNT(*) FROM glpi_networkequipments WHERE is_deleted=0 GROUP BY 1,2;`
      `SELECT autoupdatesystems_id, is_dynamic, COUNT(*) FROM glpi_assets_assets WHERE assets_assetdefinitions_id=5 AND is_deleted=0 GROUP BY 1,2;`
      Anything other than `0/0` (manual) is another source: those assets go to review, not adoption.

## 7. Map ONE small site
- [ ] On the connection's own page, in "Mist site -> GLPI entity and location": map one small
      site to an entity. The entity dropdown offers only the connection's owner entity and its
      descendants. Click **Save site map**, then **Schedule sync now**.
- [ ] Log: `created N` for that site only; other devices still `site_unmapped`.
- [ ] Open one created AP **on screen**: category Wireless, name, model, serial, manufacturer
      Juniper Networks, location, port "Mist management" with MAC + IP, firmware, and the
      **Entity** matching the mapped site. SQL alone does not count (hub §4).

## 8. Lock test (guardrail 1)
- [ ] Edit the name of one created asset in GLPI and save. Schedule sync now.
- [ ] On screen, the edited name stayed. The device page shows it under "Differences with GLPI".

## 9. Adoption (if an existing manual switch is in the mapped site)
- [ ] Device page shows "Adopted existing asset: Yes" and "Kept GLPI values". The asset's
      "Locked fields" tab lists them.
- [ ] Click **Use Mist values** -> the asset shows Mist's values.
- [ ] or: "case untested in production" (no manual asset in the mapped site).

## 10. Mist unreachable (DR-SOV-01)
- [ ] Temporarily set the connection's token to a wrong value (or block egress), Schedule sync
      now.
- [ ] Log shows the error, tagged with this connection's name. Assets and the Devices page are
      unchanged. The connection's page shows "Last sync result: error …" and "Last successful
      asset sync" keeps its old time. Restore the token.

## 11. Two-entity check (spec §14; per-entity separation)
- [ ] As a user limited to entity A (not Super-Admin, no access to the connection's other
      entities), open the Devices list: only A's devices are shown.
- [ ] Open a device's form URL with the id of a device belonging to another entity: refused.
- [ ] POST a pin/unpin/retry/apply action with that other device's id: refused.
- [ ] Export (CSV/PDF from the Devices list): only A's devices are included.
- [ ] Devices of a site that is not mapped are visible only to a user whose entity is the
      connection's own owner entity (not to A, unless A owns the connection).
- [ ] As that limited user, try to open the connection's own Setup page (or another entity's
      connection, if a second one exists): refused.

## 12. Remaining cases
- [ ] Device missing from Mist -> "Missing from Mist: Yes", asset untouched — or "case untested
      in production".
- [ ] Serial on two GLPI assets -> review — or "case untested in production".
- [ ] (if a second connection is ever added) one connection unreachable does not stop the other's
      sync, and its Devices/Setup rows are unaffected — or "case untested in production".
