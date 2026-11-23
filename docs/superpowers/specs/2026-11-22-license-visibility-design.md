# Licence visibility (mist 0.3.0-rc1) - short design

Status: DRAFT, waiting for the user's approval. Nothing is built.

## Intent
The user (suite owner, ORG) needs to see, inside GLPI, how many Mist licences the organisation owns and uses,
how that compares with the devices Mist reports, and when licences expire. Today the plugin only holds the
device inventory; it has no licence data.

## Findings (read-only probe on staging 2, 2026-11-22)
- The current token can GET `/api/v1/orgs/{org}/licenses` and `/api/v1/orgs/{org}/licenses/usages`.
- `/licenses`: `summary` (used per type), `entitled` (owned per type, active only, equals the sum of active
  rows), `fully_loaded`, `licenses[]` (type, quantity, remaining_quantity, start_time, end_time, subscription_id),
  flags `vna_insufficient` / `wvna_insufficient`. Expired rows stay in the list.
- `/licenses/usages`: one row per site (`site_id`, `num_devices`, `num_aps`, `num_switches`, `usages` per type).
- ORG today: SUB-MAN used 395 / owned 325 (short 70, first expiry 2027-02-17); SUB-VNA used 121 / owned 0
  (all 7 rows expired 2024-25); EX12 99/101; EX24 36/36; SVNA 130/137.

## Goals
- A "Licences" panel on the Connection page: used vs owned vs gap per type, subscription list with days left
  (expired rows shown separately), per-site usage table joined to the site map (entity).
- Warning colour: yellow when the next active expiry is within 90 days, red within 30 days or already short.
- Compare with devices the plugin already stores (count per type from glpi_plugin_mist_devices).
- Data refreshed on every sync, stored so menu (option 2) and dashboard card (option 3) can reuse it later.

## Non-goals (this release)
Own sidebar menu, GLPI dashboard card, e-mail alerts, any write to Mist (GET only, spec D19), claiming or
assigning licences, history or trend of usage.

## Anti-goals
A licence failure must never stop or delay the device sync; a partial licence set must never replace a good one;
no token, org id or site id in logs or error text.

## Approaches
1. Panel on the Connection page (chosen by the user, "pakai 1 dulu untuk membangun 2 dan 3").
2. Own "Licenses" menu: later, needs a new right and page.
3. Dashboard card: later, reads the same tables.

## Design (calls marked [call] are mine, change if wrong)
- `Client::licenses()` and `Client::licenseUsages()` (GET only, same transport, redaction and paging rules).
- `Parsers::licenses()` / `Parsers::licenseUsages()`: pure, tolerant of missing keys.
- Pure `LicenseReport::build(...)`: used/owned/gap per type, status (ok/warn/short/expired), days left; unit tested.
- Storage [call]: one table `glpi_plugin_mist_licenses` (per connection: subscription rows) and one table
  `glpi_plugin_mist_license_usage` (per connection: scope org or site, site_key, type, used, num_aps,
  num_switches, num_devices). Both replaced per connection in one transaction, only after BOTH GETs succeeded.
- Sync [call]: run after DeviceSync for each connection, inside its own try/catch; failure stores
  `license_error` and `license_synced_at` on the connection row (new columns) and leaves the old rows.
  The panel shows "licence data failed to load" plus the age of the last good data.
- Type labels [call]: SUB-MAN Wi-Fi AP, SUB-VNA Marvis AP, SUB-EX12/EX24 Switch 12/24 port, SUB-SVNA Marvis
  switch; unknown types shown with the raw code.
- Rights [call]: same read right as the Connection page; no new right.
- Entity scope: per-site rows follow the site's mapped entity like devices do.
- Install: new tables and columns created with tableExists/fieldExists guards (upgrade-safe); uninstall drops them.
- Version [call]: 0.3.0-rc1 (schema change). Suite rules apply: every version starts as rc, rule 11 (POST only
  ids + CSRF; this panel is read-only so no new POST), rule 17 row check, lib/pgnsuite files untouched.
- Tests: Parsers and LicenseReport unit tests with the probe shapes as fixtures (sanitised, no ids), install
  guard test, a test that a failing licence GET leaves the device sync result intact.
- Staging 2 verification: one sync run through the kernel-boot script, compare panel numbers with the probe
  (MAN 395/325, VNA 121/0, ...), snapshot and restore the DB as before. Staging writes only with the user's
  approval in that session.

## Left to the builder
Exact column types, panel layout details, Indonesian/English strings (GLPI locale files as for other panels).

## Open question for the user
Is 90 / 30 days the right warning window? (Default kept if no answer.)
