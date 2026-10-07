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
    global $PLUGIN_HOOKS;

    // GLPI 11's CheckCsrfListener validates + consumes CSRF tokens - never checkCSRF() ourselves.
    $PLUGIN_HOOKS['csrf_compliant']['mist'] = true;

    // Core encrypts these on write (GLPIKey::getConfigs maps them to plugin:mist).
    $PLUGIN_HOOKS['secured_configs']['mist'] = \GlpiPlugin\Mist\Config::SECURED;
    // The connection token lives in a table column; core's changekey command re-encrypts it.
    $PLUGIN_HOOKS['secured_fields']['mist'] = ['glpi_plugin_mist_connections.api_token'];

    \Plugin::registerClass(\GlpiPlugin\Mist\Profile::class, ['addtabon' => ['Profile']]);

    // Array-of-classes value is mandatory for a NEW sector (hub §4).
    $PLUGIN_HOOKS['menu_toadd']['mist'] = ['mist' => [\GlpiPlugin\Mist\Menu::class]];

    // Shared "PGN Suite" tab on Setup > General (hub §5). class_exists(..., false) skips the
    // autoloader, which would look for a nonexistent plugins/pgnsuite/.
    if (!class_exists(\GlpiPlugin\Pgnsuite\ConfigTab::class, false)) {
        require_once __DIR__ . '/lib/pgnsuite/ConfigTab.php';
    }
    \GlpiPlugin\Pgnsuite\ConfigTab::register();
    $PLUGIN_HOOKS[\GlpiPlugin\Pgnsuite\ConfigTab::HOOK]['mist'] =
        \GlpiPlugin\Mist\SuiteConfig::class . '::section';

    // lib/pgnsuite/AssetTab.php ships byte-identical, but the Monitoring section is Plan 2.
}
