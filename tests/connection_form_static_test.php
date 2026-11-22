<?php

require __DIR__ . '/bootstrap.php';

$ctl  = (string) file_get_contents(MIST_ROOT . '/front/connection.form.php');
$form = (string) file_get_contents(MIST_ROOT . '/src/Connection.php');

check('every action checks the ROW with check() (suite rule 17)', substr_count($ctl, '$conn->check(') === 6);
check('add checks CREATE with the posted input', str_contains($ctl, '$conn->check(-1, CREATE, $_POST)'));
check('purge checks PURGE', str_contains($ctl, '$conn->check($id, PURGE)'));
check('controller never calls checkCSRF', !str_contains($ctl, 'checkCSRF'));
check('site map saved only through SiteMap::sanitize with the allowed targets', str_contains($ctl, 'SiteMap::sanitize(') && str_contains($ctl, 'Connection::allowedTargets('));
check('rejected site targets are reported, not silently dropped', str_contains($ctl, "\$r['rejected']"));
check('test connection refuses an organisation another connection already uses', str_contains($ctl, 'orgTakenElsewhere('));
check('test connection saves through the whitelisted status writer', str_contains($ctl, '->saveStatus($id, ['));
check('test connection uses the STORED token (never unsaved edits)', str_contains($ctl, 'Cron::buildClient($row)'));
check('schedule now never runs the sync inline', str_contains($ctl, 'Cron::scheduleNow()') && !str_contains($ctl, 'cronDeviceSync('));

check('token input never carries the stored value', (bool) preg_match('/name="api_token" value=""/', $form));
check('stored token is only mentioned as a placeholder / clear tick', !str_contains($form, "htmlescape(\$f['api_token'])"));
check('owner entity uses the standard Entity dropdown', str_contains($form, '\\Entity::dropdown(') && str_contains($form, "'name'   => 'entities_id'"));
check('site map targets limited to the allowed list', str_contains($form, "'condition' => ['glpi_entities.id' =>"));
check('a row mapped outside the user\'s targets posts no sitemap field (no false rejection)', !str_contains($form, "Html::hidden('sitemap["));
$sitestore = (string) file_get_contents(MIST_ROOT . '/src/Sync/DbSiteStore.php');
check('saveMapping updates only posted keys, so unposted rows keep their mapping', str_contains($sitestore, 'foreach ($map as $site_key => $m)'));
check('owner entity dropdown is read-only without UPDATE', str_contains($form, "'entity' => -1,\n            'readonly' => !\$canedit,\n            'rand'   => 'mistconn'"));
check('showForm refuses a row the user cannot read', str_contains($form, 'if (!$this->can($ID, READ))'));
check('owner change warning shown', str_contains($form, 'stamped again at the next sync'));
check('DOM ids are prefixed mist-', !preg_match('/\bid="(?!mist-)[a-z_]+"/', $form));
check('no count badges', !preg_match('/badge[^"]*"[^>]*>\s*\d/', $form));

$locdd = (string) strstr((string) strstr($form, '\Location::dropdown('), ']);', true);
check('site map Location dropdown is limited to the allowed entities, never entity -1', $locdd !== '' && !str_contains($locdd, "'entity'   => -1") && !preg_match("/'entity'\s*=>\s*-1/", $locdd) && str_contains($locdd, '$allowed'));
check('controller passes a location visibility closure built on EntityScope::assetLinkable', str_contains($ctl, 'EntityScope::assetLinkable(') && str_contains($ctl, 'getFromDB('));
check('unmapped site rows show a clear "not mapped" warning (the root entity is a valid target now, so "(not mapped)" is its own choice, -1)', str_contains($form, "if (!\$mapped) {") && str_contains($form, "Not mapped - devices at this site are not imported until you choose an entity") && str_contains($form, "'toadd'               => [SiteMap::NOT_MAPPED =>") && str_contains($form, "'display_emptychoice' => false"));
check('root entity can be a mapping target (allowedTargets no longer drops id 0)', !str_contains($form, '$id > 0 && Session::haveAccessToEntity'));
$inst = (string) file_get_contents(MIST_ROOT . '/install/install.php');
check('upgrade adds sites.is_mapped and flags the already-mapped rows', str_contains($inst, "ADD `is_mapped` TINYINT NOT NULL DEFAULT 0") && str_contains($inst, 'SET `is_mapped` = 1 WHERE `entities_id` > 0'));
check('the sync, the actions and selfcheck read is_mapped, not entities_id > 0', str_contains((string) file_get_contents(MIST_ROOT . '/src/Sync/DeviceSync.php'), "!empty(\$site['is_mapped'])") && !preg_match("/entities_id'\]\s*(>|<=)\s*0/", (string) file_get_contents(MIST_ROOT . '/src/Device.php')) && str_contains((string) file_get_contents(MIST_ROOT . '/src/SelfCheck.php'), "'is_mapped' => 1"));
check('connection page shows the needs-cleanup list when non-empty', str_contains($form, 'needsCleanup()') && str_contains($form, "'Needs cleanup:"));

// Licences panel (0.3.0): read-only, on the saved connection only.
// The body lives in LicensePanel::render (shared with the Licences menu page).
$panel = (string) @file_get_contents(MIST_ROOT . '/src/LicensePanel.php');
preg_match('/public static function render\(.*?\n    \}\n/s', $panel, $m);
$lic = $m[0] ?? '';
check('LicensePanel::render exists', $lic !== '');
check('showTabs calls LicensePanel::render once, after the site map, and Connection no longer has showLicenses', (bool) preg_match('/private function showTabs\(.*?\$this->showSiteMap\(.*?LicensePanel::render\(/s', $form) && substr_count($form, 'LicensePanel::render(') === 1 && substr_count($form, '$this->showSiteMap(') === 1 && !str_contains($form, 'function showLicenses'));
check('licences panel is read-only: no form, no submit, no hidden field', !str_contains($lic, '<form') && !str_contains($lic, 'Html::submit') && !str_contains($lic, 'Html::hidden') && !str_contains($lic, 'name="'));
check('licences panel reads through the stores and the report', str_contains($lic, 'new DbLicenseStore($id)') && str_contains($lic, 'new DbDeviceStore($id)') && str_contains($lic, 'LicenseReport::build(') && str_contains($lic, 'LicenseReport::deviceComparison('));
check('licences panel colours rows by level and also says the reason in words', str_contains($lic, "'table-danger'") && str_contains($lic, "'table-warning'") && str_contains($lic, 'Short by %d') && str_contains($lic, 'Expires in %d days') && str_contains($lic, 'All subscriptions expired'));
check('licences panel shows the failure alert and the age of the last good data', str_contains($lic, "\$f['license_error']") && str_contains($lic, 'Licence data failed to load') && str_contains($lic, "\$f['license_synced_at']"));
check('licences panel has an empty state', str_contains($lic, 'No licence data yet'));
check('licences panel names an unknown site by its raw key', str_contains($lic, 'unknown site'));
check('licences panel never echoes a raw array value without htmlescape/sprintf/int cast', substr_count($lic, 'htmlescape(') >= 8);
check('licences panel shows no token, org key or licence key', !str_contains($lic, 'api_token') && !str_contains($lic, 'org_key') && !str_contains($lic, "['license_key']"));


// Review fixes on the panel.
check('licences panel picks its empty state from LicenseReport::emptyState', str_contains($lic, 'LicenseReport::emptyState(') && str_contains($lic, "'no_active'") && str_contains($lic, 'No active licence'));
check('licences panel says "not mapped" for an unmapped site instead of an entity', str_contains($lic, 'not mapped'));
check('next-expiry cell shows days left and labels the quantity as licences', str_contains($lic, "\$row['days_left']") && str_contains($lic, '%d licences'));

// Tabs (site map | licences) under the connection form, saved connections only.
preg_match('/private function showTabs\(.*?\n    \}\n/s', $form, $tm);
$tabs = $tm[0] ?? '';
check('showTabs exists and is called only for a saved connection', $tabs !== '' && (bool) preg_match('/if \(\$ID > 0\) \{\s*\$this->showTabs\(/', $form) && substr_count($form, '$this->showTabs(') === 1);
check('two Bootstrap tab buttons with mist- ids', str_contains($tabs, 'id="mist-tab-sites"') && str_contains($tabs, 'id="mist-tab-licences"') && substr_count($tabs, 'data-bs-toggle="tab"') === 2 && str_contains($tabs, 'nav nav-tabs'));
check('tab labels name the two sections', str_contains($tabs, "Mist site → GLPI entity and location") && str_contains($tabs, "__s('Licences', 'mist')"));
check('each tab targets a tabpanel that points back to its button', str_contains($tabs, 'data-bs-target="#mist-pane-sites"') && str_contains($tabs, 'data-bs-target="#mist-pane-licences"') && substr_count($tabs, 'role="tabpanel"') === 2 && str_contains($tabs, 'aria-labelledby="mist-tab-sites"') && str_contains($tabs, 'aria-labelledby="mist-tab-licences"'));
check('the site map tab is the active one (its dropdowns render while visible), licences is not', substr_count($tabs, 'active') >= 2 && (bool) preg_match('/id="mist-tab-sites"[^>]*active|active[^>]*id="mist-tab-sites"/', $tabs) && !preg_match('/id="mist-tab-licences"[^>]*active|active[^>]*id="mist-tab-licences"/', $tabs) && str_contains($tabs, 'tab-pane fade show active'));
preg_match('/private function showSiteMap\(.*?\n    \}\n/s', $form, $sm);
check('the section headings are replaced by the tab labels', !str_contains($lic, '<h3') && !str_contains($sm[0] ?? '<h3', '<h3'));

check('the raw licence error is shown only with the config right, others get a generic line', str_contains($lic, 'Session::haveRight(RightDefinition::CONFIG, READ)') && str_contains($lic, 'details are on the connection') && strpos($lic, 'Session::haveRight(RightDefinition::CONFIG, READ)') < strpos($lic, "htmlescape((string) \$f['license_error'])"));

// Deferred minors (0.3.1-rc1).
check('panel formats the sync time and says how old the data is', str_contains($lic, 'Html::convDateTime(') && str_contains($lic, 'LicenseReport::ageDays(') && str_contains($lic, 'days old'));
check('panel says when the last device sync failed, so the data was not refreshed', str_contains($lic, "LicenseReport::deviceSyncFailed((string) (\$f['last_sync_status'] ?? ''))") && str_contains($lic, 'was not refreshed'));
check('an unknown licence type prints its code once', str_contains($lic, "\$row['label'] !== \$row['type']"));
check('entity names are shown only for entities the viewer can access', str_contains($lic, 'Session::haveAccessToEntity((int) $site[\'entities_id\'])') && str_contains($lic, 'not shown'));

done();
