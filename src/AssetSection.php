<?php

namespace GlpiPlugin\Mist;

use CommonDBTM;
use CommonGLPI;

/**
 * Provides the "Juniper Mist" section of the shared ICT Tools asset-form tab
 * (lib/pgnsuite/AssetTab.php): shows this asset's linked Mist device info,
 * read-only. Never writes to the asset's own fields (hub rule: never writes
 * comment/states_id/etc to a GLPI asset - this is additive display only).
 */
final class AssetSection
{
    /**
     * @return list<array{key: string, title: string, icon: string, order: int, render: string}>
     */
    public static function provide(CommonGLPI $item): array
    {
        if (!$item instanceof CommonDBTM || $item->isNewItem()) {
            return [];
        }
        $device = self::deviceFor($item);
        if ($device === null) {
            return [];
        }
        return [[
            'key'    => 'device',
            'title'  => __('Juniper Mist', 'mist'),
            'icon'   => 'ti ti-wifi',
            'order'  => 80,
            'render' => self::class . '::render',
        ]];
    }

    public static function render(CommonGLPI $item): void
    {
        if (!$item instanceof CommonDBTM) {
            return;
        }
        $device = self::deviceFor($item);
        if ($device === null) {
            return;
        }
        $f = $device->fields;
        echo '<table class="table table-sm">';
        echo '<tr><th>' . __s('Notes in Mist', 'mist') . '</th><td>' . nl2br(htmlescape((string) ($f['notes'] ?? ''))) . '</td></tr>';
        $state = (string) ($f['match_state'] ?? '');
        echo '<tr><th>' . __s('State') . '</th><td>' . htmlescape(State::stateLabels()[$state] ?? $state) . '</td></tr>';
        $reason = (string) ($f['review_reason'] ?? '');
        if ($reason !== '') {
            echo '<tr><th>' . __s('Review reason', 'mist') . '</th><td class="text-warning">' . htmlescape(State::reasonLabels()[$reason] ?? $reason) . '</td></tr>';
        }
        echo '</table>';
        echo '<a class="btn btn-sm btn-outline-secondary" href="' . htmlescape(Device::getFormURLWithID((int) $f['id'])) . '"><i class="ti ti-external-link me-1"></i>' . __s('Open in Juniper Mist', 'mist') . '</a>';
    }

    /** The Mist device row linked to this asset, if any, and only if the current user may read it. */
    private static function deviceFor(CommonDBTM $item): ?Device
    {
        $device = new Device();
        if (!$device->getFromDBByCrit(['itemtype' => $item::class, 'items_id' => (int) $item->getID()])) {
            return null;
        }
        if (!$device->can((int) $device->fields['id'], READ)) {
            return null;
        }
        return $device;
    }
}
