<?php

namespace GlpiPlugin\Mist\Sync;

/** Sites of ONE connection. Every query carries the connection id (D24). */
final class DbSiteStore implements SiteStore
{
    public const TABLE = 'glpi_plugin_mist_sites';

    public function __construct(private int $connection_id)
    {
    }

    public function upsert(array $sites, string $now): void
    {
        global $DB;

        foreach ($sites as $s) {
            // Mapping columns are never touched here: they belong to Setup.
            $DB->updateOrInsert(self::TABLE, [
                'plugin_mist_connections_id' => $this->connection_id,
                'site_key'                   => $s['site_key'],
                'name'                       => $s['name'],
                'address'                    => $s['address'],
                'timezone'                   => $s['timezone'],
                'is_missing'                 => 0,
                'last_seen'                  => $now,
                'date_mod'                   => $now,
            ], ['plugin_mist_connections_id' => $this->connection_id, 'site_key' => $s['site_key']]);
        }
    }

    public function markMissing(array $seen, string $now): void
    {
        global $DB;

        $where = ['plugin_mist_connections_id' => $this->connection_id, 'is_missing' => 0];
        if ($seen !== []) {
            $where['NOT'] = ['site_key' => $seen];
        }
        $DB->update(self::TABLE, ['is_missing' => 1, 'date_mod' => $now], $where);
    }

    public function mapping(): array
    {
        global $DB;

        $out = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['plugin_mist_connections_id' => $this->connection_id]]) as $row) {
            $out[(string) $row['site_key']] = [
                'entities_id'  => (int) $row['entities_id'],
                'is_mapped'    => (bool) $row['is_mapped'],
                'locations_id' => (int) $row['locations_id'],
                'is_missing'   => (bool) $row['is_missing'],
            ];
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function rows(): array
    {
        global $DB;

        return iterator_to_array($DB->request(['FROM' => self::TABLE, 'WHERE' => ['plugin_mist_connections_id' => $this->connection_id], 'ORDER' => 'name']), false);
    }

    /** @param array<string, array{entities_id: int, is_mapped: bool, locations_id: int}> $map */
    public function saveMapping(array $map): void
    {
        global $DB;

        foreach ($map as $site_key => $m) {
            $DB->update(self::TABLE, ['entities_id' => $m['entities_id'], 'is_mapped' => $m['is_mapped'] ? 1 : 0, 'locations_id' => $m['locations_id']], ['plugin_mist_connections_id' => $this->connection_id, 'site_key' => $site_key]);
        }
    }
}
