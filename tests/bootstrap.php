<?php

// Offline test harness: no GLPI, no DB.
// Run one suite:  C:/php/php.exe tests/<name>_test.php
// Run all:        C:/php/php.exe tests/run_all.php
// Count results with an ANCHORED grep ('^PASS'), never a bare 'PASS' (hub §4).
error_reporting(E_ALL);
ini_set('display_errors', '1');
date_default_timezone_set('Asia/Jakarta');

define('MIST_ROOT', dirname(__DIR__));

// Real GLPI bit values (hub §7: invented values let a wrong mask pass).
foreach (['READ' => 1, 'UPDATE' => 2, 'CREATE' => 4, 'DELETE' => 8, 'PURGE' => 16] as $name => $value) {
    if (!defined($name)) {
        define($name, $value);
    }
}

$GLOBALS['__mist_pass'] = 0;
$GLOBALS['__mist_fail'] = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    if ($ok) {
        $GLOBALS['__mist_pass']++;
        echo "PASS {$label}\n";
        return;
    }
    $GLOBALS['__mist_fail']++;
    echo "FAIL {$label}" . ($detail !== '' ? " -- {$detail}" : '') . "\n";
}

function done(): void
{
    $pass = $GLOBALS['__mist_pass'];
    $fail = $GLOBALS['__mist_fail'];
    echo ($fail === 0 ? 'ALL PASS' : 'FAILED') . " ({$pass} passed, {$fail} failed)\n";
    exit($fail === 0 ? 0 : 1);
}

/** Load src files by path relative to src/, in order (no autoloader offline). */
function load_src(string ...$files): void
{
    foreach ($files as $f) {
        require_once MIST_ROOT . '/src/' . $f . '.php';
    }
}

if (!function_exists('__')) {
    function __($s, $d = null) { return $s; }
}
if (!function_exists('__s')) {
    function __s($s, $d = null) { return htmlspecialchars((string) $s, ENT_QUOTES); }
}
if (!function_exists('_n')) {
    function _n($s, $p, $n, $d = null) { return $n == 1 ? $s : $p; }
}
if (!function_exists('_sx')) {
    function _sx($ctx, $s, $d = null) { return htmlspecialchars((string) $s, ENT_QUOTES); }
}
if (!function_exists('htmlescape')) {
    function htmlescape($s) { return htmlspecialchars((string) $s, ENT_QUOTES); }
}
