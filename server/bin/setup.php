<?php

/**
 * Writes the data folder's config.json: the public address, the owner's password (only its hash is kept) and the
 * key that signs sign-in forms. The password is read from stdin, so it never shows in the shell history.
 *
 *     printf '%s' "$PASSWORD" | php bin/setup.php https://prices.avi-dev.work [data-folder]
 */

$base = $argv[1] ?? null;
if (! $base || ! str_starts_with($base, 'https://') && ! str_starts_with($base, 'http://127.0.0.1') && ! str_starts_with($base, 'http://localhost')) {
    fwrite(STDERR, "usage: printf '%s' \"\$PASSWORD\" | php bin/setup.php https://host [data-folder]\n");
    exit(1);
}
$data = $argv[2] ?? (getenv('PRICES_DATA') ?: dirname(__DIR__, 2).'/private_html/data');
$password = trim((string) stream_get_contents(STDIN));
if (mb_strlen($password) < 10) {
    fwrite(STDERR, "The password must be at least 10 characters.\n");
    exit(1);
}
if (! is_dir($data)) {
    mkdir($data, 0770, true);
}
$file = "$data/config.json";
$old = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
file_put_contents($file, json_encode([
    'base_url' => rtrim($base, '/'),
    'password_hash' => password_hash($password, PASSWORD_DEFAULT),
    // Kept across runs, so a sign-in page that is open stays good.
    'seal_key' => $old['seal_key'] ?? bin2hex(random_bytes(32)),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
chmod($file, 0640);
echo "Wrote $file\n";
