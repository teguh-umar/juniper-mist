<?php

require __DIR__ . '/bootstrap.php';

$setup = (string) file_get_contents(MIST_ROOT . '/setup.php');
check('shared Menu loaded only when no other plugin did', (bool) preg_match("/if \\(!class_exists\\(\\\\GlpiPlugin\\\\Pgnsuite\\\\Menu::class, false\\)\\) \\{\\s*require_once __DIR__ \\. '\\/lib\\/pgnsuite\\/Menu\\.php';/", $setup));
check('shared Menu registered for mist', str_contains($setup, "\\GlpiPlugin\\Pgnsuite\\Menu::register('mist');"));
check('mist entry provider hooked', str_contains($setup, "\$PLUGIN_HOOKS[\\GlpiPlugin\\Pgnsuite\\Menu::HOOK]['mist'] = \\GlpiPlugin\\Mist\\Menu::class . '::entry';"));
check('old own sector removed', !str_contains($setup, "['menu_toadd']['mist'] = ['mist'"));
check('author is Teguh DHAMAR', (bool) preg_match("/'author'\\s*=> 'Teguh DHAMAR',/", $setup) && preg_match("/'author'\\s*=> '[A-Z ]*ICT',/", $setup) === 0);
check('AssetTab registered for the mapped asset types (Plan 2 wired)', str_contains($setup, 'AssetTab::register(\GlpiPlugin\Mist\Device::mappedItemtypes())'));

$menu = (string) file_get_contents(MIST_ROOT . '/src/Menu.php');
check('Menu provides entry()', str_contains($menu, 'public static function entry(): ?array'));
check('entry hidden without the monitoring right', (bool) preg_match('/function entry\(\): \?array\s*\{\s*if \(!Session::haveRight\(RightDefinition::MONITORING, READ\)\) \{\s*return null;/', $menu));
check('entry order 70 (suite order)', str_contains($menu, "'order'   => 70"));
check('entry keeps the option key device', str_contains($menu, "'device'"));
check('old sector getMenuContent removed', !str_contains($menu, 'function getMenuContent'));

foreach (['front/device.php' => "'mist', 'device'", 'front/device.form.php' => "\\GlpiPlugin\\Pgnsuite\\Menu::SECTOR, 'mist', 'device'", 'front/config.php' => "'mist', 'device'", 'front/connection.form.php' => "\\GlpiPlugin\\Pgnsuite\\Menu::SECTOR, 'mist', 'connection'", 'front/connection.php' => "'mist', 'connection'"] as $file => $needle) {
    $src = (string) file_get_contents(MIST_ROOT . '/' . $file);
    check("{$file} uses the shared sector", str_contains($src, '\\GlpiPlugin\\Pgnsuite\\Menu::SECTOR') && str_contains($src, $needle));
}
check('Devices page shows the sub-nav', str_contains((string) file_get_contents(MIST_ROOT . '/front/device.php'), "Menu::renderSubNav('mist', 'device')"));

check('entry keeps the option key connection', str_contains($menu, "'connection'"));
check('Connections page shows the sub-nav', str_contains((string) file_get_contents(MIST_ROOT . '/front/connection.php'), "Menu::renderSubNav('mist', 'connection')"));
check('front/connection.php checks CONFIG READ (matches Connection::canView())', str_contains((string) file_get_contents(MIST_ROOT . '/front/connection.php'), 'Session::checkRight(RightDefinition::CONFIG, READ)'));
check('front/connection.php lists via Search::show', str_contains((string) file_get_contents(MIST_ROOT . '/front/connection.php'), 'Search::show(Connection::class)'));
check('Connection has rawSearchOptions', str_contains((string) file_get_contents(MIST_ROOT . '/src/Connection.php'), 'public function rawSearchOptions()'));
check('Connection search options include an entity column', str_contains((string) file_get_contents(MIST_ROOT . '/src/Connection.php'), "'table' => 'glpi_entities'"));


check('Menu has the Licences page constant', str_contains($menu, "const LICENSE_PAGE = '/plugins/mist/front/license.php'"));

check('entry has the license option with the page, title and icon', str_contains($menu, "'license' => [") && str_contains($menu, "'page'           => self::LICENSE_PAGE") && str_contains($menu, "__('Licences', 'mist')") && str_contains($menu, "'ti ti-license'"));
check('license option comes after the connection option', strpos($menu, "'license' => [") > strpos($menu, "'connection' => ["));
$lic_page = (string) @file_get_contents(MIST_ROOT . '/front/license.php');
check('front/license.php uses the shared sector and shows the sub-nav', str_contains($lic_page, '\GlpiPlugin\Pgnsuite\Menu::SECTOR') && str_contains($lic_page, "'mist', 'license'") && str_contains($lic_page, "Menu::renderSubNav('mist', 'license')"));

done();
