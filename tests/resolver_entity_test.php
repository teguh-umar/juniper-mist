<?php

require __DIR__ . '/bootstrap.php';
load_src('State', 'EntityScope', 'Matching/AssetLookup', 'Matching/Resolver');

use GlpiPlugin\Mist\Matching\AssetLookup;
use GlpiPlugin\Mist\Matching\Resolver;
use GlpiPlugin\Mist\State;

const MIST = 7;
const NE = 'NetworkEquipment';

final class Lk implements AssetLookup
{
    public array $serial = [];
    public array $mac = [];
    public array $live = [];
    public array $owners = [];
    public function bySerial(string $s): array { return $this->serial[$s] ?? []; }
    public function byMac(string $m): array { return $this->mac[$m] ?? []; }
    public function nameOrIpTaken(string $n, string $i): bool { return false; }
    public function linkState(string $t, int $id): string { return $this->live["{$t}#{$id}"] ?? 'gone'; }
    public function owner(string $t, int $id): ?array { return $this->owners["{$t}#{$id}"] ?? null; }
}

function owner(int $id, int $entity, bool $dyn = false, int $aus = 0): array
{
    return ['itemtype' => NE, 'items_id' => $id, 'is_dynamic' => $dyn, 'autoupdatesystems_id' => $aus, 'entities_id' => $entity];
}

$scope = [1, 2, 3];
$dev   = ['serial' => 'S1', 'mac' => 'aabbccddee01', 'name' => 'd1', 'ip_address' => ''];

// serial hit
$l = new Lk(); $l->serial['S1'] = [owner(10, 2)];
$d = (new Resolver($l, MIST))->decide($dev, true, NE, $scope);
check('serial hit inside the scope links', $d['action'] === 'update' && $d['items_id'] === 10 && $d['state'] === State::LINKED);

$l = new Lk(); $l->serial['S1'] = [owner(10, 9)];
$d = (new Resolver($l, MIST))->decide($dev, true, NE, $scope);
check('serial hit OUTSIDE the scope -> review/other_entity, nothing written', $d['action'] === 'none' && $d['state'] === State::REVIEW && $d['reason'] === State::R_OTHER_ENTITY && $d['items_id'] === 0);

// mac hit
$l = new Lk(); $l->mac['aabbccddee01'] = [owner(11, 9)];
$d = (new Resolver($l, MIST))->decide($dev, true, NE, $scope);
check('MAC hit outside the scope -> review/other_entity', $d['state'] === State::REVIEW && $d['reason'] === State::R_OTHER_ENTITY && $d['action'] === 'none');

// stored link left the scope: keep the link
$l = new Lk(); $l->live[NE . '#12'] = 'live'; $l->owners[NE . '#12'] = owner(12, 9, true, MIST);
$d = (new Resolver($l, MIST))->decide($dev + ['itemtype' => NE, 'items_id' => 12, 'match_source' => State::S_CREATED], true, NE, $scope);
check('stored link whose asset left the scope -> review/other_entity, link kept, no write', $d['action'] === 'none' && $d['reason'] === State::R_OTHER_ENTITY && $d['itemtype'] === NE && $d['items_id'] === 12);

// manual pin is a human decision (rights were checked when pinning)
$l = new Lk(); $l->live[NE . '#13'] = 'live'; $l->owners[NE . '#13'] = owner(13, 9, true, MIST);
$d = (new Resolver($l, MIST))->decide($dev + ['itemtype' => NE, 'items_id' => 13, 'is_manual' => 1, 'match_source' => State::S_MANUAL], true, NE, $scope);
check('manual pin is not blocked by the scope rule', $d['action'] === 'update' && $d['items_id'] === 13);

// no scope = old behaviour
$l = new Lk(); $l->serial['S1'] = [owner(10, 99)];
$d = (new Resolver($l, MIST))->decide($dev, true, NE);
check('null scope keeps the previous behaviour', $d['action'] === 'update' && $d['items_id'] === 10);

// owner without an entity (older fakes / owner() null fallback) is not flagged
$l = new Lk(); $l->serial['S1'] = [['itemtype' => NE, 'items_id' => 10, 'is_dynamic' => false, 'autoupdatesystems_id' => 0]];
$d = (new Resolver($l, MIST))->decide($dev, true, NE, $scope);
check('owner without entities_id is treated as in scope', $d['action'] === 'update');

// unmapped site still wins
$l = new Lk(); $l->serial['S1'] = [owner(10, 9)];
$d = (new Resolver($l, MIST))->decide($dev, false, NE, $scope);
check('unmapped site is decided before any asset is looked at', $d['state'] === State::SITE_UNMAPPED);

check('reason label exists for other_entity', isset(State::reasonLabels()[State::R_OTHER_ENTITY]) && in_array(State::R_OTHER_ENTITY, State::REASONS, true));

// out of scope AND another source: the entity reason wins (pins the order of the two checks)
$l = new Lk(); $l->live[NE . '#12'] = 'live'; $l->owners[NE . '#12'] = owner(12, 9, true, 99);
$d = (new Resolver($l, MIST))->decide($dev + ['itemtype' => NE, 'items_id' => 12, 'match_source' => State::S_CREATED], true, NE, $scope);
check('stored link out of scope AND other source -> other_entity', $d['action'] === 'none' && $d['reason'] === State::R_OTHER_ENTITY);
$l = new Lk(); $l->serial['S1'] = [owner(12, 9, true, 99)];
$d = (new Resolver($l, MIST))->decide($dev, true, NE, $scope);
check('serial hit out of scope AND other source -> other_entity', $d['action'] === 'none' && $d['reason'] === State::R_OTHER_ENTITY);

done();
