<?php

use GlpiPlugin\Mist\Device;
use GlpiPlugin\Mist\RightDefinition;

include('../../../inc/includes.php');

$device = new Device();
$id     = (int) ($_POST['id'] ?? 0);

if (isset($_POST['pin'])) {
    Session::checkRight(RightDefinition::CONFIG, UPDATE);
    $error = $device->pin($id, (string) ($_POST['itemtype'] ?? ''), (int) ($_POST['items_id'] ?? 0));
    Session::addMessageAfterRedirect($error === null ? __s('Pinned. The asset is written at the next sync (scheduled now).', 'mist') : htmlescape($error), false, $error === null ? INFO : ERROR);
    Html::back();
}
if (isset($_POST['unpin'])) {
    Session::checkRight(RightDefinition::CONFIG, UPDATE);
    $error = $device->unpin($id);
    Session::addMessageAfterRedirect($error === null ? __s('Manual pin removed; the next sync resolves the device again.', 'mist') : htmlescape($error), false, $error === null ? INFO : ERROR);
    Html::back();
}
if (isset($_POST['apply_mist'])) {
    Session::checkRight(RightDefinition::CONFIG, UPDATE);
    $error = $device->applyMistValues($id);
    Session::addMessageAfterRedirect($error === null ? __s('Mist values written to the asset.', 'mist') : htmlescape($error), false, $error === null ? INFO : ERROR);
    Html::back();
}
if (isset($_POST['retry'])) {
    Session::checkRight(RightDefinition::CONFIG, UPDATE);
    $error = $device->retry($id);
    Session::addMessageAfterRedirect($error === null ? __s('Sync scheduled; it runs within a minute.', 'mist') : htmlescape($error), false, $error === null ? INFO : ERROR);
    Html::back();
}
if (isset($_POST['create_asset'])) {
    Session::checkRight(RightDefinition::CONFIG, UPDATE);
    $error = $device->createAsset($id);
    Session::addMessageAfterRedirect($error === null ? __s('New asset created and linked.', 'mist') : htmlescape($error), false, $error === null ? INFO : ERROR);
    Html::back();
}
if (isset($_POST['move_type'])) {
    Session::checkRight(RightDefinition::CONFIG, UPDATE);
    $trash_old = !empty($_POST['move_trash_old']);
    $error = $device->moveToType($id, (string) ($_POST['move_itemtype'] ?? ''), $trash_old);
    $success = $trash_old
        ? __('Moved to the new asset type. The previous asset is trashed if you have the right to delete it - check GLPI\'s Trash to confirm.', 'mist')
        : __('Moved to the new asset type. The previous asset was left untouched.', 'mist');
    Session::addMessageAfterRedirect($error === null ? __s($success) : htmlescape($error), false, $error === null ? INFO : ERROR);
    Html::back();
}

Session::checkRight(RightDefinition::MONITORING, READ);

$get_id = (int) ($_GET['id'] ?? 0);
if ($get_id <= 0) {
    // Devices come from the sync only - there is no add form.
    Html::redirect(Device::getSearchURL());
}

$menus = ['central' => [\GlpiPlugin\Pgnsuite\Menu::SECTOR, 'mist', 'device'], 'helpdesk' => []];
Device::displayFullPageForItem($get_id, $menus, []);
