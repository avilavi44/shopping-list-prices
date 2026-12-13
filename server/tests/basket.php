<?php

/**
 * price_basket against a small prices.sqlite built by scripts/build_sqlite.py: eggs, which every chain lists
 * differently. A carton of 12 that one chain calls "1 unit" is still the same size as another chain's "12 units",
 * and a chain with only cartons of 18 and 30 is priced per egg instead of counted as missing.
 *
 *     php server/tests/basket.php
 */
require dirname(__DIR__).'/src/Fold.php';
require dirname(__DIR__).'/src/Prices.php';

$root = dirname(__DIR__, 2);
$site = sys_get_temp_dir().'/basket-test-'.getmypid();
$chains = [
    // Two chains share the store-made code, as Rami Levy and Yohananof do, and call the carton one unit.
    'rami' => [['742259241901', 'ביצים 12 יחידות L', 1, 'יחידות', false, ''], 14.5],
    'yoha' => [['742259241901', 'ביצים 12 יח  גדול', 1, 'יחידות', false, ''], 14.54],
    'carrefour' => [['7290001201589', '12 ביצים L  מ.לסר', 12, 'יחידות', false, ''], 14.54],
    'osher' => [['7290001201619', 'ביצים 18 יח בינוני ל', 18, 'יחידות', false, 'לסר'], 19.9],
];
$stores = [];
$i = 0;
foreach ($chains as $chain => [$product, $price]) {
    @mkdir("$site/prices/$chain", 0777, true);
    $catalog = [$product];
    $prices = [$price];
    if ($chain === 'osher') {
        $catalog[] = ['7290001201510', 'ביצים 30 יח בינוני ל', 30, 'יחידות', false, 'לסר'];
        $prices[] = 33.4;
        // A dozen of another kind: the same size, but dearer per egg than the cartons of 18.
        $catalog[] = ['7290002710004', "ביצים אורגני 12 יח'", 12, 'יחידות', false, 'מן הטבע'];
        $prices[] = 24.9;
    }
    file_put_contents("$site/prices/$chain/catalog.json", json_encode($catalog));
    file_put_contents("$site/prices/$chain/1.json", json_encode(['p' => $prices]));
    $stores[] = ['chain' => $chain, 'id' => '1', 'name' => "$chain יקנעם", 'city' => 'יקנעם', 'lat' => 32.65 + $i++ / 1000, 'lon' => 35.10, 'date' => '2026-12-13T02:00:00Z', 'items' => count($catalog)];
}
file_put_contents("$site/index.json", json_encode([
    'generated' => '2026-12-13T03:00:00Z',
    'chains' => array_map(fn ($c) => ['id' => $c, 'name' => $c], array_keys($chains)),
    'stores' => $stores,
]));

exec('python3 '.escapeshellarg("$root/scripts/build_sqlite.py").' '.escapeshellarg($site).' 2>&1', $out, $code);
if ($code !== 0) {
    exit("build_sqlite.py failed:\n".implode("\n", $out)."\n");
}
file_put_contents("$site/prices.sqlite", gzdecode((string) file_get_contents("$site/prices.sqlite.gz")));
$prices = Prices::open("$site/prices.sqlite");

$bad = 0;
$check = function (bool $ok, string $what) use (&$bad) {
    echo ($ok ? '  ok   ' : '  FAIL ').$what."\n";
    $bad += $ok ? 0 : 1;
};

$r = $prices->basket(['lat' => 32.65, 'lon' => 35.10, 'items' => [['name' => 'ביצים']]]);
$byChain = array_column($r['stores'], null, 'chain');
$line = fn ($chain) => $byChain[$chain]['lines'][0] ?? null;
$check(count($r['stores']) === 4 && array_sum(array_map(fn ($q) => count($q['missing']), $r['stores'])) === 0, 'every chain prices the eggs, none counts them missing');
$check(($line('carrefour')['price'] ?? null) === 14.54, 'a carton of "12 units" matches the carton of "1 unit" with 12 in its name');
$check(($line('osher')['price'] ?? null) === 13.27 && str_contains($line('osher')['product'], 'מחושב לפי 12'), 'cartons of 18 are priced per egg for 12, below the organic dozen: '.json_encode($line('osher'), JSON_UNESCAPED_UNICODE));
$check(($line('osher')['sameProduct'] ?? true) === false, 'a per-egg price is not the same product');
$check($r['cheapest']['chain'] === 'osher', 'the cheapest per egg wins');

array_map('unlink', glob("$site/prices/*/*"));
array_map('rmdir', glob("$site/prices/*"));
rmdir("$site/prices");
array_map('unlink', glob("$site/*"));
rmdir($site);

echo $bad ? "$bad failed\n" : "all basket checks pass\n";
exit($bad ? 1 : 0);
