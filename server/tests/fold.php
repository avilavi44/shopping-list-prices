<?php

/** Fold.php against config/fold_cases.json, the cases scripts/fold.py passes too. */
require dirname(__DIR__).'/src/Fold.php';

$cases = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/config/fold_cases.json'), true);
$bad = 0;
foreach ($cases as $case) {
    $got = Fold::text($case['in']);
    if ($got !== $case['out']) {
        echo "Fold::text('{$case['in']}') = '$got', want '{$case['out']}'\n";
        $bad++;
    }
}
echo (count($cases) - $bad).'/'.count($cases)." fold cases pass\n";
exit($bad ? 1 : 0);
