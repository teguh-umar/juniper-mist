<?php

namespace GlpiPlugin\Mist;

use GlpiPlugin\Mist\Assets\FieldCatalog;
use GlpiPlugin\Mist\Assets\ItemtypeMap;

final class Config
{
    public const CONTEXT = 'plugin:mist';

    /** Mist cloud API hosts (one per region). PGN = ac2 (probe 2026-10-03). */
    public const HOSTS = [
        'api.mist.com', 'api.gc1.mist.com', 'api.ac2.mist.com', 'api.gc2.mist.com', 'api.gc4.mist.com',
        'api.eu.mist.com', 'api.gc3.mist.com', 'api.ac5.mist.com', 'api.ac6.mist.com',
    ];

    /** Keys that lived in plugin:mist before connections became records; removed on uninstall. */
    public const LEGACY_KEYS = ['mist_host', 'api_token', 'org_key', 'org_name', 'token_roles', 'last_sync_at', 'last_sync_status', 'last_sync_counts'];

    public const DEFAULTS = [
        'itemtype_ap'        => '',
        'itemtype_switch'      => 'NetworkEquipment',
        'itemtype_gateway'     => '',
        'update_fields'        => '["name","model","type","network","firmware"]',
        'asset_sync_days'      => '14',
        'asset_stale_days'     => '15',
        'autoupdatesystems_id' => '0',
    ];

    /** @var array<string, string> request-scoped cache - AssetTab registration now reads this at every plugin_init. */
    private static array $cache = [];

    public static function get(string $key): string
    {
        if (!array_key_exists($key, self::$cache)) {
            $values = \Config::getConfigurationValues(self::CONTEXT, [$key]);
            self::$cache[$key] = (string) ($values[$key] ?? self::DEFAULTS[$key] ?? '');
        }
        return self::$cache[$key];
    }

    /** @param array<string, string> $values */
    public static function set(array $values): void
    {
        self::$cache = [];
        \Config::setConfigurationValues(self::CONTEXT, $values);
    }

    public static function setDefaults(): void
    {
        $current = \Config::getConfigurationValues(self::CONTEXT);
        $missing = array_diff_key(self::DEFAULTS, $current);
        if ($missing !== []) {
            \Config::setConfigurationValues(self::CONTEXT, $missing);
        }
    }

    /** @return list<string> FieldCatalog keys Mist may update */
    public static function enabledFields(): array
    {
        $decoded = json_decode(self::get('update_fields'), true);
        return FieldCatalog::filter(is_array($decoded) ? $decoded : []);
    }

    /**
     * Device types whose empty item type falls back to the D7 default at runtime. Only the access
     * point: an empty gateway means "not imported" and must stay that way.
     */
    public const FALLBACK_TYPES = ['ap'];

    /** @var array<string, array{system_name: string, label: string}>|null request-scoped */
    private static ?array $definitions = null;

    public static function itemtypeFor(string $device_type): string
    {
        if (!in_array($device_type, ItemtypeMap::DEVICE_TYPES, true)) {
            return '';
        }
        $stored = self::get(ItemtypeMap::configKey($device_type));
        if ($stored !== '' || !in_array($device_type, self::FALLBACK_TYPES, true)) {
            return $stored;
        }
        if (self::$definitions === null) {
            try {
                self::$definitions = CustomAssets::definitions();
            } catch (\Throwable) {
                self::$definitions = []; // never break a page or a sync over a missing default
            }
        }
        return self::resolveItemtype($stored, $device_type, self::$definitions);
    }

    /**
     * Pure. The stored item type wins; only an empty one of a fallback type takes the D7 default
     * from the active custom asset definitions. Nothing is written back.
     *
     * @param array<string, array{system_name: string, label: string}> $definitions class => row
     */
    public static function resolveItemtype(string $stored, string $device_type, array $definitions): string
    {
        if ($stored !== '' || !in_array($device_type, self::FALLBACK_TYPES, true)) {
            return $stored;
        }
        return ItemtypeMap::defaults($definitions)[$device_type] ?? '';
    }

    public static function syncSeconds(): int
    {
        return max(1, (int) self::get('asset_sync_days')) * 86400;
    }

    /**
     * Validate a Setup POST. Pure. A key missing from `values` means "keep what is stored".
     *
     * @param array<string, mixed> $post
     * @param string[]             $offered itemtypes the form offered
     * @return array{values: array<string, string>, errors: list<string>}
     */
    public static function sanitize(array $post, array $offered): array
    {
        $values = [];
        $errors = [];

        foreach (ItemtypeMap::DEVICE_TYPES as $type) {
            $key = ItemtypeMap::configKey($type);
            $v   = (string) ($post[$key] ?? '');
            if ($v === '' || in_array($v, $offered, true)) {
                $values[$key] = $v;
            } else {
                $errors[] = sprintf(__('Asset type for %s is not available', 'mist'), ItemtypeMap::TYPE_NAMES[$type]);
            }
        }

        $fields = $post['update_fields'] ?? [];
        $values['update_fields'] = (string) json_encode(FieldCatalog::filter(is_array($fields) ? $fields : []));

        $days = (string) ($post['asset_sync_days'] ?? '');
        if (ctype_digit($days) && (int) $days >= 1 && (int) $days <= 365) {
            $values['asset_sync_days'] = (string) (int) $days;
            $values['asset_stale_days'] = (string) ((int) $days + 1);
        } else {
            $errors[] = __('Asset sync interval must be 1 to 365 days', 'mist');
        }

        return ['values' => $values, 'errors' => $errors];
    }
}
