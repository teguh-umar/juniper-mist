<?php

require __DIR__ . '/bootstrap.php';
load_src('SiteMap');

use GlpiPlugin\Mist\SiteMap;

$r = SiteMap::sanitize([
    's1'    => ['entities_id' => '3', 'locations_id' => '8'],
    's2'    => ['entities_id' => '0', 'locations_id' => '8'],
    's3'    => ['entities_id' => '-4', 'locations_id' => 'x'],
    'bogus' => ['entities_id' => '9', 'locations_id' => '1'],
], ['s1', 's2', 's3']);
check('mapped site kept', $r['s1'] === ['entities_id' => 3, 'locations_id' => 8]);
check('entity 0 = unmapped, location cleared', $r['s2'] === ['entities_id' => 0, 'locations_id' => 0]);
check('negatives and junk become 0', $r['s3'] === ['entities_id' => 0, 'locations_id' => 0]);
check('unknown site keys dropped', !isset($r['bogus']));

done();
