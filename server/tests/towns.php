<?php

/**
 * The tools that take a town (find_stores, compare_prices, price_basket) against a small prices.sqlite built by
 * scripts/build_sqlite.py from config/region.json and config/towns.json: Ein HaShofet, a kibbutz with no branch of its
 * own, is a place by every spelling, at its own coordinates, and so is every other town in Israel.
 *
 *     php server/tests/towns.php
 */
require dirname(__DIR__).'/src/Fold.php';
require dirname(__DIR__).'/src/Prices.php';

$root = dirname(__DIR__, 2);
$site = sys_get_temp_dir().'/towns-test-'.getmypid();
@mkdir("$site/prices/test", 0777, true);
file_put_contents("$site/index.json", json_encode([
    'generated' => '2026-12-13T03:00:00Z',
    'chains' => [['id' => 'test', 'name' => 'Test']],
    'stores' => [
        // Yokneam, about 6 km north of Ein HaShofet, and one in Haifa, well outside 10 km.
        ['chain' => 'test', 'id' => '1', 'name' => 'יקנעם', 'city' => 'יקנעם', 'lat' => 32.6500, 'lon' => 35.1050, 'date' => '2026-12-13T02:00:00Z', 'items' => 1],
        ['chain' => 'test', 'id' => '2', 'name' => 'חיפה', 'city' => 'חיפה', 'lat' => 32.7940, 'lon' => 34.9896, 'date' => '2026-12-13T02:00:00Z', 'items' => 1],
    ],
]));
file_put_contents("$site/prices/test/catalog.json", json_encode([['7290000000001', 'חלב 3% 1 ליטר', 1, 'ליטר', false, 'תנובה']]));
file_put_contents("$site/prices/test/1.json", json_encode(['p' => [6.9]]));
file_put_contents("$site/prices/test/2.json", json_encode(['p' => [7.5]]));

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

foreach (['עין השופט', 'עין-השופט', 'Ein HaShofet', 'ein hashofet', 'EIN HASHOFET'] as $town) {
    try {
        $r = $prices->stores(['town' => $town]);
        $check($r['place'] === ['name' => 'עין השופט', 'lat' => 32.5958, 'lon' => 35.1011], "find_stores \"$town\": Ein HaShofet at its own coordinates");
        $check($r['count'] === 1 && $r['stores'][0]['branch'] === 'יקנעם' && abs($r['stores'][0]['distanceKm'] - 6.0) < 0.5, "find_stores \"$town\": only the Yokneam branch, about 6 km away");
    } catch (DomainException $e) {
        $check(false, "find_stores \"$town\": ".$e->getMessage());
    }
}

$r = $prices->compare(['town' => 'עין השופט', 'product' => '7290000000001']);
$check($r['place']['name'] === 'עין השופט' && $r['count'] === 1 && $r['cheapest']['price'] === 6.9, 'compare_prices near Ein HaShofet');

$r = $prices->basket(['town' => 'Ein HaShofet', 'items' => [['barcode' => '7290000000001', 'quantity' => 2]]]);
$check($r['place']['name'] === 'עין השופט', 'price_basket near Ein HaShofet');

$status = $prices->status();
$check($status['placesKnown'] > 1200, 'data_status: every town in Israel is a place ('.$status['placesKnown'].')');
$check($status['townsWithStores'] === ['חיפה', 'יקנעם'], 'data_status lists the towns that have branches');

foreach (['תל אביב' => 'תל אביב-יפו', 'קרית שמונה' => 'קריית שמונה', 'קריית שמונה' => 'קריית שמונה', 'אילת' => 'אילת', 'בנימינה' => 'בנימינה'] as $typed => $name) {
    $r = $prices->stores(['town' => $typed]);
    $check($r['place']['name'] === $name, "find_stores \"$typed\" is $name");
}

$r = $prices->stores(['town' => 'אילת']);
$check($r['count'] === 0 && str_contains($r['note'] ?? '', 'nearest is') && str_contains($r['note'], 'in יקנעם'), 'find_stores in Eilat says the nearest branch is far, in Yokneam');
try {
    $prices->compare(['town' => 'אילת', 'product' => '7290000000001']);
    $check(false, 'compare_prices in Eilat says how far the nearest branch is');
} catch (DomainException $e) {
    $check(str_contains($e->getMessage(), 'nearest is'), 'compare_prices in Eilat says how far the nearest branch is');
}
$r = $prices->stores(['town' => 'עין השופט', 'radius_km' => 3]);
$check(str_contains($r['note'] ?? '', 'try radius_km 7'), 'find_stores with too small a radius suggests one that reaches the nearest branch');

try {
    $prices->stores(['town' => 'בלבלבלה']);
    $check(false, 'a made-up town is refused');
} catch (DomainException $e) {
    $check(str_contains($e->getMessage(), 'not a town in Israel'), 'a made-up town is refused');
}

array_map('unlink', glob("$site/prices/test/*"));
rmdir("$site/prices/test");
rmdir("$site/prices");
array_map('unlink', glob("$site/*"));
rmdir($site);

echo $bad ? "$bad failed\n" : "all town checks pass\n";
exit($bad ? 1 : 0);
