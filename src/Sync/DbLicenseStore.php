<?php

namespace GlpiPlugin\Mist\Sync;

/**
 * Licence rows of ONE connection. replaceAll swaps the whole set in one transaction, so a reader never
 * sees half of an old and half of a new set. A usage row with license_type '' carries a site's device
 * counts; scope 'org' rows are the organisation totals.
 */
final class DbLicenseStore
{
    public const LICENSES = 'glpi_plugin_mist_licenses';
    public const USAGE    = 'glpi_plugin_mist_license_usage';

    public function __construct(private int $connection_id)
    {
    }

    /**
     * @param list<array<string, mixed>> $subscriptions Parsers::licenses()['subscriptions']
     * @param array<string, int>         $summary       Parsers::licenses()['summary']
     * @param list<array<string, mixed>> $site_usages   Parsers::licenseUsages()
     */
    public function replaceAll(array $subscriptions, array $summary, array $site_usages): void
    {
        global $DB;

        $conn = ['plugin_mist_connections_id' => $this->connection_id];
        $DB->beginTransaction();
        try {
            self::assertOk($DB->delete(self::LICENSES, ['plugin_mist_connections_id' => $this->connection_id]), 'delete licences');
            self::assertOk($DB->delete(self::USAGE, ['plugin_mist_connections_id' => $this->connection_id]), 'delete usage');
            foreach ($subscriptions as $s) {
                self::assertOk($DB->insert(self::LICENSES, $conn + [
                    'license_key'        => (string) $s['license_key'],
                    'subscription_key'   => (string) $s['subscription_id'],
                    'type'               => (string) $s['type'],
                    'quantity'           => (int) $s['quantity'],
                    'remaining_quantity' => (int) $s['remaining_quantity'],
                    'start_time'         => self::time($s['start_time'] ?? null),
                    'end_time'           => self::time($s['end_time'] ?? null),
                ]), 'insert licence');
            }
            foreach ($summary as $type => $n) {
                self::assertOk($DB->insert(self::USAGE, $conn + ['scope' => 'org', 'site_key' => '', 'license_type' => (string) $type, 'used' => (int) $n]), 'insert org usage');
            }
            foreach ($site_usages as $u) {
                self::assertOk($DB->insert(self::USAGE, $conn + [
                    'scope' => 'site', 'site_key' => (string) $u['site_key'], 'license_type' => '', 'used' => 0,
                    'num_devices' => (int) $u['num_devices'], 'num_aps' => (int) $u['num_aps'], 'num_switches' => (int) $u['num_switches'],
                ]), 'insert site counts');
                foreach ($u['usages'] as $type => $n) {
                    self::assertOk($DB->insert(self::USAGE, $conn + ['scope' => 'site', 'site_key' => (string) $u['site_key'], 'license_type' => (string) $type, 'used' => (int) $n]), 'insert site usage');
                }
            }
            $DB->commit();
        } catch (\Throwable $e) {
            $DB->rollBack();
            throw $e;
        }
    }

    /** @return list<array{license_key: string, subscription_id: string, type: string, quantity: int, remaining_quantity: int, start_time: ?int, end_time: ?int}> */
    public function subscriptions(): array
    {
        global $DB;

        $out = [];
        foreach ($DB->request(['FROM' => self::LICENSES, 'WHERE' => ['plugin_mist_connections_id' => $this->connection_id], 'ORDER' => ['type', 'end_time']]) as $r) {
            $out[] = [
                'license_key' => (string) $r['license_key'], 'subscription_id' => (string) $r['subscription_key'], 'type' => (string) $r['type'],
                'quantity' => (int) $r['quantity'], 'remaining_quantity' => (int) $r['remaining_quantity'],
                'start_time' => self::epoch($r['start_time']), 'end_time' => self::epoch($r['end_time']),
            ];
        }
        return $out;
    }

    /** @return array<string, int> organisation usage per licence type */
    public function orgUsed(): array
    {
        global $DB;

        $out = [];
        foreach ($DB->request(['FROM' => self::USAGE, 'WHERE' => ['plugin_mist_connections_id' => $this->connection_id, 'scope' => 'org']]) as $r) {
            $out[(string) $r['license_type']] = (int) $r['used'];
        }
        return $out;
    }

    /**
     * One entry per site that has usage rows. A site the plugin does not know has name '' and
     * entities_id null.
     *
     * @return list<array{site_key: string, name: string, entities_id: ?int, num_devices: int, num_aps: int, num_switches: int, usages: array<string, int>}>
     */
    public function siteRows(): array
    {
        global $DB;

        $sites = [];
        foreach ($DB->request(['FROM' => 'glpi_plugin_mist_sites', 'WHERE' => ['plugin_mist_connections_id' => $this->connection_id]]) as $r) {
            $sites[(string) $r['site_key']] = ['name' => (string) $r['name'], 'entities_id' => self::siteEntity((bool) $r['is_mapped'], (int) $r['entities_id'])];
        }
        $out = [];
        foreach ($DB->request(['FROM' => self::USAGE, 'WHERE' => ['plugin_mist_connections_id' => $this->connection_id, 'scope' => 'site'], 'ORDER' => 'id']) as $r) {
            $k = (string) $r['site_key'];
            $out[$k] ??= [
                'site_key' => $k, 'name' => $sites[$k]['name'] ?? '', 'entities_id' => $sites[$k]['entities_id'] ?? null,
                'num_devices' => 0, 'num_aps' => 0, 'num_switches' => 0, 'usages' => [],
            ];
            if ((string) $r['license_type'] === '') {
                $out[$k]['num_devices'] = (int) $r['num_devices'];
                $out[$k]['num_aps'] = (int) $r['num_aps'];
                $out[$k]['num_switches'] = (int) $r['num_switches'];
            } else {
                $out[$k]['usages'][(string) $r['license_type']] = (int) $r['used'];
            }
        }
        usort($out, static fn (array $a, array $b): int => strcasecmp($a['name'] !== '' ? $a['name'] : $a['site_key'], $b['name'] !== '' ? $b['name'] : $b['site_key']));
        return $out;
    }

    /** A write that reports failure aborts the transaction (the caller rolls back); it never commits a partial set. */
    public static function assertOk(mixed $result, string $what): void
    {
        if ($result === false) {
            throw new \RuntimeException('Licence store: ' . $what . ' failed');
        }
    }

    /** An unmapped site is stored with entities_id 0, which would read as the root entity: report null. */
    public static function siteEntity(bool $is_mapped, int $entities_id): ?int
    {
        return $is_mapped ? $entities_id : null;
    }

    private static function time(mixed $epoch): ?string
    {
        return is_int($epoch) && $epoch >= 86400 && $epoch < 2147397248 ? date('Y-m-d H:i:s', $epoch) : null;
    }

    private static function epoch(mixed $ts): ?int
    {
        $t = $ts === null ? false : strtotime((string) $ts);
        return $t === false ? null : $t;
    }
}
