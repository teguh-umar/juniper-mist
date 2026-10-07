<?php

use GlpiPlugin\Mist\Config;
use GlpiPlugin\Mist\Connection;
use GlpiPlugin\Mist\Cron;
use GlpiPlugin\Mist\EntityScope;
use GlpiPlugin\Mist\Mist\ClientException;
use GlpiPlugin\Mist\RightDefinition;
use GlpiPlugin\Mist\SiteMap;
use GlpiPlugin\Mist\SuiteConfig;
use GlpiPlugin\Mist\Sync\DbConnectionStore;
use GlpiPlugin\Mist\Sync\DbSiteStore;
use GlpiPlugin\Pgnsuite\ConfigTab;

include('../../../inc/includes.php');

Session::checkRight(RightDefinition::CONFIG, READ);

$conn = new Connection();
$id   = (int) ($_POST['id'] ?? $_GET['id'] ?? 0);

if (isset($_POST['add'])) {
    $conn->check(-1, CREATE, $_POST);
    $new = $conn->add($_POST);
    Html::redirect($new ? Connection::getFormURLWithID($new) : Connection::getFormURL());
}

if (isset($_POST['update'])) {
    $conn->check($id, UPDATE);
    $conn->update($_POST);
    Html::back();
}

if (isset($_POST['purge'])) {
    $conn->check($id, PURGE);
    $conn->delete(['id' => $id], true);
    Html::redirect(ConfigTab::getReturnUrl(SuiteConfig::SECTION));
}

if (isset($_POST['test_connection'])) {
    $conn->check($id, UPDATE);
    $row = (new DbConnectionStore())->find($id);
    try {
        $client = Cron::buildClient($row);
        $privs  = $client->orgPrivileges($client->self());
        $org    = array_values(array_filter($privs, static fn ($p) => $p['scope'] === 'org'))[0] ?? $privs[0] ?? null;
        if ($org === null) {
            throw new ClientException('this token has no organisation privilege');
        }
        $store = new DbConnectionStore();
        if ($store->orgTakenElsewhere((string) $row['mist_host'], (string) $org['org_id'], $id)) {
            Session::addMessageAfterRedirect(htmlescape(__('Another connection already uses this Mist organisation', 'mist')), false, ERROR);
        } else {
            $store->saveStatus($id, [
                'org_key'     => $org['org_id'],
                'org_name'    => $org['name'],
                'token_roles' => implode(', ', array_map(static fn ($p) => $p['scope'] . ':' . $p['role'], $privs)),
            ]);
            Session::addMessageAfterRedirect(htmlescape(sprintf(__('Connected to Mist organisation %s', 'mist'), $org['name'])));
        }
    } catch (ClientException $e) {
        Session::addMessageAfterRedirect(htmlescape($e->getMessage()), false, ERROR);
    }
    Html::back();
}

if (isset($_POST['save_sitemap'])) {
    $conn->check($id, UPDATE);
    $store = new DbSiteStore($id);
    $r     = SiteMap::sanitize((array) ($_POST['sitemap'] ?? []), array_column($store->rows(), 'site_key'), Connection::allowedTargets((int) $conn->fields['entities_id']), static function (int $locations_id, int $entity_id): bool {
        $loc = new Location();
        if (!$loc->getFromDB($locations_id)) {
            return false;
        }
        return EntityScope::assetLinkable($entity_id, (int) $loc->fields['entities_id'], !empty($loc->fields['is_recursive']), getAncestorsOf('glpi_entities', $entity_id));
    });
    $store->saveMapping($r['map']);
    if ($r['rejected'] !== []) {
        Session::addMessageAfterRedirect(htmlescape(sprintf(__('%d site(s) were not saved: the entity is outside this connection or not accessible to you, or the location is not visible from that entity', 'mist'), count($r['rejected']))), false, ERROR);
    } else {
        Session::addMessageAfterRedirect(__s('Site map saved', 'mist'));
    }
    Html::back();
}

if (isset($_POST['schedule_now'])) {
    $conn->check($id, UPDATE);
    Cron::scheduleNow();
    Session::addMessageAfterRedirect(__s('Asset sync scheduled; the CLI cron runs it within a minute.', 'mist'));
    Html::back();
}

$menus = ['central' => [\GlpiPlugin\Pgnsuite\Menu::SECTOR, 'mist', 'connection'], 'helpdesk' => []];
Connection::displayFullPageForItem($id, $menus, []);
