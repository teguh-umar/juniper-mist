<?php

namespace GlpiPlugin\Mist;

use GlpiPlugin\Mist\Assets\Capabilities;
use GlpiPlugin\Mist\Assets\GlpiAssetGateway;
use GlpiPlugin\Mist\Assets\ItemtypeMap;
use GlpiPlugin\Mist\Matching\DbAssetLookup;
use GlpiPlugin\Mist\Matching\Resolver;
use GlpiPlugin\Mist\Mist\Client;
use GlpiPlugin\Mist\Mist\ClientException;
use GlpiPlugin\Mist\Sync\DbConnectionStore;
use GlpiPlugin\Mist\Sync\DbLicenseStore;
use GlpiPlugin\Mist\Sync\LicenseSync;
use GlpiPlugin\Mist\Sync\DbDeviceStore;
use GlpiPlugin\Mist\Sync\DbSiteStore;
use GlpiPlugin\Mist\Sync\DbSyncLock;
use GlpiPlugin\Mist\Sync\DeviceSync;

final class Cron extends \CommonGLPI
{
    public static function getTypeName($nb = 0)
    {
        return 'Juniper Mist';
    }

    public static function cronInfo($name)
    {
        return match ($name) {
            'DeviceSync' => ['description' => __('Import and update GLPI assets from the Juniper Mist inventory', 'mist')],
            default      => [],
        };
    }

    /** @param array<string, mixed> $connection a glpi_plugin_mist_connections row */
    public static function buildClient(array $connection): Client
    {
        global $CFG_GLPI;

        $cfg = $CFG_GLPI;
        $cfg['proxy_passwd_clear'] = !empty($CFG_GLPI['proxy_passwd']) ? (string) ((new \GLPIKey())->decrypt($CFG_GLPI['proxy_passwd']) ?? '') : '';
        return new Client((string) $connection['mist_host'], Connection::token($connection), (string) ($connection['org_key'] ?? ''), null, Client::proxyFromGlpi($cfg));
    }

    public static function cronDeviceSync(\CronTask $task): int
    {
        $now         = (string) \Session::getCurrentTime();
        $connections = (new DbConnectionStore())->active();
        if ($connections === []) {
            $task->log('no active Mist connection: add one in Setup');
            return 0;
        }

        $lock = new DbSyncLock();
        if (!$lock->acquire(0)) {
            $task->log('another Mist sync is running; skipped');
            return 0;
        }
        $done = 0;
        try {
            foreach ($connections as $conn) {
                if (self::syncOne($task, $conn, $now)) {
                    $done++;
                }
            }
        } finally {
            $lock->release();
        }
        return $done;
    }

    /**
     * One connection. A failure is recorded on that connection's row and never reaches the
     * others; nothing was written because DeviceSync reads everything first (spec D16).
     *
     * @param array<string, mixed> $conn
     */
    private static function syncOne(\CronTask $task, array $conn, string $now): bool
    {
        $store = new DbConnectionStore();
        $id    = (int) $conn['id'];
        $label = '#' . $id . ' ' . $conn['name'];

        if (Connection::token($conn) === '' || (string) ($conn['org_key'] ?? '') === '') {
            $store->saveStatus($id, ['last_sync_status' => 'error: not configured (token / Test connection)']);
            $task->log($label . ': not configured: set the token and run Test connection in Setup');
            return false;
        }

        $unloadable = [];
        try {
            $mapped     = array_values(array_filter(array_map([Config::class, 'itemtypeFor'], ItemtypeMap::DEVICE_TYPES)));
            $lookup     = new DbAssetLookup($mapped);
            $unloadable = $lookup->missingItemtypes();

            $client = self::buildClient($conn);
            $sync = new DeviceSync(
                $client,
                new DbSiteStore($id),
                new DbDeviceStore($id),
                new Resolver($lookup, (int) Config::get('autoupdatesystems_id')),
                new GlpiAssetGateway((int) Config::get('autoupdatesystems_id')),
                static function (string $type) use ($unloadable): string {
                    $t = Config::itemtypeFor($type);
                    return in_array($t, $unloadable, true) ? '' : $t;
                },
                [Capabilities::class, 'forItemtype'],
                Config::enabledFields(),
                (int) $conn['entities_id'],
                Connection::scope((int) $conn['entities_id'])
            );
            $counts = $sync->run($now);
        } catch (ClientException $e) {
            $store->saveStatus($id, ['last_sync_status' => 'error: ' . substr($e->getMessage(), 0, 900)]);
            \Toolbox::logInFile('mist', 'DeviceSync ' . $label . ': ' . $e->getMessage() . "\n", true);
            $task->log($label . ': ' . $e->getMessage());
            return false;
        } catch (\Throwable $e) {
            // Store, lookup or setup failure: record it the same way, never as a success.
            $message = get_class($e) . ': ' . $e->getMessage();
            $store->saveStatus($id, ['last_sync_status' => 'error: ' . substr($message, 0, 900)]);
            \Toolbox::logInFile('mist', 'DeviceSync ' . $label . ': ' . $message . "\n", true);
            $task->log($label . ': ' . $message);
            return false;
        }

        $problems = [];
        if ($unloadable !== []) {
            $problems[] = 'asset types not loadable here: ' . implode(', ', $unloadable);
        }
        if ($counts['pending'] > 0) {
            $problems[] = $counts['pending'] . ' device(s) could not be written; see files/_log/mist.log';
        }
        foreach ($sync->lastErrors() as $error) {
            \Toolbox::logInFile('mist', 'DeviceSync write ' . $label . ': ' . $error . "\n", true);
        }
        $store->saveStatus($id, [
            'last_sync_at' => $now,
            'last_sync_status' => $problems === [] ? 'ok' : substr(implode(' | ', $problems), 0, 900),
            'last_sync_counts' => (string) json_encode($counts),
        ]);
        \Toolbox::logInFile('mist', 'DeviceSync ' . $label . ': ' . self::summary($counts) . "\n", true);

        // Licences: read after the devices, in a try of their own. A failure here is recorded on the
        // connection (license_error) and never changes the device-sync result or this return value.
        try {
            (new LicenseSync($client, static function (array $subs, array $summary, array $usages, string $at) use ($id): void {
                (new DbLicenseStore($id))->replaceAll($subs, $summary, $usages, $at);
            }))->run($now);
            $store->saveStatus($id, ['license_synced_at' => $now, 'license_error' => '']);
        } catch (\Throwable $e) {
            $message = $e instanceof ClientException ? $e->getMessage() : get_class($e) . ': ' . $e->getMessage();
            $store->saveStatus($id, ['license_error' => substr($message, 0, 900)]);
            \Toolbox::logInFile('mist', 'LicenseSync ' . $label . ': ' . $message . "\n", true);
            $task->log($label . ': licences: ' . $message);
        }
        $task->addVolume($counts['fetched']);
        $task->log($label . ': ' . self::summary($counts));
        return true;
    }

    /** @param array<string, int> $c */
    public static function summary(array $c): string
    {
        return implode(', ', array_map(static fn ($k, $v) => "{$k} {$v}", array_keys($c), $c));
    }

    /** "Schedule sync now" (D20): the CLI cron runs it at its next tick. Never runs it here. */
    public static function scheduleNow(): void
    {
        global $DB;

        $DB->update('glpi_crontasks', ['lastrun' => null], ['itemtype' => self::class, 'name' => 'DeviceSync']);
    }

    public static function setFrequency(int $seconds): void
    {
        $task = new \CronTask();
        if ($task->getFromDBbyName(self::class, 'DeviceSync')) {
            $task->update(['id' => $task->getID(), 'frequency' => $seconds]);
        }
    }
}
