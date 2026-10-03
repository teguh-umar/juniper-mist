<?php

namespace GlpiPlugin\Mist;

use GlpiPlugin\Mist\Assets\Capabilities;
use GlpiPlugin\Mist\Assets\GlpiAssetGateway;
use GlpiPlugin\Mist\Assets\ItemtypeMap;
use GlpiPlugin\Mist\Matching\DbAssetLookup;
use GlpiPlugin\Mist\Matching\Resolver;
use GlpiPlugin\Mist\Mist\Client;
use GlpiPlugin\Mist\Mist\ClientException;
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

    public static function buildClient(): Client
    {
        global $CFG_GLPI;

        $cfg = $CFG_GLPI;
        $cfg['proxy_passwd_clear'] = !empty($CFG_GLPI['proxy_passwd']) ? (string) ((new \GLPIKey())->decrypt($CFG_GLPI['proxy_passwd']) ?? '') : '';
        return new Client(Config::get('mist_host'), Config::token(), Config::get('org_key'), null, Client::proxyFromGlpi($cfg));
    }

    public static function cronDeviceSync(\CronTask $task): int
    {
        $now = (string) \Session::getCurrentTime();

        if (Config::get('api_token') === '' || Config::get('org_key') === '') {
            Config::set(['last_sync_status' => 'error: not configured (token / Test connection)']);
            $task->log('not configured: set the token and run Test connection in Setup');
            return 0;
        }

        $lock       = new DbSyncLock();
        $locked     = false;
        $unloadable = [];
        try {
            $mapped     = array_values(array_filter(array_map([Config::class, 'itemtypeFor'], ItemtypeMap::DEVICE_TYPES)));
            $lookup     = new DbAssetLookup($mapped);
            $unloadable = $lookup->missingItemtypes();

            $sync = new DeviceSync(
                self::buildClient(),
                new DbSiteStore(),
                new DbDeviceStore(),
                new Resolver($lookup, (int) Config::get('autoupdatesystems_id')),
                new GlpiAssetGateway((int) Config::get('autoupdatesystems_id')),
                static function (string $type) use ($unloadable): string {
                    $t = Config::itemtypeFor($type);
                    return in_array($t, $unloadable, true) ? '' : $t;
                },
                [Capabilities::class, 'forItemtype'],
                Config::enabledFields()
            );

            if (!$lock->acquire(0)) {
                $task->log('another Mist sync is running; skipped');
                return 0;
            }
            $locked = true;
            $counts = $sync->run($now);
        } catch (ClientException $e) {
            // Nothing was written (DeviceSync reads everything first). Leave the last-success
            // timestamp untouched, so Setup and Monitoring show the data as stale (spec D16).
            Config::set(['last_sync_status' => 'error: ' . substr($e->getMessage(), 0, 900)]);
            \Toolbox::logInFile('mist', 'DeviceSync: ' . $e->getMessage() . "\n", true);
            $task->log($e->getMessage());
            return 0;
        } catch (\Throwable $e) {
            // Store, lookup or setup failure: record it the same way, never as a success.
            $message = get_class($e) . ': ' . $e->getMessage();
            Config::set(['last_sync_status' => 'error: ' . substr($message, 0, 900)]);
            \Toolbox::logInFile('mist', 'DeviceSync: ' . $message . "\n", true);
            $task->log($message);
            return 0;
        } finally {
            if ($locked) {
                $lock->release();
            }
        }
        $problems = [];
        if ($unloadable !== []) {
            $problems[] = 'asset types not loadable here: ' . implode(', ', $unloadable);
        }
        if ($counts['pending'] > 0) {
            $problems[] = $counts['pending'] . ' device(s) could not be written; see files/_log/mist.log';
        }
        foreach ($sync->lastErrors() as $error) {
            \Toolbox::logInFile('mist', 'DeviceSync write: ' . $error . "\n", true);
        }
        Config::set([
            'last_sync_at'     => $now,
            'last_sync_status' => $problems === [] ? 'ok' : substr(implode(' | ', $problems), 0, 900),
            'last_sync_counts' => (string) json_encode($counts),
        ]);
        \Toolbox::logInFile('mist', 'DeviceSync: ' . self::summary($counts) . "\n", true);
        $task->addVolume($counts['fetched']);
        $task->log(self::summary($counts));
        return 1;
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
