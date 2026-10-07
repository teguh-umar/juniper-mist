<?php

namespace GlpiPlugin\Mist\Matching;

/**
 * Read-only questions the Resolver asks about GLPI assets.
 * Owner = array{itemtype: string, items_id: int, is_dynamic: bool, autoupdatesystems_id: int, entities_id: int}
 */
interface AssetLookup
{
    /** @return list<array{itemtype: string, items_id: int, is_dynamic: bool, autoupdatesystems_id: int, entities_id: int}> live assets with this serial */
    public function bySerial(string $serial): array;

    /** @return list<array{itemtype: string, items_id: int, is_dynamic: bool, autoupdatesystems_id: int, entities_id: int}> live assets owning a port with this MAC */
    public function byMac(string $mac12): array;

    /** True when a live asset of a mapped type has this name, or any live asset owns this IP. */
    public function nameOrIpTaken(string $name, string $ip): bool;

    /** @return 'live'|'trashed'|'gone' */
    public function linkState(string $itemtype, int $items_id): string;

    /** @return array{itemtype: string, items_id: int, is_dynamic: bool, autoupdatesystems_id: int, entities_id: int}|null */
    public function owner(string $itemtype, int $items_id): ?array;
}
