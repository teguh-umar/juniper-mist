<?php

use GlpiPlugin\Mist\Config;
use GlpiPlugin\Mist\Cron;
use GlpiPlugin\Mist\RightDefinition;
use GlpiPlugin\Mist\SuiteConfig;
use GlpiPlugin\Pgnsuite\ConfigTab;

include('../../../inc/includes.php');

Session::checkRight(RightDefinition::CONFIG, READ);

$back = static function (): void {
    if (!empty($_POST[SuiteConfig::FROM_SUITE_FIELD])) {
        Html::redirect(ConfigTab::getReturnUrl(SuiteConfig::SECTION));
    }
    Html::back();
};

// Instance-wide settings (asset types, fields, schedule): Super-Admin only. Connections and
// site maps are per entity and live on front/connection.form.php.
if (isset($_POST['update'])) {
    Session::checkRight('config', UPDATE);
    $before = Config::get('asset_sync_days');
    $result = Config::sanitize($_POST, array_keys(SuiteConfig::offeredItemtypes()));
    Config::set($result['values']);
    if (($result['values']['asset_sync_days'] ?? $before) !== $before) {
        Cron::setFrequency(Config::syncSeconds());
    }
    foreach ($result['errors'] as $error) {
        Session::addMessageAfterRedirect(htmlescape($error), false, ERROR);
    }
    if ($result['errors'] === []) {
        Session::addMessageAfterRedirect(__s('Settings saved', 'mist'));
    }
    $back();
}

if (isset($_POST['schedule_now'])) {
    Session::checkRight(RightDefinition::CONFIG, UPDATE);
    Cron::scheduleNow();
    Session::addMessageAfterRedirect(__s('Asset sync scheduled; the CLI cron runs it within a minute.', 'mist'));
    $back();
}

// Users who can open Setup > General get the PGN Suite tab instead (hub §5).
if (Session::haveRight('config', READ)) {
    Html::redirect(ConfigTab::getReturnUrl(SuiteConfig::SECTION));
}

// Standalone page for Mist admins without core `config` READ. No menu entry.
Html::header('Juniper Mist', '', \GlpiPlugin\Pgnsuite\Menu::SECTOR, 'mist', 'device');
\GlpiPlugin\Pgnsuite\Menu::renderSubNav('mist', 'device');
SuiteConfig::showForm();
Html::footer();
