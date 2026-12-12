<?php

/**
 * The OAuth side of the connector, as claude.ai's custom connectors expect it (after the Client Radar connector):
 * discovery documents, dynamic client registration (Claude's own callbacks only), a sign-in page with the owner's
 * password, PKCE codes, rotating refresh tokens and revocation. One user: the owner. Clients, codes and tokens live
 * in auth.sqlite, apart from the price data that is replaced every morning; only hashes of secrets are kept.
 */
final class OAuth
{
    public const REDIRECT_URIS = ['https://claude.ai/api/mcp/auth_callback', 'https://claude.com/api/mcp/auth_callback'];
    public const SCOPE = 'prices';
    public const ACCESS_SECONDS = 3600;
    public const REFRESH_DAYS = 90;
    public const CODE_SECONDS = 60;
    public const REQUEST_SECONDS = 600;
    public const MAX_CLIENTS = 20;
    /** Wrong passwords allowed per address in 15 minutes. */
    public const MAX_FAILURES = 8;

    private PDO $db;

    public function __construct(string $authFile, private string $base, private array $config)
    {
        $this->db = new PDO('sqlite:'.$authFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $this->db->exec('pragma journal_mode = wal; pragma busy_timeout = 3000;
            create table if not exists clients (id integer primary key, client_id text unique not null, name text, redirect_uris text not null, secret_hash text, created_at integer not null);
            create table if not exists codes (code_hash text primary key, client integer not null, redirect_uri text not null, challenge text not null, expires_at integer not null, used_at integer, token integer, created_at integer not null);
            create table if not exists tokens (id integer primary key, client integer not null, access_hash text unique not null, access_expires_at integer not null, refresh_hash text unique not null, refresh_expires_at integer not null, last_used_at integer);
            create table if not exists failures (ip text not null, at integer not null);');
    }

    public function resource(): string
    {
        return $this->base.'/mcp';
    }

    public function resourceMetadataUrl(): string
    {
        return $this->base.'/.well-known/oauth-protected-resource/mcp';
    }

    // MARK: Discovery

    public function protectedResource(): array
    {
        return ['resource' => $this->resource(), 'authorization_servers' => [$this->base], 'scopes_supported' => [self::SCOPE], 'bearer_methods_supported' => ['header'], 'resource_name' => 'Shopping prices'];
    }

    public function authorizationServer(): array
    {
        $b = $this->base;

        return [
            'issuer' => $b,
            'authorization_endpoint' => "$b/authorize",
            'token_endpoint' => "$b/token",
            'registration_endpoint' => "$b/register",
            'revocation_endpoint' => "$b/revoke",
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['client_secret_post', 'none'],
            'revocation_endpoint_auth_methods_supported' => ['client_secret_post', 'none'],
            'scopes_supported' => [self::SCOPE],
        ];
    }

    // MARK: Endpoints. Each returns [status, headers, body]; an array body is sent as JSON.

    /** RFC 7591, open to anyone, but only Claude's callbacks: a code is never sent anywhere else. */
    public function register(array $data): array
    {
        $uris = $data['redirect_uris'] ?? null;
        if (! is_array($uris) || $uris === [] || ! array_is_list($uris)) {
            return self::oauthError('invalid_redirect_uri', 'redirect_uris is required.');
        }
        foreach ($uris as $uri) {
            if (! is_string($uri) || ! in_array($uri, self::REDIRECT_URIS, true)) {
                return self::oauthError('invalid_redirect_uri', 'Only Claude\'s own callback is allowed.');
            }
        }
        $grants = $data['grant_types'] ?? ['authorization_code', 'refresh_token'];
        $responses = $data['response_types'] ?? ['code'];
        if (! is_array($grants) || ! in_array('authorization_code', $grants, true) || array_diff($grants, ['authorization_code', 'refresh_token'])
            || ! is_array($responses) || array_diff($responses, ['code'])) {
            return self::oauthError('invalid_client_metadata', 'Only the authorization_code and refresh_token grants with response type code are supported.');
        }
        $method = ($data['token_endpoint_auth_method'] ?? null) === 'none' ? 'none' : 'client_secret_post';
        $name = is_string($data['client_name'] ?? null) ? mb_substr(trim(preg_replace('/[\p{C}]+/u', ' ', $data['client_name'])), 0, 97) : null;

        $this->prune();
        // Room for one more: the oldest clients without a live connection go first.
        $count = (int) $this->db->query('select count(*) from clients')->fetchColumn();
        if ($count >= self::MAX_CLIENTS) {
            $this->db->exec('delete from clients where id in (select c.id from clients c left join tokens t on t.client = c.id where t.id is null order by c.id limit '.($count - self::MAX_CLIENTS + 1).')');
            if ((int) $this->db->query('select count(*) from clients')->fetchColumn() >= self::MAX_CLIENTS) {
                return self::oauthError('invalid_client_metadata', 'Too many Claude connections. Remove one first.');
            }
        }
        $secret = $method === 'client_secret_post' ? self::secret('sps') : null;
        $clientId = 'prices-'.bin2hex(random_bytes(16));
        $now = time();
        $uris = array_values(array_unique($uris));
        $this->db->prepare('insert into clients (client_id, name, redirect_uris, secret_hash, created_at) values (?, ?, ?, ?, ?)')
            ->execute([$clientId, $name ?: null, json_encode($uris), $secret ? self::hash($secret) : null, $now]);

        return [201, ['Cache-Control' => 'no-store'], array_filter([
            'client_id' => $clientId,
            'client_id_issued_at' => $now,
            'client_secret' => $secret,
            'client_secret_expires_at' => $secret ? 0 : null,
            'client_name' => $name ?: null,
            'redirect_uris' => $uris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => $method,
            'scope' => self::SCOPE,
        ], fn ($v) => $v !== null)];
    }

    /** The sign-in page. A bad client or callback gets an error page here, never a redirect. */
    public function consent(array $q): array
    {
        $client = $this->clientById(self::str($q, 'client_id'));
        $redirect = (string) self::str($q, 'redirect_uri');
        if (! $client || ! in_array($redirect, json_decode($client['redirect_uris'], true), true)) {
            return self::page('This sign-in link does not come from a Claude connection this server knows. Start the connection again in Claude.', 400);
        }
        $state = self::str($q, 'state');
        if (self::str($q, 'response_type') !== 'code') {
            return self::back($redirect, $state, ['error' => 'unsupported_response_type']);
        }
        $challenge = (string) self::str($q, 'code_challenge');
        if (self::str($q, 'code_challenge_method') !== 'S256' || ! preg_match('/^[A-Za-z0-9_-]{43,128}$/', $challenge)) {
            return self::back($redirect, $state, ['error' => 'invalid_request', 'error_description' => 'PKCE with S256 is required.']);
        }
        $resource = self::str($q, 'resource');
        if ($resource !== null && $resource !== $this->resource()) {
            return self::back($redirect, $state, ['error' => 'invalid_target', 'error_description' => 'The resource must be '.$this->resource().'.']);
        }
        $pending = $this->seal(['client_id' => $client['client_id'], 'redirect_uri' => $redirect, 'code_challenge' => $challenge, 'state' => $state, 'expires' => time() + self::REQUEST_SECONDS]);

        return $this->signInPage($client, $redirect, $pending);
    }

    public function decide(array $form, string $ip): array
    {
        $pending = $this->unseal(self::str($form, 'request'));
        $client = $pending ? $this->clientById($pending['client_id']) : null;
        if (! $pending || ! $client) {
            return self::page('This sign-in page has expired. Start the connection again in Claude.', 400);
        }
        if (self::str($form, 'decision') !== 'approve') {
            return self::back($pending['redirect_uri'], $pending['state'], ['error' => 'access_denied']);
        }
        $this->db->prepare('delete from failures where at < ?')->execute([time() - 900]);
        $failures = $this->db->prepare('select count(*) from failures where ip = ?');
        $failures->execute([$ip]);
        if ((int) $failures->fetchColumn() >= self::MAX_FAILURES) {
            return $this->signInPage($client, $pending['redirect_uri'], (string) self::str($form, 'request'), 'Too many wrong passwords. Try again in 15 minutes.', 429);
        }
        if (! password_verify((string) self::str($form, 'password'), (string) ($this->config['password_hash'] ?? ''))) {
            $this->db->prepare('insert into failures values (?, ?)')->execute([$ip, time()]);

            return $this->signInPage($client, $pending['redirect_uri'], (string) self::str($form, 'request'), 'The password is wrong.', 422);
        }
        $code = self::secret('spc');
        $this->db->prepare('insert into codes (code_hash, client, redirect_uri, challenge, expires_at, created_at) values (?, ?, ?, ?, ?, ?)')
            ->execute([self::hash($code), $client['id'], $pending['redirect_uri'], $pending['code_challenge'], time() + self::CODE_SECONDS, time()]);

        return self::back($pending['redirect_uri'], $pending['state'], ['code' => $code]);
    }

    public function token(array $form): array
    {
        $client = $this->callingClient($form);
        if (! $client) {
            return self::oauthError('invalid_client', 'Unknown client, or a wrong client secret.', 401);
        }
        $this->prune();

        return match (self::str($form, 'grant_type')) {
            'authorization_code' => $this->exchange($form, $client),
            'refresh_token' => $this->refresh($form, $client),
            default => self::oauthError('unsupported_grant_type', 'Use authorization_code or refresh_token.'),
        };
    }

    public function revoke(array $form): array
    {
        $client = $this->callingClient($form);
        if (! $client) {
            return self::oauthError('invalid_client', 'Unknown client, or a wrong client secret.', 401);
        }
        if ($token = self::str($form, 'token')) {
            $hash = self::hash($token);
            $this->db->prepare('delete from tokens where client = ? and (access_hash = ? or refresh_hash = ?)')->execute([$client['id'], $hash, $hash]);
        }

        return [200, ['Cache-Control' => 'no-store'], ''];
    }

    /** Whether a bearer token opens /mcp. */
    public function allows(?string $bearer): bool
    {
        if ($bearer === null || $bearer === '') {
            return false;
        }
        $row = $this->db->prepare('select id, last_used_at from tokens where access_hash = ? and access_expires_at > ?');
        $row->execute([self::hash($bearer), time()]);
        $token = $row->fetch();
        if (! $token) {
            return false;
        }
        if ((int) $token['last_used_at'] < time() - 60) {
            $this->db->prepare('update tokens set last_used_at = ? where id = ?')->execute([time(), $token['id']]);
        }

        return true;
    }

    // MARK: Grants

    private function exchange(array $form, array $client): array
    {
        $code = self::str($form, 'code');
        $find = $this->db->prepare('select * from codes where code_hash = ?');
        $find->execute([self::hash((string) $code)]);
        $row = $code ? $find->fetch() : null;
        if (! $row) {
            return self::oauthError('invalid_grant', 'Unknown code.');
        }
        // A code works once. A second use means it leaked, so the token it gave goes too.
        $use = $this->db->prepare('update codes set used_at = ? where code_hash = ? and used_at is null');
        $use->execute([time(), $row['code_hash']]);
        if ($use->rowCount() !== 1) {
            if ($row['token']) {
                $this->db->prepare('delete from tokens where id = ?')->execute([$row['token']]);
            }

            return self::oauthError('invalid_grant', 'This code was already used.');
        }
        $verifier = (string) self::str($form, 'code_verifier');
        $resource = self::str($form, 'resource');
        $valid = $row['expires_at'] > time()
            && (int) $row['client'] === (int) $client['id']
            && hash_equals($row['redirect_uri'], (string) self::str($form, 'redirect_uri'))
            && preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier)
            && hash_equals($row['challenge'], self::challenge($verifier))
            && ($resource === null || $resource === $this->resource());
        if (! $valid) {
            return self::oauthError('invalid_grant', 'The code has expired, or the client, redirect_uri, code_verifier or resource does not match it.');
        }
        [$access, $refresh, $fields] = self::newSecrets();
        $this->db->prepare('insert into tokens (client, access_hash, access_expires_at, refresh_hash, refresh_expires_at) values (?, ?, ?, ?, ?)')
            ->execute([$client['id'], ...$fields]);
        $this->db->prepare('update codes set token = ? where code_hash = ?')->execute([$this->db->lastInsertId(), $row['code_hash']]);

        return self::tokenResponse($access, $refresh);
    }

    /** Rotation: a refresh gives a new pair, and the old refresh token stops working. */
    private function refresh(array $form, array $client): array
    {
        $old = self::str($form, 'refresh_token');
        $find = $this->db->prepare('select * from tokens where refresh_hash = ?');
        $find->execute([self::hash((string) $old)]);
        $token = $old ? $find->fetch() : null;
        $resource = self::str($form, 'resource');
        if (! $token || (int) $token['client'] !== (int) $client['id'] || $token['refresh_expires_at'] < time()
            || ($resource !== null && $resource !== $this->resource())) {
            return self::oauthError('invalid_grant', 'Unknown or expired refresh token.');
        }
        [$access, $refresh, $fields] = self::newSecrets();
        $rotate = $this->db->prepare('update tokens set access_hash = ?, access_expires_at = ?, refresh_hash = ?, refresh_expires_at = ? where id = ? and refresh_hash = ?');
        $rotate->execute([...$fields, $token['id'], $token['refresh_hash']]);
        if ($rotate->rowCount() !== 1) {
            return self::oauthError('invalid_grant', 'This refresh token was already used.');
        }

        return self::tokenResponse($access, $refresh);
    }

    private static function newSecrets(): array
    {
        $access = self::secret('spa');
        $refresh = self::secret('spr');

        return [$access, $refresh, [self::hash($access), time() + self::ACCESS_SECONDS, self::hash($refresh), time() + self::REFRESH_DAYS * 86400]];
    }

    private static function tokenResponse(string $access, string $refresh): array
    {
        return [200, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache'], [
            'access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => self::ACCESS_SECONDS, 'refresh_token' => $refresh, 'scope' => self::SCOPE,
        ]];
    }

    // MARK: Helpers

    private function clientById(?string $clientId): ?array
    {
        if ($clientId === null) {
            return null;
        }
        $find = $this->db->prepare('select * from clients where client_id = ?');
        $find->execute([$clientId]);

        return $find->fetch() ?: null;
    }

    private function callingClient(array $form): ?array
    {
        $client = $this->clientById(self::str($form, 'client_id'));
        if (! $client || $client['secret_hash'] === null) {
            return $client;
        }
        $secret = self::str($form, 'client_secret');

        return $secret !== null && hash_equals($client['secret_hash'], self::hash($secret)) ? $client : null;
    }

    private function prune(): void
    {
        $this->db->prepare('delete from tokens where refresh_expires_at < ?')->execute([time()]);
        $this->db->prepare('delete from codes where created_at < ?')->execute([time() - 86400]);
    }

    /** The pending request rides in the sign-in form, signed, so the page needs no session. */
    private function seal(array $data): string
    {
        $body = rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');

        return $body.'.'.hash_hmac('sha256', $body, $this->config['seal_key']);
    }

    private function unseal(?string $sealed): ?array
    {
        if ($sealed === null || ! str_contains($sealed, '.')) {
            return null;
        }
        [$body, $mac] = explode('.', $sealed, 2);
        if (! hash_equals(hash_hmac('sha256', $body, $this->config['seal_key']), $mac)) {
            return null;
        }
        $data = json_decode(base64_decode(strtr($body, '-_', '+/')), true);

        return is_array($data) && ($data['expires'] ?? 0) > time() ? $data : null;
    }

    private static function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    public static function secret(string $prefix): string
    {
        return $prefix.'_'.bin2hex(random_bytes(32));
    }

    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    private static function str(array $from, string $key): ?string
    {
        $v = $from[$key] ?? null;

        return is_string($v) && $v !== '' ? $v : null;
    }

    private static function oauthError(string $error, string $description, int $status = 400): array
    {
        return [$status, ['Cache-Control' => 'no-store'], ['error' => $error, 'error_description' => $description]];
    }

    private static function back(string $redirect, ?string $state, array $params): array
    {
        $query = http_build_query(array_filter([...$params, 'state' => $state], fn ($v) => $v !== null));

        return [302, ['Location' => $redirect.'?'.$query, ...self::pageHeaders()], ''];
    }

    private function signInPage(array $client, string $redirect, string $pending, ?string $error = null, int $status = 200): array
    {
        $nonce = bin2hex(random_bytes(16));
        $e = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES);
        $who = $client['name'] ? $e($client['name']) : 'Claude';
        $host = $e(parse_url($redirect, PHP_URL_HOST));
        $err = $error ? '<p class="err">'.$e($error).'</p>' : '';
        $html = <<<HTML
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Connect Shopping prices</title>
<style nonce="$nonce">body{font:16px -apple-system,system-ui,sans-serif;max-width:26rem;margin:3rem auto;padding:0 1.2rem;color:#1d1d1f}h1{font-size:1.4rem}p{line-height:1.45}.err{color:#c00}input{font:inherit;width:100%;box-sizing:border-box;padding:.7rem;border:1px solid #ccc;border-radius:.6rem;margin:.4rem 0 1rem}button{font:inherit;padding:.7rem 1.2rem;border-radius:.6rem;border:0;margin-right:.5rem}.go{background:#1f9d55;color:#fff}.no{background:#eee}</style></head>
<body><h1>Connect Shopping prices</h1><p><b>$who</b> ($host) wants to read supermarket prices through this connector. It can only read prices, stores and deals.</p>$err
<form method="post" action="/authorize"><input type="hidden" name="request" value="{$e($pending)}"><label>Password<input type="password" name="password" autocomplete="current-password" autofocus></label>
<button class="go" name="decision" value="approve">Allow</button><button class="no" name="decision" value="deny">Cancel</button></form></body></html>
HTML;

        return [$status, ['Content-Type' => 'text/html; charset=utf-8', ...self::pageHeaders($nonce)], $html];
    }

    private static function page(string $message, int $status): array
    {
        $m = htmlspecialchars($message, ENT_QUOTES);

        return [$status, ['Content-Type' => 'text/html; charset=utf-8', ...self::pageHeaders()], "<!doctype html><meta charset=utf-8><meta name=viewport content='width=device-width'><title>Shopping prices</title><p style='font:16px system-ui;margin:3rem auto;max-width:26rem'>$m</p>"];
    }

    /** The sign-in page loads nothing and can't be framed; Claude's callback hosts are allowed as form targets. */
    private static function pageHeaders(?string $nonce = null): array
    {
        $style = $nonce ? "style-src 'nonce-$nonce'" : "style-src 'unsafe-inline'";

        return [
            'Content-Security-Policy' => "default-src 'none'; $style; form-action 'self' https://claude.ai https://claude.com; frame-ancestors 'none'; base-uri 'none'",
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
        ];
    }
}
