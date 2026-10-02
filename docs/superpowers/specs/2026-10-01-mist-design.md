---
date: 2026-10-03
tags: [glpi, juniper-mist, pgn-glpi-suite, design]
status: draft
---

# Plugin `mist` — Spesifikasi Desain v1

Integrasi Juniper Mist (cloud controller) ↔ GLPI 11 (PROD-GLPI-VM, core 11.0.5) sebagai plugin
ke-8 PGN GLPI Suite. Hub koordinasi: `…/Documents/PGN GLPI Suite/_pgn-glpi-suite.md`
(check-in dan klaim namespace: §7 2026-10-01 `juniper-mist-3f`).

Dokumen ini hasil sesi brainstorming 2026-10-01 s.d. 2026-10-03 dengan user. Semua keputusan
di §2 berasal dari user atau dari orchestrator suite dan disetujui user. Pola teknisnya
mengikuti plugin `opmanager` (`…/Documents/OPmanager GLPI Plugin`, spec
`docs/superpowers/specs/2026-09-29-opmanager-design.md`), dan kodenya boleh dipakai ulang.

## 1. Tujuan & ruang lingkup

**Masuk v1 (dua rilis):**

- **Plan 1 → v0.1.0:**
  - fondasi plugin;
  - klien API Mist;
  - Setup (koneksi, pemetaan itemtype, pemetaan site, field yang boleh ditulis);
  - `DeviceSync`, yang **membuat dan memperbarui aset GLPI** dari perangkat Mist;
  - halaman Devices.
- **Plan 2 → v0.2.0:**
  - sub-tab **Monitoring** di tab bersama PGN Suite;
  - polling alarm (hanya untuk monitoring);
  - jumlah klien dan SSID.

**Tidak masuk v1:**

- Tiket dari alarm Mist (di-assign ke teknisi dan vendor, pola opmanager) dan webhook Mist.
  Keduanya masuk spec terpisah. Pencegahan tiket ganda dengan opmanager dirancang bersama sesi
  opmanager (§12).
- Panggilan API Mist yang menulis (ack alarm, ubah konfigurasi). Klien v1 hanya boleh `GET`.
- Feed Finding ke riskregister. Mist sebagai ketergantungan vendor dicatat user sendiri sebagai
  Risk di riskregister (§11).
- Mengubah definisi custom asset (kapabilitas). Itu tugas admin, plugin hanya membacanya.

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
| D7 | Itemtype tujuan dipilih per jenis perangkat di Setup. **Default: AP → custom asset Wireless; switch → NetworkEquipment; gateway → custom asset Security** | user, 2026-10-01 |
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
Cron DeviceSync (CLI, default 60 mnt)
   1. sites      → glpi_plugin_mist_sites
   2. inventory + stats → glpi_plugin_mist_devices (salinan lokal)
   3. Matching\Resolver  → keputusan per perangkat (fungsi murni)
   4. Assets\AssetWriter → add/update aset GLPI (is_dynamic=1, sumber "Juniper Mist")
        │
        ├──▶ Halaman Devices (sektor menu `mist`)
        └──▶ Sub-tab Monitoring `mist-monitoring` (Plan 2, order 70)
```

| Komponen | Tugas |
|---|---|
| `Mist\Client` | Semua HTTP ke Mist lewat ext-curl (bukan Guzzle: Guzzle 6 milik telegrambot merusak Guzzle 7 GLPI, hub §7 2026-10-01). Token didekripsi saat dipakai. Proxy dari config core GLPI. Paging. Penanganan 401/403/404/429/5xx, respons non-JSON, dan objek error. **Hanya punya method `get()`.** |
| `Mist\SiteParser`, `InventoryParser`, `StatsParser` | JSON → baris lokal. Bentuk tak terduga = gagal, tidak pernah dibaca sebagai "0 perangkat". |
| `Sync\DeviceSync` | Urutan sinkron (§7). Mengganti data lokal hanya setelah semua data lengkap. |
| `Matching\Resolver` | Aturan §6.3 sebagai fungsi murni, diuji tanpa `$DB`. |
| `Matching\DbAssetLookup` | Pencarian serial/MAC/nama/IP di DB GLPI untuk Resolver. |
| `Assets\AssetWriter` | Satu-satunya penulis aset, lewat `CommonDBTM::add()/update()` dan relasi core (NetworkPort, IPAddress, Item_DeviceFirmware). Tidak pernah SQL langsung ke tabel core. |
| `Assets\FieldCatalog` | Satu definisi field yang bisa ditulis Mist (§6.1), dibaca Setup, Writer, dan uji (aturan hub §4: satu enum, satu definisi). |
| `Assets\Capabilities` | Cek saat runtime apakah itemtype tujuan mendukung NetworkPort / Devices (custom asset). |
| `Device` (CommonDBTM) | Itemtype halaman Devices: search options, form, dan aksi. |
| `Config`, `SuiteConfig` | Setup di tab PGN Suite. |
| `Menu`, `Profile`, `RightDefinition`, `RightSeeder`, `Cron`, `SelfCheck` | Pola opmanager. |

Saat instalasi, plugin membuat satu baris **AutoUpdateSystem "Juniper Mist"** (dropdown core)
kalau belum ada, dan menyimpan id-nya di config. Baris ini tidak dihapus saat uninstall,
karena aset bisa masih merujuknya.

## 5. Model data

Aturan suite: kunci GLPI `INT UNSIGNED`; ID eksternal sebagai `VARCHAR *_key`; tanggal
`TIMESTAMP`; setiap tabel punya `id`, `date_creation`, `date_mod`.

**`glpi_plugin_mist_sites`**

| Kolom | Tipe | Catatan |
|---|---|---|
| `site_key` | VARCHAR(64) UNIQUE | `id` site Mist |
| `name` | VARCHAR(255) | |
| `address` | TEXT | |
| `timezone` | VARCHAR(64) | |
| `entities_id` | INT UNSIGNED | Pemetaan Setup; **0 = belum dipetakan** (D9) |
| `locations_id` | INT UNSIGNED | Pemetaan Setup; 0 = tanpa lokasi |
| `is_missing` | TINYINT | Site tidak ada lagi di Mist |
| `last_seen` | TIMESTAMP NULL | |

Entity root (id 0) tidak bisa dipilih sebagai tujuan pemetaan. Dengan begitu nilai 0 selalu
berarti "belum dipetakan", tidak ambigu.

**`glpi_plugin_mist_devices`**

| Kolom | Tipe | Catatan |
|---|---|---|
| `device_key` | VARCHAR(64) UNIQUE | `id` perangkat Mist (UUID) |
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
| `itemtype` | VARCHAR(255) | Aset GLPI pasangan |
| `items_id` | INT UNSIGNED | 0 = belum ada |
| `match_state` | VARCHAR(16) | `linked` / `review` / `site_unmapped` / `pending` / `trashed` |
| `match_source` | VARCHAR(16) | `created` / `serial` / `mac` / `manual` |
| `review_reason` | VARCHAR(32) | `serial_multi` / `mac_multi` / `other_source` / `name_ip_conflict` / `itemtype_unset` |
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

**Config context `plugin:mist`:**

| Kunci | Default |
|---|---|
| `mist_host` | `api.ac2.mist.com` (dropdown semua host region Mist) |
| `api_token` (terenkripsi GLPIKey) | — |
| `org_key` | Diisi lewat "Tes koneksi" (`/self`) |
| `itemtype_ap` / `itemtype_switch` / `itemtype_gateway` | `Glpi\CustomAsset\<Wireless>Asset` / `NetworkEquipment` / `Glpi\CustomAsset\<Security>Asset` (§6.2) |
| `update_fields` | JSON daftar kunci FieldCatalog yang dicentang; default §6.1 |
| `stale_warning_minutes` | 120 |
| `autoupdatesystems_id` | Diisi saat instalasi |
| `last_sync_status`, `last_sync_at`, `last_sync_counts` | Diisi DeviceSync |

Tidak ada tabel kunci field sendiri; kunci field memakai `glpi_lockedfields` core (§6.4).
Tabel alarm (`glpi_plugin_mist_alarms`) masuk Plan 2.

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
  - field yang berbeda disimpan di `adoption_diff` dan tampil sebagai sinyal;
  - setelah itu aset ditulis dengan `is_dynamic = 1` dan sumber Juniper Mist, sehingga aturan
    normal berlaku;
  - tombol **"Pakai nilai Mist"** (hak UPDATE) menulis nilai dari `adoption_diff` lalu
    mengosongkannya.
- **Pin manual** dari halaman Devices langsung men-set `is_manual = 1` (aturan hub §4: koreksi
  manusia mengunci barisnya sendiri). "Lepas pin" mengembalikan perangkat ke Resolver pada
  sinkron berikutnya. Pin ke aset yang bukan buatan Mist mengikuti aturan adopsi.
- Perangkat pindah site di Mist: **entity tidak dipindah otomatis**; dicatat di `signals`
  sebagai "site berubah". Location ikut berubah hanya kalau `location` dicentang.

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

1. Baca config. Token kosong → status "belum dikonfigurasi", selesai tanpa error.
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

- Cron **mode CLI** (hub §4: mode dicek per task), default 60 menit.
- Sinkron penuh tidak pernah dijalankan dari browser (timeout web VM sekitar 490 detik).
- Satu kunci MySQL `GET_LOCK('plugin_mist_sync')` mencegah dua sinkron berjalan bersamaan.

## 8. Tampilan

### 8.1 Halaman Devices (sektor menu `mist`, entri `device`)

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
- Tautan "Buka di portal Mist" (`https://manage.ac2.mist.com/...`, host mengikuti region).
- Tanpa badge hitungan (aturan suite). Badge status per baris harus kontras di tema terang dan
  gelap, dengan warna teks eksplisit.

### 8.2 Sub-tab Monitoring (Plan 2)

- Section `mist-monitoring`, order 70, di tab bersama PGN Suite. Muncul pada aset yang tertaut
  ke perangkat Mist, dan hanya untuk pemegang `plugin_mist_monitoring`.
- Isi: status, uptime, firmware, IP, last seen, waktu sinkron terakhir, jumlah klien, SSID,
  sampai 20 alarm terbaru dengan teks *"Menampilkan N dari M"*, dan tautan ke halaman Devices
  serta portal Mist.
- Aturan §5 hub: tanpa pager, render murah (hanya membaca tabel lokal, **tidak pernah**
  memanggil API Mist), dan id DOM berawalan `mist-`.
- **Mist tidak terjangkau (D16):** section tetap menampilkan data lokal terakhir dengan
  peringatan *"Data dari sinkron terakhir <waktu>; Mist tidak dapat dihubungi sejak <waktu>"*
  ketika melewati `stale_warning_minutes`. Tidak pernah kosong.

### 8.3 Setup (tab PGN Suite → Juniper Mist)

| Bagian | Isi |
|---|---|
| Koneksi | Host region; token (terenkripsi, tidak pernah ditampilkan ulang utuh); tombol **Tes koneksi** (`GET /self` → pilih org, tampilkan peran token dan peringatan kalau token punya `write`); catatan bahwa proxy diatur di Setup → General |
| Itemtype | ap / switch / gateway → itemtype |
| Field | Centang katalog §6.1; field yang tidak didukung tampil nonaktif dengan alasannya |
| Pemetaan site | Tabel site (dari sinkron terakhir) → entity + Location; site yang hilang ditandai |
| Status | Sinkron terakhir, jumlah per state, error terakhir |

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

## 10. Penanganan error dan ketersediaan

| Kejadian | Perilaku |
|---|---|
| Mist tidak terjangkau (jaringan/DNS/timeout/proxy) | Sinkron dibatalkan tanpa perubahan. Data lokal dan aset tetap. Setup dan Monitoring menampilkan peringatan basi (D16) |
| 401/403 atau `{"detail": …}` | Sama, dengan pesan "token ditolak" |
| 404 / respons HTML / bentuk JSON tak terduga | Sama, dengan pesan "respons Mist tidak dikenali" |
| 429 | Berhenti; dicoba di jadwal berikutnya. Header retry dicatat |
| `add()`/`update()` aset gagal | Perangkat `pending` + `last_error`; dicoba ulang di sinkron berikutnya |
| Itemtype tujuan tidak valid saat runtime (definisi dinonaktifkan) | `review/itemtype_unset`; dilaporkan di Setup dan selfcheck |

- Log: `files/_log/mist.log`. Token tidak pernah masuk log.
- Kesalahan cron GLPI terlihat "sukses" di halaman Automatic Actions (hub §4 2f). Verifikasi
  cron selalu lewat log plugin dan jumlah baris, bukan "last run".

## 11. Ketergantungan vendor (D16)

- Mist adalah cloud SaaS di luar kendali PGN. Plugin tidak pernah membuat fungsi GLPI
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
6. **Bentuk `uptime` dan `last_seen`** (detik/epoch) dan apakah stats switch punya
   `num_clients`. Dibaca dari probe kedua sebelum parser ditulis.
7. Kapabilitas definisi **Security** (hanya relevan kalau gateway Mist muncul).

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
  - satu sumber konstanta untuk state, alasan review, dan field (dropdown, resolver,
    controller);
  - skema: kunci `UNSIGNED`, tanggal `TIMESTAMP`.

  Setiap uji regresi harus **terlihat merah dulu** dengan bug dimasukkan kembali.
- **`tools/selfcheck.php` di VM** (boot via `vendor/autoload.php` + Kernel, bukan
  `inc/includes.php`):
  - tabel;
  - hak akses;
  - baris AutoUpdateSystem;
  - SHA ConfigTab r3 dan AssetTab r1;
  - kelas itemtype tujuan termuat dan kapabilitasnya;
  - token bisa didekripsi;
  - koneksi `GET /self`.
- **Runbook VM:**
  1. Selfcheck.
  2. Sinkron pertama **tanpa satu pun site dipetakan** → semua perangkat `site_unmapped`, **0 aset
     ditulis** (dry-run di produksi).
  3. Cek guardrail 2 (§13 butir 3).
  4. Petakan **satu** site kecil → sinkron → periksa aset dibuat di layar (bukan hanya SQL).
  5. Uji kunci: ubah satu field di aset buatan Mist → sinkron → pastikan di layar nilainya tetap.
  6. Uji adopsi pada satu switch yang sudah ada di GLPI, kalau ada.
  7. Uji Mist tidak terjangkau (DR-SOV-01).

  Langkah yang bergantung pada data produksi (perangkat hilang, serial ganda, `other_source`,
  adopsi) punya pilihan *"belum teruji di produksi"*.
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
