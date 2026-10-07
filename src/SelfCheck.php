<?php

namespace GlpiPlugin\Mist;

use GlpiPlugin\Mist\Assets\Capabilities;
use GlpiPlugin\Mist\Assets\ItemtypeMap;
use GlpiPlugin\Mist\Matching\DbAssetLookup;
use GlpiPlugin\Mist\Sync\DbConnectionStore;

/** Runtime checks against the real GLPI + DB. Run on the VM via tools/selfcheck.php. */
final class SelfCheck
{
    /** @return array<string, callable(): void> */
    public static function checks(): array
    {
        return [
            'schema/tables' => static function (): void {
                global $DB;
                self::assert($DB->tableExists('glpi_plugin_mist_devices') && $DB->tableExists('glpi_plugin_mist_sites') && $DB->tableExists('glpi_plugin_mist_connections') && $DB->fieldExists('glpi_plugin_mist_devices', 'entities_id'),'mist tables missing - re-run plugin:install');
            },
            'rights/registered' => static function (): void {
                $all = array_keys(\ProfileRight::getAllPossibleRights());
                self::assert(array_diff(RightDefinition::names(), $all) === [], 'plugin rights not registered');
            },
            'rights/super-admin-full' => static function (): void {
                global $DB;
                foreach ($DB->request(['FROM' => 'glpi_profilerights', 'WHERE' => ['name' => 'config']]) as $row) {
                    if (((int) $row['rights'] & UPDATE) !== UPDATE) {
                        continue;
                    }
                    $mine = \ProfileRight::getProfileRights((int) $row['profiles_id'], RightDefinition::names());
                    foreach (RightDefinition::ALL as $name => $mask) {
                        self::assert((int) ($mine[$name] ?? 0) === $mask, "profile {$row['profiles_id']} lacks full {$name}");
                    }
                }
            },
            'cron/device-sync' => static function (): void {
                $task = new \CronTask();
                self::assert($task->getFromDBbyName(Cron::class, 'DeviceSync'), 'DeviceSync cron not registered');
                self::assert((int) $task->fields['mode'] === \CronTask::MODE_EXTERNAL, 'DeviceSync is not in CLI mode');
                self::assert((int) $task->fields['frequency'] === Config::syncSeconds(), 'DeviceSync frequency differs from Setup (' . $task->fields['frequency'] . 's)');
            },
            'autoupdate/row' => static function (): void {
                $aus = new \AutoUpdateSystem();
                self::assert($aus->getFromDB((int) Config::get('autoupdatesystems_id')) && $aus->fields['name'] === 'Juniper Mist', 'AutoUpdateSystem "Juniper Mist" missing - re-run plugin:install');
            },
            'connections/secured' => static function (): void {
                self::assert(in_array('glpi_plugin_mist_connections.api_token', (new \GLPIKey())->getFields(), true), 'api_token column is not a registered secured field');
                $rows = (new DbConnectionStore())->active();
                self::assert($rows !== [], 'Setup > Juniper Mist: no active connection');
                foreach ($rows as $row) {
                    self::assert((string) $row['api_token'] !== '', "connection #{$row['id']}: no API token stored");
                    self::assert(Connection::token($row) !== '', "connection #{$row['id']}: token cannot be decrypted with this instance key (stored in clear text or with another key) - re-enter it");
                    self::assert((string) $row['api_token'] !== Connection::token($row), "connection #{$row['id']}: token is stored in clear text");
                }
            },
            'connections/orphans' => static function (): void {
                global $DB;
                foreach (['glpi_plugin_mist_sites', 'glpi_plugin_mist_devices'] as $table) {
                    $n = count($DB->request(['SELECT' => ['id'], 'FROM' => $table, 'WHERE' => ['NOT' => ['plugin_mist_connections_id' => array_column(iterator_to_array($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_plugin_mist_connections']), false), 'id') ?: [-1]]]]));
                    self::assert($n === 0, "{$n} row(s) in {$table} belong to no connection (development leftovers: DELETE FROM {$table} WHERE plugin_mist_connections_id NOT IN (SELECT id FROM glpi_plugin_mist_connections))");
                }
            },
            'connections/scope' => static function (): void {
                global $DB;
                foreach ((new DbConnectionStore())->active() as $row) {
                    $scope = Connection::scope((int) $row['entities_id']);
                    foreach ($DB->request(['SELECT' => ['device_key', 'entities_id'], 'FROM' => 'glpi_plugin_mist_devices', 'WHERE' => ['plugin_mist_connections_id' => (int) $row['id']]]) as $dev) {
                        self::assert(\GlpiPlugin\Mist\EntityScope::inScope((int) $dev['entities_id'], $scope), "device {$dev['device_key']} has entity {$dev['entities_id']} outside the scope of connection #{$row['id']} (run a sync to re-stamp it)");
                    }
                    foreach ($DB->request(['SELECT' => ['site_key', 'entities_id'], 'FROM' => 'glpi_plugin_mist_sites', 'WHERE' => ['plugin_mist_connections_id' => (int) $row['id'], 'entities_id' => ['>', 0]]]) as $site) {
                        self::assert(\GlpiPlugin\Mist\EntityScope::inScope((int) $site['entities_id'], $scope), "site {$site['site_key']} is mapped outside the scope of connection #{$row['id']}");
                    }
                }
            },
            'suite/lib-shas' => static function (): void {
                $expected = [
                    'Menu.php'      => '34F40CBBFE14842972BB8806F6F0E9C8810D914FD57D2D1DD286033255CCCF88',
                    'ConfigTab.php' => 'F94A80C1C813A951919A20D2521DE35B431F9C836BBCCE89BAC70E544D0B80FA',
                    'AssetTab.php'  => 'F8629CCA6D141B1E9271686C8D7F9D65E4FC84E39CF07E85B10FBC849A0B2466',
                ];
                foreach ($expected as $file => $sha) {
                    $actual = strtoupper((string) hash_file('sha256', dirname(__DIR__) . '/lib/pgnsuite/' . $file));
                    self::assert($actual === $sha, "lib/pgnsuite/{$file} is not canonical ({$actual})");
                }
            },
            'itemtypes/loadable' => static function (): void {
                $mapped = array_values(array_filter(array_map([Config::class, 'itemtypeFor'], ItemtypeMap::DEVICE_TYPES)));
                $missing = (new DbAssetLookup($mapped))->missingItemtypes();
                self::assert($missing === [], 'mapped asset types not loadable here: ' . implode(', ', $missing));
                foreach (['ap', 'switch'] as $type) {
                    self::assert(Config::itemtypeFor($type) !== '', "no GLPI asset type mapped for {$type} (Setup > Juniper Mist)");
                }
            },
            'itemtypes/capabilities' => static function (): void {
                $problems = [];
                foreach (ItemtypeMap::DEVICE_TYPES as $type) {
                    $it = Config::itemtypeFor($type);
                    if ($it === '') {
                        continue;
                    }
                    foreach (Capabilities::missingReasons($it, Capabilities::enabledCapacities($it)) as $field => $why) {
                        $problems[] = "{$type} -> {$it}: {$field}: {$why}";
                    }
                }
                self::assert($problems === [], implode('; ', $problems));
            },
            'lookup/smoke' => static function (): void {
                $mapped = array_values(array_filter(array_map([Config::class, 'itemtypeFor'], ItemtypeMap::DEVICE_TYPES)));
                $lookup = new DbAssetLookup($mapped);
                self::assert($lookup->bySerial('__mist_selfcheck_no_such_serial__') === [], 'serial lookup returned rows for a nonsense serial');
                self::assert($lookup->byMac('000000000000') === [], 'MAC lookup returned rows for 00:00:00:00:00:00');
                self::assert($lookup->nameOrIpTaken('__mist_selfcheck__', '192.0.2.254') === false, 'name/IP lookup returned true for nonsense');
            },
            'mist/connection' => static function (): void {
                // Expected to FAIL until VM egress to the Mist host is open (spec §13 item 1).
                foreach ((new DbConnectionStore())->active() as $row) {
                    $client = Cron::buildClient($row);
                    $privs  = $client->orgPrivileges($client->self());
                    self::assert($privs !== [], "connection #{$row['id']}: connected, but the token has no organisation privilege");
                }
            },
        ];
    }

    private static function assert(bool $cond, string $msg): void
    {
        if (!$cond) {
            throw new \RuntimeException($msg);
        }
    }
}
