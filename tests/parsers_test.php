<?php

require __DIR__ . '/bootstrap.php';
load_src('Assets/ItemtypeMap', 'Mist/ClientException', 'Mist/Parsers');

use GlpiPlugin\Mist\Mist\ClientException;
use GlpiPlugin\Mist\Mist\Parsers;

// Shapes copied from the 2026-10-03 production probe (values anonymised).
$inventory = [
    ['id' => '00000000-0000-0000-1000-aabbccddee01', 'mac' => 'aabbccddee01', 'serial' => 'A0001', 'model' => 'AP43', 'type' => 'ap', 'name' => 'AP27 - Gedung A', 'site_id' => 's1', 'connected' => true, 'version' => '0.12.27458', 'sku' => 'AP43-WW'],
    ['id' => '00000000-0000-0000-1000-aabbccddee02', 'mac' => 'AA:BB:CC:DD:EE:02', 'serial' => 'S0002', 'model' => 'EX4100-24P', 'type' => 'switch', 'hostname' => 'sw-bks2', 'site_id' => 's1', 'connected' => false],
    ['id' => '00000000-0000-0000-1000-aabbccddee03', 'mac' => 'aabbccddee03', 'serial' => 'G0003', 'model' => 'SRX300', 'type' => 'gateway', 'site_id' => 's2', 'connected' => true],
    ['mac' => 'aabbccddee04', 'serial' => 'X'], // no id: skipped
];
$stats = [
    ['id' => '00000000-0000-0000-1000-aabbccddee01', 'mac' => 'aabbccddee01', 'ip' => '10.1.2.3', 'version' => '0.12.27458', 'status' => 'connected', 'uptime' => 2295628, 'last_seen' => 1790985933, 'notes' => 'R. PANEL LT.1'],
    // the switch has no stats at all (6 such switches in production)
    ['id' => 'zzz', 'mac' => 'aabbccddee03', 'ip' => '10.9.9.9', 'status' => 'connected', 'uptime' => 10, 'last_seen' => 99999999999], // matched by MAC, bad epoch
];

$r = Parsers::devices($inventory, $stats);
$byKey = array_column($r['devices'], null, 'mac');
check('rows without id skipped and counted', count($r['devices']) === 3 && $r['skipped'] === 1);

$ap = $byKey['aabbccddee01'];
check('ap type', $ap['device_type'] === 'ap');
check('ap ip/firmware from stats', $ap['ip_address'] === '10.1.2.3' && $ap['firmware'] === '0.12.27458');
check('ap uptime seconds', $ap['uptime_seconds'] === 2295628);
check('ap last_seen converted', $ap['mist_last_seen'] === date('Y-m-d H:i:s', 1790985933));
check('ap notes kept', $ap['notes'] === 'R. PANEL LT.1');
check('ap name from inventory', $ap['name'] === 'AP27 - Gedung A');

$sw = $byKey['aabbccddee02'];
check('mac normalised from colon form', $sw['mac'] === 'aabbccddee02');
check('stats-less device: name falls back to hostname', $sw['name'] === 'sw-bks2');
check('stats-less device: empty ip/firmware, null uptime', $sw['ip_address'] === '' && $sw['firmware'] === '' && $sw['uptime_seconds'] === null);
check('stats-less device: status from inventory connected flag', $sw['status'] === 'disconnected');

$gw = $byKey['aabbccddee03'];
check('stats matched by MAC when id differs', $gw['ip_address'] === '10.9.9.9');
check('epoch beyond 2038 stored as null', $gw['mist_last_seen'] === null);
check('gateway type', $gw['device_type'] === 'gateway');

$weird = Parsers::devices([['id' => 'i', 'mac' => 'aabbccddee09', 'type' => 'router']], []);
check('unknown type becomes empty', $weird['devices'][0]['device_type'] === '');
check('name falls back to MAC', $weird['devices'][0]['name'] === 'aabbccddee09');

try {
    Parsers::devices([['foo' => 'bar'], ['baz' => 1]], []);
    check('inventory without any id is failure', false);
} catch (ClientException $e) {
    check('inventory without any id is failure', true);
}
check('empty inventory is valid (empty org)', Parsers::devices([], [])['devices'] === []);

check('normaliseMac rejects junk', Parsers::normaliseMac('zz:zz') === '' && Parsers::normaliseMac('AA-BB-CC-DD-EE-FF') === 'aabbccddeeff');
check('glpiMac', Parsers::glpiMac('aabbccddeeff') === 'aa:bb:cc:dd:ee:ff' && Parsers::glpiMac('') === '');
check('timestamp before 1970-01-02 is null', Parsers::timestamp(0) === null && Parsers::timestamp(-5) === null);
check('timestamp non-numeric is null', Parsers::timestamp('x') === null && Parsers::timestamp(null) === null);

$s = Parsers::sites([['id' => 's1', 'name' => 'HQ', 'address' => 'Jl. X', 'timezone' => 'Asia/Jakarta'], ['name' => 'no id']]);
check('sites parsed, rows without id skipped', count($s) === 1 && $s[0] === ['site_key' => 's1', 'name' => 'HQ', 'address' => 'Jl. X', 'timezone' => 'Asia/Jakarta']);


// Licences (shapes from the 2026-11-22 probe; ids are fake).
$lic = Parsers::licenses(json_decode((string) file_get_contents(__DIR__ . '/fixtures/licenses.json'), true));
check('licences: 3 subscriptions parsed', count($lic['subscriptions']) === 3);
check('licences: type and quantity mapped', $lic['subscriptions'][1]['type'] === 'SUB-MAN' && $lic['subscriptions'][1]['quantity'] === 300 && $lic['subscriptions'][1]['remaining_quantity'] === 300);
check('licences: key and subscription id mapped', $lic['subscriptions'][0]['license_key'] === 'lic-1' && $lic['subscriptions'][0]['subscription_id'] === 'VNA-0001');
check('licences: end_time parsed as int, null stays null', $lic['subscriptions'][0]['end_time'] === 1733183999 && $lic['subscriptions'][2]['end_time'] === null);
check('licences: summary kept as ints', $lic['summary'] === ['SUB-MAN' => 395, 'SUB-VNA' => 121]);
$none = Parsers::licenses([]);
check('licences: missing keys give empty sets', $none['subscriptions'] === [] && $none['summary'] === []);
check('licences: end_time 0 is "no expiry"', Parsers::licenses(['licenses' => [['id' => 'x', 'type' => 'SUB-MAN', 'quantity' => 1, 'end_time' => 0]]])['subscriptions'][0]['end_time'] === null);
$use = Parsers::licenseUsages(json_decode((string) file_get_contents(__DIR__ . '/fixtures/license_usages.json'), true));
check('licence usages: row without site_id skipped', count($use) === 2);
check('licence usages: counts and per-type usage mapped', $use[0]['site_key'] === 'site-1' && $use[0]['num_aps'] === 9 && $use[0]['num_switches'] === 6 && $use[0]['num_devices'] === 15 && $use[0]['usages'] === ['SUB-MAN' => 9, 'SUB-EX12' => 4]);

done();
