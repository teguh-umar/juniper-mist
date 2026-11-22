<?php

require __DIR__ . '/bootstrap.php';

$src = (string) file_get_contents(MIST_ROOT . '/setup.php');
check('csrf compliant', str_contains($src, "\$PLUGIN_HOOKS['csrf_compliant']['mist'] = true"));
check('connection token registered as a secured field', str_contains($src, "\$PLUGIN_HOOKS['secured_fields']['mist'] = ['glpi_plugin_mist_connections.api_token']"));
check('instance config no longer registers a secured token', !str_contains($src, "secured_configs"));
check('rights tab on Profile', str_contains($src, "registerClass(\\GlpiPlugin\\Mist\\Profile::class, ['addtabon' => ['Profile']])"));
check('shared sidebar menu used (see menu_wiring_test)', !str_contains($src, "menu_toadd']['mist'] = ['mist'"));
check('ConfigTab loaded without autoloader', str_contains($src, "class_exists(\\GlpiPlugin\\Pgnsuite\\ConfigTab::class, false)"));
check('ConfigTab hook to SuiteConfig::section', str_contains($src, "\\GlpiPlugin\\Mist\\SuiteConfig::class . '::section'"));
check('AssetTab registered for the mapped asset types (Plan 2 wired)', str_contains($src, 'AssetTab::register(\GlpiPlugin\Mist\Device::mappedItemtypes())'));
check('no class_exists filtering of asset types at init', !preg_match('/class_exists\(\$/', $src));

$sc = (string) file_get_contents(MIST_ROOT . '/tools/selfcheck.php');
check('selfcheck boots the Kernel (not inc/includes.php)', str_contains($sc, '(new \\Glpi\\Kernel\\Kernel())->boot()') && !str_contains($sc, 'inc/includes.php'));

$checks = (string) file_get_contents(MIST_ROOT . '/src/SelfCheck.php');
foreach (['schema/tables', 'rights/registered', 'rights/super-admin-full', 'cron/device-sync', 'autoupdate/row', 'connections/secured', 'connections/orphans', 'connections/scope', 'suite/lib-shas', 'itemtypes/loadable', 'itemtypes/capabilities', 'lookup/smoke', 'mist/connection'] as $name) {
    check("selfcheck has {$name}", str_contains($checks, "'{$name}'"));
}

check('selfcheck asserts every active token decrypts', str_contains($checks, 'Connection::token($row) !== \'\''));
check('selfcheck asserts the token column is a registered secured field', str_contains($checks, "'glpi_plugin_mist_connections.api_token'") && str_contains($checks, '->getFields()'));


// Dashboard cards (0.3.0-rc2). Core chains the hook: each plugin function gets the cards of the plugins
// before it and must hand them on, or their cards vanish (Plugin::doHookFunction).
check('dashboard cards hook registered', str_contains($src, "\$PLUGIN_HOOKS['dashboard_cards']['mist'] = 'plugin_mist_dashboardCards'"));
check('dashboard hook function takes the previous cards', str_contains($src, 'function plugin_mist_dashboardCards($cards = null): array'));
check('dashboard hook function merges them with ours, never replaces', str_contains($src, 'return array_merge(is_array($cards) ? $cards : [], \GlpiPlugin\Mist\LicenseCards::cards());'));

check('dashboard widget types hook registered', str_contains($src, "\$PLUGIN_HOOKS['dashboard_types']['mist'] = 'plugin_mist_dashboardTypes'"));
check('dashboard types function takes the previous types and merges ours', str_contains($src, 'function plugin_mist_dashboardTypes($types = null): array') && str_contains($src, 'return array_merge(is_array($types) ? $types : [], \GlpiPlugin\Mist\LicenseCards::widgetTypes());'));

done();
