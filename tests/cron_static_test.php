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
check('any other Throwable also records an error status without touching last_sync_at', (bool) preg_match('/catch \(\\\\Throwable \$e\) \{(?:(?!last_sync_at).)*?Config::set\(\[\'last_sync_status\' => \'error: \'(?:(?!last_sync_at).)*?return 0;/s', $src));
check('every logInFile(mist) call forces the write', preg_match_all("/logInFile\('mist'/", $src) >= 1 && preg_match_all("/logInFile\('mist',[^;]*, true\);/", $src) === preg_match_all("/logInFile\('mist'/", $src));
check('client and DeviceSync are built inside the try', strpos($src, 'try {') < strpos($src, 'self::buildClient()'));
check('lock released only if acquired', str_contains($src, 'if ($locked)'));
check('proxy from GLPI config', str_contains($src, 'Client::proxyFromGlpi('));

$dev = (string) file_get_contents(MIST_ROOT . '/src/Sync/DbDeviceStore.php');
check('device JSON columns encoded', str_contains($dev, "json_encode(\$row['adoption_diff']") && str_contains($dev, "json_encode(\$row['signals']"));
check('missing marks only rows not yet missing', str_contains($dev, "'is_missing' => 0"));
check('markMissing stamps date_mod', str_contains($dev, '[\'is_missing\' => 1, \'missing_since\' => $now, \'date_mod\' => $now]'));

done();
