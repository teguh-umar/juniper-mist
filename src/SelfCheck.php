<?php

namespace GlpiPlugin\Mist;

use GlpiPlugin\Mist\Assets\Capabilities;
use GlpiPlugin\Mist\Assets\ItemtypeMap;
use GlpiPlugin\Mist\Matching\DbAssetLookup;

/** Runtime checks against the real GLPI + DB. Run on the VM via tools/selfcheck.php. */
final class SelfCheck
{
    /** @return array<string, callable(): void> */
    public static function checks(): array
    {
        return [
            'schema/tables' => static function (): void {
                global $DB;
                self::assert($DB->tableExists('glpi_plugin_mist_devices') && $DB->tableExists('glpi_plugin_mist_sites'), 'mist tables missing - re-run plugin:install');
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
            'config/token-secured' => static function (): void {
                self::assert((new \GLPIKey())->isConfigSecured(Config::CONTEXT, 'api_token'), 'api_token is not a secured config');
                $raw = Config::get('api_token');
                self::assert($raw !== '', 'Setup > Juniper Mist: no API token stored');
                self::assert(Config::token() !== '', 'api_token cannot be decrypted with this instance key (stored in clear text or with another key) - re-enter it in Setup');
                self::assert($raw !== Config::token(), 'api_token is stored in clear text');
            },
            'suite/lib-shas' => static function (): void {
                $expected = [
                    'ConfigTab.php' => '008C4C817DB2E42040915136108CD41917C34760A8F4CDDC60E46BDB208F39D0',
                    'AssetTab.php'  => 'C7F6C88B58BE9A7AAF172F3A2F2DBAAFBB07B0CE1898BA5A74A0EDB61EA143A9',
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
                $client = Cron::buildClient();
                $privs  = $client->orgPrivileges($client->self());
                self::assert($privs !== [], 'connected, but the token has no organisation privilege');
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
