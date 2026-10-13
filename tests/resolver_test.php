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

// Wrong-itemtype flag: an auto-match (serial/MAC) onto an asset of a different type than
// currently configured is still adopted (never silently refused), but flagged for a human to
// fix via Move - never on an itemtype that already matches what's configured.
$WIRELESS = 'Glpi\CustomAsset\WirelessAsset';
$l4 = new FakeLookup();
$r4 = new Resolver($l4, MIST);
$l4->serial['S1'] = [owner($WIRELESS, 20, false, 0)];
$d = $r4->decide($dev, true, $NE);
check('serial match on the wrong itemtype still adopts, flagged wrong_itemtype', $d['action'] === 'update' && $d['state'] === State::LINKED && $d['itemtype'] === $WIRELESS && $d['items_id'] === 20 && $d['adopt'] === true && $d['reason'] === State::R_WRONG_ITEMTYPE);

$l5 = new FakeLookup();
$r5 = new Resolver($l5, MIST);
$l5->serial['S1'] = [owner($NE, 21, false, 0)];
$d = $r5->decide($dev, true, $NE);
check('serial match on the configured itemtype is never flagged', $d['action'] === 'update' && $d['itemtype'] === $NE && $d['reason'] === '');

$l6 = new FakeLookup();
$r6 = new Resolver($l6, MIST);
$l6->mac['aabbccddee01'] = [owner($WIRELESS, 22, false, 0)];
$d = $r6->decide(['serial' => ''] + $dev, true, $NE);
check('MAC match on the wrong itemtype is also flagged wrong_itemtype', $d['action'] === 'update' && $d['itemtype'] === $WIRELESS && $d['reason'] === State::R_WRONG_ITEMTYPE);

// A live manual pin is a human decision already - never second-guessed, whatever its itemtype.
$l7 = new FakeLookup();
$r7 = new Resolver($l7, MIST);
$l7->state["{$WIRELESS}#30"] = 'live';
$l7->owners["{$WIRELESS}#30"] = owner($WIRELESS, 30, false, 0);
$pinned_other_type = ['itemtype' => $WIRELESS, 'items_id' => 30, 'is_manual' => 1, 'match_source' => State::S_MANUAL] + $dev;
$d = $r7->decide($pinned_other_type, true, $NE);
check('a manual pin onto a different itemtype than configured is never flagged (human already decided)', $d['action'] === 'update' && $d['itemtype'] === $WIRELESS && $d['reason'] === '');

// The flag persists across later syncs too (rule 4: already linked, not manual), not only the
// sync that first made the match - otherwise it would silently clear itself on the next run.
$l8 = new FakeLookup();
$r8 = new Resolver($l8, MIST);
$l8->state["{$WIRELESS}#40"] = 'live';
$l8->owners["{$WIRELESS}#40"] = owner($WIRELESS, 40, true, MIST);
$already_linked_wrong_type = ['itemtype' => $WIRELESS, 'items_id' => 40, 'match_source' => State::S_SERIAL] + $dev;
$d = $r8->decide($already_linked_wrong_type, true, $NE);
check('an already-linked device on the wrong itemtype stays flagged on later syncs', $d['action'] === 'update' && $d['itemtype'] === $WIRELESS && $d['items_id'] === 40 && $d['reason'] === State::R_WRONG_ITEMTYPE);

done();
