<?php

namespace GlpiPlugin\Mist;

use GlpiPlugin\Mist\Assets\Capabilities;
use GlpiPlugin\Mist\Assets\FieldCatalog;
use GlpiPlugin\Mist\Assets\ItemtypeMap;
use GlpiPlugin\Mist\Sync\DbConnectionStore;

/**
 * Juniper Mist section in the shared "ICT Tools" tab on Setup > General (hub §5). The same form
 * renders on front/config.php for admins without core `config` READ.
 */
final class SuiteConfig
{
    public const SECTION = 'mist';

    public const FROM_SUITE_FIELD = '_from_pgnsuite';

    public static function section(): ?array
    {
        if (!\Session::haveRight(RightDefinition::CONFIG, READ)) {
            return null;
        }
        return ['title' => 'Juniper Mist', 'icon' => 'ti ti-wifi', 'order' => 80, 'render' => self::class . '::render'];
    }

    public static function render(): void
    {
        self::showForm(true);
    }

    /** Pure. @param list<array{role: string}> $privs */
    public static function tokenWarning(array $privs): ?string
    {
        foreach ($privs as $p) {
            if (($p['role'] ?? '') !== 'read') {
                return __('This token can change the Mist configuration. The plugin only reads, but a read-only token is recommended for production.', 'mist');
            }
        }
        return null;
    }

    /** @return array<string, string> itemtype => label */
    public static function offeredItemtypes(): array
    {
        return ['NetworkEquipment' => \NetworkEquipment::getTypeName(2)] + CustomAssets::active();
    }

    public static function showForm(bool $from_suite = false): void
    {
        $canedit  = \Session::haveRight('config', UPDATE);   // instance-wide settings: Super-Admin only
        $disabled = $canedit ? '' : ' disabled';
        $sfx      = $from_suite ? '-suite' : '';

        // Connections: only the entities this user can see (suite rule 5).
        echo '<h3>' . __s('Mist connections', 'mist') . '</h3>';
        $rows = (new DbConnectionStore())->visible();
        if ($rows === []) {
            echo '<div class="text-muted mb-2">' . __s('No connection yet.', 'mist') . '</div>';
        } else {
            $stale_days = max(1, (int) Config::get('asset_stale_days'));
            echo '<table class="table table-sm"><tr><th>' . __s('Name') . '</th><th>' . __s('Entity') . '</th><th>' . __s('Organisation', 'mist') . '</th><th>' . __s('Active', 'mist') . '</th><th>' . __s('Last successful asset sync', 'mist') . '</th><th>' . __s('Last sync result', 'mist') . '</th></tr>';
            foreach ($rows as $row) {
                $last  = (string) ($row['last_sync_at'] ?? '');
                $stale = $last !== '' && strtotime($last) < time() - 86400 * $stale_days;
                $res   = (string) $row['last_sync_status'];
                echo '<tr><td><a href="' . htmlescape(Connection::getFormURLWithID((int) $row['id'])) . '">' . htmlescape((string) $row['name']) . '</a></td>';
                echo '<td>' . htmlescape(\Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id'])) . '</td>';
                echo '<td>' . htmlescape((string) $row['org_name'] !== '' ? (string) $row['org_name'] : __('not tested yet', 'mist')) . '</td>';
                echo '<td>' . ((int) $row['is_active'] === 1 ? __s('Yes') : __s('No')) . '</td>';
                echo '<td>' . htmlescape($last !== '' ? $last : __('never', 'mist')) . ($stale ? ' <span class="text-warning">' . __s('older than the sync interval; Mist may be unreachable, GLPI keeps the last known data', 'mist') . '</span>' : '') . '</td>';
                echo '<td>' . ($res !== '' && $res !== 'ok' ? '<span class="text-warning">' . htmlescape($res) . '</span>' : htmlescape($res)) . '</td></tr>';
            }
            echo '</table>';
        }
        if (Connection::canCreate()) {
            echo '<a class="btn btn-outline-primary mb-3" href="' . htmlescape(Connection::getFormURL()) . '"><i class="ti ti-plus me-1"></i>' . __s('Add connection', 'mist') . '</a>';
        }

        // Instance-wide settings.
        echo '<form method="post" action="' . htmlescape(\Html::getPrefixedUrl('/plugins/mist/front/config.php')) . '">';
        if ($from_suite) {
            echo \Html::hidden(self::FROM_SUITE_FIELD, ['value' => 1]);
        }

        echo '<h3>' . __s('GLPI asset category per Mist device type', 'mist') . '</h3>';
        echo '<div class="form-hint">' . __s('These settings apply to every connection and can be changed by a Super-Admin only.', 'mist') . '</div>';
        $offered = self::offeredItemtypes();
        foreach (ItemtypeMap::DEVICE_TYPES as $type) {
            $key = ItemtypeMap::configKey($type);
            echo '<div class="mb-2"><label class="form-label" for="' . $key . $sfx . '">' . htmlescape(ItemtypeMap::TYPE_NAMES[$type]) . '</label>';
            echo '<select class="form-select" id="' . $key . $sfx . '" name="' . $key . '"' . $disabled . '><option value="">' . __s('(do not import)', 'mist') . '</option>';
            foreach ($offered as $itemtype => $label) {
                echo '<option value="' . htmlescape($itemtype) . '"' . (Config::get($key) === $itemtype ? ' selected' : '') . '>' . htmlescape($label) . '</option>';
            }
            echo '</select>';
            $reasons = Config::get($key) !== '' ? Capabilities::missingReasons(Config::get($key), Capabilities::enabledCapacities(Config::get($key))) : [];
            foreach ($reasons as $field => $why) {
                echo '<div class="form-hint text-warning">' . htmlescape(FieldCatalog::labels()[$field] . ': ' . $why) . '</div>';
            }
            echo '</div>';
        }

        echo '<h3 class="mt-3">' . __s('Fields Mist may update on every sync', 'mist') . '</h3>';
        echo '<div class="form-hint">' . __s('New assets always get every field. A field a technician edits in GLPI is locked by GLPI and never overwritten.', 'mist') . '</div>';
        $enabled = Config::enabledFields();
        foreach (FieldCatalog::labels() as $field => $label) {
            $id = 'mist-field-' . $field . $sfx;
            echo '<div class="form-check"><input class="form-check-input" type="checkbox" name="update_fields[]" value="' . htmlescape($field) . '" id="' . $id . '"'
                . (in_array($field, $enabled, true) ? ' checked' : '') . $disabled . '><label class="form-check-label" for="' . $id . '">' . htmlescape($label) . '</label></div>';
        }

        echo '<h3 class="mt-3">' . __s('Schedule', 'mist') . '</h3>';
        echo '<div class="mb-2"><label class="form-label" for="asset_sync_days' . $sfx . '">' . __s('Asset sync every (days)', 'mist') . '</label>';
        echo '<input type="number" min="1" max="365" class="form-control" id="asset_sync_days' . $sfx . '" name="asset_sync_days" value="' . htmlescape(Config::get('asset_sync_days')) . '"' . $disabled . '></div>';
        if (\Session::haveRight(RightDefinition::CONFIG, UPDATE)) {
            echo \Html::submit(__('Schedule sync now', 'mist'), ['name' => 'schedule_now', 'class' => 'btn btn-outline-secondary mb-3']);
        }

        if ($canedit) {
            echo '<div class="mt-2">' . \Html::submit(_sx('button', 'Save'), ['name' => 'update']) . '</div>';
        }
        \Html::closeForm();
    }
}
