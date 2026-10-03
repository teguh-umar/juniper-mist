<?php

// Router for `php -S` in client_test.php: records the request, answers like Mist.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? (function_exists('getallheaders') ? (getallheaders()['Authorization'] ?? null) : null);
file_put_contents(getenv('MIST_STUB_LOG'), json_encode([
    'method' => $_SERVER['REQUEST_METHOD'],
    'path'   => $path,
    'query'  => $_GET,
    'auth'   => $auth,
]) . "\n", FILE_APPEND);

if ($auth !== 'Token GOODTOKEN') {
    http_response_code(401);
    header('Content-Type: application/json');
    echo '{"detail":"Invalid token."}';
    return true;
}
if ($path === '/api/v1/self') {
    header('Content-Type: application/json');
    echo '{"name":"t","privileges":[{"scope":"org","org_id":"o1","name":"ORG-A","role":"read"},{"scope":"orgsites","org_id":"o1","name":"ORG-A","role":"write"}]}';
    return true;
}
if ($path === '/api/v1/orgs/o1/inventory') {
    // Two pages of 2 + 1 rows with limit=2.
    $page = (int) ($_GET['page'] ?? 1);
    header('Content-Type: application/json');
    header('X-Page-Total: 3');
    echo $page === 1 ? '[{"id":"d1","mac":"aa"},{"id":"d2","mac":"bb"}]' : '[{"id":"d3","mac":"cc"}]';
    return true;
}
if ($path === '/api/v1/orgs/o1/sites') {
    header('Content-Type: application/json');
    echo '{"not":"a list"}';
    return true;
}
if ($path === '/api/v1/orgs/o1/stats/devices') {
    header('Content-Type: application/json');
    echo 'this is not json';
    return true;
}
if ($path === '/api/v1/orgs/capped/inventory') {
    // Claims 5 rows but serves 2 per page and stops after page 2 (Mist capping `limit`).
    $page = (int) ($_GET['page'] ?? 1);
    header('Content-Type: application/json');
    header('X-Page-Total: 5');
    echo $page <= 2 ? '[{"id":"c1"},{"id":"c2"}]' : '[]';
    return true;
}
if ($path === '/api/v1/orgs/emptyobj/inventory') {
    header('Content-Type: application/json');
    echo '{}';
    return true;
}
if ($path === '/api/v1/orgs/servercap/inventory') {
    // Server ignores limit and serves at most 2 rows per page; 5 in total.
    $page = (int) ($_GET['page'] ?? 1);
    header('Content-Type: application/json');
    header('X-Page-Total: 5');
    echo match ($page) { 1 => '[{"id":"s1"},{"id":"s2"}]', 2 => '[{"id":"s3"},{"id":"s4"}]', 3 => '[{"id":"s5"}]', default => '[]' };
    return true;
}http_response_code(404);
header('Content-Type: text/html');
echo "<!doctype html><html><body><h1>Not Found</h1></body></html>";
return true;
