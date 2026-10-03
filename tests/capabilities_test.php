<?php

require __DIR__ . '/bootstrap.php';
load_src('Assets/FieldCatalog', 'Assets/Capabilities');

use GlpiPlugin\Mist\Assets\Capabilities as C;
use GlpiPlugin\Mist\Assets\FieldCatalog;

check('NetworkEquipment supports every field', C::supportedFor('NetworkEquipment', []) === FieldCatalog::KEYS);
$w = 'Glpi\CustomAsset\WirelessAsset';
check('custom with ports + components supports every field', C::supportedFor($w, [C::NETWORK_CAPACITY, C::DEVICES_CAPACITY]) === FieldCatalog::KEYS);
check('custom without network ports loses network', !in_array('network', C::supportedFor($w, [C::DEVICES_CAPACITY]), true));
check('custom without components loses firmware', !in_array('firmware', C::supportedFor($w, [C::NETWORK_CAPACITY]), true));
check('custom without either keeps the main fields', C::supportedFor($w, []) === ['name', 'model', 'type', 'location']);
check('unloadable itemtype supports nothing', C::supportedFor($w, null) === []);
check('reasons explain a missing capacity', isset(C::missingReasons($w, [])['network'], C::missingReasons($w, [])['firmware']));
check('no reasons when fully capable', C::missingReasons('NetworkEquipment', []) === []);

done();
