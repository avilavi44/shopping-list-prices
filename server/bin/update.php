<?php

/**
 * Downloads the nightly prices.sqlite.gz from GitHub Pages and swaps it in when it is newer, with a rename so a
 * request never reads half a file. Run by cron each morning (and safe to run any time).
 *
 *     php bin/update.php [data-folder]
 */

require dirname(__DIR__).'/src/Fold.php';
require dirname(__DIR__).'/src/Prices.php';

const SOURCE = 'https://avilavi44.github.io/shopping-list-prices/prices.sqlite.gz';

$data = $argv[1] ?? (getenv('PRICES_DATA') ?: dirname(__DIR__, 2).'/private_html/data');
$live = "$data/prices.sqlite";
$current = is_file($live) ? Prices::open($live)->generated() : '';

$gz = "$data/prices.sqlite.gz.part";
$in = @fopen(SOURCE, 'rb', false, stream_context_create(['http' => ['timeout' => 120, 'user_agent' => 'prices-mcp/1.0']]));
if (! $in) {
    fwrite(STDERR, date('c')." download failed\n");
    exit(1);
}
file_put_contents($gz, $in);
fclose($in);

$next = "$data/prices.sqlite.next";
$src = gzopen($gz, 'rb');
$dst = fopen($next, 'wb');
while (! gzeof($src)) {
    fwrite($dst, gzread($src, 1 << 20));
}
gzclose($src);
fclose($dst);
unlink($gz);

try {
    $prices = Prices::open($next);
    $generated = $prices->generated();
    $status = $prices->status();
    unset($prices);
} catch (Throwable $e) {
    unlink($next);
    fwrite(STDERR, date('c')." the new file does not open: {$e->getMessage()}\n");
    exit(1);
}
if ($generated === '' || $status['stores'] < 50) {
    unlink($next);
    fwrite(STDERR, date('c')." the new file looks wrong (generated '$generated', {$status['stores']} stores); kept $current\n");
    exit(1);
}
if ($generated <= $current) {
    unlink($next);
    echo date('c')." already current ($current)\n";
    exit(0);
}
rename($next, $live);
echo date('c')." updated $current -> $generated ({$status['stores']} stores, stale: ".implode(', ', $status['staleChains']).")\n";
