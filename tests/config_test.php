<?php

require __DIR__ . '/bootstrap.php';
load_src('State', 'Assets/FieldCatalog', 'Assets/ItemtypeMap', 'Config');

use GlpiPlugin\Mist\Assets\FieldCatalog;
use GlpiPlugin\Mist\Assets\ItemtypeMap;
use GlpiPlugin\Mist\Config;
use GlpiPlugin\Mist\State;

$offered = ['NetworkEquipment', 'Glpi\\CustomAsset\\WirelessAsset'];
$base = [
    'mist_host'       => 'api.ac2.mist.com',
    'itemtype_ap'     => 'Glpi\\CustomAsset\\WirelessAsset',
    'itemtype_switch' => 'NetworkEquipment',
    'itemtype_gateway'=> '',
    'update_fields'   => ['name', 'firmware'],
    'asset_sync_days' => '14',
];

$r = Config::sanitize($base, $offered);
check('valid post has no errors', $r['errors'] === [], implode('; ', $r['errors']));
check('host kept', $r['values']['mist_host'] === 'api.ac2.mist.com');
check('itemtypes kept', $r['values']['itemtype_ap'] === 'Glpi\\CustomAsset\\WirelessAsset' && $r['values']['itemtype_switch'] === 'NetworkEquipment');
check('empty itemtype allowed (type not imported)', $r['values']['itemtype_gateway'] === '');
check('update_fields stored as JSON in catalog order', $r['values']['update_fields'] === '["name","firmware"]');
check('blank token keeps stored token', !array_key_exists('api_token', $r['values']));

$r = Config::sanitize(['api_token' => '  abc123  '] + $base, $offered);
check('new token trimmed and stored', ($r['values']['api_token'] ?? null) === 'abc123');
$r = Config::sanitize(['api_token' => 'Token abc123'] + $base, $offered);
check('pasted "Token " prefix removed', ($r['values']['api_token'] ?? null) === 'abc123');
$r = Config::sanitize(['api_token_clear' => '1', 'api_token' => 'x'] + $base, $offered);
check('clear wins over a typed token', ($r['values']['api_token'] ?? null) === '');

$r = Config::sanitize(['mist_host' => 'evil.example.com'] + $base, $offered);
check('unknown host rejected', $r['errors'] !== [] && !isset($r['values']['mist_host']));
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
check('defaults: ac2 host', Config::DEFAULTS['mist_host'] === 'api.ac2.mist.com');
check('token is the only secured key', Config::SECURED === ['api_token']);
check('every device type has a config key', array_diff(array_map([ItemtypeMap::class, 'configKey'], ItemtypeMap::DEVICE_TYPES), array_keys(Config::DEFAULTS)) === []);

check('catalog keys', FieldCatalog::KEYS === ['name', 'model', 'type', 'network', 'firmware', 'location']);
check('catalog filter keeps order and drops unknown', FieldCatalog::filter(['firmware', 'bogus', 'name']) === ['name', 'firmware']);
check('every catalog key has a label', array_keys(FieldCatalog::labels()) === FieldCatalog::KEYS);
check('state labels cover every state', array_keys(State::stateLabels()) === State::STATES);
check('reason labels cover every reason', array_keys(State::reasonLabels()) === State::REASONS);

done();
