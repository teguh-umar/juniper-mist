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

done();
