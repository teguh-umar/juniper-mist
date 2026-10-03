<?php

require __DIR__ . '/bootstrap.php';
load_src('Assets/ItemtypeMap');

use GlpiPlugin\Mist\Assets\ItemtypeMap;

$defs = [
    'Glpi\\CustomAsset\\WirelessAsset' => ['system_name' => 'Wireless', 'label' => 'Wireless'],
    'Glpi\\CustomAsset\\SecurityAsset' => ['system_name' => 'Security', 'label' => 'Security'],
    'Glpi\\CustomAsset\\StorageAsset'  => ['system_name' => 'Storage',  'label' => 'Storage'],
];
$d = ItemtypeMap::defaults($defs);
check('AP defaults to Wireless custom asset', $d['ap'] === 'Glpi\\CustomAsset\\WirelessAsset');
check('switch defaults to NetworkEquipment', $d['switch'] === 'NetworkEquipment');
check('gateway defaults to Security custom asset', $d['gateway'] === 'Glpi\\CustomAsset\\SecurityAsset');

$byLabel = ItemtypeMap::defaults(['Glpi\\CustomAsset\\WifiApAsset' => ['system_name' => 'WifiAp', 'label' => 'wireless']]);
check('definition found by label, case-insensitive', $byLabel['ap'] === 'Glpi\\CustomAsset\\WifiApAsset');

$none = ItemtypeMap::defaults([]);
check('missing Wireless definition leaves AP empty', $none['ap'] === '');
check('missing Security definition leaves gateway empty', $none['gateway'] === '');
check('switch never depends on definitions', $none['switch'] === 'NetworkEquipment');

check('device types are exactly ap/switch/gateway', ItemtypeMap::DEVICE_TYPES === ['ap', 'switch', 'gateway']);
check('every device type has a GLPI type name', array_keys(ItemtypeMap::TYPE_NAMES) === ItemtypeMap::DEVICE_TYPES);
check('config key', ItemtypeMap::configKey('ap') === 'itemtype_ap');

done();
