<?php

namespace GlpiPlugin\Mist;

/** Pure validation of the Setup site-map table (D8, D9). entities_id 0 = not mapped. */
final class SiteMap
{
    /**
     * @param array<mixed>  $post_map site_key => {entities_id, locations_id}
     * @param list<string>  $known
     * @return array<string, array{entities_id: int, locations_id: int}>
     */
    public static function sanitize(array $post_map, array $known): array
    {
        $out = [];
        foreach ($post_map as $key => $m) {
            if (!is_string($key) || !in_array($key, $known, true) || !is_array($m)) {
                continue;
            }
            $e = max(0, (int) ($m['entities_id'] ?? 0));
            $l = $e > 0 ? max(0, (int) ($m['locations_id'] ?? 0)) : 0;
            $out[$key] = ['entities_id' => $e, 'locations_id' => $l];
        }
        return $out;
    }
}
