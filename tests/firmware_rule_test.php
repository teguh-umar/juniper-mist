<?php

require __DIR__ . '/bootstrap.php';
load_src('Assets/AssetGateway', 'Assets/AssetWriteException', 'Assets/GlpiAssetGateway');

use GlpiPlugin\Mist\Assets\GlpiAssetGateway as G;

// One rule for writing and recognising Mist's own firmware row (else every sync adds a link).
$empty = G::firmwareDesignation('');
check('empty model -> designation starts with "Juniper "', str_starts_with($empty, 'Juniper '), $empty);
check('empty-model designation is recognised as Mist firmware', G::isMistFirmware($empty));
check('model AP43 -> "Juniper AP43"', G::firmwareDesignation('AP43') === 'Juniper AP43');
check('"Juniper AP43" is recognised', G::isMistFirmware('Juniper AP43'));
check('non-Juniper firmware is not recognised', !G::isMistFirmware('Cisco IOS') && !G::isMistFirmware('Juniper'));

done();
