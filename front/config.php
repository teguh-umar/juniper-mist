<?php

use GlpiPlugin\Mist\Config;
use GlpiPlugin\Mist\Cron;
use GlpiPlugin\Mist\Mist\ClientException;
use GlpiPlugin\Mist\RightDefinition;
use GlpiPlugin\Mist\SiteMap;
use GlpiPlugin\Mist\SuiteConfig;
use GlpiPlugin\Mist\Sync\DbSiteStore;
use GlpiPlugin\Pgnsuite\ConfigTab;

include('../../../inc/includes.php');

Session::checkRight(RightDefinition::CONFIG, READ);

$back = static function (): void {
    if (!empty($_POST[SuiteConfig::FROM_SUITE_FIELD])) {
        Html::redirect(ConfigTab::getReturnUrl(SuiteConfig::SECTION));
    }
    Html::back();
};

if (isset($_POST['update'])) {
    Session::checkRight(RightDefinition::CONFIG, UPDATE);
    $before = Config::get('asset_sync_days');
    $result = Config::sanitize($_POST, array_keys(SuiteConfig::offeredItemtypes()));
    Config::set($result['values']);
    $store = new DbSiteStore();
    $store->saveMapping(SiteMap::sanitize((array) ($_POST['sitemap'] ?? []), array_column($store->rows(), 'site_key')));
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

if (isset($_POST['test_connection'])) {
    Session::checkRight(RightDefinition::CONFIG, UPDATE);
    try {
        $client = Cron::buildClient();
        $privs  = $client->orgPrivileges($client->self());
        $org    = array_values(array_filter($privs, static fn ($p) => $p['scope'] === 'org'))[0] ?? $privs[0] ?? null;
        if ($org === null) {
            throw new ClientException('this token has no organisation privilege');
        }
        Config::set([
            'org_key'     => $org['org_id'],
            'org_name'    => $org['name'],
            'token_roles' => implode(', ', array_map(static fn ($p) => $p['scope'] . ':' . $p['role'], $privs)),
        ]);
        Session::addMessageAfterRedirect(htmlescape(sprintf(__('Connected to Mist organisation %s', 'mist'), $org['name'])));
    } catch (ClientException $e) {
        Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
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
Html::header('Juniper Mist', '', 'mist', 'device');
SuiteConfig::showForm();
Html::footer();
