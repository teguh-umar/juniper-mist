<?php

require __DIR__ . '/bootstrap.php';
load_src('SuiteConfig');

use GlpiPlugin\Mist\SuiteConfig;

check('read-only token -> no warning', SuiteConfig::tokenWarning([['role' => 'read'], ['role' => 'read']]) === null);
check('write role -> warning', SuiteConfig::tokenWarning([['role' => 'read'], ['role' => 'write']]) !== null);
check('admin role -> warning', SuiteConfig::tokenWarning([['role' => 'admin']]) !== null);

$src = (string) file_get_contents(MIST_ROOT . '/src/SuiteConfig.php');
check('Save button echoed', str_contains($src, "echo '<div class=\"mt-2\">' . \\Html::submit("));
check('tab POST carries _from_pgnsuite', str_contains($src, 'self::FROM_SUITE_FIELD'));
check('form posts to the plugin controller', str_contains($src, "getPrefixedUrl('/plugins/mist/front/config.php')"));
check('no token input on the instance page (it lives on the connection form)', !str_contains($src, 'api_token'));
check('connection list is entity-restricted (rule 5)', str_contains($src, '(new DbConnectionStore())->visible()') && !str_contains($src, '->active()'));
check('instance settings are editable only with core config UPDATE', str_contains($src, "Session::haveRight('config', UPDATE)"));
check('no count badges in headings', !preg_match('/<h\d[^>]*>[^<]*<span class="badge/', $src));

$ctl = (string) file_get_contents(MIST_ROOT . '/front/config.php');
check('instance update needs core config UPDATE', str_contains($ctl, "Session::checkRight('config', UPDATE)"));
check('schedule now needs plugin config UPDATE', str_contains($ctl, 'Session::checkRight(RightDefinition::CONFIG, UPDATE)'));
check('controller never calls checkCSRF', !str_contains($ctl, 'checkCSRF'));
check('redirect to the tab only when posted from it', str_contains($ctl, 'SuiteConfig::FROM_SUITE_FIELD'));
check('changing the interval updates the cron frequency', str_contains($ctl, 'Cron::setFrequency('));
check('schedule now never runs the sync inline', str_contains($ctl, 'Cron::scheduleNow()') && !str_contains($ctl, 'cronDeviceSync('));
check('instance controller no longer saves connections or site maps', !str_contains($ctl, 'saveMapping') && !str_contains($ctl, 'test_connection'));

done();
