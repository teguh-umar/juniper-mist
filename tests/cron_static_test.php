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
check('one connection failing never stops the others', (bool) preg_match('/foreach \(\$connections as \$conn\) \{\s*if \(self::syncOne\(\$task, \$conn, \$now\)\) \{\s*\$done\+\+;\s*\}\s*\}/', $src));
check('no active connection is a log line, not an error', str_contains($src, 'no active Mist connection'));
check('failure path never advances last_sync_at', (bool) preg_match('/catch \(ClientException \$e\) \{(?:(?!last_sync_at).)*?return false;/s', $src));
check('token never logged', !preg_match('/logInFile\([^;]*token/i', $src));
check('lock taken before the sync', strpos($src, '->acquire(') < strpos($src, '->run('));
check('lock released after the loop', str_contains($src, '$lock->release()') && str_contains($src, 'if (!$lock->acquire(0))'));
check('schedule now only resets lastrun (never runs the sync in the request)', str_contains($src, "'lastrun' => null") && !preg_match('/function scheduleNow.*?->run\(/s', $src));
check('any other Throwable also records an error status without touching last_sync_at', (bool) preg_match('/catch \(\\\\Throwable \$e\) \{(?:(?!last_sync_at).)*?saveStatus\(\$id, \[\'last_sync_status\' => \'error: \'(?:(?!last_sync_at).)*?return false;/s', $src));
check('every logInFile(mist) call forces the write', preg_match_all("/logInFile\('mist'/", $src) >= 1 && preg_match_all("/logInFile\('mist',[^;]*, true\);/", $src) === preg_match_all("/logInFile\('mist'/", $src));
check('client and DeviceSync are built inside the try', strpos($src, 'try {', strpos($src, 'function syncOne')) < strpos($src, 'self::buildClient('));
check('proxy from GLPI config', str_contains($src, 'Client::proxyFromGlpi('));
check('cron reads every active connection without an entity restriction', str_contains($src, '(new DbConnectionStore())->active()') && !str_contains($src, 'getEntitiesRestrictCriteria'));
check('stores and sync are scoped to the connection', str_contains($src, 'new DbSiteStore($id)') && str_contains($src, 'new DbDeviceStore($id)') && str_contains($src, "(int) \$conn['entities_id']"));
check('status is saved on the connection row, not in instance config', !str_contains($src, "Config::set(['last_sync") && str_contains($src, "'last_sync_at' => \$now"));

// Licence sync after the device sync (0.3.0).
$lic_at = strpos($src, 'new LicenseSync(');
$status_at = strpos($src, "'last_sync_counts' => (string) json_encode(\$counts)");
check('licence sync exists and runs after the device-sync status is saved', $lic_at !== false && $status_at !== false && $lic_at > $status_at);
$lic_block = $lic_at === false ? '' : substr($src, strrpos(substr($src, 0, $lic_at), 'try {'), strpos($src, '$task->addVolume') - strrpos(substr($src, 0, $lic_at), 'try {'));
check('licence sync sits in its own try with a Throwable catch', str_contains($lic_block, 'catch (\Throwable $e)'));
check('licence failure is stored in license_error, never in last_sync_status', str_contains($lic_block, "'license_error' => substr(") && !str_contains($lic_block, 'last_sync_status'));
check('licence success clears license_error and stamps license_synced_at', str_contains($lic_block, "'license_synced_at' => \$now, 'license_error' => ''"));
check('licence failure never makes syncOne return false', !str_contains($lic_block, 'return false'));
check('licence failure is logged with the forced write and without the token', str_contains($lic_block, "logInFile('mist'") && !preg_match('/logInFile\([^;]*token/i', $lic_block));
check('one client is built and shared by both syncs', substr_count($src, 'self::buildClient(') === 1 && str_contains($src, '$client = self::buildClient($conn);'));
check('licence rows are written through the connection-scoped store', str_contains($lic_block, 'new DbLicenseStore($id)'));

$dev = (string) file_get_contents(MIST_ROOT . '/src/Sync/DbDeviceStore.php');
check('device JSON columns encoded', str_contains($dev, "json_encode(\$row['adoption_diff']") && str_contains($dev, "json_encode(\$row['signals']"));
check('missing marks only rows not yet missing', str_contains($dev, "'is_missing' => 0"));
check('markMissing stamps date_mod', str_contains($dev, '[\'is_missing\' => 1, \'missing_since\' => $now, \'date_mod\' => $now]'));

check('licence closure and run() no longer carry a time', str_contains($src, 'static function (array $subs, array $summary, array $usages) use ($id): void {') && str_contains($src, '->replaceAll($subs, $summary, $usages);') && str_contains($src, "}))->run();"));

done();
