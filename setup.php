<?php

/**
 * Mist - Juniper Mist cloud <-> GLPI 11 integration (PGN GLPI Suite plugin #8)
 *
 * @author  ICT
 * @license GPL-3.0-or-later
 */

define('PLUGIN_MIST_VERSION', '0.3.1-rc1');
define('PLUGIN_MIST_MIN_GLPI', '11.0.0');
define('PLUGIN_MIST_MAX_GLPI', '11.99.99');

include_once(__DIR__ . '/install/install.php');
include_once(__DIR__ . '/install/uninstall.php');

function plugin_version_mist()
{
    return [
        'name'         => 'Juniper Mist',
        'version'      => PLUGIN_MIST_VERSION,
        'author'       => 'Teguh DHAMAR',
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

    // The connection token lives in a table column; core's changekey command re-encrypts it.
    $PLUGIN_HOOKS['secured_fields']['mist'] = ['glpi_plugin_mist_connections.api_token'];

    \Plugin::registerClass(\GlpiPlugin\Mist\Profile::class, ['addtabon' => ['Profile']]);

    // Shared suite sidebar menu, one entry per plugin (hub §5). The first plugin that loads
    // supplies the class.
    if (!class_exists(\GlpiPlugin\Pgnsuite\Menu::class, false)) {
        require_once __DIR__ . '/lib/pgnsuite/Menu.php';
    }
    \GlpiPlugin\Pgnsuite\Menu::register('mist');
    $PLUGIN_HOOKS[\GlpiPlugin\Pgnsuite\Menu::HOOK]['mist'] = \GlpiPlugin\Mist\Menu::class . '::entry';

    // Shared "PGN Suite" tab on Setup > General (hub §5). class_exists(..., false) skips the
    // autoloader, which would look for a nonexistent plugins/pgnsuite/.
    if (!class_exists(\GlpiPlugin\Pgnsuite\ConfigTab::class, false)) {
        require_once __DIR__ . '/lib/pgnsuite/ConfigTab.php';
    }
    \GlpiPlugin\Pgnsuite\ConfigTab::register();
    $PLUGIN_HOOKS[\GlpiPlugin\Pgnsuite\ConfigTab::HOOK]['mist'] =
        \GlpiPlugin\Mist\SuiteConfig::class . '::section';

    // Shared "ICT Tools" asset-form tab (hub §5): shows this asset's linked Mist device.
    if (!class_exists(\GlpiPlugin\Pgnsuite\AssetTab::class, false)) {
        require_once __DIR__ . '/lib/pgnsuite/AssetTab.php';
    }
    \GlpiPlugin\Pgnsuite\AssetTab::register(\GlpiPlugin\Mist\Device::mappedItemtypes());
    $PLUGIN_HOOKS[\GlpiPlugin\Pgnsuite\AssetTab::HOOK]['mist'] = \GlpiPlugin\Mist\AssetSection::class . '::provide';

    // Dashboard cards: licence types with a problem, days to the next expiry.
    $PLUGIN_HOOKS['dashboard_cards']['mist'] = 'plugin_mist_dashboardCards';
    $PLUGIN_HOOKS['dashboard_types']['mist'] = 'plugin_mist_dashboardTypes';
}

/**
 * Core chains this hook: every plugin's function receives the cards of the plugins before it and must
 * return them too (Plugin::doHookFunction), so merge, never replace.
 */
function plugin_mist_dashboardCards($cards = null): array
{
    return array_merge(is_array($cards) ? $cards : [], \GlpiPlugin\Mist\LicenseCards::cards());
}

/** Widget type of the cards (core overrides a provider's colour with the card's background; ours does not). Chained like the cards. */
function plugin_mist_dashboardTypes($types = null): array
{
    return array_merge(is_array($types) ? $types : [], \GlpiPlugin\Mist\LicenseCards::widgetTypes());
}
