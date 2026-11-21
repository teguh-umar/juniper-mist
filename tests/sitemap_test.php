<?php

require __DIR__ . '/bootstrap.php';
load_src('SiteMap');

use GlpiPlugin\Mist\SiteMap;

$allowed = [0, 3, 4];
$r = SiteMap::sanitize([
    's1'    => ['entities_id' => '3', 'locations_id' => '8'],
    's2'    => ['entities_id' => '-1', 'locations_id' => '8'],
    's3'    => ['entities_id' => '-4', 'locations_id' => 'x'],
    's4'    => ['entities_id' => '9', 'locations_id' => '1'],
    'bogus' => ['entities_id' => '3', 'locations_id' => '1'],
], ['s1', 's2', 's3', 's4'], $allowed, static fn (): bool => true);
check('mapped site kept', $r['map']['s1'] === ['entities_id' => 3, 'is_mapped' => true, 'locations_id' => 8]);
check('-1 = unmapped, location cleared', $r['map']['s2'] === ['entities_id' => 0, 'is_mapped' => false, 'locations_id' => 0]);
check('negatives and junk become unmapped', $r['map']['s3'] === ['entities_id' => 0, 'is_mapped' => false, 'locations_id' => 0]);
check('entity outside the allowed targets is rejected and NOT saved', !isset($r['map']['s4']) && $r['rejected'] === ['s4']);
check('unknown site keys dropped', !isset($r['map']['bogus']) && !in_array('bogus', $r['rejected'], true));
$r = SiteMap::sanitize(['root' => ['entities_id' => '0', 'locations_id' => '0'], 'none' => ['locations_id' => '0']], ['root', 'none'], [0, 3], static fn (): bool => true);
check('entity 0 is the ROOT entity: mapped when allowed', $r['map']['root'] === ['entities_id' => 0, 'is_mapped' => true, 'locations_id' => 0]);
check('a site posted without an entity is unmapped (never root by accident)', $r['map']['none'] === ['entities_id' => 0, 'is_mapped' => false, 'locations_id' => 0]);
$r = SiteMap::sanitize(['root' => ['entities_id' => '0', 'locations_id' => '0']], ['root'], [3, 4], static fn (): bool => true);
check('root is rejected when it is not an allowed target (connection below root)', $r['map'] === [] && $r['rejected'] === ['root']);
$r = SiteMap::sanitize(['s1' => ['entities_id' => '3', 'locations_id' => '1']], ['s1'], [], static fn (): bool => true);
check('empty allowed list rejects every mapping', $r['map'] === [] && $r['rejected'] === ['s1']);

// Location visibility (D26): entity tree 1 -> 3 -> 4; locations: 8 in 3, 20 recursive in 1, 21 not recursive in 1, 30 in 9.
$locs = [8 => [3, false], 20 => [1, true], 21 => [1, false], 30 => [9, true]];
$anc  = [3 => [0, 1], 4 => [0, 1, 3]];
$vis  = static function (int $loc, int $ent) use ($locs, $anc): bool {
    if (!isset($locs[$loc])) {
        return false;
    }
    [$le, $rec] = $locs[$loc];
    return $le === $ent || ($rec && in_array($le, $anc[$ent] ?? [], true));
};
$r = SiteMap::sanitize([
    'a' => ['entities_id' => '3', 'locations_id' => '8'],
    'b' => ['entities_id' => '4', 'locations_id' => '20'],
    'c' => ['entities_id' => '4', 'locations_id' => '21'],
    'd' => ['entities_id' => '3', 'locations_id' => '30'],
    'e' => ['entities_id' => '4', 'locations_id' => '0'],
    'f' => ['entities_id' => '-1', 'locations_id' => '30'],
], ['a', 'b', 'c', 'd', 'e', 'f'], $allowed, $vis);
check('location in the target entity is kept', $r['map']['a'] === ['entities_id' => 3, 'is_mapped' => true, 'locations_id' => 8]);
check('recursive location of an ancestor is kept', $r['map']['b'] === ['entities_id' => 4, 'is_mapped' => true, 'locations_id' => 20]);
check('non-recursive ancestor location rejected, nothing saved', !isset($r['map']['c']) && in_array('c', $r['rejected'], true));
check('location of an unrelated entity rejected, nothing saved', !isset($r['map']['d']) && in_array('d', $r['rejected'], true));
check('location 0 is always fine', $r['map']['e'] === ['entities_id' => 4, 'is_mapped' => true, 'locations_id' => 0]);
check('unmapped site keeps location 0 and is not checked', $r['map']['f'] === ['entities_id' => 0, 'is_mapped' => false, 'locations_id' => 0] && $r['rejected'] === ['c', 'd']);

done();
