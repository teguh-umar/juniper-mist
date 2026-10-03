<?php

namespace GlpiPlugin\Mist\Assets;

/**
 * Decides, per catalog key, what Mist writes, locks, records as adoption difference or only
 * signals (spec §6.1, §6.4, §6.6). Pure. Values are compared as strings:
 * network = "<mac12>|<ip>", location = locations_id as string ('' = none).
 */
final class AssetPlanner
{
    /** Keys stored in the asset row itself, so core glpi_lockedfields can protect them. */
    public const LOCKABLE = ['name', 'model', 'type', 'location'];

    /** @param array<string, mixed> $device @return array<string, string> */
    public static function desired(array $device, int $locations_id): array
    {
        $mac = (string) ($device['mac'] ?? '');
        $ip  = (string) ($device['ip_address'] ?? '');
        return [
            'name'     => (string) ($device['name'] ?? ''),
            'model'    => (string) ($device['model'] ?? ''),
            'type'     => ItemtypeMap::TYPE_NAMES[(string) ($device['device_type'] ?? '')] ?? '',
            'network'  => ($mac === '' || $ip === '') ? '' : $mac . '|' . $ip,
            'firmware' => (string) ($device['firmware'] ?? ''),
            'location' => $locations_id > 0 ? (string) $locations_id : '',
        ];
    }

    /**
     * @param array<string, string>                              $desired
     * @param array<string, string>|null                         $current
     * @param list<string>                                       $enabled
     * @param list<string>                                       $supported
     * @param array<string, array{glpi: string, mist: string}>   $adoption_diff
     * @param list<string>                                       $locked
     * @return array{write: array<string, string>, lock: list<string>, adoption_diff: array<string, array{glpi: string, mist: string}>, signals: array<string, array{glpi: string, mist: string}>}
     */
    public static function plan(string $mode, array $desired, ?array $current, array $enabled, array $supported, array $adoption_diff, array $locked): array
    {
        $out = ['write' => [], 'lock' => [], 'adoption_diff' => [], 'signals' => []];

        foreach (FieldCatalog::KEYS as $key) {
            if (!in_array($key, $supported, true)) {
                continue;
            }
            $mist = $desired[$key] ?? '';
            if ($mist === '') {
                continue; // never blank a GLPI value (Review Focus 4)
            }
            if ($mode === 'create') {
                $out['write'][$key] = $mist;
                continue;
            }
            $glpi = (string) ($current[$key] ?? '');
            if ($glpi === $mist) {
                continue;
            }
            $diff = ['glpi' => $glpi, 'mist' => $mist];

            if ($mode === 'adopt') {
                if ($glpi === '') {
                    $out['write'][$key] = $mist;
                } else {
                    $out['adoption_diff'][$key] = $diff;
                    if (in_array($key, self::LOCKABLE, true)) {
                        $out['lock'][] = $key;
                    }
                }
                continue;
            }

            // update
            if (isset($adoption_diff[$key])) {
                $still_held = !in_array($key, self::LOCKABLE, true) || in_array($key, $locked, true);
                if ($still_held) {
                    $out['adoption_diff'][$key] = $diff;
                    continue;
                }
            }
            if (in_array($key, $locked, true) || !in_array($key, $enabled, true)) {
                $out['signals'][$key] = $diff;
                continue;
            }
            $out['write'][$key] = $mist;
        }
        return $out;
    }
}
