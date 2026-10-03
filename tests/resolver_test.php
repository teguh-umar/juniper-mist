<?php

require __DIR__ . '/bootstrap.php';
load_src('State', 'Matching/AssetLookup', 'Matching/Resolver');

use GlpiPlugin\Mist\Matching\AssetLookup;
use GlpiPlugin\Mist\Matching\Resolver;
use GlpiPlugin\Mist\State;

const MIST = 7;

final class FakeLookup implements AssetLookup
{
    public array $serial = [];
    public array $mac = [];
    public bool $taken = false;
    public array $state = [];   // "Itemtype#id" => live|trashed|gone
    public array $owners = [];  // "Itemtype#id" => Owner

    public function bySerial(string $serial): array { return $this->serial[$serial] ?? []; }
    public function byMac(string $mac12): array { return $this->mac[$mac12] ?? []; }
    public function nameOrIpTaken(string $name, string $ip): bool { return $this->taken; }
    public function linkState(string $itemtype, int $items_id): string { return $this->state["{$itemtype}#{$items_id}"] ?? 'gone'; }
    public function owner(string $itemtype, int $items_id): ?array { return $this->owners["{$itemtype}#{$items_id}"] ?? null; }
}

function owner(string $t, int $id, bool $dyn, int $aus): array
{
    return ['itemtype' => $t, 'items_id' => $id, 'is_dynamic' => $dyn, 'autoupdatesystems_id' => $aus];
}

$dev = ['serial' => 'S1', 'mac' => 'aabbccddee01', 'name' => 'sw1', 'ip_address' => '10.0.0.1', 'itemtype' => '', 'items_id' => 0, 'is_manual' => 0, 'match_source' => ''];
$NE = 'NetworkEquipment';

$l = new FakeLookup();
$r = new Resolver($l, MIST);

$d = $r->decide($dev, false, $NE);
check('1: unmapped site writes nothing', $d['action'] === 'none' && $d['state'] === State::SITE_UNMAPPED);
$d = $r->decide(['itemtype' => $NE, 'items_id' => 5] + $dev, false, $NE);
check('1: unmapped site keeps the stored link', $d['itemtype'] === $NE && $d['items_id'] === 5);

$d = $r->decide($dev, true, '');
check('2: empty itemtype -> review/itemtype_unset', $d['action'] === 'none' && $d['state'] === State::REVIEW && $d['reason'] === State::R_ITEMTYPE_UNSET);

// 3: manual pin
$l->state["{$NE}#9"] = 'live';
$l->owners["{$NE}#9"] = owner($NE, 9, false, 0);
$pinned = ['itemtype' => $NE, 'items_id' => 9, 'is_manual' => 1, 'match_source' => State::S_MANUAL] + $dev;
$l->serial['S1'] = [owner($NE, 1, false, 0), owner($NE, 2, false, 0)]; // would be serial_multi without the pin
$d = $r->decide($pinned, true, $NE);
check('3: manual pin wins over serial ambiguity', $d['action'] === 'update' && $d['items_id'] === 9 && $d['source'] === State::S_MANUAL);
check('3: pin onto a manual asset adopts', $d['adopt'] === true);
$l->owners["{$NE}#9"] = owner($NE, 9, true, 3);
$d = $r->decide($pinned, true, $NE);
check('3: pin onto another source links but never writes', $d['action'] === 'none' && $d['state'] === State::LINKED && $d['reason'] === State::R_OTHER_SOURCE && $d['items_id'] === 9);
$l->state["{$NE}#9"] = 'trashed';
$d = $r->decide($pinned, true, $NE);
check('3b: pinned asset in trash -> trashed, untouched', $d['action'] === 'none' && $d['state'] === State::TRASHED);
$l->state["{$NE}#9"] = 'gone';
$l->serial['S1'] = [owner($NE, 4, true, MIST)];
$d = $r->decide($pinned, true, $NE);
check('3c: purged pin is dropped and resolution continues', $d['unpin'] === true && $d['items_id'] === 4 && $d['source'] === State::S_SERIAL);

// 4: already linked
$l = new FakeLookup();
$r = new Resolver($l, MIST);
$linked = ['itemtype' => $NE, 'items_id' => 4, 'match_source' => State::S_CREATED] + $dev;
$l->state["{$NE}#4"] = 'live';
$l->owners["{$NE}#4"] = owner($NE, 4, true, MIST);
$d = $r->decide($linked, true, $NE);
check('4: linked & ours -> update, source kept, no adoption', $d['action'] === 'update' && $d['items_id'] === 4 && $d['source'] === State::S_CREATED && $d['adopt'] === false);
$l->state["{$NE}#4"] = 'trashed';
$d = $r->decide($linked, true, $NE);
check('4b: linked asset in trash -> trashed, never restored', $d['action'] === 'none' && $d['state'] === State::TRASHED);
$l->state["{$NE}#4"] = 'gone';
$d = $r->decide($linked, true, $NE);
check('4c: purged link -> resolution continues (here: create)', $d['action'] === 'create');

// 5: serial
$l = new FakeLookup();
$r = new Resolver($l, MIST);
$l->serial['S1'] = [owner($NE, 11, false, 0)];
$d = $r->decide($dev, true, $NE);
check('5: one serial hit on a manual asset -> adopt', $d['action'] === 'update' && $d['items_id'] === 11 && $d['adopt'] === true && $d['source'] === State::S_SERIAL);
$l->serial['S1'] = [owner($NE, 11, true, 3)];
$d = $r->decide($dev, true, $NE);
check('other source never adopted', $d['action'] === 'none' && $d['state'] === State::REVIEW && $d['reason'] === State::R_OTHER_SOURCE);
$l->serial['S1'] = [owner($NE, 11, true, MIST)];
$d = $r->decide($dev, true, $NE);
check('5: serial hit on our own asset (reinstall) -> update without adoption', $d['action'] === 'update' && $d['adopt'] === false);
$l->serial['S1'] = [owner($NE, 11, false, 0), owner('Glpi\CustomAsset\WirelessAsset', 3, false, 0)];
$d = $r->decide($dev, true, $NE);
check('5b: serial on two assets -> review/serial_multi', $d['action'] === 'none' && $d['reason'] === State::R_SERIAL_MULTI);

// 6: MAC
$l = new FakeLookup();
$r = new Resolver($l, MIST);
$l->mac['aabbccddee01'] = [owner($NE, 12, false, 0)];
$d = $r->decide(['serial' => ''] + $dev, true, $NE);
check('6: empty serial -> MAC hit adopts', $d['action'] === 'update' && $d['items_id'] === 12 && $d['source'] === State::S_MAC);
$l->mac['aabbccddee01'] = [owner($NE, 12, false, 0), owner($NE, 13, false, 0)];
$d = $r->decide($dev, true, $NE);
check('6b: MAC on two assets -> review/mac_multi', $d['reason'] === State::R_MAC_MULTI);

// 7 and 8
$l = new FakeLookup();
$r = new Resolver($l, MIST);
$l->taken = true;
$d = $r->decide($dev, true, $NE);
check('7: name/IP taken blocks create', $d['action'] === 'none' && $d['reason'] === State::R_NAME_IP);
$l->taken = false;
$d = $r->decide($dev, true, $NE);
check('8: nothing found -> create', $d['action'] === 'create' && $d['state'] === State::LINKED && $d['source'] === State::S_CREATED && $d['itemtype'] === $NE);

// Fix round 1
$l = new FakeLookup();
$r = new Resolver($l, MIST);
$l->state["{$NE}#4"] = 'live';
$l->owners["{$NE}#4"] = owner($NE, 4, true, 3);
$linked = ['itemtype' => $NE, 'items_id' => 4, 'match_source' => State::S_CREATED] + $dev;
$d = $r->decide($linked, true, $NE);
check('4: linked asset taken by another source -> review/other_source, link and source kept', $d['action'] === 'none' && $d['state'] === State::REVIEW && $d['reason'] === State::R_OTHER_SOURCE && $d['items_id'] === 4 && $d['itemtype'] === $NE && $d['source'] === State::S_CREATED);

$l->owners["{$NE}#4"] = owner($NE, 4, true, MIST);
$d = $r->decide($linked, true, $NE);
check('4: unpin is false on a rule-4 live update', $d['action'] === 'update' && $d['unpin'] === false);

$l2 = new FakeLookup();
$r2 = new Resolver($l2, MIST);
$d = $r2->decide($dev, true, $NE);
check('8: unpin is false on a normal create', $d['action'] === 'create' && $d['unpin'] === false);

$d = $r2->decide(['is_manual' => 1, 'items_id' => 0] + $dev, true, $NE);
check('manual flag without a link -> cleared via unpin, then create', $d['action'] === 'create' && $d['unpin'] === true);

$l3 = new FakeLookup();
$r3 = new Resolver($l3, MIST);
$l3->serial['S1'] = [owner($NE, 1, false, 0), owner($NE, 2, false, 0)];
$d = $r3->decide(['itemtype' => $NE, 'items_id' => 9, 'is_manual' => 1, 'match_source' => State::S_MANUAL] + $dev, true, $NE);
check('purged pin then serial_multi -> review with unpin true', $d['state'] === State::REVIEW && $d['reason'] === State::R_SERIAL_MULTI && $d['unpin'] === true);

done();
