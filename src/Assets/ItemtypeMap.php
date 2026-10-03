<?php

namespace GlpiPlugin\Mist\Assets;

/**
 * Mist device type -> GLPI asset itemtype (D7). Defaults follow the GLPI asset categories:
 * Access Point -> Wireless (custom asset), Switch -> Network Devices (NetworkEquipment),
 * Firewall/gateway -> Security (custom asset). Changeable in Setup.
 */
final class ItemtypeMap
{
    public const DEVICE_TYPES = ['ap', 'switch', 'gateway'];

    /** Name of the GLPI Type dropdown value written for each device type. */
    public const TYPE_NAMES = ['ap' => 'Access Point', 'switch' => 'Switch', 'gateway' => 'Gateway'];

    /** Custom asset definition (system_name or label) used as default. */
    public const DEFAULT_DEFINITION = ['ap' => 'Wireless', 'gateway' => 'Security'];

    public static function configKey(string $device_type): string
    {
        return 'itemtype_' . $device_type;
    }

    /**
     * Pure. Defaults from the active custom asset definitions.
     *
     * @param array<string, array{system_name: string, label: string}> $definitions class => row
     * @return array<string, string> device type => itemtype ('' = not found)
     */
    public static function defaults(array $definitions): array
    {
        $out = ['switch' => 'NetworkEquipment'];
        foreach (self::DEFAULT_DEFINITION as $type => $wanted) {
            $out[$type] = '';
            foreach ($definitions as $class => $row) {
                if (strcasecmp($row['system_name'], $wanted) === 0 || strcasecmp($row['label'], $wanted) === 0) {
                    $out[$type] = $class;
                    break;
                }
            }
        }
        $ordered = [];
        foreach (self::DEVICE_TYPES as $type) {
            $ordered[$type] = $out[$type];
        }
        return $ordered;
    }
}
