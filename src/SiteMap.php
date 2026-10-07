<?php

namespace GlpiPlugin\Mist;

/** Pure validation of the Setup site-map table (D8, D9, D26). entities_id 0 = not mapped. */
final class SiteMap
{
    /**
     * @param array<mixed>  $post_map site_key => {entities_id, locations_id}
     * @param list<string>  $known
     * @param list<int>     $allowed  entities this user may map to: in the connection's scope, not root, accessible
     * @param callable(int, int): bool $location_visible  is location X usable in entity Y (lives there, or recursive in an ancestor)
     * @return array{map: array<string, array{entities_id: int, locations_id: int}>, rejected: list<string>}
     */
    public static function sanitize(array $post_map, array $known, array $allowed, callable $location_visible): array
    {
        $map      = [];
        $rejected = [];
        foreach ($post_map as $key => $m) {
            if (!is_string($key) || !in_array($key, $known, true) || !is_array($m)) {
                continue;
            }
            $e = max(0, (int) ($m['entities_id'] ?? 0));
            if ($e > 0 && !in_array($e, $allowed, true)) {
                $rejected[] = $key; // not saved: the stored mapping stays as it was
                continue;
            }
            $l = $e > 0 ? max(0, (int) ($m['locations_id'] ?? 0)) : 0;
            if ($l > 0 && !$location_visible($l, $e)) {
                $rejected[] = $key; // location of another entity: nothing saved for this site
                continue;
            }
            $map[$key] = ['entities_id' => $e, 'locations_id' => $l];
        }
        return ['map' => $map, 'rejected' => $rejected];
    }
}
