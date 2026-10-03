<?php

require __DIR__ . '/bootstrap.php';

// The gateway needs GLPI at runtime (selfcheck covers it). These checks pin the rules
// that the offline suite can see in the source.
$src = (string) file_get_contents(MIST_ROOT . '/src/Assets/GlpiAssetGateway.php');
check('every asset write passes is_dynamic', substr_count($src, "'is_dynamic' => 1") >= 2);
check('created assets get the Mist AutoUpdateSystem', str_contains($src, "'autoupdatesystems_id' => \$this->mist_aus_id"));
check('model/type fields come from core, not hard-coded', str_contains($src, 'getModelForeignKeyField()') && str_contains($src, 'getTypeForeignKeyField()'));
check('custom dropdown lookups add getSystemSQLCriteria', str_contains($src, 'getSystemSQLCriteria()'));
check('locks use core Lockedfield', str_contains($src, 'new \\Lockedfield()'));
check('never writes forbidden fields', !preg_match("/'(states_id|users_id|users_id_tech|groups_id|groups_id_tech|contact|contact_num|otherserial|comment)'\s*=>/", $src));
check('never deletes or restores assets (only lock rows are deleted)', substr_count($src, '->delete(') === substr_count($src, '$lock->delete(') && !str_contains($src, '->restore(') && !str_contains($src, '->purge('));
check('network port named Mist management', str_contains($src, "PORT_NAME = 'Mist management'"));

done();
