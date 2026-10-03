<?php

namespace GlpiPlugin\Mist;

use Glpi\Asset\AssetDefinition;

/**
 * Active GLPI 11 custom asset definitions, read straight from the table. plugin_init runs
 * before core boots custom objects (InitializePlugins 110 > CustomObjectsBoot 100), so the
 * classes are not loadable then (hub §5). Never class_exists() these names at init.
 */
final class CustomAssets
{
    /** @return array<string, array{system_name: string, label: string}> class => row */
    public static function definitions(): array
    {
        global $DB;

        $table = AssetDefinition::getTable();
        if (!$DB->tableExists($table)) {
            return [];
        }
        $out = [];
        foreach ($DB->request([
            'SELECT' => ['system_name', 'label'],
            'FROM'   => $table,
            'WHERE'  => ['is_active' => 1],
        ]) as $row) {
            $class = AssetDefinition::getCustomObjectNamespace() . '\\' . $row['system_name']
                . AssetDefinition::getCustomObjectClassSuffix();
            $out[$class] = ['system_name' => (string) $row['system_name'], 'label' => (string) ($row['label'] ?: $row['system_name'])];
        }
        return $out;
    }

    /** @return array<string, string> class => label */
    public static function active(): array
    {
        return array_map(static fn (array $row) => $row['label'], self::definitions());
    }
}
