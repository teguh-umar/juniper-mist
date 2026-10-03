<?php

namespace GlpiPlugin\Mist\Assets;

/** Writes Mist data into GLPI assets. Catalog keys in, GLPI fields out. */
interface AssetGateway
{
    /** @return array{values: array<string, string>, locked: list<string>} */
    public function current(string $itemtype, int $items_id): array;

    /**
     * @param array{entities_id: int, locations_id: int, serial: string, model: string} $base
     * @param array<string, string> $write catalog key => value
     */
    public function create(string $itemtype, array $base, array $write): int;

    /** @param array<string, string> $write */
    public function update(string $itemtype, int $items_id, array $write, bool $take_ownership): void;

    /** @param list<string> $keys catalog keys from AssetPlanner::LOCKABLE */
    public function lock(string $itemtype, int $items_id, array $keys): void;

    /** @param list<string> $keys */
    public function unlock(string $itemtype, int $items_id, array $keys): void;
}
