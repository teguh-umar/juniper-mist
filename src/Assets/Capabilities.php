<?php

namespace GlpiPlugin\Mist\Assets;

/**
 * Which FieldCatalog keys an itemtype can hold (spec §6.2). NetworkEquipment: all. A GLPI 11
 * custom asset: `network` needs the Network ports capacity, `firmware` needs Components.
 * The plugin never changes a definition; it only reads it.
 */
final class Capabilities
{
    public const NETWORK_CAPACITY = 'Glpi\\Asset\\Capacity\\HasNetworkPortCapacity';
    public const DEVICES_CAPACITY = 'Glpi\\Asset\\Capacity\\HasDevicesCapacity';

    /**
     * @param string[]|null $enabled enabled capacity classes; null = class not loadable here
     * @return list<string>
     */
    public static function supportedFor(string $itemtype, ?array $enabled): array
    {
        if ($enabled === null) {
            return [];
        }
        if ($itemtype === 'NetworkEquipment') {
            return FieldCatalog::KEYS;
        }
        $missing = array_keys(self::missingReasons($itemtype, $enabled));
        return array_values(array_diff(FieldCatalog::KEYS, $missing));
    }

    /**
     * @param string[]|null $enabled
     * @return array<string, string> catalog key => why it is not supported
     */
    public static function missingReasons(string $itemtype, ?array $enabled): array
    {
        if ($itemtype === 'NetworkEquipment') {
            return [];
        }
        if ($enabled === null) {
            return array_fill_keys(FieldCatalog::KEYS, __('Asset type not loadable', 'mist'));
        }
        $out = [];
        if (!in_array(self::NETWORK_CAPACITY, $enabled, true)) {
            $out['network'] = __('Enable the "Network ports" capacity in the asset definition', 'mist');
        }
        if (!in_array(self::DEVICES_CAPACITY, $enabled, true)) {
            $out['firmware'] = __('Enable the "Components" capacity in the asset definition', 'mist');
        }
        return $out;
    }

    /** GLPI runtime: enabled capacity classes of an itemtype, or null when not loadable. */
    public static function enabledCapacities(string $itemtype): ?array
    {
        if ($itemtype === 'NetworkEquipment') {
            return [];
        }
        if (!is_a($itemtype, \Glpi\Asset\Asset::class, true)) {
            return null;
        }
        return array_keys($itemtype::getDefinition()->getEnabledCapacities());
    }

    /** @return list<string> */
    public static function forItemtype(string $itemtype): array
    {
        return self::supportedFor($itemtype, self::enabledCapacities($itemtype));
    }
}
