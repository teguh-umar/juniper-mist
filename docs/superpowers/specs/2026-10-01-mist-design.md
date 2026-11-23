---
date: 2026-10-07
tags: [glpi, juniper-mist, pgn-glpi-suite, design]
status: approved
---

# Plugin `mist` — Spesifikasi Desain v1

Integrasi Juniper Mist (cloud controller) ↔ GLPI 11 (PROD-GLPI-VM, core 11.0.5) sebagai plugin
ke-8 GLPI plugin suite. Hub koordinasi: `…/Documents/GLPI plugin suite/_pgn-glpi-suite.md`
(check-in dan klaim namespace: §7 2026-10-01 `juniper-mist-3f`).

Dokumen ini hasil sesi brainstorming 2026-10-01 s.d. 2026-10-03 dengan user. Semua keputusan
di §2 berasal dari user atau dari orchestrator suite dan disetujui user. Pola teknisnya
mengikuti plugin `opmanager` (`…/Documents/OPmanager GLPI Plugin`, spec
`docs/superpowers/specs/2026-09-29-opmanager-design.md`), dan kodenya boleh dipakai ulang.

> **Revisi 2026-10-06 (disetujui user; dikerjakan di plan 1b, 2026-10-07): pemisahan data per entity.** Keputusan user
> 2026-10-04 dan 2026-10-06 (D23–D29) mengubah koneksi, model data, halaman Devices, Setup, dan
> menu. Kode Plan 1 (task 1–14, branch `feat/plan1-foundation`, belum di-tag) dibuat sebelum
> revisi ini dan dikerjakan ulang sebelum `0.1.0` (§14 "Pengerjaan ulang"). Bagian yang berubah
> ditandai **(rev. 2026-10-06)**.

## 1. Tujuan & ruang lingkup

**Masuk v1 (dua rilis):**

- **Plan 1 → v0.1.0:**
  - fondasi plugin;
  - klien API Mist;
  - Setup (koneksi, pemetaan itemtype, pemetaan site, field yang boleh ditulis);
  - `DeviceSync`, yang **membuat dan memperbarui aset GLPI** dari perangkat Mist;
  - halaman Devices;
  - **(rev. 2026-10-06)** koneksi Mist sebagai record milik entity, dan data plugin dipisah per
    entity (D23–D29).
- **Plan 2 → v0.2.0:**
  - sub-tab **Monitoring** di tab bersama ICT Tools;
  - `StatusSync`: status perangkat + polling alarm tiap 60 menit, dipercepat ke 10 menit selama
    ada alarm nyata (hanya untuk monitoring; §7b);
  - jumlah klien dan SSID.

**Tidak masuk v1:**

- Tiket dari alarm Mist (di-assign ke teknisi dan vendor, pola opmanager) dan webhook Mist.
  Keduanya masuk spec terpisah. Pencegahan tiket ganda dengan opmanager dirancang bersama sesi
  opmanager (§12).
- Panggilan API Mist yang menulis (ack alarm, ubah konfigurasi). Klien v1 hanya boleh `GET`.
- Feed Finding ke riskregister. Mist sebagai ketergantungan vendor dicatat user sendiri sebagai
  Risk di riskregister (§11).
- Mengubah definisi custom asset (kapabilitas). Itu tugas admin, plugin hanya membacanya.
- **(rev. 2026-10-06)** Transfer baris plugin antar entity (aturan entity suite butir 14) dan
  penanganan aset tertaut yang ditransfer (butir 15). Keduanya masuk versi MAJOR berikutnya,
  sesuai keputusan suite.

**Perbedaan sengaja dengan opmanager:** opmanager hanya mencocokkan (D2/D15 di sana). `mist`
**menulis aset**, karena perangkat yang dikelola cloud Mist (AP) tidak punya agen GLPI dan
tidak ada sumber lain untuk datanya. `mist` adalah plugin suite pertama yang menulis aset core.

## 2. Log keputusan

| # | Keputusan | Sumber, tanggal |
|---|---|---|
| D1 | Key plugin `mist`; namespace diklaim di hub §2 | user, 2026-10-01 |
| D2 | Pendekatan A: plugin mandiri berpola opmanager (bukan Native Inventory, bukan skrip eksternal yang memanggil API GLPI) | user, 2026-10-01 |
| D3 | v1 = inventaris + monitoring. Alarm hanya untuk monitoring; tiket menyusul | user, 2026-10-01 |
| D4 | Plugin **membuat** aset untuk perangkat Mist yang belum ada, dan **memperbarui** aset | user, 2026-10-01 |
| D5 | Field yang boleh ditulis Mist dipilih **per field di Setup** | user, 2026-10-01 |
| D6 | Pengenalan aset yang sudah ada: **serial → MAC → review**; nama/IP tidak pernah dipakai untuk mencocokkan | user, 2026-10-01 |
| D7 | Aset Mist mengikuti **kategori aset GLPI**: **Access Point → Wireless** (custom asset); **Switch → Network Devices** (`NetworkEquipment`); **Firewall** (gateway Mist SRX/SSR) **→ Security** (custom asset). Ini default di Setup, dan tetap bisa diubah per jenis | user, 2026-10-01, ditegaskan 2026-10-03 |
| D8 | Site Mist → entity + Location GLPI lewat tabel pemetaan di Setup | user, 2026-10-01 |
| D9 | Site yang belum dipetakan **tidak diimpor**; perangkatnya hanya tampil di halaman Devices | user, 2026-10-01 (orchestrator guardrail 6) |
| D10 | Isi Monitoring: status, uptime, firmware, last seen, alarm terbaru, jumlah klien, SSID, tautan portal Mist | user, 2026-10-01 |
| D11 | Alarm masuk lewat polling API di v1; webhook menyusul bersama tiket | user, 2026-10-01 |
| D12 | Guardrail orchestrator 1–8 diterima (§7 hub 2026-10-01 "mist: AssetTab order 70 allocated; guardrails for the first plugin that writes core assets"); ringkasannya di §6 | orchestrator + user, 2026-10-01 |
| D13 | Penautan pertama ke aset yang **bukan** buatan Mist (adopsi) hanya **mengisi field kosong**. Nilai yang berbeda menjadi sinyal di halaman Devices dengan tombol "Pakai nilai Mist" | user, 2026-10-01 |
| D14 | Halaman Devices memakai daftar bawaan GLPI (search, filter, export) | user, 2026-10-01 |
| D15 | AssetTab section `mist-monitoring`, order **70** (band 70–79) | orchestrator, 2026-10-01 |
| D16 | Mist adalah cloud SaaS asing (ketergantungan vendor). Plugin harus tetap berfungsi dengan data terakhir saat cloud tidak terjangkau | orchestrator review kedaulatan IT, 2026-10-02 |
| D17 | PROD-GLPI-VM **belum bisa** menjangkau cloud Mist. User memilih **meminta akses keluar** dari VM ke `api.ac2.mist.com:443` (langsung atau lewat proxy) dan **mempertahankan desain tarik**; tidak ada collector | user, 2026-10-03 |
| D18 | Klien memakai **pengaturan proxy bawaan GLPI** (Setup → General → Proxy), bukan setting proxy sendiri | desain, 2026-10-03 |
| D19 | Klien v1 hanya mengirim `GET`. Token yang dipakai saat ini punya `write` di level site; untuk produksi disarankan token read-only | desain + temuan probe, 2026-10-03 |
| D20 | **Sinkron aset tiap 14 hari.** Setup punya tombol "Jadwalkan sinkron sekarang" yang hanya memajukan jadwal cron CLI, tidak menjalankan sinkron dari browser | user, 2026-10-03 |
| D21 | **Cek alarm + status perangkat tiap 60 menit.** Selama ada **alarm nyata** yang aktif, cek dipercepat **tiap 10 menit**, lalu kembali ke 60 menit setelah semuanya clear | user, 2026-10-03 |
| D22 | Alarm offline untuk perangkat **sengaja offline** (rusak, dikembalikan untuk replace, dst.) **bukan alarm nyata**. Tetap disimpan dan ditampilkan, tetapi tidak mempercepat cek dan kelak tidak menjadi tiket. Sengaja offline = notes perangkat di Mist berisi kata kunci dari Setup **ATAU** Status aset GLPI termasuk daftar di Setup. Salah satu cukup; notes Mist dibaca lebih dulu dan menjadi alasan yang ditampilkan | user, 2026-10-03 |
| D23 | Satu instance GLPI per perusahaan; di dalam satu instance, entity = anak perusahaan satu grup, dan **data dipisah antar entity**. Plugin mengikuti aturan entity suite (hub §4 "SUITE ENTITY RULE" butir 1–18) | user lewat orchestrator, 2026-10-04 |
| D24 | **Koneksi Mist adalah record milik satu entity** (host, organisasi, token terenkripsi), bukan config instance. Sinkron berjalan per koneksi | user lewat orchestrator, 2026-10-04 |
| D25 | **Awalnya satu koneksi dipakai bersama** (organisasi ORG-A, 50 site) untuk semua anak perusahaan. **Opsional:** anak perusahaan yang punya organisasi Mist sendiri mendapat koneksi sendiri | user, 2026-10-06 |
| D26 | Pemetaan site (D8) tetap, dan menjadi **pemisah antar anak perusahaan** pada koneksi bersama. Satu site → satu entity; tujuan pemetaan hanya entity pemilik koneksi atau entity di bawahnya | user, 2026-10-06 (opsi (a)) |
| D27 | Setiap baris perangkat **diberi entity saat sinkron**: entity hasil pemetaan site, atau **entity pemilik koneksi** kalau site belum dipetakan (bukan root). D9 tetap: site yang belum dipetakan tidak diimpor menjadi aset | user lewat orchestrator, 2026-10-04 |
| D28 | Aksi di halaman Devices memeriksa **baris dan aset tujuan**, bukan hanya hak profil | aturan entity suite butir 8 dan 17, 2026-10-04 |
| D29 | Menu memakai **sektor bersama ICT Tools** (`Menu::register('mist')`, order 70) dengan file bersama Menu r2, ConfigTab r4, AssetTab r2; `author` = `ICT`. Order section ConfigTab 80 dan AssetTab 70 tidak berubah | user lewat orchestrator, 2026-10-03/04 |

## 3. Fakta Mist terverifikasi (probe read-only, 2026-10-03)

Probe dijalankan dari laptop user (VM belum punya akses keluar), dengan token org.

- **Host API `https://api.ac2.mist.com/api/v1`**, portal `https://manage.ac2.mist.com`.
  Header: `Authorization: Token <token>`.
- `/self` → `{name, privileges[]}` (bentuk token org). Org **ORG-A**. Privilege: `org` =
  **read**, `orgsites` = **write** (semua site).
- **50 site** (`/orgs/{org}/sites`): `id`, `name`, `timezone`, `latlng`, `country_code`,
  `address` (49 dari 50).
- **531 perangkat** (`/orgs/{org}/inventory`): **395 AP** (semua AP43) dan **136 switch**
  (EX4000-8P, EX4000-12P, EX4100-24P, EX4400-24X). **Tidak ada gateway.** Semua perangkat
  sudah punya `site_id`.
- **Serial dan MAC ada di 100% perangkat, tanpa duplikat.** `name` ada di 530 perangkat.
  Field inventory: `id` (UUID), `mac`, `serial`, `model`, `type`, `name`, `hostname`,
  `site_id`, `connected`, `version`, `hw_rev`, `sku`, `chassis_*`.
- Stats (`/orgs/{org}/stats/devices?type=all`): `ip`, `version`, `uptime`, `last_seen`,
  `status` (`connected` / `disconnected`), `model`, `serial`, `mac`, `site_id`. Saat probe:
  518 connected, 13 disconnected.
- **`num_clients` tidak ada di stats org.** Jumlah klien perlu endpoint lain (§13, Plan 2).
- **`notes`** ada di stats (bukan di inventory). Saat probe, 37 perangkat punya notes, **semuanya
  deskripsi lokasi** (misalnya "AP27 - Gedung A, Lt. 2 - …"). Belum ada notes berisi tanda rusak/RMA.
  13 perangkat yang disconnected semuanya tanpa notes.
- **Jenis alarm 24 jam terakhir** (429 alarm): `device_restarted` 127, `sw_ip_conflict` 72,
  `sw_bad_optics` 48, `switch_down` 45, `switch_offline` 43 (group `marvis`), `switch_reconnected` 41,
  `device_down` 22, `device_reconnected` 22, `switch_restarted` 6, `ap_offline` 2, `rogue_ap` 1.
- Paging: `limit` + `page`, header `X-Page-Total`, `X-Page-Limit`, `X-Page-Page`.
- Alarm (`/orgs/{org}/alarms/search`): `{results, next, total, start, end, limit}`. Field:
  `id`, `type`, `group`, `severity`, `count`, `aps`, `hostnames`, `reasons`, `site_id`,
  `timestamp`, `last_seen`. Saat probe ada 419 alarm.
- **Error:**
  - token salah → `401` dengan JSON `{"detail":"Invalid token."}`;
  - path salah → `404` berupa **halaman HTML**.

  Karena itu klien wajib menangani respons yang bukan JSON (aturan hub §4: status HTTP saja
  tidak cukup, isi respons juga harus dicek).

## 4. Arsitektur

```
Mist Cloud API (api.ac2.mist.com, GET saja; lewat proxy GLPI bila diatur)
        ▲
        │ Mist\Client (ext-curl)
        │
Cron DeviceSync (CLI, tiap 14 hari, D20)          Cron StatusSync (CLI, Plan 2, D21/D22)
   untuk SETIAP koneksi aktif (glpi_plugin_mist_connections, D24):
   1. sites      → glpi_plugin_mist_sites
   2. inventory + stats → glpi_plugin_mist_devices (salinan lokal, entity dicap; D27)
   3. Matching\Resolver  → keputusan per perangkat (fungsi murni)
   4. Assets\AssetWriter → add/update aset GLPI (is_dynamic=1, sumber "Juniper Mist")
        │
        ├──▶ Halaman Devices (menu bersama ICT Tools, entri `mist`, order 70; D29)
        └──▶ Sub-tab Monitoring `mist-monitoring` (Plan 2, order 70)
```

**(rev. 2026-10-06)** Sinkron berjalan per koneksi. Koneksi yang gagal tidak menghentikan
koneksi lain; datanya sendiri tidak berubah (§7, §10).

| Komponen | Tugas |
|---|---|
| `Mist\Client` | Semua HTTP ke Mist lewat ext-curl (bukan Guzzle: Guzzle 6 milik telegrambot merusak Guzzle 7 GLPI, hub §7 2026-10-01). Token didekripsi saat dipakai. Proxy dari config core GLPI. Paging. Penanganan 401/403/404/429/5xx, respons non-JSON, dan objek error. **Hanya punya method `get()`.** |
| `Mist\SiteParser`, `InventoryParser`, `StatsParser` | JSON → baris lokal. Bentuk tak terduga = gagal, tidak pernah dibaca sebagai "0 perangkat". |
| `Sync\DeviceSync` | Urutan sinkron (§7). Mengganti data lokal hanya setelah semua data lengkap. |
| `Matching\Resolver` | Aturan §6.3 sebagai fungsi murni, diuji tanpa `$DB`. |
| `Sync\StatusSync` (Plan 2) | Jadwal adaptif 60/10 menit; status perangkat + alarm (§7b). Tidak menulis aset. |
| `Alarms\AlarmClassifier` (Plan 2) | `info` / `suppressed` / `real` sebagai fungsi murni (§7b). |
| `Matching\DbAssetLookup` | Pencarian serial/MAC/nama/IP di DB GLPI untuk Resolver. |
| `Assets\AssetWriter` | Satu-satunya penulis aset, lewat `CommonDBTM::add()/update()` dan relasi core (NetworkPort, IPAddress, Item_DeviceFirmware). Tidak pernah SQL langsung ke tabel core. |
| `Assets\FieldCatalog` | Satu definisi field yang bisa ditulis Mist (§6.1), dibaca Setup, Writer, dan uji (aturan hub §4: satu enum, satu definisi). |
| `Assets\Capabilities` | Cek saat runtime apakah itemtype tujuan mendukung NetworkPort / Devices (custom asset). |
| `Device` (CommonDBTM) | Itemtype halaman Devices: search options, form, dan aksi. **(rev.)** Punya `entities_id` sendiri, sehingga core membatasi daftarnya per entity (§9.1). |
| `Connection` (CommonDBTM) **(rev.)** | Record koneksi milik satu entity: host, organisasi, token terenkripsi, status sinkron terakhir (§5). |
| `Config`, `SuiteConfig` | Setup di tab ICT Tools. **(rev.)** `Config` hanya menyimpan pengaturan seluruh instance (itemtype, field, jadwal); data koneksi pindah ke `Connection`. |
| `Profile`, `RightDefinition`, `RightSeeder`, `Cron`, `SelfCheck` | Pola opmanager. |
| `lib/pgnsuite/Menu.php` r1 **(rev.)** | Sektor sidebar bersama ICT Tools (D29). Kelas `Menu` milik plugin dan hook `menu_toadd` sektor `mist` dihapus. |

Saat instalasi, plugin membuat satu baris **AutoUpdateSystem "Juniper Mist"** (dropdown core)
kalau belum ada, dan menyimpan id-nya di config. Baris ini tidak dihapus saat uninstall,
karena aset bisa masih merujuknya.

## 5. Model data

Aturan suite: kunci GLPI `INT UNSIGNED`; ID eksternal sebagai `VARCHAR *_key`; tanggal
`TIMESTAMP`; setiap tabel punya `id`, `date_creation`, `date_mod`.

**`glpi_plugin_mist_connections` (rev. 2026-10-06; D24, D25)**

| Kolom | Tipe | Catatan |
|---|---|---|
| `name` | VARCHAR(255) | Nama koneksi, mis. "ORG-A (bersama)" |
| `entities_id` | INT UNSIGNED | **Entity pemilik koneksi.** Tanpa `is_recursive` (aturan entity butir 13: tidak ada berbagi ke bawah secara otomatis) |
| `mist_host` | VARCHAR(64) | Host region; default `api.ac2.mist.com` |
| `api_token` | TEXT | Terenkripsi `GLPIKey`, didaftarkan di `$PLUGIN_HOOKS['secured_fields']`. Tidak pernah ditampilkan ulang di form |
| `org_key` | VARCHAR(64) NULL | NULL sampai "Tes koneksi" berhasil (dua koneksi yang belum diuji tidak bentrok di UNIQUE) |
| `org_name`, `token_roles` | VARCHAR(255) | Dari "Tes koneksi" |
| `is_active` | TINYINT | Koneksi nonaktif dilewati sinkron; datanya tetap |
| `last_sync_at`, `last_sync_status`, `last_sync_counts` | TIMESTAMP NULL / VARCHAR / TEXT | Diisi DeviceSync, per koneksi |

- UNIQUE (`mist_host`, `org_key`) untuk `org_key` yang terisi: satu organisasi Mist hanya boleh
  punya satu koneksi, supaya satu perangkat tidak pernah masuk dua kali.
- `secured_fields` hanya membuat kolom ikut `glpi:security:changekey`. Enkripsi saat simpan
  dilakukan kelas `Connection` sendiri (`prepareInputForAdd/Update`), dan dekripsi hanya saat
  klien dipakai (core 11.0.5 `src/GLPIKey.php:285-293`).
- **Keadaan awal (D25):** satu koneksi, organisasi ORG-A, dimiliki entity yang dipilih user
  saat membuatnya (§13 butir 8).

**`glpi_plugin_mist_sites`**

| Kolom | Tipe | Catatan |
|---|---|---|
| `plugin_mist_connections_id` | INT UNSIGNED | **(rev.)** Koneksi asal site |
| `site_key` | VARCHAR(64) | `id` site Mist. **(rev.)** UNIQUE bersama `plugin_mist_connections_id` |
| `name` | VARCHAR(255) | |
| `address` | TEXT | |
| `timezone` | VARCHAR(64) | |
| `entities_id` | INT UNSIGNED | Pemetaan Setup; **0 = belum dipetakan** (D9) |
| `locations_id` | INT UNSIGNED | Pemetaan Setup; 0 = tanpa lokasi |
| `is_missing` | TINYINT | Site tidak ada lagi di Mist |
| `last_seen` | TIMESTAMP NULL | |

Entity root (id 0) tidak bisa dipilih sebagai tujuan pemetaan. Dengan begitu nilai 0 selalu
berarti "belum dipetakan", tidak ambigu.

**(rev. 2026-10-06; D26)** `entities_id` di tabel ini adalah **tujuan pemetaan**, bukan
kepemilikan baris, jadi tabel ini sengaja tanpa `is_recursive`. Tujuan yang sah hanya entity
pemilik koneksi atau entity di bawahnya. Baris site sendiri hanya terlihat di Setup koneksinya.

**`glpi_plugin_mist_devices`**

| Kolom | Tipe | Catatan |
|---|---|---|
| `plugin_mist_connections_id` | INT UNSIGNED | **(rev.)** Koneksi asal perangkat |
| `entities_id` | INT UNSIGNED | **(rev.; D27)** Dicap saat sinkron: entity pemetaan site, atau entity pemilik koneksi kalau site belum dipetakan. Tanpa `is_recursive` |
| `device_key` | VARCHAR(64) | `id` perangkat Mist (UUID). **(rev.)** UNIQUE bersama `plugin_mist_connections_id` |
| `mac` | VARCHAR(17) | Dinormalisasi: 12 hex huruf kecil tanpa pemisah |
| `serial` | VARCHAR(255) | |
| `name`, `hostname`, `model`, `sku` | VARCHAR(255) | |
| `device_type` | VARCHAR(16) | `ap` / `switch` / `gateway` |
| `site_key` | VARCHAR(64) | |
| `ip_address` | VARCHAR(45) | Dari stats |
| `firmware` | VARCHAR(64) | `version` |
| `status` | VARCHAR(16) | `connected` / `disconnected` |
| `uptime_seconds` | INT UNSIGNED NULL | |
| `mist_last_seen` | TIMESTAMP NULL | Dari stats; nilai di luar jangkauan TIMESTAMP → NULL (hub §4 2e) |
| `notes` | TEXT | `notes` perangkat dari stats Mist (dipakai untuk D22) |
| `status_synced_at` | TIMESTAMP NULL | Terakhir status/IP/firmware/uptime diperbarui (DeviceSync atau StatusSync) |
| `itemtype` | VARCHAR(255) | Aset GLPI pasangan |
| `items_id` | INT UNSIGNED | 0 = belum ada |
| `match_state` | VARCHAR(16) | `linked` / `review` / `site_unmapped` / `pending` / `trashed` |
| `match_source` | VARCHAR(16) | `created` / `serial` / `mac` / `manual` |
| `review_reason` | VARCHAR(32) | `serial_multi` / `mac_multi` / `other_source` / `name_ip_conflict` / `itemtype_unset` / **(rev.)** `other_entity` |
| `is_adopted` | TINYINT | Aset sudah ada sebelum Mist (D13) |
| `adoption_diff` | TEXT | JSON field → {glpi, mist} untuk sinyal adopsi |
| `signals` | TEXT | JSON perbedaan Mist vs GLPI (IP, firmware, nama, site berubah) |
| `is_manual` | TINYINT | Pin manual, selalu menang |
| `is_missing` | TINYINT | Tidak ada di pengambilan inventory lengkap terakhir |
| `missing_since` | TIMESTAMP NULL | |
| `last_error` | TEXT | Error add/update terakhir (state `pending`) |
| `last_sync` | TIMESTAMP NULL | |

Semua nilai `match_state` dan `review_reason` didefinisikan sebagai konstanta di satu kelas,
yang dibaca Resolver, search options, filter, dan uji.

**Config context `plugin:mist`** — pengaturan seluruh instance (aturan entity butir 2: pengaturan
plugin bersifat global). **(rev. 2026-10-06)** `mist_host`, `api_token`, `org_key`, `org_name`,
`token_roles`, dan `last_sync_*` **pindah ke tabel koneksi**. Belum ada instalasi yang memakai
kunci lama (0.1.0 belum pernah di-tag atau dipasang), jadi tidak perlu migrasi.

| Kunci | Default |
|---|---|
| `itemtype_ap` / `itemtype_switch` / `itemtype_gateway` | Access Point → **Wireless**, Switch → **Network Devices** (`NetworkEquipment`), Firewall/gateway → **Security** (D7; cara mengisi default di §6.2) |
| `update_fields` | JSON daftar kunci FieldCatalog yang dicentang; default §6.1 |
| `asset_sync_days` | 14 (frekuensi cron DeviceSync; D20) |
| `asset_stale_days` | 15 (peringatan basi untuk sinkron aset) |
| `alarm_interval_minutes` / `alarm_fast_interval_minutes` | 60 / 10 (D21, Plan 2) |
| `status_stale_minutes` | 120 (peringatan basi untuk status di Monitoring, Plan 2) |
| `offline_note_keywords` | `rusak, rma, replace, dikembalikan, retur` (tanpa beda huruf besar/kecil; D22) |
| `offline_states` | Daftar `states_id` GLPI yang berarti sengaja offline; default kosong, diisi admin (D22) |
| `autoupdatesystems_id` | Diisi saat instalasi |

Tidak ada tabel kunci field sendiri; kunci field memakai `glpi_lockedfields` core (§6.4).
Tabel alarm (`glpi_plugin_mist_alarms`) masuk Plan 2. **(rev.)** Tabel itu juga membawa
`plugin_mist_connections_id` dan `entities_id` yang dicap saat sinkron, dengan aturan D27.

## 6. Penulisan aset

### 6.1 Katalog field (`FieldCatalog`)

| Kunci | Data Mist | Tujuan GLPI | Default |
|---|---|---|---|
| `name` | `name` (fallback `hostname`, lalu MAC) | `name` | ✔ |
| `model` | `model` | Model dropdown itemtype tujuan (dibuat kalau belum ada) | ✔ |
| `type` | jenis perangkat | Type dropdown: "Access Point" / "Switch" / "Gateway" | ✔ |
| `network` | `mac` + `ip` | NetworkPort "Mist management" (MAC) + IPAddress | ✔ |
| `firmware` | `version` | `Item_DeviceFirmware` (DeviceFirmware "Juniper <model>" versi `version`) | ✔ |
| `location` | site → Location dari pemetaan | `locations_id` | ✘ (hanya saat create) |

**Selalu diisi saat create, tidak pernah diperbarui:** `serial`, manufacturer "Juniper
Networks" (dibuat kalau belum ada), `entities_id` (dari pemetaan site), `locations_id` (dari
pemetaan site), `is_dynamic = 1`, `autoupdatesystems_id` = Juniper Mist.

**Tidak pernah ditulis:** status aset (`states_id`), teknisi/grup penanggung jawab, kontak,
pengguna, nomor inventaris (`otherserial`), komentar, infocom, kontrak, dan field lain di luar
katalog.

### 6.2 Itemtype tujuan dan kapabilitas

- Pilihan itemtype per jenis: `NetworkEquipment`, plus setiap custom asset aktif yang dibaca
  dari baris `glpi_assets_assetdefinitions` (`is_active = 1`). Nama kelasnya
  `Glpi\CustomAsset\<system_name>Asset`. Daftar ini **tidak** dibangun dari `asset_types` atau
  `class_exists()` saat `plugin_init`, karena custom asset belum termuat saat itu (hub §5).
  Validasi kelas dilakukan saat cron atau render.
- **Default D7 diisi saat instalasi:**
  - Access Point → definisi aktif yang `system_name` atau label-nya "Wireless";
  - Switch → `NetworkEquipment` (kategori Network Devices);
  - Firewall/gateway → definisi aktif yang `system_name` atau label-nya "Security".

  Kalau definisi itu tidak ditemukan, itemtype jenis tersebut dibiarkan kosong. Perangkatnya masuk
  `review/itemtype_unset`, dan Setup menampilkan peringatan; plugin tidak pernah membuat definisi
  aset sendiri.
- Saat ini Mist ORG berisi AP dan switch saja (probe 2026-10-03). Pemetaan Firewall → Security
  baru terpakai kalau gateway Mist ditambahkan.
- `Capabilities` mengecek definisi custom asset saat runtime:
  - `network` butuh kapabilitas **Network ports**;
  - `firmware` butuh **Components** (`HasDevicesCapacity`);
  - field yang tidak didukung dilewati, ditampilkan nonaktif di Setup beserta alasannya, dan
    dilaporkan di selfcheck.
- Produksi (screenshot user 2026-10-01): definisi **Wireless (ID 5)** punya Network Ports ✔ dan
  Components ✔. Kapabilitas Security belum dilihat (tidak mendesak; belum ada gateway).
- Jenis perangkat yang itemtype-nya kosong di Setup → `review/itemtype_unset`.

### 6.3 Aturan Resolver

Dievaluasi berurutan, aturan pertama yang cocok yang dipakai. "Aset hidup" berarti
`is_deleted = 0` dan `is_template = 0`.

| # | Kondisi | Hasil |
|---|---|---|
| 1 | Site perangkat belum dipetakan atau site hilang | `site_unmapped`, tidak menulis apa pun |
| 2 | Itemtype jenis ini kosong di Setup | `review/itemtype_unset` |
| 3 | `is_manual = 1` | Update aset yang dipin (aturan §6.4) |
| 4 | Sudah tertaut, dan aset ada serta hidup | Update |
| 4b | Sudah tertaut, aset ada di trash | `trashed`, tidak disentuh (tidak pernah di-restore otomatis) |
| 4c | Sudah tertaut, aset sudah di-purge | Tautan dilepas, lanjut ke aturan 5 |
| 5 | Serial cocok ke tepat 1 aset hidup | Kalau aset `is_dynamic = 1` dengan `autoupdatesystems_id` selain Juniper Mist → `review/other_source`. Selain itu → **tautkan** (`match_source = serial`); kalau aset bukan buatan Mist → **adopsi** (D13) |
| 5b | Serial cocok ke 2+ aset hidup | `review/serial_multi` |
| 6 | MAC cocok (lewat NetworkPort aset hidup) ke tepat 1 aset | Sama seperti 5 (`match_source = mac`) |
| 6b | MAC cocok ke 2+ aset | `review/mac_multi` |
| 7 | Tidak cocok serial/MAC, tetapi ada aset hidup dengan **nama** sama atau memiliki **IP** yang sama | `review/name_ip_conflict`; aset baru **tidak** dibuat |
| 8 | Lainnya | **Create** aset baru (`match_source = created`) |

- Pencarian serial dan MAC mencakup **semua** itemtype yang dipakai di pemetaan (ap, switch,
  gateway), bukan hanya itemtype jenis perangkat itu. Pelajaran opmanager: kecocokan ganda
  dinilai atas semua pemilik.
- Pencarian nama/IP di aturan 7 mencakup itemtype pemetaan dan semua pemilik IP hidup di
  `glpi_ipaddresses`.
- Perangkat dalam state `review` tidak dibuat dan tidak diperbarui sampai admin melakukan pin
  manual atau datanya berubah.
- **(rev. 2026-10-06; usulan desain, D23)** Pencarian serial/MAC oleh cron tetap **tidak**
  dibatasi entity (aturan entity butir 10). Tetapi kecocokan di aturan 5 atau 6 ke aset yang
  berada **di luar entity pemilik koneksi dan entity di bawahnya** menghasilkan
  `review/other_entity`: aset anak perusahaan lain tidak pernah ditulis atau diadopsi otomatis.
  Kecocokan ke aset di dalam cakupan koneksi tetapi di entity yang berbeda dari pemetaan site
  tetap ditautkan, dengan sinyal `entity` (§6.4).
- **(rev.)** Aturan 1 tetap tidak menulis aset. Baris perangkatnya dicap entity pemilik koneksi
  (D27).

### 6.4 Update, kunci field, dan adopsi

- Semua penulisan memakai `is_dynamic = 1`. Core GLPI 11.0.5 lalu:
  - **membuat kunci** untuk setiap field yang diubah manusia di aset dynamic
    (`CommonDBTM::manageLocks()`, `src/CommonDBTM.php:1877-1892`);
  - **melewati** field terkunci saat update yang membawa `is_dynamic = 1`
    (`src/CommonDBTM.php:1843-1866`).

  Ini memenuhi aturan hub §4 "koreksi manusia harus mengunci" tanpa mekanisme sendiri.
- Update hanya mengirim field yang dicentang di `update_fields` **dan** didukung itemtype
  tujuan, dan hanya kalau nilainya berbeda dari nilai di GLPI (tidak ada update kosong yang
  menambah riwayat).
- **Adopsi (D13):** saat Mist pertama kali menautkan aset yang bukan buatan Mist:
  - hanya field yang **kosong** di GLPI yang diisi;
  - field yang berbeda disimpan di `adoption_diff`, tampil sebagai sinyal, **dan dikunci lewat
    `glpi_lockedfields` core** (bukan mekanisme sendiri), supaya sinkron berikutnya tidak
    menimpanya. Teknisi juga bisa membuka kunci itu dari tab "Locked fields" GLPI;
  - setelah itu aset ditulis dengan `is_dynamic = 1` dan sumber Juniper Mist, sehingga aturan
    normal berlaku;
  - tombol **"Pakai nilai Mist"** (hak UPDATE) menghapus kunci field tersebut, menulis nilai
    Mist, lalu mengosongkan `adoption_diff`.
- **Pin manual** dari halaman Devices langsung men-set `is_manual = 1` (aturan hub §4: koreksi
  manusia mengunci barisnya sendiri). "Lepas pin" mengembalikan perangkat ke Resolver pada
  sinkron berikutnya. Pin ke aset yang bukan buatan Mist mengikuti aturan adopsi.
- Perangkat pindah site di Mist: **entity aset tidak dipindah otomatis**; dicatat di `signals`
  dengan kunci `entity` (entity aset vs entity pemetaan site saat ini). Location ikut berubah
  hanya kalau `location` dicentang.
- **(rev. 2026-10-06; D27)** **Baris perangkat** mengikuti pemetaan site saat ini: kalau admin
  memetakan site, atau perangkat pindah ke site lain di Mist, entity baris dicap ulang pada
  sinkron berikutnya. Ini bukan pemindahan data bisnis antar perusahaan: baris itu cermin Mist,
  dan pemetaan site adalah keputusan admin. Aset GLPI-nya tetap di entity semula sampai manusia
  memindahkannya.
- **(rev.)** Tautan ke aset di halaman Devices hanya bisa diklik oleh user yang boleh membuka
  aset itu. User lain melihat teks jenis + nama aset tanpa tautan (aturan entity butir 15).

### 6.5 Perangkat hilang

- `is_missing` dan `missing_since` hanya di-set setelah pengambilan inventory **lengkap dan
  sukses** (semua halaman, tanpa error).
- Aset GLPI **tidak pernah** dihapus, dibuang ke trash, atau statusnya diubah. Itu keputusan
  manusia (guardrail 7).
- Perangkat yang muncul lagi → tanda hilang dihapus otomatis.

### 6.6 Sinyal perbedaan (hub §4 aturan kesegaran)

Untuk field yang tidak dicentang, terkunci, atau milik sumber lain, perbedaan Mist vs GLPI
(nama, IP, firmware, site) disimpan di `signals` dan ditampilkan di halaman Devices. GLPI tidak
diubah. Sinyal ini tidak pernah memengaruhi keputusan Resolver.

## 7. Alur DeviceSync

**(rev. 2026-10-06; D24)** Langkah 1–6 dijalankan **untuk setiap koneksi aktif**, satu per satu.
Tidak ada koneksi → status "belum dikonfigurasi", selesai tanpa error. Kegagalan satu koneksi
dicatat di `last_sync_status` koneksi itu, dan koneksi berikutnya tetap dijalankan. `/orgs/{org}`
di bawah adalah `org_key` koneksi tersebut. Setiap baris yang ditulis membawa
`plugin_mist_connections_id` dan `entities_id` secara eksplisit; cron tidak pernah memakai
helper pembatas entity (aturan entity butir 10). Penandaan hilang (§6.5) hanya berlaku untuk
baris koneksi yang sedang disinkron.

1. Baca koneksi. Token kosong → status "belum dikonfigurasi" untuk koneksi itu, tanpa error.
2. `GET /orgs/{org}/sites` → upsert `sites`. Site yang tidak ada lagi → `is_missing = 1`
   (pemetaannya dipertahankan).
3. `GET /orgs/{org}/inventory` semua halaman, lalu `GET /orgs/{org}/stats/devices?type=all`
   semua halaman. Kalau langkah mana pun gagal → **batalkan seluruh sinkron**; tabel lokal dan
   aset tidak berubah, dan `last_sync_at` **tidak** diperbarui (tidak pernah menandai data parsial
   sebagai segar).
4. Gabungkan inventory + stats per `mac`, lalu upsert `devices`. Tandai hilang (§6.5).
5. Untuk setiap perangkat: Resolver → AssetWriter. Kegagalan satu perangkat → `pending` +
   `last_error`, perangkat lain tetap diproses.
6. Simpan `last_sync_status`, `last_sync_at`, dan jumlah per state. Tulis ringkasan ke
   `files/_log/mist.log`.

- Cron **mode CLI** (hub §4: mode dicek per task), frekuensi **14 hari** (`asset_sync_days`,
  D20).
- Sinkron penuh tidak pernah dijalankan dari browser (timeout web VM sekitar 490 detik). Tombol
  **"Jadwalkan sinkron sekarang"** di Setup hanya mereset `lastrun` task DeviceSync, sehingga cron
  CLI menjalankannya pada tick berikutnya (sekitar 1 menit). Pola reset `lastrun` dari hub §4.
- Satu kunci MySQL `GET_LOCK('plugin_mist_sync')` mencegah dua sinkron berjalan bersamaan.
- Akibat jadwal 14 hari: perangkat baru di Mist muncul di GLPI paling lambat 14 hari (atau
  segera lewat tombol di atas). Penandaan perangkat hilang (§6.5) juga mengikuti jadwal ini.

## 7b. Alur StatusSync dan alarm nyata (Plan 2; D21, D22)

**Jadwal adaptif.** Task GLPI `StatusSync` terdaftar dengan frekuensi 10 menit (CLI). Setiap tick
menjalankan pengecekan hanya kalau:
- sudah lewat `alarm_interval_minutes` (60) sejak pengecekan terakhir, **atau**
- ada **alarm nyata** yang aktif dan sudah lewat `alarm_fast_interval_minutes` (10).

Selain itu, tick selesai tanpa memanggil Mist dan mencatat "belum jatuh tempo" (bukan error).

**Satu pengecekan:**
1. `GET /orgs/{org}/stats/devices?type=all` → perbarui `status`, `ip_address`, `firmware`,
   `uptime_seconds`, `mist_last_seen`, `notes`, dan `status_synced_at` di tabel lokal. StatusSync
   **tidak menulis aset GLPI**; aset hanya ditulis DeviceSync.
2. `GET /orgs/{org}/alarms/search` sejak pengecekan terakhir → upsert tabel alarm (Plan 2).
3. Klasifikasi setiap alarm aktif (fungsi murni `AlarmClassifier`):

| Jenis alarm | Klasifikasi |
|---|---|
| Event informasi (`device_restarted`, `switch_restarted`, `*_reconnected`, dst.) | `info`, tidak pernah alarm nyata |
| Alarm offline (`device_down`, `switch_down`, `switch_offline`, `ap_offline`, `gateway_down`, dst.) pada perangkat **sengaja offline** | `suppressed`, dengan alasan `mist_notes` atau `glpi_state` |
| Alarm offline pada perangkat lain | `real` |
| Alarm lain (`sw_bad_optics`, `sw_ip_conflict`, `rogue_ap`, dst.) | `real` |

**Sengaja offline (D22)**, dicek berurutan:
1. `notes` perangkat di Mist mengandung salah satu `offline_note_keywords` (tanpa beda huruf
   besar/kecil) → alasan `mist_notes`;
2. Status aset GLPI pasangan termasuk `offline_states` → alasan `glpi_state`.

Salah satu cukup. Kalau keduanya terpenuhi, alasan yang ditampilkan `mist_notes`.

- Daftar jenis alarm (info, offline) didefinisikan di **satu** konstanta yang dibaca
  classifier, tampilan, dan uji. Jenis yang tidak dikenal dianggap `real` (lebih aman muncul
  daripada tersembunyi).
- Alarm `suppressed` dan `info` tetap disimpan dan tampil di Monitoring, dengan label alasannya.
- Klasifikasi dihitung ulang di setiap pengecekan, sehingga menghapus kata kunci dari notes
  atau mengubah Status GLPI langsung berlaku di pengecekan berikutnya.
- Kelak (spec tiket), hanya alarm `real` yang boleh menjadi tiket.

## 8. Tampilan

### 8.1 Halaman Devices (menu bersama ICT Tools, entri `mist`)

- **(rev. 2026-10-06; D29)** Entri menu didaftarkan lewat `\GlpiPlugin\Pgnsuite\Menu::register('mist')`
  dengan order 70. Plugin tidak lagi punya sektor sidebar sendiri.
- **(rev.; D23)** Daftar, hitungan, dan export hanya memuat baris di entity aktif user. Ini
  dikerjakan core, karena `Device` punya kolom `entities_id` sendiri (aturan entity butir 16).
  Kolom baru: entity dan koneksi.
- Itemtype `Device` dengan `rawSearchOptions`, sehingga daftar, filter, paging, urutan, dan
  export CSV/PDF memakai mesin search GLPI.
- Kolom: nama, jenis, model, serial, MAC, site, status Mist, firmware, IP, aset GLPI (tautan),
  `match_state`, `review_reason`, sinyal, `mist_last_seen`, `last_sync`.
- Saved search bawaan *(usulan)*: Perlu review · Site belum dipetakan · Hilang dari Mist ·
  Ada perbedaan · Pending.
- Form perangkat: detail + aksi untuk pemegang `plugin_mist_config` UPDATE:
  - pin ke aset (pilih itemtype lalu aset);
  - lepas pin;
  - **Pakai nilai Mist** (adopsi);
  - **Coba lagi** (`pending` → diproses di sinkron berikutnya).
- **(rev.; D28)** Form dan setiap aksi memeriksa barisnya (§9.1), bukan hanya hak profil.
- Tautan "Buka di portal Mist" (`https://manage.ac2.mist.com/...`). **(rev.)** Host dan
  organisasi diambil dari koneksi perangkat itu.
- Tanpa badge hitungan (aturan suite). Badge status per baris harus kontras di tema terang dan
  gelap, dengan warna teks eksplisit.

### 8.2 Sub-tab Monitoring (Plan 2)

- Section `mist-monitoring`, order 70, di tab bersama ICT Tools. Muncul pada aset yang tertaut
  ke perangkat Mist, dan hanya untuk pemegang `plugin_mist_monitoring`.
- Isi: status, uptime, firmware, IP, last seen, waktu sinkron terakhir, jumlah klien, SSID,
  sampai 20 alarm terbaru dengan teks *"Menampilkan N dari M"*, dan tautan ke halaman Devices
  serta portal Mist.
- Aturan §5 hub: tanpa pager, render murah (hanya membaca tabel lokal, **tidak pernah**
  memanggil API Mist), dan id DOM berawalan `mist-`.
- **Mist tidak terjangkau (D16):** section tetap menampilkan data lokal terakhir dengan
  peringatan *"Data dari sinkron terakhir <waktu>; Mist tidak dapat dihubungi sejak <waktu>"*
  ketika melewati `status_stale_minutes` (status) atau `asset_stale_days` (data aset). Tidak
  pernah kosong.
- Perangkat sengaja offline ditampilkan dengan label *"Sengaja offline (notes Mist / Status
  GLPI)"*, dan alarmnya diberi label `suppressed`.

### 8.3 Setup (tab ICT Tools → Juniper Mist)

| Bagian | Isi |
|---|---|
| Koneksi **(rev.)** | Tab Setup menampilkan **daftar koneksi** yang entity-nya bisa diakses user, dengan tautan ke halaman tiap koneksi (`front/connection.form.php`). Di halaman koneksi: nama, **entity pemilik** (field entity standar GLPI), host region, token (terenkripsi, tidak pernah ditampilkan ulang; kosong = tetap, centang = hapus), aktif/nonaktif, tombol **Tes koneksi** (`GET /self` → pilih org, tampilkan peran token dan peringatan kalau token punya `write`). Catatan bahwa proxy diatur di Setup → General. Tombol **Tambah koneksi** untuk anak perusahaan dengan organisasi sendiri (D25) |
| Itemtype | ap / switch / gateway → itemtype (seluruh instance) |
| Field | Centang katalog §6.1; field yang tidak didukung tampil nonaktif dengan alasannya (seluruh instance) |
| Pemetaan site **(rev.)** | **Di halaman koneksi masing-masing** (`front/connection.form.php`), bukan di tab Setup: tabel site (dari sinkron terakhir) → entity + Location; site yang hilang ditandai. Pilihan entity hanya entity pemilik koneksi dan entity di bawahnya (D26) |
| Jadwal | `asset_sync_days`; tombol **Jadwalkan sinkron sekarang**; interval alarm normal/cepat (Plan 2) |
| Alarm nyata (Plan 2) | Kata kunci notes Mist; daftar Status GLPI yang berarti sengaja offline |
| Status **(rev.)** | **Di halaman koneksi masing-masing** (`front/connection.form.php`): sinkron aset terakhir, pengecekan status terakhir, jumlah per state, error terakhir |

**(rev. 2026-10-06)** Aturan Setup untuk entity:

- Koneksi, pemetaan site, dan statusnya hanya tampil dan hanya bisa disimpan oleh pemegang
  `plugin_mist_config` yang punya akses ke **entity pemilik koneksi** (`can($id, READ / UPDATE)`).
- Entity yang datang dari form (entity pemilik koneksi, tujuan pemetaan site) tidak pernah
  dipercaya: dicek dengan `Session::haveAccessToEntity()`, dan untuk pemetaan site juga dicek
  berada di dalam cakupan koneksi (aturan entity butir 6).
- Mengubah entity pemilik koneksi yang sudah punya data tidak memindahkan baris yang ada secara
  diam-diam: baris dicap ulang pada sinkron berikutnya menurut D27, dan Setup menampilkan
  peringatan itu sebelum menyimpan.
- Itemtype, field, dan jadwal berlaku untuk seluruh instance. **Itemtype, Field, dan Jadwal
  hanya disimpan oleh Super-Admin** (core `config` UPDATE); pemegang `plugin_mist_config` lain
  melihatnya tanpa bisa menyimpan. Tombol **Jadwalkan sinkron sekarang** tersedia untuk pemegang
  `plugin_mist_config` UPDATE.

- Form membawa `_from_pgnsuite`; `echo Html::submit()` / `echo Html::hidden()`.
- Halaman config mandiri tetap ada lewat URL (pola suite).
- Daftar site baru terisi setelah sinkron pertama. Sinkron dengan semua site belum dipetakan
  aman: tidak ada aset yang ditulis (§10, langkah dry-run).

## 9. Hak akses

| Hak | Isi |
|---|---|
| `plugin_mist_config` | READ = melihat Setup; UPDATE = menyimpan Setup dan aksi di halaman Devices |
| `plugin_mist_monitoring` | READ = halaman Devices (hanya baca) dan sub-tab Monitoring |

- Matriks standar di Administration → Profiles (`displayRightsChoiceMatrix`).
- Seeding hanya untuk hak yang baru dibuat. Profil dengan core `config` UPDATE selalu mendapat
  hak penuh di setiap install/upgrade (aturan suite "Super-Admin selalu penuh").
- `plugin_mist_monitoring` diklaim di hub saat implementasi dimulai.

### 9.1 Pemisahan per entity (rev. 2026-10-06; D23, D27, D28)

Sumber aturan: hub §4 "SUITE ENTITY RULE" butir 1–18. Yang berlaku untuk `mist`:

| Data | Entity berasal dari | Siapa yang melihat |
|---|---|---|
| Koneksi | Dipilih admin saat membuat koneksi | Pemegang `plugin_mist_config` dengan akses ke entity itu |
| Site | Koneksinya | Sama dengan koneksinya (hanya di Setup) |
| Perangkat (dan alarm, Plan 2) | Dicap saat sinkron: pemetaan site, atau entity pemilik koneksi | User yang entity aktifnya memuat entity baris itu |
| Pengaturan itemtype, field, jadwal | Tidak ada (seluruh instance) | Semua pemegang `plugin_mist_config`; hanya Super-Admin yang menyimpan |

- **Koneksi bersama (D25, D26):** perangkat di site yang sudah dipetakan terlihat oleh anak
  perusahaan tujuan pemetaan. Perangkat di site yang belum dipetakan hanya terlihat oleh entity
  pemilik koneksi.
- **Baca:** `Device::showForm()` lewat `can($id, READ)`. Daftar dibatasi core. Sub-tab Monitoring
  (Plan 2) hanya membaca baris yang tertaut ke aset yang sedang dibuka, dan aset itu sudah
  dicek core.
- **Tulis (D28):** pin, lepas pin, "Pakai nilai Mist", dan "Coba lagi" masing-masing memanggil
  `can($id, UPDATE)` pada baris perangkat. Aksi yang menyentuh aset (pin, "Pakai nilai Mist")
  juga memanggil `can($items_id, UPDATE)` pada **aset tujuan**, sehingga entity aset ikut dicek.
  Id dari request yang gagal dicek menghasilkan penolakan, bukan pesan sukses.
- **Pin manual** hanya menawarkan aset yang terlihat dari entity baris: aset di entity itu, atau
  di entity leluhur dan rekursif (aturan entity butir 9).
- **Cron** tidak dibatasi entity, dan menuliskan entity secara eksplisit di setiap baris dan
  setiap aset (butir 10).
- `is_recursive` tidak dipakai di tabel mana pun, dan tidak ada yang men-set berbagi ke bawah
  secara otomatis (butir 13).
- **Menghapus (purge) koneksi** menghapus site dan perangkat cache miliknya; aset GLPI tidak
  pernah ikut terhapus.
- **Belum masuk v1:** transfer baris antar entity dan reaksi terhadap transfer aset
  (`Hooks::ITEM_TRANSFER`), butir 14–15; keduanya di versi MAJOR berikutnya.

## 10. Penanganan error dan ketersediaan

| Kejadian | Perilaku |
|---|---|
| Mist tidak terjangkau (jaringan/DNS/timeout/proxy) | Sinkron **koneksi itu** dibatalkan tanpa perubahan; koneksi lain tetap berjalan (rev. 2026-10-06). Data lokal dan aset tetap. Setup dan Monitoring menampilkan peringatan basi (D16) |
| 401/403 atau `{"detail": …}` | Sama, dengan pesan "token ditolak" |
| 404 / respons HTML / bentuk JSON tak terduga | Sama, dengan pesan "respons Mist tidak dikenali" |
| 429 | Berhenti; dicoba di jadwal berikutnya. Header retry dicatat |
| `add()`/`update()` aset gagal | Perangkat `pending` + `last_error`; dicoba ulang di sinkron berikutnya |
| Itemtype tujuan tidak valid saat runtime (definisi dinonaktifkan) | `review/itemtype_unset`; dilaporkan di Setup dan selfcheck |

- Log: `files/_log/mist.log`. Token tidak pernah masuk log.
- Kesalahan cron GLPI terlihat "sukses" di halaman Automatic Actions (hub §4 2f). Verifikasi
  cron selalu lewat log plugin dan jumlah baris, bukan "last run".

## 11. Ketergantungan vendor (D16)

- Mist adalah cloud SaaS di luar kendali ORG. Plugin tidak pernah membuat fungsi GLPI
  bergantung pada ketersediaan Mist secara langsung. Semua tampilan membaca salinan lokal.
- User mencatat Mist sebagai **Risk** di riskregister dan memasukkan skenario "Mist cloud tidak
  terjangkau" ke drill isolasi **DR-SOV-01**. Itu di luar plugin; runbook menyediakan langkah
  uji: blokir akses → jalankan DeviceSync → pastikan data dan aset tidak berubah, dan peringatan
  basi muncul.

## 12. Hubungan dengan plugin lain

- **opmanager:** sebagian switch mungkin juga dipantau OpManager. opmanager hanya mencocokkan,
  jadi aset buatan `mist` akan ikut cocok di sana. Hal ini tidak bermasalah; satu aset bisa
  menampilkan sub-tab Monitoring dari keduanya (order 60 dan 70). **Tiket Mist (spec
  berikutnya)** harus mencegah tiket ganda per **aset GLPI**: tidak membuka tiket Mist kalau
  sudah ada tiket `opmanager:*` terbuka untuk aset yang sama, dan menautkan keduanya dengan
  `Ticket_Ticket`. Dirancang bersama sesi `opmanager-glpi-plugin-*`.
- **glpiinventory / agen native:** aset yang dimiliki sumber lain tidak diambil alih
  (aturan 5 → `other_source`). Definisi Wireless punya kapabilitas Inventory aktif, jadi kasus
  ini mungkin terjadi.
- **riskregister:** tidak ada feed.

## 13. Harus diverifikasi sebelum atau saat implementasi

1. **Akses keluar PROD-GLPI-VM → `api.ac2.mist.com:443`** (permintaan ke tim jaringan,
   2026-10-03). Plan 1 bisa dikembangkan dan diuji offline lebih dulu, tetapi deploy berguna
   baru setelah akses dibuka. Kalau lewat proxy: alamat proxy diisi di Setup → General.
2. **Token produksi read-only** (disarankan, D19). Sampai ada, token saat ini dipakai dan Setup
   menampilkan peringatan peran `write`.
3. **NetworkEquipment dan Wireless per sumber** (guardrail 2): jumlah aset per
   `autoupdatesystems_id` di VM, sebelum pemetaan site pertama.
4. **`system_name` definisi Wireless dan Security** di VM (nama kelas custom asset).
5. **Endpoint jumlah klien per AP dan SSID** untuk Plan 2 (tidak ada di stats org).
5b. **Cara membedakan alarm aktif vs sudah selesai** di `/alarms/search` (field
   `acked`/`resolved`, pasangan `*_down` ↔ `*_reconnected`, atau status perangkat di stats), dan
   daftar lengkap jenis alarm untuk konstanta classifier §7b. Diprobe sebelum Plan 2.
5c. **Batas panggilan:** pada mode cepat (tiap 10 menit, 2–3 panggilan) penggunaan jauh di bawah
   sekitar 5.000 panggilan/jam. Dicatat di log untuk dipantau.
6. ~~Bentuk `uptime` dan `last_seen`~~ **Terjawab (probe 2026-10-03):** `uptime` = detik
   (integer), `last_seen` = epoch detik (integer); MAC 12 hex huruf kecil tanpa pemisah di
   inventory dan stats; `id` inventory = `id` stats; `version` AP mis. `0.12.27458`, switch mis.
   `24.4R1-S2.15`; 6 switch tidak punya data stats sama sekali (`ip`, `version`, `uptime` kosong).
   `num_clients` switch belum dicek (Plan 2).
7. Kapabilitas definisi **Security** (hanya relevan kalau gateway Mist muncul).
8. **(rev. 2026-10-06) Entity pemilik koneksi bersama ORG-A.** User memilihnya saat membuat
   koneksi pertama di Setup. Entity itulah yang melihat perangkat dari site yang belum
   dipetakan, dan semua tujuan pemetaan site harus berada di bawahnya.
9. **(rev.) Pohon entity di VM**: apakah semua anak perusahaan yang memakai organisasi ORG-A
   berada di bawah entity pemilik itu. Kalau ada yang di luar, site-nya tidak bisa dipetakan
   sampai koneksi dipindah ke entity yang lebih tinggi.
10. **(rev.) Uji dua entity di VM** (§14 runbook langkah 8): dicek di layar, bukan hanya SQL.

## 14. Pengujian dan rilis

- **Uji offline** (tanpa GLPI, PHP 8.4 lokal):
  - klien: semua bentuk error (401 JSON, 404 HTML, 429, non-JSON, timeout) dan **tidak adanya
    method selain GET**;
  - parser dengan fixture dari probe (nilai sensitif dianonimkan);
  - Resolver: setiap baris tabel §6.3;
  - FieldCatalog: field tidak dicentang atau tidak didukung tidak pernah sampai ke input
    `update()`;
  - adopsi hanya mengisi field kosong;
  - perangkat hanya ditandai hilang setelah pengambilan lengkap;
  - sinkron yang gagal tidak memperbarui `last_sync_at`;
  - (Plan 2) jadwal adaptif StatusSync: jatuh tempo 60 menit, 10 menit hanya saat ada alarm
    `real`, dan tidak jatuh tempo di luar itu;
  - (Plan 2) AlarmClassifier: setiap baris tabel §7b, kata kunci tanpa beda huruf, kombinasi
    notes Mist / Status GLPI, dan jenis alarm tidak dikenal = `real`;
  - satu sumber konstanta untuk state, alasan review, dan field (dropdown, resolver,
    controller);
  - skema: kunci `UNSIGNED`, tanggal `TIMESTAMP`;
  - **(rev. 2026-10-06)** entity: DeviceSync mencap entity pemetaan site, atau entity pemilik
    koneksi untuk site yang belum dipetakan; kecocokan ke aset di luar cakupan koneksi →
    `review/other_entity` tanpa penulisan; kegagalan satu koneksi tidak mengubah data koneksi
    lain; penandaan hilang hanya di koneksi yang disinkron;
  - **(rev.)** pemetaan site menolak entity di luar cakupan koneksi;
  - **(rev.)** setiap aksi di `front/device.form.php` memanggil `can()` pada baris, dan pada
    aset tujuan untuk pin dan "Pakai nilai Mist"; token tidak pernah muncul di HTML form
    koneksi.

  Setiap uji regresi harus **terlihat merah dulu** dengan bug dimasukkan kembali.
- **`tools/selfcheck.php` di VM** (boot via `vendor/autoload.php` + Kernel, bukan
  `inc/includes.php`):
  - tabel;
  - hak akses;
  - baris AutoUpdateSystem;
  - SHA **(rev.)** Menu r2 (`34F40CBB…CCF88`), ConfigTab r4 (`F94A80C1…80FA`), dan AssetTab r2
    (`F8629CCA…2466`), sama dengan salinan kanonik suite;
  - kelas itemtype tujuan termuat dan kapabilitasnya;
  - **(rev.)** token **setiap koneksi aktif** bisa didekripsi dan tidak tersimpan sebagai teks
    biasa;
  - **(rev.)** `GET /self` per koneksi aktif;
  - **(rev.)** tidak ada baris perangkat dengan koneksi yang tidak ada, dan entity setiap baris
    berada di dalam cakupan koneksinya.
- **Runbook VM:**
  1. Selfcheck.
  2. Sinkron pertama **tanpa satu pun site dipetakan** → semua perangkat `site_unmapped`, **0 aset
     ditulis** (dry-run di produksi).
  3. Cek guardrail 2 (§13 butir 3).
  4. Petakan **satu** site kecil → sinkron → periksa aset dibuat di layar (bukan hanya SQL).
  5. Uji kunci: ubah satu field di aset buatan Mist → sinkron → pastikan di layar nilainya tetap.
  6. Uji adopsi pada satu switch yang sudah ada di GLPI, kalau ada.
  7. Uji Mist tidak terjangkau (DR-SOV-01).
  8. **(rev. 2026-10-06) Uji dua entity:** login sebagai user anak perusahaan A (bukan
     Super-Admin, tanpa akses ke B). Di layar: daftar Devices hanya memuat perangkat A; membuka
     URL form perangkat B ditolak; aksi dengan id perangkat B ditolak; export hanya memuat A;
     perangkat dari site yang belum dipetakan tidak terlihat (kecuali A pemilik koneksi).

  Langkah 2 sekarang didahului **membuat koneksi pertama** dan memilih entity pemiliknya
  (§13 butir 8).

  Langkah yang bergantung pada data produksi (perangkat hilang, serial ganda, `other_source`,
  `other_entity`, adopsi) punya pilihan *"belum teruji di produksi"*.
- **Pengerjaan ulang sebelum `0.1.0` (rev. 2026-10-06).** Urutan disepakati dengan orchestrator
  (hub §7, 2026-10-04): (1) pemeriksaan baris dan aset pada aksi Devices; (2) `entities_id` di
  perangkat dan pembatasan daftar; (3) tabel koneksi, sinkron per koneksi, dan Setup; (4) menu
  bersama, file bersama Menu r2 / ConfigTab r4 / AssetTab r2 beserta SHA yang dipin di uji dan
  selfcheck, dan `author` = `ICT`. Dikerjakan di [plan 1b](../plans/2026-10-07-mist-plan1b-entity-rework.md)
  (`docs/superpowers/plans/2026-10-07-mist-plan1b-entity-rework.md`); Task 15 Plan 1 (bump versi dan
  rilis) dikerjakan setelahnya. Entri §7 hub ditulis setelah revisi ini disetujui user.
- **Rilis:**
  - versi pertama `0.1.0`;
  - tag lokal setiap versi;
  - zip `mistv<x.y.z>.zip` dibangun dengan Python `zipfile` (bukan `Compress-Archive`);
  - SHA `lib/pgnsuite/*` dicek **di dalam zip**;
  - zip dipasang juga ke `Downloads/glpi/plugins/mist/` (diekstrak dari zip), lalu versi,
    jumlah file, dan SHA dicek;
  - GitHub Release hanya pada `x.0.0` dan sekali di `x.10.0`, setelah scrub §4 dan persetujuan
    user;
  - `/code-review low` sebelum setiap `x.0.0`;
  - repo dibuat tanpa remote sampai push pertama disetujui.
- **Bump versi adalah task tersendiri** di setiap plan (hub §4).
