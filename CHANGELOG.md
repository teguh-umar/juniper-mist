# Changelog

## 0.3.1-rc1

- Licences panel: the time of the licence data is shown in your date format together with how old it is, and a
  note appears when the last device sync failed (the licence read comes after it, so the data was not refreshed).
  A licence type this plugin does not know is shown once, by its Mist code. The per-site table shows an entity name
  only for entities you can access ("not shown" for the others).
- Licence read: an organisation that answers an empty object (`{}`) is treated as having nothing to report, not as an
  error. The stored licence data is replaced only when every write succeeded, so a failed write can no longer leave a
  partial set.

## 0.3.0

- Menu: new "Licences" entry under Juniper Mist (also a third tab in the mist page navigation). It shows the same
  tables as the Licences tab of a connection, one section per Mist connection you can see (your entities only).
  It needs the Mist monitoring right (read), like Devices. Log out and in once to see the new menu entry.
- Dashboard: two cards in the group "Juniper Mist", each a big number that opens the Licences page. "Licence types with
  a problem" counts the types that are short, fully expired or expire within 30 days (green at 0, red otherwise).
  "Days to next licence expiry" shows the days to the nearest expiry of an active subscription (green above 90 days,
  yellow up to 90, red at 30 or less). A card is grey, with a tooltip, when there is no licence data yet or no
  subscription with an end date, and shows 0 grey without a link when you lack the monitoring right. The tooltip gives
  the date of the licence data. The cards use their own widget type ("Big number (Juniper Mist status colour)"),
  so the colour always follows the data and not the background colour chosen in the dashboard editor. Connections that
  are not active are left out of the cards. Licence data refreshes with the device sync, so "in use" can be as old as one sync
  interval; the days to expiry are always computed from the stored end dates.
- Connection page: new read-only "Licences" panel. It shows, per licence type (Wi-Fi AP, Marvis AP,
  switch 12/24-port, Marvis switch), the licences in use, the licences owned (active subscriptions
  only), the gap and the next expiry. A row turns yellow when the next expiry is within 90 days and
  red within 30 days, when more licences are in use than owned, or when every subscription of a
  type has expired; the reason is also written in words. Below it: the devices Mist reports against
  the licences in use (access points, switches), the active and the expired subscriptions with
  their days left, and the licence usage of each Mist site with its mapped entity.
- Connection page: the site map and the Licences panel are now two tabs under the connection form ("Mist site → GLPI entity and location" opens first, then "Licences"), so a long site list no longer pushes the licences out of sight.
- Sync: after the device sync, the plugin makes two more read-only calls to Mist
  (`/licenses` and `/licenses/usages`) and replaces the stored licence data of that connection in
  one transaction, only when both calls succeeded. A licence failure never changes the device sync:
  it is shown on the panel ("Licence data failed to load", with the age of the data still shown)
  and logged in files/_log/mist.log. The Mist API token needs no new permission beyond the read
  access it already has to the organisation.
- Upgrade: two new tables (`glpi_plugin_mist_licenses`, `glpi_plugin_mist_license_usage`) and two
  new columns on `glpi_plugin_mist_connections` (`license_synced_at`, `license_error`). Nothing
  existing is changed. Purging a connection also deletes its licence rows; uninstall drops the tables.

## 0.2.4

- Devices page: new "Create new asset" button for a device that has no GLPI asset yet (for
  example one parked in Review because its name/IP is already used, or its serial/MAC was
  ambiguous). It creates a new asset of the type mapped for that device type, in the site's
  entity, keeps the Mist device name, and links it (source "created"). It refuses when the
  serial or MAC matches an existing asset (pin that one instead), when the site is not mapped, or
  when you lack access to the site's entity. A name/IP clash is deliberately not a blocker. While
  the device's Mist site is not mapped the button is not shown; a hint to map the site in Setup
  is shown instead.
- Setup: a Mist site can now be mapped to the root entity. "Not mapped" is its own choice in the
  Entity dropdown (previously entity 0 meant "not mapped", so root could never be chosen). Devices
  of a site mapped to root get their assets, and their device row, in the root entity. Root is
  offered only when the connection is owned by the root entity (the connection's scope), and only
  to users with access to it.
- Asset type for Access Points: when no type is set in Setup (the install could not find the
  Wireless custom asset at that time), the sync and the Devices page now use the default Wireless
  asset type instead of treating the Access Point as having no type. The value is worked out at
  run time and never saved, so a type chosen in Setup always wins. Gateways and switches are
  unchanged: an empty gateway type still means "not imported".
- Upgrade: `glpi_plugin_mist_sites` gains an `is_mapped` flag; sites already mapped to an entity
  keep their mapping, sites with no entity stay unmapped.

## 0.2.3

- Devices page: "Also trash the old asset" on "Move to a different asset type" is now checked by
  default, to avoid leaving a duplicate asset behind by default. Untick it to keep the old asset
  untouched, same as before.
- Sync: a device matched by serial or MAC to an existing GLPI asset of a different type than
  currently configured (for example an Access Point's serial matches an old Network Devices
  entry, but Access Point is now mapped to Wireless) is still linked as before - never silently
  refused, and never auto-moved either - but is now flagged with a new review reason,
  "Linked asset is a different GLPI type than configured", visible on the Devices list (filter by
  Review reason) and kept across later syncs, so it can be found and fixed with "Move to a
  different asset type". A manual pin is never flagged, whatever its type.
- Asset form, "Juniper Mist" tab: now also shows the device's State, and its Review reason when
  there is one - previously only Notes in Mist was shown there.

## 0.2.2

- Devices page: "Move to a different asset type" now also carries over the old asset's Model
  picture (front/rear) to the new asset's Model, when the new Model has none yet. The old
  Model's picture is left untouched - the picture is physically copied to a new file, never
  shared between the two Models.
- Asset form: a new "Juniper Mist" section on the shared "ICT Tools" tab, for any asset linked
  to a Mist device - shows "Notes in Mist" (read-only) with a link to the device's full page in
  the plugin. Visible only to a user who can already read that device's row.

## 0.2.1

- Devices page: "Move to a different asset type". For a device already linked to the wrong GLPI
  asset type (for example an Access Point that was created as Network Devices before the
  category map was corrected), create a new asset of the right type with the device's known
  Mist fields, and relink the device to it. The previous asset is kept by default - delete or
  trash it yourself any time if you no longer need it - or tick "Also trash the old asset" to
  have the plugin trash it (GLPI's own reversible trash, never a permanent purge) right after
  the move succeeds.
- Devices page: a new "GLPI asset type" column and filter, to find devices linked to the wrong
  asset type after a category map correction (for example filter Type = Access Point and GLPI
  asset type = Network Devices).
- Setup, connection page: a "Needs cleanup" list - any device moved to a new asset type whose
  old asset is still around (not trashed) is listed here, with a link to that old asset, so none
  get forgotten. The list updates itself: once the old asset is trashed, by any means, the
  device drops off the list automatically.
- Schema change: two new columns on the device tracking table, added automatically by the
  normal plugin upgrade.

## 0.2.0

- Devices page: a dedicated "Mist connections" list page, and the connection form's breadcrumb
  now correctly says "Mist connections" instead of "Mist devices".
- Setup: a Mist site that is genuinely not mapped is now clearly labelled "Not mapped" above the
  entity picker, instead of silently looking assigned to "Root Entity" (a GLPI display quirk:
  entity id 0 is a real row named "Root Entity", unlike other dropdowns where 0 means "none").
  The underlying data was never affected - only the display.
- Devices page: "Move to a different asset type". For a device already linked to the wrong GLPI
  asset type (for example an Access Point that was created as Network Devices before the
  category map was corrected), create a new asset of the right type with the device's known
  Mist fields, and relink the device to it. The previous asset is never deleted or trashed -
  that stays a manual decision.
- Devices page: a new "GLPI asset type" column and filter, to find devices linked to the wrong
  asset type after a category map correction (for example filter Type = Access Point and GLPI
  asset type = Network Devices).

## 0.1.0

- First release: Juniper Mist (cloud) -> GLPI 11 asset import, built for a shared instance
  across a company's subsidiaries.
- Each Mist organisation is a **connection** record owned by one GLPI entity (name,
  host/region, encrypted API token, active flag). The instance ships with one connection; a
  subsidiary with its own Mist organisation can get its own.
- CLI cron `DeviceSync` runs per connection (every 14 days, adjustable from the connection's own
  page via "Schedule sync now"); one connection failing never stops another. It reads Mist
  sites, inventory and device stats (GET only) and creates/updates GLPI assets: Access Point ->
  Wireless, Switch -> Network Devices, Firewall/gateway -> Security.
- Each Mist site is mapped, on the connection's own page, to a GLPI entity within that
  connection's scope (the connection's own entity or one of its descendants) and, optionally, a
  Location. Devices of an unmapped site import nothing and are stamped with the connection's own
  entity; a mapped site's devices are stamped with the mapped entity.
- Existing assets are recognised by serial, then MAC; ambiguous matches, assets owned by another
  inventory source, and assets outside the connection's entities go to "Needs review" and are
  never written.
- An existing manual asset is adopted: Mist fills only empty fields, differing fields are locked
  and shown; "Use Mist values" applies them.
- Per-field update choice in Setup (instance-wide, needs core Super-Admin to save); human edits
  are protected by GLPI's own locked fields.
- Devices page (shared ICT Tools menu, entry "Juniper Mist") lists only the devices of the
  viewer's entities, with pin/unpin, Use Mist values, Retry; CSV export via GLPI search.
- The API token is never shown back in a form, never logged, and encrypted at rest.
- Mist unreachable: nothing changes for that connection; its own page shows the last successful
  sync and a stale warning.
- Not in this release: Monitoring section, alarms (Plan 2), tickets (later spec), moving a
  connection or a device row to another entity.
