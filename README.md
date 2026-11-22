# Juniper Mist for GLPI (`mist`)

Brings the access points, switches and gateways of one or more Juniper Mist organisations into GLPI.
The plugin reads Mist through its REST API, keeps a local list of devices, maps each Mist site to a
GLPI entity and location, and links every device to a GLPI asset, creating the asset when you ask
it to. It also shows the Mist licences in use and owned.

GLPI 11.0 · PHP 8.2+ · GPL-3.0-or-later · Author: Teguh DHAMAR

## What it does

- **Device sync.** An automatic action reads the devices of each active Mist connection and stores
  them in GLPI (name, model, serial, MAC, IP, firmware, status, site, last seen).
- **Site mapping.** Each Mist site is mapped, in the connection form, to a GLPI entity (the root
  entity included) and a location. Devices of a site that is not mapped stay "site unmapped" and
  are never linked or created.
- **Asset linking.** A device is matched to an existing GLPI asset by serial number or MAC address.
  A name or IP address already used by another asset puts the device in **Review** instead of
  guessing. From the Devices page you can:
  - **Pin** a device to a chosen asset;
  - **Create new asset**: a new asset of the type set for that device type, in the site's entity,
    with the Mist device name;
  - **Move to a different asset type** when a device was linked to the wrong type (the model and
    other fields are carried over, and the old asset can be sent to the trash).
- **Asset types.** Access points, switches and gateways each map to a GLPI asset type (a custom
  asset such as a Wireless access point, or Network equipment). When no type is set for access
  points, the default Wireless custom asset type is used.
- **Licences.** After each sync, the plugin reads the licences and their usage. The Licences page
  and a tab on the connection show, per licence type, the licences in use and owned, the gap and
  the next expiry, with warnings at 90 and 30 days, and the usage of each site.
- **On the asset.** A "Juniper Mist" section on the shared **ICT Tools** tab of a linked asset
  shows the device's state, site and review reason.
- **Dashboard.** Two cards: licence types with a problem, and days to the next licence expiry.

## What it does not do

- It never changes anything in Mist: every call is a read.
- It does not create assets on its own for devices in Review or on unmapped sites.
- It does not import gateways when no asset type is set for them.

## Requirements

- GLPI 11.0 and PHP 8.2 or later with the `curl` extension.
- A Mist API token with read access to the organisation.
- For access points, a custom asset definition for wireless access points is recommended.
- The GLPI server must reach the Mist API of your region over HTTPS. The plugin uses GLPI's own
  proxy settings (**Setup > General > System**) when they are set.

## Install and upgrade

1. Download `mistvX.Y.Z.zip` from the release and check its SHA-256.
2. Extract it into GLPI's `plugins/` folder, so that `plugins/mist/setup.php` exists.
3. In GLPI, go to **Setup > Plugins**, then install and enable **Juniper Mist**
   (or `php bin/console glpi:plugin:install mist` and `php bin/console glpi:plugin:activate mist`).
4. Log out and in again, so the menu shows the new entries.

An upgrade is the same: replace the folder, then run the install again. Your data is kept; new
tables and columns are added by the installer.

## Configure

1. **Setup > ICT Tools > Juniper Mist**: choose the GLPI asset type for access points, switches and
   gateways, the sync interval and which fields the sync may update on linked assets.
2. **Mist connections**: add a connection with the API host of your Mist region, the organisation id
   and the API token. The token is stored encrypted and never shown again. Use **Test connection**.
3. On the connection, open **Mist site → GLPI entity and location** and map every site you want to
   import. The root entity is offered only when the connection itself belongs to the root entity.
4. Run the automatic action once (or wait for it), then open **Juniper Mist > Devices**.

## Rights

| Right | Gives |
|---|---|
| Mist configuration (`plugin_mist_config`) | connections, site mapping, settings, asset actions on devices |
| Mist monitoring (`plugin_mist_monitoring`) | read the Devices and Licences pages and the asset section |

Users only see devices, sites and licence rows of the entities they can access.

## Automatic actions

| Action | What it does |
|---|---|
| `DeviceSync` | reads devices and licences of every active connection, then links devices to assets |

## Data it stores

`glpi_plugin_mist_connections`, `glpi_plugin_mist_sites`, `glpi_plugin_mist_devices`,
`glpi_plugin_mist_licenses`, `glpi_plugin_mist_license_usage`. Uninstall removes them, with the
plugin's rights, automatic action and settings. Assets created by the plugin stay in GLPI.

## Security

- The API token is stored with GLPI's secured configuration, sent once by POST and never shown again.
- Every form uses GLPI's CSRF token; every page checks the rights above and the user's entities.
- Calls to Mist run only from the automatic action or an explicit button, with a timeout. A failed
  call is shown on the connection and logged in `files/_log/mist.log`.

## Development

- Offline tests: `php tests/run_all.php`
- Release check (builds and verifies the zip): `python tools/release_check.py`
- Rules for contributors: [CHARTER.md](CHARTER.md) and [AGENTS.md](AGENTS.md).
- Changes: [CHANGELOG.md](CHANGELOG.md).

## Licence

GPL-3.0-or-later. See [LICENSE](LICENSE) and [NOTICE](NOTICE). To cite this plugin, see
[CITATION.cff](CITATION.cff).
