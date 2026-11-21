<?php

require __DIR__ . '/bootstrap.php';
load_src(
    'State', 'EntityScope', 'Assets/FieldCatalog', 'Assets/ItemtypeMap',
    'Mist/ClientException', 'Mist/MistSource', 'Mist/Parsers',
    'Matching/AssetLookup', 'Matching/Resolver',
    'Assets/AssetPlanner', 'Assets/AssetGateway', 'Assets/AssetWriteException',
    'Sync/SiteStore', 'Sync/DeviceStore', 'Sync/DeviceSync'
);

use GlpiPlugin\Mist\Assets\AssetGateway;
use GlpiPlugin\Mist\Assets\AssetWriteException;
use GlpiPlugin\Mist\Assets\FieldCatalog;
use GlpiPlugin\Mist\Matching\AssetLookup;
use GlpiPlugin\Mist\Matching\Resolver;
use GlpiPlugin\Mist\Mist\ClientException;
use GlpiPlugin\Mist\Mist\MistSource;
use GlpiPlugin\Mist\State;
use GlpiPlugin\Mist\Sync\DeviceStore;
use GlpiPlugin\Mist\Sync\DeviceSync;
use GlpiPlugin\Mist\Sync\SiteStore;

const MIST = 7;
const NE = 'NetworkEquipment';
const W = 'Glpi\\CustomAsset\\WirelessAsset';

final class Src implements MistSource
{
    public bool $fail_inventory = false;
    public array $inv = [];
    public array $st = [];
    public array $si = [['id' => 's1', 'name' => 'HQ'], ['id' => 's2', 'name' => 'Branch']];
    public function sites(): array { return $this->si; }
    public function inventory(): array { if ($this->fail_inventory) { throw new ClientException('Mist page 2 failed'); } return $this->inv; }
    public function stats(): array { return $this->st; }
}
final class Sites implements SiteStore
{
    public array $map = ['s1' => ['entities_id' => 3, 'is_mapped' => true, 'locations_id' => 8, 'is_missing' => false], 's2' => ['entities_id' => 0, 'is_mapped' => false, 'locations_id' => 0, 'is_missing' => false]];
    public int $writes = 0;
    public function upsert(array $sites, string $now): void { $this->writes++; }
    public function markMissing(array $seen, string $now): void { $this->writes++; }
    public function mapping(): array { return $this->map; }
}
final class Devs implements DeviceStore
{
    public array $rows = [];
    public array $missingCalls = [];
    public function all(): array { return $this->rows; }
    public function save(array $row): void { $this->rows[$row['device_key']] = $row; }
    public function markMissing(array $seen, string $now): int { $this->missingCalls[] = $seen; return 0; }
}
final class Lk implements AssetLookup
{
    public array $serial = [];
    public array $live = [];
    public array $owners = [];
    public function bySerial(string $s): array { return $this->serial[$s] ?? []; }
    public function byMac(string $m): array { return []; }
    public function nameOrIpTaken(string $n, string $i): bool { return false; }
    public function linkState(string $t, int $id): string { return $this->live["{$t}#{$id}"] ?? 'gone'; }
    public function owner(string $t, int $id): ?array { return $this->owners["{$t}#{$id}"] ?? null; }
}
final class Gw implements AssetGateway
{
    public array $calls = [];
    public array $assets = [];   // "T#id" => ['values' => [...], 'locked' => [...]]
    public int $next = 100;
    public array $failCreate = [];
    public bool $failUpdate = false;
    public array $throwCurrent = [];   // item ids whose current() throws RuntimeException
    public function current(string $t, int $id): array { if (in_array($id, $this->throwCurrent, true)) { throw new \RuntimeException('boom'); } return $this->assets["{$t}#{$id}"]; }
    public function create(string $t, array $base, array $write): int
    {
        if (in_array($base['serial'], $this->failCreate, true)) { throw new AssetWriteException('mandatory field missing'); }
        $id = $this->next++;
        $this->calls[] = ['create', $t, $base, $write];
        $this->assets["{$t}#{$id}"] = ['values' => $write, 'locked' => []];
        return $id;
    }
    public function update(string $t, int $id, array $write, bool $own): void
    {
        $this->calls[] = ['update', $t, $id, $write, $own];
        if ($this->failUpdate) { throw new AssetWriteException('update refused'); }
        $this->assets["{$t}#{$id}"]['values'] = $write + $this->assets["{$t}#{$id}"]['values'];
    }
    public function lock(string $t, int $id, array $keys): void
    {
        $this->calls[] = ['lock', $t, $id, $keys];
        $this->assets["{$t}#{$id}"]['locked'] = array_values(array_unique(array_merge($this->assets["{$t}#{$id}"]['locked'], $keys)));
    }
    public function unlock(string $t, int $id, array $keys): void { $this->calls[] = ['unlock', $t, $id, $keys]; }
}

function inv(string $n, string $type, string $site, string $serial): array
{
    return ['id' => "id-{$n}", 'mac' => sprintf('aabbccddee%02d', (int) $n), 'serial' => $serial, 'model' => $type === 'ap' ? 'AP43' : 'EX4100-24P', 'type' => $type, 'name' => "dev{$n}", 'site_id' => $site, 'connected' => true];
}
function make(Src $s, Sites $si, Devs $d, Lk $l, Gw $g, array $enabled = FieldCatalog::DEFAULT_ENABLED): DeviceSync
{
    return new DeviceSync($s, $si, $d, new Resolver($l, MIST), $g,
        static fn (string $type) => ['ap' => W, 'switch' => NE, 'gateway' => ''][$type] ?? '',
        static fn (string $itemtype) => FieldCatalog::KEYS,
        $enabled,
        1,                 // connection entity
        [1, 2, 3, 4, 5]);  // connection scope
}

// --- partial pull changes nothing (Review Focus 3)
$s = new Src(); $si = new Sites(); $d = new Devs(); $l = new Lk(); $g = new Gw();
$s->inv = [inv('1', 'switch', 's1', 'S1')];
$s->fail_inventory = true;
try {
    make($s, $si, $d, $l, $g)->run('2026-10-03 10:00:00');
    check('partial pull changes nothing', false);
} catch (ClientException $e) {
    check('partial pull changes nothing', $si->writes === 0 && $d->rows === [] && $g->calls === [] && $d->missingCalls === []);
}

// --- create, unmapped site, itemtype unset
$s = new Src(); $si = new Sites(); $d = new Devs(); $l = new Lk(); $g = new Gw();
$s->inv = [inv('1', 'switch', 's1', 'S1'), inv('2', 'ap', 's2', 'A2'), inv('3', 'gateway', 's1', 'G3')];
$s->st  = [['id' => 'id-1', 'ip' => '10.0.0.1', 'version' => '24.4R1', 'status' => 'connected']];
$c = make($s, $si, $d, $l, $g)->run('2026-10-03 10:00:00');
check('create on a mapped site', $g->calls[0][0] === 'create' && $g->calls[0][1] === NE);
check('create base uses the site map entity/location and serial', $g->calls[0][2] === ['entities_id' => 3, 'locations_id' => 8, 'serial' => 'S1', 'model' => 'EX4100-24P']);
check('create writes location from the site map', ($g->calls[0][3]['location'] ?? null) === '8');
check('created row linked', $d->rows['id-1']['match_state'] === State::LINKED && $d->rows['id-1']['items_id'] === 100 && $d->rows['id-1']['match_source'] === State::S_CREATED);
check('unmapped site writes nothing', $d->rows['id-2']['match_state'] === State::SITE_UNMAPPED && count(array_filter($g->calls, static fn ($x) => ($x[2]['serial'] ?? '') === 'A2')) === 0);
check('type without itemtype -> review/itemtype_unset', $d->rows['id-3']['match_state'] === State::REVIEW && $d->rows['id-3']['review_reason'] === State::R_ITEMTYPE_UNSET);
check('counts', $c['created'] === 1 && $c['site_unmapped'] === 1 && $c['review'] === 1 && $c['fetched'] === 3 && $c['sites'] === 2);
check('missing marked after a complete pull, with every seen key', $d->missingCalls === [['id-1', 'id-2', 'id-3']]);

// --- second run on the created asset: nothing changed -> no update call
$l->live[NE . '#100'] = 'live';
$l->owners[NE . '#100'] = ['itemtype' => NE, 'items_id' => 100, 'is_dynamic' => true, 'autoupdatesystems_id' => MIST];
$g->calls = [];
$c = make($s, $si, $d, $l, $g)->run('2026-10-03 12:00:00');
check('unchanged asset -> no write', array_filter($g->calls, static fn ($x) => $x[0] === 'update') === [] && $c['unchanged'] === 1);

// --- adoption of a manual switch, then the next sync keeps the human name
$s = new Src(); $si = new Sites(); $d = new Devs(); $l = new Lk(); $g = new Gw();
$s->inv = [inv('5', 'switch', 's1', 'S5')];
$l->serial['S5'] = [['itemtype' => NE, 'items_id' => 55, 'is_dynamic' => false, 'autoupdatesystems_id' => 0]];
$l->live[NE . '#55'] = 'live';
$l->owners[NE . '#55'] = ['itemtype' => NE, 'items_id' => 55, 'is_dynamic' => false, 'autoupdatesystems_id' => 0];
$g->assets[NE . '#55'] = ['values' => ['name' => 'SW Lobby', 'model' => '', 'type' => 'Switch', 'network' => '', 'firmware' => '', 'location' => '', '_entities_id' => '3'], 'locked' => []];
$c = make($s, $si, $d, $l, $g)->run('2026-10-03 10:00:00');
$upd = array_values(array_filter($g->calls, static fn ($x) => $x[0] === 'update'));
check('adoption takes ownership and fills empty fields only', $upd[0][2] === 55 && $upd[0][4] === true && !isset($upd[0][3]['name']) && $upd[0][3]['model'] === 'EX4100-24P');
check('adoption locks the differing name', in_array(['lock', NE, 55, ['name']], $g->calls, true));
check('adoption diff stored', ($d->rows['id-5']['adoption_diff']['name']['glpi'] ?? '') === 'SW Lobby' && $d->rows['id-5']['is_adopted'] === 1);
check('adopted count', $c['adopted'] === 1);
// next run: asset now ours
$l->owners[NE . '#55'] = ['itemtype' => NE, 'items_id' => 55, 'is_dynamic' => true, 'autoupdatesystems_id' => MIST];
$g->calls = [];
make($s, $si, $d, $l, $g)->run('2026-10-03 11:00:00');
$upd = array_values(array_filter($g->calls, static fn ($x) => $x[0] === 'update'));
check('second sync leaves adopted value', $upd === [] || !isset($upd[0][3]['name']));
check('second sync keeps the stored adoption diff', ($d->rows['id-5']['adoption_diff']['name']['glpi'] ?? '') === 'SW Lobby' && $d->rows['id-5']['is_adopted'] === 1);

// --- write failure -> pending, others continue
$s = new Src(); $si = new Sites(); $d = new Devs(); $l = new Lk(); $g = new Gw();
$s->inv = [inv('7', 'switch', 's1', 'BAD'), inv('8', 'switch', 's1', 'S8')];
$g->failCreate = ['BAD'];
$c = make($s, $si, $d, $l, $g)->run('2026-10-03 10:00:00');
check('failed write -> pending with message', $d->rows['id-7']['match_state'] === State::PENDING && str_contains($d->rows['id-7']['last_error'], 'mandatory'));
check('other devices still processed', $d->rows['id-8']['match_state'] === State::LINKED && $c['pending'] === 1 && $c['created'] === 1);

// --- asset left in the old entity -> entity signal, persists across runs, never moves the asset
$s = new Src(); $si = new Sites(); $d = new Devs(); $l = new Lk(); $g = new Gw();
$si->map['s3'] = ['entities_id' => 4, 'is_mapped' => true, 'locations_id' => 0, 'is_missing' => false];
$s->inv = [inv('9', 'switch', 's3', 'S9')];
$d->rows['id-9'] = ['device_key' => 'id-9', 'site_key' => 's1', 'itemtype' => NE, 'items_id' => 90, 'match_state' => State::LINKED, 'match_source' => State::S_CREATED, 'is_manual' => 0, 'is_adopted' => 0, 'adoption_diff' => [], 'signals' => [], 'review_reason' => '', 'last_error' => ''];
$l->live[NE . '#90'] = 'live';
$l->owners[NE . '#90'] = ['itemtype' => NE, 'items_id' => 90, 'is_dynamic' => true, 'autoupdatesystems_id' => MIST];
$g->assets[NE . '#90'] = ['values' => ['name' => 'dev9', 'model' => 'EX4100-24P', 'type' => 'Switch', 'network' => '', 'firmware' => '', 'location' => '', '_entities_id' => '2'], 'locked' => []];
make($s, $si, $d, $l, $g)->run('2026-10-03 10:00:00');
check('entity mismatch becomes a signal', ($d->rows['id-9']['signals']['entity'] ?? null) === ['glpi' => '2', 'mist' => '4']);
check('entity signal never re-creates or moves the asset', array_filter($g->calls, static fn ($x) => $x[0] === 'create') === []);
make($s, $si, $d, $l, $g)->run('2026-10-03 11:00:00');
check('entity signal still present on the next run', isset($d->rows['id-9']['signals']['entity']));
$g->assets[NE . '#90']['values']['_entities_id'] = '4';
make($s, $si, $d, $l, $g)->run('2026-10-03 12:00:00');
check('entity signal clears once the entity matches', !isset($d->rows['id-9']['signals']['entity']));

// --- lock before ownership; a failing update keeps the adoption record
$s = new Src(); $si = new Sites(); $d = new Devs(); $l = new Lk(); $g = new Gw();
$s->inv = [inv('5', 'switch', 's1', 'S5')];
$l->serial['S5'] = [['itemtype' => NE, 'items_id' => 55, 'is_dynamic' => false, 'autoupdatesystems_id' => 0]];
$l->live[NE . '#55'] = 'live';
$l->owners[NE . '#55'] = ['itemtype' => NE, 'items_id' => 55, 'is_dynamic' => false, 'autoupdatesystems_id' => 0];
$g->assets[NE . '#55'] = ['values' => ['name' => 'SW Lobby', 'model' => '', 'type' => 'Switch', 'network' => '', 'firmware' => '', 'location' => '', '_entities_id' => '3'], 'locked' => []];
$g->failUpdate = true;
$c = make($s, $si, $d, $l, $g)->run('2026-10-03 10:00:00');
$kinds = array_column($g->calls, 0);
check('lock happens before the ownership update', array_search('lock', $kinds, true) !== false && array_search('lock', $kinds, true) < array_search('update', $kinds, true));
check('failed adoption update -> pending, diff and flag kept, adopted asset still linked',
    $d->rows['id-5']['match_state'] === State::PENDING && isset($d->rows['id-5']['adoption_diff']['name']) && $d->rows['id-5']['is_adopted'] === 1 && $d->rows['id-5']['items_id'] === 55 && $c['pending'] === 1);

// --- any Throwable is a per-device failure, the run completes
$s = new Src(); $si = new Sites(); $d = new Devs(); $l = new Lk(); $g = new Gw();
$s->inv = [inv('6', 'switch', 's1', 'S6'), inv('8', 'switch', 's1', 'S8')];
$d->rows['id-6'] = ['device_key' => 'id-6', 'site_key' => 's1', 'itemtype' => NE, 'items_id' => 60, 'match_state' => State::LINKED, 'match_source' => State::S_CREATED, 'is_manual' => 0, 'is_adopted' => 0, 'adoption_diff' => [], 'signals' => [], 'review_reason' => '', 'last_error' => ''];
$l->live[NE . '#60'] = 'live';
$l->owners[NE . '#60'] = ['itemtype' => NE, 'items_id' => 60, 'is_dynamic' => true, 'autoupdatesystems_id' => MIST];
$g->throwCurrent = [60];
$c = make($s, $si, $d, $l, $g)->run('2026-10-03 10:00:00');
check('RuntimeException -> that device pending, link kept', $d->rows['id-6']['match_state'] === State::PENDING && $d->rows['id-6']['items_id'] === 60 && str_contains($d->rows['id-6']['last_error'], 'boom'));
check('next device still created and missing still marked', $d->rows['id-8']['match_state'] === State::LINKED && $d->missingCalls === [['id-6', 'id-8']]);
// --- entity stamping (D27) and scope (D26)
$s = new Src(); $si = new Sites(); $d = new Devs(); $l = new Lk(); $g = new Gw();
$s->inv = [inv('1', 'switch', 's1', 'S1'), inv('2', 'ap', 's2', 'A2')];
make($s, $si, $d, $l, $g)->run('2026-10-07 10:00:00');
check('row on a mapped site takes the site entity', $d->rows['id-1']['entities_id'] === 3);
check('row on an unmapped site takes the connection entity, not root', $d->rows['id-2']['entities_id'] === 1);

$s = new Src(); $si = new Sites(); $d = new Devs(); $l = new Lk(); $g = new Gw();
$si->map['s1'] = ['entities_id' => 9, 'is_mapped' => true, 'locations_id' => 8, 'is_missing' => false];   // drifted outside the scope
$s->inv = [inv('1', 'switch', 's1', 'S1')];
$c = make($s, $si, $d, $l, $g)->run('2026-10-07 10:00:00');
check('a site mapped outside the connection scope is treated as unmapped: nothing written', $g->calls === [] && $d->rows['id-1']['match_state'] === State::SITE_UNMAPPED && $c['site_unmapped'] === 1);
check('and the row falls back to the connection entity', $d->rows['id-1']['entities_id'] === 1);

$s = new Src(); $si = new Sites(); $d = new Devs(); $l = new Lk(); $g = new Gw();
$s->inv = [inv('1', 'switch', 's1', 'S1')];
$l->serial['S1'] = [['itemtype' => NE, 'items_id' => 55, 'is_dynamic' => false, 'autoupdatesystems_id' => 0, 'entities_id' => 9]];
$c = make($s, $si, $d, $l, $g)->run('2026-10-07 10:00:00');
check('serial hit on an asset of another company -> review/other_entity, no create, no update', $d->rows['id-1']['review_reason'] === State::R_OTHER_ENTITY && $g->calls === [] && $c['review'] === 1);

done();
