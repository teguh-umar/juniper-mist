<?php

namespace GlpiPlugin\Mist\Assets;

use GlpiPlugin\Mist\Mist\Parsers;

/**
 * GLPI adapter. Every write passes is_dynamic=1, so core skips human-locked fields
 * (CommonDBTM.php:1843-1866) and locks what a human edits later (:1877-1892).
 * Never writes states/users/groups/contacts/otherserial/comment; never deletes assets.
 */
final class GlpiAssetGateway implements AssetGateway
{
    public const PORT_NAME = 'Mist management';
    public const MANUFACTURER = 'Juniper Networks';

    /** @var array<string, int> "Class|name" => id */
    private array $dropdown_cache = [];

    public function __construct(private int $mist_aus_id)
    {
    }

    /** Designation of Mist's DeviceFirmware row. ONE rule with isMistFirmware(): never bare "Juniper". */
    public static function firmwareDesignation(string $model): string
    {
        return 'Juniper ' . ($model !== '' ? $model : 'device');
    }

    /** Is this DeviceFirmware row the one Mist writes (see firmwareDesignation())? */
    public static function isMistFirmware(string $designation): bool
    {
        return str_starts_with($designation, 'Juniper ');
    }

    public function current(string $itemtype, int $items_id): array
    {
        $item = $this->load($itemtype, $items_id);
        $values = [
            'name'     => (string) ($item->fields['name'] ?? ''),
            'model'    => $this->dropdownName($item->getModelClass(), (int) ($item->fields[(string) $item->getModelForeignKeyField()] ?? 0)),
            'type'     => $this->dropdownName($item->getTypeClass(), (int) ($item->fields[(string) $item->getTypeForeignKeyField()] ?? 0)),
            'network'  => $this->currentNetwork($itemtype, $items_id),
            'firmware' => $this->currentFirmware($itemtype, $items_id),
            'location' => (int) ($item->fields['locations_id'] ?? 0) > 0 ? (string) $item->fields['locations_id'] : '',
            // Not a catalog key (AssetPlanner iterates FieldCatalog::KEYS only): DeviceSync reads it for the entity signal.
            '_entities_id' => (string) (int) ($item->fields['entities_id'] ?? 0),
        ];
        $locked = [];
        // Core cleanLockeds() queries by $this->getType() (CommonDBTM.php:1848), so lock by the item's type.
        $names  = (new \Lockedfield())->getLockedNames($item->getType(), $items_id);
        foreach ($this->fieldMap($item) as $key => $field) {
            if (in_array($field, $names, true)) {
                $locked[] = $key;
            }
        }
        return ['values' => $values, 'locked' => $locked];
    }

    public function create(string $itemtype, array $base, array $write): int
    {
        $item  = $this->blank($itemtype);
        $input = [
            'entities_id'          => $base['entities_id'],
            'locations_id'         => $base['locations_id'],
            'serial'               => $base['serial'],
            'manufacturers_id'     => $this->dropdownId(\Manufacturer::class, self::MANUFACTURER),
            'is_dynamic'           => 1,
            'autoupdatesystems_id' => $this->mist_aus_id,
        ] + $this->mainFields($item, $write);
        $id = (int) $item->add($input);
        if ($id <= 0) {
            throw new AssetWriteException("GLPI refused to create {$itemtype} for serial {$base['serial']}");
        }
        $this->writeRelations($itemtype, $id, (int) $base['entities_id'], $write, $base['model']);
        return $id;
    }

    public function update(string $itemtype, int $items_id, array $write, bool $take_ownership): void
    {
        $item  = $this->load($itemtype, $items_id);
        $input = ['id' => $items_id, 'is_dynamic' => 1] + $this->mainFields($item, $write);
        if ($take_ownership) {
            $input['autoupdatesystems_id'] = $this->mist_aus_id;
        }
        if (count($input) > 2 && !$item->update($input)) {
            throw new AssetWriteException("GLPI refused to update {$itemtype} #{$items_id}");
        }
        $model = $write['model'] ?? '';
        if (isset($write['firmware']) && !isset($write['model'])) {
            $model = $this->dropdownName($item->getModelClass(), (int) ($item->fields[(string) $item->getModelForeignKeyField()] ?? 0));
        }
        $this->writeRelations($itemtype, $items_id, (int) $item->fields['entities_id'], $write, $model);
    }

    public function lock(string $itemtype, int $items_id, array $keys): void
    {
        $item  = $this->load($itemtype, $items_id);
        $map   = $this->fieldMap($item);
        $lock  = new \Lockedfield();
        $type  = $item->getType();
        $have  = $lock->getLockedNames($type, $items_id);
        foreach ($keys as $key) {
            $field = $map[$key] ?? null;
            if ($field !== null && !in_array($field, $have, true)) {
                if ((int) $lock->add(['itemtype' => $type, 'items_id' => $items_id, 'field' => $field, 'is_global' => 0]) <= 0) {
                    throw new AssetWriteException("GLPI refused to lock field {$field} of {$type} #{$items_id}");
                }
            }
        }
    }

    public function unlock(string $itemtype, int $items_id, array $keys): void
    {
        $item = $this->load($itemtype, $items_id);
        $map  = $this->fieldMap($item);
        $lock = new \Lockedfield();
        foreach ($keys as $key) {
            $field = $map[$key] ?? null;
            if ($field === null) {
                continue;
            }
            foreach ($lock->find(['itemtype' => $item->getType(), 'items_id' => $items_id, 'field' => $field, 'is_global' => 0]) as $row) {
                $lock->delete(['id' => $row['id']], true);
            }
        }
    }

    /** @return array<string, string> catalog key => asset column, for LOCKABLE keys */
    private function fieldMap(\CommonDBTM $item): array
    {
        $map = ['name' => 'name', 'location' => 'locations_id'];
        if ($item->getModelForeignKeyField() !== null) {
            $map['model'] = (string) $item->getModelForeignKeyField();
        }
        if ($item->getTypeForeignKeyField() !== null) {
            $map['type'] = (string) $item->getTypeForeignKeyField();
        }
        return $map;
    }

    /** @param array<string, string> $write @return array<string, mixed> */
    private function mainFields(\CommonDBTM $item, array $write): array
    {
        $input = [];
        if (isset($write['name'])) {
            $input['name'] = $write['name'];
        }
        if (isset($write['model']) && $item->getModelClass() !== null) {
            $input[(string) $item->getModelForeignKeyField()] = $this->dropdownId($item->getModelClass(), $write['model']);
        }
        if (isset($write['type']) && $item->getTypeClass() !== null) {
            $input[(string) $item->getTypeForeignKeyField()] = $this->dropdownId($item->getTypeClass(), $write['type']);
        }
        if (isset($write['location'])) {
            $input['locations_id'] = (int) $write['location'];
        }
        return $input;
    }

    /** @param array<string, string> $write */
    private function writeRelations(string $itemtype, int $items_id, int $entities_id, array $write, string $model): void
    {
        if (isset($write['network'])) {
            [$mac12, $ip] = explode('|', $write['network'], 2) + [1 => ''];
            $this->writeNetwork($itemtype, $items_id, $entities_id, Parsers::glpiMac($mac12), $ip);
        }
        if (isset($write['firmware'])) {
            $this->writeFirmware($itemtype, $items_id, $entities_id, $model, $write['firmware']);
        }
    }

    private function writeNetwork(string $itemtype, int $items_id, int $entities_id, string $mac, string $ip): void
    {
        $port = new \NetworkPort();
        $rows = $port->find(['itemtype' => $itemtype, 'items_id' => $items_id, 'name' => self::PORT_NAME, 'is_deleted' => 0], [], 1);
        if ($rows === []) {
            $port_id = (int) $port->add([
                'itemtype'           => $itemtype,
                'items_id'           => $items_id,
                'entities_id'        => $entities_id,
                'name'               => self::PORT_NAME,
                'instantiation_type' => 'NetworkPortEthernet',
                'logical_number'     => 0,
                'mac'                => $mac,
                'is_dynamic'         => 1,
            ]);
            if ($port_id <= 0) {
                throw new AssetWriteException("GLPI refused the network port of {$itemtype} #{$items_id}");
            }
        } else {
            $port_id = (int) array_key_first($rows);
            if ((string) $rows[$port_id]['mac'] !== $mac) {
                if (!$port->update(['id' => $port_id, 'mac' => $mac, 'is_dynamic' => 1])) {
                    throw new AssetWriteException("GLPI refused to update the network port MAC of {$itemtype} #{$items_id}");
                }
            }
        }

        $nn   = new \NetworkName();
        $name = $nn->find(['itemtype' => 'NetworkPort', 'items_id' => $port_id, 'is_deleted' => 0], [], 1);
        if ($name === []) {
            if ((int) $nn->add(['itemtype' => 'NetworkPort', 'items_id' => $port_id, 'entities_id' => $entities_id, 'name' => '', 'is_dynamic' => 1, '_ipaddresses' => [-1 => $ip]]) <= 0) {
                throw new AssetWriteException("GLPI refused the network name (IP {$ip}) of {$itemtype} #{$items_id}");
            }
            return;
        }
        $nn_id = (int) array_key_first($name);
        $ips   = (new \IPAddress())->find(['itemtype' => 'NetworkName', 'items_id' => $nn_id, 'is_deleted' => 0], [], 1);
        $key   = $ips === [] ? -1 : (int) array_key_first($ips);
        // entities_id is read by FQDNLabel::prepareIPNetworkFromInput() for IPv4 (FQDNLabel.php:165).
        if (!$nn->update(['id' => $nn_id, 'entities_id' => (int) $name[$nn_id]['entities_id'], 'is_dynamic' => 1, '_ipaddresses' => [$key => $ip]])) {
            throw new AssetWriteException("GLPI refused to update the network name (IP {$ip}) of {$itemtype} #{$items_id}");
        }
    }

    private function writeFirmware(string $itemtype, int $items_id, int $entities_id, string $model, string $version): void
    {
        $designation = self::firmwareDesignation($model);
        $fw = new \DeviceFirmware();
        $found = $fw->find(['designation' => $designation, 'version' => $version], [], 1);
        $fw_id = $found !== [] ? (int) array_key_first($found) : (int) $fw->add([
            'designation'      => $designation,
            'version'          => $version,
            'manufacturers_id' => $this->dropdownId(\Manufacturer::class, self::MANUFACTURER),
        ]);
        if ($fw_id <= 0) {
            throw new AssetWriteException("GLPI refused firmware {$designation} {$version}");
        }

        // Replace only the Juniper firmware link; leave any other firmware rows a human added.
        $link = new \Item_DeviceFirmware();
        foreach ($link->find(['itemtype' => $itemtype, 'items_id' => $items_id, 'is_deleted' => 0]) as $row) {
            $other = new \DeviceFirmware();
            if ($other->getFromDB((int) $row['devicefirmwares_id']) && self::isMistFirmware((string) $other->fields['designation'])) {
                if ((int) $row['devicefirmwares_id'] !== $fw_id && !$link->update(['id' => $row['id'], 'devicefirmwares_id' => $fw_id, 'is_dynamic' => 1])) {
                    throw new AssetWriteException("GLPI refused to update the firmware link of {$itemtype} #{$items_id}");
                }
                return;
            }
        }
        if ((int) $link->add(['itemtype' => $itemtype, 'items_id' => $items_id, 'devicefirmwares_id' => $fw_id, 'entities_id' => $entities_id, 'is_dynamic' => 1]) <= 0) {
            throw new AssetWriteException("GLPI refused to link firmware {$designation} {$version} to {$itemtype} #{$items_id}");
        }
    }

    private function currentNetwork(string $itemtype, int $items_id): string
    {
        $rows = (new \NetworkPort())->find(['itemtype' => $itemtype, 'items_id' => $items_id, 'name' => self::PORT_NAME, 'is_deleted' => 0], [], 1);
        if ($rows === []) {
            return '';
        }
        $port = reset($rows);
        $ip   = '';
        foreach ((new \NetworkName())->find(['itemtype' => 'NetworkPort', 'items_id' => $port['id'], 'is_deleted' => 0], [], 1) as $nn) {
            foreach ((new \IPAddress())->find(['itemtype' => 'NetworkName', 'items_id' => $nn['id'], 'is_deleted' => 0], [], 1) as $addr) {
                $ip = (string) $addr['name'];
            }
        }
        $mac = Parsers::normaliseMac((string) $port['mac']);
        return ($mac === '' || $ip === '') ? '' : $mac . '|' . $ip;
    }

    private function currentFirmware(string $itemtype, int $items_id): string
    {
        foreach ((new \Item_DeviceFirmware())->find(['itemtype' => $itemtype, 'items_id' => $items_id, 'is_deleted' => 0]) as $row) {
            $fw = new \DeviceFirmware();
            if ($fw->getFromDB((int) $row['devicefirmwares_id']) && self::isMistFirmware((string) $fw->fields['designation'])) {
                return (string) $fw->fields['version'];
            }
        }
        return '';
    }

    /** Find a dropdown row by exact name (custom-asset scoped), or create it. */
    private function dropdownId(?string $class, string $name): int
    {
        global $DB;

        if ($class === null || $name === '') {
            return 0;
        }
        $key = $class . '|' . $name;
        if (isset($this->dropdown_cache[$key])) {
            return $this->dropdown_cache[$key];
        }
        $table = $class::getTable();
        $row = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => $table,
            'WHERE'  => [$table . '.name' => $name] + $class::getSystemSQLCriteria(),
            'LIMIT'  => 1,
        ])->current();
        $id = $row !== null ? (int) $row['id'] : (int) (new $class())->add(['name' => $name]);
        if ($id <= 0) {
            throw new AssetWriteException("GLPI refused to create {$class} '{$name}'");
        }
        return $this->dropdown_cache[$key] = $id;
    }

    private function dropdownName(?string $class, int $id): string
    {
        if ($class === null || $id <= 0) {
            return '';
        }
        $d = new $class();
        return $d->getFromDB($id) ? (string) $d->fields['name'] : '';
    }

    private function blank(string $itemtype): \CommonDBTM
    {
        $item = getItemForItemtype($itemtype);
        if (!$item instanceof \CommonDBTM) {
            throw new AssetWriteException("Asset type {$itemtype} is not loadable");
        }
        return $item;
    }

    private function load(string $itemtype, int $items_id): \CommonDBTM
    {
        $item = $this->blank($itemtype);
        if (!$item->getFromDB($items_id)) {
            throw new AssetWriteException("{$itemtype} #{$items_id} not found");
        }
        return $item;
    }
}
