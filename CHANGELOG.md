# Changelog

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
