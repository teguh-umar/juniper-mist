<?php

namespace GlpiPlugin\Mist;

/**
 * Pure: turns stored subscriptions and the org's per-type usage into the Licences panel numbers.
 * A subscription is active when it has no end time or ends at or after "now"; "owned" is the sum of the
 * active quantities, which is what Mist reports as `entitled`.
 */
final class LicenseReport
{
    public const WARN_DAYS   = 90;
    public const DANGER_DAYS = 30;

    private const LABELS = [
        'SUB-MAN'  => 'Wi-Fi AP',
        'SUB-VNA'  => 'Marvis AP',
        'SUB-EX12' => 'Switch 12-port',
        'SUB-EX24' => 'Switch 24-port',
        'SUB-SVNA' => 'Marvis switch',
    ];

    /**
     * What the panel says when it has nothing to table: 'none' = never synced, 'no_active' = synced fine
     * and the organisation has no licence at all, 'data' = something to show.
     */
    public static function emptyState(bool $has_data, string $synced_at): string
    {
        if ($has_data) {
            return 'data';
        }
        return $synced_at === '' ? 'none' : 'no_active';
    }

    /**
     * The two numbers of the dashboard cards, over the build() results of every readable connection:
     * how many (connection, type) rows are in danger, and the days to the nearest expiry among rows that
     * own an active licence. Rows without an end date have no days_left and never count as "expiring".
     *
     * @param list<array{rows: list<array<string, mixed>>, expired: list<array<string, mixed>>}> $reports
     * @return array{problem_types: int, next_days: ?int, has_data: bool}
     */
    public static function summarize(array $reports): array
    {
        $problems = 0;
        $next     = null;
        $has_data = false;
        foreach ($reports as $report) {
            $has_data = $has_data || $report['rows'] !== [] || $report['expired'] !== [];
            foreach ($report['rows'] as $row) {
                if ($row['level'] === 'danger') {
                    $problems++;
                }
                if ($row['owned'] > 0 && $row['days_left'] !== null && ($next === null || $row['days_left'] < $next)) {
                    $next = $row['days_left'];
                }
            }
        }
        return ['problem_types' => $problems, 'next_days' => $next, 'has_data' => $has_data];
    }

    /** Whole days since the licence data was read; null when there is no usable date; never negative. */
    public static function ageDays(?string $synced_at, int $now): ?int
    {
        $ts = $synced_at === null || $synced_at === '' ? false : strtotime($synced_at);
        return $ts === false ? null : max(0, intdiv($now - $ts, 86400));
    }

    /** True when the last device sync ended in an error: the licence read comes after it and did not run. */
    public static function deviceSyncFailed(string $last_sync_status): bool
    {
        return str_starts_with($last_sync_status, 'error');
    }

    public static function typeLabel(string $type): string
    {
        return self::LABELS[$type] ?? $type;
    }

    /**
     * @param list<array<string, mixed>> $subscriptions rows as Parsers::licenses() returns them
     * @param array<string, int>         $used          org usage per type
     * @return array{rows: list<array{type: string, label: string, used: int, owned: int, gap: int, level: string, reason: string, next_end: ?int, next_end_qty: int, days_left: ?int}>, expired: list<array<string, mixed>>}
     */
    public static function build(array $subscriptions, array $used, int $now): array
    {
        $owned = $next_end = $next_qty = $has_expired = [];
        $expired = [];
        foreach ($subscriptions as $s) {
            $type = (string) $s['type'];
            $end  = $s['end_time'] ?? null;
            if ($end !== null && $end < $now) {
                $expired[]          = $s;
                $has_expired[$type] = true;
                continue;
            }
            $qty           = (int) $s['quantity'];
            $owned[$type]  = ($owned[$type] ?? 0) + $qty;
            if ($end === null) {
                continue;
            }
            if (!isset($next_end[$type]) || $end < $next_end[$type]) {
                $next_end[$type] = $end;
                $next_qty[$type] = $qty;
            } elseif ($end === $next_end[$type]) {
                $next_qty[$type] += $qty;
            }
        }

        $types = array_unique(array_merge(array_keys($owned), array_keys($used)));
        sort($types);
        $rows = [];
        foreach ($types as $type) {
            $o    = $owned[$type] ?? 0;
            $u    = (int) ($used[$type] ?? 0);
            $end  = $next_end[$type] ?? null;
            $days = $end === null ? null : intdiv($end - $now, 86400);
            if ($o === 0 && $u === 0) {
                continue;
            }
            if ($o === 0 && isset($has_expired[$type])) {
                [$level, $reason] = ['danger', 'expired'];
            } elseif ($o - $u < 0) {
                [$level, $reason] = ['danger', 'short'];
            } elseif ($days !== null && $days <= self::DANGER_DAYS) {
                [$level, $reason] = ['danger', 'expiring'];
            } elseif ($days !== null && $days <= self::WARN_DAYS) {
                [$level, $reason] = ['warn', 'expiring'];
            } else {
                [$level, $reason] = ['ok', 'ok'];
            }
            $rows[] = [
                'type' => $type, 'label' => self::typeLabel($type), 'used' => $u, 'owned' => $o, 'gap' => $o - $u,
                'level' => $level, 'reason' => $reason, 'next_end' => $end, 'next_end_qty' => $next_qty[$type] ?? 0, 'days_left' => $days,
            ];
        }
        usort($expired, static fn (array $a, array $b): int => [$a['type'], $a['end_time']] <=> [$b['type'], $b['end_time']]);
        return ['rows' => $rows, 'expired' => $expired];
    }

    /**
     * Devices the plugin stores against licences in use. No gateway row: no gateway licence type exists in
     * the ORG data.
     *
     * @param array<string, int> $device_counts device_type => count
     * @param array<string, int> $used          org usage per type
     * @return list<array{label: string, devices: int, licensed: int, diff: int}>
     */
    public static function deviceComparison(array $device_counts, array $used): array
    {
        $groups = [
            ['Access points', 'ap', ['SUB-MAN']],
            ['Switches', 'switch', ['SUB-EX12', 'SUB-EX24']],
        ];
        $out = [];
        foreach ($groups as [$label, $device_type, $types]) {
            $devices  = (int) ($device_counts[$device_type] ?? 0);
            $licensed = 0;
            foreach ($types as $t) {
                $licensed += (int) ($used[$t] ?? 0);
            }
            $out[] = ['label' => $label, 'devices' => $devices, 'licensed' => $licensed, 'diff' => $devices - $licensed];
        }
        return $out;
    }
}
