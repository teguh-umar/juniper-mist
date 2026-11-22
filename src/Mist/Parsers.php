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

    /**
     * Shape verified on production 2026-11-22: {summary: {type: used}, entitled, licenses: [{id,
     * subscription_id, type, quantity, remaining_quantity, start_time, end_time}]}. An end_time that is
     * missing, 0 or not an integer means "no expiry" (null), never "expired".
     *
     * @param array<string, mixed> $payload
     * @return array{subscriptions: list<array{license_key: string, subscription_id: string, type: string, quantity: int, remaining_quantity: int, start_time: ?int, end_time: ?int}>, summary: array<string, int>}
     */
    public static function licenses(array $payload): array
    {
        $subs = [];
        foreach ((array) ($payload['licenses'] ?? []) as $row) {
            if (!is_array($row) || self::str($row, 'type') === '') {
                continue;
            }
            $subs[] = [
                'license_key'        => self::str($row, 'id'),
                'subscription_id'    => self::str($row, 'subscription_id'),
                'type'               => self::str($row, 'type'),
                'quantity'           => self::count($row['quantity'] ?? null),
                'remaining_quantity' => self::count($row['remaining_quantity'] ?? null),
                'start_time'         => self::epoch($row['start_time'] ?? null),
                'end_time'           => self::epoch($row['end_time'] ?? null),
            ];
        }
        return ['subscriptions' => $subs, 'summary' => self::countMap($payload['summary'] ?? null)];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array{site_key: string, num_devices: int, num_aps: int, num_switches: int, usages: array<string, int>}>
     */
    public static function licenseUsages(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $key = is_array($row) ? self::str($row, 'site_id') : '';
            if ($key === '') {
                continue;
            }
            $out[] = [
                'site_key'     => $key,
                'num_devices'  => self::count($row['num_devices'] ?? null),
                'num_aps'      => self::count($row['num_aps'] ?? null),
                'num_switches' => self::count($row['num_switches'] ?? null),
                'usages'       => self::countMap($row['usages'] ?? null),
            ];
        }
        return $out;
    }

    private static function count(mixed $v): int
    {
        return is_int($v) && $v > 0 ? $v : 0;
    }

    /** @return array<string, int> */
    private static function countMap(mixed $v): array
    {
        $out = [];
        foreach (is_array($v) ? $v : [] as $k => $n) {
            if (is_string($k) && $k !== '' && is_int($n)) {
                $out[$k] = max(0, $n);
            }
        }
        return $out;
    }

    private static function epoch(mixed $v): ?int
    {
        return is_int($v) && $v > 0 ? $v : null;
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
