<?php

namespace GlpiPlugin\Mist\Matching;

use GlpiPlugin\Mist\Mist\Parsers;

/**
 * AssetLookup against the GLPI database across every mapped itemtype. Deliberately NOT
 * entity-scoped: it runs from cron, where core would fall back to the root entity (hub §4).
 */
final class DbAssetLookup implements AssetLookup
{
    /** @var list<string> */
    private array $itemtypes = [];

    /** @var list<string> */
    private array $missing = [];

    /** @param string[] $itemtypes */
    public function __construct(array $itemtypes)
    {
        foreach (array_unique(array_filter($itemtypes)) as $itemtype) {
            if (getItemForItemtype($itemtype) instanceof \CommonDBTM) {
                $this->itemtypes[] = $itemtype;
            } else {
                $this->missing[] = $itemtype;
            }
        }
    }

    /** @return list<string> mapped itemtypes this process could not load */
    public function missingItemtypes(): array
    {
        return $this->missing;
    }

    public function bySerial(string $serial): array
    {
        global $DB;

        $hits = [];
        foreach ($this->itemtypes as $itemtype) {
            $item  = getItemForItemtype($itemtype);
            $table = $itemtype::getTable();
            $where = [$table . '.serial' => $serial] + self::liveCriteria($item, $table) + $itemtype::getSystemSQLCriteria();
            foreach ($DB->request(['SELECT' => [$table . '.id'], 'FROM' => $table, 'WHERE' => $where]) as $row) {
                $owner = $this->owner($itemtype, (int) $row['id']);
                if ($owner !== null) {
                    $hits[] = $owner;
                }
            }
        }
        return self::distinctOwners($hits);
    }

    public function byMac(string $mac12): array
    {
        global $DB;

        $mac = Parsers::glpiMac($mac12);
        if ($mac === '' || $this->itemtypes === []) {
            return [];
        }
        $hits = [];
        foreach ($DB->request([
            'SELECT' => ['itemtype', 'items_id'],
            'FROM'   => 'glpi_networkports',
            'WHERE'  => ['mac' => $mac, 'itemtype' => $this->itemtypes, 'is_deleted' => 0],
        ]) as $row) {
            if ($this->linkState((string) $row['itemtype'], (int) $row['items_id']) !== 'live') {
                continue;
            }
            $owner = $this->owner((string) $row['itemtype'], (int) $row['items_id']);
            if ($owner !== null) {
                $hits[] = $owner;
            }
        }
        return self::distinctOwners($hits);
    }

    public function nameOrIpTaken(string $name, string $ip): bool
    {
        global $DB;

        if ($name !== '') {
            foreach ($this->itemtypes as $itemtype) {
                $item  = getItemForItemtype($itemtype);
                $table = $itemtype::getTable();
                $where = [$table . '.name' => $name] + self::liveCriteria($item, $table) + $itemtype::getSystemSQLCriteria();
                if (count($DB->request(['SELECT' => [$table . '.id'], 'FROM' => $table, 'WHERE' => $where, 'LIMIT' => 1])) > 0) {
                    return true;
                }
            }
        }
        if ($ip !== '') {
            // Any live owner of the IP, whatever its type (opmanager lesson: ambiguity is judged
            // over every owner, not only mapped types).
            foreach ($DB->request([
                'SELECT' => ['mainitemtype', 'mainitems_id'],
                'FROM'   => 'glpi_ipaddresses',
                'WHERE'  => ['name' => $ip, 'is_deleted' => 0, 'mainitemtype' => ['<>', ''], 'mainitems_id' => ['>', 0]],
            ]) as $row) {
                $item = getItemForItemtype((string) $row['mainitemtype']);
                if (!$item instanceof \CommonDBTM) {
                    return true; // unknown liveness: assume taken rather than create a duplicate
                }
                if ($this->linkState((string) $row['mainitemtype'], (int) $row['mainitems_id']) === 'live') {
                    return true;
                }
            }
        }
        return false;
    }

    public function linkState(string $itemtype, int $items_id): string
    {
        $item = getItemForItemtype($itemtype);
        if (!$item instanceof \CommonDBTM || $items_id <= 0 || !$item->getFromDB($items_id)) {
            return 'gone';
        }
        if (!empty($item->fields['is_template'])) {
            return 'gone';
        }
        return !empty($item->fields['is_deleted']) ? 'trashed' : 'live';
    }

    public function owner(string $itemtype, int $items_id): ?array
    {
        $item = getItemForItemtype($itemtype);
        if (!$item instanceof \CommonDBTM || !$item->getFromDB($items_id)) {
            return null;
        }
        return [
            'itemtype'             => $itemtype,
            'items_id'             => $items_id,
            'is_dynamic'           => !empty($item->fields['is_dynamic']),
            'autoupdatesystems_id' => (int) ($item->fields['autoupdatesystems_id'] ?? 0),
            'entities_id'          => (int) ($item->fields['entities_id'] ?? 0),
        ];
    }

    /**
     * Pure. Same asset reached twice (e.g. two ports with one MAC) counts once.
     *
     * @param list<array{itemtype: string, items_id: int, is_dynamic: bool, autoupdatesystems_id: int, entities_id: int}> $owners
     */
    public static function distinctOwners(array $owners): array
    {
        $out = [];
        foreach ($owners as $o) {
            $out[$o['itemtype'] . '#' . $o['items_id']] ??= $o;
        }
        return array_values($out);
    }

    /** @return array<string, int> */
    private static function liveCriteria(\CommonDBTM $item, string $table): array
    {
        $criteria = [];
        if ($item->maybeDeleted()) {
            $criteria[$table . '.is_deleted'] = 0;
        }
        if ($item->maybeTemplate()) {
            $criteria[$table . '.is_template'] = 0;
        }
        return $criteria;
    }
}
