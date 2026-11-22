<?php

use GlpiPlugin\Mist\LicensePanel;
use GlpiPlugin\Mist\RightDefinition;
use GlpiPlugin\Mist\Sync\DbConnectionStore;

include('../../../inc/includes.php');

Session::checkRight(RightDefinition::MONITORING, READ);

Html::header(__('Licences', 'mist'), '', \GlpiPlugin\Pgnsuite\Menu::SECTOR, 'mist', 'license');
\GlpiPlugin\Pgnsuite\Menu::renderSubNav('mist', 'license');

// Read-only. Connections come from the session's entity scope; the panel shows licence numbers only.
$rows = (new DbConnectionStore())->visible();
if ($rows === []) {
    echo '<div class="text-muted">' . __s('No Mist connection to show.', 'mist') . '</div>';
}
foreach ($rows as $row) {
    echo '<h3 class="mt-4">' . htmlescape((string) $row['name'])
        . ((int) ($row['is_active'] ?? 1) !== 1 ? ' <span class="text-muted">(' . __s('inactive', 'mist') . ')</span>' : '') . '</h3>';
    LicensePanel::render((int) $row['id'], $row);
}

Html::footer();
