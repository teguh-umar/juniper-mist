<?php

namespace GlpiPlugin\Mist\Sync;

final class DbDeviceStore implements DeviceStore
{
    public const TABLE = 'glpi_plugin_mist_devices';

    private const COLUMNS = [
        'entities_id', 'device_key', 'mac', 'serial', 'name', 'hostname', 'model', 'sku', 'device_type', 'site_key',
        'ip_address', 'firmware', 'status', 'uptime_seconds', 'mist_last_seen', 'notes', 'status_synced_at',
        'itemtype', 'items_id', 'match_state', 'match_source', 'review_reason', 'is_adopted',
        'is_manual', 'is_missing', 'missing_since', 'last_error', 'last_sync',
    ];

    public function __construct(private int $connection_id)
    {
    }

    public function all(): array
    {
        global $DB;

        $out = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['plugin_mist_connections_id' => $this->connection_id]]) as $row) {
            $row['adoption_diff'] = json_decode((string) $row['adoption_diff'], true) ?: [];
            $row['signals']       = json_decode((string) $row['signals'], true) ?: [];
            $out[(string) $row['device_key']] = $row;
        }
        return $out;
    }

    public function save(array $row): void
    {
        global $DB;

        $values = [];
        foreach (self::COLUMNS as $col) {
            if (array_key_exists($col, $row)) {
                $values[$col] = $row[$col];
            }
        }
        $values['plugin_mist_connections_id'] = $this->connection_id;
        $values['adoption_diff'] = json_encode($row['adoption_diff'] ?? [], JSON_UNESCAPED_UNICODE);
        $values['signals']       = json_encode($row['signals'] ?? [], JSON_UNESCAPED_UNICODE);
        $values['date_mod']      = $row['last_sync'] ?? null;
        $DB->updateOrInsert(self::TABLE, $values, ['plugin_mist_connections_id' => $this->connection_id, 'device_key' => $row['device_key']]);
    }

    public function markMissing(array $seen, string $now): int
    {
        global $DB;

        $where = ['plugin_mist_connections_id' => $this->connection_id, 'is_missing' => 0];
        if ($seen !== []) {
            $where['NOT'] = ['device_key' => $seen];
        }
        $n = count($DB->request(['SELECT' => ['id'], 'FROM' => self::TABLE, 'WHERE' => $where]));
        $DB->update(self::TABLE, ['is_missing' => 1, 'missing_since' => $now, 'date_mod' => $now], $where);
        return $n;
    }

    /** @return array<string, int> */
    public function countsByState(): array
    {
        global $DB;

        $out = [];
        foreach ($DB->request(['SELECT' => ['match_state', 'COUNT' => '* AS n'], 'FROM' => self::TABLE, 'WHERE' => ['plugin_mist_connections_id' => $this->connection_id], 'GROUPBY' => 'match_state']) as $row) {
            $out[(string) $row['match_state']] = (int) $row['n'];
        }
        return $out;
    }
}
