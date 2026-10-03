<?php

namespace GlpiPlugin\Mist\Assets;

/**
 * Fields Mist may write after creation, ticked in Setup (D5, spec §6.1). The ONLY list:
 * Setup checkboxes, Config::sanitize, AssetPlanner and tests read it.
 * Create-only fields (serial, manufacturer, entity, location, is_dynamic, autoupdatesystems_id)
 * are not here: they are always set on create and never updated.
 */
final class FieldCatalog
{
    public const KEYS = ['name', 'model', 'type', 'network', 'firmware', 'location'];

    /** `location` is set on create from the site map; updating it is opt-in. */
    public const DEFAULT_ENABLED = ['name', 'model', 'type', 'network', 'firmware'];

    /** @return array<string, string> */
    public static function labels(): array
    {
        return [
            'name'     => __('Name'),
            'model'    => __('Model'),
            'type'     => __('Type'),
            'network'  => __('MAC and IP address (network port "Mist management")', 'mist'),
            'firmware' => __('Firmware', 'mist'),
            'location' => __('Location (from the site map)', 'mist'),
        ];
    }

    /**
     * @param array<mixed> $keys
     * @return list<string> known keys, catalog order, no duplicates
     */
    public static function filter(array $keys): array
    {
        $keys = array_map('strval', array_filter($keys, 'is_scalar'));
        return array_values(array_filter(self::KEYS, static fn (string $k) => in_array($k, $keys, true)));
    }
}
