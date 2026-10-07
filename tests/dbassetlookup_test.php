<?php

require __DIR__ . '/bootstrap.php';
load_src('Matching/AssetLookup', 'Matching/DbAssetLookup');

use GlpiPlugin\Mist\Matching\DbAssetLookup;

$o = static fn ($t, $id) => ['itemtype' => $t, 'items_id' => $id, 'is_dynamic' => false, 'autoupdatesystems_id' => 0];
$d = DbAssetLookup::distinctOwners([$o('NetworkEquipment', 1), $o('NetworkEquipment', 1), $o('NetworkEquipment', 2)]);
check('owners deduplicated (two ports with the same MAC on one asset = one owner)', count($d) === 2);
check('owner order kept', $d[0]['items_id'] === 1 && $d[1]['items_id'] === 2);

$src = (string) file_get_contents(MIST_ROOT . '/src/Matching/DbAssetLookup.php');
check('custom asset queries add getSystemSQLCriteria', str_contains($src, 'getSystemSQLCriteria()'));
check('lookups are never entity-scoped (cron, hub §4)', !str_contains($src, 'getEntitiesRestrictCriteria'));
check('owner() reports the asset entity', str_contains($src, "'entities_id'          => (int) (\$item->fields['entities_id'] ?? 0)"));

done();
