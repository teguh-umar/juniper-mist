<?php

require __DIR__ . '/bootstrap.php';
load_src('State', 'Assets/FieldCatalog', 'Assets/ItemtypeMap', 'Config');

use GlpiPlugin\Mist\Assets\FieldCatalog;
use GlpiPlugin\Mist\Assets\ItemtypeMap;
use GlpiPlugin\Mist\Config;
use GlpiPlugin\Mist\State;

$offered = ['NetworkEquipment', 'Glpi\\CustomAsset\\WirelessAsset'];
$base = [
    'itemtype_ap'     => 'Glpi\\CustomAsset\\WirelessAsset',
    'itemtype_switch' => 'NetworkEquipment',
    'itemtype_gateway'=> '',
    'update_fields'   => ['name', 'firmware'],
    'asset_sync_days' => '14',
];

$r = Config::sanitize($base, $offered);
check('valid post has no errors', $r['errors'] === [], implode('; ', $r['errors']));
check('itemtypes kept', $r['values']['itemtype_ap'] === 'Glpi\\CustomAsset\\WirelessAsset' && $r['values']['itemtype_switch'] === 'NetworkEquipment');
check('empty itemtype allowed (type not imported)', $r['values']['itemtype_gateway'] === '');
check('update_fields stored as JSON in catalog order', $r['values']['update_fields'] === '["name","firmware"]');
check('connection settings are no longer instance config', !array_key_exists('mist_host', $r['values']) && !array_key_exists('api_token', $r['values']));

$r = Config::sanitize(['itemtype_ap' => 'Computer'] + $base, $offered);
check('itemtype not offered rejected', $r['errors'] !== [] && !isset($r['values']['itemtype_ap']));
$r = Config::sanitize(['update_fields' => ['name', 'states_id', 'location']] + $base, $offered);
check('unknown field keys dropped', $r['values']['update_fields'] === '["name","location"]');
$r = Config::sanitize(['update_fields' => null] + $base, $offered);
check('no field ticked = empty list, not default', $r['values']['update_fields'] === '[]');
foreach (['0', '366', 'x'] as $bad) {
    $r = Config::sanitize(['asset_sync_days' => $bad] + $base, $offered);
    check("sync days {$bad} rejected", $r['errors'] !== [] && !isset($r['values']['asset_sync_days']));
}

check('defaults: AP/switch/gateway keys exist', isset(Config::DEFAULTS['itemtype_ap'], Config::DEFAULTS['itemtype_switch'], Config::DEFAULTS['itemtype_gateway']));
check('defaults: field list is catalog default', json_decode(Config::DEFAULTS['update_fields'], true) === FieldCatalog::DEFAULT_ENABLED);
check('defaults: 14-day sync', Config::DEFAULTS['asset_sync_days'] === '14');
foreach (['mist_host', 'api_token', 'org_key', 'org_name', 'token_roles', 'last_sync_at', 'last_sync_status', 'last_sync_counts'] as $moved) {
    check("{$moved} moved to the connection record", !array_key_exists($moved, Config::DEFAULTS) && in_array($moved, Config::LEGACY_KEYS, true));
}
check('Config has no secured keys any more', !defined(Config::class . '::SECURED'));
check('hosts list stays for the connection form', in_array('api.ac2.mist.com', Config::HOSTS, true));
check('every device type has a config key', array_diff(array_map([ItemtypeMap::class, 'configKey'], ItemtypeMap::DEVICE_TYPES), array_keys(Config::DEFAULTS)) === []);

// Runtime fallback for an empty AP item type (rc4).
$defs = [
    'Glpi\\CustomAsset\\WirelessAsset' => ['system_name' => 'Wireless', 'label' => 'Wireless'],
    'Glpi\\CustomAsset\\SecurityAsset' => ['system_name' => 'Security', 'label' => 'Security'],
];
check('fallback: empty AP takes the Wireless default', Config::resolveItemtype('', 'ap', $defs) === 'Glpi\\CustomAsset\\WirelessAsset');
check('fallback: a stored AP type always wins', Config::resolveItemtype('NetworkEquipment', 'ap', $defs) === 'NetworkEquipment');
check('fallback: empty AP with no Wireless definition stays empty', Config::resolveItemtype('', 'ap', []) === '');
check('fallback: empty gateway stays empty (not imported)', Config::resolveItemtype('', 'gateway', $defs) === '');
check('fallback: empty switch stays empty', Config::resolveItemtype('', 'switch', $defs) === '');
check('fallback: only the AP is a fallback type', Config::FALLBACK_TYPES === ['ap']);
$cfg_src = (string) file_get_contents(MIST_ROOT . '/src/Config.php');
check('fallback: itemtypeFor goes through resolveItemtype and CustomAssets', str_contains($cfg_src, 'self::resolveItemtype($stored, $device_type, self::$definitions)') && str_contains($cfg_src, 'CustomAssets::definitions()'));
check('fallback: never persisted (no set() inside itemtypeFor)', !preg_match('/function itemtypeFor.*?self::set\(/s', $cfg_src));

check('catalog keys', FieldCatalog::KEYS === ['name', 'model', 'type', 'network', 'firmware', 'location']);
check('catalog filter keeps order and drops unknown', FieldCatalog::filter(['firmware', 'bogus', 'name']) === ['name', 'firmware']);
check('every catalog key has a label', array_keys(FieldCatalog::labels()) === FieldCatalog::KEYS);
check('state labels cover every state', array_keys(State::stateLabels()) === State::STATES);
check('reason labels cover every reason', array_keys(State::reasonLabels()) === State::REASONS);

done();
