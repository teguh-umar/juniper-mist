<?php

/**
 * Mist - Juniper Mist cloud <-> GLPI 11 integration (PGN GLPI Suite plugin #8)
 *
 * @author  PGN ICT
 * @license GPL-3.0-or-later
 */

define('PLUGIN_MIST_VERSION', '0.0.0');
define('PLUGIN_MIST_MIN_GLPI', '11.0.0');
define('PLUGIN_MIST_MAX_GLPI', '11.99.99');

include_once(__DIR__ . '/install/install.php');
include_once(__DIR__ . '/install/uninstall.php');

function plugin_version_mist()
{
    return [
        'name'         => 'Juniper Mist',
        'version'      => PLUGIN_MIST_VERSION,
        'author'       => 'PGN ICT',
        'license'      => 'GPL-3.0-or-later',
        'homepage'     => '',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_MIST_MIN_GLPI,
                'max' => PLUGIN_MIST_MAX_GLPI,
            ],
        ],
    ];
}

function plugin_mist_check_prerequisites()
{
    return true;
}

function plugin_mist_check_config()
{
    return true;
}

function plugin_init_mist()
{
    // Wired in Task 14.
}
