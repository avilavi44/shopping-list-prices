<?php

/**
 * Walks the whole connector the way claude.ai does: discovery, client registration, the sign-in page with PKCE,
 * the token exchange, MCP initialize, tools/list, every tool, a refresh, and the refusals (no token, wrong
 * password, a code used twice, an unknown callback). Runs against a local server or the live one.
 *
 *     PASSWORD=... php tests/e2e.php http://127.0.0.1:8099
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8099', '/');
$password = getenv('PASSWORD') ?: exit("Set PASSWORD.\n");
$failures = 0;

function http(string $method, string $url, array $headers = [], ?string $body = null): array
{
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers), 'content' => $body ?? '', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 60]]);
    $text = @file_get_contents($url, false, $ctx);
    $status = 0;
    $out = [];
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+ (\d+)#', $line, $m)) {
            $status = (int) $m[1];
        } elseif (str_contains($line, ':')) {
            [$k, $v] = explode(':', $line, 2);
            $out[strtolower(trim($k))] = trim($v);
        }
    }

    return [$status, $out, $text === false ? '' : $text];
}

function check(bool $ok, string $what): void
{
    global $failures;
    echo ($ok ? '  ok   ' : '  FAIL ').$what."\n";
    $failures += $ok ? 0 : 1;
}

function form(array $fields): string
{
    return http_build_query($fields);
}

$formHeader = ['Content-Type: application/x-www-form-urlencoded'];
$jsonHeader = ['Content-Type: application/json', 'Accept: application/json, text/event-stream'];

echo "Discovery\n";
[$s, $h] = http('POST', "$base/mcp", $jsonHeader, '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}');
check($s === 401 && str_contains($h['www-authenticate'] ?? '', 'resource_metadata='), '/mcp without a token: 401 with resource_metadata');
[$s, , $b] = http('GET', "$base/.well-known/oauth-protected-resource/mcp");
$pr = json_decode($b, true);
check($s === 200 && ($pr['resource'] ?? '') === "$base/mcp", 'protected resource metadata');
[$s, , $b] = http('GET', "$base/.well-known/oauth-authorization-server");
$as = json_decode($b, true);
check($s === 200 && ($as['code_challenge_methods_supported'] ?? []) === ['S256'], 'authorization server metadata');

echo "Registration\n";
[$s, , $b] = http('POST', "$base/register", $jsonHeader, json_encode(['redirect_uris' => ['https://evil.example/cb']]));
check($s === 400, 'a foreign callback is refused');
$callback = 'https://claude.ai/api/mcp/auth_callback';
[$s, , $b] = http('POST', "$base/register", $jsonHeader, json_encode(['client_name' => 'Claude', 'redirect_uris' => [$callback], 'token_endpoint_auth_method' => 'none']));
$client = json_decode($b, true);
check($s === 201 && isset($client['client_id']), 'Claude\'s callback registers');
$clientId = $client['client_id'];

echo "Sign-in\n";
$verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
$challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
$query = http_build_query(['response_type' => 'code', 'client_id' => $clientId, 'redirect_uri' => $callback, 'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'state' => 'xyz', 'resource' => "$base/mcp"]);
[$s, , $page] = http('GET', "$base/authorize?$query");
check($s === 200 && preg_match('/name="request" value="([^"]+)"/', $page, $m), 'the sign-in page');
$request = html_entity_decode($m[1] ?? '');
[$s] = http('POST', "$base/authorize", $formHeader, form(['request' => $request, 'decision' => 'approve', 'password' => 'wrong-password']));
check($s === 422, 'a wrong password is refused');
[$s, $h] = http('POST', "$base/authorize", $formHeader, form(['request' => $request, 'decision' => 'approve', 'password' => $password]));
parse_str((string) parse_url($h['location'] ?? '', PHP_URL_QUERY), $back);
check($s === 302 && str_starts_with($h['location'] ?? '', $callback) && ($back['state'] ?? '') === 'xyz' && isset($back['code']), 'the right password sends a code to Claude');

echo "Tokens\n";
$exchange = ['grant_type' => 'authorization_code', 'code' => $back['code'] ?? '', 'redirect_uri' => $callback, 'client_id' => $clientId, 'code_verifier' => $verifier, 'resource' => "$base/mcp"];
[$s, , $b] = http('POST', "$base/token", $formHeader, form([...$exchange, 'code_verifier' => str_repeat('a', 50)]));
check($s === 400, 'a wrong code_verifier is refused (and the code is spent)');
// The code is spent now, so sign in again.
$signIn = function () use ($base, $query, $formHeader, $password) {
    [, , $page] = http('GET', "$base/authorize?$query");
    preg_match('/name="request" value="([^"]+)"/', $page, $m);
    [, $h] = http('POST', "$base/authorize", $formHeader, form(['request' => html_entity_decode($m[1]), 'decision' => 'approve', 'password' => $password]));
    parse_str((string) parse_url($h['location'] ?? '', PHP_URL_QUERY), $back);

    return $back['code'] ?? '';
};
$code = $signIn();
[$s, , $b] = http('POST', "$base/token", $formHeader, form([...$exchange, 'code' => $code]));
$first = json_decode($b, true);
check($s === 200 && isset($first['access_token'], $first['refresh_token']), 'the code gives tokens');
[$s] = http('POST', "$base/token", $formHeader, form([...$exchange, 'code' => $code]));
check($s === 400, 'a code works once');
[$s] = http('POST', "$base/mcp", [...$jsonHeader, 'Authorization: Bearer '.$first['access_token']], '{"jsonrpc":"2.0","id":1,"method":"ping"}');
check($s === 401, 'and its second use ends the connection it gave (a leaked code)');
[$s, , $b] = http('POST', "$base/token", $formHeader, form([...$exchange, 'code' => $signIn()]));
$tokens = json_decode($b, true);

echo "MCP\n";
$id = 0;
$rpc = function (string $method, array $params = []) use ($base, $jsonHeader, &$tokens, &$id) {
    [$s, , $b] = http('POST', "$base/mcp", [...$jsonHeader, 'Authorization: Bearer '.$tokens['access_token'], 'MCP-Protocol-Version: 2025-06-18'], json_encode(['jsonrpc' => '2.0', 'id' => ++$id, 'method' => $method, 'params' => (object) $params]));

    return [$s, json_decode($b, true)];
};
[$s, $r] = $rpc('initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'e2e', 'version' => '1']]);
check($s === 200 && ($r['result']['serverInfo']['name'] ?? '') === 'shopping-prices', 'initialize');
[$s, $r] = $rpc('tools/list');
$names = array_column($r['result']['tools'] ?? [], 'name');
sort($names);
check($names === ['compare_prices', 'data_status', 'find_stores', 'get_deals', 'price_basket', 'search_products'], 'six tools');

$call = function (string $name, array $args) use ($rpc) {
    $t = microtime(true);
    [$s, $r] = $rpc('tools/call', ['name' => $name, 'arguments' => (object) $args]);
    $ms = (int) ((microtime(true) - $t) * 1000);
    $text = $r['result']['content'][0]['text'] ?? '';

    return [$s, json_decode($text, true) ?? $text, $r['result']['isError'] ?? false, $ms];
};
[$s, $out, $err, $ms] = $call('data_status', []);
check($s === 200 && ! $err && ($out['stores'] ?? 0) > 100, "data_status: {$out['stores']} stores, prices from {$out['generated']} ({$ms} ms)");
[$s, $out, $err, $ms] = $call('search_products', ['query' => 'קוטג תנובה', 'limit' => 3]);
check(! $err && ($out['count'] ?? 0) > 0, 'search_products "קוטג תנובה": '.($out['products'][0]['name'] ?? '-')." ({$ms} ms)");
[$s, $out, $err, $ms] = $call('compare_prices', ['product' => 'קוטג תנובה 5%', 'town' => 'יקנעם']);
check(! $err && ($out['count'] ?? 0) > 0, 'compare_prices near יקנעם: cheapest '.($out['cheapest']['chain'] ?? '-').' ₪'.($out['cheapest']['price'] ?? '-')." ({$ms} ms)");
[$s, $out, $err, $ms] = $call('find_stores', ['town' => 'פרדס חנה', 'radius_km' => 5]);
check(! $err && ($out['count'] ?? 0) > 0, "find_stores פרדס חנה: {$out['count']} stores ({$ms} ms)");
[$s, $out, $err, $ms] = $call('price_basket', ['town' => 'פרדס חנה', 'items' => [['name' => 'חלב 3%', 'quantity' => 2], ['name' => 'לחם'], ['name' => 'עגבניות', 'quantity' => 2], ['name' => 'במבה']]]);
check(! $err && isset($out['cheapest']['estimatedTotal']), 'price_basket: cheapest '.($out['cheapest']['chain'] ?? '-').' ₪'.($out['cheapest']['estimatedTotal'] ?? '-')." ({$ms} ms)");
[$s, $out, $err, $ms] = $call('get_deals', ['chain' => 'רמי לוי', 'limit' => 5]);
check(! $err && ($out['count'] ?? 0) > 0, "get_deals רמי לוי: {$out['count']} deals ({$ms} ms)");
foreach (['אילת', 'באר שבע', 'תל אביב', 'ירושלים', 'קריית שמונה'] as $town) {
    [$s, $out, $err] = $call('find_stores', ['town' => $town]);
    check(! $err && ($out['count'] ?? 0) > 0, "find_stores $town: {$out['count']} stores");
}
[$s, $out, $err] = $call('find_stores', ['town' => 'עין השופט', 'radius_km' => 1]);
check(! $err && str_contains($out['note'] ?? '', 'radius_km'), 'too small a radius gets one that reaches the nearest branch');
[$s, $out, $err] = $call('find_stores', ['town' => 'עין השופט']);
check(! $err && ($out['count'] ?? 0) > 0, "find_stores עין השופט: {$out['count']} stores");
[$s, $out, $err] = $call('find_stores', ['town' => 'בלבלבלה']);
check($err && str_contains((string) $out, 'not a town'), 'a made-up town is refused');

echo "Refresh\n";
[$s, , $b] = http('POST', "$base/token", $formHeader, form(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $clientId]));
$fresh = json_decode($b, true);
check($s === 200 && isset($fresh['access_token']), 'a refresh gives a new pair');
[$s] = http('POST', "$base/token", $formHeader, form(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $clientId]));
check($s === 400, 'the old refresh token stops working');
$tokens = $fresh;
[$s, $r] = $rpc('ping');
check($s === 200 && isset($r['result']), 'the new access token works');
[$s] = http('POST', "$base/revoke", $formHeader, form(['token' => $tokens['access_token'], 'client_id' => $clientId]));
[$s] = $rpc('ping');
check($s === 401, 'a revoked token is refused');

echo $failures ? "\n$failures failed\n" : "\nAll passed\n";
exit($failures ? 1 : 0);
