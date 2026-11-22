<?php

namespace GlpiPlugin\Mist\Sync;

final class DbConnectionStore
{
    public const TABLE = 'glpi_plugin_mist_connections';

    /** Columns DeviceSync and Test connection may write; never the token, entity or host. */
    private const STATUS_COLUMNS = ['org_key', 'org_name', 'token_roles', 'last_sync_at', 'last_sync_status', 'last_sync_counts', 'license_synced_at', 'license_error'];

    /** Cron: every active connection, whatever its entity (hub §4: cron is never entity-restricted). @return list<array<string, mixed>> */
    public function active(): array
    {
        global $DB;

        return iterator_to_array($DB->request(['FROM' => self::TABLE, 'WHERE' => ['is_active' => 1], 'ORDER' => 'id']), false);
    }

    /** Session-driven reads (Setup): only the entities the user can see (suite rule 5). @return list<array<string, mixed>> */
    public function visible(): array
    {
        global $DB;

        return iterator_to_array($DB->request(['FROM' => self::TABLE, 'WHERE' => getEntitiesRestrictCriteria(self::TABLE, 'entities_id', '', false), 'ORDER' => 'name']), false);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        global $DB;

        $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['id' => $id], 'LIMIT' => 1])->current();
        return $row === null ? null : (array) $row;
    }

    public function orgTakenElsewhere(string $host, string $org_key, int $except_id): bool
    {
        global $DB;

        return count($DB->request(['SELECT' => ['id'], 'FROM' => self::TABLE, 'WHERE' => ['mist_host' => $host, 'org_key' => $org_key, 'id' => ['<>', $except_id]], 'LIMIT' => 1])) > 0;
    }

    /** @param array<string, mixed> $values */
    public function saveStatus(int $id, array $values): void
    {
        global $DB;

        $set = array_intersect_key($values, array_flip(self::STATUS_COLUMNS));
        if ($set !== []) {
            $DB->update(self::TABLE, $set + ['date_mod' => date('Y-m-d H:i:s')], ['id' => $id]);
        }
    }
}
