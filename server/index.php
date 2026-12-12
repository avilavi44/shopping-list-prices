<?php

/**
 * The prices connector's front door: OAuth discovery and sign-in for claude.ai, and the MCP endpoint at /mcp.
 * Data (prices.sqlite, auth.sqlite, config.json) lives outside the web root: PRICES_DATA, or private_html/data
 * next to Cloudways' public_html.
 */

declare(strict_types=1);

require __DIR__.'/src/Fold.php';
require __DIR__.'/src/Prices.php';
require __DIR__.'/src/Mcp.php';
require __DIR__.'/src/OAuth.php';

$data = getenv('PRICES_DATA') ?: dirname(__DIR__).'/private_html/data';
$config = is_file("$data/config.json") ? json_decode((string) file_get_contents("$data/config.json"), true) : null;

function send(int $status, array $headers, mixed $body): never
{
    http_response_code($status);
    if (is_array($body)) {
        $headers['Content-Type'] ??= 'application/json';
        $body = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    foreach ($headers as $name => $value) {
        header("$name: $value");
    }
    echo $body;
    exit;
}

if (! is_array($config) || empty($config['password_hash']) || empty($config['seal_key']) || empty($config['base_url'])) {
    send(503, [], ['error' => 'not_configured', 'error_description' => 'Run bin/setup.php on the server.']);
}

$path = rtrim(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/', '/') ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$oauth = new OAuth("$data/auth.sqlite", rtrim($config['base_url'], '/'), $config);
$json = fn () => json_decode((string) file_get_contents('php://input'), true);

try {
    switch (true) {
        case $method === 'GET' && in_array($path, ['/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/mcp'], true):
            send(200, [], $oauth->protectedResource());

        case $method === 'GET' && $path === '/.well-known/oauth-authorization-server':
            send(200, [], $oauth->authorizationServer());

        case $method === 'POST' && $path === '/register':
            $body = $json();
            send(...$oauth->register(is_array($body) ? $body : []));

        case $method === 'GET' && $path === '/authorize':
            send(...$oauth->consent($_GET));

        case $method === 'POST' && $path === '/authorize':
            $ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
            send(...$oauth->decide($_POST, $ip));

        case $method === 'POST' && $path === '/token':
            send(...$oauth->token($_POST));

        case $method === 'POST' && $path === '/revoke':
            send(...$oauth->revoke($_POST));

        case $path === '/mcp' && $method !== 'POST':
            send(405, ['Allow' => 'POST'], '');

        case $path === '/mcp':
            $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
            $bearer = preg_match('/^Bearer\s+(\S+)$/i', $auth, $m) ? $m[1] : null;
            if (! $oauth->allows($bearer)) {
                $why = $bearer ? 'The access token is invalid or has expired.' : 'Sign in to use this connector.';
                send(401, ['WWW-Authenticate' => sprintf('Bearer error="invalid_token", error_description="%s", resource_metadata="%s"', $why, $oauth->resourceMetadataUrl())],
                    ['error' => 'invalid_token', 'error_description' => $why]);
            }
            $version = $_SERVER['HTTP_MCP_PROTOCOL_VERSION'] ?? null;
            if ($version !== null && ! in_array($version, Mcp::PROTOCOLS, true)) {
                send(400, [], Mcp::error(null, -32600, "Unsupported MCP-Protocol-Version $version."));
            }
            $message = $json();
            if ($message === null) {
                send(400, [], Mcp::error(null, -32700, 'Parse error.'));
            }
            $reply = (new Mcp(fn () => Prices::open("$data/prices.sqlite")))->handle($message);
            $reply === null ? send(202, [], '') : send(200, [], $reply);

        case $method === 'GET' && $path === '/':
            send(200, ['Content-Type' => 'text/plain; charset=utf-8'], "Shopping prices: an MCP connector for Claude. Add {$config['base_url']}/mcp as a custom connector.\n");

        default:
            send(404, [], ['error' => 'not_found']);
    }
} catch (Throwable $e) {
    error_log('prices-mcp: '.$e);
    send(500, [], ['error' => 'server_error']);
}
