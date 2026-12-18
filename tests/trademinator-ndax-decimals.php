<?php

declare(strict_types=1);

// Run from the standalone fork or either application's installed package.
$autoload = dirname(__DIR__) . '/vendor/autoload.php';
require is_file($autoload) ? $autoload : dirname(__DIR__, 3) . '/autoload.php';

$raw = <<<'JSON'
[{"ProductId":1, "Amount": 0.123456789012345678901234, "Hold":0.000000000000000000000001,
  "id":9223372036854775808123, "note":"quote \" and slash \\ then 1.2, 3.4",
  "values":[-1.25,2e-8,3.10E+2,true,null,"1.20"],"1.234":42}]
JSON;
foreach ([ccxt\ndax::class, ccxt\async\ndax::class, ccxt\pro\ndax::class] as $class) {
    $exchange = new $class(['number' => 'strval']);
    $exchange->currencies_by_id = [1 => ['id' => '1', 'code' => 'BTC']];
    $rows = $exchange->parse_json($raw);
    $btc = $exchange->parse_balance_list($rows)['BTC'];
    if ($btc['total'] !== '0.123456789012345678901234' || $btc['free'] !== '0.123456789012345678901233') {
        throw new RuntimeException("$class rounded a balance");
    }
    if ($rows[0]['id'] !== '9223372036854775808123' || $rows[0]['ProductId'] !== 1
        || $rows[0]['1.234'] !== 42 || $rows[0]['note'] !== json_decode($raw, true)[0]['note']
        || $rows[0]['values'] !== ['-1.25', '2e-8', '3.10E+2', true, null, '1.20']
        || $exchange->parse_json($raw, false)[0]->Amount !== $btc['total']) {
        throw new RuntimeException("$class changed JSON structure or numeric tokens");
    }
    foreach (['[01.2]', '[1.2.3]', '{1.5:1}', '[1.0e+]'] as $invalid) {
        if ($exchange->parse_json($invalid) !== null) {
            throw new RuntimeException("$class accepted invalid JSON");
        }
    }
    $exchange->quoteJsonNumbers = false;
    if (!is_float($exchange->parse_json($raw)[0]['Amount'])) {
        throw new RuntimeException("$class ignored quoteJsonNumbers=false");
    }
}
foreach ([new ccxt\ndax(), new ccxt\kraken(['number' => 'strval'])] as $other) {
    if ($other->parse_json($raw) !== json_decode($raw, true, flags: JSON_BIGINT_AS_STRING)) {
        throw new RuntimeException('Default or non-NDAX decoding changed');
    }
}
echo "NDAX decimal checks passed.\n";
