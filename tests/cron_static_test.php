<?php

require __DIR__ . '/bootstrap.php';
if (!class_exists('CommonGLPI')) {
    eval('class CommonGLPI {}');
}
load_src('Cron');

use GlpiPlugin\Mist\Cron;

$c = ['sites' => 50, 'fetched' => 531, 'skipped' => 0, 'created' => 3, 'updated' => 2, 'adopted' => 1, 'unchanged' => 400, 'review' => 5, 'site_unmapped' => 120, 'trashed' => 0, 'pending' => 0, 'missing' => 0];
check('summary names every count', Cron::summary($c) === 'sites 50, fetched 531, skipped 0, created 3, updated 2, adopted 1, unchanged 400, review 5, site_unmapped 120, trashed 0, pending 0, missing 0');

$src = (string) file_get_contents(MIST_ROOT . '/src/Cron.php');
check('failure path never advances last_sync_at', (bool) preg_match('/catch \(ClientException \$e\) \{(?:(?!last_sync_at).)*?return 0;/s', $src));
check('token never logged (decrypted value not concatenated into logs)', !preg_match('/logInFile\([^;]*token/i', $src));
check('lock taken before the sync', strpos($src, '->acquire(') < strpos($src, '->run('));
check('schedule now only resets lastrun (never runs the sync in the request)', str_contains($src, "'lastrun' => null") && !preg_match('/function scheduleNow.*?->run\(/s', $src));
check('proxy from GLPI config', str_contains($src, 'Client::proxyFromGlpi('));

$dev = (string) file_get_contents(MIST_ROOT . '/src/Sync/DbDeviceStore.php');
check('device JSON columns encoded', str_contains($dev, "json_encode(\$row['adoption_diff']") && str_contains($dev, "json_encode(\$row['signals']"));
check('missing marks only rows not yet missing', str_contains($dev, "'is_missing' => 0"));

done();