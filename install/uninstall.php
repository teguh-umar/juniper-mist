<?php

use GlpiPlugin\Mist\Config;
use GlpiPlugin\Mist\RightDefinition;

function plugin_mist_uninstall()
{
    global $DB;

    foreach (['glpi_plugin_mist_license_usage', 'glpi_plugin_mist_licenses', 'glpi_plugin_mist_devices', 'glpi_plugin_mist_sites', 'glpi_plugin_mist_connections'] as $table) {
        if ($DB->tableExists($table)) {
            $DB->doQuery("DROP TABLE `$table`");
        }
    }

    ProfileRight::deleteProfileRights(RightDefinition::names());
    \Config::deleteConfigurationValues(Config::CONTEXT, array_merge(array_keys(Config::DEFAULTS), Config::LEGACY_KEYS));
    CronTask::unregister('mist');

    // The "Juniper Mist" update-source row stays on purpose: assets keep referencing it.
    return true;
}
