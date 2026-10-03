<?php

require __DIR__ . '/bootstrap.php';
if (!class_exists('CommonDBTM')) {
    eval('class CommonDBTM { public $fields = []; public static function getTable($c = null) { return "glpi_plugin_mist_devices"; } }');
}
load_src('State', 'RightDefinition', 'Assets/FieldCatalog', 'Assets/ItemtypeMap', 'Assets/AssetPlanner', 'Device');

use GlpiPlugin\Mist\Device;

$allowed = ['NetworkEquipment', 'Glpi\\CustomAsset\\WirelessAsset'];
check('pin to a mapped type ok', Device::validatePin('NetworkEquipment', 5, $allowed) === null);
check('pin to an unmapped type refused', Device::validatePin('Computer', 5, $allowed) !== null);
check('pin without asset refused', Device::validatePin('NetworkEquipment', 0, $allowed) !== null);

$diff = ['name' => ['glpi' => 'SW Lobby', 'mist' => 'sw-a'], 'location' => ['glpi' => '9', 'mist' => '5']];
check('apply Mist values writes the Mist side', Device::mistValuesToWrite($diff) === ['name' => 'sw-a', 'location' => '5']);
check('unknown keys ignored', Device::mistValuesToWrite(['states_id' => ['glpi' => '1', 'mist' => '2']]) === []);
$rows = Device::diffRows($diff);
check('diff rows labelled from the catalog', $rows[0]['key'] === 'name' && $rows[0]['label'] === 'Name' && $rows[0]['glpi'] === 'SW Lobby');
$entity_rows = Device::diffRows(['entity' => ['glpi' => '1', 'mist' => '2']]);
check('site-moved signal row is labelled Entity', $entity_rows[0]['key'] === 'entity' && $entity_rows[0]['label'] === 'Entity');

$src = (string) file_get_contents(MIST_ROOT . '/src/Device.php');
check('cannot create/delete/purge from the UI', str_contains($src, 'function canCreate(): bool') && str_contains($src, 'function canPurge(): bool'));
check('pin locks the row (human correction locks, hub §4)', str_contains($src, "'is_manual'    => 1"));
check('actions require config UPDATE', substr_count((string) file_get_contents(MIST_ROOT . '/front/device.form.php'), 'Session::checkRight(RightDefinition::CONFIG, UPDATE)') === 4);
check('form page uses displayFullPageForItem with the mist sector', str_contains((string) file_get_contents(MIST_ROOT . '/front/device.form.php'), "['central' => ['mist', 'device'], 'helpdesk' => []]"));
check('no count badge markup', !preg_match('/badge[^"]*"[^>]*>\s*\d/', $src));

done();
