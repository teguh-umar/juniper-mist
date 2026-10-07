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
foreach (['entities_id', 'device_key', 'mac', 'serial', 'name', 'hostname', 'model', 'sku', 'device_type', 'site_key', 'ip_address', 'firmware', 'status', 'uptime_seconds', 'mist_last_seen', 'notes', 'status_synced_at', 'itemtype', 'items_id', 'match_state', 'match_source', 'review_reason', 'is_adopted', 'adoption_diff', 'signals', 'is_manual', 'is_missing', 'missing_since', 'last_error', 'last_sync', 'date_creation', 'date_mod'] as $c) {
    check("devices.{$c} exists", isset($devices[$c]));
}
$sites = $cols_of['glpi_plugin_mist_sites'] ?? [];
foreach (['site_key', 'name', 'address', 'timezone', 'entities_id', 'locations_id', 'is_missing', 'last_seen', 'date_creation', 'date_mod'] as $c) {
    check("sites.{$c} exists", isset($sites[$c]));
}
check('devices.device_key is UNIQUE', (bool) preg_match('/UNIQUE KEY `device_key` \(`device_key`\)/', $src));
check('sites.site_key is UNIQUE', (bool) preg_match('/UNIQUE KEY `site_key` \(`site_key`\)/', $src));
check('cron registered in CLI mode', str_contains($src, "CronTask::register(Cron::class, 'DeviceSync'") && str_contains($src, 'CronTask::MODE_EXTERNAL'));
check('cron frequency from config', str_contains($src, 'Config::syncSeconds()'));
check('AutoUpdateSystem "Juniper Mist" ensured', str_contains($src, "define('MIST_AUTOUPDATE_NAME', 'Juniper Mist')") && str_contains($src, 'AutoUpdateSystem'));
check('item-type defaults only fill empty keys', str_contains($src, "Config::get(\$key) === ''"));

$un = (string) @file_get_contents(MIST_ROOT . '/install/uninstall.php');
check('uninstall drops both tables', str_contains($un, 'glpi_plugin_mist_devices') && str_contains($un, 'glpi_plugin_mist_sites'));
check('uninstall keeps the AutoUpdateSystem row (assets still reference it)', !str_contains($un, 'AutoUpdateSystem'));

check('devices.entities_id is indexed', str_contains($src, 'KEY `entities_id` (`entities_id`)'));
check('upgrade adds entities_id to an existing devices table', str_contains($src, 'ALTER TABLE') && str_contains($src, 'function plugin_mist_upgrade_schema'));

done();
