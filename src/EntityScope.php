<?php

namespace GlpiPlugin\Mist;

/** Pure entity rules (spec §9.1). No GLPI calls: callers pass the entity facts in. */
final class EntityScope
{
    /**
     * Suite rule 9: an asset is linkable from a row when it is in the row's entity, or in an
     * ancestor entity and recursive.
     *
     * @param list<int> $row_ancestors
     */
    public static function assetLinkable(int $row_entity, int $asset_entity, bool $asset_recursive, array $row_ancestors): bool
    {
        return $asset_entity === $row_entity || ($asset_recursive && in_array($asset_entity, $row_ancestors, true));
    }

    /** D27: the entity a device row gets — the mapped site's entity (root included, 0.2.4-rc3), else the connection's own (never root by default). */
    public static function stamp(int $site_entity, bool $site_usable, int $connection_entity): int
    {
        return $site_usable ? $site_entity : $connection_entity;
    }

    /** @param list<int> $scope the connection's entity and everything below it */
    public static function inScope(int $entity, array $scope): bool
    {
        return in_array($entity, $scope, true);
    }
}
