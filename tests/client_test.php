<?php

// Talks real HTTP (ext-curl) to a local stub. The offline PHP has curl unloaded, so this
// suite re-runs itself with it loaded.
if (!extension_loaded('curl')) {
    $ext = dirname(PHP_BINARY) . '/ext';
    passthru(escapeshellarg(PHP_BINARY) . ' -d extension_dir=' . escapeshellarg($ext) . ' -d extension=curl ' . escapeshellarg(__FILE__), $code);
    exit($code);
}

require __DIR__ . '/bootstrap.php';
load_src('Mist/ClientException', 'Mist/MistSource', 'Mist/LicenseSource', 'Mist/Client');

use GlpiPlugin\Mist\Mist\Client;
use GlpiPlugin\Mist\Mist\ClientException;

$src = (string) file_get_contents(MIST_ROOT . '/src/Mist/Client.php');
check('client does not depend on Guzzle', !str_contains($src, 'GuzzleHttp'));
check('client never sets a non-GET method', !preg_match('/CURLOPT_(POST|PUT|CUSTOMREQUEST|UPLOAD)/', $src));
$methods = array_map(static fn ($m) => $m->getName(), (new ReflectionClass(Client::class))->getMethods(ReflectionMethod::IS_PUBLIC));
check('client has no write methods', array_filter($methods, static fn ($m) => preg_match('/^(post|put|patch|delete|ack|update|create)/i', $m)) === []);

// proxyFromGlpi is pure.
check('no proxy configured = []', Client::proxyFromGlpi(['proxy_name' => '']) === []);
check('proxy host/port', Client::proxyFromGlpi(['proxy_name' => 'px', 'proxy_port' => '3128', 'proxy_user' => '']) === ['host' => 'px', 'port' => 3128]);

$port = 18500 + random_int(0, 499);
$log  = tempnam(sys_get_temp_dir(), 'mist');
$env  = array_merge(getenv(), ['MIST_STUB_LOG' => $log]);
$server = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__ . '/fixtures/mist_stub.php'],
    [1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']],
    $pipes,
    null,
    $env
);
for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
    usleep(100000);
}
$requests = static function () use ($log): array {
    return array_map(static fn ($l) => json_decode($l, true), array_filter(explode("\n", (string) file_get_contents($log))));
};

try {
    $base = "http://127.0.0.1:{$port}";
    $c = new Client($base, 'GOODTOKEN', 'o1', null, [], 10, 2);

    $self = $c->self();
    $privs = $c->orgPrivileges($self);
    check('self parsed', ($self['name'] ?? '') === 't');
    check('org privileges listed with roles', count($privs) === 2 && $privs[0]['role'] === 'read' && $privs[1]['role'] === 'write');

    file_put_contents($log, '');
    $rows = $c->inventory();
    $seen = $requests();
    check('inventory follows pages until a short page', count($rows) === 3 && $rows[2]['id'] === 'd3');
    check('pages requested with limit and page', ($seen[0]['query'] ?? []) === ['limit' => '2', 'page' => '1'] && ($seen[1]['query']['page'] ?? '') === '2');
    check('every request is GET', array_unique(array_column($seen, 'method')) === ['GET']);
    check('token sent as Authorization: Token', ($seen[0]['auth'] ?? '') === 'Token GOODTOKEN');

    try {
        $c->sites();
        check('JSON object where a list is expected is failure', false);
    } catch (ClientException $e) {
        check('JSON object where a list is expected is failure', str_contains($e->getMessage(), 'unexpected shape'));
    }
    try {
        $c->stats();
        check('non-JSON body is failure', false);
    } catch (ClientException $e) {
        check('non-JSON body is failure', str_contains($e->getMessage(), 'not JSON'));
    }
    try {
        (new Client($base, 'GOODTOKEN', 'nope', null, [], 10, 2))->inventory();
        check('html 404 is failure', false);
    } catch (ClientException $e) {
        check('html 404 is failure', str_contains($e->getMessage(), 'HTTP 404'));
    }
    try {
        (new Client($base, 'GOODTOKEN', 'capped', null, [], 10, 1000))->inventory();
        check('X-Page-Total not reached is failure', false);
    } catch (ClientException $e) {
        check('X-Page-Total not reached is failure', str_contains($e->getMessage(), 'partial list'));
    }
    $capped = (new Client($base, 'GOODTOKEN', 'servercap', null, [], 10, 1000))->inventory();
    check('server-capped short non-empty pages keep paging to X-Page-Total', count($capped) === 5 && $capped[4]['id'] === 's5');
    try {
        (new Client($base, 'GOODTOKEN', 'emptyobj', null, [], 10, 2))->inventory();
        check('{} where a list is expected is failure', false);
    } catch (ClientException $e) {
        check('{} where a list is expected is failure', str_contains($e->getMessage(), 'unexpected shape'));
    }
    try {
        (new Client($base, 'BADSECRET', 'o1', null, [], 10, 2))->self();
        check('401 is failure', false);
    } catch (ClientException $e) {
        check('401 is failure with Mist detail', str_contains($e->getMessage(), '401') && str_contains($e->getMessage(), 'Invalid token'));
        check('token never in message', !str_contains($e->getMessage(), 'BADSECRET'));
    }
} finally {
    proc_terminate($server);
    proc_close($server);
    @unlink($log);
}

try {
    (new Client("http://127.0.0.1:{$port}", 'GOODTOKEN', 'o1', null, [], 2, 2))->self();
    check('connection failure throws ClientException', false);
} catch (ClientException $e) {
    check('connection failure throws ClientException without token', !str_contains($e->getMessage(), 'GOODTOKEN'));
}

try {
    (new Client('', 'GOODTOKEN', 'o1'))->inventory();
    check('missing host is failure', false);
} catch (ClientException $e) {
    check('missing host is failure', str_contains($e->getMessage(), 'not configured'));
}
try {
    (new Client("http://127.0.0.1:{$port}", 'GOODTOKEN', ''))->inventory();
    check('missing org is failure', false);
} catch (ClientException $e) {
    check('missing org is failure', str_contains($e->getMessage(), 'organisation'));
}

// Redaction: messages built from transport errors / Mist bodies must not leak the token.
$boom = static function (string $url, array $headers, array $proxy): array {
    throw new \RuntimeException('boom Token SECRET123 at host');
};
try {
    (new Client('h', 'SECRET123', 'o1', $boom))->self();
    check('transport exception is failure', false);
} catch (ClientException $e) {
    check('transport exception message has no token', !str_contains($e->getMessage(), 'SECRET123'));
}
$leaky = static fn (string $url, array $headers, array $proxy): array => ['status' => 401, 'body' => '{"detail":"bad token SECRET123"}', 'headers' => []];
try {
    (new Client('h', 'SECRET123', 'o1', $leaky))->self();
    check('401 with leaky body is failure', false);
} catch (ClientException $e) {
    check('401 message has no token but keeps status', !str_contains($e->getMessage(), 'SECRET123') && str_contains($e->getMessage(), '401'));
}


// Licence endpoints (callable transport, no HTTP).
$seen = [];
$lic_transport = static function (string $url, array $headers, array $proxy) use (&$seen): array {
    $seen[] = [$url, $headers['Authorization'] ?? ''];
    $body = str_contains($url, '/licenses/usages') ? '[{"site_id":"site-1","num_devices":1,"usages":{},"num_aps":1,"num_switches":0}]' : '{"summary":{"SUB-MAN":1},"licenses":[]}';
    return ['status' => 200, 'body' => $body, 'headers' => []];
};
$lc = new Client('h.example', 'TOK', 'ORG', $lic_transport);
check('licences() reads the org licenses path with the token', is_array($lc->licenses()) && $seen[0][0] === 'https://h.example/api/v1/orgs/ORG/licenses' && $seen[0][1] === 'Token TOK');
check('licenseUsages() reads the usages path', count($lc->licenseUsages()) === 1 && str_starts_with($seen[1][0], 'https://h.example/api/v1/orgs/ORG/licenses/usages'));
check('client implements LicenseSource', $lc instanceof \GlpiPlugin\Mist\Mist\LicenseSource);
$denied = static fn (string $url, array $headers, array $proxy): array => ['status' => 403, 'body' => '{"detail":"no TOK access"}', 'headers' => []];
try {
    (new Client('h.example', 'TOK', 'ORG', $denied))->licenses();
    check('licences 403 is a failure', false);
} catch (ClientException $e) {
    check('licences 403 keeps status, hides token', str_contains($e->getMessage(), '403') && !str_contains($e->getMessage(), 'TOK'));
}
$listy = static fn (string $url, array $headers, array $proxy): array => ['status' => 200, 'body' => '[1,2]', 'headers' => []];
try {
    (new Client('h.example', 'TOK', 'ORG', $listy))->licenses();
    check('licences list-shaped body is rejected', false);
} catch (ClientException $e) {
    check('licences list-shaped body is rejected', true);
}


// The org id must not leak through error text (spec anti-goal), only the token was redacted before.
$org_leak = static fn (string $url, array $headers, array $proxy): array => ['status' => 403, 'body' => '{"detail":"nope"}', 'headers' => []];
try {
    (new Client('h.example', 'TOK', 'org-7f3a-uuid', $org_leak))->licenses();
    check('403 with an org id in the path is a failure', false);
} catch (ClientException $e) {
    check('error text hides the org id but keeps the path shape', !str_contains($e->getMessage(), 'org-7f3a-uuid') && str_contains($e->getMessage(), '/api/v1/orgs/{org}/licenses') && str_contains($e->getMessage(), '403'));
}

// An organisation with nothing to report may answer {}: that is an empty set, not an unexpected shape.
$empty_obj = static fn (string $url, array $headers, array $proxy): array => ['status' => 200, 'body' => '{}', 'headers' => []];
check('licences: {} is accepted as an empty answer', (new Client('h.example', 'TOK', 'ORG', $empty_obj))->licenses() === []);

done();
