<?php

namespace GlpiPlugin\Mist\Mist;

use GlpiPlugin\Mist\Assets\ItemtypeMap;

/**
 * Mist JSON rows -> normalised arrays. Pure. Field names verified on production 2026-10-03:
 * inventory {id, mac, serial, model, type, name, hostname, site_id, connected, version, sku},
 * stats {id, mac, ip, version, status, uptime (s), last_seen (epoch s), notes}.
 */
final class Parsers
{
    /** @param list<array<string, mixed>> $raw */
    public static function sites(array $raw): array
    {
        $out = [];
        foreach ($raw as $row) {
            $id = self::str($row, 'id');
            if ($id === '') {
                continue;
            }
            $out[] = [
                'site_key' => $id,
                'name'     => self::str($row, 'name'),
                'address'  => self::str($row, 'address'),
                'timezone' => self::str($row, 'timezone'),
            ];
        }
        return $out;
    }

    /**
     * @param list<array<string, mixed>> $inventory
     * @param list<array<string, mixed>> $stats
     * @return array{devices: list<array<string, mixed>>, skipped: int}
     */
    public static function devices(array $inventory, array $stats): array
    {
        $by_id = $by_mac = [];
        foreach ($stats as $s) {
            $id = self::str($s, 'id');
            if ($id !== '') {
                $by_id[$id] = $s;
            }
            $mac = self::normaliseMac(self::str($s, 'mac'));
            if ($mac !== '') {
                $by_mac[$mac] = $s;
            }
        }

        $devices = [];
        $skipped = 0;
        foreach ($inventory as $row) {
            $id  = self::str($row, 'id');
            $mac = self::normaliseMac(self::str($row, 'mac'));
            if ($id === '' || $mac === '') {
                $skipped++;
                continue;
            }
            $st   = $by_id[$id] ?? $by_mac[$mac] ?? [];
            $type = strtolower(self::str($row, 'type'));
            $connected = $row['connected'] ?? null;
            $status = self::str($st, 'status');
            if ($status === '' && is_bool($connected)) {
                $status = $connected ? 'connected' : 'disconnected';
            }
            $uptime = $st['uptime'] ?? null;
            $devices[] = [
                'device_key'     => $id,
                'mac'            => $mac,
                'serial'         => self::str($row, 'serial'),
                'name'           => self::firstNonEmpty([self::str($row, 'name'), self::str($st, 'name'), self::str($row, 'hostname'), $mac]),
                'hostname'       => self::str($row, 'hostname'),
                'model'          => self::str($row, 'model'),
                'sku'            => self::str($row, 'sku'),
                'device_type'    => in_array($type, ItemtypeMap::DEVICE_TYPES, true) ? $type : '',
                'site_key'       => self::str($row, 'site_id'),
                'ip_address'     => self::str($st, 'ip'),
                'firmware'       => self::firstNonEmpty([self::str($st, 'version'), self::str($row, 'version')]),
                'status'         => $status,
                'uptime_seconds' => is_int($uptime) && $uptime >= 0 ? $uptime : null,
                'mist_last_seen' => self::timestamp($st['last_seen'] ?? null),
                'notes'          => self::str($st, 'notes'),
            ];
        }
        if ($inventory !== [] && $devices === []) {
            throw new ClientException('Mist inventory has an unexpected shape (no row has an id and a MAC)');
        }
        return ['devices' => $devices, 'skipped' => $skipped];
    }

    public static function normaliseMac(string $mac): string
    {
        $hex = strtolower((string) preg_replace('/[^0-9a-fA-F]/', '', $mac));
        return strlen($hex) === 12 ? $hex : '';
    }

    public static function glpiMac(string $mac12): string
    {
        $mac12 = self::normaliseMac($mac12);
        return $mac12 === '' ? '' : implode(':', str_split($mac12, 2));
    }

    /** TIMESTAMP range only (hub §4 2e); anything else is NULL = unknown. */
    public static function timestamp(mixed $epoch): ?string
    {
        if (!is_int($epoch) && !(is_string($epoch) && ctype_digit($epoch)) && !is_float($epoch)) {
            return null;
        }
        $t = (int) $epoch;
        if ($t < 86400 || $t >= 2147397248) {
            return null;
        }
        return date('Y-m-d H:i:s', $t);
    }

    /** @param array<string, mixed> $row */
    private static function str(array $row, string $key): string
    {
        $v = $row[$key] ?? '';
        return is_scalar($v) && !is_bool($v) ? trim((string) $v) : '';
    }

    /** @param list<string> $values */
    private static function firstNonEmpty(array $values): string
    {
        foreach ($values as $v) {
            if ($v !== '') {
                return $v;
            }
        }
        return '';
    }
}
