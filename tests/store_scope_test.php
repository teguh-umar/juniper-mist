<?php

require __DIR__ . '/bootstrap.php';

$sites = (string) file_get_contents(MIST_ROOT . '/src/Sync/DbSiteStore.php');
$devs  = (string) file_get_contents(MIST_ROOT . '/src/Sync/DbDeviceStore.php');

foreach (['sites' => $sites, 'devices' => $devs] as $name => $src) {
    check("{$name} store takes the connection id", str_contains($src, 'public function __construct(private int $connection_id)'));
    check("{$name} store never queries the table unscoped", !preg_match('/\$DB->request\(\[\'FROM\' => self::TABLE\]\)/', $src) && !preg_match('/\$DB->request\(\[\'FROM\' => self::TABLE, \'ORDER\' => \'name\'\]\)/', $src));
}
check('site upsert is keyed by connection + site', str_contains($sites, "['plugin_mist_connections_id' => \$this->connection_id, 'site_key' => \$s['site_key']]"));
check('site markMissing is scoped to the connection', str_contains($sites, "\$where = ['plugin_mist_connections_id' => \$this->connection_id, 'is_missing' => 0]"));
check('site mapping save is scoped to the connection', str_contains($sites, "['plugin_mist_connections_id' => \$this->connection_id, 'site_key' => \$site_key]"));
check('device save is keyed by connection + device', str_contains($devs, "['plugin_mist_connections_id' => \$this->connection_id, 'device_key' => \$row['device_key']]"));
check('device row stamps its connection and entity', str_contains($devs, "\$values['plugin_mist_connections_id'] = \$this->connection_id") && str_contains($devs, "'entities_id'"));
check('device markMissing is scoped to the connection', str_contains($devs, "\$where = ['plugin_mist_connections_id' => \$this->connection_id, 'is_missing' => 0]"));
check('counts are scoped to the connection', str_contains($devs, "'WHERE' => ['plugin_mist_connections_id' => \$this->connection_id]"));
check('DbDeviceStore has needsCleanup()', str_contains($devs, 'public function needsCleanup(): array'));
check('needsCleanup only reports a still-live old asset (checks is_deleted)', str_contains($devs, "empty(\$item->fields['is_deleted'])"));
check('needsCleanup skips a device re-linked back to its own prior asset', str_contains($devs, "(string) \$row['itemtype'] === (string) \$row['prior_itemtype'] && (int) \$row['items_id'] === (int) \$row['prior_items_id']"));
check('needsCleanup scopes to this connection', (bool) preg_match('/function needsCleanup\(\): array\s*\{.*?plugin_mist_connections_id.*?\$this->connection_id/s', $devs));


// Licences (0.3.0).
$lic_src = (string) @file_get_contents(MIST_ROOT . '/src/Sync/DbLicenseStore.php');
check('licence store takes the connection id', str_contains($lic_src, 'public function __construct(private int $connection_id)'));
check('every licence query is scoped to the connection', substr_count($lic_src, 'plugin_mist_connections_id') >= 5);
check('replaceAll runs in a transaction and rolls back on failure', str_contains($lic_src, 'beginTransaction()') && str_contains($lic_src, 'rollBack()') && str_contains($lic_src, 'commit()') && str_contains($lic_src, 'throw $e'));
check('replaceAll deletes this connection only', (bool) preg_match('/delete\(self::LICENSES, \[\'plugin_mist_connections_id\' => \$this->connection_id\]\)/', $lic_src));
check('siteRows joins sites on the same connection', (bool) preg_match('/glpi_plugin_mist_sites.*?plugin_mist_connections_id/s', $lic_src));
check('device counts by type are scoped and skip missing devices', (bool) preg_match('/function countsByType\(\): array.*?plugin_mist_connections_id.*?\$this->connection_id.*?is_missing/s', $devs));
$cstore = (string) file_get_contents(MIST_ROOT . '/src/Sync/DbConnectionStore.php');
check('status columns include the licence status', str_contains($cstore, "'license_synced_at'") && str_contains($cstore, "'license_error'"));


// Review fix: an unmapped site has entities_id 0 + is_mapped 0 and must not read as the root entity.
load_src('Sync/DbLicenseStore');
use GlpiPlugin\Mist\Sync\DbLicenseStore;
check('site entity: mapped to an entity', DbLicenseStore::siteEntity(true, 81) === 81);
check('site entity: mapped to root stays 0', DbLicenseStore::siteEntity(true, 0) === 0);
check('site entity: unmapped is null, never root', DbLicenseStore::siteEntity(false, 0) === null && DbLicenseStore::siteEntity(false, 81) === null);
check('siteRows reads is_mapped from the sites table', str_contains($lic_src, 'is_mapped') && str_contains($lic_src, 'self::siteEntity('));

// A failed insert/delete must abort the transaction, never commit a partial set.
$threw = false;
try { DbLicenseStore::assertOk(false, 'insert'); } catch (\RuntimeException $e) { $threw = true; }
check('assertOk(false) throws', $threw);
$threw = false;
try { DbLicenseStore::assertOk(true, 'insert'); DbLicenseStore::assertOk(1, 'delete'); } catch (\RuntimeException $e) { $threw = true; }
check('assertOk accepts a successful result', !$threw);
check('every insert and delete in the licence store is checked', preg_match_all('/\$DB->(insert|delete)\(/', $lic_src) === preg_match_all('/self::assertOk\(\$DB->(insert|delete)\(/', $lic_src) && preg_match_all('/self::assertOk\(\$DB->(insert|delete)\(/', $lic_src) >= 5);
check('replaceAll no longer takes an unused $now', str_contains($lic_src, 'public function replaceAll(array $subscriptions, array $summary, array $site_usages): void'));

done();
