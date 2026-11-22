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
            `license_synced_at` TIMESTAMP NULL DEFAULT NULL,
            `license_error` TEXT NULL,
            `date_creation` TIMESTAMP NULL DEFAULT NULL,
            `date_mod` TIMESTAMP NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `entities_id` (`entities_id`),
            UNIQUE KEY `org` (`mist_host`, `org_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation");
    }

    $table = 'glpi_plugin_mist_sites';
    if (!$DB->tableExists($table)) {
        $DB->doQuery("CREATE TABLE `$table` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `plugin_mist_connections_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `site_key` VARCHAR(64) NOT NULL DEFAULT '',
            `name` VARCHAR(255) NOT NULL DEFAULT '',
            `address` TEXT NULL,
            `timezone` VARCHAR(64) NOT NULL DEFAULT '',
            `entities_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `is_mapped` TINYINT NOT NULL DEFAULT 0,
            `locations_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `is_missing` TINYINT NOT NULL DEFAULT 0,
            `last_seen` TIMESTAMP NULL DEFAULT NULL,
            `date_creation` TIMESTAMP NULL DEFAULT NULL,
            `date_mod` TIMESTAMP NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `site_key` (`plugin_mist_connections_id`, `site_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation");
    }

    $table = 'glpi_plugin_mist_devices';
    if (!$DB->tableExists($table)) {
        $DB->doQuery("CREATE TABLE `$table` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `plugin_mist_connections_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `entities_id` INT UNSIGNED NOT NULL DEFAULT 0,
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
            `prior_itemtype` VARCHAR(255) NOT NULL DEFAULT '',
            `prior_items_id` INT UNSIGNED NOT NULL DEFAULT 0,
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
            UNIQUE KEY `device_key` (`plugin_mist_connections_id`, `device_key`),
            KEY `mac` (`mac`),
            KEY `serial` (`serial`),
            KEY `item` (`itemtype`, `items_id`),
            KEY `match_state` (`match_state`),
            KEY `entities_id` (`entities_id`),
            KEY `site_key` (`site_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation");
    }

    // Licences (0.3.0): subscriptions, and usage. A usage row with license_type '' carries a site's
    // device counts; scope 'org' rows are the organisation totals (site_key '').
    $table = 'glpi_plugin_mist_licenses';
    if (!$DB->tableExists($table)) {
        $DB->doQuery("CREATE TABLE `$table` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `plugin_mist_connections_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `license_key` VARCHAR(64) NOT NULL DEFAULT '',
            `subscription_key` VARCHAR(64) NOT NULL DEFAULT '',
            `type` VARCHAR(32) NOT NULL DEFAULT '',
            `quantity` INT UNSIGNED NOT NULL DEFAULT 0,
            `remaining_quantity` INT UNSIGNED NOT NULL DEFAULT 0,
            `start_time` TIMESTAMP NULL DEFAULT NULL,
            `end_time` TIMESTAMP NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `plugin_mist_connections_id` (`plugin_mist_connections_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation");
    }

    $table = 'glpi_plugin_mist_license_usage';
    if (!$DB->tableExists($table)) {
        $DB->doQuery("CREATE TABLE `$table` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `plugin_mist_connections_id` INT UNSIGNED NOT NULL DEFAULT 0,
            `scope` VARCHAR(8) NOT NULL DEFAULT 'org',
            `site_key` VARCHAR(64) NOT NULL DEFAULT '',
            `license_type` VARCHAR(32) NOT NULL DEFAULT '',
            `used` INT UNSIGNED NOT NULL DEFAULT 0,
            `num_devices` INT UNSIGNED NOT NULL DEFAULT 0,
            `num_aps` INT UNSIGNED NOT NULL DEFAULT 0,
            `num_switches` INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`),
            KEY `plugin_mist_connections_id` (`plugin_mist_connections_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation");
    }

    plugin_mist_upgrade_schema();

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

    // A development instance created before connections existed. Its rows keep connection 0
    // and are flagged by selfcheck (connections/orphans); they are never deleted here.
    foreach (['glpi_plugin_mist_sites' => 'site_key', 'glpi_plugin_mist_devices' => 'device_key'] as $t => $key) {
        if ($DB->tableExists($t) && !$DB->fieldExists($t, 'plugin_mist_connections_id')) {
            $DB->doQuery("ALTER TABLE `$t` ADD `plugin_mist_connections_id` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `id`, DROP INDEX `$key`, ADD UNIQUE KEY `$key` (`plugin_mist_connections_id`, `$key`)");
        }
    }

    // 0.2.4-rc3: root entity (id 0) can be a mapping target, so "mapped" is its own flag.
    $sites = 'glpi_plugin_mist_sites';
    if ($DB->tableExists($sites) && !$DB->fieldExists($sites, 'is_mapped')) {
        $DB->doQuery("ALTER TABLE `$sites` ADD `is_mapped` TINYINT NOT NULL DEFAULT 0 AFTER `entities_id`");
        $DB->doQuery("UPDATE `$sites` SET `is_mapped` = 1 WHERE `entities_id` > 0");
    }

    if ($DB->tableExists($devices) && !$DB->fieldExists($devices, 'prior_itemtype')) {
        $DB->doQuery("ALTER TABLE `$devices` ADD `prior_itemtype` VARCHAR(255) NOT NULL DEFAULT '' AFTER `items_id`, ADD `prior_items_id` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `prior_itemtype`");
    }

    $conns = 'glpi_plugin_mist_connections';
    if ($DB->tableExists($conns) && !$DB->fieldExists($conns, 'license_synced_at')) {
        $DB->doQuery("ALTER TABLE `$conns` ADD `license_synced_at` TIMESTAMP NULL DEFAULT NULL AFTER `last_sync_counts`");
    }
    if ($DB->tableExists($conns) && !$DB->fieldExists($conns, 'license_error')) {
        $DB->doQuery("ALTER TABLE `$conns` ADD `license_error` TEXT NULL AFTER `license_synced_at`");
    }
}
