<?php

require __DIR__ . '/bootstrap.php';
load_src('SiteMap');

use GlpiPlugin\Mist\SiteMap;

$allowed = [3, 4];
$r = SiteMap::sanitize([
    's1'    => ['entities_id' => '3', 'locations_id' => '8'],
    's2'    => ['entities_id' => '0', 'locations_id' => '8'],
    's3'    => ['entities_id' => '-4', 'locations_id' => 'x'],
    's4'    => ['entities_id' => '9', 'locations_id' => '1'],
    'bogus' => ['entities_id' => '3', 'locations_id' => '1'],
], ['s1', 's2', 's3', 's4'], $allowed);
check('mapped site kept', $r['map']['s1'] === ['entities_id' => 3, 'locations_id' => 8]);
check('entity 0 = unmapped, location cleared', $r['map']['s2'] === ['entities_id' => 0, 'locations_id' => 0]);
check('negatives and junk become 0', $r['map']['s3'] === ['entities_id' => 0, 'locations_id' => 0]);
check('entity outside the allowed targets is rejected and NOT saved', !isset($r['map']['s4']) && $r['rejected'] === ['s4']);
check('unknown site keys dropped', !isset($r['map']['bogus']) && !in_array('bogus', $r['rejected'], true));
$r = SiteMap::sanitize(['s1' => ['entities_id' => '3', 'locations_id' => '1']], ['s1'], []);
check('empty allowed list rejects every mapping', $r['map'] === [] && $r['rejected'] === ['s1']);

done();
