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
check('actions require config UPDATE', substr_count((string) file_get_contents(MIST_ROOT . '/front/device.form.php'), 'Session::checkRight(RightDefinition::CONFIG, UPDATE)') === 6);
check('form page uses displayFullPageForItem with the shared sector', str_contains((string) file_get_contents(MIST_ROOT . '/front/device.form.php'), "[\\GlpiPlugin\\Pgnsuite\\Menu::SECTOR, 'mist', 'device']"));
check('no count badge markup', !preg_match('/badge[^"]*"[^>]*>\s*\d/', $src));

$form = (string) file_get_contents(MIST_ROOT . '/front/device.form.php');
check('every action reports the method result (no assumed success)', substr_count($form, '$error = $device->') === 6);
check('Device::canUpdate follows plugin_mist_config, not the read-only monitoring right', (bool) preg_match('/function canUpdate\(\): bool\s*\{[^}]*Session::haveRight\(RightDefinition::CONFIG, UPDATE\)/s', $src));
check('all six actions check the ROW first (suite rule 17)', substr_count($src, '$this->can($id, UPDATE)') === 6);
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
check('moveToType method exists', str_contains($src, 'public function moveToType('));
check('moveToType checks the row before anything else', (bool) preg_match('/function moveToType\(int \$id, string \$itemtype, bool \$trash_old = false\): \?string\s*\{\s*if \(!\$this->can\(\$id, UPDATE\)\)/', $src));
check('moveToType refuses moving to the same itemtype', str_contains($src, "\$itemtype === (string) \$f['itemtype']"));
check('moveToType excludes the devices own current link from the duplicate-serial/MAC check', str_contains($src, "\$o['itemtype'] . '#' . \$o['items_id'] !== \$exclude"));
check('moveToType guards bySerial inside the empty-serial check', (bool) preg_match('/function moveToType.*?if \(\$serial !== \'\'\) \{[^}]*bySerial/s', $src));
check('moveToType guards byMac inside the empty-mac check', (bool) preg_match('/function moveToType.*?if \(\$mac !== \'\'\) \{[^}]*byMac/s', $src));
check('moveToType checks the relink write result (no orphan on failure)', str_contains($src, '$linked = $this->update(') && str_contains($src, 'if (!$linked)'));
check('moveToType checks the site entity is accessible before matching', str_contains($src, "Session::haveAccessToEntity((int) \$site['entities_id'])"));
check('moveToType requires the site to be mapped', str_contains($src, 'map it in Setup first'));
check('moveToType locks the row as manual, like pin', (bool) preg_match('/function moveToType.*?(?=\n    public function|\n    private function|\z)/s', $src, $mv) && str_contains($mv[0], 'State::S_MANUAL'));
check('moveToType has a trash_old parameter defaulting to false (old behaviour unchanged by default)', (bool) preg_match('/function moveToType\(int \$id, string \$itemtype, bool \$trash_old = false\): \?string/', $src));
check('every ->delete( call in moveToType is inside the if ($trash_old) block, none outside it', (function () use ($src) {
    if (!preg_match('/function moveToType.*?(?=\n    public function|\n    private function|\z)/s', $src, $body)) {
        return false;
    }
    $total = preg_match_all('/->delete\(/', $body[0]);
    if (!preg_match('/if \(\$trash_old\) \{(.*?)\}/s', $body[0], $block)) {
        return $total === 0;
    }
    return $total === preg_match_all('/->delete\(/', $block[1]);
})());
check('moveToType never calls purge/deleteFromDB/trash/trashBin/restore/dropTable directly - only the one gated ->delete(', !preg_match('/function moveToType.*?(?=\n    public function|\n    private function|\z)/s', $src, $mv4) ? false : !preg_match('/->\s*(purge|deleteFromDB|trash|trashBin|restore|dropTable)\s*\(|::\s*delete/', $mv4[0]));
check('moveToType never purges (force delete) the old asset - every ->delete( call in the method is the exact one-argument trash form', !preg_match('/function moveToType.*?(?=\n    public function|\n    private function|\z)/s', $src, $mv3) ? false : preg_match_all('/->delete\(/', $mv3[0]) === preg_match_all('/->delete\(\[\'id\'\s*=>\s*\(int\)\s*\$f\[\'items_id\'\]\]\);/', $mv3[0]));
check('moveToType checks maybeDeleted() before ever calling delete() (an itemtype without trash support must never be force-purged)', (bool) preg_match('/\$old->maybeDeleted\(\)\s*&&\s*\$old->can\(/', $src));
check('front/device.form.php reads the trash_old checkbox and passes it through', str_contains((string) file_get_contents(MIST_ROOT . '/front/device.form.php'), "\$trash_old = !empty(\$_POST['move_trash_old']);"));
check('front/device.form.php actually passes trash_old to moveToType (not just reads it)', (bool) preg_match('/moveToType\(\$id,\s*\(string\)\s*\(\$_POST\[\'move_itemtype\'\]\s*\?\?\s*\'\'\),\s*\$trash_old\)/', (string) file_get_contents(MIST_ROOT . '/front/device.form.php')));
check('the trashed-branch message is honest about it being conditional on rights', str_contains((string) file_get_contents(MIST_ROOT . '/front/device.form.php'), 'is trashed if you have the right to delete it'));
check('the trash-old checkbox is checked by default (avoid leaving a duplicate asset by default)', (bool) preg_match('/<input[^>]*name=[\'"]move_trash_old[\'"][^>]*>/', $src, $chk) && str_contains($chk[0], 'checked'));
check('front/device.form.php wires move_type', str_contains((string) file_get_contents(MIST_ROOT . '/front/device.form.php'), "isset(\$_POST['move_type'])"));
check('search option 21 filters/displays the GLPI asset type', str_contains($src, "\$o(21, 'itemtype', __('GLPI asset type', 'mist'), 'specific'"));
check('itemtype column resolves to a readable type name', str_contains($src, "'itemtype'      => htmlescape(\$v !== '' && class_exists(\$v) ? \$v::getTypeName(1) : \$v),"));
check('itemtype filter dropdown offers the configured asset types, guarded against a type no longer loadable', str_contains($src, "'itemtype'      => array_combine(self::mappedItemtypes(), array_map(static fn (string \$t): string => class_exists(\$t) ? \$t::getTypeName(1) : \$t, self::mappedItemtypes())),"));
check('moveToType records the prior link for the needs-cleanup indicator', str_contains($src, "'prior_itemtype' => (string) \$f['itemtype'],") && str_contains($src, "'prior_items_id' => (int) \$f['items_id'],"));
check('moveToType carries the old model\'s picture (picture_front/picture_rear) to the new model', str_contains($src, "foreach (['picture_front', 'picture_rear'] as \$field)"));
check('the picture copy never overwrites an existing picture on the new model', str_contains($src, "empty(\$old_model->fields[\$field]) || !empty(\$new_model->fields[\$field])"));
check('the picture copy is wrapped so a failure never undoes an already-successful move', (bool) preg_match('/\} catch \(\\\\Throwable \$e\) \{\s*\/\/ Best-effort only: a picture-copy failure never undoes an already-successful move\./', $src));
check('the picture copy checks UPDATE rights on the new model before writing it', str_contains($src, '$new_model->can($new_model_id, UPDATE)'));
check('the picture copy copies the FILE to a new name, never shares one file between two models', str_contains($src, 'copy($src_file, GLPI_PICTURE_DIR'));
check('the picture-copy block never writes to the old asset or old model - only $new_model->update( appears inside it', (bool) preg_match('/\/\/ Best-effort: carry the old asset\'s Model picture.*?try \{(.*?)\} catch \(\\\\Throwable \$e\) \{/s', $src, $blk) && !preg_match('/\$old_(item|model)->\s*(update|add|delete|purge|trash)\s*\(/', $blk[1]) && str_contains($blk[1], '$new_model->update('));

$asec = (string) file_get_contents(MIST_ROOT . '/src/AssetSection.php');
check('AssetSection.php exists and defines class AssetSection', is_file(MIST_ROOT . '/src/AssetSection.php') && str_contains($asec, 'final class AssetSection'));
check('provide() returns [] when deviceFor() finds no Mist device (null-check before building the section)', (bool) preg_match('/function provide\(.*?if \(\$device === null\) \{\s*return \[\];\s*\}\s*return \[\[/s', $asec));
check('AssetSection never calls ->update( on anything', !str_contains($asec, '->update('));
check('AssetSection never calls ->add( on anything', !str_contains($asec, '->add('));
check('AssetSection never calls ->delete( on anything', !str_contains($asec, '->delete('));
check('AssetSection never purges or trashes anything', !str_contains($asec, '->purge(') && !str_contains($asec, '->trash('));
check('deviceFor() checks can(..., READ) before returning the device (no Mist data for an unauthorized user)', (bool) preg_match('/function deviceFor\(.*?->can\(\(int\) \$device->fields\[\'id\'\], READ\)\)\s*\{\s*return null;\s*\}\s*return \$device;/s', $asec));
check('render() shows the Notes in Mist label', (bool) preg_match('/function render\(.*?__s\(\'Notes in Mist\', \'mist\'\)/s', $asec));
check('render() shows the State label too', str_contains($asec, "__s('State')"));
check('render() shows the Review reason only when non-empty (no clutter on a normal Linked row)', (bool) preg_match('/if \(\$reason !== \'\'\) \{\s*echo \'<tr>.*?Review reason/s', $asec));
check('render() uses the single shared State::reasonLabels() (hub §4: one enum, one definition)', str_contains($asec, 'State::reasonLabels()[$reason]'));

$setup = (string) file_get_contents(MIST_ROOT . '/setup.php');
check('setup.php registers the shared asset tab with Device::mappedItemtypes() (not a hardcoded list)', str_contains($setup, 'AssetTab::register(\GlpiPlugin\Mist\Device::mappedItemtypes())'));
check('setup.php wires the AssetTab::HOOK to AssetSection::provide', str_contains($setup, "\$PLUGIN_HOOKS[\\GlpiPlugin\\Pgnsuite\\AssetTab::HOOK]['mist'] = \\GlpiPlugin\\Mist\\AssetSection::class . '::provide';"));
check('Create new asset button is hidden (with a hint) while the Mist site is unmapped', str_contains($src, 'public static function siteUsable(') && str_contains($src, "!self::siteUsable((string) \$f['site_key'], \$cid)") && str_contains($src, 'its Mist site is not mapped. Map the site in Setup first'));
check('createAsset only for unlinked devices, wired to create_asset', str_contains($src, 'This device already has a GLPI asset') && str_contains($form, "isset(\$_POST['create_asset'])") && str_contains($src, "'name' => 'create_asset'"));

done();
