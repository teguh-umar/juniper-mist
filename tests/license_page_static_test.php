<?php

require __DIR__ . '/bootstrap.php';

$page = (string) @file_get_contents(MIST_ROOT . '/front/license.php');
check('front/license.php exists', $page !== '');

$right_at  = strpos($page, 'Session::checkRight(RightDefinition::MONITORING, READ)');
$header_at = strpos($page, 'Html::header(');
check('the page checks the monitoring right before any output', $right_at !== false && $header_at !== false && $right_at < $header_at);
check('the page uses the shared suite sector, mist entry, license option', str_contains($page, '\\GlpiPlugin\\Pgnsuite\\Menu::SECTOR, \'mist\', \'license\'') && str_contains($page, "Menu::renderSubNav('mist', 'license')"));
check('the page is read-only: no form, no submit, no POST', !str_contains($page, '<form') && !str_contains($page, 'Html::submit') && !str_contains($page, '$_POST') && !str_contains($page, 'Html::hidden'));
check('the page lists the connections visible to the session, entity-restricted', str_contains($page, '(new DbConnectionStore())->visible()') && !str_contains($page, '->active()'));
check('each connection is rendered by the shared LicensePanel', str_contains($page, 'LicensePanel::render((int) $row[\'id\'], $row)'));
check('the connection name is escaped', str_contains($page, "htmlescape((string) \$row['name'])"));
check('the page has an empty state', str_contains($page, 'No Mist connection to show.'));
check('the page never reads the token, org key or host', !str_contains($page, 'api_token') && !str_contains($page, 'org_key') && !str_contains($page, 'mist_host'));
check('the page ends with the footer', str_contains($page, 'Html::footer()'));

check('an inactive connection is marked on the page', str_contains($page, "(int) (\$row['is_active'] ?? 1) !== 1") && str_contains($page, "__s('inactive', 'mist')"));

done();
