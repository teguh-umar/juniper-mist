<?php

namespace GlpiPlugin\Mist;

use CommonDBTM;
use GLPIKey;
use GlpiPlugin\Mist\Sync\DbDeviceStore;
use GlpiPlugin\Mist\Sync\DbSiteStore;
use Html;
use Session;

/**
 * One Mist organisation connection, owned by one entity (spec D24). Rows are written by Setup
 * only (showForm + front/connection.form.php); DeviceSync reads them.
 */
class Connection extends CommonDBTM
{
    public static $rightname = RightDefinition::CONFIG;

    public static function getTypeName($nb = 0)
    {
        return _n('Mist connection', 'Mist connections', $nb, 'mist');
    }

    public static function getIcon()
    {
        return 'ti ti-plug-connected';
    }

    public function rawSearchOptions()
    {
        $t = self::getTable();
        $o = static fn (int $id, string $field, string $name, string $type, array $extra = []) => ['id' => $id, 'table' => $t, 'field' => $field, 'name' => $name, 'datatype' => $type, 'massiveaction' => false] + $extra;
        return [
            ['id' => 'common', 'name' => self::getTypeName(2)],
            $o(1, 'name', __('Name'), 'itemlink'),
            $o(2, 'mist_host', __('Mist API host (region)', 'mist'), 'string'),
            $o(3, 'org_name', __('Organisation', 'mist'), 'string'),
            $o(4, 'is_active', __('Active (included in the sync)', 'mist'), 'bool'),
            $o(5, 'last_sync_at', __('Last successful asset sync', 'mist'), 'datetime'),
            $o(6, 'last_sync_status', __('Last sync result', 'mist'), 'string'),
            ['id' => 80, 'table' => 'glpi_entities', 'field' => 'completename', 'name' => \Entity::getTypeName(1), 'datatype' => 'dropdown', 'massiveaction' => false],
        ];
    }

    public static function canView(): bool
    {
        return Session::haveRight(RightDefinition::CONFIG, READ);
    }

    public static function canCreate(): bool
    {
        return Session::haveRight(RightDefinition::CONFIG, UPDATE);
    }

    public static function canUpdate(): bool
    {
        return Session::haveRight(RightDefinition::CONFIG, UPDATE);
    }

    public static function canPurge(): bool
    {
        return Session::haveRight(RightDefinition::CONFIG, UPDATE);
    }

    public function prepareInputForAdd($input)
    {
        return $this->prepare($input, null);
    }

    public function prepareInputForUpdate($input)
    {
        return $this->prepare($input, $this->fields);
    }

    /** @param array<string, mixed>|null $stored */
    private function prepare(array $input, ?array $stored)
    {
        $r = ConnectionInput::sanitize(
            $input,
            $stored,
            static fn (int $entity): bool => Session::haveAccessToEntity($entity),
            static fn (string $token): string => (new GLPIKey())->encrypt($token),
            Config::HOSTS
        );
        if ($r['errors'] !== []) {
            foreach ($r['errors'] as $error) {
                Session::addMessageAfterRedirect(htmlescape($error), false, ERROR);
            }
            return false;
        }
        // Status columns are written only by DbConnectionStore::saveStatus(), never by a form post.
        $managed = ['name', 'entities_id', 'mist_host', 'api_token', 'api_token_clear', 'is_active', 'org_key', 'org_name', 'token_roles', 'last_sync_at', 'last_sync_status', 'last_sync_counts'];
        return $r['values'] + array_diff_key($input, array_flip($managed));
    }

    /** Purging a connection drops its cached sites and devices; GLPI assets are never touched. */
    public function cleanDBonPurge()
    {
        global $DB;

        foreach (['glpi_plugin_mist_devices', 'glpi_plugin_mist_sites', 'glpi_plugin_mist_licenses', 'glpi_plugin_mist_license_usage'] as $table) {
            $DB->delete($table, ['plugin_mist_connections_id' => $this->getID()]);
        }
    }

    /** The only place a stored token is decrypted. */
    public static function token(array $row): string
    {
        $raw = (string) ($row['api_token'] ?? '');
        return $raw === '' ? '' : (string) ((new GLPIKey())->decrypt($raw) ?? '');
    }

    /** @return list<int> the connection's entity and everything below it */
    public static function scope(int $entity): array
    {
        return array_values(array_map('intval', getSonsOf('glpi_entities', $entity)));
    }

    /** @return list<int> entities a site may be mapped to by this user: in the connection's scope (root only when the connection is owned by root), accessible */
    public static function allowedTargets(int $entity): array
    {
        return array_values(array_filter(self::scope($entity), static fn (int $id): bool => Session::haveAccessToEntity($id)));
    }

    public function showForm($ID, array $options = [])
    {
        $ID = (int) $ID;
        if ($ID > 0) {
            if (!$this->can($ID, READ)) {
                return false;
            }
            $f = $this->fields;
        } else {
            if (!static::canCreate()) {
                return false;
            }
            $f = ['id' => 0, 'name' => '', 'entities_id' => (int) Session::getActiveEntity(), 'mist_host' => 'api.ac2.mist.com', 'api_token' => '', 'org_key' => '', 'org_name' => '', 'token_roles' => '', 'is_active' => 1, 'last_sync_at' => null, 'last_sync_status' => '', 'last_sync_counts' => ''];
        }
        $canedit = $ID > 0 ? $this->can($ID, UPDATE) : true;
        $dis     = $canedit ? '' : ' disabled';
        $has     = (string) $f['api_token'] !== '';

        echo "<div class='card'><div class='card-body'>";
        echo '<form method="post" action="' . htmlescape(Html::getPrefixedUrl('/plugins/mist/front/connection.form.php')) . '">';
        echo Html::hidden('id', ['value' => $ID]);

        echo '<div class="mb-2"><label class="form-label" for="mist-conn-name">' . __s('Name') . '</label>';
        echo '<input type="text" class="form-control" id="mist-conn-name" name="name" value="' . htmlescape((string) $f['name']) . '"' . $dis . '></div>';

        echo '<div class="mb-2"><label class="form-label">' . __s('Owner entity', 'mist') . '</label>';
        \Entity::dropdown([
            'name'   => 'entities_id',
            'value'  => (int) $f['entities_id'],
            'entity' => -1,
            'readonly' => !$canedit,
            'rand'   => 'mistconn',
        ]);
        echo '<div class="form-hint">' . __s('Devices of sites that are not mapped belong to this entity, and sites can only be mapped to it or the entities below it. When you change it, the device rows of this connection are stamped again at the next sync; GLPI assets stay where they are.', 'mist') . '</div></div>';

        echo '<div class="mb-2"><label class="form-label" for="mist-conn-host">' . __s('Mist API host (region)', 'mist') . '</label>';
        echo '<select class="form-select" id="mist-conn-host" name="mist_host"' . $dis . '>';
        foreach (Config::HOSTS as $h) {
            echo '<option value="' . htmlescape($h) . '"' . ((string) $f['mist_host'] === $h ? ' selected' : '') . '>' . htmlescape($h) . '</option>';
        }
        echo '</select></div>';

        echo '<div class="mb-2"><label class="form-label" for="mist-conn-token">' . __s('API token', 'mist') . '</label>';
        echo '<input type="password" autocomplete="new-password" class="form-control" id="mist-conn-token" name="api_token" value="" placeholder="' . htmlescape($has ? __('Stored - leave blank to keep', 'mist') : __('Not set', 'mist')) . '"' . $dis . '>';
        if ($has) {
            echo '<div class="form-check mt-1"><input class="form-check-input" type="checkbox" name="api_token_clear" value="1" id="mist-conn-token-clear"' . $dis . '><label class="form-check-label" for="mist-conn-token-clear">' . __s('Remove the stored token', 'mist') . '</label></div>';
        }
        echo '</div>';

        echo '<div class="form-check mb-2"><input type="hidden" name="is_active" value="0"><input class="form-check-input" type="checkbox" name="is_active" value="1" id="mist-conn-active"' . ((int) $f['is_active'] === 1 ? ' checked' : '') . $dis . '><label class="form-check-label" for="mist-conn-active">' . __s('Active (included in the sync)', 'mist') . '</label></div>';

        if ($ID > 0) {
            echo '<div class="mb-2">' . __s('Organisation', 'mist') . ': ' . htmlescape((string) $f['org_name'] !== '' ? (string) $f['org_name'] : __('not tested yet', 'mist'))
                . ' · ' . __s('Token roles', 'mist') . ': ' . htmlescape((string) $f['token_roles']) . '</div>';
            $privs = [];
            foreach (array_filter(array_map('trim', explode(',', (string) $f['token_roles']))) as $pair) {
                $privs[] = ['role' => trim(explode(':', $pair, 2)[1] ?? '')];
            }
            $warn = SuiteConfig::tokenWarning($privs);
            if ($warn !== null) {
                echo '<div class="alert alert-warning">' . htmlescape($warn) . '</div>';
            }
            $last = (string) ($f['last_sync_at'] ?? '');
            echo '<div class="mb-2">' . __s('Last successful asset sync', 'mist') . ': ' . htmlescape($last !== '' ? $last : __('never', 'mist')) . '</div>';
            if ((string) $f['last_sync_status'] !== '' && (string) $f['last_sync_status'] !== 'ok') {
                echo '<div class="alert alert-warning">' . __s('Last sync result', 'mist') . ': ' . htmlescape((string) $f['last_sync_status']) . '</div>';
            }
            $labels = State::stateLabels();
            $parts  = [];
            foreach ((new DbDeviceStore($ID))->countsByState() + array_fill_keys(State::STATES, 0) as $state => $n) {
                if (isset($labels[$state])) {
                    $parts[] = htmlescape($labels[$state]) . ' (' . (int) $n . ')';
                }
            }
            echo '<div class="text-muted mb-2">' . implode(' · ', $parts) . '</div>';
            $cleanup = (new DbDeviceStore($ID))->needsCleanup();
            if ($cleanup !== []) {
                echo '<div class="alert alert-warning">';
                echo '<strong>' . htmlescape(sprintf(__('Needs cleanup: %d device(s) still have an old asset after a type move', 'mist'), count($cleanup))) . '</strong>';
                echo '<ul class="mb-0">';
                foreach ($cleanup as $c) {
                    $old   = getItemForItemtype($c['prior_itemtype']);
                    $label = $old instanceof CommonDBTM && $old->can($c['prior_items_id'], READ) ? $old->getLink() : htmlescape($c['prior_itemtype'] . ' #' . $c['prior_items_id']);
                    echo '<li>' . htmlescape($c['name']) . ' - ' . $label . '</li>';
                }
                echo '</ul></div>';
            }
        }
        echo '<div class="form-hint mb-3">' . __s('An HTTP proxy, if needed, is set in Setup > General > System (GLPI proxy); this plugin uses it.', 'mist') . '</div>';

        if ($canedit) {
            if ($ID > 0) {
                echo Html::submit(_sx('button', 'Save'), ['name' => 'update', 'class' => 'btn btn-primary me-2']);
                echo Html::submit(__('Test connection', 'mist'), ['name' => 'test_connection', 'class' => 'btn btn-outline-secondary me-2']);
                echo Html::submit(__('Schedule sync now', 'mist'), ['name' => 'schedule_now', 'class' => 'btn btn-outline-secondary me-2']);
                if (static::canPurge()) {
                    echo Html::submit(_sx('button', 'Delete permanently'), ['name' => 'purge', 'class' => 'btn btn-outline-danger', 'confirm' => __('Delete this connection and its cached sites and devices? GLPI assets are not touched.', 'mist')]);
                }
            } else {
                echo Html::submit(_sx('button', 'Add'), ['name' => 'add', 'class' => 'btn btn-primary']);
            }
        }
        Html::closeForm();

        if ($ID > 0) {
            $this->showTabs($ID, $f, $canedit);
        }
        echo '</div></div>';
        return true;
    }

    /**
     * The site map and the licences as two tabs under the connection form. The site map is the active
     * one: its entity/location dropdowns must render while visible, and saving the map reloads the page.
     *
     * @param array<string, mixed> $f the connection row
     */
    private function showTabs(int $id, array $f, bool $canedit): void
    {
        echo '<ul class="nav nav-tabs mt-4" role="tablist">';
        echo '<li class="nav-item" role="presentation"><button type="button" class="nav-link active" id="mist-tab-sites" data-bs-toggle="tab" data-bs-target="#mist-pane-sites" role="tab" aria-controls="mist-pane-sites" aria-selected="true">'
            . __s('Mist site → GLPI entity and location', 'mist') . '</button></li>';
        echo '<li class="nav-item" role="presentation"><button type="button" class="nav-link" id="mist-tab-licences" data-bs-toggle="tab" data-bs-target="#mist-pane-licences" role="tab" aria-controls="mist-pane-licences" aria-selected="false">'
            . __s('Licences', 'mist') . '</button></li>';
        echo '</ul><div class="tab-content pt-3">';
        echo '<div class="tab-pane fade show active" id="mist-pane-sites" role="tabpanel" aria-labelledby="mist-tab-sites">';
        $this->showSiteMap($id, (int) $f['entities_id'], $canedit);
        echo '</div><div class="tab-pane fade" id="mist-pane-licences" role="tabpanel" aria-labelledby="mist-tab-licences">';
        LicensePanel::render($id, $f);
        echo '</div></div>';
    }

    private function showSiteMap(int $id, int $owner_entity, bool $canedit): void
    {
        $allowed = self::allowedTargets($owner_entity);
        echo '<div class="form-hint">' . __s('A site without an entity is not imported. The site list fills after the first sync.', 'mist') . '</div>';
        $rows = (new DbSiteStore($id))->rows();
        if ($rows === []) {
            echo '<div class="text-muted">' . __s('No sites yet - save the token, Test connection, then Schedule sync now.', 'mist') . '</div>';
            return;
        }
        echo '<form method="post" action="' . htmlescape(Html::getPrefixedUrl('/plugins/mist/front/connection.form.php')) . '">';
        echo Html::hidden('id', ['value' => $id]);
        echo '<table class="table table-sm"><tr><th>' . __s('Mist site', 'mist') . '</th><th>' . __s('Entity') . '</th><th>' . __s('Location') . '</th></tr>';
        foreach ($rows as $row) {
            $k      = (string) $row['site_key'];
            $stored = (int) $row['entities_id'];
            $mapped = (bool) $row['is_mapped'];
            echo '<tr><td>' . htmlescape($row['name']) . ($row['is_missing'] ? ' <span class="text-warning">(' . __s('no longer in Mist', 'mist') . ')</span>' : '') . '</td><td>';
            if ($mapped && !in_array($stored, $allowed, true)) {
                // Mapped by someone with wider access: show it read-only and post nothing for it;
                // saveMapping only updates posted keys, so the stored mapping stays as it is.
                echo htmlescape(\Dropdown::getDropdownName('glpi_entities', $stored)) . ' <span class="text-muted">(' . __s('not editable by you', 'mist') . ')</span>';
                echo '</td><td>' . htmlescape((string) \Dropdown::getDropdownName('glpi_locations', (int) $row['locations_id'])) . '</td></tr>';
                continue;
            }
            if (!$mapped) {
                echo '<div class="small text-warning mb-1">' . __s('Not mapped - devices at this site are not imported until you choose an entity', 'mist') . '</div>';
            }
            \Entity::dropdown([
                'name'                => 'sitemap[' . $k . '][entities_id]',
                'value'               => $mapped ? $stored : SiteMap::NOT_MAPPED,
                'display_emptychoice' => false,
                'toadd'               => [SiteMap::NOT_MAPPED => __('(not mapped)', 'mist')],
                'condition' => ['glpi_entities.id' => $allowed !== [] ? $allowed : [-1]],
                'entity'              => -1,
                'readonly'            => !$canedit,
                'rand'                => 'e' . md5($k),
            ]);
            echo '</td><td>';
            \Location::dropdown([
                'name'     => 'sitemap[' . $k . '][locations_id]',
                'value'    => (int) $row['locations_id'],
                // Only the entities this user may map to (and, core adds them, recursive locations of their ancestors).
                'entity'   => $allowed !== [] ? $allowed : [-1],
                'entity_sons' => false,
                'readonly' => !$canedit,
                'rand'     => 'l' . md5($k),
            ]);
            echo '</td></tr>';
        }
        echo '</table>';
        if ($canedit) {
            echo Html::submit(__('Save site map', 'mist'), ['name' => 'save_sitemap', 'class' => 'btn btn-primary']);
        }
        Html::closeForm();
    }
}
