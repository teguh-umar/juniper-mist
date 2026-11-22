<?php

namespace GlpiPlugin\Mist;

use GlpiPlugin\Mist\Sync\DbConnectionStore;
use GlpiPlugin\Mist\Sync\DbLicenseStore;
use Html;
use Session;

/**
 * Dashboard cards of the Licences data (bigNumber). The card builders are pure; the providers are the
 * GLPI-bound part: right check, read of the stored licence rows, grey card instead of an exception.
 * Core calls a provider through its 'Class::method' string and passes one array.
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
                'widgettype' => ['bigNumber'],
                'group'      => 'Juniper Mist',
                'label'      => __('Licence types with a problem', 'mist'),
                'provider'   => 'GlpiPlugin\Mist\LicenseCards::problemTypes',
            ],
            'mist_license_next_expiry' => [
                'widgettype' => ['bigNumber'],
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
        } catch (\Throwable) {
            return self::greyCard($label, self::ICON_PROBLEMS, __('No licence data yet', 'mist'));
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
        } catch (\Throwable) {
            return self::greyCard($label, self::ICON_EXPIRY, __('No licence data yet', 'mist'));
        }
    }

    /**
     * @param array{problem_types: int, next_days: ?int, has_data: bool} $summary
     * @return array{number: int, url: string, label: string, icon: string, color: string, alt: string}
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
            'color'  => $summary['problem_types'] === 0 ? self::GREEN : self::RED,
            'alt'    => self::age($data_date),
        ];
    }

    /**
     * @param array{problem_types: int, next_days: ?int, has_data: bool} $summary
     * @return array{number: int, url: string, label: string, icon: string, color: string, alt: string}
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
            'color'  => $days > LicenseReport::WARN_DAYS ? self::GREEN : ($days > LicenseReport::DANGER_DAYS ? self::YELLOW : self::RED),
            'alt'    => self::age($data_date),
        ];
    }

    /** @return array{number: int, url: string, label: string, icon: string, color: string, alt: string} */
    public static function greyCard(string $label, string $icon, string $reason, string $url = ''): array
    {
        return ['number' => 0, 'url' => $url, 'label' => $label, 'icon' => $icon, 'color' => self::GREY, 'alt' => $reason];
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
