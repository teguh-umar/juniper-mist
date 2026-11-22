<?php

require __DIR__ . '/bootstrap.php';
require MIST_ROOT . '/setup.php';

$v = plugin_version_mist();
check('plugin name', $v['name'] === 'Juniper Mist');
check('version constant used', $v['version'] === PLUGIN_MIST_VERSION);
check('GLPI 11 only', $v['requirements']['glpi']['min'] === '11.0.0' && $v['requirements']['glpi']['max'] === '11.99.99');
check('prerequisites ok', plugin_mist_check_prerequisites() === true);

$composer = json_decode((string) file_get_contents(MIST_ROOT . '/composer.json'), true);
check('composer.json is valid JSON', is_array($composer), json_last_error_msg());
check('PSR-4 maps GlpiPlugin\\Mist\\ to src/', ($composer['autoload']['psr-4']['GlpiPlugin\\Mist\\'] ?? null) === 'src/');

check('release version is 0.3.1-rc1', PLUGIN_MIST_VERSION === '0.3.1-rc1');

done();
