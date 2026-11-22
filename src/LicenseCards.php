<?php

namespace GlpiPlugin\Mist;

use GlpiPlugin\Mist\Sync\DbConnectionStore;
use GlpiPlugin\Mist\Sync\DbLicenseStore;
use Html;
use Session;

/**
 * Dashboard cards of the Licences data. The card builders are pure; the providers are the GLPI-bound part:
 * right check, read of the stored licence rows, grey card instead of an exception. Core calls a provider
 * through its 'Class::method' string and passes one array.
 *
 * COLOUR: core merges the card's stored options (they always carry a background colour) OVER the provider
 * result, so a provider's own 'color' is always replaced. The colour therefore travels as 'mist_color' and
 * our widget type (mistBigNumber, see widgetTypes()) turns it into the 'color' Widget::bigNumber paints.
 */
final class LicenseCards
{
    private const GREEN  = '#2fb344';
    private const YELLOW = '#f59f00';
    private const RED    = '#d63939';
    private const GREY   = '#CCCCCC';

    private const ICON_PROBLEMS = 'ti ti-license';
    private const ICON_EXPIRY   = 'ti ti-calendar-time';

    /** @return array<string, array<string, mixed>> card id => definition, as core's card list expects */
    public static function cards(): array
    {
        return [
            'mist_license_problems' => [
                'widgettype' => ['mistBigNumber'],
                'group'      => 'Juniper Mist',
                'label'      => __('Licence types with a problem', 'mist'),
                'provider'   => 'GlpiPlugin\Mist\LicenseCards::problemTypes',
            ],
            'mist_license_next_expiry' => [
                'widgettype' => ['mistBigNumber'],
                'group'      => 'Juniper Mist',
                'label'      => __('Days to next licence expiry', 'mist'),
                'provider'   => 'GlpiPlugin\Mist\LicenseCards::nextExpiry',
            ],
        ];
    }

    /** @param array<string, mixed> $params */
    public static function problemTypes(array $params = []): array
    {
        $label = __('Licence types with a problem', 'mist');
        if (!Session::haveRight(RightDefinition::MONITORING, READ)) {
            return self::greyCard($label, self::ICON_PROBLEMS, __('No access', 'mist'));
        }
        try {
            $g = self::gather();
            return self::problemCard($g['summary'], Html::getPrefixedUrl(Menu::LICENSE_PAGE), $g['date']);
        } catch (\Throwable $e) {
            \Toolbox::logInFile('mist', 'LicenseCards ' . $e::class . ': ' . $e->getMessage() . "\n", true);
            return self::greyCard($label, self::ICON_PROBLEMS, __('Licence data unavailable', 'mist'));
        }
    }

    /** @param array<string, mixed> $params */
    public static function nextExpiry(array $params = []): array
    {
        $label = __('Days to next licence expiry', 'mist');
        if (!Session::haveRight(RightDefinition::MONITORING, READ)) {
            return self::greyCard($label, self::ICON_EXPIRY, __('No access', 'mist'));
        }
        try {
            $g = self::gather();
            return self::expiryCard($g['summary'], Html::getPrefixedUrl(Menu::LICENSE_PAGE), $g['date']);
        } catch (\Throwable $e) {
            \Toolbox::logInFile('mist', 'LicenseCards ' . $e::class . ': ' . $e->getMessage() . "\n", true);
            return self::greyCard($label, self::ICON_EXPIRY, __('Licence data unavailable', 'mist'));
        }
    }

    /**
     * @param array{problem_types: int, next_days: ?int, has_data: bool} $summary
     * @return array{number: int, url: string, label: string, icon: string, mist_color: string, alt: string}
     */
    public static function problemCard(array $summary, string $url, ?string $data_date): array
    {
        $label = __('Licence types with a problem', 'mist');
        if (!$summary['has_data']) {
            return self::greyCard($label, self::ICON_PROBLEMS, __('No licence data yet', 'mist'), $url);
        }
        return [
            'number' => $summary['problem_types'],
            'url'    => $url,
            'label'  => $label,
            'icon'   => self::ICON_PROBLEMS,
            'mist_color' => $summary['problem_types'] === 0 ? self::GREEN : self::RED,
            'alt'    => self::age($data_date),
        ];
    }

    /**
     * @param array{problem_types: int, next_days: ?int, has_data: bool} $summary
     * @return array{number: int, url: string, label: string, icon: string, mist_color: string, alt: string}
     */
    public static function expiryCard(array $summary, string $url, ?string $data_date): array
    {
        $label = __('Days to next licence expiry', 'mist');
        if (!$summary['has_data']) {
            return self::greyCard($label, self::ICON_EXPIRY, __('No licence data yet', 'mist'), $url);
        }
        $days = $summary['next_days'];
        if ($days === null) {
            return self::greyCard($label, self::ICON_EXPIRY, __('No subscription with an end date', 'mist'), $url);
        }
        return [
            'number' => $days,
            'url'    => $url,
            'label'  => $label,
            'icon'   => self::ICON_EXPIRY,
            'mist_color' => $days > LicenseReport::WARN_DAYS ? self::GREEN : ($days > LicenseReport::DANGER_DAYS ? self::YELLOW : self::RED),
            'alt'    => self::age($data_date),
        ];
    }

    /** @return array{number: int, url: string, label: string, icon: string, mist_color: string, alt: string} */
    public static function greyCard(string $label, string $icon, string $reason, string $url = ''): array
    {
        return ['number' => 0, 'url' => $url, 'label' => $label, 'icon' => $icon, 'mist_color' => self::GREY, 'alt' => $reason];
    }

    /** @return array<string, array<string, mixed>> widget types for the dashboard_types hook (chained by the caller) */
    public static function widgetTypes(): array
    {
        global $CFG_GLPI;

        return [
            'mistBigNumber' => [
                'label'    => __('Big number (Juniper Mist status colour)', 'mist'),
                'function' => 'GlpiPlugin\Mist\LicenseCards::bigNumber',
                'image'    => ($CFG_GLPI['root_doc'] ?? '') . '/pics/charts/bignumber.png',
            ],
        ];
    }

    /** Widget function: core's big number, painted with the colour the data chose, not the editor's. */
    public static function bigNumber(array $params = []): string
    {
        return \Glpi\Dashboard\Widget::bigNumber(self::widgetParams($params));
    }

    /**
     * Pure. 'color' is what Widget::bigNumber paints; it comes from mist_color, so the background colour stored in
     * the card options (merged over the provider result by core) cannot change the status colour.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public static function widgetParams(array $params): array
    {
        return ['color' => (string) ($params['mist_color'] ?? '')] + $params;
    }

    /** Pure. A paused connection keeps its last licence rows while days_left keeps running, so it must not count. */
    public static function countsTowardsCards(array $connection): bool
    {
        return (int) ($connection['is_active'] ?? 1) === 1;
    }

    private static function age(?string $data_date): string
    {
        return $data_date !== null && $data_date !== '' ? sprintf(__('Licence data of %s', 'mist'), $data_date) : __('Licence data', 'mist');
    }

    /**
     * Reports of the connections the session may see (entity-restricted). A connection with no licence rows
     * is left out: it is neither "no data" nor a green zero.
     *
     * @return array{summary: array{problem_types: int, next_days: ?int, has_data: bool}, date: ?string}
     */
    private static function gather(): array
    {
        $now     = time();
        $reports = [];
        $dates   = [];
        foreach ((new DbConnectionStore())->visible() as $conn) {
            if (!self::countsTowardsCards($conn)) {
                continue;
            }
            $store = new DbLicenseStore((int) $conn['id']);
            $subs  = $store->subscriptions();
            $used  = $store->orgUsed();
            if ($subs === [] && $used === []) {
                continue;
            }
            $reports[] = LicenseReport::build($subs, $used, $now);
            $at        = (string) ($conn['license_synced_at'] ?? '');
            if ($at !== '') {
                $dates[] = $at;
            }
        }
        return ['summary' => LicenseReport::summarize($reports), 'date' => $dates === [] ? null : min($dates)];
    }
}
