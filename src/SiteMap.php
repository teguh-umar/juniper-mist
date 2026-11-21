<?php

namespace GlpiPlugin\Mist;

/**
 * Pure validation of the Setup site-map table (D8, D9, D26). The posted entity is an entity id
 * (0 = the root entity, mappable since 0.2.4-rc3) or -1 / missing / junk = not mapped.
 */
final class SiteMap
{
    /** Posted value of the "(not mapped)" choice. */
    public const NOT_MAPPED = -1;

    /**
     * @param array<mixed>  $post_map site_key => {entities_id, locations_id}
     * @param list<string>  $known
     * @param list<int>     $allowed  entities this user may map to: in the connection's scope, accessible (root only for a root-owned connection)
     * @param callable(int, int): bool $location_visible  is location X usable in entity Y (lives there, or recursive in an ancestor)
     * @return array{map: array<string, array{entities_id: int, is_mapped: bool, locations_id: int}>, rejected: list<string>}
     */
    public static function sanitize(array $post_map, array $known, array $allowed, callable $location_visible): array
    {
        $map      = [];
        $rejected = [];
        foreach ($post_map as $key => $m) {
            if (!is_string($key) || !in_array($key, $known, true) || !is_array($m)) {
                continue;
            }
            $raw = $m['entities_id'] ?? null;
            if (!is_scalar($raw) || !preg_match('/^\d+$/', (string) $raw)) {
                $map[$key] = ['entities_id' => 0, 'is_mapped' => false, 'locations_id' => 0];
                continue;
            }
            $e = (int) $raw;
            if (!in_array($e, $allowed, true)) {
                $rejected[] = $key; // not saved: the stored mapping stays as it was
                continue;
            }
            $l = max(0, (int) ($m['locations_id'] ?? 0));
            if ($l > 0 && !$location_visible($l, $e)) {
                $rejected[] = $key; // location of another entity: nothing saved for this site
                continue;
            }
            $map[$key] = ['entities_id' => $e, 'is_mapped' => true, 'locations_id' => $l];
        }
        return ['map' => $map, 'rejected' => $rejected];
    }
}
