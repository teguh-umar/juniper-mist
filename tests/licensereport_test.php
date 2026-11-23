<?php

require __DIR__ . '/bootstrap.php';
load_src('LicenseReport');

use GlpiPlugin\Mist\LicenseReport;

$now = strtotime('2026-11-22 00:00:00');
$sub = static fn (string $type, int $qty, ?int $end): array => ['license_key' => 'k', 'subscription_id' => 's', 'type' => $type, 'quantity' => $qty, 'remaining_quantity' => $qty, 'start_time' => 1700000000, 'end_time' => $end];
$by = static fn (array $r): array => array_column($r['rows'], null, 'type');

// The ORG numbers from the 2026-11-22 probe.
$subs = [
    $sub('SUB-MAN', 300, strtotime('2028-04-01 00:00:00')),
    $sub('SUB-MAN', 25, strtotime('2027-02-17 00:00:00')),
    $sub('SUB-MAN', 19, strtotime('2025-03-30 00:00:00')),
    $sub('SUB-EX24', 36, strtotime('2029-01-07 00:00:00')),
    $sub('SUB-VNA', 103, strtotime('2024-12-02 00:00:00')),
];
$used = ['SUB-MAN' => 395, 'SUB-EX24' => 36, 'SUB-VNA' => 121];
$r = LicenseReport::build($subs, $used, $now);
$rows = $by($r);
check('MAN: owned counts active rows only', $rows['SUB-MAN']['owned'] === 325 && $rows['SUB-MAN']['used'] === 395);
check('MAN: gap is owned minus used', $rows['SUB-MAN']['gap'] === -70);
check('MAN: short is danger with reason short', $rows['SUB-MAN']['level'] === 'danger' && $rows['SUB-MAN']['reason'] === 'short');
check('MAN: next expiry and days left reported even when short', $rows['SUB-MAN']['next_end'] === strtotime('2027-02-17 00:00:00') && $rows['SUB-MAN']['days_left'] === 87 && $rows['SUB-MAN']['next_end_qty'] === 25);
check('EX24: exact match with far expiry is ok', $rows['SUB-EX24']['level'] === 'ok' && $rows['SUB-EX24']['reason'] === 'ok' && $rows['SUB-EX24']['gap'] === 0);
check('VNA: only expired rows = owned 0, danger, expired', $rows['SUB-VNA']['owned'] === 0 && $rows['SUB-VNA']['level'] === 'danger' && $rows['SUB-VNA']['reason'] === 'expired');
check('VNA: no days left, no next expiry', $rows['SUB-VNA']['days_left'] === null && $rows['SUB-VNA']['next_end'] === null);
check('expired list holds the 2 expired rows', count($r['expired']) === 2 && array_column($r['expired'], 'type') === ['SUB-MAN', 'SUB-VNA']);
check('rows are ordered by type', array_column($r['rows'], 'type') === ['SUB-EX24', 'SUB-MAN', 'SUB-VNA']);

// Expiry window: 300 used of 325 owned.
foreach ([[20, 'danger', 'expiring'], [60, 'warn', 'expiring'], [120, 'ok', 'ok'], [30, 'danger', 'expiring'], [90, 'warn', 'expiring'], [91, 'ok', 'ok']] as [$days, $level, $reason]) {
    $row = $by(LicenseReport::build([$sub('SUB-MAN', 325, $now + $days * 86400)], ['SUB-MAN' => 300], $now))['SUB-MAN'];
    check("expiry in {$days} days is {$level}/{$reason}", $row['level'] === $level && $row['reason'] === $reason && $row['days_left'] === $days);
}
check('window constants are 90 and 30', LicenseReport::WARN_DAYS === 90 && LicenseReport::DANGER_DAYS === 30);

// A subscription with no end time never expires and never shows 0 days.
$row = $by(LicenseReport::build([$sub('SUB-MAN', 10, null)], ['SUB-MAN' => 5], $now))['SUB-MAN'];
check('no end_time: owned, ok, no days left, no next expiry', $row['owned'] === 10 && $row['level'] === 'ok' && $row['days_left'] === null && $row['next_end'] === null);
$exp = LicenseReport::build([$sub('SUB-MAN', 10, null)], [], $now);
check('no end_time is never listed as expired', $exp['expired'] === []);

// A subscription that ends today is still active; yesterday is expired.
$edge = LicenseReport::build([$sub('SUB-MAN', 5, $now), $sub('SUB-EX12', 5, $now - 1)], [], $now);
check('end_time equal to now is still active', isset($by($edge)['SUB-MAN']) && $by($edge)['SUB-MAN']['days_left'] === 0);
check('end_time before now is expired', !isset($by($edge)['SUB-EX12']) && count($edge['expired']) === 1);

// Unknown type: raw code as the label, no notice.
$row = $by(LicenseReport::build([$sub('SUB-XYZ', 5, null)], ['SUB-XYZ' => 1], $now))['SUB-XYZ'];
check('unknown type shows the raw code', $row['label'] === 'SUB-XYZ');
foreach (['SUB-MAN' => 'Wi-Fi AP', 'SUB-VNA' => 'Marvis AP', 'SUB-EX12' => 'Switch 12-port', 'SUB-EX24' => 'Switch 24-port', 'SUB-SVNA' => 'Marvis switch'] as $t => $label) {
    check("label for {$t}", LicenseReport::typeLabel($t) === $label);
}

// Org with nothing at all.
$none = LicenseReport::build([], [], $now);
check('empty input gives no rows and no expired', $none['rows'] === [] && $none['expired'] === []);
// Usage with no subscription at all.
$only = $by(LicenseReport::build([], ['SUB-MAN' => 4], $now))['SUB-MAN'];
check('used but nothing owned is danger/short', $only['owned'] === 0 && $only['level'] === 'danger' && $only['reason'] === 'short' && $only['gap'] === -4);

// Device comparison.
$cmp = LicenseReport::deviceComparison(['ap' => 392, 'switch' => 140], ['SUB-MAN' => 395, 'SUB-EX12' => 99, 'SUB-EX24' => 36]);
check('device comparison: AP against SUB-MAN', $cmp[0]['label'] === 'Access points' && $cmp[0]['devices'] === 392 && $cmp[0]['licensed'] === 395 && $cmp[0]['diff'] === -3);
check('device comparison: switches against EX12 + EX24', $cmp[1]['label'] === 'Switches' && $cmp[1]['devices'] === 140 && $cmp[1]['licensed'] === 135 && $cmp[1]['diff'] === 5);
check('device comparison: no gateway row', count($cmp) === 2);
$cmp = LicenseReport::deviceComparison([], []);
check('device comparison: empty input is zeros', $cmp[0]['diff'] === 0 && $cmp[1]['diff'] === 0);


// Empty states of the panel (review finding: an org with no subscriptions must not say "run a sync").
check('empty state: never synced and no data', LicenseReport::emptyState(false, '') === 'none');
check('empty state: synced fine but the org has no licence at all', LicenseReport::emptyState(false, '2026-11-22 10:00:00') === 'no_active');
check('empty state: data present', LicenseReport::emptyState(true, '2026-11-22 10:00:00') === 'data' && LicenseReport::emptyState(true, '') === 'data');

// summarize: the two numbers of the dashboard cards, over the reports of all readable connections.
$none_sum = ['problem_types' => 0, 'next_days' => null, 'has_data' => false];
check('summarize: no report at all', LicenseReport::summarize([]) === $none_sum);
check('summarize: a report with no row and nothing expired is no data', LicenseReport::summarize([LicenseReport::build([], [], $now)]) === $none_sum);
$pgn = LicenseReport::summarize([LicenseReport::build($subs, $used, $now)]);
check('summarize: ORG data = 2 problem types, next expiry in 87 days, has data', $pgn === ['problem_types' => 2, 'next_days' => 87, 'has_data' => true]);
$rep_a = LicenseReport::build([$sub('SUB-MAN', 10, $now + 200 * 86400)], ['SUB-MAN' => 20], $now);
$rep_b = LicenseReport::build([$sub('SUB-EX12', 10, $now + 40 * 86400), $sub('SUB-EX24', 5, $now + 400 * 86400)], ['SUB-EX12' => 20, 'SUB-EX24' => 9], $now);
$two = LicenseReport::summarize([$rep_a, $rep_b]);
check('summarize: problem types add up over connections', $two['problem_types'] === 3);
check('summarize: next expiry is the smallest over connections', $two['next_days'] === 40);
check('summarize: a report with nothing in it changes nothing', LicenseReport::summarize([LicenseReport::build([], [], $now), $rep_a]) === LicenseReport::summarize([$rep_a]));
$only_expired = LicenseReport::summarize([LicenseReport::build([$sub('SUB-VNA', 5, $now - 86400)], ['SUB-VNA' => 3], $now)]);
check('summarize: only expired subscriptions = data, a problem, no next expiry', $only_expired === ['problem_types' => 1, 'next_days' => null, 'has_data' => true]);
$never = LicenseReport::summarize([LicenseReport::build([$sub('SUB-MAN', 10, null)], ['SUB-MAN' => 5], $now)]);
check('summarize: subscriptions without an end date give no next expiry', $never === ['problem_types' => 0, 'next_days' => null, 'has_data' => true]);
$today = LicenseReport::summarize([LicenseReport::build([$sub('SUB-MAN', 10, $now)], ['SUB-MAN' => 5], $now)]);
check('summarize: expiring today is 0 days, not null', $today['next_days'] === 0 && $today['problem_types'] === 1);

// Age of the licence data and whether the last device sync failed (then the licence data was not refreshed).
check('ageDays: 3 days later', LicenseReport::ageDays('2026-11-22 08:33:42', strtotime('2026-11-25 10:00:00')) === 3);
check('ageDays: same day is 0', LicenseReport::ageDays('2026-11-22 08:33:42', strtotime('2026-11-22 20:00:00')) === 0);
check('ageDays: empty or invalid is null', LicenseReport::ageDays('', $now) === null && LicenseReport::ageDays(null, $now) === null && LicenseReport::ageDays('not a date', $now) === null);
check('ageDays: a date in the future is 0, never negative', LicenseReport::ageDays('2027-01-01 00:00:00', $now) === 0);
check('deviceSyncFailed: an error status', LicenseReport::deviceSyncFailed('error: Mist /api/v1/orgs/{org}/sites answered HTTP 500') === true);
check('deviceSyncFailed: ok and warnings are not failures', LicenseReport::deviceSyncFailed('ok') === false && LicenseReport::deviceSyncFailed('') === false && LicenseReport::deviceSyncFailed('asset types not loadable here: X') === false);

done();
