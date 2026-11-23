<?php

require __DIR__ . '/bootstrap.php';

// Byte-identical to the canonical copies in …/GLPI plugin suite/shared/pgnsuite/ (hub §5).
// No line-ending normalisation on purpose: the file itself must be exact.
$expected = [
    'lib/pgnsuite/Menu.php'      => '34F40CBBFE14842972BB8806F6F0E9C8810D914FD57D2D1DD286033255CCCF88',
    'lib/pgnsuite/ConfigTab.php' => 'F94A80C1C813A951919A20D2521DE35B431F9C836BBCCE89BAC70E544D0B80FA',
    'lib/pgnsuite/AssetTab.php'  => 'F8629CCA6D141B1E9271686C8D7F9D65E4FC84E39CF07E85B10FBC849A0B2466',
];
foreach ($expected as $rel => $sha) {
    $path   = MIST_ROOT . '/' . $rel;
    $actual = is_file($path) ? strtoupper(hash_file('sha256', $path)) : 'missing';
    check("{$rel} is canonical", $actual === $sha, "got {$actual}");
}
$attr = (string) @file_get_contents(MIST_ROOT . '/.gitattributes');
check('.gitattributes keeps ConfigTab byte-exact', str_contains($attr, 'lib/pgnsuite/ConfigTab.php -text'));
check('.gitattributes keeps AssetTab byte-exact', str_contains($attr, 'lib/pgnsuite/AssetTab.php -text'));
check('.gitattributes keeps Menu byte-exact', str_contains($attr, 'lib/pgnsuite/Menu.php -text'));

done();
