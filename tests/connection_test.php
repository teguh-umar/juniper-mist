<?php

require __DIR__ . '/bootstrap.php';
// The local test PHP has no ext-mbstring (GLPI itself requires it on the VM).
if (!function_exists('mb_substr')) {
    function mb_substr(string $s, int $start, ?int $length = null): string { return implode('', array_slice(preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY), $start, $length)); }
}
load_src('ConnectionInput');

use GlpiPlugin\Mist\ConnectionInput;

$hosts  = ['api.mist.com', 'api.ac2.mist.com'];
$ok     = static fn (int $e): bool => in_array($e, [0, 1, 3], true);
$enc    = static fn (string $t): string => 'enc:' . $t;
$base   = ['name' => 'ORG-A', 'entities_id' => '1', 'mist_host' => 'api.ac2.mist.com', 'is_active' => '1'];

$r = ConnectionInput::sanitize($base, null, $ok, $enc, $hosts);
check('valid add has no errors', $r['errors'] === [], implode('; ', $r['errors']));
check('values carry name, entity, host, active', $r['values'] === ['name' => 'ORG-A', 'entities_id' => 1, 'mist_host' => 'api.ac2.mist.com', 'is_active' => 1]);
check('blank token keeps the stored one (key absent)', !array_key_exists('api_token', $r['values']));

$r = ConnectionInput::sanitize(['api_token' => '  abc123  '] + $base, null, $ok, $enc, $hosts);
check('new token trimmed and encrypted by the callback', ($r['values']['api_token'] ?? null) === 'enc:abc123');
$r = ConnectionInput::sanitize(['api_token' => 'Token abc123'] + $base, null, $ok, $enc, $hosts);
check('pasted "Token " prefix removed before encrypting', ($r['values']['api_token'] ?? null) === 'enc:abc123');
$r = ConnectionInput::sanitize(['api_token_clear' => '1', 'api_token' => 'x'] + $base, null, $ok, $enc, $hosts);
check('clear wins over a typed token', ($r['values']['api_token'] ?? null) === '');

$r = ConnectionInput::sanitize(['name' => '  '] + $base, null, $ok, $enc, $hosts);
check('empty name rejected', $r['errors'] !== [] && !isset($r['values']['name']));
$r = ConnectionInput::sanitize(['entities_id' => '7'] + $base, null, $ok, $enc, $hosts);
check('entity the user cannot access rejected (rule 6: never trust a posted entity)', $r['errors'] !== [] && !isset($r['values']['entities_id']));
$r = ConnectionInput::sanitize(['entities_id' => '0'] + $base, null, $ok, $enc, $hosts);
check('root may own a connection when the user can access it', $r['errors'] === [] && $r['values']['entities_id'] === 0);
$r = ConnectionInput::sanitize(['entities_id' => '-1'] + $base, null, $ok, $enc, $hosts);
check('negative entity rejected', $r['errors'] !== []);
$r = ConnectionInput::sanitize(['mist_host' => 'evil.example.com'] + $base, null, $ok, $enc, $hosts);
check('unknown host rejected', $r['errors'] !== [] && !isset($r['values']['mist_host']));
$r = ConnectionInput::sanitize(['is_active' => '0'] + $base, null, $ok, $enc, $hosts);
check('inactive stored as 0', $r['values']['is_active'] === 0);

$r = ConnectionInput::sanitize(['name' => 'Renamed'], ['name' => 'ORG-A', 'entities_id' => 3, 'mist_host' => 'api.mist.com'], $ok, $enc, $hosts);
check('update falls back to the stored entity and host', $r['errors'] === [] && $r['values']['entities_id'] === 3 && $r['values']['mist_host'] === 'api.mist.com');

$r = ConnectionInput::sanitize(['name' => 'Renamed'], ['name' => 'ORG-A', 'entities_id' => 3, 'mist_host' => 'api.mist.com', 'is_active' => 1], $ok, $enc, $hosts);
check('update without is_active keeps stored 1', $r['values']['is_active'] === 1);
$r = ConnectionInput::sanitize(['name' => 'Renamed'], ['name' => 'ORG-A', 'entities_id' => 3, 'mist_host' => 'api.mist.com', 'is_active' => 0], $ok, $enc, $hosts);
check('update without is_active keeps stored 0', $r['values']['is_active'] === 0);
$r = ConnectionInput::sanitize(['is_active' => '0'], ['name' => 'ORG-A', 'entities_id' => 3, 'mist_host' => 'api.mist.com', 'is_active' => 1], $ok, $enc, $hosts);
check('explicit 0 on update deactivates', $r['values']['is_active'] === 0);
$noact = $base;
unset($noact['is_active']);
$r = ConnectionInput::sanitize($noact, null, $ok, $enc, $hosts);
check('add without is_active defaults to 1', $r['values']['is_active'] === 1);

$src = (string) @file_get_contents(MIST_ROOT . '/src/Connection.php');
check('token encrypted with GLPIKey before it is stored', str_contains($src, '(new GLPIKey())->encrypt('));
check('token decrypted only by Connection::token()', substr_count($src, '->decrypt(') === 1);
check('entity of a posted connection is access-checked', str_contains($src, 'Session::haveAccessToEntity('));
check('create/update/purge follow plugin_mist_config UPDATE', substr_count($src, 'Session::haveRight(RightDefinition::CONFIG, UPDATE)') >= 3);
check('prepare() strips status columns a form must not write', (bool) preg_match('/\$managed = \[[^\]]*\]/', $src, $mm) && array_reduce(['org_key', 'org_name', 'token_roles', 'last_sync_at', 'last_sync_status', 'last_sync_counts'], static fn (bool $c, string $k): bool => $c && str_contains($mm[0], "'{$k}'"), true));
check('purge removes the cached sites and devices of this connection only', str_contains($src, 'function cleanDBonPurge') && str_contains($src, "'plugin_mist_connections_id' => \$this->getID()"));

$store = (string) @file_get_contents(MIST_ROOT . '/src/Sync/DbConnectionStore.php');
check('cron list is not entity-restricted', (bool) preg_match('/function active\(\).*?\}/s', $store, $m) && !str_contains($m[0], 'getEntitiesRestrictCriteria'));
check('session list is entity-restricted (rule 5)', (bool) preg_match('/function visible\(\).*?\}/s', $store, $m) && str_contains($m[0], 'getEntitiesRestrictCriteria('));
check('status writes are whitelisted (never the token or entity)', str_contains($store, 'STATUS_COLUMNS') && !str_contains($store, "'api_token'") );

done();
