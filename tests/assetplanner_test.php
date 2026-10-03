<?php

require __DIR__ . '/bootstrap.php';
load_src('Assets/FieldCatalog', 'Assets/ItemtypeMap', 'Mist/ClientException', 'Mist/Parsers', 'Assets/AssetPlanner');

use GlpiPlugin\Mist\Assets\AssetPlanner as P;
use GlpiPlugin\Mist\Assets\FieldCatalog;

$device = ['name' => 'sw-a', 'model' => 'EX4100-24P', 'device_type' => 'switch', 'mac' => 'aabbccddee02', 'ip_address' => '10.0.0.2', 'firmware' => '24.4R1'];
$want = P::desired($device, 5);
check('desired values', $want === ['name' => 'sw-a', 'model' => 'EX4100-24P', 'type' => 'Switch', 'network' => 'aabbccddee02|10.0.0.2', 'firmware' => '24.4R1', 'location' => '5']);
check('location 0 = empty', P::desired($device, 0)['location'] === '');
$all = FieldCatalog::KEYS;

// create
$p = P::plan('create', $want, null, ['name'], $all, [], []);
check('create writes every supported non-empty key, enabled or not', $p['write'] === $want);
$p = P::plan('create', $want, null, $all, ['name', 'model', 'type', 'location'], [], []);
check('create skips unsupported keys', !isset($p['write']['network']) && !isset($p['write']['firmware']));

// stats-less switch: empty ip/firmware never written
$bare = P::desired(['ip_address' => '', 'firmware' => ''] + $device, 5);
$p = P::plan('update', $bare, ['firmware' => '23.1', 'network' => 'aabbccddee02|10.0.0.9'] + $want, $all, $all, [], []);
check('empty mist value never overwrites', !isset($p['write']['firmware']));
check('network with empty ip keeps the GLPI ip', !isset($p['write']['network']));

// adopt
$cur = ['name' => 'SW-A Lobby', 'model' => '', 'type' => 'Switch', 'network' => '', 'firmware' => '', 'location' => '9'];
$p = P::plan('adopt', $want, $cur, $all, $all, [], []);
check('adoption fills only empty fields', $p['write'] === ['model' => 'EX4100-24P', 'network' => 'aabbccddee02|10.0.0.2', 'firmware' => '24.4R1']);
check('adoption locks differing fields', $p['lock'] === ['name', 'location']);
check('adoption records the differences', $p['adoption_diff'] === ['name' => ['glpi' => 'SW-A Lobby', 'mist' => 'sw-a'], 'location' => ['glpi' => '9', 'mist' => '5']]);

// next sync after adoption: core reports the locks
$after = ['model' => 'EX4100-24P', 'network' => 'aabbccddee02|10.0.0.2', 'firmware' => '24.4R1'] + $cur;
$p = P::plan('update', $want, $after, $all, $all, ['name' => ['glpi' => 'SW-A Lobby', 'mist' => 'sw-a'], 'location' => ['glpi' => '9', 'mist' => '5']], ['name', 'location']);
check('second sync leaves adopted value', $p['write'] === [] && isset($p['adoption_diff']['name']));
// technician unlocked "name" in GLPI's Locked fields tab
$p = P::plan('update', $want, $after, $all, $all, ['name' => ['glpi' => 'SW-A Lobby', 'mist' => 'sw-a']], []);
check('unlocked in GLPI -> Mist may write it again', ($p['write']['name'] ?? null) === 'sw-a' && !isset($p['adoption_diff']['name']));

// update: enabled vs not, locked
$cur2 = ['name' => 'old'] + $want;
$p = P::plan('update', $want, $cur2, ['name'], $all, [], []);
check('enabled differing key written', $p['write'] === ['name' => 'sw-a']);
$p = P::plan('update', $want, $cur2, [], $all, [], []);
check('not enabled -> signal, not written', $p['write'] === [] && $p['signals'] === ['name' => ['glpi' => 'old', 'mist' => 'sw-a']]);
$p = P::plan('update', $want, $cur2, ['name'], $all, [], ['name']);
check('locked by a human -> signal, not written', $p['write'] === [] && isset($p['signals']['name']));
$p = P::plan('update', $want, $want, $all, $all, ['firmware' => ['glpi' => 'x', 'mist' => 'y']], []);
check('equal value clears a stale adoption entry', $p['adoption_diff'] === [] && $p['write'] === []);

done();
