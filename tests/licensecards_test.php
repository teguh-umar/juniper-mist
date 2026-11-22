<?php

require __DIR__ . '/bootstrap.php';
load_src('LicenseReport', 'LicenseCards');

use GlpiPlugin\Mist\LicenseCards;

const GREEN  = '#2fb344';
const YELLOW = '#f59f00';
const RED    = '#d63939';
const GREY   = '#CCCCCC';

$keys = ['alt', 'color', 'icon', 'label', 'number', 'url'];
$sum  = static fn (int $problems, ?int $days, bool $data = true): array => ['problem_types' => $problems, 'next_days' => $days, 'has_data' => $data];
$url  = '/plugins/mist/front/license.php';
$date = '2026-11-22 08:33:42';

// Problem card.
$c = LicenseCards::problemCard($sum(0, null, false), $url, null);
check('problem card: no data is grey, 0, with the reason', $c['color'] === GREY && $c['number'] === 0 && $c['alt'] === 'No licence data yet');
$c = LicenseCards::problemCard($sum(0, 200), $url, $date);
check('problem card: 0 problems is green', $c['color'] === GREEN && $c['number'] === 0);
$c = LicenseCards::problemCard($sum(2, 87), $url, $date);
check('problem card: 2 problems is red with the number', $c['color'] === RED && $c['number'] === 2);
check('problem card: tooltip carries the data date, link goes to the page', $c['alt'] === 'Licence data of 2026-11-22 08:33:42' && $c['url'] === $url);
check('problem card: icon and label', $c['icon'] === 'ti ti-license' && $c['label'] === 'Licence types with a problem');
$c = LicenseCards::problemCard($sum(1, 5), $url, null);
check('problem card: real data without a date still has a tooltip', $c['alt'] !== '' && $c['color'] === RED);

// Expiry card.
foreach ([[120, GREEN], [91, GREEN], [90, YELLOW], [31, YELLOW], [30, RED], [1, RED], [0, RED]] as [$days, $color]) {
    $c = LicenseCards::expiryCard($sum(0, $days), $url, $date);
    check("expiry card: {$days} days is {$color}", $c['color'] === $color && $c['number'] === $days);
}
$c = LicenseCards::expiryCard($sum(1, null), $url, $date);
check('expiry card: data but no end date is grey, 0, with the reason', $c['color'] === GREY && $c['number'] === 0 && $c['alt'] === 'No subscription with an end date');
$c = LicenseCards::expiryCard($sum(0, null, false), $url, null);
check('expiry card: no data is grey with "No licence data yet"', $c['color'] === GREY && $c['alt'] === 'No licence data yet');
$c = LicenseCards::expiryCard($sum(0, 87), $url, $date);
check('expiry card: icon, label, tooltip', $c['icon'] === 'ti ti-calendar-time' && $c['label'] === 'Days to next licence expiry' && $c['alt'] === 'Licence data of 2026-11-22 08:33:42');

// Grey card for no access.
$c = LicenseCards::greyCard('Licence types with a problem', 'ti ti-license', 'No access');
check('grey card without a url has none', $c['url'] === '' && $c['color'] === GREY && $c['number'] === 0 && $c['alt'] === 'No access');
foreach ([LicenseCards::problemCard($sum(1, 5), $url, $date), LicenseCards::expiryCard($sum(0, 5), $url, $date), $c] as $card) {
    $k = array_keys($card);
    sort($k);
    check('card has exactly the bigNumber keys', $k === $keys);
}

// Card definitions registered with core.
$cards = LicenseCards::cards();
check('two cards defined', array_keys($cards) === ['mist_license_problems', 'mist_license_next_expiry']);
foreach ($cards as $id => $card) {
    check("{$id}: bigNumber in group Juniper Mist with a label", $card['widgettype'] === ['bigNumber'] && $card['group'] === 'Juniper Mist' && $card['label'] !== '');
    check("{$id}: provider is a 'Class::method' string that resolves", is_string($card['provider']) && preg_match('/^GlpiPlugin\\\\Mist\\\\LicenseCards::\w+$/', $card['provider']) === 1 && is_callable($card['provider']));
}
check('providers are problemTypes and nextExpiry', $cards['mist_license_problems']['provider'] === 'GlpiPlugin\Mist\LicenseCards::problemTypes' && $cards['mist_license_next_expiry']['provider'] === 'GlpiPlugin\Mist\LicenseCards::nextExpiry');

// Static checks on the GLPI-bound part.
$src = (string) file_get_contents(MIST_ROOT . '/src/LicenseCards.php');
foreach (['problemTypes', 'nextExpiry'] as $m) {
    preg_match('/public static function ' . $m . '\(.*?\n    \}\n/s', $src, $mm);
    $body = $mm[0] ?? '';
    check("{$m}: exists", $body !== '');
    check("{$m}: checks the monitoring right before any query", strpos($body, 'Session::haveRight(RightDefinition::MONITORING, READ)') !== false && strpos($body, 'Session::haveRight') < strpos($body, 'gather('));
    check("{$m}: no access gives a grey card without a link", str_contains($body, "'No access'"));
    check("{$m}: a failure gives a grey card, never an exception", str_contains($body, 'catch (\Throwable') && str_contains($body, 'greyCard('));
}
check('no closure is used as a provider', !preg_match("/'provider'\s*=>\s*(static\s+)?(fn|function)/", $src));
check('cards never touch the token, org key or host', !str_contains($src, 'api_token') && !str_contains($src, 'org_key') && !str_contains($src, 'mist_host'));
check('gather reads only the connections visible to the session', str_contains($src, '(new DbConnectionStore())->visible()') && !str_contains($src, '->active()'));
check('gather skips a connection that has no licence rows', str_contains($src, '$subs === [] && $used === []'));
check('the tooltip date is the oldest license_synced_at', str_contains($src, 'license_synced_at') && str_contains($src, 'min('));

done();
