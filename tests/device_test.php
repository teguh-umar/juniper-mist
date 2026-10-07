<?php

require __DIR__ . '/bootstrap.php';
if (!class_exists('CommonDBTM')) {
    eval('class CommonDBTM { public $fields = []; public static function getTable($c = null) { return "glpi_plugin_mist_devices"; } }');
}
load_src('State', 'RightDefinition', 'Assets/FieldCatalog', 'Assets/ItemtypeMap', 'Assets/AssetPlanner', 'EntityScope', 'Device');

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
check('form page uses displayFullPageForItem with the shared sector', str_contains((string) file_get_contents(MIST_ROOT . '/front/device.form.php'), "[\\GlpiPlugin\\Pgnsuite\\Menu::SECTOR, 'mist', 'device']"));
check('no count badge markup', !preg_match('/badge[^"]*"[^>]*>\s*\d/', $src));

$form = (string) file_get_contents(MIST_ROOT . '/front/device.form.php');
check('every action reports the method result (no assumed success)', substr_count($form, '$error = $device->') === 4);
check('Device::canUpdate follows plugin_mist_config, not the read-only monitoring right', (bool) preg_match('/function canUpdate\(\): bool\s*\{[^}]*Session::haveRight\(RightDefinition::CONFIG, UPDATE\)/s', $src));
check('all four actions check the ROW first (suite rule 17)', substr_count($src, '$this->can($id, UPDATE)') === 4);
check('pin checks the target asset right', str_contains($src, '$asset->can($items_id, UPDATE)'));
check('pin applies the suite link-visibility rule (rule 9)', str_contains($src, 'EntityScope::assetLinkable('));
check('apply Mist values checks the asset without the link rule', str_contains($src, '$this->assetGuard((string) $this->fields[\'itemtype\'], (int) $this->fields[\'items_id\'], false)'));
check('form refuses a row the user cannot read', str_contains($src, 'if (!$this->can((int) $ID, READ))'));
check('action buttons only when the user may update this row', str_contains($src, 'if ($this->can((int) $ID, UPDATE))'));
check('asset link only for a user who can open the asset (rule 15)', str_contains($src, '$asset->can($items_id, READ)'));
check('pin picker limited to the row entity (rule 9)', str_contains($src, "'entity_restrict'  => (int) \$f['entities_id']"));
check('entity search option present (core restricts the list, rule 16)', str_contains($src, "'table' => 'glpi_entities'"));

check('form reads its connection through Connection with a rights check (rules 5, 17)', str_contains($src, 'new Connection()') && str_contains($src, '->can($cid, READ)'));
check('form no longer reads the connection row unrestricted', !str_contains($src, 'DbConnectionStore())->find('));
done();
