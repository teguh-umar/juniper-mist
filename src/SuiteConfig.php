<?php

namespace GlpiPlugin\Mist;

use GlpiPlugin\Mist\Assets\Capabilities;
use GlpiPlugin\Mist\Assets\FieldCatalog;
use GlpiPlugin\Mist\Assets\ItemtypeMap;
use GlpiPlugin\Mist\Sync\DbDeviceStore;
use GlpiPlugin\Mist\Sync\DbSiteStore;

/**
 * Juniper Mist section in the shared "PGN Suite" tab on Setup > General (hub §5). The same form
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
        $canedit  = \Session::haveRight(RightDefinition::CONFIG, UPDATE);
        $disabled = $canedit ? '' : ' disabled';
        $sfx      = $from_suite ? '-suite' : '';

        echo '<form method="post" action="' . htmlescape(\Html::getPrefixedUrl('/plugins/mist/front/config.php')) . '">';
        if ($from_suite) {
            echo \Html::hidden(self::FROM_SUITE_FIELD, ['value' => 1]);
        }

        // Status
        $counts = (new DbDeviceStore())->countsByState();
        $status = Config::get('last_sync_status');
        $last   = Config::get('last_sync_at');
        $stale  = $last !== '' && strtotime($last) < time() - 86400 * max(1, (int) Config::get('asset_stale_days'));
        echo '<div class="mb-3">';
        echo '<div>' . __s('Last successful asset sync', 'mist') . ': ' . htmlescape($last !== '' ? $last : __('never', 'mist')) . '</div>';
        if ($stale) {
            echo '<div class="alert alert-warning">' . __s('Asset data is older than the sync interval. Mist may be unreachable from this server; GLPI keeps showing the last known data.', 'mist') . '</div>';
        }
        if ($status !== '' && $status !== 'ok') {
            echo '<div class="alert alert-warning">' . __s('Last sync result', 'mist') . ': ' . htmlescape($status) . '</div>';
        }
        $labels = State::stateLabels();
        $parts = [];
        foreach (State::STATES as $s) {
            $parts[] = htmlescape($labels[$s]) . ' (' . (int) ($counts[$s] ?? 0) . ')';
        }
        echo '<div class="text-muted">' . implode(' · ', $parts) . '</div></div>';

        // Connection
        echo '<h3>' . __s('Connection', 'mist') . '</h3>';
        echo '<div class="mb-2"><label class="form-label" for="mist_host' . $sfx . '">' . __s('Mist API host (region)', 'mist') . '</label>';
        echo '<select class="form-select" id="mist_host' . $sfx . '" name="mist_host"' . $disabled . '>';
        foreach (Config::HOSTS as $h) {
            echo '<option value="' . htmlescape($h) . '"' . (Config::get('mist_host') === $h ? ' selected' : '') . '>' . htmlescape($h) . '</option>';
        }
        echo '</select></div>';
        $has = Config::get('api_token') !== '';
        echo '<div class="mb-2"><label class="form-label" for="api_token' . $sfx . '">' . __s('API token', 'mist') . '</label>';
        echo '<input type="password" autocomplete="new-password" class="form-control" id="api_token' . $sfx . '" name="api_token" value="" placeholder="' . htmlescape($has ? __('Stored - leave blank to keep', 'mist') : __('Not set', 'mist')) . '"' . $disabled . '>';
        if ($has) {
            echo '<div class="form-check mt-1"><input class="form-check-input" type="checkbox" name="api_token_clear" value="1" id="api_token_clear' . $sfx . '"' . $disabled . '><label class="form-check-label" for="api_token_clear' . $sfx . '">' . __s('Remove the stored token', 'mist') . '</label></div>';
        }
        echo '</div>';
        echo '<div class="mb-2">' . __s('Organisation', 'mist') . ': ' . htmlescape(Config::get('org_name') !== '' ? Config::get('org_name') : __('not tested yet', 'mist'))
            . ' · ' . __s('Token roles', 'mist') . ': ' . htmlescape(Config::get('token_roles')) . '</div>';
        // token_roles is stored as "org:read, orgsites:write" by Test connection.
        $privs = [];
        foreach (array_filter(array_map('trim', explode(',', Config::get('token_roles')))) as $pair) {
            $privs[] = ['role' => trim(explode(':', $pair, 2)[1] ?? '')];
        }
        $warn = self::tokenWarning($privs);
        if ($warn !== null) {
            echo '<div class="alert alert-warning">' . htmlescape($warn) . '</div>';
        }
        echo '<div class="form-hint mb-3">' . __s('An HTTP proxy, if needed, is set in Setup > General > System (GLPI proxy); this plugin uses it.', 'mist') . '</div>';
        if ($canedit) {
            echo \Html::submit(__('Test connection', 'mist'), ['name' => 'test_connection', 'class' => 'btn btn-outline-secondary mb-3']);
        }

        // Item types
        echo '<h3>' . __s('GLPI asset category per Mist device type', 'mist') . '</h3>';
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

        // Fields
        echo '<h3 class="mt-3">' . __s('Fields Mist may update on every sync', 'mist') . '</h3>';
        echo '<div class="form-hint">' . __s('New assets always get every field. A field a technician edits in GLPI is locked by GLPI and never overwritten.', 'mist') . '</div>';
        $enabled = Config::enabledFields();
        foreach (FieldCatalog::labels() as $field => $label) {
            $id = 'mist-field-' . $field . $sfx;
            echo '<div class="form-check"><input class="form-check-input" type="checkbox" name="update_fields[]" value="' . htmlescape($field) . '" id="' . $id . '"'
                . (in_array($field, $enabled, true) ? ' checked' : '') . $disabled . '><label class="form-check-label" for="' . $id . '">' . htmlescape($label) . '</label></div>';
        }

        // Schedule
        echo '<h3 class="mt-3">' . __s('Schedule', 'mist') . '</h3>';
        echo '<div class="mb-2"><label class="form-label" for="asset_sync_days' . $sfx . '">' . __s('Asset sync every (days)', 'mist') . '</label>';
        echo '<input type="number" min="1" max="365" class="form-control" id="asset_sync_days' . $sfx . '" name="asset_sync_days" value="' . htmlescape(Config::get('asset_sync_days')) . '"' . $disabled . '></div>';
        if ($canedit) {
            echo \Html::submit(__('Schedule sync now', 'mist'), ['name' => 'schedule_now', 'class' => 'btn btn-outline-secondary mb-3']);
        }

        // Site map
        echo '<h3 class="mt-3">' . __s('Mist site → GLPI entity and location', 'mist') . '</h3>';
        echo '<div class="form-hint">' . __s('A site without an entity is not imported. The site list fills after the first sync.', 'mist') . '</div>';
        $rows = (new DbSiteStore())->rows();
        if ($rows === []) {
            echo '<div class="text-muted">' . __s('No sites yet - save the token, Test connection, then Schedule sync now.', 'mist') . '</div>';
        } else {
            echo '<table class="table table-sm"><tr><th>' . __s('Mist site', 'mist') . '</th><th>' . __s('Entity') . '</th><th>' . __s('Location') . '</th></tr>';
            foreach ($rows as $row) {
                $k = (string) $row['site_key'];
                echo '<tr><td>' . htmlescape($row['name']) . ($row['is_missing'] ? ' <span class="text-warning">(' . __s('no longer in Mist', 'mist') . ')</span>' : '') . '</td><td>';
                \Entity::dropdown([
                    'name'                => 'sitemap[' . $k . '][entities_id]',
                    'value'               => (int) $row['entities_id'],
                    'display_emptychoice' => true,
                    'emptylabel'          => __('(not mapped)', 'mist'),
                    'condition'           => ['glpi_entities.id' => ['>', 0]],
                    'entity'              => -1,
                    'readonly'            => !$canedit,
                    'rand'                => 'e' . md5($k . $sfx),
                ]);
                echo '</td><td>';
                \Location::dropdown([
                    'name'     => 'sitemap[' . $k . '][locations_id]',
                    'value'    => (int) $row['locations_id'],
                    'entity'   => -1,
                    'readonly' => !$canedit,
                    'rand'     => 'l' . md5($k . $sfx),
                ]);
                echo '</td></tr>';
            }
            echo '</table>';
        }

        if ($canedit) {
            echo '<div class="mt-2">' . \Html::submit(_sx('button', 'Save'), ['name' => 'update']) . '</div>';
        }
        \Html::closeForm();
    }
}
