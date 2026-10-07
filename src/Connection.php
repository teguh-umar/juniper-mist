<?php

namespace GlpiPlugin\Mist;

use CommonDBTM;
use GLPIKey;
use Session;

/**
 * One Mist organisation connection, owned by one entity (spec D24). Rows are written by Setup
 * only; DeviceSync reads them. The form (showForm) is added in Task R5.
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

        foreach (['glpi_plugin_mist_devices', 'glpi_plugin_mist_sites'] as $table) {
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

    /** @return list<int> entities a site may be mapped to by this user: in scope, not root, accessible */
    public static function allowedTargets(int $entity): array
    {
        return array_values(array_filter(self::scope($entity), static fn (int $id): bool => $id > 0 && Session::haveAccessToEntity($id)));
    }
}
