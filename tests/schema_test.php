<?php

require __DIR__ . '/bootstrap.php';

// Suite schema rules (hub §4 rules 1, 2c, 2d) checked against the literal DDL.
$src = (string) @file_get_contents(MIST_ROOT . '/install/install.php');
preg_match_all(
    '/\$table = \'(\w+)\';\s*if \(!\$DB->tableExists\(\$table\)\) \{\s*\$DB->doQuery\("CREATE TABLE `\$table` \((.*?)\) ENGINE/s',
    $src,
    $tables,
    PREG_SET_ORDER
);
$names = array_column($tables, 1);
check('install creates the sites table', in_array('glpi_plugin_mist_sites', $names, true));
check('install creates the devices table', in_array('glpi_plugin_mist_devices', $names, true));
check('install creates the connections table', in_array('glpi_plugin_mist_connections', $names, true));

$cols_of = [];
foreach ($tables as [, $table, $body]) {
    check("{$table}: no DATETIME column", stripos($body, 'DATETIME') === false);
    preg_match_all('/^\s*`(\w+)`\s+([^,\n]+)/m', $body, $cols, PREG_SET_ORDER);
    foreach ($cols as [, $col, $type]) {
        $cols_of[$table][$col] = trim($type);
        if ($col === 'id' || str_ends_with($col, '_id')) {
            check("{$table}.{$col} is INT UNSIGNED", (bool) preg_match('/^INT UNSIGNED\b/i', trim($type)), trim($type));
        }
        if (str_ends_with($col, '_key')) {
            check("{$table}.{$col} external id is VARCHAR", stripos($type, 'VARCHAR') === 0);
        }
    }
}
$devices = $cols_of['glpi_plugin_mist_devices'] ?? [];
foreach (['entities_id', 'device_key', 'mac', 'serial', 'name', 'hostname', 'model', 'sku', 'device_type', 'site_key', 'ip_address', 'firmware', 'status', 'uptime_seconds', 'mist_last_seen', 'notes', 'status_synced_at', 'itemtype', 'items_id', 'prior_itemtype', 'prior_items_id', 'match_state', 'match_source', 'review_reason', 'is_adopted', 'adoption_diff', 'signals', 'is_manual', 'is_missing', 'missing_since', 'last_error', 'last_sync', 'date_creation', 'date_mod'] as $c) {
    check("devices.{$c} exists", isset($devices[$c]));
}
$sites = $cols_of['glpi_plugin_mist_sites'] ?? [];
foreach (['site_key', 'name', 'address', 'timezone', 'entities_id', 'locations_id', 'is_missing', 'last_seen', 'date_creation', 'date_mod'] as $c) {
    check("sites.{$c} exists", isset($sites[$c]));
}
$conns = $cols_of['glpi_plugin_mist_connections'] ?? [];
foreach (['name', 'entities_id', 'mist_host', 'api_token', 'org_key', 'org_name', 'token_roles', 'is_active', 'last_sync_at', 'last_sync_status', 'last_sync_counts', 'date_creation', 'date_mod'] as $c) {
    check("connections.{$c} exists", isset($conns[$c]));
}
foreach (['glpi_plugin_mist_sites', 'glpi_plugin_mist_devices'] as $t) {
    check("{$t}.plugin_mist_connections_id exists", isset($cols_of[$t]['plugin_mist_connections_id']));
}
check('devices.device_key is UNIQUE per connection', (bool) preg_match('/UNIQUE KEY `device_key` \(`plugin_mist_connections_id`, `device_key`\)/', $src));
check('sites.site_key is UNIQUE per connection', (bool) preg_match('/UNIQUE KEY `site_key` \(`plugin_mist_connections_id`, `site_key`\)/', $src));
check('connections org_key is NULL until tested (two untested connections must not collide)', (bool) preg_match('/`org_key` VARCHAR\(64\) NULL DEFAULT NULL/', $src));
check('one connection per Mist organisation', str_contains($src, 'UNIQUE KEY `org` (`mist_host`, `org_key`)'));
check('upgrade adds the connection column and swaps the unique keys', str_contains($src, 'ADD `plugin_mist_connections_id`') && str_contains($src, 'DROP INDEX'));
check('cron registered in CLI mode', str_contains($src, "CronTask::register(Cron::class, 'DeviceSync'") && str_contains($src, 'CronTask::MODE_EXTERNAL'));
check('cron frequency from config', str_contains($src, 'Config::syncSeconds()'));
check('AutoUpdateSystem "Juniper Mist" ensured', str_contains($src, "define('MIST_AUTOUPDATE_NAME', 'Juniper Mist')") && str_contains($src, 'AutoUpdateSystem'));
check('item-type defaults only fill empty keys', str_contains($src, "Config::get(\$key) === ''"));

$un = (string) @file_get_contents(MIST_ROOT . '/install/uninstall.php');
check('uninstall drops all three tables', str_contains($un, 'glpi_plugin_mist_devices') && str_contains($un, 'glpi_plugin_mist_sites') && str_contains($un, 'glpi_plugin_mist_connections'));
check('uninstall keeps the AutoUpdateSystem row (assets still reference it)', !str_contains($un, 'AutoUpdateSystem'));

check('devices.entities_id is indexed', str_contains($src, 'KEY `entities_id` (`entities_id`)'));
check('upgrade adds entities_id to an existing devices table', str_contains($src, 'ALTER TABLE') && str_contains($src, 'function plugin_mist_upgrade_schema'));
check('upgrade adds prior_itemtype/prior_items_id for the needs-cleanup indicator', str_contains($src, "ADD `prior_itemtype`") && str_contains($src, "ADD `prior_items_id`"));


// Licences (0.3.0): two per-connection tables and two status columns on the connection.
check('install creates the licences table', in_array('glpi_plugin_mist_licenses', $names, true));
check('install creates the licence usage table', in_array('glpi_plugin_mist_license_usage', $names, true));
$lic = $cols_of['glpi_plugin_mist_licenses'] ?? [];
foreach (['plugin_mist_connections_id', 'license_key', 'subscription_key', 'type', 'quantity', 'remaining_quantity', 'start_time', 'end_time'] as $c) {
    check("licenses.{$c} exists", isset($lic[$c]));
}
check('licenses.start_time/end_time are TIMESTAMP', isset($lic['start_time'], $lic['end_time']) && stripos($lic['start_time'], 'TIMESTAMP') === 0 && stripos($lic['end_time'], 'TIMESTAMP') === 0);
$use = $cols_of['glpi_plugin_mist_license_usage'] ?? [];
foreach (['plugin_mist_connections_id', 'scope', 'site_key', 'license_type', 'used', 'num_devices', 'num_aps', 'num_switches'] as $c) {
    check("license_usage.{$c} exists", isset($use[$c]));
}
check('licence tables are indexed by connection', substr_count($src, 'KEY `plugin_mist_connections_id` (`plugin_mist_connections_id`)') >= 2);
check('connections.license_synced_at/license_error exist', isset($conns['license_synced_at'], $conns['license_error']) && stripos($conns['license_synced_at'], 'TIMESTAMP') === 0);
check('upgrade guards both licence columns with fieldExists', (bool) preg_match('/fieldExists\(\$conns?, \'license_synced_at\'\)/', $src) && (bool) preg_match('/fieldExists\(\$conns?, \'license_error\'\)/', $src));
check('uninstall drops both licence tables', str_contains($un, 'glpi_plugin_mist_licenses') && str_contains($un, 'glpi_plugin_mist_license_usage'));
$conn_src = (string) file_get_contents(MIST_ROOT . '/src/Connection.php');
check('purging a connection also drops its licence rows', (bool) preg_match('/function cleanDBonPurge\(\).*?glpi_plugin_mist_licenses.*?glpi_plugin_mist_license_usage/s', $conn_src));

done();
