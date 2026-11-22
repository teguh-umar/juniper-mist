<?php

namespace GlpiPlugin\Mist;

use GlpiPlugin\Mist\Sync\DbDeviceStore;
use GlpiPlugin\Mist\Sync\DbLicenseStore;
use Html;
use Session;

/**
 * The Licences panel: used vs owned per licence type, devices against licences, subscriptions, usage per
 * site. Read-only. Shared by the Connection page (tab) and the Licences menu page.
 */
final class LicensePanel
{
    /** @param array<string, mixed> $f the connection row */
    public static function render(int $id, array $f): void
    {
        $now    = time();
        $store  = new DbLicenseStore($id);
        $subs   = $store->subscriptions();
        $used   = $store->orgUsed();
        $sites  = $store->siteRows();
        $synced = (string) ($f['license_synced_at'] ?? '');
        $when   = $synced !== '' ? Html::convDateTime($synced) : '';
        $age    = LicenseReport::ageDays($synced, $now);
        $day    = static fn (int $ts): string => htmlescape(Html::convDate(date('Y-m-d', $ts)));

        if ((string) ($f['license_error'] ?? '') !== '') {
            // The raw text can name a proxy host, a class or SQL: only the config right sees it; others get a generic line.
            $detail = Session::haveRight(RightDefinition::CONFIG, READ)
                ? htmlescape((string) $f['license_error'])
                : __s('details are on the connection', 'mist');
            echo '<div class="alert alert-warning">' . __s('Licence data failed to load', 'mist') . ': ' . $detail
                . ' · ' . ($synced !== '' ? htmlescape(sprintf(__('showing the data of %s', 'mist'), $when)) : __s('no earlier data', 'mist')) . '</div>';
        }
        if (LicenseReport::deviceSyncFailed((string) ($f['last_sync_status'] ?? ''))) {
            echo '<div class="alert alert-info">' . __s('The last device sync failed, so this licence data was not refreshed.', 'mist') . '</div>';
        }
        $state = LicenseReport::emptyState($subs !== [] || $used !== [], $synced);
        if ($state === 'none') {
            echo '<div class="text-muted">' . __s('No licence data yet - run a sync.', 'mist') . '</div>';
            return;
        }
        if ($state === 'no_active') {
            echo '<div class="text-muted">' . __s('No active licence.', 'mist') . ' ' . htmlescape(sprintf(__('Licence data of %s', 'mist'), $when)) . '</div>';
            return;
        }
        if ($synced !== '') {
            echo '<div class="form-hint mb-2">' . htmlescape(sprintf(__('Licence data of %s', 'mist'), $when))
                . ($age !== null ? ' · ' . htmlescape(sprintf(__('%d days old', 'mist'), $age)) : '') . '</div>';
        }

        $report = LicenseReport::build($subs, $used, $now);
        if ($report['rows'] === []) {
            echo '<div class="text-muted mb-2">' . __s('No active licence.', 'mist') . '</div>';
        } else {
            echo '<table class="table table-sm"><tr><th>' . __s('Licence type', 'mist') . '</th><th>' . __s('Used', 'mist') . '</th><th>' . __s('Owned', 'mist')
                . '</th><th>' . __s('Gap', 'mist') . '</th><th>' . __s('Next expiry', 'mist') . '</th><th>' . __s('Status', 'mist') . '</th></tr>';
            foreach ($report['rows'] as $row) {
                $class  = ['danger' => 'table-danger', 'warn' => 'table-warning'][$row['level']] ?? '';
                $status = match ($row['reason']) {
                    'short'    => sprintf(__('Short by %d', 'mist'), -$row['gap']),
                    'expired'  => __('All subscriptions expired', 'mist'),
                    'expiring' => sprintf(__('Expires in %d days', 'mist'), (int) $row['days_left']),
                    default    => __('OK', 'mist'),
                };
                echo '<tr class="' . $class . '"><td>' . htmlescape($row['label']) . ($row['label'] !== $row['type'] ? ' <span class="text-muted">(' . htmlescape($row['type']) . ')</span>' : '') . '</td><td>' . (int) $row['used']
                    . '</td><td>' . (int) $row['owned'] . '</td><td>' . htmlescape(sprintf('%+d', $row['gap'])) . '</td><td>'
                    . ($row['next_end'] === null ? '-' : $day((int) $row['next_end']) . ' · ' . htmlescape(sprintf(__('%d days', 'mist'), (int) $row['days_left'])) . ' (' . htmlescape(sprintf(__('%d licences', 'mist'), (int) $row['next_end_qty'])) . ')')
                    . '</td><td>' . htmlescape($status) . '</td></tr>';
            }
            echo '</table>';
        }

        $names = ['Access points' => __('Access points', 'mist'), 'Switches' => __('Switches', 'mist')];
        echo '<h4 class="mt-3">' . __s('Devices in Mist against licences in use', 'mist') . '</h4>';
        echo '<table class="table table-sm"><tr><th></th><th>' . __s('Devices', 'mist') . '</th><th>' . __s('Licences in use', 'mist') . '</th><th>' . __s('Difference', 'mist') . '</th></tr>';
        foreach (LicenseReport::deviceComparison((new DbDeviceStore($id))->countsByType(), $used) as $c) {
            echo '<tr><td>' . htmlescape($names[$c['label']] ?? $c['label']) . '</td><td>' . (int) $c['devices'] . '</td><td>' . (int) $c['licensed'] . '</td><td>' . htmlescape(sprintf('%+d', $c['diff'])) . '</td></tr>';
        }
        echo '</table>';

        $active = array_values(array_filter($subs, static fn (array $s): bool => $s['end_time'] === null || $s['end_time'] >= $now));
        $table  = static function (array $rows, bool $with_days) use ($day, $now): void {
            echo '<table class="table table-sm"><tr><th>' . __s('Licence type', 'mist') . '</th><th>' . __s('Subscription', 'mist') . '</th><th>' . __s('Quantity', 'mist')
                . '</th><th>' . __s('Start', 'mist') . '</th><th>' . __s('End', 'mist') . '</th>' . ($with_days ? '<th>' . __s('Days left', 'mist') . '</th>' : '') . '</tr>';
            foreach ($rows as $s) {
                $end = $s['end_time'];
                echo '<tr><td>' . htmlescape(LicenseReport::typeLabel((string) $s['type'])) . '</td><td>' . htmlescape((string) $s['subscription_id']) . '</td><td>' . (int) $s['quantity']
                    . '</td><td>' . ($s['start_time'] === null ? '-' : $day((int) $s['start_time'])) . '</td><td>' . ($end === null ? __s('no end date', 'mist') : $day((int) $end)) . '</td>'
                    . ($with_days ? '<td>' . ($end === null ? '-' : (int) intdiv((int) $end - $now, 86400)) . '</td>' : '') . '</tr>';
            }
            echo '</table>';
        };
        if ($active !== []) {
            echo '<h4 class="mt-3">' . __s('Active subscriptions', 'mist') . '</h4>';
            $table($active, true);
        }
        if ($report['expired'] !== []) {
            echo '<h4 class="mt-3 text-muted">' . __s('Expired subscriptions', 'mist') . '</h4>';
            $table($report['expired'], false);
        }

        if ($sites !== []) {
            echo '<h4 class="mt-3">' . __s('Licence usage per site', 'mist') . '</h4>';
            echo '<table class="table table-sm"><tr><th>' . __s('Mist site', 'mist') . '</th><th>' . __s('Entity') . '</th><th>' . __s('Access points', 'mist') . '</th><th>'
                . __s('Switches', 'mist') . '</th><th>' . __s('Devices', 'mist') . '</th><th>' . __s('Licences in use', 'mist') . '</th></tr>';
            foreach ($sites as $site) {
                $name   = $site['name'] !== '' ? htmlescape($site['name']) : htmlescape($site['site_key']) . ' <span class="text-warning">(' . __s('unknown site', 'mist') . ')</span>';
                $entity = $site['name'] === '' ? '-' : ($site['entities_id'] === null ? '<span class="text-warning">' . __s('not mapped', 'mist') . '</span>' : (Session::haveAccessToEntity((int) $site['entities_id']) ? htmlescape((string) \Dropdown::getDropdownName('glpi_entities', (int) $site['entities_id'])) : '<span class="text-muted">' . __s('not shown', 'mist') . '</span>'));
                $parts  = [];
                foreach ($site['usages'] as $type => $n) {
                    $parts[] = htmlescape(LicenseReport::typeLabel((string) $type)) . ' ' . (int) $n;
                }
                echo '<tr><td>' . $name . '</td><td>' . $entity . '</td><td>' . (int) $site['num_aps'] . '</td><td>' . (int) $site['num_switches'] . '</td><td>' . (int) $site['num_devices']
                    . '</td><td>' . ($parts === [] ? '-' : implode(' · ', $parts)) . '</td></tr>';
            }
            echo '</table>';
        }
    }
}
