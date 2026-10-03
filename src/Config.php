<?php

namespace GlpiPlugin\Mist;

use GlpiPlugin\Mist\Assets\FieldCatalog;
use GlpiPlugin\Mist\Assets\ItemtypeMap;

final class Config
{
    public const CONTEXT = 'plugin:mist';

    /** Encrypted at rest by core via $PLUGIN_HOOKS['secured_configs'] (GLPIKey::getConfigs). */
    public const SECURED = ['api_token'];

    /** Mist cloud API hosts (one per region). PGN = ac2 (probe 2026-10-03). */
    public const HOSTS = [
        'api.mist.com', 'api.gc1.mist.com', 'api.ac2.mist.com', 'api.gc2.mist.com', 'api.gc4.mist.com',
        'api.eu.mist.com', 'api.gc3.mist.com', 'api.ac5.mist.com', 'api.ac6.mist.com',
    ];

    public const DEFAULTS = [
        'mist_host'            => 'api.ac2.mist.com',
        'api_token'            => '',
        'org_key'              => '',
        'org_name'             => '',
        'token_roles'          => '',
        'itemtype_ap'          => '',
        'itemtype_switch'      => 'NetworkEquipment',
        'itemtype_gateway'     => '',
        'update_fields'        => '["name","model","type","network","firmware"]',
        'asset_sync_days'      => '14',
        'asset_stale_days'     => '15',
        'autoupdatesystems_id' => '0',
        'last_sync_at'         => '',
        'last_sync_status'     => '',
        'last_sync_counts'     => '',
    ];

    public static function get(string $key): string
    {
        $values = \Config::getConfigurationValues(self::CONTEXT, [$key]);
        return (string) ($values[$key] ?? self::DEFAULTS[$key] ?? '');
    }

    /** @param array<string, string> $values */
    public static function set(array $values): void
    {
        \Config::setConfigurationValues(self::CONTEXT, $values);
    }

    /** Core encrypts secured values on write but never decrypts on read. */
    public static function token(): string
    {
        $raw = self::get('api_token');
        return $raw === '' ? '' : (string) ((new \GLPIKey())->decrypt($raw) ?? '');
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

    public static function itemtypeFor(string $device_type): string
    {
        return in_array($device_type, ItemtypeMap::DEVICE_TYPES, true) ? self::get(ItemtypeMap::configKey($device_type)) : '';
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

        $host = trim((string) ($post['mist_host'] ?? ''));
        if (in_array($host, self::HOSTS, true)) {
            $values['mist_host'] = $host;
        } else {
            $errors[] = __('Unknown Mist API host', 'mist');
        }

        // The stored token is never echoed back: blank = keep, tick = clear.
        if (!empty($post['api_token_clear'])) {
            $values['api_token'] = '';
        } else {
            $token = trim((string) ($post['api_token'] ?? ''));
            $token = trim((string) preg_replace('/^Token\s+/i', '', $token));
            if ($token !== '') {
                $values['api_token'] = $token;
            }
        }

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
