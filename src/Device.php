<?php

namespace GlpiPlugin\Mist;

use CommonDBTM;
use Dropdown;
use Entity;
use GlpiPlugin\Mist\Assets\AssetPlanner;
use GlpiPlugin\Mist\Assets\FieldCatalog;
use GlpiPlugin\Mist\Assets\GlpiAssetGateway;
use GlpiPlugin\Mist\Assets\ItemtypeMap;
use GlpiPlugin\Mist\Matching\DbAssetLookup;
use Html;
use Session;

/**
 * One Juniper Mist device and its GLPI asset. Rows come from DeviceSync only; users may pin,
 * unpin, apply Mist values (adoption) or retry.
 */
class Device extends CommonDBTM
{
    public static $rightname = RightDefinition::MONITORING;

    public static function getTypeName($nb = 0)
    {
        return _n('Mist device', 'Mist devices', $nb, 'mist');
    }

    public static function getIcon()
    {
        return 'ti ti-wifi';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(): bool
    {
        return false;
    }

    public static function canPurge(): bool
    {
        return false;
    }

    /** Actions on a device are Setup-level (spec §9): plugin_mist_config UPDATE, not the READ-only monitoring right. */
    public static function canUpdate(): bool
    {
        return Session::haveRight(RightDefinition::CONFIG, UPDATE);
    }

    /** @param string[] $allowed */
    public static function validatePin(string $itemtype, int $items_id, array $allowed): ?string
    {
        if (!in_array($itemtype, $allowed, true)) {
            return __('This asset type is not mapped in Juniper Mist setup', 'mist');
        }
        if ($items_id <= 0) {
            return __('Choose an asset', 'mist');
        }
        return null;
    }

    /** @param array<string, array{glpi: string, mist: string}> $diff @return array<string, string> */
    public static function mistValuesToWrite(array $diff): array
    {
        $out = [];
        foreach (FieldCatalog::KEYS as $key) {
            if (isset($diff[$key]['mist']) && $diff[$key]['mist'] !== '') {
                $out[$key] = (string) $diff[$key]['mist'];
            }
        }
        return $out;
    }

    /** @param array<string, array{glpi: string, mist: string}> $diff */
    public static function diffRows(array $diff): array
    {
        $labels = FieldCatalog::labels() + ['entity' => __('Entity')];
        $rows = [];
        foreach ($diff as $key => $d) {
            $rows[] = ['key' => (string) $key, 'label' => $labels[$key] ?? (string) $key, 'glpi' => (string) ($d['glpi'] ?? ''), 'mist' => (string) ($d['mist'] ?? '')];
        }
        return $rows;
    }

    /** @return list<string> */
    public static function mappedItemtypes(): array
    {
        return array_values(array_unique(array_filter(array_map([Config::class, 'itemtypeFor'], ItemtypeMap::DEVICE_TYPES))));
    }

    public function pin(int $id, string $itemtype, int $items_id): ?string
    {
        if (!$this->can($id, UPDATE)) {
            return __('You cannot change this device', 'mist');
        }
        $error = self::validatePin($itemtype, $items_id, self::mappedItemtypes());
        if ($error !== null) {
            return $error;
        }
        if ((new DbAssetLookup([$itemtype]))->linkState($itemtype, $items_id) !== 'live') {
            return __('That asset does not exist or is in the trash', 'mist');
        }
        $error = $this->assetGuard($itemtype, $items_id, true);
        if ($error !== null) {
            return $error;
        }
        // Changing the target locks the row itself (hub §4): no separate "manual" tick to forget.
        $this->update([
            'id'            => $id,
            'itemtype'      => $itemtype,
            'items_id'      => $items_id,
            'is_manual'    => 1,
            'match_source'  => State::S_MANUAL,
            'match_state'   => State::LINKED,
            'review_reason' => '',
            'is_adopted'    => 0,
            'adoption_diff' => '[]',
        ]);
        Cron::scheduleNow();
        return null;
    }

    public function unpin(int $id): ?string
    {
        if (!$this->can($id, UPDATE)) {
            return __('You cannot change this device', 'mist');
        }
        $this->update([
            'id'           => $id,
            'itemtype'     => '',
            'items_id'     => 0,
            'is_manual'    => 0,
            'match_source' => '',
            'match_state'  => State::PENDING,
        ]);
        Cron::scheduleNow();
        return null;
    }

    /** "Use Mist values": unlock the adopted fields, write Mist's values, clear the diff. */
    public function applyMistValues(int $id): ?string
    {
        if (!$this->can($id, UPDATE)) {
            return __('You cannot change this device', 'mist');
        }
        if ((int) $this->fields['items_id'] <= 0) {
            return __('This device is not linked to an asset', 'mist');
        }
        $error = $this->assetGuard((string) $this->fields['itemtype'], (int) $this->fields['items_id'], false);
        if ($error !== null) {
            return $error;
        }
        $diff  = json_decode((string) $this->fields['adoption_diff'], true) ?: [];
        $write = self::mistValuesToWrite($diff);
        if ($write === []) {
            return __('Nothing to apply', 'mist');
        }
        $gw = new GlpiAssetGateway((int) Config::get('autoupdatesystems_id'));
        try {
            $gw->unlock($this->fields['itemtype'], (int) $this->fields['items_id'], array_values(array_intersect(array_keys($write), AssetPlanner::LOCKABLE)));
            $gw->update($this->fields['itemtype'], (int) $this->fields['items_id'], $write, false);
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
        $this->update(['id' => $id, 'adoption_diff' => '[]']);
        return null;
    }

    public function retry(int $id): ?string
    {
        if (!$this->can($id, UPDATE)) {
            return __('You cannot change this device', 'mist');
        }
        $this->update(['id' => $id, 'match_state' => State::PENDING, 'last_error' => '']);
        Cron::scheduleNow();
        return null;
    }

    /**
     * The user must be allowed to change the asset (core checks its entity). Pinning also needs
     * the asset to be visible from this row's entity (suite rule 9); an already-linked asset
     * (apply Mist values) was matched by the sync and is only rights-checked.
     */
    private function assetGuard(string $itemtype, int $items_id, bool $require_linkable): ?string
    {
        $asset = getItemForItemtype($itemtype);
        if (!$asset instanceof CommonDBTM || !$asset->can($items_id, UPDATE)) {
            return __('You cannot change that asset', 'mist');
        }
        if ($require_linkable) {
            $row_entity = (int) $this->fields['entities_id'];
            if (!EntityScope::assetLinkable($row_entity, (int) $asset->fields['entities_id'], !empty($asset->fields['is_recursive']), array_values(array_map('intval', getAncestorsOf('glpi_entities', $row_entity))))) {
                return __('That asset is not visible from the entity of this device', 'mist');
            }
        }
        return null;
    }
    public function rawSearchOptions()
    {
        $t = self::getTable();
        $o = static fn (int $id, string $field, string $name, string $type, array $extra = []) => ['id' => $id, 'table' => $t, 'field' => $field, 'name' => $name, 'datatype' => $type, 'massiveaction' => false] + $extra;
        return [
            ['id' => 'common', 'name' => self::getTypeName(2)],
            $o(1, 'name', __('Name'), 'itemlink'),
            $o(2, 'id', __('ID'), 'number'),
            $o(3, 'device_type', __('Type'), 'specific', ['searchtype' => ['equals', 'notequals']]),
            $o(4, 'model', __('Model'), 'string'),
            $o(5, 'serial', __('Serial number'), 'string'),
            $o(6, 'mac', __('MAC'), 'string'),
            $o(7, 'site_key', __('Mist site', 'mist'), 'specific', ['additionalfields' => ['plugin_mist_connections_id'], 'nosearch' => true]),
            $o(8, 'status', __('Status'), 'string'),
            $o(9, 'firmware', __('Firmware', 'mist'), 'string'),
            $o(10, 'ip_address', __('IP address'), 'string'),
            $o(11, 'items_id', __('GLPI asset', 'mist'), 'specific', ['additionalfields' => ['itemtype'], 'nosearch' => true]),
            $o(12, 'match_state', __('State'), 'specific', ['searchtype' => ['equals', 'notequals']]),
            $o(13, 'review_reason', __('Review reason', 'mist'), 'specific', ['searchtype' => ['equals', 'notequals']]),
            $o(14, 'is_missing', __('Missing from Mist', 'mist'), 'bool'),
            $o(15, 'mist_last_seen', __('Last seen by Mist', 'mist'), 'datetime'),
            $o(16, 'last_sync', __('Last sync', 'mist'), 'datetime'),
            $o(17, 'signals', __('Differences with GLPI', 'mist'), 'specific', ['nosearch' => true]),
            $o(18, 'is_adopted', __('Adopted existing asset', 'mist'), 'bool'),
            $o(19, 'is_manual', __('Pinned manually', 'mist'), 'bool'),
            $o(20, 'last_error', __('Last error', 'mist'), 'text'),
            ['id' => 80, 'table' => 'glpi_entities', 'field' => 'completename', 'name' => Entity::getTypeName(1), 'datatype' => 'dropdown', 'massiveaction' => false],
        ];
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        $v = (string) ($values[$field] ?? '');
        return match ($field) {
            'device_type'   => htmlescape(ItemtypeMap::TYPE_NAMES[$v] ?? $v),
            'match_state'   => htmlescape(State::stateLabels()[$v] ?? $v),
            'review_reason' => htmlescape(State::reasonLabels()[$v] ?? $v),
            'items_id'      => self::assetLink((string) ($values['itemtype'] ?? ''), (int) $v),
            'site_key'      => htmlescape(self::siteName($v, (int) ($values['plugin_mist_connections_id'] ?? 0))),
            'signals'       => in_array($v, ['', '[]', '{}'], true) ? '' : __s('Yes'),
            default         => parent::getSpecificValueToDisplay($field, $values, $options),
        };
    }

    public static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        $choices = match ($field) {
            'match_state'   => State::stateLabels(),
            'review_reason' => State::reasonLabels(),
            'device_type'   => ItemtypeMap::TYPE_NAMES,
            default         => null,
        };
        if ($choices !== null) {
            $options['display'] = false;
            $options['value']   = $values[$field];
            return Dropdown::showFromArray($name, $choices, $options);
        }
        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }

    private static function siteName(string $site_key, int $connection_id): string
    {
        global $DB;

        if ($site_key === '') {
            return '';
        }
        $row = $DB->request(['SELECT' => ['name'], 'FROM' => 'glpi_plugin_mist_sites', 'WHERE' => ['plugin_mist_connections_id' => $connection_id, 'site_key' => $site_key], 'LIMIT' => 1])->current();
        return $row !== null ? (string) $row['name'] : $site_key;
    }

    private static function assetLink(string $itemtype, int $items_id): string
    {
        if ($itemtype === '' || $items_id <= 0) {
            return '-';
        }
        $asset = getItemForItemtype($itemtype);
        if (!$asset instanceof CommonDBTM) {
            return htmlescape($itemtype . ' #' . $items_id);
        }
        // Rule 15: no live asset data and no link for a user who cannot open the asset.
        if (!$asset->can($items_id, READ)) {
            return htmlescape($asset::getTypeName(1) . ' #' . $items_id);
        }
        return $asset->getLink();
    }

    public function showForm($ID, array $options = [])
    {
        if (!$this->can((int) $ID, READ)) {
            return false;
        }
        $f = $this->fields;
        $cid        = (int) $f['plugin_mist_connections_id'];
        $connection = new Connection();
        $conn       = $connection->can($cid, READ) ? $connection->fields : null; // a parent-owned connection stays hidden (rules 5, 17)
        $portal = $conn === null ? '' : 'https://' . str_replace('api.', 'manage.', (string) $conn['mist_host']) . '/admin/?org_id=' . rawurlencode((string) ($conn['org_key'] ?? ''));
        $rows = [
            __('Name')                         => htmlescape($f['name']),
            __('Connection', 'mist')           => htmlescape((string) ($conn['name'] ?? '')),
            __('Entity')                       => htmlescape(Dropdown::getDropdownName('glpi_entities', (int) $f['entities_id'])),
            __('Type')                         => htmlescape(ItemtypeMap::TYPE_NAMES[$f['device_type']] ?? $f['device_type']),
            __('Model')                        => htmlescape($f['model']),
            __('Serial number')                => htmlescape($f['serial']),
            __('MAC')                          => htmlescape($f['mac']),
            __('Mist site', 'mist')            => htmlescape(self::siteName((string) $f['site_key'], (int) $f['plugin_mist_connections_id'])),
            __('Status')                       => htmlescape($f['status']),
            __('IP address')                   => htmlescape($f['ip_address']),
            __('Firmware', 'mist')             => htmlescape($f['firmware']),
            __('Last seen by Mist', 'mist')    => htmlescape((string) $f['mist_last_seen']),
            __('Notes in Mist', 'mist')        => htmlescape((string) $f['notes']),
            __('State')                        => htmlescape(State::stateLabels()[$f['match_state']] ?? $f['match_state']),
            __('Review reason', 'mist')        => htmlescape(State::reasonLabels()[$f['review_reason']] ?? $f['review_reason']),
            __('GLPI asset', 'mist')           => self::assetLink((string) $f['itemtype'], (int) $f['items_id']),
            __('Pinned manually', 'mist')      => $f['is_manual'] ? __s('Yes') : __s('No'),
            __('Missing from Mist', 'mist')    => $f['is_missing'] ? htmlescape(sprintf(__('Yes, since %s', 'mist'), $f['missing_since'])) : __s('No'),
            __('Last sync', 'mist')            => htmlescape((string) $f['last_sync']),
            __('Last error', 'mist')           => htmlescape((string) $f['last_error']),
        ];
        if ($conn === null) {
            unset($rows[__('Connection', 'mist')]);
        }
        echo "<div class='card'><div class='card-body'>";
        if ($portal !== '') {
            echo "<a class='btn btn-sm btn-outline-secondary mb-2' target='_blank' rel='noopener' href='" . htmlescape($portal) . "'><i class='ti ti-external-link me-1'></i>" . __s('Open the Mist portal', 'mist') . '</a>';
        }
        echo "<table class='table table-sm'>";
        foreach ($rows as $label => $value) {
            echo '<tr><th class="w-25">' . htmlescape($label) . '</th><td>' . $value . '</td></tr>';
        }
        echo '</table>';

        foreach ([
            'adoption_diff' => __('Kept GLPI values (asset existed before Mist; fields locked)', 'mist'),
            'signals'       => __('Differences with GLPI (not written)', 'mist'),
        ] as $col => $title) {
            $diff = json_decode((string) $f[$col], true) ?: [];
            if ($diff === []) {
                continue;
            }
            echo '<h4 class="mt-3">' . htmlescape($title) . '</h4><table class="table table-sm"><tr><th>' . __s('Field') . '</th><th>GLPI</th><th>Mist</th></tr>';
            foreach (self::diffRows($diff) as $r) {
                echo '<tr><td>' . htmlescape($r['label']) . '</td><td>' . htmlescape($r['glpi']) . '</td><td>' . htmlescape($r['mist']) . '</td></tr>';
            }
            echo '</table>';
        }

        if ($this->can((int) $ID, UPDATE)) {
            echo "<form method='post' action='" . htmlescape(self::getFormURL()) . "' class='d-flex flex-wrap align-items-center gap-2 mt-3'>";
            echo Html::hidden('id', ['value' => (int) $ID]);
            Dropdown::showSelectItemFromItemtypes([
                'itemtypes'        => self::mappedItemtypes(),
                'itemtype_name'    => 'itemtype',
                'items_id_name'    => 'items_id',
                'entity_restrict'  => (int) $f['entities_id'],
                'default_itemtype' => $f['itemtype'] !== '' ? $f['itemtype'] : 0,
            ]);
            echo Html::submit(__('Pin to this asset', 'mist'), ['name' => 'pin', 'class' => 'btn btn-primary']);
            if ($f['is_manual']) {
                echo Html::submit(__('Remove manual pin', 'mist'), ['name' => 'unpin', 'class' => 'btn btn-outline-secondary']);
            }
            if (!in_array((string) $f['adoption_diff'], ['', '[]'], true)) {
                echo Html::submit(__('Use Mist values', 'mist'), ['name' => 'apply_mist', 'class' => 'btn btn-outline-primary']);
            }
            echo Html::submit(__('Retry at next sync', 'mist'), ['name' => 'retry', 'class' => 'btn btn-outline-secondary']);
            Html::closeForm();
        }
        echo '</div></div>';
        return true;
    }
}
