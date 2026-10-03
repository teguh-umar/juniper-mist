<?php

require __DIR__ . '/bootstrap.php';
load_src('SuiteConfig');

use GlpiPlugin\Mist\SuiteConfig;

check('read-only token -> no warning', SuiteConfig::tokenWarning([['role' => 'read'], ['role' => 'read']]) === null);
check('write role -> warning', SuiteConfig::tokenWarning([['role' => 'read'], ['role' => 'write']]) !== null);
check('admin role -> warning', SuiteConfig::tokenWarning([['role' => 'admin']]) !== null);

$src = (string) file_get_contents(MIST_ROOT . '/src/SuiteConfig.php');
check('token input never carries the stored value', (bool) preg_match('/name="api_token" value=""/', $src));
check('Save button echoed', str_contains($src, 'echo \\Html::submit(') || str_contains($src, "echo '<div class=\"mt-2\">' . \\Html::submit("));
check('tab POST carries _from_pgnsuite', str_contains($src, 'self::FROM_SUITE_FIELD'));
check('form posts to the plugin controller', str_contains($src, "getPrefixedUrl('/plugins/mist/front/config.php')"));
check('root entity cannot be a mapping target', str_contains($src, "'condition'") && str_contains($src, "['>', 0]"));
check('no count badges in headings', !preg_match('/<h\d[^>]*>[^<]*<span class="badge/', $src));

$ctl = (string) file_get_contents(MIST_ROOT . '/front/config.php');
check('controller checks plugin config right', str_contains($ctl, 'Session::checkRight(RightDefinition::CONFIG, UPDATE)'));
check('controller never calls checkCSRF', !str_contains($ctl, 'checkCSRF'));
check('redirect to the tab only when posted from it', str_contains($ctl, 'SuiteConfig::FROM_SUITE_FIELD'));
check('changing the interval updates the cron frequency', str_contains($ctl, 'Cron::setFrequency('));
check('schedule now never runs the sync inline', str_contains($ctl, 'Cron::scheduleNow()') && !str_contains($ctl, 'cronDeviceSync('));

done();
